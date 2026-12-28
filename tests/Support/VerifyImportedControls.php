<?php

use Native\Mobile\Testing\TestableComponent;

/**
 * Exercise callbacks through NativePHP's UI dispatch on a synthetic, offline
 * Jump test instance. No imported PHP expressions or device operations run.
 */
return static function (TestableComponent $preview, array $snapshot, array $manifest, string $platform, string $output): array {
    if (! app()->environment('testing') || ! empty($snapshot['live']) || ! empty($snapshot['auth'])) {
        throw new LogicException('Only offline preview tests allowed.');
    }
    $result = [];
    $current = new ReflectionProperty($preview->instance(), 'current');
    $history = new ReflectionProperty($preview->instance(), 'history');
    $dispatch = new ReflectionMethod($preview, 'dispatchUiEvent');
    $start = new ReflectionMethod($preview, 'startInteraction');
    foreach ($snapshot['screens'] as $index => $page) {
        $slug = $manifest['screens'][$index]['id'];
        if (! isset($page['native_frames'][$platform])) {
            continue;
        }
        if (! preg_match('/^[a-z][a-z0-9-]+$/D', $slug) || ! in_array($platform, ['ios', 'android'], true)) {
            throw new LogicException('Invalid fixture.');
        }
        $raw = json_decode(file_get_contents("$output/$slug-$platform.json"), true, 64, JSON_THROW_ON_ERROR);
        $scan = function ($source, $frame, $path, $indexes) use (&$scan, &$result, $current, $history, $dispatch, $start, $preview, $page, $snapshot, $slug, $platform) {
            $props = $source['props'] ?? [];
            foreach (array_unique([...array_keys($source), ...array_keys($props)]) as $event) {
                if (! str_starts_with($event, 'on_') || empty($source[$event] ?? $props[$event])) {
                    continue;
                }
                $key = "$slug/$path/$event";
                $type = match (true) {
                    $event === 'on_change' && isset($frame['local']) => match ($frame['type']) {
                        'toggle' => TestableComponent::EVENT_TOGGLE_CHANGE,
                        'select' => TestableComponent::EVENT_SELECT_CHANGE,
                        default => TestableComponent::EVENT_TEXT_CHANGE
                    },
                    $event === 'on_press' && (isset($frame['to']) || isset($frame['local'])) => TestableComponent::EVENT_PRESS,
                    $event === 'on_change' && isset($frame['field']) => TestableComponent::EVENT_TEXT_CHANGE,
                    $event === 'on_dismiss' && $frame['type'] === 'bottom_sheet' => TestableComponent::EVENT_SHEET_DISMISS,
                    default => null
                };
                if ($type === null) {
                    $result[$key] = 'unsupported';

                    continue;
                }
                $current->setValue($preview->instance(), $page['path']);
                $history->setValue($preview->instance(), [$snapshot['home']]);
                $preview->call('go', $page['path']);
                $find = function () use ($preview, $indexes, $page, $platform) {
                    $node = $preview->tree();
                    if ($platform === 'ios' && $page['native_frames'][$platform]['type'] === 'native_root_stack' && $node['type'] !== 'native_root_stack') {
                        throw new LogicException('iOS requires a root navigation stack.');
                    }
                    if ($platform !== 'ios' || $page['native_frames'][$platform]['type'] !== 'native_root_stack') {
                        $node = $node['children'][0];
                    }
                    foreach ($indexes as $i) {
                        $node = $node['children'][$i];
                    }

                    return $node;
                };
                $node = $find();
                $id = $node[$event] ?? $node['props'][$event] ?? null;
                $result[$key] = 'failed';
                if (! $id || $node['type'] !== $frame['type']) {
                    continue;
                }
                $start->invoke($preview);
                $next = match ($frame['type']) {
                    'toggle' => ! $node['props']['value'],
                    'select' => array_values(array_diff($node['props']['options'], [$node['props']['value']]))[0],
                    default => '17'
                };
                $payload = match ($type) {
                    TestableComponent::EVENT_TEXT_CHANGE => ['text' => $next],
                    TestableComponent::EVENT_SELECT_CHANGE,TestableComponent::EVENT_TOGGLE_CHANGE => ['value' => $next],
                    default => []
                };
                $dispatch->invoke($preview, ['type' => $type, 'callback_id' => $id] + $payload);
                $ok = $event === 'on_change' ? ($find()['props']['value'] ?? null) === $next : $current->getValue($preview->instance()) === ($frame['to'] ?? $snapshot['home']);
                if (($frame['local'] ?? null) === 'reveal') {
                    $ok = ($find()['props']['label'] ?? '') === 'Hide password' && ! str_contains(json_encode($preview->tree()), '"secure":true');
                }
                if (($frame['local'] ?? null) === 'clear') {
                    $ok = str_contains(json_encode($preview->tree()), '"clear_token":"1"');
                }
                if ($ok) {
                    $result[$key] = 'passed';
                }
            }
            $j = 0;
            foreach ($source['children'] ?? [] as $i => $child) {
                if ($child['type'] === 'bottom_sheet' && empty($child['props']['visible'])) {
                    continue;
                }
                $scan($child, $frame['children'][$j], $path.'.'.$i, [...$indexes, $j]);
                $j++;
            }
        };
        $scan($raw, $page['native_frames'][$platform], '0', []);
    }

    return $result;
};
