<?php

namespace App\Support;

use InvalidArgumentException;
use Native\Mobile\Edge\CallbackRegistry;
use Native\Mobile\Edge\Element;

/** Restore visual properties only. All callbacks are minted locally by Jump. */
final class ImportedElement extends Element
{
    private array $dataProps;

    private array $events = [];

    public static function frame(array $tree, array $nodes, SuperNativeControls $controls, array $screens, ?string $path = null, array $palette = [], array $state = []): self
    {
        if (! (new NativeFrame)->valid($tree)) {
            throw new InvalidArgumentException('Invalid capture.');
        }
        $fields = [];
        $collect = function ($nodes) use (&$collect, &$fields) {
            foreach ($nodes as $n) {
                if (($n['control']['kind'] ?? null) === 'input') {
                    $fields[] = $n['control'];
                }
                $collect($n['children'] ?? []);
            }
        };
        $collect($nodes);

        if ($tree['type'] === 'native_root_stack' && $path !== null && isset($screens[$path]) && preg_match('~^/s[0-9]{1,20}$~D', $path)) {
            $tree['props']['current_uri'] = $path;
        }
        $scope = self::scope($path ?? '', $tree);
        $index = 0;
        $bind = function (&$node) use (&$bind, &$index, $scope, $state) {
            $id = $index++;
            $type = $node['type'];
            if (isset($node['local'])) {
                $node['callback'] = "changeImported('{$scope}', {$id})";
                if ($node['local'] === 'change' && isset($state[$scope][$id])) {
                    $node['props']['value'] = $state[$scope][$id];
                }
                if ($node['local'] === 'reveal' && ! empty($state[$scope]['reveal'])) {
                    $node['props']['label'] = 'Hide password';
                }
            }
            if ($type === 'signature_pad' && isset($state[$scope]['clear'])) {
                $node['props']['clear_token'] = (string) $state[$scope]['clear'];
            }
            if ($type === 'bottom_sheet' && isset($node['style']['bg_color']) && count($node['children'] ?? []) === 1) {
                $child = &$node['children'][0];
                $child['style']['bg_color'] ??= $node['style']['bg_color'];
                if (($node['props']['detents'] ?? '') === 'large') {
                    $child['layout']['height'] ??= 'fill';
                }
                unset($child);
            }
            if (! empty($state[$scope]['reveal']) && in_array($type, ['bare_text_input', 'outlined_text_input'], true)) {
                $node['revealed'] = true;
            }
            if (isset($node['children'])) {
                foreach ($node['children'] as &$child) {
                    $bind($child);
                }
            }
        };
        $bind($tree);

        return new self($tree, $fields, $controls, $screens, $palette);
    }

    public static function scope(string $path, array $tree): string
    {
        unset($tree['props']['current_uri']);
        if (empty($tree['props'])) {
            unset($tree['props']);
        }

        return substr(hash('sha256', $path.json_encode($tree, JSON_THROW_ON_ERROR)), 0, 24);
    }

    public static function update(array $tree, array $state, int $id, mixed $value): array
    {
        $stack = [$tree];
        $index = 0;
        while ($node = array_pop($stack)) {
            if ($index++ !== $id) {
                array_push($stack, ...array_reverse($node['children'] ?? []));

                continue;
            }
            $action = $node['local'] ?? null;
            if ($action === 'clear') {
                $state['clear'] = ($state['clear'] ?? 0) + 1;
            }
            if ($action === 'reveal') {
                $state['reveal'] = empty($state['reveal']);
            }
            if ($action === 'change') {
                $next = match ($node['type']) {
                    'toggle' => in_array($value, [true, false, 0, 1, '1', '0', 'true', 'false'], true) ? filter_var($value, FILTER_VALIDATE_BOOLEAN) : null,
                    'select' => in_array($value, $node['props']['options'] ?? [], true) ? $value : null,
                    'bare_text_input','outlined_text_input' => is_string($value) ? mb_substr($value, 0, 2048) : null,
                    default => null
                };
                if ($next !== null) {
                    $state[$id] = $next;
                }
            }
            break;
        }

        return $state;
    }

    private function __construct(array $node, array $fields, SuperNativeControls $controls, array $screens, array $palette)
    {
        $this->type = $node['type'];
        $this->layout = $node['layout'] ?? [];
        $this->style = $node['style'] ?? [];
        $this->dataProps = $node['props'] ?? [];
        // NativeUI's built-in button variants inherit Jump's global brand.
        // Token variants carry both shades without changing the host theme.
        if ($this->type === 'button' && ($this->dataProps['variant'] ?? 'primary') === 'primary' && isset($palette['light']['primary'],$palette['light']['on-primary'])) {
            $this->dataProps['variant'] = 'project';
            foreach (['light' => '', 'dark' => 'dark_'] as $mode => $prefix) {
                foreach (['primary' => 'tint_color', 'on-primary' => 'label_color'] as $role => $prop) {
                    if (isset($palette[$mode][$role])) {
                        $this->dataProps[$prefix.$prop] = $palette[$mode][$role];
                    }
                }
            }
        }
        if ($this->type === 'button' && ($this->dataProps['variant'] ?? '') === 'secondary' && isset($this->dataProps['tint_color'],$this->dataProps['label_color'])) {
            $this->dataProps['variant'] = 'project';
        }
        if (isset($node['callback'])) {
            $this->events[$node['local'] === 'change' ? 'on_change' : 'on_press'] = $node['callback'];
        }
        if (isset($node['project_image'])) {
            $image = $node['project_image'];
            if (! preg_match('~^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}/[a-f0-9]{16}$~D', $image)) {
                throw new InvalidArgumentException('Invalid captured image.');
            }
            $this->dataProps['src'] = 'https://app.supernative.app/jump/assets/'.$image;
        }
        if (isset($node['to'])) {
            $path = $node['to'];
            if (! isset($screens[$path]) || ! preg_match('~^/s[0-9]{1,20}$~D', $path)) {
                throw new InvalidArgumentException('Invalid captured link.');
            }
            $action = "go('{$path}')";
            if ($this->type === 'button') {
                $this->events['on_press'] = $action;
            } else {
                $this->onPress($action);
            }
        }
        if ($this->type === 'bottom_sheet') {
            $this->events['on_dismiss'] = "go('back')";
        }
        if (isset($node['field'],$fields[$node['field']])) {
            $c = $fields[$node['field']];
            $this->dataProps['value'] = $controls->value($c);
            if (! empty($c['secure'])) {
                $this->dataProps['secure'] = true;
            }
            $this->events['on_change'] = "changePreview('{$controls->revision}', ".(int) $c['id'].')';
        }
        if (! empty($node['revealed'])) {
            $this->dataProps['secure'] = false;
        }
        foreach ($node['children'] ?? [] as $child) {
            $this->addChild(new self($child, $fields, $controls, $screens, $palette));
        }
    }

    protected function resolveProps(CallbackRegistry $registry): array
    {
        $props = $this->dataProps;
        foreach ($this->events as $event => $action) {
            $props[$event] = $registry->register($action);
        }

        return $props;
    }
}
