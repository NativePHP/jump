<?php

use App\NativeComponents\Companion;
use App\Support\CompanionApi;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Native\Mobile\Facades\SecureStorage;
use Native\Mobile\Testing\Native;

beforeEach(function () {
    Http::preventStrayRequests();
    $this->store = [];
    SecureStorage::shouldReceive('get')->andReturnUsing(fn ($key) => $this->store[$key] ?? null);
    SecureStorage::shouldReceive('set')->andReturnUsing(function ($key, $value) {
        $this->store[$key] = $value;

        return true;
    });
    SecureStorage::shouldReceive('delete')->andReturnUsing(function ($key) {
        unset($this->store[$key]);

        return true;
    });
    $this->id = (string) Str::uuid();
    $this->appData = ['id' => $this->id, 'name' => 'Saturday Club', 'preview' => true, 'screens' => 3, 'finished' => 3, 'build' => null,
        'step' => null, 'status' => 'ready', 'server' => null, 'failed' => 0, 'plan' => null, 'metrics' => ['day' => null], 'growth' => null,
        'issues' => [], 'cost' => 3, 'versions' => [['number' => 2, 'summary' => 'New roster']]];
    $this->session = ['team' => 'Shane', 'credits' => 23, 'price' => 5, 'edit_price' => 1, 'alerts' => false, 'push_available' => true,
        'projects' => [$this->appData], 'page' => 1, 'more' => false, 'requests' => []];
});

test('connect with a browser code and leave the secret out of the rendered screen', function (string $platform) {
    Http::fake([
        CompanionApi::HOST.'/device' => Http::response(['code' => '12345678', 'token' => str_repeat('t', 64)]),
        CompanionApi::HOST.'/account*' => Http::response($this->session),
    ]);
    $screen = Native::visit('/companion', platform: $platform)->assertScreen(Companion::class)
        ->assertSee('Sign in with SuperNative')->call('startLogin')->assertSee('1234 5678')
        ->assertDontSee(str_repeat('t', 64))->call('refresh')->assertSee('Saturday Club')
        ->call('signOut')->assertSee('Signed out of this phone.');
    expect($this->store)->toBeEmpty();
})->with(['android', 'ios']);

test('an expired connection cannot silently open a project', function () {
    $this->store[CompanionApi::KEY] = str_repeat('k', 64);
    Http::fake([CompanionApi::HOST.'/account*' => Http::response([], 401)]);
    Native::visit('/companion/'.$this->id)->assertSee('Reconnect this phone to SuperNative.');
    expect($this->store)->toBeEmpty();
    Http::assertSentCount(1);
});

test('app list supports review and read-only version previews', function () {
    $this->store[CompanionApi::KEY] = str_repeat('k', 64);
    Http::fake([
        CompanionApi::HOST.'/account/apps/'.$this->id.'/preview' => Http::response(['ticket' => str_repeat('a', 64)]),
        CompanionApi::HOST.'/account/apps/'.$this->id => Http::response($this->appData),
        CompanionApi::HOST.'/account*' => Http::response($this->session),
        CompanionApi::HOST.'/claim' => Http::response([], 410),
    ]);
    Native::visit('/companion')->assertSee('Create app')->call('openApp', $this->id)
        ->assertSee('Open preview')->assertSee('Version history')->call('confirm', 'build')->assertSee('Confirm')
        ->call('cancel')->call('preview', 2);
    Http::assertSent(fn ($r) => $r->url() === CompanionApi::HOST.'/account/apps/'.$this->id.'/preview' && $r['version'] === 2);
});

test('tap from a closed app resolves a fresh device ticket and does not auto-approve', function () {
    $this->store[CompanionApi::KEY] = str_repeat('k', 64);
    Http::fake([
        CompanionApi::HOST.'/account/apps/'.$this->id.'/preview' => Http::response(['ticket' => str_repeat('b', 64)]),
        CompanionApi::HOST.'/account/apps/'.$this->id => Http::response($this->appData),
        CompanionApi::HOST.'/account*' => Http::response($this->session),
        CompanionApi::HOST.'/claim' => Http::response([], 410),
    ]);
    Native::visit('/companion/'.$this->id);
    Http::assertSent(fn ($r) => $r->url() === CompanionApi::HOST.'/account/apps/'.$this->id.'/preview' && $r->hasHeader('Authorization', 'Bearer '.str_repeat('k', 64)));
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/action'));
});

test('the creator can dictate, review, and start a project by tapping the actual controls', function (string $os) {
    $this->store[CompanionApi::KEY] = str_repeat('k', 64);
    Native::fakeBridge()->respondTo('JumpClient.Dictate', ['state' => 'done', 'text' => 'Run a weekly club']);
    Http::fake([
        CompanionApi::HOST.'/account/apps' => Http::response(['id' => $this->id], 202),
        CompanionApi::HOST.'/account/apps/'.$this->id => Http::response($this->appData),
        CompanionApi::HOST.'/account*' => Http::response($this->session),
    ]);
    $screen = Native::visit('/companion', platform: $os)
        ->assertDontSee('Notify me when previews are ready')
        ->tap('Dictate')->assertSet('prompt', 'Run a weekly club')
        ->tap('Create app')->assertSee('Review before starting');
    Http::assertNotSent(fn ($r) => $r->method() === 'POST');
    $screen->tap('Confirm')->assertSee('Open preview');
    Http::assertSent(fn ($r) => $r->method() === 'POST' && $r['mode'] === 'auto' && $r['prompt'] === 'Run a weekly club' && $r['price'] === 5);
})->with(['android', 'ios']);

test('approval buttons act on the displayed request, even if the inbox order changes', function () {
    $this->store[CompanionApi::KEY] = str_repeat('k', 64);
    $id = (string) Str::uuid();
    $this->session['requests'] = [['id' => $id, 'action' => 'edit', 'description' => 'Change roster']];
    Http::fake([CompanionApi::HOST.'/account/requests/'.$id => Http::response(['declined' => true]),
        CompanionApi::HOST.'/account*' => Http::response($this->session)]);
    Native::visit('/companion')->tap('Decline');
    Http::assertSent(fn ($r) => $r->url() === CompanionApi::HOST.'/account/requests/'.$id && $r['approve'] === false);
});

test('a release deep link only reviews the destination until explicitly confirmed', function () {
    $this->store[CompanionApi::KEY] = str_repeat('k', 64);
    Http::fake([
        CompanionApi::HOST.'/account/apps/'.$this->id.'/action' => Http::response(['release' => [
            'version' => '1.0', 'review' => str_repeat('d', 64), 'source' => 'saved', 'sample' => false, 'android' => null, 'ios' => null]]),
        CompanionApi::HOST.'/account/apps/'.$this->id => Http::response($this->appData),
        CompanionApi::HOST.'/account*' => Http::response($this->session),
    ]);
    Native::visit('/companion/review/'.$this->id)->tap('TestFlight')->assertSee('Review before starting')->tap('Cancel');
    Http::assertNotSent(fn ($r) => ($r->data()['action'] ?? null) === 'release');
});
