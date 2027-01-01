<?php

use App\Support\ImportedElement;
use App\Support\ImportedTheme;
use App\Support\NativeFrame;
use App\Support\SuperNativeControls;
use App\Support\SuperNativeLive;
use App\Support\SuperNativeRenderer;
use Native\Mobile\Edge\CallbackRegistry;
use Native\Mobile\Edge\NativeElementCollector as Collector;
use Native\Mobile\Facades\Device;
use Native\Mobile\UI\Theme;

beforeEach(function () {
    $this->preview = [
        'version' => 1,
        'theme' => ['light' => ['primary' => '#E64066'], 'dark' => ['primary' => '#FA98AC']],
        'home' => '/s1',
        'screens' => [
            [
                'path' => '/s1',
                'tabs' => [
                    ['label' => 'Home', 'url' => '/s1', 'ios' => 'house.fill'],
                    ['label' => 'Runs', 'url' => '/s2', 'ios' => 'calendar'],
                ],
                'nodes' => [[
                    'type' => 'scroll_view',
                    'attrs' => ['class' => 'w-full h-full safe-area'],
                    'children' => [[
                        'type' => 'pressable', 'to' => '/s2',
                        'attrs' => ['class' => 'bg-theme-primary px-4'],
                        'children' => [['type' => 'text', 'attrs' => ['text' => 'See runs']]],
                    ]],
                ]],
            ],
            ['path' => '/s2', 'nodes' => [['type' => 'pressable', 'to' => 'back']]],
        ],
    ];
});

it('renders inside Jump without changing the theme or replacing the shell controls', function () {
    $theme = Theme::all();
    $registry = new CallbackRegistry;
    SuperNativeRenderer::validate($this->preview);
    $tree = Collector::capture(function () {
        Collector::open('column', []);
        Collector::leaf('text', ['text' => 'Exit', '_press' => 'stopPreview']);
        SuperNativeRenderer::render($this->preview, '/s1');
        Collector::close();
    })->toArray($registry);
    [$header, $preview, $tabs] = $tree['children'];
    [$body] = $preview['children'];
    $button = $body['children'][0];
    expect($header['props']['text'])->toBe('Exit')
        ->and($preview['layout']['flex_grow'])->toEqual(1)
        ->and($tabs['type'])->toBe('row')
        ->and($body['type'])->toBe('scroll_view')
        ->and($body['layout']['flex_grow'])->toEqual(1)
        ->and($button['style']['bg_color'])->toBe('#E64066')
        ->and($button['props']['dark_bg_color'])->toBe('#FA98AC')
        ->and($button['children'][0]['props']['text'])->toBe('See runs')
        ->and($button['on_press'])->toBe($registry->expressions()["go('/s2')"])
        ->and($tabs['children'][1]['on_press'])->toBe($button['on_press'])
        ->and($tabs['children'][0]['on_press'])->toBe($registry->expressions()["go('/s1')"])
        ->and(Theme::all())->toBe($theme);

    $next = Collector::capture(fn () => SuperNativeRenderer::render($this->preview, '/s2'))->toArray($registry);
    expect($next['children'][0]['on_press'])->toBe($registry->expressions()["go('back')"]);
});

it('hides horizontal scrollbars by default and respects an explicit boolean override', function () {
    $this->preview['screens'][1]['nodes'] = [
        ['type' => 'scroll_view', 'attrs' => ['horizontal' => true]],
        ['type' => 'scroll_view', 'attrs' => ['horizontal' => true, 'shows_indicators' => false]],
        ['type' => 'scroll_view', 'attrs' => ['horizontal' => true, 'shows_indicators' => true]],
        ['type' => 'scroll_view', 'attrs' => ['horizontal' => true, 'shows_indicators' => 'false']],
        ['type' => 'scroll_view', 'attrs' => ['scroll_anchor' => 'bottom']],
    ];
    SuperNativeRenderer::validate($this->preview);
    $tree = Collector::capture(fn () => SuperNativeRenderer::render($this->preview, '/s2'))->toArray(new CallbackRegistry);
    [$legacy, $hidden, $visible, $invalid, $vertical] = $tree['children'];
    expect($legacy['props']['horizontal'])->toBeTrue()
        ->and($legacy['props']['shows_indicators'])->toBeFalse()
        ->and($hidden['props']['shows_indicators'])->toBeFalse()
        ->and($visible['props']['shows_indicators'])->toBeTrue()
        ->and($invalid['props']['shows_indicators'])->toBeFalse()
        ->and($vertical['props']['scroll_anchor'])->toBe('bottom')
        ->and($vertical['props'])->not->toHaveKey('shows_indicators');
});

