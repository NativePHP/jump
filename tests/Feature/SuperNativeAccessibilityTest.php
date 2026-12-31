<?php

use App\Support\SuperNativeRenderer;
use Native\Mobile\Edge\CallbackRegistry;
use Native\Mobile\Edge\NativeElementCollector as Collector;

beforeEach(function () {
    $this->snapshot = [
        'version' => 1,
        'theme' => ['light' => ['primary' => '#E64066'], 'dark' => ['primary' => '#FA98AC']],
        'home' => '/s1',
        'screens' => [[
            'path' => '/s1', 'nodes' => [[
                'type' => 'pressable', 'to' => '/s1',
                'attrs' => ['class' => 'p-4', 'a11y-label' => 'Favoris', 'a11y-hint' => 'Ouvre les lieux enregistrés'],
                'children' => [['type' => 'text', 'attrs' => ['class' => '', 'text' => 'Lieux', 'a11y-label' => 'Mes lieux']]],
            ]],
        ]],
    ];
});

it('announces translated labels and hints on both controls and text', function () {
    SuperNativeRenderer::validate($this->snapshot);
    $tree = Collector::capture(fn () => SuperNativeRenderer::render($this->snapshot, '/s1'))->toArray(new CallbackRegistry);
    $button = $tree['children'][0];
    expect($button['props']['a11y_label'])->toBe('Favoris')
        ->and($button['props']['a11y_hint'])->toBe('Ouvre les lieux enregistrés')
        ->and($button['children'][0]['props']['a11y_label'])->toBe('Mes lieux');
});

it('rejects malformed screen reader fields before collecting native views', function ($key, $value) {
    $this->snapshot['screens'][0]['nodes'][0]['attrs'][$key] = $value;
    expect(fn () => SuperNativeRenderer::validate($this->snapshot))->toThrow(InvalidArgumentException::class, 'Invalid accessibility text.');
})->with([['a11y-label', ['hello']], ['a11y-hint', str_repeat('x', 241)]]);
