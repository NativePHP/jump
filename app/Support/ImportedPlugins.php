<?php

namespace App\Support;

/** Pure preview operations. Never dispatch an imported callback or load a plugin binary. */
final class ImportedPlugins
{
    public const ACTIONS = ['play', 'pause', 'restart', 'mirror', 'flip', 'hide-row', 'requires-build'];

    public static function actions(array $nodes): array
    {
        $result = [];
        foreach ($nodes as $node) {
            if (($node['type'] ?? '') === 'pressable' && in_array($node['preview'] ?? null, self::ACTIONS, true)) {
                $result[] = $node['preview'];
            }
            if (!empty($node['children'])) {
                array_push($result, ...self::actions($node['children']));
            }
        }

        return $result;
    }

    public static function decorate(array $nodes, array $state, int &$index = 0): array
    {
        foreach ($nodes as &$node) {
            $op = $node['preview'] ?? '';
            if ($node['type'] === 'pressable' && in_array($op, self::ACTIONS, true)) {
                $node['pluginIndex'] = $index++;
                if ($op === 'play' || $op === 'pause') {
                    $node['children'] = [self::label(($state['playing'] ?? ($op === 'pause')) ? 'Pause' : 'Play')];
                }
            }
            if (!empty($node['children'])) {
                $node['children'] = self::decorate($node['children'], $state, $index);
                if ($node['type'] === 'row') {
                    foreach ($node['children'] as $child) {
                        if (($child['preview'] ?? null) === 'hide-row' && isset($state['hidden'][$child['pluginIndex']])) {
                            $child['children'] = [self::label('Undo removal')];
                            $node['children'] = [$child];
                            break;
                        }
                    }
                }
            }
        }
        return $nodes;
    }

    private static function label(string $text): array
    {
        return ['type' => 'text', 'attrs' => ['text' => $text, 'class' => 'text-theme-primary font-semibold']];
    }
}