it('allows only a bottom anchor on a vertical preview scroller', function () {
    $this->preview['screens'][1]['nodes'] = [
        ['type' => 'scroll_view', 'attrs' => ['scroll_anchor' => 'bottom']],
        ['type' => 'scroll_view', 'attrs' => ['scroll_anchor' => 'bottom', 'horizontal' => true]],
        ['type' => 'scroll_view', 'attrs' => ['scroll_anchor' => 'elsewhere']],
        ['type' => 'row', 'attrs' => ['scroll_anchor' => 'bottom']],
    ];
    $tree = Collector::capture(fn () => SuperNativeRenderer::render($this->preview, '/s2'))->toArray(new CallbackRegistry);
    [$chat, $carousel, $invalid, $row] = $tree['children'];
    expect($chat['props']['scroll_anchor'])->toBe('bottom')
        ->and($carousel['props']['scroll_anchor'] ?? null)->toBeNull()
        ->and($invalid['props']['scroll_anchor'] ?? null)->toBeNull()
        ->and($row['props']['scroll_anchor'] ?? null)->toBeNull();
});

it('keeps text literal and ignores remote callback, device and template instructions', function () {
    $literal = '<?php abort(500) ?> {{ 2+2 }}';
    $this->preview['screens'][1]['nodes'] = [[
        'type' => 'text',
        'attrs' => ['class' => 'text-[18]', 'text' => $literal, '_press' => 'showCamera', 'href' => 'file:///tmp/secret'],
    ], [
        'type' => 'image', 'attrs' => ['src' => 'https://images.unsplash.com/photo-123?fit=crop&w=200'],
    ]];
    $registry = new CallbackRegistry;
    $tree = Collector::capture(fn () => SuperNativeRenderer::render($this->preview, '/s2'))->toArray($registry);
    expect($tree['children'][0]['props']['text'])->toBe($literal)
        ->and($tree['children'][1]['props']['src'])->toBe('https://images.unsplash.com/photo-123?fit=crop&w=200')
        ->and($registry->expressions())->toBeEmpty()
        ->and(json_encode($tree))->not->toContain('showCamera', 'secret');
});

it('renders only a fixed-origin project image in design and live previews', function (bool $live) {
    $key = '12345678-1234-1234-1234-123456789abc/1234567890abcdef';
    $this->preview['live'] = $live;
    $this->preview['screens'][1]['name'] = 'Cover';
    $this->preview['screens'][1]['nodes'] = [[
        'type' => 'column', 'attrs' => ['class' => 'w-20 h-20 object-contain', 'src' => 'file:///private'],
        'project_image' => $key, 'children' => [],
    ]];
    $frame = $live ? SuperNativeLive::fromResponse($this->preview, '/s2', [
        'screen' => $this->preview['screens'][1], 'account' => 'Tester', 'actions' => [],
    ]) : null;
    SuperNativeRenderer::validate($this->preview);
    $tree = Collector::capture(fn () => SuperNativeRenderer::render($this->preview, '/s2', $frame))->toArray(new CallbackRegistry);
    expect($tree['children'][0]['type'])->toBe('image')
        ->and($tree['children'][0]['props']['src'])->toBe('https://app.supernative.app/jump/assets/'.$key)
        ->and(json_encode($tree))->not->toContain('file:///private');
})->with([false, true]);

