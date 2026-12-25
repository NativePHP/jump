<?php

use App\NativeComponents\Builds;
use App\NativeComponents\Docs;
use App\NativeComponents\Home;
use App\NativeComponents\Playground\Home as Playground;
use App\NativeComponents\Settings;
use App\NativeComponents\Videos;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Native\Mobile\Events\Scanner\CodeScanned;
use Native\Mobile\Testing\Native;
use NativePHP\Discovery\Events\ServerFound;
use NativePHP\Discovery\Events\ServerLost;

test('the offline launcher renders the SuperNative artwork without web content or shell tabs', function (string $platform) {
    Http::fake();
    Native::visit('/', platform: $platform)
        ->assertScreen(Home::class)
        ->assertElement('column', fn (array $node) => ($node['props']['ref'] ?? null) === 'jump-launcher')
        ->assertSee('SuperNative')->assertSee('Scan QR code')->assertSee('Nearby servers')
        ->assertDontSee('Docs')->assertDontSee('Videos')->assertDontSee('Search')
        ->assertDontSee('Playground')->assertDontSee('Laravel')
        ->assertMissingElement('native_root_tabs')->assertMissingElement('bottom_nav')
        ->assertMissingElement('web_view')
        ->assertSkiaCanvas('supernative-mark')
        ->assertSkiaCanvas('jump-hero', fn (array $props) => $props['animated'] === true)
        ->assertSkiaScene('jump-hero', fn (array $scene) => $scene['assets']['eclipse']['type'] === 'image' && $scene['assets']['serif']['type'] === 'font')
        ->assertNativeCalled('Discovery.Start')
        ->assertNativeNotCalled('Scanner.Scan')
        ->press('openHow')->assertSet('showHow', true)->assertSee('Connect this phone')->assertSee('Working locally?')
        ->press('closeHow')->assertSet('showHow', false)
        ->press('scan')->assertNativeCalled('Scanner.Scan');
    Http::assertNothingSent();
})->with(['ios', 'android']);

test('existing deep links open their original screen with a direct way home and no tab bar', function (string $uri, string $screen) {
    fakeDocsApi();
    Native::visit($uri)->assertScreen($screen)
        ->assertNavAction('jump-home')
        ->assertMissingElement('native_root_tabs')->assertMissingElement('bottom_nav')
        ->assertNativeNotCalled('JumpClient.Connect');
})->with([
    ['/docs', Docs::class],
    ['/docs/mobile/4/plugins/core/camera', Docs::class],
    ['/videos', Videos::class],
    ['/builds', Builds::class],
    ['/settings', Settings::class],
    ['/playground', Playground::class],
]);

test('the launcher accepts current CLI and older local QR formats through the same first-run gate', function (string $code) {
    Native::visit('/')
        ->emitNative(CodeScanned::class, ['data' => $code, 'format' => 'qr'])
        ->assertSet('invalidCode', false)->assertSet('showExitHint', true)
        ->assertNativeNotCalled('JumpClient.Connect')
        ->tap('Got it — Jump in')->assertElement('activity_indicator')->wait()
        ->assertNativeCalled('JumpClient.Connect', fn (array $params) => $params['host'] === '192.168.1.2' && $params['port'] === '3000');
})->with([
    'jump://connect?host=192.168.1.2&port=3000',
    '{"host":"192.168.1.2","port":3000}',
    '{"host":"192.168.1.2","port":"3000"}',
]);

test('the launcher offers a retry after an invalid code and keeps the scanned value private', function () {
    $code = 'jump://supernative?ticket=short';
    $screen = Native::visit('/')->emitNative(CodeScanned::class, ['data' => $code, 'format' => 'qr'])
        ->assertSet('invalidCode', true)->assertNoNavigation()->assertDontSee($code);
    expect(json_encode($screen->tree()))->not->toContain('ticket=short');
    $screen->press('scan')->assertSet('invalidCode', false)->assertNativeCalled('Scanner.Scan');
});

test('web codes outside the exact SuperNative preview format never start local or cloud sessions', function (string $code) {
    Native::visit('/')->emitNative(CodeScanned::class, ['data' => $code, 'format' => 'qr'])
        ->assertSet('invalidCode', true)->assertNoNavigation()->assertNativeNotCalled('JumpClient.Connect');
})->with([
    'http://app.supernative.app/jump/preview/12345678-1234-4123-abcd-123456789012',
    'https://app.supernative.app.example.com/jump/preview/12345678-1234-4123-abcd-123456789012',
    'https://app.supernative.app/jump/preview/12345678-1234-4123-abcd-123456789012?host=example.com&port=80',
    'https://app.supernative.app/jump/preview/invalid',
    'https://app.supernative.app/jump/preview/../../account',
]);

test('LAN discovery updates in place and still gates the first local session', function () {
    $server = ['host' => '192.168.1.2', 'port' => '3000', 'name' => 'Local preview'];
    Native::visit('/')->press('toggleServers')->assertSet('showServers', true)
        ->emitNative(ServerFound::class, $server)->assertSee('1 server nearby')->assertSee('Local preview')
        ->emitNative(ServerLost::class, $server)->assertSet('showServers', false)->assertSee('Nearby servers')
        ->emitNative(ServerFound::class, $server)->press('toggleServers')->tap('Local preview')->assertElement('activity_indicator')->wait()
        ->assertSet('showServers', false)->assertSet('showExitHint', true)
        ->assertNativeNotCalled('JumpClient.Connect')
        ->tap('Got it — Jump in')->assertElement('activity_indicator')->wait()->assertNativeCalled('JumpClient.Connect');
});

test('Android uses light icons on both dark Jump screens and restores the configured style in previews', function () {
    $temp = sys_get_temp_dir().'/jump-home-bars-'.bin2hex(random_bytes(10));
    $path = '/app/src/main/java/com/nativephp/mobile/ui/MainActivity.kt';
    $file = $temp.$path;
    try {
        File::ensureDirectoryExists(dirname($file));
        File::copy(base_path('vendor/nativephp/mobile/resources/androidstudio'.$path), $file);
        foreach ([1, 2, 3] as $pass) {
            if ($pass === 2) {
                // Upgrade a shell that was generated before preview status was themed.
                File::put($file, str_replace('?.let { it == "jump-launcher" || it == "jump-preview-status" } == true', ' == "jump-launcher"', File::get($file)));
            }
            $this->artisan('native:jump-client:patch-shell', ['--platform' => 'android', '--build-path' => $temp])->assertSuccessful();
            $activity = File::get($file);
            expect(substr_count($activity, 'val jumpLauncherVisible by remember'))->toBe(1)
                ->and($activity)->toContain('it == "jump-launcher" || it == "jump-preview-status"', 'bars.isAppearanceLightStatusBars = false', 'onDispose { configureStatusBar() }');
        }
    } finally {
        File::deleteDirectory($temp);
    }
});

test('launcher and retry controls show progress before starting server work', function (string $platform) {
    Http::fake(['*' => Http::response('', 503)]);
    Native::visit('/', platform: $platform)->tap('My apps')->assertSee('Loading apps')
        ->assertNoNavigation()->wait()->assertNavigatedTo('/companion');
    Native::visit('/videos', platform: $platform)->tap('Retry')->assertSee('Loading videos')
        ->wait()->assertMissingElement('activity_indicator')->assertSee('Retry');
})->with(['ios', 'android']);
