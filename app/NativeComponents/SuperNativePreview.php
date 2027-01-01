<?php

declare(strict_types=1);

namespace App\NativeComponents;

use App\NativeComponents\Concerns\HandlesSuperNativeAuth;
use App\NativeComponents\Concerns\HandlesSuperNativePhoto;
use App\NativeComponents\Concerns\HasRequestButtons;
use App\Support\ImportedElement;
use App\Support\ImportedPlugins;
use App\Support\ImportedTheme;
use App\Support\JumpCode;
use App\Support\SuperNativeControls;
use App\Support\SuperNativeDrafts;
use App\Support\SuperNativeGestures;
use App\Support\SuperNativeLibrary;
use App\Support\SuperNativeLive;
use App\Support\SuperNativeMotion;
use App\Support\SuperNativePages;
use App\Support\SuperNativeRenderer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\View\View;
use InvalidArgumentException;
use Native\Mobile\Attributes\Lazy;
use Native\Mobile\Attributes\On;
use Native\Mobile\Attributes\Poll;
use Native\Mobile\Edge\Layouts\Builders\TabBarOptions;
use Native\Mobile\Edge\NativeComponent;
use Native\Mobile\Edge\Transition;
use Native\Mobile\Events\App\AppBackgrounded;
use Native\Mobile\Events\App\AppForegrounded;
use Native\Mobile\Events\Motion\ShakeDetected;
use Native\Mobile\Events\Scanner\CodeScanned;
use Native\Mobile\Events\Scanner\ScannerCancelled;
use Native\Mobile\Facades\Camera;
use Native\Mobile\Facades\Device;
use Native\Mobile\Facades\Dialog;
use Native\Mobile\Facades\System;
use Native\Mobile\UI\Theme;
use NativePHP\JumpClient\Facades\JumpClient;
use NativePHP\LocalNotifications\Facades\LocalNotifications;
use NativePHP\MediaPlayer\Facades\MediaPlayer;
use Throwable;

#[Lazy]
final class SuperNativePreview extends NativeComponent
{
    use HandlesSuperNativeAuth;
    use HandlesSuperNativePhoto;
    use HasRequestButtons;

    // The QR carries a single-use ticket. It can never choose a host or a route.
    private const BASE = 'https://app.supernative.app/jump';

    private const LIMIT = 2097152;

    private ?string $token = null;

    private ?string $navigationRead = null;

    private int $navigationDeadline = 0;

    private int $expires = 0;

    private ?string $etag = null;

    private ?array $snapshot = null;

    private ?SuperNativePages $pages = null;

    private ?string $pageRequest = null;

    private ?string $pageRead = null;

    private ?string $prefetched = null;

    private int $pageDeadline = 0;

    private array $nativePalette = [];

    private int $paletteBootPasses = 0;

    private array $previewValues = [];

    private array $drafts = [];

    private ?int $menuRow = null;

    private bool $confirmDelete = false;

    private array $pluginState = [];

    private int $previewTick = 0;

    private ?string $appearanceOverride = null;

    private ?SuperNativeGestures $gestures = null;

    private bool $previewAudio = false;

    private string $current = '';

    private bool $updating = false;

    private bool $editProgressHidden = false;

    private array $history = [];

    private ?string $lastSimulatorVisit = null;

    private ?string $message = null;

    private ?string $reconnectScan = null;

    private int $missed = 0;

    private bool $backgrounded = false;

    private int $unchanged = 0;

    private int $nextRelay = 0;

    private ?string $dataVersion = null;

    private bool $dataChanged = false;

    private int $liveFailures = 0;

    private int $retryLiveAt = 0;

    public string $comment = '';

    public bool $includeScreenshot = false;

    /** @var array{path: string, name: string}|null */
    private ?array $commentTarget = null;

    private ?string $screenshot = null;

    private ?string $commentError = null;

    private bool $sendingComment = false;

    private bool $screenUnavailable = false;

    /** @var array{signature: string, id: string}|null */
    private ?array $attempt = null;

    private int $sentUntil = 0;

    private bool $editSent = false;

    /** @var array<string, string> Screen path to the latest submitted AI edit's UUID. */
    private array $pendingEdits = [];

    private ?string $editResult = null;

    private ?string $notifiedEdit = null;

    private ?SuperNativeLive $frame = null;

    private ?string $readError = null;

    private bool $liveOpen = false;

    private ?array $editing = null;

    private array $inputs = [];

    private ?array $review = null;

    private ?array $writeAttempt = null;

    private ?string $writeError = null;

    private bool $writeBlocked = false;

    private ?string $motionPath = null;

    private bool $saveEntrance = false;

    private ?string $saveAlert = null;

    private int $savedUntil = 0;

    private bool $toolsOpen = false;

    public function previewAppearance(string $mode): void
    {
        if (! isset($this->snapshot['appearance']) || ! in_array($mode, ['light', 'dark', 'system'], true)) {
            return;
        }
        $this->appearanceOverride = $mode;
        $this->toolsOpen = false;
        $data = $this->previewData();
        $this->applyNativePalette(ImportedTheme::resolve(SuperNativeRenderer::validate($data), $data['nativeTheme'] ?? null), true);
    }

    private function previewData(): ?array
    {
        $data = $this->snapshot;
        // Derive each frame from the original snapshot. Never merge navigation or action data.
        $local = $this->currentScreen()['designOverrides'] ?? [];
        if ($data && is_array($local)) {
            foreach (['ios' => ['tab_bar', 'header'], 'android' => ['style']] as $os => $parts) {
                foreach ($parts as $part) {
                    $style = $local[$os][$part] ?? null;
                    if (in_array($style, $os === 'ios' ? ['glass', 'solid'] : ['classic', 'm3'], true)) {
                        $data[$os][$part] = $style;
                    }
                }
            }
            foreach (['pressFeedback', 'tapFeedback', 'saveNotice', 'alertStyle', 'listEntry', 'loadEffect', 'saveEffect', 'sharedPhoto'] as $setting) {
                if (is_string($local[$setting] ?? null)) {
                    $data[$setting] = $local[$setting];
                }
            }
            foreach (['pressSize', 'pressAlpha', 'pressOffset', 'stagger'] as $key) {
                if (is_int($local[$key] ?? null)) {
                    $data[$key] = $local[$key];
                }
            }
            foreach (['light', 'dark'] as $mode) {
                foreach (array_keys((array) ($data['theme'][$mode] ?? [])) as $key) {
                    $color = $local['theme'][$mode][$key] ?? null;
                    if (is_string($color) && preg_match('/^#[a-fA-F0-9]{6}$/D', $color)) {
                        $data['theme'][$mode][$key] = $color;
                    }
                }
            }
        }
        if (isset($data['appearance'])) {
            $mode = $data['appearance'] = $this->appearanceOverride ?? $data['appearance'];
            if (in_array($mode, ['light', 'dark'], true)) {
                foreach (['theme', 'nativeTheme'] as $field) {
                    if (isset($data[$field][$mode])) {
                        $data[$field]['light'] = $data[$field]['dark'] = $data[$field][$mode];
                    }
                }
            }
        }

        return $data;
    }

    #[On(ShakeDetected::class)]
    public function togglePreviewTools(): void
    {
        if (! $this->snapshot || $this->needsAuth() || $this->readError || $this->commentTarget !== null || $this->liveOpen) {
            return;
        }
        $this->toolsOpen = ! $this->toolsOpen;
    }

