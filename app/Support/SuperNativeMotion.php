<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;
use Native\Mobile\Edge\Transition;

/** The preview accepts numeric animation settings and resolved links, never handlers. */
final class SuperNativeMotion
{
    private const LIMITS = [
        'press-scale' => [0.5, 1.5],
        'press-opacity' => [0.1, 1],
        'press-translate-y' => [-48, 48],
        'animate-duration' => [100, 30000],
        'animate-delay' => [0, 10000],
        'scale' => [0.5, 1.5],
        'translate-y' => [-128, 128],
        'rotate' => [-360, 360],
    ];

    public static function check(array $node, callable $destination): void
    {
        $motion = $node['motion'];
        if (! is_array($motion) || ! $motion || isset($node['control']) || isset($node['project_media']) || isset($node['top_bar'])) {
            throw new InvalidArgumentException('Invalid preview motion.');
        }
        foreach ($motion as $key => $value) {
            if (isset(self::LIMITS[$key])) {
                [$min, $max] = self::LIMITS[$key];
                if ((! is_int($value) && ! is_float($value)) || ! is_finite($value) || $value < $min || $value > $max) {
                    throw new InvalidArgumentException('Invalid motion value.');
                }

                continue;
            }
            $valid = match ($key) {
                'animate-easing' => in_array($value, ['linear', 'ease-in', 'ease-out', 'ease-in-out'], true),
                'animate-loop', 'animate-layout' => $value === true,
                'ref' => ($node['type'] === 'image' || isset($node['project_image'])) && is_string($value) && preg_match('/^sn-photo-[a-z0-9][a-z0-9_-]{0,39}$/D', $value),
                'drag' => count($motion) === 1 && $node['type'] === 'column' && ! isset($node['gestures'])
                    && is_array($node['children'] ?? null) && count($node['children']) === 1 && ($node['children'][0]['type'] ?? '') === 'column'
                    && is_array($value) && self::validDrag($value, $destination),
                default => false,
            };
            if (! $valid) {
                throw new InvalidArgumentException('Invalid motion setting.');
            }
        }
    }

    private static function validDrag(array $drag, callable $destination): bool
    {
        if (isset($drag['to'])) {
            $destination($drag['to']);
        }
        if (($drag['axis'] ?? '') === 'swipe') {
            return count($drag) === 4 && isset($drag['to'])
                && in_array($drag['direction'] ?? null, ['left', 'right', 'up', 'down'], true)
                && in_array($drag['fingers'] ?? null, [1, 2, 3], true);
        }
        if (! in_array($drag['axis'] ?? null, ['x', 'y'], true)) {
            return false;
        }
        if (isset($drag['trigger'])) {
            return count($drag) === 3 && isset($drag['to']) && is_int($drag['trigger']) && abs($drag['trigger']) >= 8 && abs($drag['trigger']) <= 512;
        }
        $snap = $drag['snap'] ?? null;

        return count($drag) === 2 && is_array($snap) && array_is_list($snap) && count($snap) >= 2 && count($snap) <= 9
            && in_array(0, $snap, true) && array_all($snap, fn ($point) => is_int($point) && abs($point) <= 512)
            && count(array_unique($snap)) === count($snap);
    }

    private static function photos(array $nodes, ?string $destination = null): array
    {
        $photos = [];
        foreach ($nodes as $node) {
            $linked = $destination === null || ($node['to'] ?? null) === $destination;
            if ($linked && isset($node['motion']['ref'])) {
                $photos[] = $node['motion']['ref'];
            }
            if (! empty($node['children'])) {
                array_push($photos, ...self::photos($node['children'], $linked ? null : $destination));
            }
        }

        return $photos;
    }

    public static function paired(array $from, array $to, bool $back): bool
    {
        if ($back) {
            [$from, $to] = [$to, $from];
        }
        if (($from['sharedPhoto'] ?? '') === 'Off' || ($to['sharedPhoto'] ?? '') === 'Off') {
            return false;
        }
        $photos = self::photos($from['nodes'] ?? [], $to['path'] ?? '');

        return $photos && array_intersect($photos, self::photos($to['nodes'] ?? [])) !== [];
    }

    public static function checkTransition(mixed $value): void
    {
        if ($value !== null && (! is_string($value) || Transition::tryFrom($value) === null)) {
            throw new InvalidArgumentException('Invalid preview transition.');
        }
    }

    /** A successful write may replace a tabbed screen with a full-screen panel on the same route. */
    public static function reveal(array $before, array $after): void
    {
        if (! $before || ! $after || $before['path'] !== $after['path'] || empty($before['tabs']) === empty($after['tabs'])) {
            return;
        }
        $opening = empty($after['tabs']);
        $panel = $opening ? $after : $before;
        if (self::hasLoop($panel['nodes'])) {
            self::transition($before, $after, ! $opening, $opening ? Transition::ScaleFromCenter->value : Transition::Fade->value);
        }
    }

    private static function hasLoop(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if (($node['motion']['animate-loop'] ?? false) === true || self::hasLoop($node['children'] ?? [])) {
                return true;
            }
        }

        return false;
    }

    /** Jump changes the frame inside one route. Stage the same native swap as NativeRouter. */
    public static function transition(array $from, array $to, bool $back, ?string $override = null): void
    {
        // A native bottom sheet already presents and dismisses its own content.
        if (! function_exists('nativephp_call') || ! $from || ! $to || isset($from['sheet']) || isset($to['sheet'])) {
            return;
        }
        $effect = Transition::tryFrom($override ?? '');
        if ($effect === Transition::Morph && (($from['sharedPhoto'] ?? '') === 'Off' || ($to['sharedPhoto'] ?? '') === 'Off')) {
            $effect = Transition::Fade;
        }
        if ($effect === null && self::paired($from, $to, $back)) {
            $effect = Transition::Morph;
        }
        $effect ??= $back
            ? Transition::tryFrom($from['exit'] ?? '') ?? Transition::SlideFromLeft
            : Transition::tryFrom($to['enter'] ?? '') ?? (in_array($to['path'], array_column($from['tabs'] ?? [], 'url'), true)
                ? Transition::Fade
                : Transition::SlideFromRight);

        // The system bridge resolves Reduce Motion at the instant of navigation.
        nativephp_call('NativeUI.Transition.Set', json_encode(['type' => $effect->value], JSON_THROW_ON_ERROR));
    }
}
