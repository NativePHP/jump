<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Session-local state for a single preview screen. Never execute an expression
 * from a project. Callbacks carry only a local revision and a numeric node id.
 */
final class SuperNativeControls
{
    public readonly string $revision;

    private array $items = [];

    private array $media = [];

    private array $examples = [];

    private array $picks = [];

    private array $values = [];

    private array $secure = [];

    private array $drafts;

    public function __construct(array $screen, array $values = [])
    {
        $this->revision = substr(hash('sha256', serialize([$screen['path'], $screen['nodes']])), 0, 16);
        $this->collect($screen['nodes']);
        $this->values = $values[$this->revision] ?? [];
        $this->drafts = $values['drafts'] ?? [];
        foreach ($this->items as $c) {
            if (! $this->eligible($c) || ! isset($this->drafts[$c['draft']])) {
                continue;
            }
            $value = $this->drafts[$c['draft']];
            if ($this->accepts($c, $value)) {
                $this->values[$c['group']] = $c['kind'] === 'choice' ? $c['id'] : $value;
            }
        }
    }

    private function eligible(array $c): bool
    {
        return is_string($c['draft'] ?? null) && preg_match('/^[a-f0-9]{16}$/D', $c['draft']) && ! isset($this->secure[$c['group']]) && in_array($c['kind'], ['input', 'choice', 'select', 'slider', 'checkbox', 'toggle'], true);
    }

    private function accepts(array $c, mixed $value): bool
    {
        return match ($c['kind']) {
            'input' => is_string($value) && mb_strlen($value) <= $c['limit'],
            'choice' => is_string($value) && strlen($value) <= 192 && ($c['option'] ?? null) === $value,
            'select' => in_array($value, $c['options'], true),
            'slider' => self::number($value) && $value >= $c['min'] && $value <= $c['max'],
            default => is_bool($value),
        };
    }

    public function defaults(array $saved): array
    {
        $state = [];
        foreach ($this->items as $c) {
            if (! $this->eligible($c)) {
                continue;
            }
            $key = $c['draft'];
            if ($this->accepts($c, $saved[$key] ?? null)) {
                $state[$key] = $saved[$key];
            } elseif ($c['kind'] !== 'choice' || ! empty($c['selected'])) {
                $v = $c['option'] ?? $c['initial'] ?? null;
                if ($this->accepts($c, $v)) {
                    $state[$key] ??= $v;
                }
            }
        }

        return $state;
    }

    public function change(int $id): array
    {
        $c = $this->items[$id] ?? null;
        if (! $c || ! $this->eligible($c)) {
            return [];
        }
        $value = $c['kind'] === 'choice' ? ($c['option'] ?? null) : $this->value($c);

        return $this->accepts($c, $value) ? [$c['draft'] => $value] : [];
    }

    public function bound(array $bindings, string $name): mixed
    {
        $key = $bindings[$name] ?? null;

        return is_string($key) ? ($this->drafts[$key] ?? null) : null;
    }

