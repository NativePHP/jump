<?php

use App\Support\SuperNativeDrawing;
use App\Support\SuperNativeRenderer;
use Native\Mobile\Edge\CallbackRegistry;
use Native\Mobile\Edge\NativeElementCollector as Collector;

it('draws the resting breathing ring and glow as static local Skia scenes', function () {
    $glow = <<<'SVG'
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100" width="100" height="100">
          <defs><radialGradient id="g" cx="50%" cy="50%" r="50%">
            <stop offset="0%" stop-color="#F6C77D" stop-opacity="0.4"/>
            <stop offset="100%" stop-color="#F6C77D" stop-opacity="0"/>
          </radialGradient></defs>
          <circle cx="50" cy="50" r="50" fill="url(#g)"/>
        </svg>
        SVG;
    $ring = <<<'SVG'
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 120" width="120" height="120">
          <g transform="rotate(-90 60 60)">
            <circle cx="60" cy="60" r="52" fill="none" stroke="#F6C77D" stroke-width="2" stroke-opacity=".6" stroke-linecap="round" stroke-dasharray="320 8"/>
          </g>
        </svg>
        SVG;

    $registry = new CallbackRegistry;
    $roots = Collector::captureRoots(function () use ($glow, $ring) {
        expect(SuperNativeDrawing::render(['svg' => $glow, 'fit' => 'fill'], 'absolute top-0 w-56 h-56'))->toBeTrue()
            ->and(SuperNativeDrawing::render(['svg' => $ring, 'fit' => 'contain'], 'w-44 h-44'))->toBeTrue();
    });
    expect($roots)->toHaveCount(2);
    [$halo, $circle] = array_map(fn ($root) => $root->toArray($registry), $roots);
    expect($halo['type'])->toBe('skia_canvas')
        ->and($halo['layout']['width'])->toEqual(224)
        ->and($halo['props']['fit'])->toBe('fill')
        ->and($halo['props']['scene'])->toContain('radialGradient', 'url(#g)', '#F6C77D')
        ->and($circle['layout']['height'])->toEqual(176)
        ->and($circle['props']['fit'])->toBe('contain')
        ->and($circle['props']['scene_path'])->toBe('')
        ->and($registry->expressions())->toBeEmpty();
    $scene = json_decode($circle['props']['scene'], true, flags: JSON_THROW_ON_ERROR);
    expect($scene['nodes'])->toHaveCount(1)
        ->and($scene['nodes'][0]['type'])->toBe('svg')
        ->and($scene['nodes'][0]['document'])->toContain('rotate(-90 60 60)', 'stroke-dasharray="320 8"')
        ->and($scene['width'])->toBe(120)
        ->and($scene['gestures'])->toBeEmpty();
});

it('leaves no native nodes for invalid or executable drawing payloads', function () {
    $wrap = fn ($body) => '<svg width="90" height="90">'.$body.'</svg>';
    $valid = $wrap('<circle cx="45" cy="45" r="44"/>');
    $drawings = [
        null, 'invalid', [], ['svg' => $valid], ['svg' => [], 'fit' => 'fill'],
        ['svg' => $valid, 'fit' => 'stretch'],
        ['svg' => $valid, 'fit' => 'fill', '_press' => 'showCamera'],
        ['scene' => ['type' => 'shader'], 'fit' => 'cover'],
    ];
    foreach ([
        '', '<svg>', '<svg width="0" height="12"/>', '<svg width="8192" height="10"/>',
        '<svg width="10" height="10" viewBox="0 0 0 0"/>',
        '<?xml-stylesheet href="https://example.com"?>'.$valid,
        '<!DOCTYPE svg [<!ENTITY ex SYSTEM "file:///etc/passwd">]>'.$wrap('&ex;'),
        $wrap('<script>hello()</script>'),
        $wrap('<style>circle {fill:red}</style>'),
        $wrap('<image href="https://example.com/photo"/>'),
        $wrap('<path d="M10,10 L20,20" onload="hello()"/>'),
        $wrap('<circle r="1" fill="url(https://example.com)"/>'),
        $wrap('<circle r="1" fill="url(#missing)"/>'),
        $wrap('<circle r="1" fill="&#x72;ed"/>'),
        $wrap('<circle r="1" style="fill:url(file:///tmp/local)"/>'),
        $wrap('<circle xmlns="urn:other" r="3"/>'),
        $wrap('<circle r="3"><animate attributeName="r"/></circle>'),
        $wrap('<circle r="1e999"/>'), $wrap('<path d="M0 0 L1000000 22"/>'),
        $wrap('<defs><radialGradient id="g"/><linearGradient id="g"/></defs>'),
        $wrap(str_repeat('<g>', 9).str_repeat('</g>', 9)),
        $wrap(str_repeat('<circle r="1"/>', 128)),
        $wrap(str_repeat(' ', 16384)),
    ] as $svg) {
        $drawings[] = ['svg' => $svg, 'fit' => 'contain'];
    }

    foreach ($drawings as $index => $drawing) {
        $roots = Collector::captureRoots(function () use ($drawing, $index) {
            $this->assertFalse(SuperNativeDrawing::render($drawing, 'w-20 h-20'), "Drawing #{$index} should be rejected");
        });
        expect($roots)->toBeEmpty();
    }
});

