<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

/**
 * Disconnected commands live only for the current sample screen. The snapshot
 * contains names, never PHP handlers. Only local, revision-bound IDs reach go().
 */
final class SuperNativeSamples
{
    private string $screen = '';

    private string $revision = '';

    private array $actions = [];

    private array $removed = [];

    private array $enabled = [];

    private ?string $pending = null;

    private ?string $notice = null;

    private int $until = 0;

    public function begin(string $screen): string
    {
        if ($screen !== $this->screen) {
            $this->screen = $screen;
            $this->removed = $this->enabled = [];
            $this->pending = $this->notice = null;
        }
        $this->actions = [];

        // Invalidate menu and gesture callbacks when a row disappears.
        return $this->revision = $this->removed ? substr(hash('sha256', $screen.serialize($this->removed)), 0, 16) : $screen;
    }

    public function destinations(): array
    {
        return array_fill_keys(array_keys($this->actions), true);
    }

    private function register(mixed $key, ?string $row, bool $confirm = false): string
    {
        if (! is_string($key) || ! preg_match('/^preview_([a-z][a-z0-9_]{0,47})$/D', $key, $match)) {
            throw new InvalidArgumentException('Invalid sample action.');
        }
        $name = $match[1];
        $remove = preg_match('/^(delete|remove|erase|destroy|discard)(?:_|$)/D', $name) === 1;
        $report = preg_match('/^report(?:_|$)/D', $name) === 1;
        $toggle = preg_match('/^(like|favorite|favourite|bookmark|follow|toggle|star|react)(?:_|$)/D', $name);
        $id = 'sample:'.$this->revision.':'.count($this->actions);
        $this->actions[$id] = [
            'label' => ucfirst(str_replace('_', ' ', $name)),
            'remove' => $remove ? $row : null,
            'confirm' => $confirm || $remove || $report,
            'report' => $report,
            'toggle' => $toggle ? $name.'@'.$row : null,
        ];

        return $id;
    }

    /** Only called for an already checked tree. Validate the expanded tree again before rendering. */
    public function expand(array $screen): array
    {
        if (isset($screen['nodes'][0]['top_bar']['options'])) {
            $options = &$screen['nodes'][0]['top_bar']['options'];
            foreach (['actions', 'nested_actions'] as $key) {
                if (isset($options[$key])) {
                    $options[$key] = $this->bar($options[$key]);
                }
            }
        }
        $screen['nodes'] = $this->nodes($screen['nodes']);

        return $screen;
    }

    private function bar(array $actions): array
    {
        foreach ($actions as &$action) {
            if (isset($action['items'])) {
                $action['items'] = $this->bar($action['items']);
            } elseif (isset($action['sample_to'])) {
                if (($action['disabled'] ?? false) !== true || isset($action['to'])) {
                    throw new InvalidArgumentException('Invalid sample menu.');
                }
                unset($action['disabled']);
                $action['to'] = $this->register($action['sample_to'], null);
            }
        }

        return $actions;
    }

