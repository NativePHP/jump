<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    $this->build = sys_get_temp_dir().'/jump-android-fonts-'.bin2hex(random_bytes(8));
    $this->resolver = $this->build.'/app/src/nativephp/kotlin/com/nativephp/plugins/native_ui/ui/NativeUIFontResolver.kt';
    File::ensureDirectoryExists(dirname($this->resolver));
    File::copy(base_path('vendor/nativephp/mobile-ui/resources/android/NativeUIFontResolver.kt'), $this->resolver);
    $this->patchOptions = ['--platform' => 'android', '--build-path' => $this->build];
});

afterEach(function () {
    File::deleteDirectory($this->build);
});

it('tries the exact bundled Android face before downloading and preserves ordinary font resolution', function () {
    $original = File::get($this->resolver);
    $this->artisan('native:jump-client:patch-shell', $this->patchOptions)->assertSuccessful();
    $source = File::get($this->resolver);
    $alias = 'val token = aliases[token] ?: token';
    $branch = 'if (token.startsWith("snf1_"))';
    $cache = 'if (cache.containsKey(token))';
    expect($source)->toContain($alias, $branch, 'assetPath(context.assets, face)', 'weight = FontWeight(weight)', $cache)
        ->and(substr_count($source, 'JumpPreviewFonts.resolve('))->toBe(1)
        ->and(strpos($source, $branch))->toBeGreaterThan(strpos($source, $alias))
        ->and(strpos($source, $branch))->toBeLessThan(strpos($source, $cache))
        ->and(strstr($source, $cache))->toBe(strstr($original, $cache));

    $this->artisan('native:jump-client:patch-shell', $this->patchOptions)->assertSuccessful();
    expect(File::get($this->resolver))->toBe($source);
});

it('leaves Android NativeUI intact if upstream cache ordering changes', function () {
    $source = str_replace('if (cache.containsKey(token))', 'if (token in cache)', File::get($this->resolver));
    File::put($this->resolver, $source);
    expect(fn () => $this->artisan('native:jump-client:patch-shell', $this->patchOptions)->run())
        ->toThrow(RuntimeException::class, 'Android font resolver changed');
    expect(File::get($this->resolver))->toBe($source);
});

it('runs the portable Android cache tests offline with Kotlin and Gradle dependencies', function () {
    $cache = (getenv('GRADLE_USER_HOME') ?: getenv('HOME').'/.gradle').'/caches/modules-2/files-2.1';
    $okhttp = glob($cache.'/com.squareup.okhttp3/okhttp/4.12.0/*/okhttp-4.12.0.jar')[0] ?? null;
    $okio = glob($cache.'/com.squareup.okio/okio-jvm/*/*/okio-jvm-*.jar')[0] ?? null;
    if (! $okhttp || ! $okio || ! Process::run(['kotlinc', '-version'])->successful()) {
        $this->markTestSkipped('Requires kotlinc and the cached Android OkHttp and Okio dependencies.');
    }

    $jar = $this->build.'/test.jar';
    $classpath = $okhttp.PATH_SEPARATOR.$okio;
    $compile = Process::timeout(90)->run([
        'kotlinc', '-classpath', $classpath, '-include-runtime', '-d', $jar,
        base_path('plugins/nativephp/jump-client/resources/android/JumpFontStore.kt'),
        base_path('tests/Fixtures/JumpAndroidFontCache.kt'),
    ]);
    $this->assertTrue($compile->successful(), $compile->errorOutput());
    $run = Process::timeout(30)->run([
        'java', '-cp', $jar.PATH_SEPARATOR.$classpath, 'com.nativephp.jumpclient.JumpAndroidFontCacheKt',
        $this->build.'/fonts', resource_path('fonts/RockSalt-Regular.ttf'),
    ]);
    $this->assertTrue($run->successful(), $run->errorOutput());
    expect($run->output())->toContain('Jump Android font cache passed');
});
