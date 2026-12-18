<?php

use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->build = sys_get_temp_dir().'/jump-ios-backdrop-'.bin2hex(random_bytes(8));
    $this->column = $this->build.'/NativePHP/Bridge/Plugins/NativeUI/NativeUIColumnRenderer.swift';
    $this->patchOptions = ['--platform' => 'ios', '--build-path' => $this->build];
    File::ensureDirectoryExists(dirname($this->column));
    File::copy(base_path('vendor/nativephp/mobile-ui/resources/ios/NativeUIColumnRenderer.swift'), $this->column);
});

afterEach(function () {
    File::deleteDirectory($this->build);
});

it('extends only the locally marked iOS background to the measured top edge', function () {
    $this->artisan('native:jump-client:patch-shell', $this->patchOptions)->assertSuccessful();
    $source = File::get($this->column);
    expect(substr_count($source, 'jump-supernative-backdrop-'))->toBe(1)
        ->and($source)->toContain('child.layout?.positionType == PositionType.absolute')
        ->toContain('box.frame(in: .global).minY')
        ->toContain('box.size.height + top')
        ->toContain('.offset(y: -top)')
        ->toContain('.allowsHitTesting(false)')
        ->not->toContain('.ignoresSafeArea');
    $this->artisan('native:jump-client:patch-shell', $this->patchOptions)->assertSuccessful();
    expect(File::get($this->column))->toBe($source);
});

it('fails safely if the generated column renderer changes upstream', function () {
    $source = str_replace('NodeView(node: child)', 'newRenderer(child)', File::get($this->column));
    File::put($this->column, $source);
    expect(fn () => $this->artisan('native:jump-client:patch-shell', $this->patchOptions)->run())
        ->toThrow(RuntimeException::class, 'NativeUI column renderer changed');
    expect(File::get($this->column))->toBe($source);
});
