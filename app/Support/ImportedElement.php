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

    public static function frame(array $tree, array $nodes, SuperNativeControls $controls, array $screens, ?string $path = null, array $palette = [], array $state = [], ?string $platform = null): self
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
        $bind = function (&$node) use (&$bind, &$index, $scope, $state, $palette) {
            $id = $index++;
            $type = $node['type'];
            foreach (['focus_ref', 'next_focus'] as $key) {
                if (isset($node['props'][$key])) {
                    $node['props'][$key] = 'preview-'.$scope.'-'.$node['props'][$key];
                }
            }
            if (isset($node['preview'])) {
                $node['previewCallback'] = "changeImported('{$scope}', {$id})";
                if ($node['preview'] === 'zoom') {
                    $node['props']['pinch-id'] = $id + 1;
                    $node['props']['pinch-min'] = 0.5;
                    $node['props']['pinch-max'] = 2.0;
                    $node['props']['pinch-initial'] = 1.0;
                }
                if ($node['preview'] === 'select-item' && ! empty($state[$scope]['selected'][$id])) {
                    $node['style']['border_color'] = $palette['light']['primary'] ?? '#007AFF';
                    $node['style']['border_width'] = 3;
                }
            }
            if ($type === 'lazy_grid' && isset($state[$scope]['zoom'])) {
                $node['props']['columns'] = max(1, min(12, (int) round(($node['props']['columns'] ?? 1) / $state[$scope]['zoom'])));
            }
            if (isset($node['local'])) {
                $node['callback'] = "changeImported('{$scope}', {$id})";
                if ($node['local'] === 'change' && isset($state[$scope][$id])) {
                    $node['props']['value'] = $state[$scope][$id];
                }
                if ($node['local'] === 'reveal' && ! empty($state[$scope]['reveal'])) {
                    $node['props']['a11y_label'] = 'Hide password';
                    if (isset($node['props']['leading_icon'])) {
                        $node['props']['leading_icon'] = 'eye-off';
                    } else {
                        $node['props']['label'] = 'Hide password';
                    }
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

        if ($platform === 'ios') {
            self::fitPlainButtons($tree);
        }

        return new self($tree, $fields, $controls, $screens, $palette);
    }

    // SwiftUI now enforces 44pt hit regions for plain buttons. Reuse
    // surrounding whitespace in compact captured layouts without overlapping
    // siblings. Never shrink a touch target or alter the source event tree.
    private static function fitPlainButtons(array &$node): void
    {
        if (empty($node['children'])) {
            return;
        }
        $layout = $node['layout'] ?? [];
        $row = $node['type'] === 'row' || ($layout['flex_direction'] ?? 0) === 1;
        $padding = $layout['padding'] ?? 0;
        $top = is_array($padding) ? ($padding[0] ?? 0) : $padding;
        $bottom = is_array($padding) ? ($padding[2] ?? 0) : $padding;
        $gap = max(0, (float) ($layout['gap'] ?? 0));
        $plain = static fn (array $n): bool => $n['type'] === 'button'
            && ($n['props']['variant'] ?? '') === 'ghost'
            && ! isset($n['layout']['height']) && ! isset($n['props']['font_size']);
        $limits = [];
        foreach ($node['children'] as $i => &$child) {
            self::fitPlainButtons($child);
            if (($child['layout']['position_type'] ?? 0) === 1 || isset($child['layout']['height'])) {
                continue;
            }
            if ($plain($child)) {
                $limits[$i] = 12;
            } elseif ($child['type'] === 'row' && ! empty($child['children'])) {
                $buttons = $child['children'];
                $count = count(array_filter($buttons, $plain));
                // Regular buttons already supply most of a mixed row's height.
                if ($count && count(array_filter($buttons, static fn (array $item): bool => $item['type'] === 'button')) === count($buttons)) {
                    $limits[$i] = $count === count($buttons) ? 12 : 5;
                }
            }
        }
        unset($child);
        $last = count($node['children']) - 1;
        foreach ($limits as $i => $limit) {
            $before = $top;
            $after = $bottom;
            if (! $row) {
                if ($i > 0) {
                    $before = $gap / (isset($limits[$i - 1]) ? 2 : 1);
                }
                if ($i < $last) {
                    $after = $gap / (isset($limits[$i + 1]) ? 2 : 1);
                }
            }
            $node['children'][$i]['layout']['margin'] = [-min($limit, max(0, (float) $before)), 0, -min($limit, max(0, (float) $after)), 0];
        }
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
            if (isset($node['preview'])) {
                $intent = $node['preview'];
                if (in_array($intent, ['refresh', 'sync'], true)) {
                    $state = ['sequence' => $state['sequence'] ?? 0];
                } elseif ($intent === 'zoom') {
                    if (! is_numeric($value) || ! is_finite((float) $value)) return $state;
                    $state['zoom'] = max(0.5, min(2.0, (float) $value));
                } elseif ($intent === 'select-item') {
                    $state['selected'][$id] = empty($state['selected'][$id]);
                } elseif ($intent === 'signature') {
                    // Never retain signature data or a device file path.
                    $state['signed'] = ! in_array($value, [false, null, '', '0', 'false'], true);
                }
                $state['intent'] = $intent;
                $state['sequence'] = ($state['sequence'] ?? 0) + 1;
            }
            if ($action === 'clear') {
                unset($state['signed']);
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
        if (isset($node['previewCallback'])) {
            $callback = $node['previewCallback'];
            match ($node['preview']) {
                'select-item' => $this->onLongPress($callback),
                'zoom' => $this->events['on_pinch_end'] = $callback,
                'refresh' => $this->events['on_refresh'] = $callback,
                'signature' => $this->events['on_change'] = $callback,
                default => $this->type === 'pressable' ? $this->onPress($callback) : $this->events['on_press'] = $callback,
            };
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
        if (in_array($this->type, ['button', 'pressable'], true)
            && ! isset($node['to']) && ! isset($node['preview']) && ! isset($node['local']) && empty($node['props']['disabled'])) {
            $this->dataProps['a11y_hint'] = 'Unavailable in this preview';
            if ($this->type === 'button') {
                $this->events['on_press'] = 'unsupportedImportedAction';
            } else {
                $this->onPress('unsupportedImportedAction');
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
