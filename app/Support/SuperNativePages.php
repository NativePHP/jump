<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

/** The snapshot owns the page bodies. This session-local LRU only records their sizes. */
final class SuperNativePages
{
    private array $sizes = [];

    public function merge(array $index, ?array $previous): array
    {
        $prior = array_column($previous['screens'] ?? [], null, 'path');
        $retained = [];
        foreach ($index['screens'] as &$page) {
            $path = $page['path'];
            $old = $prior[$path] ?? null;
            if (isset($page['deferred']) && isset($old['revision']) && $old['revision'] === $page['revision'] && ! isset($old['deferred'])) {
                $page = $old;
            }
            if (! isset($page['deferred'])) {
                $retained[$path] = strlen(json_encode($page, JSON_THROW_ON_ERROR));
            }
        }
        unset($page);
        $this->sizes = array_replace(array_intersect_key($this->sizes, $retained), $retained);

        return $index;
    }

    public function install(array $snapshot, string $path, array $page): array
    {
        $i = array_search($path, array_column($snapshot['screens'], 'path'), true);
        if ($i === false || ($page['path'] ?? null) !== $path || isset($page['deferred'])
            || ! is_string($page['revision'] ?? null) || $page['revision'] !== $snapshot['screens'][$i]['revision']) {
            throw new InvalidArgumentException('Stale preview page.');
        }
        $snapshot['screens'][$i] = $page;
        SuperNativeRenderer::validate($snapshot);
        $this->sizes[$path] = strlen(json_encode($page, JSON_THROW_ON_ERROR));

        return $snapshot;
    }

    public function trim(array &$snapshot, string $active, ?string $previous): void
    {
        if (isset($this->sizes[$active])) {
            $size = $this->sizes[$active];
            unset($this->sizes[$active]);
            $this->sizes[$active] = $size;
        }
        foreach ($this->sizes as $path => $_) {
            if (array_sum($this->sizes) <= 4194304 && count($this->sizes) <= 8) {
                break;
            }
            if ($path === $active || $path === $previous) {
                continue;
            }
            $i = array_search($path, array_column($snapshot['screens'], 'path'), true);
            if ($i !== false) {
                $snapshot['screens'][$i] = array_intersect_key($snapshot['screens'][$i], array_flip(['path', 'name', 'revision']))
                    + ['deferred' => true, 'nodes' => [], 'tabs' => []];
            }
            unset($this->sizes[$path]);
        }
    }

    public static function next(array $current, array $screens): ?string
    {
        $byPath = array_column($screens, null, 'path');
        $next = null;
        array_walk_recursive($current, static function ($value, $key) use (&$next, $byPath) {
            if ($next === null && ($key === 'to' || $key === 'url') && is_string($value) && isset($byPath[$value]['deferred'])) {
                $next = $value;
            }
        });

        return $next;
    }
}
