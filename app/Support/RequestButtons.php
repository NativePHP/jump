<?php

namespace App\Support;

use Native\Mobile\Edge\NativeComponent;

/** Only actions bound by the current screen can be started by a button ID. */
final class RequestButtons
{
    private static int $sequence = 0;

    /** @var array<int, array{string, array, ?string}> */
    private array $actions = [];

    private array $ids = [];

    private array $previousIds = [];

    private ?array $pending = null;

    public function beginFrame(): void
    {
        $this->previousIds = $this->ids;
        $this->ids = [];
        $this->actions = [];
    }

    public function bind(string $method, mixed ...$args): ?string
    {
        return $this->bindAt(null, $method, ...$args);
    }

    public function bindAt(?string $slot, string $method, mixed ...$args): ?string
    {
        if ($this->busy()) {
            return null;
        }

        // Stable across ordinary redraws. Retire the old IDs on every request
        // so a second tap already queued by the OS cannot replay a write.
        $key = serialize([$method, $args, $slot]);
        $id = $this->ids[$key] = $this->previousIds[$key] ?? ++self::$sequence;
        $this->actions[$id] = [$method, $args, $slot];

        return "requestButton({$id})";
    }

    public function loading(string $method, mixed ...$args): bool
    {
        return $this->pending === [$method, $args, null];
    }

    public function loadingAt(string $slot): bool
    {
        return ($this->pending[2] ?? null) === $slot;
    }

    public function busy(): bool
    {
        return $this->pending !== null;
    }

    public function start(NativeComponent $screen, int $id): void
    {
        if ($this->busy() || ! isset($this->actions[$id])) {
            return;
        }

        $this->pending = $this->actions[$id];
        $this->actions = $this->ids = $this->previousIds = [];
        RequestButtonLoop::instance()->schedule($screen, $this);
    }

    public function run(NativeComponent $screen): void
    {
        [$method, $args] = $this->pending;
        try {
            $screen->__invokeInteraction($method, $args);
        } finally {
            $this->pending = null;
        }
    }
}
