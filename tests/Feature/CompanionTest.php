<?php

use App\NativeComponents\Companion;
use App\Support\CompanionApi;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Native\Mobile\Events\Scanner\CodeScanned;
use Native\Mobile\Facades\Browser;
use Native\Mobile\Facades\SecureStorage;
use Native\Mobile\Testing\Native;
use Native\Mobile\Testing\TestableComponent;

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
    Browser::shouldReceive('auth')->once()->andReturnUsing(function ($destination) use (&$url) {
        $url = $destination;

        return true;
    });
    $token = '123|'.Str::random(48);
    Http::fake([
        CompanionApi::HOST.'/exchange' => Http::response(['token' => $token]),
        CompanionApi::HOST.'/account*' => Http::response($this->session),
    ]);
    Native::visit('/companion', platform: $platform)->assertScreen(Companion::class)
        ->assertSee('Sign in with SuperNative')->tap('Sign in with SuperNative')->assertElement('activity_indicator')->wait()->assertDontSee('Enter this code');
    Http::assertNothingSent();
    $flow = json_decode($this->store[CompanionApi::FLOW], true);
    expect($url)->toStartWith('https://studio.supernative.app/jump/sign-in?')->not->toContain($flow['verifier']);
    parse_str(parse_url($url, PHP_URL_QUERY), $params);
    expect($params['code_challenge'])->toBe(rtrim(strtr(base64_encode(hash('sha256', $flow['verifier'], true)), '+/', '-_'), '='));
    $code = Str::random(64);
    $link = '/companion/callback/'.$params['state'].'.'.$code;
    $screen = Native::visit($link, platform: $platform)->assertSee('Saturday Club')
        ->assertDontSee($token)->assertDontSee($flow['verifier']);
    Http::assertSent(fn ($r) => $r->url() === CompanionApi::HOST.'/exchange' && $r['code'] === $code && $r['code_verifier'] === $flow['verifier']);
    Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer '.$token));
    expect($this->store)->toBe([CompanionApi::KEY => $token]);
    $screen->tap('New app')->set('prompt', 'Draft for this team')->set('guided', true)
        ->tap('companion-back')->tap('account')->tap('Sign out')->assertElement('activity_indicator')->wait()
        ->assertSee('Signed out of this phone.')->assertSet('prompt', '')->assertSet('guided', false);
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
    Browser::shouldReceive('auth')->once()->andReturn(true);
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
    Native::visit('/jump/preview/'.$this->id, platform: $platform)->tap('Sign in with SuperNative')->assertElement('activity_indicator')->wait();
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
    Native::visit('/companion')->assertSee('New app')->tap('Saturday Club')->assertElement('activity_indicator')->wait()
        ->assertSee('Open preview')->assertSee('Version history')->assertDontSee('New roster')
        ->tap('Build and release')->tap('Review build and deployment')->assertSee('Confirm')
        ->tap('Cancel')->tap('companion-back')->tap('Version history')->tap('New roster')->assertElement('activity_indicator')->wait();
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

test('the creator can dictate, review, and start a project by tapping the actual controls', function (string $os, bool $guided) {
    $this->store[CompanionApi::KEY] = str_repeat('k', 64);
    Native::fakeBridge()->respondTo('JumpClient.Dictate', ['state' => 'done', 'text' => 'Run a weekly club']);
    Http::fake([
        CompanionApi::HOST.'/account/apps' => Http::response(['id' => $this->id], 202),
        CompanionApi::HOST.'/account/apps/'.$this->id => Http::response($this->appData),
        CompanionApi::HOST.'/account*' => Http::response($this->session),
    ]);
    $screen = Native::visit('/companion', platform: $os)
        ->assertDontSee('Notify me when previews are ready')
        ->assertDontSee('Dictate')->tap('New app')->assertSee('Review plan before design')
        ->assertSet('guided', false)->set('guided', $guided)
        ->tap('Dictate')->assertSet('prompt', 'Run a weekly club')
        ->tap('Create app')->assertSee('Review before starting');
    Http::assertNotSent(fn ($r) => $r->method() === 'POST');
    $screen->tap('Confirm')->assertElement('activity_indicator')->wait()->assertSee('Open preview');
    Http::assertSent(fn ($r) => $r->method() === 'POST' && $r['mode'] === ($guided ? 'guided' : 'auto') && $r['prompt'] === 'Run a weekly club' && $r['price'] === 5);
})->with(['android', 'ios'])->with([true, false]);

