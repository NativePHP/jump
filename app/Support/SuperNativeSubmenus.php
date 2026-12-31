<?php

declare(strict_types=1);

namespace App\Support;

use Native\Mobile\Edge\NativeElementCollector as Collector;

/**
 * The system bar menu renders one level on both platforms. Make a group
 * inside that menu a real button that opens a second native popover.
 * The snapshot supplies data only. Callbacks carry local IDs, never code.
 */
final class SuperNativeSubmenus
{
    private string $revision = '';

    private array $groups = [];

    private ?int $open = null;

    public function begin(string $revision): void
    {
        if ($this->revision !== $revision) {
            $this->open = null;
        }
        $this->revision = $revision;
        $this->groups = [];
    }

    public function register(array $group): string
    {
        $id = count($this->groups) + 1;
        $this->groups[$id] = $group;

        return "previewSubmenu('{$this->revision}', {$id}, 'open')";
    }

    public function event(string $revision, int $id, string $event, int $index): ?array
    {
        if ($this->revision !== $revision || ! isset($this->groups[$id])) {
            return null;
        }
        if ($event === 'open') {
            $this->open = $id;

            return null;
        }
        if ($this->open !== $id) {
            return null;
        }
        if ($event === 'dismiss') {
            $this->open = null;

            return null;
        }
        $item = $this->groups[$id]['items'][$index] ?? null;
        if ($event !== 'choose' || ! isset($item['to']) || ($item['disabled'] ?? false) === true) {
            return null;
        }
        $this->open = null;

        return $item;
    }

    public function render(): void
    {
        if ($this->open === null || ! isset($this->groups[$this->open])) {
            return;
        }
        $group = $this->groups[$this->open];
        $args = "'{$this->revision}', {$this->open}";
        $dismiss = "previewSubmenu({$args}, 'dismiss')";
        Collector::open('popover', [
            'class' => 'absolute top-0 right-6 w-[1px] h-[1px]',
            'visible' => true, 'placement' => 'bottom', '_dismiss' => $dismiss,
            'a11y-label' => $group['label'],
        ]);
        Collector::open('column', ['class' => 'w-[248px] p-2']);
        Collector::open('row', ['class' => 'items-center pl-2']);
        Collector::leaf('text', ['text' => $group['label'], 'class' => 'flex-1 text-sm font-semibold text-theme-on-surface']);
        Collector::open('pressable', ['class' => 'w-11 h-11 items-center justify-center', 'a11y-label' => 'Close menu', 'ref' => 'preview-submenu-close', '_press' => $dismiss]);
        Collector::leaf('icon', ['name' => 'close', 'ios' => 'xmark', 'size' => 16, 'class' => 'text-theme-on-surface']);
        Collector::close();
        Collector::close();
        $scroll = count($group['items']) > 4;
        if ($scroll) {
            Collector::open('scroll_view', ['class' => 'w-full h-[208px]']);
        }
        foreach ($group['items'] as $index => $item) {
            if ($item === ['divider' => true]) {
                Collector::open('column', ['class' => 'h-[1px] w-full bg-theme-on-surface opacity-15']);
                Collector::close();

                continue;
            }
            $disabled = ($item['disabled'] ?? false) === true;
            if (! $disabled) {
                Collector::open('pressable', ['_press' => "previewSubmenu({$args}, 'choose', {$index})", 'class' => 'w-full', 'ref' => 'preview-submenu-'.$index]);
            }
            $ink = ($item['destructive'] ?? false) === true ? 'text-red-500' : 'text-theme-on-surface';
            Collector::open('row', ['class' => 'w-full min-h-11 items-center gap-3 p-2'.($disabled ? ' opacity-50' : '')]);
            if ($icon = SuperNativeRenderer::icon($item['icon'] ?? null)) {
                Collector::leaf('icon', ['name' => $icon, 'ios' => SuperNativeRenderer::icon($item['ios'] ?? null), 'size' => 18, 'class' => $ink]);
            }
            Collector::leaf('text', ['text' => $item['label'], 'class' => 'flex-1 '.$ink]);
            Collector::close();
            if (! $disabled) {
                Collector::close();
            }
        }
        if ($scroll) {
            Collector::close();
        }
        Collector::close();
        Collector::close();
    }
}
