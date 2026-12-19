<?php

declare(strict_types=1);

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMText;
use Native\Mobile\Edge\ElementRegistry;
use Native\Mobile\Edge\NativeElementCollector as Collector;
use Native\Mobile\Skia\Node;
use Native\Mobile\Skia\Scene;

/** Only static geometry crosses the preview boundary. Jump owns the Skia scene. */
final class SuperNativeDrawing
{
    private const SHAPES = ['circle', 'ellipse', 'rect', 'line', 'path', 'polygon', 'polyline'];

    private const GRADIENTS = ['radialGradient', 'linearGradient'];

    private const NUMBER = '-?(?:[0-9]{1,5}(?:\.[0-9]{1,6})?|\.[0-9]{1,6})';

    private const ID = '[a-zA-Z_][a-zA-Z0-9_-]{0,63}';

    private int $count = 0;

    private array $gradients = [];

    private array $references = [];

    /** False leaves the original layout box intact, including on older plugin builds. */
    public static function render(mixed $drawing, string $class): bool
    {
        if (! is_array($drawing) || count($drawing) !== 2 || ! is_string($drawing['svg'] ?? null)
            || ! in_array($drawing['fit'] ?? null, ['contain', 'cover', 'fill'], true)
            || ! ElementRegistry::has('skia_canvas') || ! class_exists(DOMDocument::class)) {
            return false;
        }

        $svg = $drawing['svg'];
        // No declarations, processing instructions, entity references or prefixed namespaces.
        if ($svg === '' || strlen($svg) > 16384 || preg_match('/[^\x09\x0a\x0d\x20-\x7e]|[&!?]|xmlns:/', $svg)) {
            return false;
        }

        $doc = new DOMDocument;
        if (! $doc->loadXML($svg, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return false;
        }
        $root = $doc->documentElement;
        $parser = new self;
        $safe = $parser->element($root, '', 0);
        if ($safe === null || array_diff_key($parser->references, $parser->gradients)) {
            return false;
        }

        $width = (float) $root->getAttribute('width');
        $height = (float) $root->getAttribute('height');
        if ($width < 1 || $height < 1 || $width > 4096 || $height > 4096) {
            return false;
        }

        $scene = Scene::make($width, $height)->add(Node::svg($safe, 0, 0, $width, $height));
        Collector::leaf('skia_canvas', ['class' => $class, 'scene' => $scene, 'fit' => $drawing['fit']]);

        return true;
    }

    /** Rebuild from known tags and values. Never pass the remote document directly to Skia. */
    private function element(DOMElement $node, string $parent, int $depth): ?string
    {
        $tag = $node->tagName;
        $allowed = match ($parent) {
            '' => ['svg'],
            'svg', 'g' => ['defs', 'g', ...self::SHAPES, ...self::GRADIENTS],
            'defs' => self::GRADIENTS,
            'radialGradient', 'linearGradient' => ['stop'],
            default => [],
        };
        if (++$this->count > 128 || $depth > 8 || ! in_array($tag, $allowed, true)
            || ! in_array($node->namespaceURI, [null, 'http://www.w3.org/2000/svg'], true)) {
            return null;
        }

        $out = $tag === 'svg' ? '<svg xmlns="http://www.w3.org/2000/svg"' : '<'.$tag;
        $attrs = [];
        foreach ($node->attributes as $attribute) {
            $name = $attribute->nodeName;
            $value = trim($attribute->value);
            if (! $this->attribute($tag, $name, $value)) {
                return null;
            }
            $attrs[$name] = $value;
        }
        foreach (self::paints($attrs) as $name => $value) {
            $out .= ' '.$name.'="'.htmlspecialchars($value, ENT_QUOTES | ENT_XML1).'"';
        }
        $out .= '>';
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMText && trim($child->data) === '') {
                continue;
            }
            if (! $child instanceof DOMElement || ($body = $this->element($child, $tag, $depth + 1)) === null) {
                return null;
            }
            $out .= $body;
        }