test('approval buttons act on the displayed request, even if the inbox order changes', function () {
    $this->store[CompanionApi::KEY] = str_repeat('k', 64);
    $id = (string) Str::uuid();
    $this->session['requests'] = [['id' => $id, 'action' => 'edit', 'description' => 'Change roster']];
    Http::fake([CompanionApi::HOST.'/account/requests/'.$id => Http::response(['declined' => true]),
        CompanionApi::HOST.'/account*' => Http::response($this->session)]);
    Native::visit('/companion')->assertDontSee('Decline')->tap('Approvals')->tap('Decline')->assertElement('activity_indicator')->wait();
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
    Native::visit('/companion/review/'.$this->id)->tap('TestFlight')->assertSee('Review before starting')
        ->tap('Cancel')->assertSee('TestFlight')->tap('Close review')->assertSee('Open preview');
    Native::visit('/companion')->tap('Saturday Club')->wait()->tap('Build and release')
        ->assertMissingElement('activity_indicator')->tap('Review store builds')
        ->assertSee('Checking builds')->wait()->assertMissingElement('activity_indicator')->assertSee('TestFlight');
    Http::assertNotSent(fn ($r) => ($r->data()['action'] ?? null) === 'release');
});

test('the library separates launching a ready preview from managing projects', function (string $os) {
    $this->store[CompanionApi::KEY] = str_repeat('k', 64);
    $other = (string) Str::uuid();
    $this->session['projects'][] = array_merge($this->appData, ['id' => $other, 'name' => 'Weekday Club',
        'preview' => false, 'status' => 'generating', 'finished' => 1]);
    Http::fake([
        CompanionApi::HOST.'/account/apps/'.$this->id.'/preview' => Http::response(['ticket' => str_repeat('c', 64)]),
        CompanionApi::HOST.'/account*' => Http::response($this->session),
    ]);
    Native::visit('/companion', platform: $os)
        ->assertSee('Preview ready')->assertSee('Designing')->assertSee('1/3 screens')
        ->assertDontSee('Dictate')->assertDontSee('Sign out')->assertDontSee('Devices and AI assistants')
        ->assertDontSee('Preview Weekday Club')->assertDontSee('Version history')
        ->call('quickPreview', $other)->assertNoNavigation()
        ->tap('preview-'.$this->id)->assertElement('activity_indicator')->wait()->assertNavigatedTo('/supernative');
    Http::assertSentCount(2);
    Http::assertSent(fn ($r) => $r->method() === 'POST' && $r->url() === CompanionApi::HOST.'/account/apps/'.$this->id.'/preview');
})->with(['ios', 'android']);

test('editing and reviewing are separate steps and back preserves the draft', function (string $os) {
    $this->store[CompanionApi::KEY] = str_repeat('k', 64);
    Http::fake([
        CompanionApi::HOST.'/account/apps/'.$this->id => Http::response($this->appData),
        CompanionApi::HOST.'/account*' => Http::response($this->session),
    ]);
    Native::visit('/companion', platform: $os)->tap('Saturday Club')->assertElement('activity_indicator')->wait()
        ->assertSee('Open preview')->assertDontSee('Review edit')->assertDontSee('Review store builds')
        ->tap('Edit design')->tap('Review edit')->assertSee('Describe the change')
        ->set('prompt', 'Make the icons orange')->tap('Review edit')->assertSee('Review before starting')
        ->call('onBackPressed')->assertSet('prompt', 'Make the icons orange')->assertSee('Review edit')
        ->tap('companion-back')->assertSee('Open preview')->assertDontSee('Dictate')
        ->tap('Activity')->assertSee('Connect daily reports')->tap('companion-back')
        ->tap('First users')->assertSee('Suggest a growth experiment')
        ->tap('companion-back')->tap('companion-back')->assertMissingElement('activity_indicator')->tap('New app')->assertSet('prompt', '')
        ->tap('Create app')->assertSee('at least 8 characters')->assertDontSee('Confirm');
    Http::assertNotSent(fn ($r) => $r->method() === 'POST');
})->with(['ios', 'android']);

