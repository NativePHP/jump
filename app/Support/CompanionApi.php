<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;
use Native\Mobile\Facades\SecureStorage;
use RuntimeException;

final class CompanionApi
{
    public const HOST = 'https://app.supernative.app/jump';

    public const KEY = 'jump.companion.token';

    public const FLOW = 'jump.companion.signin';

    public static function start(?string $project, bool $review): string
    {
        $state = self::encode(random_bytes(32));
        $verifier = self::encode(random_bytes(32));
        $flow = compact('state', 'verifier', 'project', 'review') + ['until' => time() + 900];
        SecureStorage::delete('jump.companion.pair');
        if (! SecureStorage::set(self::FLOW, json_encode($flow, JSON_THROW_ON_ERROR))) {
            throw new RuntimeException('Unlock this phone to sign in.');
        }

        return 'https://studio.supernative.app/jump/sign-in?'.http_build_query([
            'state' => $state, 'code_challenge' => self::encode(hash('sha256', $verifier, true)),
        ]);
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function finish(string $callback): ?array
    {
        $flow = json_decode(SecureStorage::get(self::FLOW) ?? '', true);
        if (! is_array($flow) || ($flow['until'] ?? 0) <= time()) {
            SecureStorage::delete(self::FLOW);
            throw new RuntimeException('Sign-in expired. Start again in Jump.');
        }
        if (! preg_match('/^([a-zA-Z0-9_-]{43})\.(cancel|[a-zA-Z0-9]{64})$/D', $callback, $parts)
            || ! hash_equals($flow['state'], $parts[1])) {
            throw new RuntimeException('This sign-in belongs to a different request. Start again in Jump.');
        }

        SecureStorage::delete(self::FLOW);
        if ($parts[2] === 'cancel') {
            return null;
        }

        $response = Http::acceptJson()->withoutRedirecting()->timeout(15)->post(self::HOST.'/exchange', [
            'code' => $parts[2], 'code_verifier' => $flow['verifier'],
        ]);
        $token = $response->json('token');
        if (! $response->ok() || ! is_string($token) || ! preg_match('/^[1-9][0-9]*\|[A-Za-z0-9_-]{40,200}$/D', $token)) {
            throw new RuntimeException('Could not finish sign-in. Start again in Jump.');
        }
        if (! SecureStorage::set(self::KEY, $token)) {
            Http::acceptJson()->withoutRedirecting()->timeout(8)->withToken($token)->delete(self::HOST.'/account');
            throw new RuntimeException('Unlock this phone to save your sign-in.');
        }

        return ['project' => $flow['project'], 'review' => $flow['review']];
    }

    public static function account(int $page): ?array
    {
        return SecureStorage::get(self::KEY) ? self::call('GET', '', ['page' => $page]) : null;
    }

    public static function call(string $method, string $path = '', array $data = []): array
    {
        $token = SecureStorage::get(self::KEY);
        if (! $token) {
            throw new RuntimeException('Sign in to SuperNative to continue.', 401);
        }
        $response = Http::acceptJson()->withoutRedirecting()->connectTimeout(6)->timeout($method === 'GET' ? 12 : 95)
            ->withToken($token)->send($method, self::HOST.'/account'.$path, [$method === 'GET' ? 'query' : 'json' => $data]);
        if ($response->status() === 401) {
            SecureStorage::delete(self::KEY);
            throw new RuntimeException('Reconnect this phone to SuperNative.', 401);
        }
        if (! $response->successful() || ! is_array($response->json())) {
            throw new RuntimeException(match ($response->status()) {
                402,409,422 => mb_substr((string) ($response->json('message') ?: 'Refresh and try again.'), 0, 300),
                403,404 => 'This app is unavailable to this account.',
                429 => 'Please wait a moment and try again.',
                default => 'Could not confirm the result. Check your apps before retrying.',
            });
        }

        return $response->json();
    }

    public static function logout(): void
    {
        self::call('DELETE');
        SecureStorage::delete(self::KEY);
        SecureStorage::delete(self::FLOW);
    }
}
