<?php

namespace App\Support;

/** Preview-only NativeUI tokens. A manifest cannot provide executable font files or paths. */
final class ImportedTheme
{
    public static function resolve(array $colors, mixed $theme): array
    {
        if (! is_array($theme)) {
            return $colors;
        }
        foreach (['light', 'dark'] as $mode) {
            if (! is_array($theme[$mode] ?? null) || count($theme[$mode]) > 64) {
                continue;
            }
            foreach ($theme[$mode] as $key => $value) {
                if (preg_match('/^[a-z-]{1,64}$/D', (string) $key) && is_string($value) && preg_match('/^#[a-f0-9]{6}([a-f0-9]{2})?$/iD', $value)) {
                    $colors[$mode][$key] = $value;
                }
            }
        }
        foreach (explode(' ', 'radius-sm radius-md radius-lg radius-full font-sm font-md font-lg font-xl') as $key) {
            $value = $theme[$key] ?? null;
            $radius = str_starts_with($key, 'radius');
            if ((is_int($value) || is_float($value)) && $value >= ($radius ? 0 : 1) && $value <= ($radius ? 9999 : 128)) {
                $colors[$key] = $value;
            }
        }
        $aliases = $theme['fonts'] ?? [];
        if (is_array($aliases) && count($aliases) <= 32) {
            foreach ($aliases as $key => $name) {
                if (preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{0,63}$/D', (string) $key) && self::font($name)) {
                    $colors['fonts'][$key] = $name;
                }
            }
        }
        $family = $colors['fonts']['default'] ?? $theme['font-family'] ?? null;
        if (self::font($family)) {
            $colors['font-family'] = $family;
        }

        return $colors;
    }

    private static function font(mixed $name): bool
    {
        return is_string($name) && preg_match('/^[a-zA-Z0-9_-]{1,80}$/D', $name);
    }
}
