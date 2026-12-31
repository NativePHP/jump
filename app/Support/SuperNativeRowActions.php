<?php

declare(strict_types=1);

namespace App\Support;

use Closure;
use InvalidArgumentException;
use Native\Mobile\Edge\Layouts\Builders\NavAction;
use Native\Mobile\Edge\NativeElementCollector as Collector;
use Native\Mobile\Edge\SharedValue;

/** Local, revision-scoped menus and reveals. Only validated destinations can open. */
final class SuperNativeRowActions
{
    private string $revision = '';

    private array $rows = [];

    private array $pans = [];

    private ?array $overlay = null;

    public function begin(string $revision): void
    {
        if ($this->revision !== $revision) {
            $this->pans = [];
            $this->overlay = null;
        }
        $this->revision = $revision;
        $this->rows = [];
    }

    public static function check(array $node, Closure $destination): void
    {
        // Older Jump clients ignore tap_menu, but reject unknown row action groups.
        $items = $node['row_actions'] ?? [];
        $tap = $node['tap_menu'] ?? [];
        if (! is_array($items) || ! array_is_list($items) || (! $items && array_key_exists('row_actions', $node))
            || ! is_array($tap) || ! array_is_list($tap) || (! $tap && array_key_exists('tap_menu', $node))
            || count($items) + count($tap) > 12
            || ! in_array($node['type'] ?? '', ['row', 'column', 'pressable', 'text', 'icon', 'image'], true)
            || isset($node['control']) || isset($node['project_media']) || isset($node['drawing'])
            || isset($node['gestures']['swipe_left']) || isset($node['gestures']['swipe_right'])) {
            throw new InvalidArgumentException('Invalid preview row.');
        }
        $remaining = ['left' => 3, 'right' => 3, 'menu' => 6, 'popover' => 5, 'tap' => 10];
        foreach (array_merge($items, $tap) as $index => $item) {
            $group = $item['group'] ?? null;
            if (! is_array($item) || ! is_string($group) || empty($remaining[$group])
                || (($index >= count($items)) !== ($group === 'tap'))
                || ! is_string($item['label'] ?? null) || trim($item['label']) === '' || mb_strlen($item['label']) > 30
                || preg_match('/\p{Cc}/u', $item['label'])
                || ! is_string($item['icon'] ?? null) || ! preg_match('/^[a-z0-9_]{0,48}$/D', $item['icon'])
                || (array_key_exists('ios', $item) && ($item['icon'] === '' || SuperNativeRenderer::icon($item['ios']) === null))
                || ! is_string($item['color'] ?? null) || ! preg_match('/^#[a-f0-9]{6}$/iD', $item['color'])
                || ! in_array($item['placement'] ?? null, ['top', 'bottom'], true)
                || (array_key_exists('dividerBefore', $item) && ! is_bool($item['dividerBefore']))
                || (array_key_exists('destructive', $item) && ! is_bool($item['destructive']))
                || ! is_bool($item['confirm'] ?? null)) {
                throw new InvalidArgumentException('Invalid preview row action.');
            }
            $remaining[$group]--;
            SuperNativeMotion::checkTransition($item['transition'] ?? null);
            $destination($item['target'] ?? null);
        }
        $menu = $remaining['menu'] < 6;
        $popover = $remaining['popover'] < 5;
        if ($tap && ($menu || $popover || isset($node['to']) || isset($node['gestures']['long_press']) || isset($node['top_bar']))) {
            throw new InvalidArgumentException('Conflicting preview menu.');
        }
        if (($menu && $popover) || (($menu || $popover) && isset($node['gestures']['long_press']))) {
            throw new InvalidArgumentException('Conflicting preview long press.');
        }
    }

    public function event(string $revision, int $id, string $event, int $index): ?string
    {
        if ($this->revision !== $revision || ! isset($this->rows[$id])) {
            return null;
        }
        if ($event === 'dismiss') {
            if (($this->overlay[0] ?? null) === $id) {
                $this->overlay = null;
            }

            return null;
        }
        if ($event === 'open' && in_array('popover', array_column($this->rows[$id], 'group'), true)) {
            $this->overlay = [$id, -1];

            return null;
        }
        $item = $this->rows[$id][$index] ?? null;
        if (! $item || ! in_array($event, ['choose', 'confirm'], true)) {
            return null;
        }
        if ($event === 'confirm') {
            if (! $item['confirm'] || $this->overlay !== [$id, $index]) {
                return null;
            }
        } else {
            if ($item['group'] === 'popover' && $this->overlay !== [$id, -1]) {
                return null;
            }
            if ($item['confirm']) {
                $this->overlay = [$id, $index];

                return null;
            }
        }
        $this->overlay = null;
        unset($this->pans[$id]);

        return $item['target'];
    }

    public function transition(int $id, int $index): ?string
    {
        return $this->rows[$id][$index]['transition'] ?? null;
    }

