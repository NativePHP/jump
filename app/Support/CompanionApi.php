<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;
use Native\Mobile\Facades\SecureStorage;
use RuntimeException;

final class CompanionApi
{
    public const HOST = 'https://app.supernative.app/jump';

    public const KEY = 'jump.companion.token';

    public const PAIR = 'jump.companion.pair';

    public static function start(): string
    {
        $pair = Http::acceptJson()->withoutRedirecting()->timeout(10)->post(self::HOST.'/device')->throw()->json();
        if (! preg_match('/^[0-9]{8}$/D', $pair['code'] ?? '') || ! preg_match('/^[a-zA-Z0-9]{64}$/D', $pair['token'] ?? '')) {
            throw new RuntimeException('Could not start sign-in.');
        }
        if (! SecureStorage::set(self::PAIR, json_encode(['until' => time() + 300] + $pair, JSON_THROW_ON_ERROR))) {
            throw new RuntimeException('Unlock this phone to connect.');
        }

        return $pair['code'];
    }

    public static function pending(): ?array
    {
        $data = json_decode(SecureStorage::get(self::PAIR) ?? '', true);

        return ($data['until'] ?? 0) > time() ? $data : null;
    }

    public static function account(int $page): ?array
    {
        if (SecureStorage::get(self::KEY)) {
            return self::call('GET', '', ['page' => $page]);
        }
        if (! ($pair = self::pending())) {
            return null;
        }
        $response = Http::acceptJson()->withoutRedirecting()->timeout(10)->withToken($pair['token'])->get(self::HOST.'/account');
        if ($response->status() === 401) {
            return null;
        }
        if (! $response->ok() || ! $response->json('team') || ! SecureStorage::set(self::KEY, $pair['token'])) {
            throw new RuntimeException('Could not finish signing in. Try again.');
        }
        SecureStorage::delete(self::PAIR);

        return $response->json();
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
        SecureStorage::delete(self::PAIR);
    }
}