it('shares one phone clock across text leaves and falls back to UTC when unavailable', function (?string $zone) {
    $timezone = date_default_timezone_get();
    $this->travelTo('2026-12-18 12:00:00 UTC');
    Device::shouldReceive('getTimezone')->once()->andReturn($zone);
    $this->preview['screens'][1]['nodes'] = [
        ['type' => 'text', 'attrs' => ['text_parts' => [['clock' => 'greeting'], ', {user.name}']]],
        ['type' => 'text', 'attrs' => ['text_parts' => [['clock' => 'date:iso'], ' ', ['clock' => 'time']]]],
        ['type' => 'text', 'attrs' => ['text_parts' => [str_repeat('я', 1999), ['clock' => 'date:smart']]]],
    ];
    $tree = Collector::capture(fn () => SuperNativeRenderer::render($this->preview, '/s2'))->toArray(new CallbackRegistry);
    expect($tree['children'][0]['props']['text'])->toBe('Good afternoon, {user.name}')
        ->and($tree['children'][1]['props']['text'])->toBe('2026-12-18 12:00 PM')
        ->and($tree['children'][2]['props']['text'])->toBe(str_repeat('я', 1999).'T')
        ->and(date_default_timezone_get())->toBe($timezone);
})->with([null, 'Invalid/Zone']);

it('keeps fallback text for malformed clock parts without interpreting raw formats or templates', function () {
    Device::shouldReceive('getTimezone')->never();
    $bad = [
        'not a list', [], [['clock' => ['time']]], [['clock' => 'Y-m-d']],
        [['clock' => 'date', 'extra' => 'x']], ['clock' => 'time'], [123],
        array_fill(0, 129, ['clock' => 'greeting']),
    ];
    $this->preview['screens'][1]['nodes'] = array_map(static fn ($parts) => [
        'type' => 'text', 'attrs' => ['text' => '{today}', 'text_parts' => $parts],
    ], $bad);
    $tree = Collector::capture(fn () => SuperNativeRenderer::render($this->preview, '/s2'))->toArray(new CallbackRegistry);
    foreach ($tree['children'] as $node) {
        expect($node['props']['text'])->toBe('{today}');
    }
});

it('rejects invalid elements on any screen before accepting an update', function (array $node) {
    $this->preview['screens'][1]['nodes'] = [$node];
    expect(fn () => SuperNativeRenderer::validate($this->preview))->toThrow(InvalidArgumentException::class);
})->with([
    'native plugin' => [['type' => 'camera']],
    'browser' => [['type' => 'web_view']],
    'playback URL' => [['type' => 'column', 'project_media' => ['id' => 1, 'operation' => 'audio/https://localhost/private']]],
    'playback injection' => [['type' => 'column', 'project_media' => ['id' => "2);stopPreview('", 'operation' => 'stop']]],
    'playback traversal' => [['type' => 'column', 'project_media' => ['id' => 2, 'operation' => 'video/12345678-1234-1234-1234-123456789abc/../../private']]],
    'project image URL' => [['type' => 'column', 'project_image' => 'https://localhost/secret']],
    'project image traversal' => [['type' => 'column', 'project_image' => '12345678-1234-1234-1234-123456789abc/../../private']],
    'project image query' => [['type' => 'column', 'project_image' => '12345678-1234-1234-1234-123456789abc/1234567890abcdef?url=foo']],
    'project image children' => [['type' => 'column', 'project_image' => '12345678-1234-1234-1234-123456789abc/1234567890abcdef', 'children' => [['type' => 'text']]]],
    'local image' => [['type' => 'image', 'attrs' => ['src' => 'file:///tmp/private.png']]],
    'spoofed host' => [['type' => 'image', 'attrs' => ['src' => 'https://images.unsplash.com@localhost/path']]],
    'external link' => [['type' => 'pressable', 'to' => 'https://example.test']],
    'unknown path' => [['type' => 'pressable', 'to' => '/s999']],
    'callback injection' => [['type' => 'pressable', 'to' => "/s1');stopPreview('"]],
    'oversized text' => [['type' => 'text', 'attrs' => ['text' => str_repeat('x', 2001)]]],
    'oversized class' => [['type' => 'column', 'attrs' => ['class' => str_repeat('x', 901)]]],
    'bad children' => [['type' => 'column', 'children' => 'broken']],
]);

