<?php

declare(strict_types=1);

namespace App\Support;

use Native\Mobile\Edge\SharedValue;

/** One preview's native bindings. Only local IDs and event names enter callbacks. */
final class SuperNativeGestures
{
    public readonly SuperNativeScrolling $scrolling;

    public readonly SuperNativeRowActions $rows;

    public readonly SuperNativeSubmenus $submenus;

    public readonly SuperNativeSamples $samples;

    public function __construct()
    {
        $this->scrolling = new SuperNativeScrolling;
        $this->rows = new SuperNativeRowActions;
        $this->submenus = new SuperNativeSubmenus;
        $this->samples = new SuperNativeSamples;
    }

    private string $revision = '';

    private array $targets = [];

    private array $bindings = [];

    public function begin(string $revision, ?SuperNativeLive $frame): void
    {
        // A refreshed action can have the same numeric id but a new target.
        if ($frame) {
            $revision = substr(hash('sha256', serialize([$revision, $frame->account, $frame->actions])), 0, 16);
        }
        if ($this->revision !== $revision) {
            $this->bindings = [];
            $this->revision = $revision;
        }
        $this->targets = [];
        $this->scrolling->begin($revision);
        $this->rows->begin($revision);
        $this->submenus->begin($revision);
    }

    /** Keep pans and zoom stable across the two-second preview poll. */
    public function attributes(array $gestures, bool $tappable, ?string $transition = null): array
    {
        $id = count($this->targets) + 1;
        $this->targets[$id] = $gestures + ['transition' => $transition];
        $args = "'{$this->revision}', {$id}";
        $attrs = ['ref' => 'preview-gesture-'.$id, 'morph' => 'none'];
        foreach (['double_tap' => '_doubleTap', 'long_press' => '_longPress'] as $event => $attribute) {
            // Native zoom observes the touches simultaneously. A tappable image
            // also needs the double-tap recognizer to defer its single tap.
            if (isset($gestures[$event]) && ($gestures[$event] !== 'zoom' || $tappable)) {
                $attrs[$attribute] = "previewGesture({$args}, '{$event}')";
            }
        }

        if (($gestures['double_tap'] ?? null) === 'zoom') {
            $attrs['_doubleTap.zoom'] = 2;
        }
        if (isset($attrs['_doubleTap.zoom']) || ($gestures['zoom'] ?? false)) {
            $attrs += $this->bindings[$id] ??= [
                'zoom' => SharedValue::make(1.0), 'zoom-min' => 1, 'zoom-max' => 4,
                'pan-x' => SharedValue::make(), 'pan-y' => SharedValue::make(), 'bounded' => true,
            ];
        } elseif (isset($gestures['swipe_left']) || isset($gestures['swipe_right'])) {
            $attrs += $this->bindings[$id] ??= ['pan-x' => SharedValue::make()];
            $attrs['_dragEnd'] = "previewGesture({$args}, 'drag')";
        }

        return $attrs;
    }

    /** Shared values survive polling until the frame or account changes. */
    public function motion(array $drag, ?string $transition = null): array
    {
        $id = count($this->targets) + 1;
        $this->targets[$id] = ['motion' => $drag, 'transition' => $transition];
        $handler = "previewMotion('{$this->revision}', {$id})";
        $axis = $drag['axis'];
        if ($axis === 'swipe') {
            return ['_swipe' => $handler, 'swipe-fingers' => $drag['fingers']];
        }
        $attrs = $this->bindings[$id] ??= ['pan-'.$axis => SharedValue::make()];

        return $attrs + (isset($drag['snap']) ? ['snap-'.$axis => $drag['snap']] : ['trigger-'.$axis => $drag['trigger'], '_trigger' => $handler]);
    }

    public function transition(int $id): ?string
    {
        return $this->targets[$id]['transition'] ?? null;
    }

    public function motionDestination(string $revision, int $id, string $direction): ?string
    {
        $drag = $this->targets[$id]['motion'] ?? null;
        if ($this->revision !== $revision || ! $drag || ($drag['direction'] ?? '') !== $direction) {
            return null;
        }

        return $drag['to'] ?? null;
    }

    public function destination(string $revision, int $id, string $event, float $x, float $y): ?string
    {
        if ($this->revision !== $revision || ! isset($this->targets[$id])) {
            return null;
        }
        if ($event === 'drag') {
            if (! isset($this->targets[$id]['swipe_left']) && ! isset($this->targets[$id]['swipe_right'])) {
                return null;
            }
            // Re-seed this card at rest, including a cancelled or short drag.
            unset($this->bindings[$id]);
            if (! is_finite($x) || ! is_finite($y) || abs($x) < 72 || abs($x) <= abs($y)) {
                return null;
            }
            $event = $x < 0 ? 'swipe_left' : 'swipe_right';
        } elseif (! in_array($event, ['double_tap', 'long_press'], true)) {
            return null;
        }
        $target = $this->targets[$id][$event] ?? null;

        return $target === 'zoom' ? null : $target;
    }
}
