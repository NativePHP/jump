<?php

use App\Support\SuperNativeGestures;
use App\Support\SuperNativeRenderer;
use Native\Mobile\Edge\CallbackRegistry;
use Native\Mobile\Edge\NativeElementCollector as Collector;

beforeEach(function () {
    $this->preview = ['version' => 1, 'home' => '/s1', 'theme' => ['light' => [], 'dark' => []], 'screens' => [
        ['path' => '/s1', 'nodes' => [
            ['type' => 'scroll_view', 'scrolling' => ['kind' => 'lazy_stack', 'padding' => 12, 'indicators' => false], 'children' => [
                ['type' => 'column', 'row_key' => 'row-1234567890abcdef-1', 'children' => [['type' => 'text', 'attrs' => ['text' => 'A']]]],
            ]],
            ['type' => 'column', 'scrolling' => ['kind' => 'sheet_pane', 'detents' => '110,420,fit', 'permanent' => false], 'children' => [['type' => 'text', 'attrs' => ['text' => 'Trip']]]],
            ['type' => 'column', 'scrolling' => ['kind' => 'bottom_sheet', 'detents' => 'medium,large', 'permanent' => true], 'children' => [
                ['type' => 'text', 'attrs' => ['text' => 'Show']],
                ['type' => 'text', 'attrs' => ['text' => 'Details']],
            ]],
        ]],
        ['path' => '/s2', 'sheet' => ['detents' => '0.65,large', 'permanent' => true], 'nodes' => [['type' => 'text', 'attrs' => ['text' => 'New trip']]]],
    ]];
});

it('keeps keyed lazy rows stable on prepend and snaps the panel to its first height', function () {
    SuperNativeRenderer::validate($this->preview);
    $render = fn () => Collector::capture(fn () => SuperNativeRenderer::render($this->preview, '/s1'))->toArray(new CallbackRegistry);
    [$list,$pane,$trigger] = $render()['children'];
    expect($list['type'])->toBe('lazy_stack')
        ->and($list['props']['content_padding_top'])->toEqual(12)
        ->and($list['props']['shows_indicators'])->toBeFalse()
        ->and($pane['type'])->toBe('sheet_pane')
        ->and($pane['props']['detent'])->toEqual(110)
        ->and($pane['props']['detents'])->toBe('110,420,fit')
        ->and($trigger['type'])->toBe('pressable');
    array_unshift($this->preview['screens'][0]['nodes'][0]['children'], ['type' => 'column', 'row_key' => 'row-4567890abcdef123-1']);
    $updated = $render()['children'][0]['children'];
    expect($updated[1]['id'])->toBe($list['children'][0]['id'])->not->toBe($updated[0]['id']);
});

it('presents sheet screens and local sheets with a safe way to close', function () {
    $registry = new CallbackRegistry;
    $gestures = new SuperNativeGestures;
    $render = fn ($path) => Collector::capture(fn () => SuperNativeRenderer::render($this->preview, $path, gestures: $gestures))->toArray($registry);
    $render('/s1');
    preg_match("/previewSheet\('([0-9a-f]+)', 1\)/", implode(',', array_keys($registry->expressions())), $matches);
    $gestures->scrolling->change($matches[1], 1);
    $inline = $render('/s1')['children'][3];
    expect($inline['type'])->toBe('bottom_sheet')->and($inline['props']['detents'])->toBe('medium,large')
        ->and($inline['children'][0]['children'][0]['props']['text'])->toBe('Details');
    $gestures->scrolling->change($matches[1], 0);
    expect($render('/s1')['children'])->toHaveCount(3);
    $gestures->scrolling->behindSheet('/s1');
    [$background,$screen] = $render('/s2')['children'];
    expect($background['children'][0]['type'])->toBe('lazy_stack');
    expect($screen['type'])->toBe('bottom_sheet')->and($screen['props']['permanent'])->toBeTrue()
        ->and($screen['props']['on_dismiss'])->toBe($registry->expressions()["go('back')"])
        ->and($screen['children'][0]['children'][1]['type'])->toBe('button');
});

it('rejects bad preview scrolling settings', function ($option) {
    $this->preview['screens'][0]['nodes'][1]['scrolling'] = $option;
    SuperNativeRenderer::validate($this->preview);
})->with([
    [['kind' => 'sheet_pane', 'detents' => '44,900', 'permanent' => false]],
    [['kind' => 'bottom_sheet', 'detents' => 'fit,work()', 'permanent' => false]],
    [['kind' => 'lazy_stack', 'padding' => 800, 'indicators' => true]],
    [['kind' => 'other']],
])->throws(InvalidArgumentException::class);