it('rejects duplicate or missing screens and bounds element count and nesting without a screen cap', function () {
    $large = $duplicate = $deep = $many = $this->preview;
    $duplicate['screens'][] = $duplicate['screens'][0];
    $large['screens'][1]['nodes'] = array_fill(0, 2001, ['type' => 'spacer']);
    for ($i = 0; $i < 40; $i++) {
        $deep['screens'][1]['nodes'] = [['type' => 'column', 'children' => $deep['screens'][1]['nodes']]];
    }
    for ($i = 3; $i <= 61; $i++) {
        $many['screens'][] = ['path' => '/s'.$i, 'nodes' => []];
    }
    SuperNativeRenderer::validate($many);
    foreach ([$duplicate, $large, $deep] as $invalid) {
        expect(fn () => SuperNativeRenderer::validate($invalid))->toThrow(InvalidArgumentException::class);
    }
    expect(fn () => SuperNativeRenderer::render($this->preview, '/s404'))->toThrow(InvalidArgumentException::class);
});

it('passes project faces to native text and tabs and switches projects without global aliases', function () {
    $theme = Theme::all();
    $this->preview['tab_font'] = 'snf1_DM_Sans_500';
    $attrs = &$this->preview['screens'][0]['nodes'][0]['children'][0]['children'][0]['attrs'];
    foreach (['snf1_Space_Grotesk_600', 'snf1_Inter_400'] as $face) {
        $attrs['font'] = $face;
        SuperNativeRenderer::validate($this->preview);
        $tree = Collector::capture(fn () => SuperNativeRenderer::render($this->preview, '/s1'))->toArray(new CallbackRegistry);
        $label = $tree['children'][0]['children'][0]['children'][0]['children'][0];
        $tab = $tree['children'][1]['children'][0]['children'][0]['children'][2];
        expect($label['props']['font_name'])->toBe($face)
            ->and($tab['props']['font_name'])->toBe('snf1_DM_Sans_500')
            ->and(Theme::all())->toBe($theme);
    }
});

it('rejects unknown font sources before accepting a preview', function () {
    foreach (['../private.ttf', 'https://invalid.example/face.ttf', 'snf1_Inter_400.ttf', 'snf1_Inter_401', "snf1_Inter_400\n", 'snf1_bad__space_800', 'snf1_'.str_repeat('a', 72).'_500', ['font']] as $invalid) {
        $data = $this->preview;
        $data['screens'][0]['nodes'][0]['children'][0]['children'][0]['attrs']['font'] = $invalid;
        expect(fn () => SuperNativeRenderer::validate($data))->toThrow(InvalidArgumentException::class);
        $data = $this->preview;
        $data['tab_font'] = $invalid;
        expect(fn () => SuperNativeRenderer::validate($data))->toThrow(InvalidArgumentException::class);
    }
    $data = $this->preview;
    $data['screens'][1]['nodes'] = array_map(fn ($n) => ['type' => 'text', 'attrs' => ['font' => "snf1_Face{$n}_400"]], range(1, 19));
    expect(fn () => SuperNativeRenderer::validate($data))->toThrow(InvalidArgumentException::class);
});

it('preserves dark and light brand art opacity in the native collector', function () {
    $key = '12345678-1234-1234-1234-123456789abc/1234567890abcdef';
    $this->preview['screens'][1]['nodes'] = [
        ['type' => 'column', 'project_image' => $key, 'attrs' => ['class' => 'object-contain dark:opacity-0.01']],
        ['type' => 'column', 'project_image' => $key, 'attrs' => ['class' => 'object-contain opacity-0 dark:opacity-100']],
    ];
    $tree = Collector::capture(fn () => SuperNativeRenderer::render($this->preview, '/s2'))->toArray(new CallbackRegistry);
    [$light, $dark] = $tree['children'];
    expect($light['props']['dark_opacity'])->toBeGreaterThan(0)->toBeLessThan(0.001)
        ->and($dark['props']['dark_opacity'])->toEqual(1)
        ->and($dark['style']['opacity'])->toEqual(0);
});

