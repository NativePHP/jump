<?php

use App\Support\SuperNativeRenderer;
use Native\Mobile\Edge\CallbackRegistry;
use Native\Mobile\Edge\NativeElementCollector as Collector;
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

it('rejects invalid elements on any screen before accepting an update', function (array $node) {
    $this->preview['screens'][1]['nodes'] = [$node];
    expect(fn () => SuperNativeRenderer::validate($this->preview))->toThrow(InvalidArgumentException::class);
})->with([
    'native plugin' => [['type' => 'camera']],
    'browser' => [['type' => 'web_view']],
    'local image' => [['type' => 'image', 'attrs' => ['src' => 'file:///tmp/private.png']]],
    'spoofed host' => [['type' => 'image', 'attrs' => ['src' => 'https://images.unsplash.com@localhost/path']]],
    'external link' => [['type' => 'pressable', 'to' => 'https://example.test']],
    'unknown path' => [['type' => 'pressable', 'to' => '/s999']],
    'callback injection' => [['type' => 'pressable', 'to' => "/s1');stopPreview('"]],
    'oversized text' => [['type' => 'text', 'attrs' => ['text' => str_repeat('x', 2001)]]],
    'oversized class' => [['type' => 'column', 'attrs' => ['class' => str_repeat('x', 901)]]],
    'bad children' => [['type' => 'column', 'children' => 'broken']],
]);

it('rejects duplicate or missing screens and bounds element count, nesting and screen count', function () {
    $large = $duplicate = $deep = $many = $this->preview;
    $duplicate['screens'][] = $duplicate['screens'][0];
    $large['screens'][1]['nodes'] = array_fill(0, 2001, ['type' => 'spacer']);
    for ($i = 0; $i < 40; $i++) {
        $deep['screens'][1]['nodes'] = [['type' => 'column', 'children' => $deep['screens'][1]['nodes']]];
    }
    for ($i = 3; $i <= 31; $i++) {
        $many['screens'][] = ['path' => '/s'.$i, 'nodes' => []];
    }
    foreach ([$duplicate, $large, $deep, $many] as $invalid) {
        expect(fn () => SuperNativeRenderer::validate($invalid))->toThrow(InvalidArgumentException::class);
    }
    expect(fn () => SuperNativeRenderer::render($this->preview, '/s404'))->toThrow(InvalidArgumentException::class);
});
