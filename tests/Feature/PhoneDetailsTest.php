<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Native\Mobile\Events\Scanner\CodeScanned;
use Native\Mobile\Testing\Native;

function claimWithPhone(array|string|null $info, ?string $model = null): array
{
    config(['nativephp.version' => '3.1.0']);
    Http::fake([
        'https://app.supernative.app/jump/claim' => Http::response(['token' => str_repeat('f', 64), 'expires_at' => now()->addMinutes(20)->toIso8601String()]),
        'https://app.supernative.app/jump/relay' => Http::response(['version' => 1, 'name' => 'Ripple', 'home' => '/s1', 'theme' => [], 'screens' => [
            ['path' => '/s1', 'name' => 'Home', 'tabs' => [], 'nodes' => [['type' => 'text', 'attrs' => ['text' => 'Upcoming events']]]],
        ]]),
        '*' => Http::response('', 404),
    ]);
    $bridge = Native::fakeBridge()->respondTo('Device.GetInfo', ['info' => is_array($info) ? json_encode($info) : $info]);
    $model === null ? $bridge->withoutCapability('JumpClient.DeviceModel') : $bridge->respondTo('JumpClient.DeviceModel', ['model' => $model]);

    Native::visit('/')
        ->emitNative(CodeScanned::class, ['data' => 'jump://supernative?ticket='.str_repeat('a', 64), 'format' => 'qr'])
        ->assertNavigatedTo('/supernative')->follow()->assertSee('Upcoming events');

    return Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/claim'))->sole()[0]->data();
}

it('describes an Android phone when it claims a preview, without its name', function () {
    expect(claimWithPhone(['name' => 'Ada’s phone', 'model' => 'Pixel 9', 'platform' => 'android', 'osVersion' => '16',
        'manufacturer' => 'Google', 'language' => 'en-GB', 'timezone' => 'Europe/London', 'isVirtual' => false]))
        ->toBe(['phone' => ['platform' => 'android', 'os_version' => '16', 'model' => 'Pixel 9', 'simulator' => false, 'app_version' => '3.1.0']]);
});

it('sends the exact iPhone model', function () {
    expect(claimWithPhone(['name' => 'iPhone', 'model' => 'iPhone', 'platform' => 'ios', 'osVersion' => '26.1', 'isVirtual' => true], 'iPhone18,1'))
        ->toBe(['phone' => ['platform' => 'ios', 'os_version' => '26.1', 'model' => 'iPhone18,1', 'simulator' => true, 'app_version' => '3.1.0']]);
});

it('falls back to the general model on shells without the bridge function', function () {
    expect(claimWithPhone(['model' => 'iPhone', 'platform' => 'ios', 'osVersion' => '18.2', 'isVirtual' => false])['phone']['model'])->toBe('iPhone');
});

it('still starts the preview when the phone says nothing useful', function (array|string|null $info) {
    expect(claimWithPhone($info))->toBe([]);
})->with([null, 'not json', [['platform' => 'toaster', 'model' => 'T1']]]);

it('registers the model bridge function for iOS only', function () {
    $manifest = json_decode(file_get_contents(base_path('plugins/nativephp/jump-client/nativephp.json')), true, flags: JSON_THROW_ON_ERROR);
    $function = collect($manifest['bridge_functions'])->firstWhere('name', 'JumpClient.DeviceModel');

    expect($function['ios'])->toBe('JumpClientFunctions.DeviceModel')->and($function)->not->toHaveKey('android');
});