it('binds preview zoom to one bounded native area per image and preserves the validated source and tap', function () {
    $key = '12345678-1234-1234-1234-123456789abc/1234567890abcdef';
    $this->preview['screens'][1]['nodes'] = [[
        'type' => 'column', 'project_image' => $key, 'to' => '/s1',
        'attrs' => ['class' => 'w-20 h-20 object-contain', 'src' => 'file:///private', '_dragEnd' => 'stopPreview'],
        'gestures' => ['zoom' => true, 'double_tap' => 'zoom', 'long_press' => 'back'],
    ], [
        'type' => 'image', 'attrs' => ['src' => 'https://images.unsplash.com/flowers', 'class' => 'w-full h-20'],
        'gestures' => ['zoom' => true, 'double_tap' => '/s1'],
    ]];
    $registry = new CallbackRegistry;
    $tree = Collector::capture(fn () => SuperNativeRenderer::render($this->preview, '/s2'))->toArray($registry);
    [$photo, $other] = $tree['children'];
    foreach ([$photo, $other] as $area) {
        $bindings = $area['props'];
        [$image] = $area['children'];
        expect($area['type'])->toBe('gesture_area')
            ->and($bindings['bounded'])->toBeTrue()
            ->and($bindings['pinch-min'])->toEqual(1)
            ->and($bindings['pinch-initial'])->toEqual(1)
            ->and($bindings['pinch-max'])->toEqual(4)
            ->and($image['type'])->toBe('image')
            ->and($image['props']['scale_sv'])->toBe('__sv:'.$bindings['pinch-id'])
            ->and($image['props']['translate-x_sv'])->toBe('__sv:'.$bindings['pan-x-id'])
            ->and($image['props']['translate-y_sv'])->toBe('__sv:'.$bindings['pan-y-id'])
            ->and($image['on_press'] ?? 0)->toBe(0);
    }
    expect($photo['props']['double-tap-zoom'])->toEqual(2)
        ->and($photo['props'])->not->toHaveKey('on_drag_end')
        ->and($registry->resolve($photo['props']['on_double_tap'])['args'][2])->toBe('double_tap')
        ->and($photo['children'][0]['props']['src'])->toBe('https://app.supernative.app/jump/assets/'.$key)
        ->and($photo['children'][0]['props']['fit'])->toBe(1)
        ->and($registry->resolve($photo['on_press']))->toBe(['method' => 'go', 'args' => ['/s1']])
        ->and($registry->resolve($photo['on_long_press'])['args'][2])->toBe('long_press')
        ->and($other['props']['pinch-id'])->not->toBe($photo['props']['pinch-id'])
        ->and($other['props'])->not->toHaveKey('double-tap-zoom')
        ->and($registry->resolve($other['props']['on_double_tap'])['args'][2])->toBe('double_tap')
        ->and(json_encode([$tree, $registry->expressions()]))->not->toContain('stopPreview', 'file:///private');
});

it('rejects unsafe gesture data before rendering any screen', function (array $node) {
    $this->preview['screens'][1]['nodes'] = [$node];
    expect(fn () => SuperNativeRenderer::validate($this->preview))->toThrow(InvalidArgumentException::class);
})->with([
    'callback' => [['type' => 'text', 'gestures' => ['long_press' => "back');sendAction('"]]],
    'arbitrary native event' => [['type' => 'column', 'gestures' => ['_dragEnd' => 'back']]],
    'remote link' => [['type' => 'row', 'gestures' => ['double_tap' => 'https://example.test']]],
    'missing screen' => [['type' => 'icon', 'gestures' => ['double_tap' => '/s99']]],
    'live action in saved frame' => [['type' => 'text', 'gestures' => ['long_press' => 'action:23']]],
    'gesture list' => [['type' => 'column', 'gestures' => ['back']]],
    'malformed object' => [['type' => 'column', 'gestures' => 'back']],
    'array destination' => [['type' => 'column', 'gestures' => ['double_tap' => ['to' => '/s1']]]],
    'bad swipe' => [['type' => 'column', 'children' => [['type' => 'column']], 'gestures' => ['swipe_left' => 'stopPreview']]],
    'zoom on a text' => [['type' => 'text', 'gestures' => ['double_tap' => 'zoom']]],
    'unbounded zoom' => [['type' => 'image', 'attrs' => ['src' => 'https://images.unsplash.com/a'], 'gestures' => ['zoom' => 50]]],
    'image tap injection' => [['type' => 'image', 'attrs' => ['src' => 'https://images.unsplash.com/a'], 'gestures' => ['zoom' => true], 'to' => 'sendAction']],
    'scroll view gesture' => [['type' => 'scroll_view', 'gestures' => ['long_press' => 'back']]],
    'control gesture' => [['type' => 'text', 'control' => ['id' => 1, 'kind' => 'input', 'limit' => 5, 'group' => str_repeat('a', 16)], 'gestures' => ['long_press' => 'back']]],
]);

