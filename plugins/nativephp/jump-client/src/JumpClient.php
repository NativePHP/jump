<?php

namespace NativePHP\JumpClient;

/**
 * Jump session client.
 *
 * Connects the app to a `php artisan native:jump` dev server and renders the
 * developer's app in place (streamed native UI, or a forwarded WebView app).
 * A 3-finger swipe-right exits the session back to the local app.
 */
class JumpClient
{
    /**
     * JPEG of the visible preview on this phone. Capture is optional, including
     * on shells without the iOS bridge. The caller controls any upload.
     */
    public function capturePreview(): ?string
    {
        try {
            if (! function_exists('nativephp_can') || ! nativephp_can('JumpClient.CapturePreview')) {
                return null;
            }

            $json = nativephp_call('JumpClient.CapturePreview', '{}');
            $encoded = is_string($json) ? (json_decode($json, true, 4)['jpeg'] ?? null) : null;
            if (! is_string($encoded) || strlen($encoded) > 4 * intdiv(1048576 + 2, 3)) {
                return null;
            }

            $bytes = base64_decode($encoded, true);
            if ($bytes === false || strlen($bytes) > 1048576
                || ! str_starts_with($bytes, "\xff\xd8\xff") || ! str_ends_with($bytes, "\xff\xd9")) {
                return null;
            }

            $size = @getimagesizefromstring($bytes);
            if (! $size || $size[2] !== IMAGETYPE_JPEG || min($size[0], $size[1]) < 1 || max($size[0], $size[1]) > 1600) {
                return null;
            }

            return $bytes;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The hardware model of this iPhone or iPad, like `iPhone18,1`. Null on
     * Android, where Device::getInfo() already has the model, and on shells
     * from before this bridge function.
     */
    public function deviceModel(): ?string
    {
        if (! function_exists('nativephp_can') || ! nativephp_can('JumpClient.DeviceModel')) {
            return null;
        }

        $json = nativephp_call('JumpClient.DeviceModel', '{}');
        $model = is_string($json) ? (json_decode($json, true, 4)['model'] ?? null) : null;

        return is_string($model) && $model !== '' ? $model : null;
    }

    /**
     * Connect to a dev server.
     *
     * Hands the host/port to the native relay, which fetches `/jump/info`,
     * opens the bridge WebSocket and takes over the screen with the remote
     * app until the session ends or the user swipes out.
     */
    public function connect(string $host, string|int $port): void
    {
        if (function_exists('nativephp_call')) {
            nativephp_call('JumpClient.Connect', json_encode([
                'host' => $host,
                'port' => (string) $port,
            ]));
        }
    }
}
