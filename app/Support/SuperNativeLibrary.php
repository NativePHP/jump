<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Str;

/** A bounded collection of device-only drafts. Each row inherits the editor's control constraints. */
final class SuperNativeLibrary
{
    public static function restore(array $data, array $saved, array $defaults): array
    {
        $spec = $data['library'] ?? null;
        if (! is_array($spec) || ! is_array($spec['keys'] ?? null) || ! is_array($spec['rows'] ?? null) || count($spec['keys']) > 16) {
            return $defaults;
        }
        $keys = array_intersect_key($defaults, array_flip($spec['keys']));
        if (! isset($keys[$spec['title']], $keys[$spec['body']])) {
            return $defaults;
        }
        $rows = [];
        $controls = array_map(fn ($s) => new SuperNativeControls($s), $data['screens']);
        foreach (array_slice($saved['rows'] ?? $spec['rows'], 0, 20) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $values = [];
            foreach ($controls as $control) {
                $values += $control->defaults($row);
            }
            $rows[] = array_intersect_key($values, $keys) + $keys;
        }
        $selected = isset($rows[$saved['selected'] ?? 0]) ? ($saved['selected'] ?? 0) : null;
        $blank = [$spec['title'] => '', $spec['body'] => ''] + $keys;

        return ['library' => compact('rows', 'selected', 'blank')] + ($rows[$selected] ?? $blank) + $defaults;
    }

    public static function sync(array &$drafts): void
    {
        if (isset($drafts['library']['selected'])) {
            $lib = &$drafts['library'];
            $lib['rows'][$lib['selected']] = array_intersect_key($drafts, $lib['blank']);
        }
    }

    public static function select(array &$drafts, string $action, int $index): bool
    {
        if (! isset($drafts['library'])) {
            return false;
        }
        self::sync($drafts);
        $lib = &$drafts['library'];
        if ($action === 'create' && count($lib['rows']) < 20) {
            $lib['rows'][] = $lib['blank'];
            $lib['selected'] = array_key_last($lib['rows']);
        } elseif ($action === 'duplicate' && isset($lib['rows'][$index]) && count($lib['rows']) < 20) {
            $lib['rows'][] = $lib['rows'][$index];
            $lib['selected'] = array_key_last($lib['rows']);
        } elseif ($action === 'delete' && isset($lib['selected'])) {
            array_splice($lib['rows'], $lib['selected'], 1);
            $lib['selected'] = array_key_first($lib['rows']);
        } elseif ($action === 'repeat' && isset($lib['rows'][$index])) {
            $lib['selected'] = $index;
        } else {
            return false;
        }
        foreach ($lib['rows'][$lib['selected']] ?? $lib['blank'] as $key => $value) {
            $drafts[$key] = $value;
        }

        return true;
    }

    /** Materialize display-only rows after snapshot validation, without evaluating imported code. */
    public static function expand(array $nodes, array $drafts, array $spec): array
    {
        $out = [];
        foreach ($nodes as $node) {
            if (($node['preview'] ?? '') === 'repeat' && isset($drafts['library'])) {
                $rows = $drafts['library']['rows'];
                if (! $rows) {
                    $out[] = ['type' => 'text', 'attrs' => ['class' => 'text-theme-on-surface p-4', 'text' => 'No items yet. Create your first one.'], 'children' => []];
                }
                foreach ($rows as $index => $row) {
                    $copy = $node;
                    $copy['row_index'] = $index;
                    self::fill($copy, $row, $spec);
                    if (self::extractMenu($copy)) {
                        // Keep the menu inside the card without nesting its tap target.
                        $frame = preg_replace('/\b(?:w-full|items-stretch)\b/', '', $copy['attrs']['class'] ?? '');
                        $spacing = $index < count($rows) - 1 ? ' mb-3' : '';
                        $copy['attrs']['class'] = 'flex-1 items-stretch';
                        $out[] = ['type' => 'row', 'attrs' => ['class' => 'w-full items-center '.trim($frame).$spacing], 'children' => [$copy, ['type' => 'record_menu', 'index' => $index]]];
                    } else {
                        $out[] = $copy;
                    }
                }

                continue;
            }
            if (! empty($node['children'])) {
                $node['children'] = self::expand($node['children'], $drafts, $spec);
            }
            $out[] = $node;
        }

        return $out;
    }

    private static function extractMenu(array &$node): bool
    {
        foreach ($node['children'] ?? [] as $i => $child) {
            if ($child['type'] === 'icon' && in_array($child['attrs']['name'] ?? '', ['more_horiz', 'more_vert'], true)) {
                array_splice($node['children'], $i, 1);
                return true;
            }
            if (self::extractMenu($node['children'][$i])) {
                return true;
            }
        }

        return false;
    }

    private static function fill(array &$node, array $row, array $spec): void
    {
        if (($key = $node['bindings']['text'] ?? null) && is_string($row[$key] ?? null)) {
            $text = trim($row[$key]);
            $node['attrs']['text'] = $key === $spec['title'] ? ($text === '' ? 'Untitled' : mb_substr($text, 0, 120)) : Str::limit($text, 86);
            unset($node['bindings'],$node['attrs']['text_parts']);
        }
        if (isset($node['children'])) {
            foreach ($node['children'] as &$child) {
                self::fill($child, $row, $spec);
            }
        }
    }

    public static function destination(array $nodes, string $op): ?string
    {
        foreach ($nodes as $node) {
            if (($node['preview'] ?? '') === $op && $node['type'] === 'pressable') {
                return $node['to'];
            }
            if ($to = self::destination($node['children'] ?? [], $op)) {
                return $to;
            }
        }

        return null;
    }
}