it('fits whole lines in a bound preview without resizing unrelated panels', function ($size) {
    $panel = ['type' => 'column', 'attrs' => ['class' => 'bg-black p-4 rounded-xl h-36 items-start'], 'children' => [
        ['type' => 'text', 'attrs' => ['class' => 'text-white font-bold h-[112]', 'text' => 'Sample'], 'bindings' => ['text' => 'body', 'size' => 'size', 'lines' => '3']],
    ]];
    $static = $panel;
    unset($static['children'][0]['bindings']);
    $this->preview['screens'][0]['tabs'] = [];
    $this->preview['screens'][0]['nodes'] = [$panel, $static];
    $tree = Collector::capture(fn () => SuperNativeRenderer::render($this->preview, '/s1', values: ['drafts' => ['body' => "First\nSecond\nThird\nFourth", 'size' => $size]]))->toArray(new CallbackRegistry);
    [$preview, $ordinary] = $tree['children'];
    $text = $preview['children'][0];
    expect($text['props']['max_lines'] ?? null)->toBe(3)
        ->and($text['props']['font_size'])->toBe((float) $size)
        ->and($text['layout'])->not->toHaveKey('height')
        ->and($preview['layout'])->not->toHaveKey('height')
        ->and($preview['layout']['min_height'])->toBe(144.0)
        ->and($ordinary['layout']['height'])->toBe(144.0)
        ->and($ordinary['children'][0]['layout']['height'])->toBe(112.0);
})->with([20, 32, 36, 64]);

it('renders captured pagers using native page callbacks and rejects unbound destinations', function () {
    $node = [
        'type' => 'column',
        'pager' => ['pages' => ['/s1', '/s2'], 'page' => 0, 'horizontal' => true],
        'children' => [['type' => 'column'], ['type' => 'column']],
    ];
    $this->preview['screens'][0]['nodes'] = [$node];
    SuperNativeRenderer::validate($this->preview);
    $tree = Collector::capture(fn () => SuperNativeRenderer::render($this->preview, '/s1'))->toArray(new CallbackRegistry);
    $pager = $tree['children'][0]['children'][0];
    expect($pager['type'])->toBe('pager')->and($pager['props']['count'])->toBe(2)
        ->and($pager['props']['on_page_change'])->toBeInt();
    $this->preview['screens'][0]['nodes'][0]['pager']['pages'][1] = '/missing';
    expect(fn () => SuperNativeRenderer::validate($this->preview))->toThrow(InvalidArgumentException::class);
});

it('restores captured geometry with locally registered navigation and rejects raw handlers', function () {
    $frame = ['type' => 'column', 'layout' => ['padding' => [1, 2, 3, 4]], 'children' => [['type' => 'button', 'props' => ['label' => 'Continue'], 'to' => '/s2']]];
    $controls = new SuperNativeControls($this->preview['screens'][0], []);
    $render = fn ($tree) => ImportedElement::frame($tree, [], $controls, ['/s2' => true])->toArray(new CallbackRegistry);
    $node = $render($frame);
    expect($node['layout']['padding'])->toBe([1, 2, 3, 4])->and($node['children'][0]['props']['on_press'])->toBeInt();
    $frame['children'][0]['props']['on_press'] = 99;
    expect(fn () => $render($frame))->toThrow(InvalidArgumentException::class);
});

