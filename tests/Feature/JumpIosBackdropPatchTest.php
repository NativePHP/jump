<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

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

it('paints only the active preview at the iOS host and preserves the view hierarchy', function () {
    $content = $this->build.'/NativePHP/ContentView.swift';
    File::copy(base_path('vendor/nativephp/mobile/resources/xcode/NativePHP/ContentView.swift'), $content);
    $this->artisan('native:jump-client:patch-shell', $this->patchOptions)->assertSuccessful();
    $source = File::get($content);
    expect(substr_count($source, 'JumpPreviewStatusBar(rgb:'))->toBe(1)
        ->and($source)->toContain('if nativeUIBridge.isActive, let root = nativeUIBridge.currentTree?.root')
        ->toContain('JumpHeaderPaint.rgb(in: root, dark: colorScheme == .dark)')
        ->toContain('.allowsHitTesting(false)')
        ->toContain('.allowsHitTesting(!screen.isOutgoing)', '.accessibilityHidden(screen.isOutgoing)')
        ->toMatch('/\.compositingGroup\(\)\s+\.transition\(nativeScreenTransition/')
        ->toContain('HeroFlightOverlay()');
    $this->artisan('native:jump-client:patch-shell', $this->patchOptions)->assertSuccessful();
    expect(File::get($content))->toBe($source);
});

it('fails safely when the active renderer anchor disappears', function () {
    $content = $this->build.'/NativePHP/ContentView.swift';
    File::put($content, 'struct ContentView: View {}');
    expect(fn () => $this->artisan('native:jump-client:patch-shell', $this->patchOptions)->run())
        ->toThrow(RuntimeException::class, 'ContentView changed');
    expect(File::get($content))->toBe('struct ContentView: View {}');
});

it('reads paired colors from real NativePHP root nodes and ignores nested or malformed markers', function () {
    $binary = $this->build.'/header-check';
    $sim = getenv('JUMP_IOS_TEST_SIMULATOR');
    $target = $sim ? ['--sdk', 'iphonesimulator'] : [];
    $compile = Process::timeout(90)->run([
        'xcrun', ...$target, 'swiftc', '-swift-version', '5', '-o', $binary,
        ...($sim ? ['-target', 'arm64-apple-ios18.2-simulator'] : []),
        base_path('vendor/nativephp/mobile/resources/xcode/NativePHP/NativeRender/NativeUINode.swift'),
        base_path('plugins/nativephp/jump-client/resources/ios/JumpPreviewStatusBar.swift'),
        base_path('tests/Fixtures/JumpIosHeaderCheck.swift'),
    ]);
    $this->assertTrue($compile->successful(), $compile->errorOutput());
    $result = Process::timeout(30)->run($sim ? ['xcrun', 'simctl', 'spawn', $sim, $binary] : [$binary]);
    $this->assertTrue($result->successful(), $result->errorOutput());
    expect($result->output())->toContain('Jump header check passed');
})->skip(PHP_OS_FAMILY !== 'Darwin' || ! is_executable('/usr/bin/xcrun'), 'Requires Swift');