    public function mount(): void
    {
        $ticket = app()->bound('jump.pending-supernative') ? app('jump.pending-supernative') : null;
        app()->forgetInstance('jump.pending-supernative');
        if (! is_string($ticket) || ! preg_match('/^[a-zA-Z0-9]{64}$/D', $ticket)) {
            $this->endPreview('Open your project in SuperNative and scan a new preview code.');

            return;
        }

        try {
            $response = self::request($ticket)->post(self::BASE.'/claim');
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
        if ($this->snapshot) {
            Dialog::toast('Shake for preview controls');
        }
    }

    private static function request(string $credential): PendingRequest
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

    // Only preview reads carry the edit ID. The API binds it to this user,
    // project, screen and the markup being returned in this response.
    private function previewRead(): PendingRequest
    {
        $request = self::request($this->token);
        if (isset($this->pendingEdits[$this->current])) {
            $request->withHeaders(['X-Jump-Edit' => $this->pendingEdits[$this->current]]);
        }

        return $request;
    }

    private function receiveEditResult(Response $response): void
    {
        $this->applyEditResult($response->header('X-Jump-Edit-Result'));
    }

    private function applyEditResult(string $result): void
    {
        if (! isset($this->pendingEdits[$this->current])) {
            return;
        }

        if ($result === 'superseded') {
            $this->dismissEditReview();
        } elseif (in_array($result, ['changed', 'unchanged', 'failed'], true)) {
            $this->editResult = $result;
            $this->sentUntil = 0;
            if (! $this->toolsOpen && $this->notifiedEdit !== $this->pendingEdits[$this->current]) {
                $this->notifiedEdit = $this->pendingEdits[$this->current];
                Dialog::toast(match ($result) {
                    'changed' => 'Screen updated. Shake to review.',
                    'failed' => 'Edit failed. Shake to review.',
                    default => 'No changes made. Shake to review.',
                });
            }
        }
    }

    public function dismissEditReview(): void
    {
        unset($this->pendingEdits[$this->current]);
        $this->editResult = null;
    }

    public function dismissEditProgress(): void
    {
        // Only hide the notice. The live write and capture guards stay in place.
        $this->editProgressHidden = $this->updating;
    }

    /**
     * Apply each simulator visit once. Repeated relay responses must not pull
     * someone back after they navigate independently on the phone. Only change
     * pages here: go() can execute actions and request a logout. Return the
     * outgoing frame so animation waits for a successful live read.
     *
     * @return array{array, ?SuperNativeLive, bool, ?string}|null
     */
    private function followSimulator(Response $response): ?array
    {
        $header = $response->header('X-Jump-Navigation');
        if (! is_string($header) || $header === '' || strlen($header) > 1024) {
            return null;
        }
        $visit = json_decode($header, false, 4);
        $id = $visit->id ?? null;
        $stack = $visit->stack ?? null;
        $transition = $visit->transition ?? null;
        if (! is_string($id) || ! Str::isUuid($id) || $id === $this->lastSimulatorVisit
            || ($transition !== null && (! is_string($transition) || ! Transition::tryFrom($transition)))
            || ! is_array($stack) || ! $stack || count($stack) > 33) {
            return null;
        }
        $paths = array_column($this->snapshot['screens'], 'path');
        foreach ($stack as $path) {
            if (! is_string($path) || ! in_array($path, $paths, true)) {
                return null;
            }
        }

        // Never move a draft, credentials, or a pending write to another page.
        $this->lastSimulatorVisit = $id;
        if ($this->commentTarget !== null || $this->liveOpen || $this->checkingAccess || $this->authBusy) {
            return null;
        }

        $target = array_pop($stack);
        if ($this->authHost !== null) {
            $auth = $this->snapshot['auth'];
            $authPaths = array_intersect_key($auth, self::AUTH_PAGES);
            if ($this->needsAuth()) {
                $mode = array_search($target, $authPaths, true);
                if ($mode !== false && $mode !== $this->authMode && ! $this->authInput) {
                    $this->authPage($mode);
                }

                return null;
            }

            // Signed-in previews never follow Back into a sign-in screen.
            $reserved = [...$authPaths, $auth['logout'] ?? null];
            if (in_array($target, $reserved, true)) {
                return null;
            }
            $stack = array_values(array_diff($stack, $reserved));
        }

        $back = $this->history === [...$stack, $target];
        $this->history = $stack;
        if ($target === $this->current) {
            return null;
        }

        $outgoing = $this->currentScreen();
        $this->current = $target;
        if ($this->pages) {
            $this->readError = null;
            $this->ensurePage();
        }
        $this->editResult = null;

        return [$outgoing, $this->frame, $back, $transition];
    }

    #[On(AppBackgrounded::class)]
    public function pausePreview(): void
    {
        $this->backgrounded = true;
    }

    #[On(AppForegrounded::class)]
    public function resumePreview(): void
    {
        $this->backgrounded = false;
        $this->paletteBootPasses = 0;
        $this->unchanged = 0;
        if (! $this->missed) {
            $this->nextRelay = 0;
        }
        // Let the next tick refresh. Android also resumes when the camera
        // closes, before the image result has necessarily reached this screen.
    }

    private function relayUnavailable(int $status): void
    {
        $this->unchanged = 0;
        $this->missed++;
        $this->message = 'Reconnecting…';
        // A single dropped packet can retry on the next native tick.
        $delay = match (true) {
            $status === 429 => 60,
            $status === 0 && $this->missed === 1 => 0,
            default => min(30, 2 ** min(5, $this->missed)),
        };
        $this->nextRelay = now()->getTimestamp() + $delay;
    }

    private static function revision(Response $response): ?string
    {
        // Compression proxies may weaken or strip the relay's validator.
        foreach (['ETag', 'X-Jump-Revision'] as $header) {
            if (preg_match('/^(?:W\/)?("[a-f0-9]{64}")$/D', $response->header($header) ?? '', $match)) {
                return $match[1];
            }
        }

        return null;
    }

    private function liveReadDue(Response $response): bool
    {
        if (! ($this->snapshot['live'] ?? false) || $this->needsAuth()) {
            return false;
        }

        // A peer can change the data without changing the design ETag.
        // Latch invalidation across polls while a form or photo is open.
        $version = $response->header('X-Jump-Data-Version');
        if (is_string($version) && preg_match('/^[a-f0-9]{32}$/D', $version)) {
            if ($this->dataVersion !== null && $version !== $this->dataVersion) {
                $this->dataChanged = true;
            }
            $this->dataVersion = $version;
        }

        if ($this->liveOpen || $this->commentTarget || $this->editing || $this->navigationRead) {
            return false;
        }

        // Inline inputs are keyed by the entire screen, including the
        // displayed data. Replacing it mid-keystroke would orphan a draft
        // before the user even opens the review sheet.
        if ($this->dataChanged && $this->frame && $this->previewValues) {
            $revision = (new SuperNativeControls($this->frame->screen))->revision;
            if (array_any($this->previewValues[$revision] ?? [], static fn ($value) => $value !== '')) {
                return false;
            }
        }

        return $this->retryLiveAt > 0
            ? $this->retryLiveAt <= now()->getTimestamp()
            : $this->dataChanged && ! $this->readError;
    }

    private function ensurePage(): void
    {
        if (! $this->pages || ! $this->snapshot || ! $this->token || ! $this->etag || ! $this->current
            || $this->backgrounded || $this->updating || $this->expires <= time()) {
            return;
        }
        $this->pages->trim($this->snapshot, $this->current, $this->history ? end($this->history) : null);
        $current = $this->currentScreen();
        $missing = isset($current['deferred']);
        if (! $missing && ($this->pageRequest || $this->prefetched === $this->current)) {
            return;
        }
        $path = $missing ? $this->current : SuperNativePages::next($current, $this->snapshot['screens']);
        if (! $path || $this->pageRequest === $path) {
            return;
        }
        if (! $missing) {
            $this->prefetched = $this->current;
        }
        $this->pageRequest = $path;
        $this->pageDeadline = time() + 15;
        $id = $this->pageRead = (string) Str::uuid();
        $token = $this->token;
        $etag = $this->etag;
        $read = static function () use ($token, $etag, $path): array {
            $response = self::request($token)->withHeaders(['X-Jump-Pages' => '1', 'X-Jump-Page' => $path, 'If-Match' => $etag])->get(self::BASE.'/relay');

            return [$response->status(), $response->ok() ? $response->body() : ''];
        };
        try {
            $this->async($read)->timeout(12)
                ->finished(fn (array $result) => $this->finishPage($id, ...$result))
                ->failed(fn () => $this->finishPage($id, 0))->start();
        } catch (Throwable) {
            $this->finishPage($id, 0);
        }
    }

    private function finishPage(string $id, int $status, string $body = ''): void
    {
        if ($this->pageRead !== $id || ! $this->pages || ! $this->snapshot) {
            return;
        }
        $path = $this->pageRequest;
        $this->pageRead = $this->pageRequest = null;
        if ($this->expires <= time() || in_array($status, [401, 403, 410], true)) {
            $this->endPreview();

            return;
        }
        if ($status === 412) {
            $this->etag = null;
            $this->nextRelay = 0;

            return;
        }
        if ($status === 200 && strlen($body) <= self::LIMIT) {
            try {
                $this->snapshot = $this->pages->install($this->snapshot, $path, json_decode($body, true, 128, JSON_THROW_ON_ERROR));
                if ($this->current === $path) {
                    $this->readError = null;
                    $this->ensurePage();
                } else {
                    $this->pages->trim($this->snapshot, $this->current, $this->history ? end($this->history) : null);
                }

                return;
            } catch (Throwable) {
                // Never display partially validated markup.
            }
        }
        if ($this->current === $path) {
            $this->readError = 'Could not load this screen. Try again.';
        }
    }

    #[Poll(2000)]
    public function refreshPreview(): void
    {
        // The first poll spins up another PHP worker on Android. Both boot
        // paths can publish the shell palette after the preview mounted.
        if (! $this->backgrounded && $this->paletteBootPasses < 2 && $this->nativePalette !== []) {
            $this->paletteBootPasses++;
            $this->applyNativePalette($this->nativePalette, true);
        }
        if (! $this->backgrounded && ! $this->toolsOpen && isset($this->snapshot['appearance'])) {
            $this->previewTick++;
            $this->pluginState['elapsed'] ??= 0;
            $this->pluginState['playing'] ??= ! in_array('play', ImportedPlugins::actions($this->currentScreen()['nodes'] ?? []), true);
            if ($this->pluginState['playing']) {
                $this->pluginState['elapsed'] = ($this->pluginState['elapsed'] ?? 0) + 1;
            }
        }
        if ($this->token === null || $this->sendingComment || $this->backgrounded) {
            return;
        }
        if ($this->expires <= time()) {
            $this->endPreview();

            return;
        }
        if ($this->challenge !== null) {
            if (time() >= $this->challengeDeadline) {
                $this->deviceVerified(false, $this->challenge);
            }

            return;
        }
        if ($this->pageRead && time() >= $this->pageDeadline) {
            $this->finishPage($this->pageRead, 0);
        }
        if ($this->navigationRead !== null) {
            // Native callbacks may be discarded while another route covers Jump.
            if (time() >= $this->navigationDeadline) {
                $this->finishLiveRead($this->navigationRead, $this->current, 0);
            }

            return;
        }
        if ($this->nextRelay > now()->getTimestamp() && ($this->missed || ! isset($this->pendingEdits[$this->current]))) {
            return;
        }
        $this->nextRelay = 0;
        try {
            $request = $this->previewRead()->withHeaders(['X-Jump-Pages' => '1']);
            if ($this->etag !== null) {
                $request->withHeaders(['If-None-Match' => $this->etag]);
            }
            if ($this->current !== '') {
                $request->withHeaders(['X-Jump-Screen' => $this->current]);
            }
            $response = $request->get(self::BASE.'/relay');
            if ($response->serverError() || $response->status() === 429) {
                $this->relayUnavailable($response->status());

                return;
            }
            // A screen being edited can temporarily leave the ready list. Keep
            // its last complete frame, navigation stack, draft and validator.
            if ($response->status() === 202 && $response->json('updating') === true) {
                $this->unchanged = 0;
                $this->editResult = null;
                if (! $this->updating) {
                    $this->editProgressHidden = false;
                }
                $this->updating = true;
                $this->missed = 0;
                $this->message = $this->snapshot ? null : 'SuperNative is updating the preview…';

                return;
            }
            $resuming = $this->updating;
            if ($response->status() === 304 && $this->snapshot !== null) {
                $this->updating = false;
                $this->missed = 0;
                $this->message = null;
                $visit = $this->lastSimulatorVisit;
                $moved = $this->followSimulator($response);
                $refreshData = $this->liveReadDue($response);
                // The builder's heartbeat expires after 20 seconds. Poll fast
                // while editing, then stay comfortably inside that window.
                if (! ($this->snapshot['live'] ?? false) || $visit !== $this->lastSimulatorVisit
                    || $resuming || $refreshData || $this->dataChanged || isset($this->pendingEdits[$this->current])) {
                    $this->unchanged = 0;
                } elseif (++$this->unchanged >= 3) {
                    $this->nextRelay = now()->getTimestamp() + 10;
                }
                if ($this->snapshot['live'] ?? false) {
                    // The edit may finish between polls, or the receipt may
                    // arrive just after the relay served the changed markup.
                    $receipt = $response->header('X-Jump-Edit-Result');
                    if ($moved || $resuming || $refreshData || ($receipt && $receipt !== $this->editResult && ! $this->readError)) {
                        $this->loadLive();
                    }
                } elseif (! $moved) {
                    $this->receiveEditResult($response);
                }
                if ($moved) {
                    $this->finishNavigation(...$moved);
                }

                return;
            }
            if (! $response->ok()) {
                $this->endPreview(match ($response->status()) {
                    401, 403, 404, 410 => null,
                    422 => 'This design cannot be previewed yet. Check the screen size and supported controls.',
                    default => 'SuperNative could not load this preview. Try again with a new code.',
                });

                return;
            }
            $json = $response->body();
            if (strlen($json) > self::LIMIT) {
                throw new \LengthException('Oversized preview.');
            }
            $data = json_decode($json, true, 128, JSON_THROW_ON_ERROR);
            if ($this->snapshot && ($this->snapshot['live'] ?? false) !== ($data['live'] ?? false)) {
                $this->endPreview('The preview mode changed. Scan a new code to continue.');

                return;
            }
            $initialSnapshot = $this->snapshot === null;
            $previousTag = $this->etag;
            $colors = SuperNativeRenderer::validate($data);
            $this->acceptAuth($data);
            $this->updating = false;
            $this->gestures?->scrolling->behindSheet();
            $this->pageRead = $this->pageRequest = $this->prefetched = null;
            if (($data['paged'] ?? false) === true && empty($data['live']) && empty($data['auth'])) {
                $this->pages ??= new SuperNativePages;
                $data = $this->pages->merge($data, $this->snapshot);
                $this->readError = null;
            } else {
                $this->pages = null;
            }
            $this->snapshot = $data;
            $imported = empty($data['live']) && empty($data['auth']) && (isset($data['nativeTheme']) || array_column($data['screens'], 'native_frames'));
            $palette = $this->previewData();
            $controls = ($data['designControls'] ?? false) === true ? $colors : [];
            $this->applyNativePalette($imported
                ? ImportedTheme::resolve($this->appearanceOverride ? SuperNativeRenderer::validate($palette) : $colors, $palette['nativeTheme'] ?? null)
                : $controls);
            $this->unchanged = 0;
            $this->etag = self::revision($response);
            if ($this->pages && ! $this->etag) {
                throw new InvalidArgumentException('Missing page revision.');
            }
            if ($initialSnapshot || $previousTag !== $this->etag) {
                $this->pluginState = [];
                $this->previewValues = [];
                $this->drafts = SuperNativeDrafts::restore($data);
            }
            $this->missed = 0;
            $this->message = null;
            $moved = $this->followSimulator($response);
            if ($this->needsAuth()) {
                $this->current = $data['auth'][$this->authMode] ?? '';
                $this->checkDevice();

                return;
            }
            $paths = array_column($data['screens'], 'path');
            // A different tab may disappear from the ready list while it is
            // being edited. Keep its request ID until review or session end.
            $this->editResult = null;
            if ($this->commentTarget && ! in_array($this->commentTarget['path'], $paths, true)) {
                $this->screenRemoved();
            }
            if (! in_array($this->current, $paths, true)) {
                $this->current = $data['home'];
            } elseif (! $moved && ! ($data['live'] ?? false)) {
                $this->receiveEditResult($response);
            }
            $this->history = array_values(array_intersect($this->history, $paths));
            $this->ensurePage();
            $refreshData = $this->liveReadDue($response);
            if ($this->checkingAccess) {
                // A protected API denied access but the grant is still signed
                // in. Do not recursively repeat that read on another 403.
                $this->readError = 'This account does not have access. Refresh or log out from Live.';
            } elseif (($data['live'] ?? false) && ($moved || $resuming || $this->etag !== $previousTag
                || $refreshData || ($this->etag === null && ! $this->retryLiveAt))) {
                $this->loadLive();
            }
            if ($moved) {
                $this->finishNavigation(...$moved);
            }
        } catch (ConnectionException) {
            $this->relayUnavailable(0);
        } catch (Throwable) {
            $this->endPreview('This design needs a newer version of Jump or a simpler screen.');
        }
    }

    public function tabBarOptions(): ?TabBarOptions
    {
        // All glass tabs share the Jump route, so the preview path owns selection.
        $screens = array_column($this->snapshot['screens'] ?? [], null, 'path');
        $screen = $this->frame?->screen ?? $screens[$this->current] ?? [];
        $active = SuperNativeRenderer::activeTab($screen, $this->current);

        return TabBarOptions::make()->highlight(SuperNativeRenderer::tabId($active))->hidden(false);
    }

    public function onBackPressed(): void
    {
        // The whole preview lives at /supernative. The app's Back action
        // pops its own history. Done still leaves the preview entirely.
        if ($this->commentTarget !== null || $this->liveOpen) {
            return;
        }
        if ($this->toolsOpen) {
            $this->toolsOpen = false;

            return;
        }
        if ($this->history && ! $this->needsAuth()) {
            $this->go('back', $this->currentScreen()['back_transition'] ?? null);

            return;
        }

        $this->back(Transition::SlideToBottom);
    }

    public function previewSheet(string $revision, int $id): void
    {
        $this->gestures?->scrolling->change($revision, $id);
    }

    /** Local preview only. Resolve the current frame again before accepting an event. */
    public function pluginPreview(string $revision, int $index): void
    {
        if (! isset($this->snapshot['appearance']) || $this->expires <= time() || $this->frame || ! empty($this->snapshot['live'])
            || ! empty($this->snapshot['auth']) || $this->updating || $this->readError || $this->liveOpen || $this->commentTarget
            || ! ($screen = $this->currentScreen()) || (new SuperNativeControls($screen))->revision !== $revision) {
            return;
        }
        $state = &$this->pluginState;
        switch (ImportedPlugins::actions($screen['nodes'])[$index] ?? '') {
            case 'play':
            case 'pause':
                $state['playing'] = ! ($state['playing'] ?? ! in_array('play', ImportedPlugins::actions($screen['nodes']), true));
                break;
            case 'restart':
                $state['elapsed'] = 0;
                break;
            case 'flip':
                $state['rear'] = ! ($state['rear'] ?? false);
                break;
            case 'mirror':
                $state['mirror'] = ! ($state['mirror'] ?? false);
                break;
            case 'hide-row':
                if (isset($state['hidden'][$index])) {
                    unset($state['hidden'][$index]);
                } else {
                    $state['hidden'][$index] = true;
                }
                break;
            case 'requires-build':
                Dialog::toast('Unavailable in Jump. Test this integration in a configured native build.');
        }
    }

    public function unsupportedImportedAction(): void
    {
        Dialog::toast('This action is not connected in the imported preview.');
    }

    public function changeImported(string $scope, int $id, mixed $value = null): void
    {
        if (! $this->snapshot || $this->expires <= time() || $this->frame || ! empty($this->snapshot['live']) || ! empty($this->snapshot['auth']) || $this->updating || $this->readError || $this->liveOpen || $this->commentTarget) {
            return;
        }
        $tree = $this->currentScreen()['native_frames'][System::platform()] ?? null;
        if (! $tree || $id < 0 || $id >= 200 || $scope !== ImportedElement::scope($this->current, $tree)) {
            return;
        }
        $state = $this->previewValues['imported'][$scope] ?? [];
        $next = ImportedElement::update($tree, $state, $id, $value);
        $this->previewValues['imported'][$scope] = $next;
        if (! isset($next['intent']) || ($next['sequence'] ?? null) === ($state['sequence'] ?? null)) {
            return;
        }
        $message = match ($next['intent']) {
            'save' => 'A plan is required to save this sample. No record was written.',
            'purchase' => 'Review a store subscription here. No purchase or renewal will start.',
            'restore' => 'Restore checks the signed-in store account. Store access is disabled in this preview.',
            'camera' => 'Camera capture requires a connected device action. Choose from library to explore sample photos.',
            'share' => 'This would share the selected proof with the recipient. Nothing has been sent.',
            'export' => 'This would generate a PDF from the current record. No document has been sent.',
            'remove' => 'This action removes a line and recalculates the total. The captured invoice is read-only.',
            'checkout' => 'This would open checkout. No payment link was created and no card was charged.',
            'connect' => 'This would start account linking. No provider credentials are requested in preview.',
            'dashboard' => 'This would open the connected account dashboard. No external account was accessed.',
            'privacy' => 'This link needs a verified privacy policy URL.',
            'terms' => 'This link needs a verified terms URL.',
            'delete-account' => 'Account deletion requires identity verification. No account can be deleted from preview.',
            default => null,
        };
        if ($message !== null) {
            Dialog::alert('Preview only', $message, ['Close'])->show();
        } elseif (in_array($next['intent'], ['refresh', 'sync'], true)) {
            Dialog::toast('Reloaded the saved preview. No server was contacted.');
        }
    }

    public function importedPage(int $index): void
    {
        if (! $this->snapshot || $this->frame || ($this->snapshot['live'] ?? false)) {
            return;
        }
        $pending = $this->currentScreen()['nodes'] ?? [];
        while ($node = array_pop($pending)) {
            if (isset($node['pager'])) {
                $pager = $node['pager'];
                if (($pager['pages'][$pager['page']] ?? null) === $this->current && $index !== $pager['page'] && isset($pager['pages'][$index])) {
                    $this->go($pager['pages'][$index]);
                }

                return;
            }
            array_push($pending, ...($node['children'] ?? []));
        }
    }

    public function go(string $destination, ?string $transition = null): void
    {
        if ($this->saveAlert !== null) {
            return;
        }

        if (! $this->snapshot || time() >= $this->expires) {
            $this->endPreview();

            return;
        }
        if ($this->commentTarget !== null || $this->liveOpen || $this->needsAuth()) {
            return;
        }
        // Password visibility never travels with the navigation history.
        foreach (array_keys($this->previewValues['imported'] ?? []) as $scope) {
            unset($this->previewValues['imported'][$scope]['reveal']);
        }
        if (str_starts_with($destination, 'sample:')) {
            if (! ($this->snapshot['live'] ?? false) && ! $this->frame && ! $this->updating && ! $this->readError) {
                $this->gestures?->samples->choose($destination);
            }

            return;
        }
        if ($this->authHost !== null && $destination === ($this->snapshot['auth']['logout'] ?? null)) {
            $this->requestLogout();

            return;
        }
        if ($this->frame && preg_match('/^action:([1-9][0-9]{0,18})$/D', $destination, $match)) {
            if ($destination === 'action:'.(int) $match[1]) {
                $this->openAction((int) $match[1]);
            }

            return;
        }
        $from = $this->current;
        $outgoing = $this->currentScreen();
        $outgoingFrame = $this->frame;
        $screens = array_column($this->snapshot['screens'], null, 'path');
        if ($destination === 'back') {
            $this->current = array_pop($this->history) ?? $this->snapshot['home'];
        } elseif ($destination !== $this->current && isset($screens[$destination])) {
            if (in_array($destination, array_column($this->frame?->screen['tabs'] ?? $screens[$this->current]['tabs'] ?? [], 'url'), true)) {
                $this->history = [];
            } else {
                $this->history[] = $this->current;
                $this->history = array_slice($this->history, -32);
            }
            $this->current = $destination;
        }
        if ($this->current !== $from) {
            $this->vibrateForInteraction(false);
            $this->menuRow = null;
            $this->confirmDelete = false;
            $this->pluginState = [];
            $this->previewTick = 0;
            $this->unchanged = 0;
            if (! $this->missed) {
                $this->nextRelay = 0;
            }
            $this->liveFailures = 0;
            $this->editResult = null;
            $this->updating = false;
            if ($this->pages) {
                $this->readError = null;
                $this->ensurePage();
            }
            if ($this->snapshot['live'] ?? false) {
                $this->loadLive(true);
            }
            $this->finishNavigation($outgoing, $outgoingFrame, $destination === 'back', $transition);
        }
    }

    private function finishNavigation(array $outgoing, ?SuperNativeLive $frame, bool $back, ?string $transition): void
    {
        if (! $outgoing || ! $this->snapshot || $this->updating || $this->readError || $this->needsAuth()) {
            return;
        }
        $incoming = $this->currentScreen();
        if (isset($incoming['sheet']) && ! isset($outgoing['sheet']) && ! $back) {
            $this->gestures?->scrolling->behindSheet($outgoing['path'], $frame);
        } else {
            $this->gestures?->scrolling->behindSheet();
        }
        SuperNativeMotion::transition($outgoing, $incoming, $back, $transition);
    }

    private function liveSession(): bool
    {
        if (! $this->token || ! ($this->snapshot['live'] ?? false)) {
            return false;
        }
        if ($this->expires <= time()) {
            $this->endPreview();

            return false;
        }

        return ! $this->updating && ! $this->needsAuth();
    }

    // Keep live content separate from the sample snapshot. A failed load must
    // never show another screen's data, or imply that sample values are real.
    private function loadLive(bool $background = false): void
    {
        if (! $this->liveSession()) {
            return;
        }
        $this->retryLiveAt = 0;
        $this->dataChanged = false;
        $this->frame = null;
        $this->readError = null;
        $this->editResult = null;
        $id = $this->navigationRead = (string) Str::uuid();
        $this->navigationDeadline = time() + 15;
        $path = $this->current;
        $token = $this->token;
        $edit = $this->pendingEdits[$path] ?? null;
        // Resolve the device zone on the UI thread before handing off the HTTP read.
        $zone = rescue(static fn () => Device::getTimezone(), null, report: false);
        $read = static function () use ($token, $path, $edit, $zone): array {

            $request = self::request($token)->withHeaders(['X-Jump-Photo-Messages' => '1']);
            if (is_string($zone) && in_array($zone, timezone_identifiers_list(\DateTimeZone::ALL_WITH_BC), true)) {
                $request->withHeaders(['X-Jump-Timezone' => $zone]);
            }
            if ($edit !== null) {
                $request->withHeaders(['X-Jump-Edit' => $edit]);
            }
            try {
                $response = $request->post(self::BASE.'/live', ['screen' => $path]);

                return [$response->status(), $response->ok() ? $response->body() : '', $response->header('X-Jump-Edit-Result')];
            } catch (ConnectionException) {
                return [0, '', ''];
            }
        };
        try {
            if ($background) {
                $this->async($read)->timeout(12)
                    ->finished(fn (array $result) => $this->finishLiveRead($id, $path, ...$result))
                    ->failed(fn () => $this->finishLiveRead($id, $path, 0))
                    ->start();

                return;
            }
            $this->finishLiveRead($id, $path, ...$read());
        } catch (Throwable) {
            $this->finishLiveRead($id, $path, -1);
        }
    }

    private function finishLiveRead(string $id, string $path, int $status, string $body = '', string $edit = ''): void
    {
        if ($this->navigationRead !== $id || $this->current !== $path) {
            return;
        }
        $this->navigationRead = null;
        if (! $this->liveSession()) {
            return;
        }
        try {
            if ($status === 403 && $this->authHost !== null) {
                $this->reloadAccount(true);

                return;
            }
            if (in_array($status, [401, 404, 410], true)) {
                $this->endPreview();

                return;
            }
            if ($status === 200 && strlen($body) <= self::LIMIT) {
                $this->frame = SuperNativeLive::fromResponse($this->snapshot, $this->current,
                    json_decode($body, true, 128, JSON_THROW_ON_ERROR));
                $this->liveFailures = 0;
                $this->applyEditResult($edit);
            } else {
                // Only retry reads. Form posts and photo uploads require
                // explicit confirmation, even after a network failure.
                if (in_array($status, [0, 502, 503, 504], true)) {
                    $this->retryLiveAt = now()->getTimestamp() + min(60, 10 * (2 ** min(3, $this->liveFailures++)));
                }
                $this->readError = match ($status) {
                    0 => 'Couldn’t reach SuperNative. Check your connection and try again.',
                    -1 => 'Jump couldn’t verify the live screen. Try refreshing.',
                    403 => 'Sign in to the app in SuperNative, then scan a new live preview code.',
                    409 => 'This screen or its server is unavailable. Refresh after checking SuperNative.',
                    429 => 'Too many requests. Wait a minute, then refresh.',
                    default => 'Live data is unavailable. Check the connection and try again.',
                };
            }
        } catch (Throwable) {
            $this->readError = 'Jump couldn’t verify the live screen. Try refreshing.';
        }
        // Never retarget a form that was open when the design changed.
        if ($this->editing && ! $this->sameTarget()) {
            $this->resetPhoto();
            $this->writeBlocked = true;
            $this->writeError = 'This action is no longer available. Close and refresh before continuing.';
        }
    }

    private function vibrateForInteraction(bool $saving): void
    {
        $mode = $this->previewData()['tapFeedback'] ?? null;
        if ($mode === 'navigationAndSaves' || (! $saving && $mode === 'navigation')) {
            rescue(static fn () => Device::vibrate(), false, report: false);
        }
    }

    public function dismissSaveAlert(): void
    {
        $this->saveAlert = null;
    }

    private function showSaved(): void
    {
        $this->savedUntil = time() + 5;
        if (! $this->toolsOpen) {
            $this->vibrateForInteraction(true);
            if (($this->previewData()['saveNotice'] ?? null) === 'alert') {
                $style = $this->previewData()['alertStyle'] ?? 'system';
                if (in_array($style, ['app', 'accent'], true)) {
                    $this->saveAlert = $style;
                    $this->saveEntrance = true;
                } else {
                    Dialog::alert('Saved', 'Your changes were saved.', ['OK'])->show();
                }
            } else {
                Dialog::toast('Saved');
            }
        }
    }

    public function openLive(): void
    {
        if ($this->liveSession() && ! $this->commentTarget) {
            $this->liveOpen = true;
        }
    }

    public function refreshLive(): void
    {
        if ($this->pages) {
            $this->readError = null;
            $this->ensurePage();

            return;
        }
        if (! $this->updating && ! $this->editing && ! $this->commentTarget && ! $this->logoutTarget) {
            $this->closeLive();
            $this->loadLive();
        }
    }

    public function closeLive(): void
    {
        $this->resetPhoto();
        if ($this->logoutTarget !== null) {
            $this->resetAuthForm();
        }
        $this->liveOpen = $this->writeBlocked = false;
        $this->editing = $this->review = $this->writeAttempt = null;
        $this->inputs = [];
        $this->writeError = null;
    }

    public function localPreview(string $revision, string $operation, int $index): void
    {
        $menu = in_array($operation, ['menu', 'duplicate', 'confirm', 'remove'], true);
        if (! $this->snapshot || ! empty($this->snapshot['live']) || ! empty($this->snapshot['auth'])
            || $this->expires <= time() || $this->updating || $this->liveOpen || $this->readError || $this->commentTarget
            || ! ($page = $this->currentScreen()) || (new SuperNativeControls($page))->revision !== $revision
            || ! ($to = SuperNativeLibrary::destination($page['nodes'], $menu ? 'repeat' : $operation))
            || ! in_array($to, array_column($this->snapshot['screens'], 'path'), true)) {
            return;
        }
        if ($menu) {
            if (! isset($this->drafts['library']['rows'][$index]) || ($operation !== 'menu' && $this->menuRow !== $index)) {
                return;
            }
            if ($operation === 'menu') {
                $this->menuRow = $this->menuRow === $index ? null : $index;
                $this->confirmDelete = false;

                return;
            }
            if ($operation === 'confirm') {
                $this->confirmDelete = true;

                return;
            }
            if ($operation === 'remove') {
                if (! $this->confirmDelete || ! SuperNativeLibrary::select($this->drafts, 'repeat', $index)) {
                    return;
                }
                SuperNativeLibrary::select($this->drafts, 'delete', $index);
                SuperNativeDrafts::save($this->snapshot, $this->drafts);
                $this->menuRow = null;
                $this->confirmDelete = false;

                return;
            }
        }
        if ($operation === 'photo-picker') {
            $this->previewLocalPhoto();

            return;
        }
        if ($operation === 'record-video') {
            $path = $this->current;
            try {
                Camera::recordVideo()->maxDuration(30)
                    ->videoRecorded(function ($event) use ($to, $path) {
                        if ($this->current === $path && ! empty($event->path)) {
                            $this->go($to);
                        }
                    })
                    ->videoCancelled(function () {
                        $this->message = 'Recording cancelled.';
                    })
                    ->permissionDenied(function () {
                        $this->message = 'Camera unavailable. Check camera and microphone access.';
                    });
            } catch (Throwable) {
                $this->message = 'Video capture is unavailable on this device.';
            }

            return;
        }
        if (! SuperNativeLibrary::select($this->drafts, $operation, $index)) {
            $this->message = 'No available item. This preview holds up to 20 items.';

            return;
        }
        $this->previewValues = [];
        SuperNativeDrafts::save($this->snapshot, $this->drafts);
        $this->go($to);
    }

    public function pressPreview(string $revision, int $id): void
    {
        $this->updatePreviewControl($revision, $id, null, true);
    }

    /** Go through the same navigation and live review flow as tapping a button. */
    public function previewGesture(string $revision, int $id, string $event, float $x = 0, float $y = 0): void
    {
        $to = $this->gestures?->destination($revision, $id, $event, $x, $y);
        if ($to !== null && ! $this->updating && ! $this->readError) {
            $this->go($to, $this->gestures->transition($id));
        }
    }

    public function finishSample(string $id, bool $confirm = false): void
    {
        if (! $this->snapshot || ($this->snapshot['live'] ?? false) || $this->frame || $this->expires <= time()
            || $this->updating || $this->liveOpen || $this->readError || $this->commentTarget || $this->needsAuth()) {
            return;
        }
        $this->gestures?->samples->finish($id, $confirm);
    }

    public function previewRow(string $revision, int $id, string $event, int $index): void
    {
        if (! $this->snapshot || $this->expires <= time() || $this->needsAuth() || $this->updating || $this->liveOpen || $this->readError || $this->commentTarget) {
            return;
        }
        $to = $this->gestures?->rows->event($revision, $id, $event, $index);
        if ($to !== null) {
            $this->go($to, $this->gestures->rows->transition($id, $index));
        }
    }

    public function previewSubmenu(string $revision, int $id, string $event, int $index = -1): void
    {
        if (! $this->snapshot || $this->expires <= time() || $this->needsAuth() || $this->updating || $this->liveOpen || $this->readError || $this->commentTarget) {
            return;
        }
        $item = $this->gestures?->submenus->event($revision, $id, $event, $index);
        if ($item !== null) {
            $this->go($item['to'], $item['transition'] ?? null);
        }
    }

    public function previewMotion(string $revision, int $id, string $direction = ''): void
    {
        $to = $this->gestures?->motionDestination($revision, $id, $direction);
        if ($to !== null && ! $this->updating && ! $this->readError) {
            $this->go($to, $this->gestures->transition($id));
        }
    }

    /** Only a deliberate tap on the current validated frame can start playback. */
    public function pressMedia(string $revision, int $id): void
    {
        if (! $this->snapshot || $this->expires <= time() || $this->needsAuth() || $this->updating ||
            $this->liveOpen || $this->readError || $this->commentTarget || ! ($page = $this->currentScreen())) {
            return;
        }
        $operation = (new SuperNativeControls($page))->media($revision, $id);
        if (! $operation) {
            return;
        }
        if ($operation === 'request-notifications') {
            try {
                LocalNotifications::requestPermission();
            } catch (Throwable) {
                Dialog::toast('Notifications are unavailable on this device.');
            }

            return;
        }
        if ($operation === 'pause' || $operation === 'resume' || $operation === 'stop') {
            if ($this->previewAudio) {
                match ($operation) {
                    'pause' => MediaPlayer::pause(),
                    'resume' => MediaPlayer::resume(),
                    'stop' => $this->stopPreviewAudio(),
                };
            }

            return;
        }

        // The renderer verifies the kind, public UUID and revision. Avoid
        // forwarding a bearer token or accepting a URL from the app's data.
        [$kind, $uuid, $version] = explode('/', $operation);
        $url = "https://app.supernative.app/a/{$uuid}?v={$version}";
        $this->stopPreviewAudio();
        if ($kind === 'audio') {
            $started = $this->previewAudio = MediaPlayer::play($url);
        } else {
            $started = MediaPlayer::present($url);
        }
        if (! $started) {
            Dialog::toast('Jump could not play this file.');
        }
    }

    private function stopPreviewAudio(): void
    {
        if ($this->previewAudio) {
            $this->previewAudio = false;
            MediaPlayer::stop();
        }
    }

    public function searchPreview(string $revision, string $query): void
    {
        if (! $this->snapshot || $this->expires <= time() || $this->needsAuth() || $this->updating ||
            $this->liveOpen || $this->readError || $this->commentTarget || ! ($page = $this->currentScreen())) {
            return;
        }
        if (! isset($page['nodes'][0]['top_bar']['options']['search-placeholder']) ||
            (new SuperNativeControls($page))->revision !== $revision) {
            return;
        }
        $this->previewValues[$revision]['bar-query'] = mb_substr(trim($query), 0, 200);
        if (count($this->previewValues) > 30) {
            array_shift($this->previewValues);
        }
    }

    public function changePreview(string $revision, int $id, mixed $value): void
    {
        $this->updatePreviewControl($revision, $id, $value, false);
    }

    private function updatePreviewControl(string $revision, int $id, mixed $value, bool $tap): void
    {
        if (! $this->snapshot || $this->expires <= time() || $this->needsAuth() || $this->updating ||
            $this->liveOpen || $this->readError || $this->commentTarget || ! ($page = $this->currentScreen())) {
            return;
        }
        $controls = new SuperNativeControls($page, $this->previewValues + ['drafts' => $this->drafts]);
        if (($values = $controls->update($revision, $id, $value, $tap)) !== null) {
            $this->previewValues[$revision] = $values;
            if ($this->drafts && ($change = $controls->change($id))) {
                $this->drafts = $change + $this->drafts;
                SuperNativeLibrary::sync($this->drafts);
                SuperNativeDrafts::save($this->snapshot, $this->drafts);
            }
            if (count($this->previewValues) > 30) {
                array_shift($this->previewValues);
            }
        }
    }

    public function openAction(int $id): void
    {
        if (! $this->liveSession() || $this->commentTarget || $this->editing || $this->logoutTarget || ! isset($this->frame->actions[$id])) {
            return;
        }
        if ($this->frame->actions[$id]['method'] === 'LOGOUT') {
            $this->requestLogout();

            return;
        }
        $this->liveOpen = true;
        $this->editing = [
            'path' => $this->current, 'name' => $this->frame->screen['name'],
            'account' => $this->frame->account, 'action' => $this->frame->actions[$id],
        ];
        $this->inputs = (new SuperNativeControls($this->frame->screen, $this->previewValues))->draft($this->editing['action']['fields']);
        // Only the trusted relay can grant a sandbox and only the playground
        // handler may opt a low-risk action in. Keep the same validated write path.
        $action = $this->editing['action'];
        if (($this->snapshot['playground'] ?? false) === true && ($action['direct'] ?? false) === true
            && $action['method'] === 'POST' && ($action['fields'] === [] ||
                (count($action['fields']) === 1 && $action['fields'][0]['type'] === 'text' && trim($this->inputs[0] ?? '') !== ''))) {
            $this->reviewAction();
            if ($this->review !== null) {
                $this->sendAction();
            }
        } elseif ($action['method'] !== 'PHOTO' && ! $action['fields']) {
            $this->reviewAction();
        }
    }

    private function sameTarget(): bool
    {
        return $this->editing && $this->frame && $this->editing['path'] === $this->current
            && $this->editing['account'] === $this->frame->account && $this->editing['name'] === $this->frame->screen['name']
            && $this->editing['action'] === ($this->frame->actions[$this->editing['action']['id']] ?? null);
    }

    public function liveInput(int $index, string|bool $value): void
    {
        if ($this->writeBlocked || $this->review !== null || ! isset($this->editing['action']['fields'][$index])) {
            return;
        }
        $this->inputs[$index] = is_bool($value) ? ($value ? '1' : '0') : $value;
        $this->writeError = null;
    }

    public function reviewAction(): void
    {
        if (! $this->liveSession() || ! $this->sameTarget() || $this->writeBlocked || $this->review !== null || $this->editing['action']['method'] === 'PHOTO') {
            return;
        }
        try {
            $this->review = $this->frame->review($this->editing['action']['id'], $this->inputs);
            $this->writeError = null;
        } catch (InvalidArgumentException $e) {
            $this->writeError = $e->getMessage();
        }
    }

    public function editAction(): void
    {
        if (! $this->writeBlocked) {
            $this->review = null;
            $this->writeError = null;
        }
    }

    public function sendAction(): void
    {
        if (! $this->liveSession() || ! $this->sameTarget() || $this->writeBlocked || $this->review === null || $this->editing['action']['method'] === 'PHOTO') {
            return;
        }
        $action = $this->editing['action'];
        if (($this->writeAttempt['values'] ?? null) !== $this->review) {
            $this->writeAttempt = ['id' => (string) Str::uuid(), 'values' => $this->review];
        }
        $this->writeBlocked = true;
        try {
            $response = self::request($this->token)->post(self::BASE.'/action', [
                'screen' => $this->editing['path'],
                'action_id' => $action['id'],
                'revision' => $action['revision'],
                'values' => (object) $this->review,
                'request_id' => $this->writeAttempt['id'],
            ]);
            if ($response->successful() && $response->json('saved') === true) {
                if ($this->frame && $this->previewValues) {
                    $revision = (new SuperNativeControls($this->frame->screen))->revision;
                    foreach ($action['fields'] as $field) {
                        unset($this->previewValues[$revision][substr(hash('sha256', 'form.'.$field['name']), 0, 16)]);
                    }
                }
                $this->closeLive();
                if (($this->snapshot['playground'] ?? false) !== true || ($action['direct'] ?? false) !== true) {
                    $this->showSaved();
                }
                $before = $this->frame?->screen;
                $this->loadLive();
                if ($before && $this->frame && ! $this->readError) {
                    SuperNativeMotion::reveal($before, $this->frame->screen);
                }

                return;
            }
            if (in_array($response->status(), [401, 404, 410], true)) {
                $this->endPreview();

                return;
            }
            if ($response->status() === 403 && $this->authHost !== null) {
                $this->reloadAccount(true);

                return;
            }
            if (in_array($response->status(), [403, 409], true)) {
                $this->closeLive();
                $this->frame = null;
                $this->readError = $response->status() === 403
                    ? 'Sign in to the app in SuperNative, then scan a new live preview code.'
                    : 'This action changed or its result is uncertain. Refresh to check your data.';

                return;
            }
            $this->writeBlocked = false;
            $this->writeError = match ($response->status()) {
                422 => 'The app rejected the change. Check your entries and try again.',
                429 => 'Too many requests. Wait a minute before trying again.',
                default => 'Couldn’t confirm the change. Check your live data before trying again.',
            };
        } catch (Throwable) {
            $this->writeBlocked = false;
            $this->writeError = 'Couldn’t confirm the change. Check your live data before trying again.';
        }
    }

    private function currentScreen(): array
    {
        if ($this->frame) {
            return $this->frame->screen;
        }

        return array_find($this->snapshot['screens'] ?? [], fn ($screen) => $screen['path'] === $this->current) ?? [];
    }

    private function screenName(): string
    {
        return $this->needsAuth() ? self::AUTH_PAGES[$this->authMode] : trim($this->currentScreen()['name'] ?? '');
    }

    public function openComment(): void
    {
        if ($this->navigationRead !== null || $this->updating || $this->needsAuth() || $this->sendingComment || $this->commentTarget !== null || $this->liveOpen || $this->readError || ! $this->snapshot || ! $this->token) {
            return;
        }
        if ($this->expires <= time()) {
            $this->endPreview();

            return;
        }
        // Freeze the identity and image before the sheet and keyboard appear.
        // A later refresh may rename or remove this screen while the user types.
        $this->commentTarget = [
            'path' => $this->current,
            'name' => $this->screenName() ?: 'Current screen',
        ];
        $this->sentUntil = 0;
        $this->comment = '';
        $this->includeScreenshot = false;
        try {
            $this->screenshot = JumpClient::capturePreview();
        } catch (Throwable) {
            // Missing capture support must not prevent a text-only comment.
            $this->screenshot = null;
        }
    }

    private function screenRemoved(): void
    {
        $this->screenUnavailable = true;
        $this->commentError = 'This screen is no longer available. Copy your comment before closing.';
        $this->screenshot = null;
        $this->includeScreenshot = false;
    }

    public function closeComment(): void
    {
        if ($this->sendingComment) {
            return;
        }
        $this->commentTarget = $this->attempt = null;
        $this->comment = '';
        $this->commentError = $this->screenshot = null;
        $this->screenUnavailable = $this->includeScreenshot = false;
    }

    public function sendComment(): void
    {
        if (! $this->commentTarget || ! $this->token || $this->screenUnavailable || $this->sendingComment || $this->updating || $this->needsAuth()
            || $this->commentTarget['path'] !== $this->current) {
            return;
        }
        if ($this->expires <= time()) {
            $this->endPreview();

            return;
        }
        $text = trim($this->comment);
        if ($text === '' || mb_strlen($text) > 1000) {
            $this->commentError = 'Enter a comment of 1–1,000 characters.';

            return;
        }
        if ($this->includeScreenshot && $this->screenshot === null) {
            $this->includeScreenshot = false;
            $this->commentError = 'Screenshot unavailable. Send a text comment instead.';

            return;
        }

        // A lost response is ambiguous. Repeat an unchanged submission with the
        // same ID, even if a newer version of the preview has since arrived.
        $signature = hash('sha256', ($this->includeScreenshot ? '1' : '0').$text);
        if (($this->attempt['signature'] ?? null) !== $signature) {
            $this->attempt = ['signature' => $signature, 'id' => (string) Str::uuid()];
        }
        $this->sendingComment = true;
        $this->commentError = null;

        // Let the sheet paint while the upload runs. Freeze the target and
        // only pass image bytes to the worker when the user opted in.
        $token = $this->token;
        $screenshot = $this->includeScreenshot ? $this->screenshot : null;
        $fields = [
            'intent' => 'edit',
            'screen' => $this->commentTarget['path'],
            'comment' => $text,
            'request_id' => $this->attempt['id'],
        ];

        try {
            $this->async(static function () use ($token, $screenshot, $fields): array {
                $request = self::request($token)->asMultipart();
                if ($screenshot !== null) {
                    $request->attach('screenshot', $screenshot, 'preview.jpg', ['Content-Type' => 'image/jpeg']);
                }
                $response = $request->post(self::BASE.'/feedback', $fields);

                return [
                    'status' => $response->successful() && ! is_array($response->json()) ? 0 : $response->status(),
                    'edit' => $response->json('edit') === true,
                ];
            })->timeout(20)
                ->finished(fn (array $result) => $this->finishComment($result['status'], $result['edit']))
                ->failed(fn () => $this->finishComment(0))
                ->start();
        } catch (Throwable) {
            $this->finishComment(0);
        }
    }

    private function finishComment(int $status, bool $edit = false): void
    {
        if (! $this->sendingComment || ! $this->attempt) {
            return;
        }
        $this->sendingComment = false;

        if (in_array($status, [200, 201], true)) {
            $this->editSent = $edit;
            if ($this->editSent) {
                $this->pendingEdits[$this->current] = $this->attempt['id'];
                $this->editResult = null;
            }
            $this->closeComment();
            $this->sentUntil = time() + 5;

            return;
        }
        if ($status === 403 && $this->authHost !== null) {
            $this->reloadAccount(true);

            return;
        }
        if (in_array($status, [401, 403, 404, 410], true)) {
            $this->endPreview();

            return;
        }
        if ($status === 409) {
            // A builder edit can start between the last poll and the tap.
            // Only a new complete snapshot can confirm actual removal.
            $this->nextRelay = 0;
            $this->refreshPreview();
            if ($this->commentTarget && ! $this->screenUnavailable && ! $this->updating) {
                $this->commentError = 'Couldn’t confirm this comment. Check SuperNative before trying again.';
            }

            return;
        }
        $this->commentError = match ($status) {
            402 => 'This edit needs more SuperNative credits. Your comment is still here.',
            422 => 'Check your comment and attachment, then try again.',
            429 => 'Too many comments. Wait a minute and try again.',
            default => 'Couldn’t confirm delivery. Try sending again.',
        };
    }

    private function clearAccountContent(): void
    {
        $this->pages = null;
        $this->pageRequest = $this->pageRead = $this->prefetched = null;
        $this->dataVersion = null;
        $this->dataChanged = false;
        $this->nextRelay = $this->retryLiveAt = $this->liveFailures = $this->unchanged = $this->missed = 0;
        $this->navigationRead = null;
        $this->stopPreviewAudio();
        $this->previewValues = [];
        $this->appearanceOverride = $this->menuRow = null;
        $this->confirmDelete = false;
        $this->pluginState = [];
        $this->previewTick = 0;
        $this->drafts = [];
        $this->gestures = null;
        $this->toolsOpen = false;
        $this->notifiedEdit = null;
        $this->pendingEdits = [];
        $this->editResult = null;
        $this->closeLive();
        $this->frame = $this->readError = null;
        $this->savedUntil = 0;
        $this->saveAlert = null;
        $this->sendingComment = false;
        $this->closeComment();
        $this->sentUntil = 0;
        $this->current = '';
        $this->updating = false;
        $this->history = [];
    }

    // Native fields and ghost buttons read the platform theme. Leave Jump's
    // PHP tokens intact so every preview starts from the original shell.
    private function applyNativePalette(array $colors, bool $force = false): void
    {
        if ((! $force && $colors === $this->nativePalette) || ! function_exists('nativephp_call')) {
            return;
        }

        $theme = Theme::all();
        $theme += ['font-family' => 'System'];
        foreach (['light', 'dark'] as $mode) {
            $theme[$mode] = array_replace($theme[$mode] ?? [], $colors[$mode] ?? []);
        }
        $theme = array_replace($theme, array_diff_key($colors, ['light' => true, 'dark' => true]));
        nativephp_call('NativeUI.Theme.Set', json_encode($theme, JSON_THROW_ON_ERROR));
        $this->nativePalette = $colors;
    }

    /** With no specific failure, show the normal end-of-session reconnect instructions. */
    private function endPreview(?string $message = null): void
    {
        $this->applyNativePalette([]);
        $this->clearAccountContent();
        $this->resetAuthForm();
        $this->lastSimulatorVisit = null;
        $this->reconnectScan = null;
        $this->appearanceOverride = null;
        $this->resetDevice();
        $this->authHost = $this->token = $this->etag = $this->snapshot = null;
        $this->message = $message;
    }

    public function scan(): void
    {
        if ($this->token !== null || $this->snapshot !== null) {
            return;
        }

        // Some native dismissals send no cancellation event. A new tap supersedes the old scan.
        $this->reconnectScan = 'reconnect-'.Str::uuid();
        JumpCode::scan($this->reconnectScan);
    }

    #[On(ScannerCancelled::class)]
    public function scanCancelled(?string $id = null, ?string $reason = null): void
    {
        if ($this->reconnectScan !== null && $this->reconnectScan === $id) {
            $this->reconnectScan = null;
            if ($reason === 'permission_denied') {
                $this->message = 'Allow camera access in Settings, then scan a new QR code.';
            }
        }
    }

    #[On(CodeScanned::class)]
    public function reconnect(string $data, ?string $id = null): void
    {
        if ($this->reconnectScan === null || $id !== $this->reconnectScan) {
            return;
        }
        $this->reconnectScan = null;
        $code = JumpCode::parse($data);
        if (! $code) {
            $this->message = 'That code didn’t work. Scan a new SuperNative or local Jump QR code.';

            return;
        }

        if (isset($code['project'])) {
            $this->replace('/jump/preview/'.$code['project']);

            return;
        }

        if (isset($code['ticket'])) {
            // Remount with fresh session state, keeping tickets out of URLs and Back history.
            app()->instance('jump.pending-supernative', $code['ticket']);
            $this->replace('/supernative');

            return;
        }

        app()->instance('jump.pending-local', $code);
        $this->leavePreview();
    }

    public function leavePreview(): void
    {
        // Keep the actual preview in the outgoing frame until it slides away.
        $this->back(Transition::SlideToBottom);
        $this->endPreview();
    }

    public function unmount(): void
    {
        $this->endPreview();
        parent::unmount();
    }

    public function render(): View
    {
        $bar = $this->needsAuth() || $this->readError ? null : ($this->currentScreen()['nodes'][0]['top_bar'] ?? null);

        $data = $this->previewData();
        if (($data['designControls'] ?? false) && ! isset($data['nativeTheme']) && ($data['theme'] ?? []) !== $this->nativePalette) {
            $this->applyNativePalette(SuperNativeRenderer::validate($data));
        }

        $loading = $this->navigationRead !== null || ($this->pages && ! $this->readError && isset($this->currentScreen()['deferred']));
        $ready = ! $loading && ! $this->needsAuth() && ! $this->readError && $this->snapshot;
        $enter = $ready && $this->motionPath !== $this->current && ($data['listEntry'] ?? '') !== 'Off';
        $this->motionPath = $ready ? $this->current : null;
        $success = $this->saveEntrance && $this->saveAlert && ($data['saveEffect'] ?? '') !== 'Off';
        $this->saveEntrance = false;

        return view($this->snapshot === null ? 'native.supernative-status' : 'native.supernative', [
            'connecting' => $this->token !== null,
            'loadingScreen' => $loading, 'entering' => $enter, 'success' => $success,
            'nativeBar' => $bar,
            'toolsOpen' => $this->toolsOpen,
            ...$this->authView(),
            'photoPath' => $this->photoPath, 'photoBusy' => $this->photoBusy(),
            'data' => $data, 'path' => $this->current, 'previewValues' => $this->previewValues + ['entering' => $enter, 'drafts' => $this->drafts, 'menuRow' => $this->menuRow, 'confirmDelete' => $this->confirmDelete, 'previewTick' => $this->previewTick, 'plugins' => $this->pluginState],
            'previewGestures' => $this->gestures ??= new SuperNativeGestures,
            'updating' => $this->updating, 'screenName' => $this->screenName(), 'sendingComment' => $this->sendingComment,
            'showEditProgress' => $this->updating && ! $this->editProgressHidden && ! $this->commentTarget
                && ! $this->liveOpen && ! $this->needsAuth() && ! $this->readError,
            'reconnecting' => $this->missed > 0,
            'message' => $this->message, 'canGoBack' => (bool) $this->history,
            'commentTarget' => $this->commentTarget, 'hasScreenshot' => $this->screenshot !== null,
            'commentError' => $this->commentError, 'screenUnavailable' => $this->screenUnavailable,
            'commentSent' => $this->sentUntil > time(),
            'editSent' => $this->editSent,
            'editResult' => $this->liveOpen || $this->commentTarget || $this->needsAuth() || $this->readError || $this->updating
                ? null : $this->editResult,
            'frame' => $this->frame, 'liveOpen' => $this->liveOpen, 'readError' => $this->readError,
            'editing' => $this->editing, 'inputs' => $this->inputs, 'review' => $this->review,
            'writeError' => $this->writeError, 'writeBlocked' => $this->writeBlocked,
            'saveAlert' => $this->saveAlert,
            'saved' => $this->savedUntil > time(),
        ]);
    }
}