    public function render(array $items, bool $pressable, Closure $content, ?string $transition = null): void
    {
        $id = count($this->rows) + 1;
        $this->rows[$id] = array_map(static fn ($item) => $item + ['transition' => $transition], $items);
        $args = "'{$this->revision}', {$id}";
        $groups = [];
        $attrs = ['ref' => 'preview-row-'.$id];
        $buttons = [];
        foreach ($items as $index => $item) {
            $group = $item['group'];
            $method = "previewRow({$args}, 'choose', {$index})";
            if ($group === 'menu' || $group === 'tap') {
                $attribute = $group === 'tap' ? 'menu' : 'context-menu';
                // Keep visual separators out of the row index and callback registry.
                if (($item['dividerBefore'] ?? false) && ! empty($attrs[$attribute])) {
                    $attrs[$attribute][] = NavAction::divider();
                }
                $action = NavAction::make("row-{$id}-{$index}")->label($item['label'])
                    ->destructive($item['destructive'] ?? $item['confirm'])->press($method);
                if ($item['icon'] !== '') {
                    $action->icon($item['icon'], ios: $item['ios'] ?? null);
                }
                $attrs[$attribute][] = $action;
            } elseif ($group === 'popover') {
                $attrs['_longPress'] = "previewRow({$args}, 'open', -1)";
                $buttons[] = [$item['label'], $method];
                $placement ??= $item['placement'];
            } else {
                $groups[$group][] = [$item, $method];
            }
        }
        if ($groups) {
            $pan = $this->pans[$id] ??= SharedValue::make();
            $stops = [0];
            foreach ($groups as $direction => $actions) {
                $stops[] = ($direction === 'left' ? -76 : 76) * count($actions);
            }
            sort($stops);
            Collector::open('gesture_area', ['pan-x' => $pan, 'snap-x' => $stops, 'class' => 'w-full overflow-hidden', 'ref' => 'reveal-'.$id]);
            Collector::open('column', ['class' => 'w-full overflow-hidden']);
            Collector::open('column', ['translate-x' => $pan, 'class' => 'w-full']);
        }
        $bubble = $buttons || in_array(true, array_column($items, 'confirm'), true);
        if ($bubble) {
            // Absolute popovers stretch to their anchor inside a flex column.
            Collector::open('column', ['class' => 'w-full']);
        }
        if (! $pressable && (isset($attrs['context-menu']) || isset($attrs['menu']))) {
            Collector::open('pressable', $attrs);
            $content([]);
            Collector::close();
        } else {
            $content($attrs);
        }
        if ($bubble) {
            $visible = ($this->overlay[0] ?? null) === $id;
            $pending = $visible ? $this->overlay[1] : -1;
            $dismiss = "previewRow({$args}, 'dismiss', -1)";
            if ($pending >= 0 && isset($items[$pending])) {
                $buttons = [['Cancel', $dismiss], ['Confirm '.$items[$pending]['label'], "previewRow({$args}, 'confirm', {$pending})"]];
            }
            Collector::open('popover', ['class' => 'absolute top-0 bottom-0 left-0 right-0', 'placement' => $placement ?? 'top', 'visible' => $visible, '_dismiss' => $dismiss]);
            Collector::open('row', ['class' => 'items-center gap-1 p-2']);
            foreach ($buttons as $position => [$label, $method]) {
                Collector::open('pressable', ['ref' => "preview-row-{$id}-item-{$position}", '_press' => $method, 'class' => 'min-w-[44px] min-h-[44px] items-center justify-center p-2']);
                Collector::leaf('text', ['text' => $label, 'class' => 'text-lg']);
                Collector::close();
            }
            Collector::close();
            Collector::close();
            Collector::close();
        }
        if ($groups) {
            Collector::close();
            foreach ($groups as $direction => $actions) {
                $width = count($actions) * 76;
                $stop = $direction === 'left' ? -$width : $width;
                $edge = $direction === 'left' ? 'right' : 'left';
                $motion = $pan->clamp(min(0, $stop), max(0, $stop))->add(-$stop);
                $shown = $pan->multiply(1 / $stop)->clamp(0, 1);
                Collector::open('row', ['class' => "absolute top-0 bottom-0 {$edge}-0 w-[{$width}px]", 'translate-x' => $motion, 'opacity' => $shown, 'scale' => $shown]);
                foreach ($actions as [$item, $method]) {
                    $hex = $item['color'];
                    $ink = (hexdec(substr($hex, 1, 2)) * 299 + hexdec(substr($hex, 3, 2)) * 587 + hexdec(substr($hex, 5, 2)) * 114) >= 150000 ? 'text-black' : 'text-white';
                    Collector::open('pressable', ['_press' => $method, 'class' => "w-[76px] h-full items-center justify-center gap-1 bg-[{$hex}]"]);
                    if ($item['icon'] !== '') {
                        Collector::leaf('icon', ['name' => $item['icon'], 'ios' => $item['ios'] ?? null, 'size' => 20, 'class' => $ink]);
                    }
                    Collector::leaf('text', ['text' => $item['label'], 'class' => 'text-xs text-center '.$ink]);
                    Collector::close();
                }
                Collector::close();
            }
            Collector::close();
            Collector::close();
        }
    }
}
