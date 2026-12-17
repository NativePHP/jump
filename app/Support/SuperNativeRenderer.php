<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;
use Native\Mobile\Edge\NativeElementCollector as Collector;
use Native\Mobile\Facades\System;

/**
 * SuperNative sends display data. Only this local code chooses native elements,
 * their attributes and the component methods a tap may invoke.
 */
final class SuperNativeRenderer
{
    private const CONTAINERS = ['column', 'row', 'scroll_view', 'pressable'];

    private const LEAVES = ['text', 'image', 'icon', 'spacer'];

    private const IMAGE = '~^https://(?:images\.unsplash\.com|plus\.unsplash\.com|images\.pexels\.com|i\.pravatar\.cc|randomuser\.me|picsum\.photos)/[a-zA-Z0-9_/.,%=+?&-]+$~D';

    private array $screens = [];

    private array $colors = [];

    private array $destinations = [];

    private ?string $portraitPath = null;

    private function __construct(array $data, ?SuperNativeLive $frame = null)
    {
        $screens = $data['screens'] ?? null;
        if (($data['version'] ?? null) !== 1 || (array_key_exists('live', $data) && ! is_bool($data['live']))
            || ! is_array($screens) || ! array_is_list($screens) || count($screens) > 30) {
            throw new InvalidArgumentException('Unsupported preview.');
        }
        self::text($data['name'] ?? '', 100);
        foreach ($screens as $screen) {
            $path = $screen['path'] ?? null;
            if (! is_string($path) || ! preg_match('~^/s[0-9]{1,20}$~D', $path) || isset($this->screens[$path])) {
                throw new InvalidArgumentException('Invalid preview path.');
            }
            self::text($screen['name'] ?? '', 256);
            $this->screens[$path] = $screen;
        }
        if (! is_string($data['home'] ?? null) || ! isset($this->screens[$data['home']])) {
            throw new InvalidArgumentException('Missing preview home.');
        }
        if ($frame) {
            if (($data['live'] ?? false) !== true || ! isset($this->screens[$frame->screen['path']])) {
                throw new InvalidArgumentException('Unexpected live preview.');
            }
            $this->portraitPath = $frame->portraitPath;
            foreach ($frame->actions as $id => $action) {
                $this->destinations['action:'.$id] = true;
            }
        }
        foreach (['light', 'dark'] as $mode) {
            $palette = $data['theme'][$mode] ?? [];
            if (! is_array($palette) || count($palette) > 64) {
                throw new InvalidArgumentException('Invalid preview palette.');
            }
            foreach ($palette as $name => $hex) {
                if (is_string($name) && preg_match('/^[a-z-]{1,64}$/D', $name) && is_string($hex) && preg_match('/^#[a-fA-F0-9]{6}$/D', $hex)) {
                    $this->colors[$mode][$name] = $hex;
                }
            }
        }
    }

    /** Check every screen before replacing the current preview. */
    public static function validate(array $data): void
    {
        $renderer = new self($data);
        foreach ($renderer->screens as $screen) {
            $renderer->checkScreen($screen);
        }
    }

    public static function validateLive(array $data, SuperNativeLive $frame): void
    {
        (new self($data, $frame))->checkScreen($frame->screen);
    }

    /** Append to the current Blade render, preserving the shell's header and callback registry. */
    public static function render(array $data, string $path, ?SuperNativeLive $frame = null): void
    {
        $renderer = new self($data, $frame);
        if (($data['live'] ?? false) && ($frame?->screen['path'] ?? null) !== $path) {
            throw new InvalidArgumentException('Missing live screen.');
        }
        $screen = $frame?->screen ?? $renderer->screens[$path] ?? throw new InvalidArgumentException('Missing preview screen.');
        $renderer->checkScreen($screen);

        Collector::open('column', [
            'class' => $renderer->classes('w-full flex-1 bg-theme-background'),
            'native-key' => 'preview-'.substr($path, 1),
        ]);
        $renderer->nodes($screen['nodes']);
        Collector::close();

        // Keep the bar outside the flexible content so short screens still
        // anchor it at the bottom. NativePHP hoists system chrome from here.
        $tabs = $screen['tabs'] ?? [];
        if (count($tabs) < 2) {
            return;
        }
        if (($data['ios']['tab_bar'] ?? null) === 'glass'
            && count(array_unique(array_column($tabs, 'url'))) === count($tabs)
            && System::platform() === 'ios') {
            $renderer->glassTabs($tabs, $path);
        } else {
            $renderer->solidTabs($tabs, $path);
        }
    }

