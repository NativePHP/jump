<?php

use Illuminate\Support\Facades\Cache;
use Native\Mobile\Events\Scanner\CodeScanned;
use Native\Mobile\Testing\Native;
use NativePHP\Discovery\Events\ServerFound;

test('returning local users keep the existing opt-out and can connect without a cloud account', function (string $platform) {
    // Written by the previous launcher, before the SuperNative home existed.
    Cache::forever('jump.exit-hint-seen', true);

    Native::visit('/', platform: $platform)
        ->emitNative(CodeScanned::class, ['data' => 'jump://connect?host=10.0.0.11&port=3000', 'format' => 'qr'])
        ->assertSet('showExitHint', false)
        ->assertNativeCalled('JumpClient.Connect', fn (array $params) => $params['host'] === '10.0.0.11' && $params['port'] === '3000');
})->with(['ios', 'android']);

test('leaving a development session restarts discovery and clears stale nearby servers', function (string $platform) {
    $server = ['host' => '10.0.0.12', 'port' => '3000', 'name' => 'Previous preview'];
    Native::visit('/', platform: $platform)
        ->emitNative(ServerFound::class, $server)
        ->press('toggleServers')->assertSee('Previous preview')
        ->emitNative('__jumpResume')
        ->assertNativeCalled('Discovery.Stop')
        ->assertSet('showServers', false)
        ->press('toggleServers')->assertDontSee('Previous preview')->assertSee('Nearby servers')
        ->emitNative(ServerFound::class, [...$server, 'name' => 'New preview'])
        ->assertSee('New preview')->assertSee('1 server nearby');
})->with(['ios', 'android']);
