<?php

use App\NativeComponents\Companion;
use App\Support\CompanionApi;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Native\Mobile\Events\Scanner\CodeScanned;
use Native\Mobile\Facades\Browser;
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

test('browser sign-in returns to My apps with a Sanctum token held only in secure storage', function (string $platform) {
    $url = null;
    Browser::shouldReceive('open')->once()->andReturnUsing(function ($destination) use (&$url) {
        $url = $destination;

        return true;
    });
    $token = '123|'.Str::random(48);
    Http::fake([
        CompanionApi::HOST.'/exchange' => Http::response(['token' => $token]),
        CompanionApi::HOST.'/account*' => Http::response($this->session),
    ]);
    Native::visit('/companion', platform: $platform)->assertScreen(Companion::class)
        ->assertSee('Sign in with SuperNative')->tap('Sign in with SuperNative')->assertDontSee('Enter this code');
    Http::assertNothingSent();
    $flow = json_decode($this->store[CompanionApi::FLOW], true);
    expect($url)->toStartWith(CompanionApi::HOST.'/sign-in?')->not->toContain($flow['verifier']);
    parse_str(parse_url($url, PHP_URL_QUERY), $params);
    expect($params['code_challenge'])->toBe(rtrim(strtr(base64_encode(hash('sha256', $flow['verifier'], true)), '+/', '-_'), '='));
    $code = Str::random(64);
    $link = '/companion/callback/'.$params['state'].'.'.$code;
    $screen = Native::visit($link, platform: $platform)->assertSee('Saturday Club')
        ->assertDontSee($token)->assertDontSee($flow['verifier']);
    Http::assertSent(fn ($r) => $r->url() === CompanionApi::HOST.'/exchange' && $r['code'] === $code && $r['code_verifier'] === $flow['verifier']);
    Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer '.$token));
    expect($this->store)->toBe([CompanionApi::KEY => $token]);
    $screen->call('signOut')->assertSee('Signed out of this phone.');
    expect($this->store)->toBeEmpty();
    Native::visit($link, platform: $platform)->assertSee('Sign-in expired.');
    Http::assertSentCount(3);
})->with(['android', 'ios']);

test('mismatched, cancelled and expired callbacks never send credentials', function () {
    CompanionApi::start(null, false);
    $flow = json_decode($this->store[CompanionApi::FLOW], true);
    Native::visit('/companion/callback/'.Str::random(43).'.'.Str::random(64))->assertSee('different request');
    Native::visit('/companion/callback/'.$flow['state'].'.cancel')->assertSee('Sign-in cancelled.');
    expect($this->store)->toBeEmpty();
    $flow['until'] = time() - 1;
    $this->store[CompanionApi::FLOW] = json_encode($flow);
    Native::visit('/companion/callback/'.$flow['state'].'.'.Str::random(64))->assertSee('Sign-in expired.');
    Http::assertNothingSent();
    expect($this->store)->toBeEmpty();
});

test('a rejected exchange cannot leave the device signed in', function () {
    CompanionApi::start(null, false);
    $flow = json_decode($this->store[CompanionApi::FLOW], true);
    Http::fake([CompanionApi::HOST.'/exchange' => Http::response([], 401)]);
    Native::visit('/companion/callback/'.$flow['state'].'.'.Str::random(64))->assertSee('Could not finish sign-in.');
    expect($this->store)->toBeEmpty();
});

test('an expired connection cannot silently open a project', function () {
    $this->store[CompanionApi::KEY] = str_repeat('k', 64);
    Http::fake([CompanionApi::HOST.'/account*' => Http::response([], 401)]);
    Native::visit('/companion/'.$this->id)->assertSee('Reconnect this phone to SuperNative.');
    expect($this->store)->toBeEmpty();
    Http::assertSentCount(1);
});

test('an HTTPS preview opens the requested design after sign-in without a second tap', function (string $platform, string $session) {
    Browser::shouldReceive('open')->once()->andReturn(true);
    $token = '67|'.Str::random(48);
    $ticket = Str::random(64);
    $tickets = Http::sequence();
    if ($session === 'expired') {
        $this->store[CompanionApi::KEY] = '12|'.Str::random(48);
        $tickets->pushStatus(401);
    }
    $tickets->push(['ticket' => $ticket]);
    Http::fake([
        CompanionApi::HOST.'/exchange' => Http::response(['token' => $token]),
        CompanionApi::HOST.'/account/apps/'.$this->id.'/preview' => $tickets,
        CompanionApi::HOST.'/account/apps/'.$this->id => Http::response($this->appData),
        CompanionApi::HOST.'/account*' => Http::response($this->session),
        CompanionApi::HOST.'/claim' => Http::response(['token' => str_repeat('b', 64), 'expires_at' => now()->addMinutes(15)->toIso8601String()]),
        CompanionApi::HOST.'/relay' => Http::response(['version' => 1, 'name' => 'Club', 'home' => '/s1',
            'screens' => [['path' => '/s1', 'name' => 'Home', 'tabs' => [], 'nodes' => [['type' => 'text', 'attrs' => ['text' => 'Upcoming walks']]]]]]),
    ]);
    Native::visit('/jump/preview/'.$this->id, platform: $platform)->tap('Sign in with SuperNative');
    $flow = json_decode($this->store[CompanionApi::FLOW], true);
    expect($flow['project'])->toBe($this->id)->and($flow['review'])->toBeFalse();
    Native::visit('/companion/callback/'.$flow['state'].'.'.Str::random(64), platform: $platform)
        ->assertNavigatedTo('/supernative')->follow()->assertSee('Upcoming walks');
    Http::assertSent(fn ($r) => $r->url() === CompanionApi::HOST.'/account/apps/'.$this->id.'/preview' && $r->hasHeader('Authorization', 'Bearer '.$token));
    Http::assertSent(fn ($r) => $r->url() === CompanionApi::HOST.'/claim' && $r->hasHeader('Authorization', 'Bearer '.$ticket));
    expect($this->store)->toBe([CompanionApi::KEY => $token]);
})->with(['ios', 'android'])->with(['new', 'expired']);

test('scanning a chat QR uses the signed in team and never grants access by itself', function (string $platform) {
    $this->store[CompanionApi::KEY] = '12|'.Str::random(48);
    Http::fake([
        CompanionApi::HOST.'/account/apps/'.$this->id => Http::response([], 404),
        CompanionApi::HOST.'/account*' => Http::response($this->session),
    ]);
    Native::visit('/', platform: $platform)
        ->emitNative(CodeScanned::class, ['data' => CompanionApi::HOST.'/preview/'.$this->id, 'format' => 'qr'])
        ->assertNativeNotCalled('JumpClient.Connect')->assertNavigatedTo('/jump/preview/'.$this->id)
        ->follow()->assertSee('This app is unavailable to this account.');
    Http::assertSentCount(2);
    Http::assertNotSent(fn ($r) => $r->method() === 'POST');
})->with(['ios', 'android']);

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