    private function checkScreen(array $screen): void
    {
        $tabs = $screen['tabs'] ?? [];
        if (! is_array($tabs) || ! array_is_list($tabs) || count($tabs) > 5) {
            throw new InvalidArgumentException('Invalid preview tabs.');
        }
        foreach ($tabs as $tab) {
            if (! is_string($tab['url'] ?? null) || ! isset($this->screens[$tab['url']])) {
                throw new InvalidArgumentException('Unknown preview tab.');
            }
            self::text($tab['label'] ?? '', 80);
        }
        $count = 0;
        $this->checkNodes($screen['nodes'] ?? null, 1, $count);
    }

    private function checkNodes(mixed $nodes, int $depth, int &$count): void
    {
        if (! is_array($nodes) || ! array_is_list($nodes) || $depth > 40 || ($count += count($nodes)) > 2000) {
            throw new InvalidArgumentException('Invalid preview tree.');
        }
        foreach ($nodes as $node) {
            $type = $node['type'] ?? '';
            $input = $node['attrs'] ?? [];
            $children = $node['children'] ?? [];
            if (! is_array($input) || count($input) > 12 || ! is_string($input['class'] ?? '') || strlen($input['class'] ?? '') > 900) {
                throw new InvalidArgumentException('Invalid preview attributes.');
            }
            if ($type === 'pressable') {
                $to = $node['to'] ?? null;
                if (! is_string($to) || ($to !== 'back' && ! isset($this->screens[$to]) && ! isset($this->destinations[$to]))) {
                    throw new InvalidArgumentException('Invalid preview destination.');
                }
            }
            if (in_array($type, self::CONTAINERS, true)) {
                if ($children !== []) {
                    $this->checkNodes($children, $depth + 1, $count);
                }
            } elseif (! in_array($type, self::LEAVES, true) || $children !== []) {
                throw new InvalidArgumentException('Unsupported preview element.');
            } elseif ($type === 'text') {
                self::text($input['text'] ?? '', 2000);
            } elseif ($type === 'image') {
                $src = $input['src'] ?? null;
                if ($src === 'jump:portrait' && $this->portraitPath !== null) {
                    continue;
                }
                if (! is_string($src) || strlen($src) > 1024 || ! preg_match(self::IMAGE, $src)) {
                    throw new InvalidArgumentException('Invalid preview image.');
                }
            }
        }
    }

    private static function text(mixed $value, int $limit): void
    {
        if (! is_string($value) || mb_strlen($value) > $limit) {
            throw new InvalidArgumentException('Invalid preview text.');
        }
    }

    /** Expand theme classes locally so the phone never changes the global Jump theme. */
    private function classes(string $classes): string
    {
        $result = [];
        foreach (preg_split('/\s+/', $classes, -1, PREG_SPLIT_NO_EMPTY) as $class) {
            if (str_starts_with($class, 'safe-area') || ! preg_match('~^[\w.:%/#\[\]-]{1,96}$~D', $class)
                || str_contains($class, '://') || preg_match('/\d{5}|\d[eE]-?\d/', preg_replace('/#[a-fA-F0-9]{3,8}/', '', $class))) {
                continue;
            }
            if (! preg_match('~^(bg|text|border)-theme-([a-z-]+)(/\d{1,3})?$~D', $class, $match) || ! isset($this->colors['light'][$match[2]])) {
                $result[] = $class;

                continue;
            }
            $light = $this->colors['light'][$match[2]];
            $dark = $this->colors['dark'][$match[2]] ?? $light;
            $opacity = $match[3] ?? '';
            $result[] = "{$match[1]}-[{$light}]{$opacity}";
            if ($dark !== $light) {
                $result[] = "dark:{$match[1]}-[{$dark}]{$opacity}";
            }
        }

        return implode(' ', $result);
    }