it('keeps imported edits separate by control and validates option values', function () {
    $tree = ['type' => 'column', 'children' => [
        ['type' => 'toggle', 'local' => 'change'],
        ['type' => 'select', 'local' => 'change', 'props' => ['options' => ['A', 'B']]],
        ['type' => 'bare_text_input', 'local' => 'change'],
    ]];
    $state = ImportedElement::update($tree, [], 1, true);
    $state = ImportedElement::update($tree, $state, 2, 'B');
    $state = ImportedElement::update($tree, $state, 3, 'Note');
    expect($state)->toBe([1 => true, 2 => 'B', 3 => 'Note'])
        ->and(ImportedElement::update($tree, $state, 2, 'unknown'))->toBe($state)
        ->and(ImportedElement::update($tree, $state, 1, 'bad'))->toBe($state)
        ->and(ImportedElement::scope('/s1', $tree))->not->toBe(ImportedElement::scope('/s2', $tree));
    foreach ([['type' => 'button', 'local' => 'php'], ['type' => 'toggle', 'local' => 'change', 'to' => '/s1'], ['type' => 'bare_text_input', 'local' => 'change', 'props' => ['secure' => true]]] as $invalid) {
        expect((new NativeFrame)->valid($invalid))->toBeFalse();
    }
});

it('isolates imported focus chains and explains unavailable actions', function () {
    $frame = ['type' => 'column', 'children' => [
        ['type' => 'outlined_text_input', 'props' => ['focus_ref' => 'email', 'keyboard' => 'email', 'next_focus' => 'password', 'debounce_ms' => 120]],
        ['type' => 'bare_text_input', 'props' => ['focus_ref' => 'password', 'secure' => true]],
        ['type' => 'button', 'props' => ['label' => 'Pay']],
    ]];
    $controls = new SuperNativeControls($this->preview['screens'][0], []);
    $render = fn ($path) => ImportedElement::frame($frame, [], $controls, [], $path)->toArray(new CallbackRegistry)['children'];
    [$email, $password, $pay] = $render('/s1');
    expect($email['props']['next_focus'])->toBe($password['props']['focus_ref'])
        ->and($email['props']['focus_ref'])->not->toBe($render('/s2')[0]['props']['focus_ref'])
        ->and($email['props']['keyboard'])->toBe('email')
        ->and($pay['props']['on_press'])->toBeInt()
        ->and($pay['props']['a11y_hint'])->toContain('Unavailable');
});

it('validates native theme aliases and geometry before bridge delivery', function () {
    $tokens = ImportedTheme::resolve([], ['light' => ['outline' => '#9A9078'], 'radius-md' => 12, 'fonts' => ['headline' => 'ArchivoNarrow-Bold', 'default' => '../secret'], 'font-lg' => 99999]);
    expect($tokens)->toBe(['light' => ['outline' => '#9A9078'], 'radius-md' => 12, 'fonts' => ['headline' => 'ArchivoNarrow-Bold']]);
});

it('restricts imported preview events and never keeps signature payloads', function () {
    $valid = new NativeFrame;
    expect($valid->valid(['type' => 'button', 'preview' => 'purchase']))->toBeTrue()
        ->and($valid->valid(['type' => 'button', 'preview' => 'runCode']))->toBeFalse()
        ->and($valid->valid(['type' => 'button', 'preview' => 'checkout', 'to' => '/s1']))->toBeFalse()
        ->and($valid->valid(['type' => 'text', 'preview' => 'signature']))->toBeFalse();
    $state = ImportedElement::update(['type' => 'signature_pad', 'preview' => 'signature'], [], 0, 'private signature data');
    expect($state['signed'])->toBeTrue()->and(json_encode($state))->not->toContain('private signature data');
});

it('uses available whitespace for iOS plain targets without touching Android or sharing a gap twice', function () {
    $controls = new SuperNativeControls($this->preview['screens'][0], []);
    $button = ['type' => 'button', 'props' => ['variant' => 'ghost', 'label' => 'Action']];
    $tree = ['type' => 'column', 'layout' => ['padding' => [4, 0, 18, 0], 'gap' => 8], 'children' => [$button, $button]];
    $render = fn ($os) => ImportedElement::frame($tree, [], $controls, [], platform: $os)->toArray(new CallbackRegistry)['children'];
    $ios = $render('ios');
    expect($ios[0]['layout']['margin'])->toEqual([-4, 0, -4, 0])
        ->and($ios[1]['layout']['margin'])->toEqual([-4, 0, -12, 0])
        ->and($render('android')[0]['layout']['margin'] ?? null)->toBeNull();
});