test('a proposed change needing a second approval takes the owner straight to the inbox', function () {
    $this->store[CompanionApi::KEY] = str_repeat('k', 64);
    $request = (string) Str::uuid();
    $this->session['requests'] = [['id' => $request, 'action' => 'confirm_edit', 'description' => 'Redraw the home screen for 1 credit']];
    Http::fake([
        CompanionApi::HOST.'/account/apps/'.$this->id.'/action' => Http::response(['review' => $request]),
        CompanionApi::HOST.'/account/apps/'.$this->id => Http::response($this->appData),
        CompanionApi::HOST.'/account*' => Http::response($this->session),
    ]);
    Native::visit('/companion')->tap('Saturday Club')->assertElement('activity_indicator')->wait()->tap('Edit design')
        ->set('prompt', 'Redraw the home screen')->tap('Review edit')->tap('Confirm')->assertElement('activity_indicator')->wait()
        ->assertSee('Approvals')->assertSee('Redraw the home screen for 1 credit')->assertSee('Decline')
        ->tap('companion-back')->assertSee('Saturday Club')->assertDontSee('Decline');
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/requests/'));
});

test('the account page opens the connections portal and empty pages stay navigable', function () {
    $this->store[CompanionApi::KEY] = str_repeat('k', 64);
    Browser::shouldReceive('open')->once()->with(CompanionApi::HOST.'/connect')->andReturn(true);
    Http::fake([CompanionApi::HOST.'/account*' => Http::sequence()
        ->push(array_merge($this->session, ['more' => true]))
        ->push(array_merge($this->session, ['page' => 2, 'projects' => []]))
        ->push(array_merge($this->session, ['projects' => []]))]);
    Native::visit('/companion')->tap('account')->assertSee('Sign out')->assertDontSee('Saturday Club')
        ->assertDontSee('Notify me when previews are ready')->tap('Devices and AI assistants')->assertElement('activity_indicator')->wait()
        ->tap('companion-back')->tap('More apps')->assertElement('activity_indicator')->wait()->assertSee('No more apps')
        ->tap('Previous')->assertElement('activity_indicator')->wait()->assertSee('No apps yet')->tap('New app')->assertSee('Create app');
});

test('a slow preview only spins on the selected row, ignores queued taps, and can be retried after failure', function (string $os) {
    $this->store[CompanionApi::KEY] = str_repeat('k', 64);
    $this->session['projects'][] = [...$this->appData, 'id' => (string) Str::uuid(), 'name' => 'Second project'];
    Http::fake([
        CompanionApi::HOST.'/account/apps/'.$this->id.'/preview' => Http::sequence()
            ->push([], 429)->push(['ticket' => str_repeat('c', 64)]),
        CompanionApi::HOST.'/account*' => Http::response($this->session),
    ]);
    $ref = 'preview-'.$this->id;
    $callback = null;
    $screen = Native::visit('/companion', platform: $os)->assertElement('pressable', function ($node) use ($ref, &$callback) {
        if (($node['props']['ref'] ?? null) !== $ref) {
            return false;
        }
        $callback = $node['on_press'];

        return true;
    });
    $screen->tap($ref)->assertSee('Opening preview')
        ->assertElement('pressable', fn ($node) => ($node['props']['ref'] ?? null) === $ref
            && ! isset($node['on_press']) && $node['children'][0]['children'][0]['type'] === 'activity_indicator')
        ->assertNoNavigation();
    expect(substr_count(json_encode($screen->tree()), '"activity_indicator"'))->toBe(1);
    Http::assertSentCount(1);

    // Replay the original native callback before and after the response, as on a double tap.
    $screen->fireEvent('requestButton', TestableComponent::EVENT_PRESS, ['callback_id' => $callback])
        ->wait()->assertSee('Please wait a moment')->assertMissingElement('activity_indicator')
        ->fireEvent('requestButton', TestableComponent::EVENT_PRESS, ['callback_id' => $callback])
        ->wait()->assertNoNavigation()->assertMissingElement('activity_indicator');
    Http::assertSentCount(2);
    $screen->tap($ref)->assertDontSee('Please wait a moment')->assertSee('Opening preview')
        ->wait()->assertNavigatedTo('/supernative');
    Http::assertSentCount(3);
})->with(['ios', 'android']);