    private static function icon(mixed $name): ?string
    {
        return is_string($name) && preg_match('/^[a-zA-Z0-9_.-]{1,80}$/D', $name) ? $name : null;
    }

    private function nodes(array $nodes, bool $root = true): void
    {
        foreach ($nodes as $node) {
            $kind = $node['type'];
            $input = $node['attrs'] ?? [];
            $class = $this->classes($input['class'] ?? '');
            // Full-height designs must share the screen with the exit control and tabs.
            if ($root) {
                $class = preg_replace('/(?<!\S)h-full(?!\S)/', 'flex-1', $class);
            }
            $attrs = ['class' => $class];
            if (in_array($kind, self::CONTAINERS, true)) {
                if ($kind === 'scroll_view' && ($input['horizontal'] ?? null) === true) {
                    $attrs['horizontal'] = true;
                } elseif ($kind === 'scroll_view' && ($input['scroll_anchor'] ?? null) === 'bottom') {
                    $attrs['scroll-anchor'] = 'bottom';
                }
                if ($kind === 'pressable') {
                    $attrs['_press'] = "go('{$node['to']}')";
                }
                Collector::open($kind, $attrs);
                $this->nodes($node['children'] ?? [], false);
                Collector::close();

                continue;
            }
            if ($kind === 'text') {
                $attrs['text'] = $input['text'] ?? '';
            } elseif ($kind === 'image') {
                $attrs['src'] = $input['src'] === 'jump:portrait' ? $this->portraitPath : $input['src'];
                $attrs['fit'] = 'cover';
            } elseif ($kind === 'icon') {
                foreach (['name', 'ios', 'android'] as $key) {
                    if ($icon = self::icon($input[$key] ?? null)) {
                        $attrs[$key] = $icon;
                    }
                }
                if (is_int($input['size'] ?? null)) {
                    $attrs['size'] = min(160, max(1, $input['size']));
                }
            }
            Collector::leaf($kind, $attrs);
        }
    }

    public static function tabId(string $path): string
    {
        return 'sn-'.substr($path, 1);
    }

    private function glassTabs(array $tabs, string $path): void
    {
        $mode = System::isDarkMode() ? 'dark' : 'light';
        Collector::open('bottom_nav', [
            'active-color' => $this->colors[$mode]['primary'] ?? $this->colors['light']['primary'] ?? null,
            'hide-on-push' => false,
        ]);
        foreach ($tabs as $tab) {
            $to = $tab['url'];
            Collector::leaf('bottom_nav_item', [
                'id' => self::tabId($to),
                'ref' => self::tabId($to),
                'label' => $tab['label'] ?? '',
                'icon' => self::icon($tab['icon'] ?? null) ?? 'circle',
                'ios' => self::icon($tab['ios'] ?? null),
                'active' => $to === $path,
                // Each tab hosts the same Jump component. Only go() handles preview paths.
                'url' => '/supernative',
                '_press' => "go('{$to}')",
            ]);
        }
        Collector::close();
    }

    private function solidTabs(array $tabs, string $path): void
    {
        Collector::open('row', ['ref' => 'sn-solid-tabs', 'class' => $this->classes('w-full bg-theme-surface border-t border-theme-outline')]);
        foreach ($tabs as $tab) {
            $to = $tab['url'];
            $active = $to === $path;
            $color = $this->classes($active ? 'text-theme-primary' : 'text-theme-on-surface-variant');
            Collector::open('pressable', ['class' => 'flex-1', '_press' => "go('{$to}')"]);
            Collector::open('column', ['class' => 'w-full items-center gap-1 pb-2']);
            // Keep the active tab distinct even when the app's colors are similar.
            Collector::open('column', ['class' => $this->classes('w-9 h-1 rounded-full'.($active ? ' bg-theme-primary' : ''))]);
            Collector::close();
            Collector::leaf('icon', [
                'name' => self::icon($tab['icon'] ?? null) ?? 'circle',
                'ios' => self::icon($tab['ios'] ?? null),
                'size' => 20,
                'class' => $color,
            ]);
            Collector::leaf('text', ['text' => $tab['label'] ?? '', 'class' => 'text-[11] text-center '.($active ? 'font-bold ' : 'font-medium ').$color]);
            Collector::close();
            Collector::close();
        }
        Collector::close();
    }
}