it('keeps pinned search inside the safe area and renders an editable field', function () {
    $this->preview['screens'][0]['nodes'] = [[
        'type' => 'row', 'top_bar' => [
            'title' => 'Search', 'display_mode' => 'large', 'actions' => [], 'back' => false,
            'options' => ['scroll-behavior' => 'pinned', 'search-placeholder' => 'Find people'],
        ],
    ]];
    SuperNativeRenderer::validate($this->preview);
    expect(SuperNativeRenderer::shell($this->preview, '/s1')['class'])->toContain('safe-area');
    $roots = Collector::captureRoots(fn () => SuperNativeRenderer::render($this->preview, '/s1'));
    $header = $roots[0]->toArray(new CallbackRegistry);
    expect($header['children'][1]['children'][1]['type'])->toBe('bare_text_input');
});

it('keeps emphasis within a single wrapping label and ignores unsafe style ranges', function () {
    $render = function ($ranges) {
        $this->preview['screens'][0]['nodes'] = [[
            'type' => 'text', 'attrs' => ['text' => 'Zoë replied', 'emphasis' => $ranges],
        ]];
        SuperNativeRenderer::validate($this->preview);
        $roots = Collector::captureRoots(fn () => SuperNativeRenderer::render($this->preview, '/s1'));

        return $roots[0]->toArray(new CallbackRegistry)['children'][0];
    };
    $text = $render([[0, 3, 'bold']]);
    expect($text['children'][0]['props']['text'])->toBe('Zoë')
        ->and($text['children'][1]['props']['text'])->toBe(' replied')
        ->and($render([[0, 333, 'bold']])['props']['text'])->toBe('Zoë replied')
        ->and($render([[0, 3, 'bold bg-black']])['props']['text'])->toBe('Zoë replied');
});

it('passes only known press effects to native actions', function ($preset, $expected) {
    $this->preview['pressFeedback'] = $preset;
    $this->preview += ['pressSize' => 91, 'pressOffset' => 5, 'pressAlpha' => -20];
    SuperNativeRenderer::validate($this->preview);
    $tree = Collector::capture(fn () => SuperNativeRenderer::render($this->preview, '/s1'))->toArray(new CallbackRegistry);
    $button = $tree['children'][0]['children'][0]['children'][0];
    expect($button['type'])->toBe('pressable')
        ->and(array_intersect_key($button['props'] ?? [], array_flip(['press-scale', 'press-opacity', 'press-translate-y'])))->toEqual($expected);
})->with([['Scale', ['press-scale' => 0.96]], ['Lift', ['press-translate-y' => -2]], ['Fade', ['press-opacity' => 0.65]], ['Pop', ['press-scale' => 1.05]], ['Sink', ['press-scale' => 0.97, 'press-opacity' => 0.85, 'press-translate-y' => 3]], ['Custom', ['press-scale' => 0.91, 'press-opacity' => 1, 'press-translate-y' => 5]], ['None', []], [['press-opacity' => -42], []]]);

it('stages list siblings once and protects authored motion and disabled screens', function () {
    $row = ['type' => 'row', 'attrs' => [], 'children' => []];
    $nodes = [['type' => 'column', 'children' => [$row, $row, $row + ['motion' => ['ref' => 'manual']]]]];
    $apply = new ReflectionMethod(SuperNativeRenderer::class, 'animateRows');
    $remaining = 10;
    $apply->invokeArgs(null, [&$nodes, ['listEntry' => 'Zoom', 'stagger' => 55], true, &$remaining]);
    $rows = $nodes[0]['children'];
    expect($rows[0]['motion']['scale'])->toBe(0.88)
        ->and($rows[1]['motion']['animate-delay'])->toBe(55)
        ->and($rows[2]['motion'])->toBe(['ref' => 'manual']);
    $this->preview['screens'][0]['nodes'] = [['type' => 'column', 'attrs' => [], 'children' => [$row, $row]]];
    foreach (['Rise', 'Off'] as $mode) {
        $data = $this->preview + ['listEntry' => $mode];
        $tree = Collector::capture(fn () => SuperNativeRenderer::render($data, '/s1', null, false, ['entering' => true]))->toArray(new CallbackRegistry);
        expect(str_contains(json_encode($tree), 'animate-delay'))->toBe($mode !== 'Off');
    }
});