test('manual refresh and alert changes give feedback, background polls and local panels stay quiet', function (string $os) {
    $this->store[CompanionApi::KEY] = str_repeat('k', 64);
    $this->session['alerts'] = true;
    Http::fake([
        CompanionApi::HOST.'/account/notifications' => Http::response([]),
        CompanionApi::HOST.'/account*' => Http::response($this->session),
    ]);
    $screen = Native::visit('/companion', platform: $os)->firePoll('tick')->assertMissingElement('activity_indicator')
        ->tap('refresh')->assertSee('Refreshing')->assertElement('activity_indicator');
    Http::assertSentCount(1);
    $screen->wait()->assertMissingElement('activity_indicator')->tap('account')->assertMissingElement('activity_indicator')
        ->tap('Turn off preview alerts')->assertSee('Updating alerts')->wait()->assertMissingElement('activity_indicator');
    Http::assertSentCount(3);
})->with(['android', 'ios']);

test('sign-in uses the platform authentication session and never falls back to an ordinary open', function (string $platform) {
    $bridge = Native::fakeBridge()->respondTo('Browser.OpenAuth', ['success' => false]);
    $screen = Native::visit('/companion', platform: $platform)
        ->tap('Sign in with SuperNative')->assertSee('Opening sign-in')->wait()
        ->assertNativeCalled('Browser.OpenAuth', fn ($payload) => str_starts_with($payload['url'], 'https://studio.supernative.app/jump/sign-in?'))
        ->assertNativeNotCalled('Browser.Open')->assertSee('Could not start sign-in.')
        ->assertMissingElement('activity_indicator');
    $bridge->respondTo('Browser.OpenAuth', ['success' => true]);
    $screen->tap('Sign in with SuperNative')->wait()->assertNativeCalledTimes('Browser.OpenAuth', 2)
        ->assertNativeNotCalled('Browser.Open')->assertDontSee('Could not start sign-in.');
    Http::assertNothingSent();
})->with(['ios', 'android']);

test('the tapped project keeps its identity in both directions and back does not wait on a request', function (string $os) {
    $this->store[CompanionApi::KEY] = str_repeat('k', 64);
    Http::fake([
        CompanionApi::HOST.'/account/apps/'.$this->id => Http::response([...$this->appData, 'screens' => 6]),
        CompanionApi::HOST.'/account*' => Http::response($this->session),
    ]);
    $screen = Native::visit('/companion', platform: $os);
    $checkIdentity = function () use ($screen) {
        $screen->assertElement('column', fn ($node) => ($node['props']['ref'] ?? '') === 'project-icon-'.$this->id)
            ->assertSee('Saturday Club');
    };
    $checkIdentity();
    $screen->tap('Saturday Club')->assertSee('Opening Saturday Club')->assertNativeNotCalled('NativeUI.Transition.Set')
        ->wait()->assertSee('Open preview')->assertNativeCalled('NativeUI.Transition.Set', fn ($p) => $p['type'] === 'morph');
    $checkIdentity();
    $screen->tap('Version history')->assertSee('New roster')->pressBack()->assertSee('Open preview')
        ->tap('companion-back')->assertMissingElement('activity_indicator')->assertSee('6 screens')->assertNoNavigation();
    Http::assertSentCount(2);
    $screen->firePoll('tick')->assertSee('3 screens');
    Http::assertSentCount(3);
    expect(array_column(array_column($screen->callsTo('NativeUI.Transition.Set'), 'params'), 'type'))
        ->toBe(['morph', 'slide_from_right', 'slide_from_left', 'morph']);
})->with(['ios', 'android']);

