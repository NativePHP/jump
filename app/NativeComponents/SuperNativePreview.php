<?php

declare(strict_types=1);

namespace App\NativeComponents;

use App\Support\SuperNativeRenderer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\View\View;
use Native\Mobile\Attributes\Poll;
use Native\Mobile\Edge\NativeComponent;
use Throwable;

final class SuperNativePreview extends NativeComponent
{
    // The QR carries a single-use ticket. It can never choose a host or a route.
    private const BASE = 'https://supernative-builder-production-bgbqxh.laravel.cloud/jump';

    private const LIMIT = 2097152;

    protected bool $hidesNavBar = true;

    private ?string $token = null;

    private int $expires = 0;

    private ?string $etag = null;

    private ?array $snapshot = null;

    private string $current = '';

    private array $history = [];

    private ?string $message = null;

    private int $missed = 0;

    public function mount(): void
    {
        $ticket = app()->bound('jump.pending-supernative') ? app('jump.pending-supernative') : null;
        app()->forgetInstance('jump.pending-supernative');
        if (! is_string($ticket) || ! preg_match('/^[a-zA-Z0-9]{64}$/D', $ticket)) {
            $this->endPreview('Open your project in SuperNative and scan a new preview code.');

            return;
        }

        try {
            $response = $this->request($ticket)->post(self::BASE.'/claim');
            if (! $response->ok()) {
                $this->endPreview(match ($response->status()) {
                    410 => 'This code has expired or was already scanned. Show a new QR code in SuperNative.',
                    429 => 'Too many scans. Wait a minute and show a new QR code.',
                    default => 'SuperNative could not start this preview. Try a new QR code.',
                });

                return;
            }
            $token = $response->json('token');
            $expiry = $response->json('expires_at');
            if (! is_string($token) || ! preg_match('/^[a-f0-9]{64}$/D', $token)
                || ! is_string($expiry) || ! ($until = strtotime($expiry)) || $until <= time()) {
                $this->endPreview('The preview session is invalid. Scan a new code.');

                return;
            }
            $this->token = $token;
            $this->expires = min($until, time() + 1200);
        } catch (Throwable) {
            $this->endPreview('Could not reach SuperNative. Check your connection and scan a new code.');

            return;
        }

        $this->refreshPreview();
    }

    private function request(string $credential): PendingRequest
    {
        return Http::acceptJson()->withToken($credential)->withoutRedirecting()
            ->connectTimeout(4)->timeout(9)->withOptions([
                'progress' => static function ($total, $received): void {
                    if ($total > self::LIMIT || $received > self::LIMIT) {
                        throw new \LengthException('Oversized preview.');
                    }
                },
            ]);
    }

    #[Poll(4000)]
    public function refreshPreview(): void
    {
        if ($this->token === null) {
            return;
        }
        if ($this->expires <= time()) {
            $this->endPreview('Your preview has ended. Scan a new code to continue.');

            return;
        }
        try {
            $request = $this->request($this->token);
            if ($this->etag !== null) {
                $request->withHeaders(['If-None-Match' => $this->etag]);
            }
            $response = $request->get(self::BASE.'/relay');
            if ($response->status() === 304 && $this->snapshot !== null) {
                $this->missed = 0;
                $this->message = null;

                return;
            }
            if (! $response->ok()) {
                $this->endPreview(match ($response->status()) {
                    401, 403, 404, 410 => 'This preview ended. Show a new QR code in SuperNative to reconnect.',
                    422 => 'This design cannot be previewed yet. Try a project with 1–30 finished screens.',
                    default => 'SuperNative could not load this preview. Try again with a new code.',
                });

                return;
            }
            $json = $response->body();
            if (strlen($json) > self::LIMIT) {
                throw new \LengthException('Oversized preview.');
            }
            $data = json_decode($json, true, 128, JSON_THROW_ON_ERROR);
            SuperNativeRenderer::validate($data);
            $this->snapshot = $data;
            $etag = $response->header('ETag');
            $this->etag = is_string($etag) && preg_match('/^"[a-f0-9]{64}"$/D', $etag) ? $etag : null;
            $paths = array_column($data['screens'], 'path');
            if (! in_array($this->current, $paths, true)) {
                $this->current = $data['home'];
            }
            $this->history = array_values(array_intersect($this->history, $paths));
            $this->missed = 0;
            $this->message = null;
        } catch (ConnectionException) {
            if (++$this->missed >= 3) {
                $this->endPreview('Lost the connection to SuperNative. Scan a new code to resume.');
            } else {
                $this->message = 'Reconnecting…';
            }
        } catch (Throwable) {
            $this->endPreview('This design needs a newer version of Jump or a simpler screen.');
        }
    }

    public function go(string $destination): void
    {
        if (! $this->snapshot || time() >= $this->expires) {
            $this->endPreview('The preview ended. Scan a new code to reconnect.');

            return;
        }
        $screens = array_column($this->snapshot['screens'], null, 'path');
        if ($destination === 'back') {
            $this->current = array_pop($this->history) ?? $this->snapshot['home'];
        } elseif ($destination !== $this->current && isset($screens[$destination])) {
            if (in_array($destination, array_column($screens[$this->current]['tabs'] ?? [], 'url'), true)) {
                $this->history = [];
            } else {
                $this->history[] = $this->current;
                $this->history = array_slice($this->history, -32);
            }
            $this->current = $destination;
        }
    }

    private function endPreview(?string $message = null): void
    {
        $this->token = $this->etag = $this->snapshot = null;
        $this->current = '';
        $this->history = [];
        $this->message = $message;
    }

    public function leavePreview(): void
    {
        $this->endPreview();
        $this->back();
    }

    public function unmount(): void
    {
        $this->endPreview();
        parent::unmount();
    }

    public function render(): View
    {
        return view('native.supernative', [
            'data' => $this->snapshot, 'path' => $this->current,
            'message' => $this->message, 'canGoBack' => (bool) $this->history,
        ]);
    }
}