it('keeps both radial gradients and converts translucent ring paints for the Skia SVG parser', function () {
    $orb = <<<'SVG'
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 300 300" width="300" height="300">
          <defs>
            <radialGradient id="orbGlow" cx="50%" cy="50%" r="50%">
              <stop offset="0%" stop-color="#ffcc88" stop-opacity="0.40"/>
              <stop offset="55%" stop-color="#ffcc88" stop-opacity="0.18"/>
              <stop offset="100%" stop-color="#ffcc88" stop-opacity="0"/>
            </radialGradient>
            <radialGradient id="orbCore" cx="50%" cy="50%" r="50%">
              <stop offset="0%" stop-color="#ffcc88" stop-opacity="0.30"/>
              <stop offset="100%" stop-color="#ffcc88" stop-opacity="0.02"/>
            </radialGradient>
          </defs>
          <circle cx="150" cy="150" r="150" fill="url(#orbGlow)"/>
          <circle cx="150" cy="150" r="118" fill="none" stroke="#ffcc8840" stroke-width="1"/>
          <circle cx="150" cy="150" r="96" fill="url(#orbCore)" stroke="#ffcc8880" stroke-width="1.5"/>
          <circle cx="150" cy="150" r="74" fill="none" stroke="#ffcc8850" stroke-width="1"/>
        </svg>
        SVG;
    $canvas = Collector::capture(fn () => SuperNativeDrawing::render(['svg' => $orb, 'fit' => 'contain'], 'w-[300] h-[300]'));
    $props = $canvas->toArray(new CallbackRegistry)['props'];
    $scene = json_decode($props['scene'], true, flags: JSON_THROW_ON_ERROR);
    $document = $scene['nodes'][0]['document'];
    expect($scene['width'])->toBe(300)
        ->and($scene['height'])->toBe(300)
        ->and(substr_count($document, '<circle '))->toBe(4)
        ->and($document)->toContain('fill="url(#orbGlow)"', 'fill="url(#orbCore)"', 'offset="55%"', 'stop-opacity="0.18"')
        ->and($document)->toContain('stroke="#ffcc88"', 'stroke-opacity="0.501961"', 'stroke-width="1.5"')
        ->and($document)->not->toContain('#ffcc8880');
});

it('multiplies the alpha channel by existing paint opacity independently of group opacity', function () {
    $svg = <<<'SVG'
        <svg width="50" height="50">
          <defs><radialGradient id="halo"><stop offset="0" stop-color="#abc8" stop-opacity="75%"/></radialGradient></defs>
          <g opacity="0.3"><circle r="20" cx="25" cy="25" fill="#e65a" fill-opacity="0.75" stroke="#12345600"/></g>
        </svg>
        SVG;
    $canvas = Collector::capture(fn () => SuperNativeDrawing::render(['svg' => $svg, 'fit' => 'cover'], 'w-16 h-16'));
    $props = $canvas->toArray(new CallbackRegistry)['props'];
    $scene = json_decode($props['scene'], true, flags: JSON_THROW_ON_ERROR);
    expect($scene['nodes'][0]['document'])->toContain(
        'stop-color="#aabbcc" stop-opacity="0.4"', 'fill="#ee6655" fill-opacity="0.5"', 'stroke-opacity="0"', '<g opacity="0.3">',
    );
});

it('renders drawing metadata only on an empty box and keeps fallback layout for invalid data', function () {
    $box = [
        'type' => 'column', 'attrs' => ['class' => 'absolute w-56 h-56'],
        'drawing' => ['fit' => 'contain', 'svg' => '<svg width="300" height="300"><circle cx="150" cy="150" r="120" fill="#ffcc88"/></svg>'],
    ];
    $invalid = $box;
    $invalid['drawing']['svg'] = '<svg width="1" height="1"><script/></svg>';
    $content = $box + ['children' => [['type' => 'text', 'attrs' => ['text' => 'Breathe in']]]];
    $data = [
        'version' => 1, 'name' => 'Player', 'home' => '/s1',
        'screens' => [['path' => '/s1', 'nodes' => [$box, $invalid, $content]]],
    ];
    SuperNativeRenderer::validate($data);
    $tree = Collector::capture(fn () => SuperNativeRenderer::render($data, '/s1'))->toArray(new CallbackRegistry);
    [$drawing, $blank, $label] = $tree['children'];
    expect($drawing['type'])->toBe('skia_canvas')
        ->and($blank['type'])->toBe('column')
        ->and($blank['layout'])->toBe($drawing['layout'])
        ->and($label['type'])->toBe('column')
        ->and($label['children'][0]['props']['text'])->toBe('Breathe in');
});