test('composing and confirming move up and down without animating typing, errors, refreshes or retries', function (string $os) {
    $this->store[CompanionApi::KEY] = str_repeat('k', 64);
    Http::fake([
        CompanionApi::HOST.'/account/apps/'.$this->id => Http::response([], 404),
        CompanionApi::HOST.'/account*' => Http::response($this->session),
    ]);
    $screen = Native::visit('/companion', platform: $os)
        ->tap('refresh')->wait()->firePoll('tick')
        ->tap('Saturday Club')->wait()->assertSee('unavailable')->assertNativeNotCalled('NativeUI.Transition.Set')
        ->tap('New app')->tap('Create app')->assertSee('at least 8 characters')
        ->set('prompt', 'Plan a club trip')->tap('Create app')->tap('Cancel')
        ->assertSet('prompt', 'Plan a club trip')->pressBack()->assertSee('New app')
        ->tap('account')->tap('Sign out')->wait()->assertSee('Sign in with SuperNative');
    expect(array_column(array_column($screen->callsTo('NativeUI.Transition.Set'), 'params'), 'type'))
        ->toBe(['slide_from_bottom', 'slide_from_bottom', 'slide_to_bottom', 'slide_to_bottom', 'slide_from_right', 'fade']);
})->with(['ios', 'android']);

test('a failed page request stays put and retry moves one page, then previous reverses it', function () {
    $this->store[CompanionApi::KEY] = str_repeat('k', 64);
    Http::fake([CompanionApi::HOST.'/account*' => Http::sequence()
        ->push([...$this->session, 'more' => true])->pushStatus(429)
        ->push([...$this->session, 'page' => 2, 'projects' => []])->push($this->session)]);
    $screen = Native::visit('/companion')->tap('More apps')->wait()->assertSee('Page 1')
        ->assertNativeNotCalled('NativeUI.Transition.Set')->tap('More apps')->wait()->assertSee('Page 2')
        ->tap('Previous')->wait()->assertSee('Saturday Club');
    Http::assertNotSent(fn ($r) => $r['page'] == 3);
    expect(array_column(array_column($screen->callsTo('NativeUI.Transition.Set'), 'params'), 'type'))
        ->toBe(['slide_from_right', 'slide_from_left']);
});

test('preview dismissal restores the exact project before polling and the launcher is popped to once', function () {
    $this->store[CompanionApi::KEY] = str_repeat('k', 64);
    Http::fake([
        CompanionApi::HOST.'/account/apps/'.$this->id.'/preview' => Http::response(['ticket' => str_repeat('a', 64)]),
        CompanionApi::HOST.'/account/apps/'.$this->id => Http::response($this->appData),
        CompanionApi::HOST.'/account*' => Http::response($this->session),
        CompanionApi::HOST.'/claim' => Http::response([], 410),
    ]);
    // Use the harness's flow stack. A forced platform treats each test route as a device root.
    $project = Native::visit('/')->tap('My apps')->wait()->follow()
        ->tap('Saturday Club')->wait()->tap('Open preview')->wait()
        ->assertTransition('slide_from_bottom')->follow()->tap('Return to Jump')
        ->assertTransition('slide_to_bottom')->goBack()->assertSee('Open preview')->assertMissingElement('activity_indicator');
    Http::assertSentCount(4);
    $project->pressBack()->assertSee('New app')->pressBack()->assertWentBack()
        ->assertTransition('slide_from_left')->goBack()->assertSee('Nearby servers');
});

test('buttons keep the previous screen while loading and cold links still get a placeholder', function () {
    $bridge = Native::fakeBridge();
    Native::visit('/companion')->assertSee('Sign in with SuperNative')
        ->tap('companion-back')->assertReplacedWith('/')->assertTransition('slide_from_left');
    expect(json_encode($bridge->publishes[0]))->toContain('activity_indicator');

    $home = Native::visit('/')->tap('My apps')->wait();
    $count = count($bridge->publishes);
    $home->follow()->assertSee('Sign in with SuperNative');
    expect($bridge->publishes)->toHaveCount($count + 1);
    expect(json_encode($bridge->lastPublish()))->not->toContain('activity_indicator');
});