    public function style(array $attrs, array $bindings, int $tick = 0, array $plugins = []): array
    {
        $get = fn ($key) => is_string($bindings[$key] ?? null) ? ($this->drafts[$bindings[$key]] ?? null) : null;
        if (is_string($text = $get('text'))) {
            unset($attrs['text_parts']);
            if (isset($bindings['paragraph'])) {
                $blocks = preg_split('/\R\s*\R/u', trim($text), 101);
                $index = min(99, max(0, (int) $bindings['paragraph'] - 1));
                $text = $blocks[$index] ?? ($index === 1 ? $blocks[0] : '');
                $text = Str::limit($text, 80);
            }
            $attrs['text'] = $text;
        }
        $class = $attrs['class'] ?? '';
        if (self::number($size = $get('size')) && $size >= 8 && $size <= 96) {
            $class = preg_replace('~(?<!\S)(?:text-(?:xs|sm|base|lg|\d*xl|\[\d+\])|min-h-\[\d+\]|leading-\S+)(?!\S)~', '', $class).' text-['.round($size).']';
        }
        if (is_string($color = $get('color')) && preg_match('/^#[a-f0-9]{6}$/iD', $color)) {
            $class = preg_replace('~(?<!\S)(?:dark:|ios:|android:)*text-(?:theme-|\[?#|white|black|[a-z]+-\d)\S*~', '', $class).' text-['.$color.']';
        }
        if (in_array($align = $get('align'), ['Left', 'Center', 'Right'], true)) {
            $class = preg_replace('~(?<!\S)text-(?:left|center|right)(?!\S)~', '', $class).' text-'.strtolower($align);
        }
        if (self::number($value = $get('value'))) {
            $attrs['text'] = str_replace('[value]', (string) $value, $attrs['text'] ?? '[value]');
        }
        if (is_bool($plate = $get('plate'))) {
            $class = preg_replace('~(?<!\S)bg-\S+~', '', $class).($plate ? ' bg-black/80' : '');
        }
        if (in_array($animation = $get('animation'), ['Pop', 'Karaoke'], true)) {
            $words = preg_split('/\s+/u', trim($attrs['text'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if ($words) {
                $i = $tick % count($words);
                $attrs['text'] = $animation === 'Pop' ? $words[$i] : implode(' ', array_slice($words, 0, $i + 1));
                unset($attrs['text_parts']);
            }
        }
        if (($bindings['adapter'] ?? null) === 'scrolling-text') {
            $words = preg_split('/\s+/u', trim($attrs['text'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $speed = $get('scroll');
            $elapsed = $plugins['elapsed'] ?? $tick;
            $delay = in_array($get('countdown'), ['3 s', '5 s', '10 s'], true) ? (int) $get('countdown') : 0;
            if (!($plugins['playing'] ?? true) && !$elapsed) {
                $delay = 0;
            }
            $tick = max(0, $elapsed - (int) ceil($delay / 2));
            $offset = (int) ($tick * (self::number($speed) ? max(0, min(300, $speed)) : 60) / 30);
            $attrs['text'] = implode(' ', array_slice($words, min($offset, max(0, count($words) - 8)), 28));
        }
        if (isset($bindings['mirror']) && (($get('mirror') === true) !== ($plugins['mirror'] ?? false))) {
            preg_match_all('/\X/u', $attrs['text'] ?? '', $parts);
            $attrs['text'] = implode('', array_reverse($parts[0]));
            unset($attrs['text_parts']);
        }
        if (isset($delay) && $elapsed * 2 < $delay) {
            $attrs['text'] = (string) ($delay - $elapsed * 2);
        }
        $attrs['class'] = trim($class);

        return $attrs;
    }

    public function face(array $bindings): ?string
    {
        $key = $bindings['font'] ?? null;

        return match (is_string($key) ? ($this->drafts[$key] ?? null) : null) {
            'Helvetica Neue' => 'HelveticaNeue-Bold','Avenir Next' => 'AvenirNext-Bold','Georgia' => 'Georgia-Bold','Baskerville' => 'Baskerville-Bold','Optima' => 'Optima-Bold','Chalkboard' => 'ChalkboardSE-Bold','System' => '',default => null,
        };
    }

    private static function valid(bool $ok): void
    {
        if (! $ok) {
            throw new InvalidArgumentException('Invalid preview control.');
        }
    }

    private static function number(mixed $v): bool
    {
        return (is_float($v) || is_int($v)) && is_finite($v) && abs($v) <= 1e9;
    }

    private static function scalar(mixed $v): bool
    {
        return is_bool($v) || self::number($v) || (is_string($v) && mb_strlen($v) <= 2000);
    }

    public static function check(mixed $c): void
    {
        self::valid(is_array($c) && count($c) <= 16 && is_int($c['id'] ?? null) && $c['id'] > 0 && $c['id'] <= 10000
            && is_string($c['group'] ?? null) && preg_match('/^[a-f0-9]{16}$/D', $c['group']) === 1
            && in_array($c['kind'] ?? null, ['choice', 'radio', 'toggle', 'checkbox', 'input', 'slider', 'select', 'read', 'change'], true));
        foreach (['filled', 'selected', 'secure', 'multiline'] as $key) {
            self::valid(! isset($c[$key]) || is_bool($c[$key]));
        }
        foreach (['initial', 'operand'] as $key) {
            self::valid(! isset($c[$key]) || self::scalar($c[$key]));
        }
        foreach (['min', 'max', 'step'] as $key) {
            self::valid(! isset($c[$key]) || self::number($c[$key]));
        }
        if ($c['kind'] === 'slider') {
            self::valid(isset($c['min'],$c['max']) && $c['min'] < $c['max'] && ($c['step'] ?? 0) >= 0 && self::number($c['initial'] ?? null));
        }
        if ($c['kind'] === 'input') {
            self::valid(is_int($c['limit'] ?? null) && $c['limit'] > 0 && $c['limit'] <= 2000);
        }
        if ($c['kind'] === 'select') {
            self::valid(is_array($c['options'] ?? null) && array_is_list($c['options']) && count($c['options']) > 0 && count($c['options']) <= 60);
            foreach ($c['options'] as $option) {
                self::valid(is_string($option) && mb_strlen($option) <= 120);
            }
            self::valid(in_array($c['initial'] ?? null, $c['options'], true));
        }
        if ($c['kind'] === 'change') {
            self::valid(in_array($c['op'] ?? null, ['set', 'adjust', 'reset', 'toggle'], true));
        }
        if ($c['kind'] === 'read') {
            self::valid(is_string($c['calc'] ?? '') && mb_strlen($c['calc'] ?? '') <= 64);
        }
    }

    private function collect(array $nodes): void
    {
        foreach ($nodes as $node) {
            if ($m = $node['project_media'] ?? null) {
                $this->media[$m['id']] = $m['operation'];
            }
            if ($c = $node['control'] ?? null) {
                $this->items[$c['id']] = $c;
                if ($c['secure'] ?? false) {
                    $this->secure[$c['group']] = true;
                }
                if (in_array($c['kind'], ['choice', 'radio'], true)) {
                    $this->examples[$c['group']][(int) ($c['selected'] ?? false)] ??= $node;
                    if ($c['selected'] ?? false) {
                        $this->picks[$c['group']] = $c['id'];
                    }
                }
            }
            $this->collect($node['children'] ?? []);
        }
    }

    public function media(string $revision, int $id): ?string
    {
        return $revision === $this->revision ? ($this->media[$id] ?? null) : null;
    }

    public function update(string $revision, int $id, mixed $value, bool $tap): ?array
    {
        $c = $this->items[$id] ?? null;
        if (! $c || $this->revision !== $revision || $tap !== in_array($c['kind'], ['choice', 'radio', 'change'], true)) {
            return null;
        }
        $g = $c['group'];
        $current = $this->values[$g] ?? $c['initial'] ?? null;
        $next = match ($c['kind']) {
            'choice', 'radio' => $id,
            'change' => match ($c['op']) {
                'set' => $c['operand'] ?? null,
                'toggle' => is_bool($current) ? ! $current : null,
                'reset' => $c['initial'] ?? null,
                'adjust' => self::number($current) && self::number($c['operand'] ?? null) ? $current + $c['operand'] : null,
            },
            'slider' => is_numeric($value) ? (float) $value : null,
            'toggle','checkbox' => is_bool($value) ? $value : null,
            'input' => is_string($value) ? mb_substr($value, 0, $c['limit']) : null,
            'select' => in_array($value, $c['options'], true) ? $value : null,
            default => null,
        };
        if (($c['type'] ?? '') === 'number' && is_numeric($next)) {
            $next = (float) $next;
        }
        if ((is_float($next) || is_int($next)) && ! in_array($c['kind'], ['choice', 'radio'], true)) {
            $next = round(min($c['max'] ?? 1e9, max($c['min'] ?? -1e9, $next)), 6);
        }
        if (! self::scalar($next) || (($c['type'] ?? '') === 'number' && ! self::number($next))) {
            return null;
        }
        $this->values[$g] = $next;

        return $this->values;
    }

    public function value(array $c): mixed
    {
        return $this->values[$c['group']] ?? $c['initial'] ?? null;
    }

    public function label(array $c): string
    {
        $v = $this->value($c);
        $calc = $c['calc'] ?? '';
        if ($calc === 'length') {
            return (string) mb_strlen((string) $v);
        }
        if (self::number($v) && str_starts_with($calc, 'multiply:') && is_numeric(substr($calc, 9))) {
            return (string) round($v * (float) substr($calc, 9), 6);
        }

        return is_bool($v) ? ($v ? 'Yes' : 'No') : (string) $v;
    }

    public function picked(array $c): bool
    {
        return ($this->values[$c['group']] ?? $this->picks[$c['group']] ?? null) === $c['id'];
    }

    /** Move just the paint between siblings, keeping each option's text, icon and size. */
    public function choice(array $node): array
    {
        $c = $node['control'];
        $on = $this->picked($c);
        // A swatch's paint is its value. Only move the selection ring.
        if (is_string($c['option'] ?? null) && preg_match('/^#[a-f0-9]{6}$/iD', $c['option'])) {
            if ($on) {
                $node['attrs']['class'] = trim(($node['attrs']['class'] ?? '').' border-2 border-theme-primary');
            }

            return $node;
        }
        $pair = $this->examples[$c['group']];
        if ($on !== ($c['selected'] ?? false) && isset($pair[(int) $on])) {
            $node = self::paint($node, $pair[(int) $on]);
        }
        if ($on && (! isset($pair[1],$pair[0]) || self::colors($pair[1]) === self::colors($pair[0]))) {
            $node['attrs']['class'] = trim(($node['attrs']['class'] ?? '').' border-2 border-theme-primary bg-theme-primary/10');
        }

        return $node;
    }

    private const COLOR = '~^(?:(?:ios|android|dark):)*(?:bg-|border-(?![0-9]+$)|text-(?:theme-|\[?#|[a-z]+-[0-9]+|white|black))~';

    private static function colors(array $node): array
    {
        return array_values(preg_grep(self::COLOR, explode(' ', $node['attrs']['class'] ?? '')));
    }

    private static function paint(array $node, array $example): array
    {
        if ($node['type'] === $example['type']) {
            $classes = preg_grep(self::COLOR, explode(' ', $node['attrs']['class'] ?? ''), PREG_GREP_INVERT);
            $node['attrs']['class'] = trim(implode(' ', [...$classes, ...self::colors($example)]));
            foreach ($node['children'] ?? [] as $i => $child) {
                if (isset($example['children'][$i])) {
                    $node['children'][$i] = self::paint($child, $example['children'][$i]);
                }
            }
        }

        return $node;
    }

    /** Only a matching non-sensitive field can prefill the existing live review sheet. */
    public function draft(array $fields): array
    {
        $draft = [];
        foreach ($fields as $i => $field) {
            $group = substr(hash('sha256', 'form.'.$field['name']), 0, 16);
            if (isset($this->secure[$group])) {
                continue;
            }
            $value = $this->values[$group] ?? null;
            if (is_string($value) && ($field['type'] !== 'select' || in_array($value, $field['options'], true))) {
                $draft[$i] = $value;
            } elseif (is_bool($value) && $field['type'] === 'toggle') {
                $draft[$i] = $value ? '1' : '0';
            }
        }

        return $draft;
    }
}