        return $out.'</'.$tag.'>';
    }

    /** Skia's SVG parser skips CSS hex colours with alpha. Split out the matching paint opacity. */
    private static function paints(array $attrs): array
    {
        foreach (['fill' => 'fill-opacity', 'stroke' => 'stroke-opacity', 'stop-color' => 'stop-opacity'] as $name => $opacity) {
            if (! str_starts_with($attrs[$name] ?? '', '#')) {
                continue;
            }
            $hex = $attrs[$name];
            if (strlen($hex) <= 5) {
                $hex = preg_replace('/([a-f0-9])/i', '$1$1', $hex);
            }
            if (strlen($hex) === 9) {
                $existing = $attrs[$opacity] ?? '1';
                $alpha = (float) $existing / (str_ends_with($existing, '%') ? 100 : 1);
                $attrs[$opacity] = rtrim(rtrim(number_format($alpha * hexdec(substr($hex, 7)) / 255, 6, '.', ''), '0'), '.');
            }
            $attrs[$name] = substr($hex, 0, 7);
        }

        return $attrs;
    }

    private function attribute(string $tag, string $name, string $value): bool
    {
        if ($name === 'id' && in_array($tag, self::GRADIENTS, true)
            && preg_match('/^'.self::ID.'$/D', $value) && ! isset($this->gradients[$value])) {
            $this->gradients[$value] = true;

            return true;
        }
        if (in_array($name, ['fill', 'stroke'], true) && in_array($tag, self::SHAPES, true)
            && preg_match('/^url\(#('.self::ID.')\)$/D', $value, $m)) {
            $this->references[$m[1]] = true;

            return true;
        }

        return match ($name) {
            'viewBox' => $tag === 'svg' && self::numbers($value, 4, 4)
                && min(array_slice(preg_split('/[\s,]+/', $value), 2)) >= 1,
            'cx', 'cy', 'fx', 'fy', 'x', 'y', 'x1', 'x2', 'y1', 'y2', 'r', 'rx', 'ry', 'width', 'height',
            'stroke-width', 'stroke-dashoffset' => self::measure($value, 4096),
            'opacity', 'fill-opacity', 'stroke-opacity', 'stop-opacity', 'offset' => self::measure($value, 1, 0),
            'fill', 'stroke', 'stop-color' => (bool) preg_match('/^(?:#(?:[0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})|none|white|black|transparent)$/iD', $value),
            'stroke-linecap' => in_array($value, ['round', 'butt', 'square'], true),
            'stroke-linejoin' => in_array($value, ['round', 'bevel', 'miter'], true),
            'fill-rule' => in_array($value, ['evenodd', 'nonzero'], true),
            'gradientUnits' => in_array($value, ['objectBoundingBox', 'userSpaceOnUse'], true),
            'stroke-dasharray' => self::numbers($value, 1, 16, 0.25),
            'points' => in_array($tag, ['polygon', 'polyline'], true) && self::numbers($value, 4, 512),
            'd' => $tag === 'path' && strlen($value) <= 4096 && preg_match('/^[mM]/', $value)
                && self::numbers(trim(preg_replace('/[MmLlHhVvCcSsQqTtAaZz]/', ' ', $value)), 2, 512),
            'transform' => preg_match('/^rotate\(([^()]+)\)$/D', $value, $m)
                && (self::numbers($m[1], 1, 1) || self::numbers($m[1], 3, 3)),
            default => false,
        };
    }

    private static function measure(string $value, int $max, int $min = -4096): bool
    {
        return preg_match('/^'.self::NUMBER.'%?$/D', $value)
            && (float) $value >= $min && (float) $value <= (str_ends_with($value, '%') ? 100 : $max);
    }

    private static function numbers(string $value, int $min, int $max, float $floor = -4096): bool
    {
        $values = preg_split('/[\s,]+/', $value);
        if (count($values) < $min || count($values) > $max) {
            return false;
        }
        foreach ($values as $number) {
            if (! preg_match('/^'.self::NUMBER.'$/D', $number) || (float) $number < $floor || (float) $number > 4096) {
                return false;
            }
        }

        return true;
    }
}
