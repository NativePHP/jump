<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

final class SuperNativeDrafts
{
    private static function key(array $data): ?string
    {
        $scope = $data['draft_scope'] ?? null;

        return empty($data['live']) && empty($data['auth']) && is_string($scope) && preg_match('/^[a-f0-9]{64}$/D', $scope) ? 'sn:import:'.$scope : null;
    }

    public static function restore(array $data): array
    {
        if (! ($key = self::key($data))) {
            return [];
        }
        try {
            $raw = Cache::store('preview_drafts')->get($key) ?? Cache::store('file')->get($key);
            $saved = is_string($raw) ? json_decode(Crypt::decryptString($raw), true, 8) : [];
        } catch (\Throwable) {
            $saved = [];
        }
        // Model definitions live outside the page LRU. Never load a screen just to initialize its state.
        foreach ($data['models'] ?? [] as $group) {
            $nodes = [];
            foreach ($group as $control) {
                SuperNativeControls::check($control);
                $nodes[] = ['control' => $control];
            }
            $data['screens'][] = ['path' => '', 'nodes' => $nodes];
        }
        $result = [];
        foreach ($data['screens'] as $screen) {
            $controls = new SuperNativeControls($screen);
            $result += $controls->defaults(is_array($saved) ? $saved : []);
        }

        if (! empty($data['library'])) {
            $base = [];
            foreach ($data['screens'] as $screen) {
                $base += (new SuperNativeControls($screen))->defaults([]);
            }

            return array_diff_key($result, array_flip($data['library']['keys'])) + SuperNativeLibrary::restore($data, $saved['library'] ?? [], $base);
        }

        return $result;
    }

    public static function save(array $data, array $drafts): void
    {
        if (! ($key = self::key($data))) {
            return;
        }
        SuperNativeLibrary::sync($drafts);
        try {
            if (Cache::store('preview_drafts')->put($key, Crypt::encryptString(json_encode($drafts, JSON_THROW_ON_ERROR)), now()->addDays(30))) {
                Cache::store('file')->forget($key);
            }
        } catch (\Throwable) {
            // An unavailable device cache should leave the in-session editor usable.
        }
    }
}
