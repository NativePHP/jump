<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    $this->build = sys_get_temp_dir().'/jump-ios-fonts-'.bin2hex(random_bytes(8));
    $this->resolver = $this->build.'/NativePHP/Bridge/Plugins/NativeUI/NativeUIFontResolver.swift';
    File::ensureDirectoryExists(dirname($this->resolver));
    File::copy(base_path('vendor/nativephp/mobile-ui/resources/ios/NativeUIFontResolver.swift'), $this->resolver);
});

afterEach(function () {
    File::deleteDirectory($this->build);
});

it('routes only weighted preview tokens to the iOS cache before NativeUI caches a miss', function () {
    $options = ['--platform' => 'ios', '--build-path' => $this->build];
    $this->artisan('native:jump-client:patch-shell', $options)->assertSuccessful();
    $source = File::get($this->resolver);
    expect($source)->toContain('if token.hasPrefix("snf1_") { return token }')
        ->toContain('return resolve("\(family)-\(face.suffix)")')
        ->toContain('requested ?? weightValue(weight)')
        ->toContain('let resolved = resolve(token)')
        ->and(substr_count($source, 'JumpPreviewFonts.shared.name('))->toBe(1)
        ->and(strpos($source, 'JumpPreviewFonts.shared.name('))->toBeLessThan(strpos($source, 'if let cached = cache[token]'));

    $this->artisan('native:jump-client:patch-shell', $options)->assertSuccessful();
    expect(File::get($this->resolver))->toBe($source);
});

it('leaves NativeUI intact if an upstream resolver change breaks the iOS font patch', function () {
    $source = str_replace('static func weightedToken(', 'static func changedMethod(', File::get($this->resolver));
    File::put($this->resolver, $source);
    expect(fn () => $this->artisan('native:jump-client:patch-shell', [
        '--platform' => 'ios', '--build-path' => $this->build,
    ])->run())->toThrow(RuntimeException::class, 'NativeUI font resolver changed');
    expect(File::get($this->resolver))->toBe($source);
});

it('loads iOS preview fonts with a stubbed network and real CoreText', function () {
    $binary = $this->build.'/cache-test';
    $compile = Process::timeout(90)->run([
        'xcrun', 'swiftc', '-swift-version', '5', '-o', $binary,
        base_path('plugins/nativephp/jump-client/resources/ios/JumpPreviewFonts.swift'),
        base_path('tests/Fixtures/JumpIosFontCache.swift'),
    ]);
    $this->assertTrue($compile->successful(), $compile->errorOutput());
    $result = Process::timeout(30)->run([$binary, $this->build.'/fonts', resource_path('fonts/RockSalt-Regular.ttf')]);
    $this->assertTrue($result->successful(), $result->errorOutput());
    expect($result->output())->toContain('Jump iOS font cache passed');
})->skip(PHP_OS_FAMILY !== 'Darwin' || ! is_executable('/usr/bin/xcrun'), 'Requires Swift and CoreText');
