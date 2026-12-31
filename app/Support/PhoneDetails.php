<?php

declare(strict_types=1);

namespace App\Support;

use Native\Mobile\Facades\Device;
use NativePHP\JumpClient\Facades\JumpClient;

/**
 * What SuperNative learns about this phone when it claims a preview. It
 * describes a kind of phone, so it never includes the device name, which can
 * contain the owner's.
 */
final class PhoneDetails
{
    /** @return array{phone?: array<string, string|bool>} */
    public static function payload(): array
    {
        // Details are a courtesy. A preview must start without them.
        $phone = rescue(self::read(...), [], report: false);

        return $phone === [] ? [] : ['phone' => $phone];
    }

    /** @return array<string, string|bool> */
    private static function read(): array
    {
        $info = json_decode(Device::getInfo() ?? '', true);
        if (! is_array($info) || ! in_array($info['platform'] ?? null, ['ios', 'android'], true)) {
            return [];
        }

        $model = $info['platform'] === 'ios'
            ? rescue(static fn () => JumpClient::deviceModel(), null, report: false)
            : null;

        return array_filter([
            'platform' => $info['platform'],
            'os_version' => $info['osVersion'] ?? null,
            'model' => $model ?? $info['model'] ?? null,
            'simulator' => $info['isVirtual'] ?? null,
            'app_version' => config('nativephp.version'),
        ], static fn (mixed $value) => is_bool($value) || (is_string($value) && $value !== ''));
    }
}
