<?php

use App\Support\SuperNativeRenderer;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Native\Mobile\Edge\CallbackRegistry;
use Native\Mobile\Edge\NativeElementCollector as Collector;
use Native\Mobile\System;

function jumpSymbolTree(string $platform, string $style, string $symbol): array
{
    $data = [
        'version' => 1, 'home' => '/s1', 'ios' => ['tab_bar' => $style],
        'screens' => [
            [
                'path' => '/s1',
                'tabs' => [
                    ['url' => '/s1', 'label' => 'Inbox', 'icon' => 'mail', 'ios' => $symbol],
                    ['url' => '/s2', 'label' => 'Home', 'icon' => 'home', 'ios' => 'house.fill'],
                ],
                'nodes' => [
                    ['type' => 'row', 'top_bar' => [
                        'title' => 'Inbox', 'back' => false, 'display_mode' => 'inline',
                        'actions' => [['label' => 'Read', 'icon' => 'mail', 'ios' => $symbol, 'to' => '/s2']],
                    ]],
                    ['type' => 'icon', 'attrs' => ['name' => 'mail', 'android' => 'drafts', 'ios' => $symbol, 'size' => 24]],
                ],
            ],
            ['path' => '/s2', 'nodes' => [['type' => 'text', 'attrs' => ['text' => 'Home']]]],
        ],
    ];

    System::rememberPlatform($platform);
    try {
        return Collector::capture(function () use ($data) {
            Collector::open('column', []);
            SuperNativeRenderer::render($data, '/s1');
            Collector::close();
        })->toArray(new CallbackRegistry);
    } finally {
        System::rememberPlatform(null);
    }
}

it('keeps iOS symbol overrides on the screen, title action and both tab styles', function (string $symbol) {
    foreach (['glass', 'solid'] as $style) {
        [$bar, $screen, $tabs] = jumpSymbolTree('ios', $style, $symbol)['children'];
        $tab = $style === 'glass' ? $tabs['children'][0]['props']['icon'] : $tabs['children'][0]['children'][0]['children'][1]['props']['name'];
        expect($bar['children'][0]['props']['icon'])->toBe($symbol)
            ->and($screen['children'][0]['props']['name'])->toBe($symbol)
            ->and($tab)->toBe($symbol);
    }
})->with(['envelope.open', 'envelope.open.fill', 'Envelope.Open.Fill', 'envelope.open.unreleased']);

it('keeps Android overrides and Material names when previews include SF Symbols', function () {
    [$bar, $screen, $tabs] = jumpSymbolTree('android', 'glass', 'envelope.open.fill')['children'];
    expect($bar['children'][0]['props']['icon'])->toBe('mail')
        ->and($screen['children'][0]['props']['name'])->toBe('drafts')
        ->and($tabs['children'][0]['children'][0]['children'][1]['props']['name'])->toBe('mail');
});

describe('generated Jump iOS symbol helper', function () {
    beforeEach(function () {
        $this->build = sys_get_temp_dir().'/jump-symbols-'.bin2hex(random_bytes(8));
        $this->helper = $this->build.'/NativePHP/NativeUI/IconHelper.swift';
        $this->patchOptions = ['--platform' => 'ios', '--build-path' => $this->build];
        File::ensureDirectoryExists(dirname($this->helper));
        File::copy(base_path('vendor/nativephp/mobile/resources/xcode/NativePHP/NativeUI/IconHelper.swift'), $this->helper);
    });

    afterEach(function () {
        File::deleteDirectory($this->build);
    });

    it('installs the availability check exactly once and preserves existing aliases', function () {
        $this->artisan('native:jump-client:patch-shell', $this->patchOptions)->assertSuccessful();
        $source = File::get($this->helper);
        expect(substr_count($source, 'func getIconForName('))->toBe(1)
            ->and(substr_count($source, 'func jumpRequestedSymbol('))->toBe(1)
            ->and($source)->toContain('UIImage(systemName: requested)')->toContain('case "email", "mail":');
        $this->artisan('native:jump-client:patch-shell', $this->patchOptions)->assertSuccessful();
        expect(File::get($this->helper))->toBe($source);
    });

    it('simulates an older SF Symbols catalog and never returns a missing glyph', function () {
        $this->artisan('native:jump-client:patch-shell', $this->patchOptions)->assertSuccessful();
        File::put($this->helper, str_replace('import UIKit', '', File::get($this->helper)));
        $binary = $this->build.'/symbols';
        $compile = Process::timeout(90)->run(['xcrun', 'swiftc', '-swift-version', '5', '-o', $binary,
            $this->helper, base_path('tests/Fixtures/JumpIosSymbolCatalog.swift')]);
        $this->assertTrue($compile->successful(), $compile->errorOutput());
        $result = Process::run([$binary]);
        $this->assertTrue($result->successful(), $result->errorOutput());
        expect(explode("\n", trim($result->output())))->toBe([
            'envelope.open', 'envelope.open.fill', 'envelope.open.fill', 'envelope.fill',
            'envelope.fill', 'envelope.open', 'house.fill', 'questionmark.circle', 'envelope.open', 'ellipsis',
        ]);
    })->skip(PHP_OS_FAMILY !== 'Darwin' || ! is_executable('/usr/bin/xcrun'), 'Requires Swift');
});
