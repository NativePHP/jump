<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;
use Native\Mobile\Edge\NativeElementCollector as Collector;

final class SuperNativeScrolling
{
    private string $revision = '';

    private ?string $parent = null;

    private ?SuperNativeLive $parentFrame = null;

    public function behindSheet(?string $path = null, ?SuperNativeLive $frame = null): void
    {
        $this->parent = $path;
        $this->parentFrame = $frame;
    }

    public function background(array $data, ?SuperNativeLive $frame, array $values): void
    {
        // Never substitute sample content for a live page or reuse another account's frame.
        if ($this->parent === null || $frame?->account !== $this->parentFrame?->account
            || ! in_array($this->parent, array_column($data['screens'], 'path'), true)
            || (bool) ($data['live'] ?? false) !== (bool) $this->parentFrame) {
            return;
        }
        SuperNativeRenderer::render($data, $this->parent, $this->parentFrame, false, $values);
    }

    private int $count = 0;

    private int $active = 0;

    public function begin(string $revision): void
    {
        if ($revision !== $this->revision) {
            $this->active = 0;
            $this->revision = $revision;
        }
        $this->count = 0;
    }

    public function change(string $revision, int $id): void
    {
        if ($this->revision === $revision && $id >= 0 && $id <= $this->count) {
            $this->active = $id;
        }
    }

    public static function checkSheet(mixed $options, bool $pane = false): void
    {
        if (! is_array($options) || ! is_string($options['detents'] ?? null) ||
            strlen($options['detents']) > 60 || ! is_bool($options['permanent'] ?? null) || ($pane && $options['permanent'])) {
            throw new InvalidArgumentException('Invalid sheet settings.');
        }
        $heights = explode(',', $options['detents']);
        if (count($heights) > 6 || count(array_unique($heights)) !== count($heights)) {
            throw new InvalidArgumentException('Invalid number of sheet heights.');
        }
        foreach ($heights as $stop) {
            if ($stop === 'fit') {
                continue;
            }
            if ($pane ? (! preg_match('/^[1-9]\d{1,2}$/D', $stop) || (int) $stop < 48) : ! preg_match('/^(?:small|medium|large|0\.[1-9]\d?|1)$/D', $stop)) {
                throw new InvalidArgumentException('Invalid sheet height.');
            }
        }
    }

    public static function checkNode(array $node): void
    {
        if (isset($node['row_key']) && (! is_string($node['row_key']) || ! preg_match('/^row-[0-9a-f]{16}-\d{1,4}$/D', $node['row_key']))) {
            throw new InvalidArgumentException('Invalid list row identity.');
        }
        if (! isset($node['scrolling'])) {
            return;
        }
        $options = $node['scrolling'];
        $kind = $options['kind'] ?? '';
        if (! is_array($options) || count($options) !== 3 || ! in_array($kind, ['lazy_stack', 'sheet_pane', 'bottom_sheet'], true)
            || ($node['type'] ?? '') !== ($kind === 'lazy_stack' ? 'scroll_view' : 'column')
            || array_intersect(['control', 'project_media', 'gestures', 'drawing', 'top_bar', 'to'], array_keys($node))) {
            throw new InvalidArgumentException('Invalid preview layout.');
        }
        if ($kind === 'lazy_stack') {
            if (! is_int($options['padding'] ?? null) || $options['padding'] < 0 || $options['padding'] > 64 || ! is_bool($options['indicators'] ?? null)) {
                throw new InvalidArgumentException('Invalid list settings.');
            }
        } else {
            self::checkSheet($options, $kind === 'sheet_pane');
        }
    }

    public static function sheet(array $options, string $dismiss, callable $content): void
    {
        Collector::open('bottom_sheet', ['visible' => true, 'detents' => $options['detents'], 'permanent' => $options['permanent'], '_dismiss' => $dismiss]);
        Collector::open('column', ['class' => 'w-full']);
        $content();
        Collector::leaf('button', ['label' => 'Close', '_press' => $dismiss]);
        Collector::close();
        Collector::close();
    }

    public function render(array $node, array $attrs, callable $render): void
    {
        $layout = $node['scrolling'];
        $children = $node['children'] ?? [];
        if ($layout['kind'] === 'bottom_sheet') {
            $id = ++$this->count;
            Collector::open('pressable', $attrs + ['_press' => "previewSheet('{$this->revision}', {$id})"]);
            $render(array_slice($children, 0, 1));
            Collector::close();
            if ($id === $this->active) {
                self::sheet($layout, "previewSheet('{$this->revision}', 0)", fn () => $render(array_slice($children, 1)));
            }

            return;
        }
        $props = $layout['kind'] === 'sheet_pane'
            ? ['detents' => $layout['detents'], 'detent' => explode(',', $layout['detents'])[0], 'corner-radius' => 24]
            : ['shows-indicators' => $layout['indicators'], 'content-padding' => $layout['padding']];
        Collector::open($layout['kind'], $attrs + $props);
        $render($children);
        Collector::close();
    }
}
