<?php

namespace App\Support;

use Native\Mobile\Edge\Enums\ActionSource;
use Native\Mobile\Edge\Extensions\RunloopExtensionBase;
use Native\Mobile\Edge\NativeComponent;
use WeakMap;

/** Let EDGE publish the button's busy frame before a synchronous HTTP call. */
final class RequestButtonLoop extends RunloopExtensionBase
{
    private WeakMap $queued;

    private WeakMap $ready;

    private function __construct()
    {
        $this->queued = new WeakMap;
        $this->ready = new WeakMap;
    }

    public static function instance(): self
    {
        static $instance;

        return $instance ??= new self;
    }

    public function schedule(NativeComponent $screen, RequestButtons $buttons): void
    {
        $this->queued[$screen] = $buttons;
    }

    public function endFrame(NativeComponent $root): void
    {
        if (isset($this->queued[$root])) {
            $this->ready[$root] = $this->queued[$root];
            unset($this->queued[$root]);
        }
    }

    public function nextWake(array $tree): ?int
    {
        return isset($this->ready[$tree[0]]) ? 1 : null;
    }

    public function tick(array $tree): bool
    {
        $screen = $tree[0];
        if (! isset($this->ready[$screen])) {
            return false;
        }

        $buttons = $this->ready[$screen];
        unset($this->ready[$screen]);
        $buttons->run($screen);

        return true;
    }

    public function aroundAction(NativeComponent $component, string $method, array $args, ActionSource $source, \Closure $next): mixed
    {
        if ((isset($this->ready[$component]) || isset($this->queued[$component]))
            && in_array($source, [ActionSource::Interaction, ActionSource::Poll], true)) {
            return null;
        }

        return $next();
    }

    public function componentUnmounted(NativeComponent $component): void
    {
        unset($this->queued[$component], $this->ready[$component]);
    }
}