    private function nodes(array $nodes, string $prefix = '', ?string $parent = null): array
    {
        $result = [];
        foreach ($nodes as $index => $node) {
            $path = $prefix.'.'.$index;
            if (isset($this->removed[$path])) {
                continue;
            }
            $row = ($node['sample_row'] ?? null) === true ? $path : $parent;
            if (isset($node['sample_to'])) {
                if (! in_array($node['type'], ['column', 'row', 'image'], true) || isset($node['to']) || isset($node['top_bar'])) {
                    throw new InvalidArgumentException('Invalid sample button.');
                }
                if ($node['type'] !== 'image' && ! isset($node['project_image'])) {
                    $node['type'] = 'pressable';
                }
                $node['to'] = $this->register($node['sample_to'], $row);
            }
            foreach (['row_actions', 'tap_menu'] as $field) {
                $items = $node['sample_'.$field] ?? [];
                if (! is_array($items) || ! array_is_list($items) || count($items) > 12) {
                    throw new InvalidArgumentException('Invalid sample menu.');
                }
                $previous = -1;
                foreach ($items as $item) {
                    if (! is_bool($item['confirm'] ?? null)) {
                        throw new InvalidArgumentException('Invalid sample item.');
                    }
                    // Snapshots separate local actions from navigation. Restore their
                    // authored positions so separators stay with the right sections.
                    $node[$field] ??= [];
                    $position = array_key_exists('order', $item) ? $item['order'] : count($node[$field]);
                    if (! is_int($position) || $position <= $previous || $position > count($node[$field])) {
                        throw new InvalidArgumentException('Invalid sample menu order.');
                    }
                    $previous = $position;
                    $item['target'] = $this->register($item['target'] ?? null, $row ?? $path, $item['confirm']);
                    // Older snapshots used confirmation to indicate destructive menu styling.
                    $item += ['destructive' => $item['confirm']];
                    // The shared preview confirmation explains that no live data changes.
                    $item['confirm'] = false;
                    array_splice($node[$field], $position, 0, [$item]);
                }
            }
            $gestures = $node['sample_gestures'] ?? [];
            if (! is_array($gestures) || count($gestures) > 4) {
                throw new InvalidArgumentException('Invalid sample gestures.');
            }
            foreach ($gestures as $event => $target) {
                if (isset($node['gestures'][$event])) {
                    throw new InvalidArgumentException('Conflicting preview gestures.');
                }
                $node['gestures'][$event] = $this->register($target, $row ?? $path);
            }
            if (isset($node['sample_drag'])) {
                $drag = $node['sample_drag'];
                if (! is_array($drag) || isset($node['motion'])) {
                    throw new InvalidArgumentException('Invalid sample gesture.');
                }
                $drag['to'] = $this->register($drag['to'] ?? null, $row ?? $path);
                $node['motion']['drag'] = $drag;
            }
            if (! empty($node['children'])) {
                $node['children'] = $this->nodes($node['children'], $path, $row);
                // Removing the last card also removes its gesture wrapper.
                if (! $node['children'] && (isset($node['gestures']['swipe_left']) || isset($node['gestures']['swipe_right']) || isset($node['motion']['drag']))) {
                    continue;
                }
            }
            $result[] = $node;
        }

        return $result;
    }

    public function choose(string $id): void
    {
        if ($this->pending !== null || ! isset($this->actions[$id])) {
            return;
        }
        if ($this->actions[$id]['confirm']) {
            $this->pending = $id;

            return;
        }
        $this->apply($id);
    }

    public function pending(): ?array
    {
        return isset($this->actions[$this->pending]) ? ['id' => $this->pending, 'label' => $this->actions[$this->pending]['label']] : null;
    }

    public function finish(string $id, bool $confirm): void
    {
        if ($id !== $this->pending || ! isset($this->actions[$id])) {
            return;
        }
        $this->pending = null;
        if ($confirm) {
            $this->apply($id);
        }
    }

    private function apply(string $id): void
    {
        $action = $this->actions[$id];
        if ($action['remove'] !== null) {
            $this->removed[$action['remove']] = true;
            $this->actions = [];
            $this->notice = 'Removed from this preview only.';
        } elseif ($action['report']) {
            $this->notice = 'Preview only · No report was sent.';
        } elseif ($toggle = $action['toggle']) {
            $this->enabled[$toggle] = ! ($this->enabled[$toggle] ?? false);
            $this->notice = 'Preview only · '.$action['label'].($this->enabled[$toggle] ? ' on' : ' off');
        } else {
            $this->notice = 'Preview only · '.$action['label'].'. Nothing was sent.';
        }
        $this->until = time() + 4;
    }

    public function notice(): ?string
    {
        return time() < $this->until && $this->pending === null ? $this->notice : null;
    }
}
