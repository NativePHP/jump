<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Native\Mobile\Events\Biometric\Completed;
use Native\Mobile\Events\Motion\ShakeDetected;
use Native\Mobile\Facades\Biometrics;
use Native\Mobile\Facades\SecureStorage;
use Native\Mobile\PendingBiometric;
use Native\Mobile\Testing\Native;
use Native\Mobile\Testing\TestableComponent;
use NativePHP\JumpClient\Facades\JumpClient;

const AUTH_GRANT_URL = 'https://app.supernative.app/jump';

function appAuthData(bool $signedIn = false): array
{
    return [
        'version' => 1, 'name' => 'Hush', 'home' => '/s8', 'live' => true,
        'theme' => ['light' => ['primary' => '#0B253C']],
        'auth' => [
            'host' => 'hush-demo.laravel.cloud', 'signed_in' => $signedIn,
            'login' => '/s1', 'register' => null, 'forgot' => '/s3', 'logout' => '/s4',
        ],
        'screens' => [
            ['path' => '/s8', 'name' => 'Contacts', 'nodes' => [['type' => 'text', 'attrs' => ['text' => 'Sample contact']]]],
            ['path' => '/s1', 'name' => 'Login', 'nodes' => [['type' => 'text', 'attrs' => ['text' => 'Untrusted remote prompt']]]],
            ['path' => '/s3', 'name' => 'Forgot', 'nodes' => []],
            ['path' => '/s4', 'name' => 'Log out', 'nodes' => []],
        ],
    ];
}

function appAuthLive(): array
{
    $screen = appAuthData(true)['screens'][0];
    $screen['nodes'] = [
        ['type' => 'text', 'attrs' => ['text' => 'Private contact']],
        ['type' => 'pressable', 'to' => 'action:123', 'children' => [['type' => 'text', 'attrs' => ['text' => 'Exit account']]]],
    ];

    return ['account' => 'Hush user', 'screen' => $screen, 'actions' => [[
        'id' => 123, 'key' => 'logout', 'method' => 'LOGOUT', 'label' => 'Sign out of app',
        'revision' => hash('sha256', 'exit'), 'fields' => [],
    ]]];
}

function appAuthVisit(mixed $relay, mixed $accounts = null, mixed $live = null, ?string $platform = null): TestableComponent
{
    Http::preventStrayRequests();
    Http::fake([
        AUTH_GRANT_URL.'/claim' => Http::response(['token' => str_repeat('e', 64), 'expires_at' => now()->addMinutes(20)->toIso8601String()]),
        AUTH_GRANT_URL.'/relay' => $relay,
        AUTH_GRANT_URL.'/auth' => $accounts ?? Http::response([], 422),
        AUTH_GRANT_URL.'/live' => $live ?? Http::response(appAuthLive()),
        '*' => Http::response('', 404),
    ]);
    app()->instance('jump.pending-supernative', str_repeat('A', 64));

    return Native::visit('/supernative', platform: $platform);
}

function appAuthRequests(string $endpoint = 'auth'): array
{
    return Http::recorded(fn (Request $request) => $request->url() === AUTH_GRANT_URL.'/'.$endpoint)
        ->map(fn (array $pair) => $pair[0])->values()->all();
}

test('a signed-out preview presents only local app-specific inputs and sends credentials on explicit sign-in', function () {
    JumpClient::shouldReceive('capturePreview')->never();
    $relay = Http::sequence()->push(appAuthData(), 200, ['ETag' => '"'.hash('sha256', 'initial').'"'])
        ->push('', 304)->push(appAuthData(true));
    $preview = appAuthVisit($relay, Http::response(['signed_in' => true]))
        ->assertSee('Hush')->assertSee('hush-demo.laravel.cloud')->assertSee('Sign in')
        ->assertDontSee('Comment')->assertDontSee('Live')->assertDontSee('Sample contact')
        ->assertDontSee('Untrusted remote prompt')->assertDontSee('Private contact')
        ->assertElement('bare_text_input', fn ($node) => ($node['props']['ref'] ?? '') === 'app-password' && $node['props']['secure'])
        ->call('openComment')->call('openLive')->call('go', '/s8')->call('openAction', 123)->call('refreshLive')
        ->input('app-email', 'demo@example.test')->input('app-password', 'password-test')
        ->firePoll('refreshPreview');
    expect(appAuthRequests())->toBeEmpty()->and(appAuthRequests('live'))->toBeEmpty()
        ->and(json_encode($preview->tree()))->not->toContain('demo@example.test', 'password-test', str_repeat('e', 64));
    $generation = $preview->instance()->render()->getData()['authGeneration'];
    $preview->tap('Sign in')->assertElement('activity_indicator')->wait()->assertSee('Private contact')->assertDontSee('Comment')->emitNative(ShakeDetected::class)->assertSee('Comment')->assertSee('Live')
        ->assertMissingElement('bare_text_input')->call('submitAuth', $generation);
    expect(appAuthRequests())->toHaveCount(1)->and(appAuthRequests('live'))->toHaveCount(1);
    $request = appAuthRequests()[0];
    expect($request->method())->toBe('POST')
        ->and($request->header('Authorization'))->toBe(['Bearer '.str_repeat('e', 64)])
        ->and($request->data())->toMatchArray(['mode' => 'login', 'email' => 'demo@example.test', 'password' => 'password-test'])
        ->and($request->data()['request_id'])->toMatch('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D')
        ->and(appAuthRequests('relay')[1]->header('X-Jump-Screen'))->toBe(['/s1'])
        ->and(appAuthRequests('relay')[2]->header('If-None-Match'))->toBeEmpty()
        ->and(appAuthRequests('relay')[2]->header('X-Jump-Screen'))->toBeEmpty()
        ->and(appAuthRequests('live')[0]->data())->toBe(['screen' => '/s8']);
    Http::assertSentCount(6);
});

test('creating an account works without a designed registration screen and requires explicit complete details', function () {
    $preview = appAuthVisit(Http::sequence()->push(appAuthData())->push(appAuthData(true)), Http::response(['signed_in' => true]))
        ->input('app-password', 'old password')->tap('Create account')->assertSee('Name')
        ->input('app-email', 'test@example.test')->tap('Create account')->assertElement('activity_indicator')->wait()->assertSee('Enter your name.')
        ->input('app-name', '  Jamie  ')->tap('Create account')->assertElement('activity_indicator')->wait()->assertSee('Choose a password')
        ->input('app-password', '1234567')->tap('Create account')->assertElement('activity_indicator')->wait()->assertSee('Choose a password');
    expect(appAuthRequests())->toBeEmpty();
    $preview->input('app-password', ' A secure test ');
    $preview->tap('Create account')->assertElement('activity_indicator')->wait()->assertSee('Private contact');
    expect(appAuthRequests()[0]->data())->toMatchArray([
        'mode' => 'register', 'name' => 'Jamie', 'email' => 'test@example.test', 'password' => ' A secure test ',
    ]);
});

test('password reset sends only the typed email and returns to a clean login', function () {
    $preview = appAuthVisit(Http::response(appAuthData()), Http::response(['signed_in' => false, 'sent' => true]))
        ->input('app-password', 'not-to-be-sent')->tap('Forgot password?')->assertSee('Reset password')
        ->input('app-email', 'invalid')->tap('Send reset link')->assertElement('activity_indicator')->wait()->assertSee('Enter a valid email address.')
        ->input('app-email', 'reset@example.test')->tap('Send reset link')->assertElement('activity_indicator')->wait()->assertSee('Check your email')
        ->assertSee('Forgot password?')->tap('Sign in')->assertElement('activity_indicator')->wait()->assertSee('Enter a valid email address.');
    expect(appAuthRequests())->toHaveCount(1)->and(appAuthRequests('live'))->toBeEmpty();
    $payload = appAuthRequests()[0]->data();
    expect($payload)->toBe(['mode' => 'forgot', 'request_id' => $payload['request_id'], 'email' => 'reset@example.test'])
        ->and(json_encode($preview->tree()))->not->toContain('reset@example.test', 'not-to-be-sent');
});

test('the live menu and bound logout actions ask first and wipe the protected screen after confirmation', function (string $how) {
    $preview = appAuthVisit(Http::sequence()->push(appAuthData(true))->push(appAuthData()),
        Http::response(['signed_in' => false]))->assertSee('Private contact')
        ->emitNative(ShakeDetected::class)->tap('Live')->tap('Log out')->assertSee('Confirm log out')->tap('Cancel')->assertSee('Private contact');
    match ($how) {
        'menu' => $preview->tap('Live')->tap('Log out'),
        'path' => $preview->call('go', '/s4'),
        'action' => $preview->tap('Exit account'),
    };
    expect(appAuthRequests())->toBeEmpty();
    $preview->tap('Confirm log out')->assertElement('activity_indicator')->wait()->assertSee('Sign in')->assertDontSee('Private contact')->assertDontSee('Hush user')
        ->assertDontSee('Comment')->call('openLive')->call('go', '/s8')->call('sendAction');
    $payload = appAuthRequests()[0]->data();
    expect($payload)->toBe(['mode' => 'logout', 'request_id' => $payload['request_id']])
        ->and(appAuthRequests('action'))->toBeEmpty()->and(appAuthRequests('live'))->toHaveCount(1);
})->with(['menu', 'path', 'action']);

test('trusted Jump account chrome stays visible and peer changes preserve private typing', function (string $platform) {
    $app = appAuthData();
    $app['theme']['light']['primary'] = $platform === 'android' ? '#FFF2EB' : '#AA274A';
    $app['screens'][1]['name'] = 'Untrusted remote title';
    $frames = Http::sequence()
        ->push($app, 200, ['X-Jump-Data-Version' => str_repeat('a', 32)])
        ->push('', 304, ['X-Jump-Data-Version' => str_repeat('b', 32)])
        ->push($app, 200, ['X-Jump-Data-Version' => str_repeat('c', 32)])
        ->push(appAuthData(true));
    $screen = appAuthVisit($frames, Http::response(['signed_in' => true]), platform: $platform)
        ->assertSee('Jump preview')->assertSee('Done')->assertSee('hush-demo.laravel.cloud')
        ->assertSkiaCanvas('jump-account-mark')->assertSkiaCanvas('jump-account-seal')
        ->assertDontSee('Untrusted remote prompt')->assertDontSee('Untrusted remote title')
        ->tap('Create account')->assertSee('Create your account')->assertSee('hush-demo.laravel.cloud')
        ->tap('Back to sign in')->tap('Forgot password?')->assertSee('Reset password')->assertSee('Jump preview')
        ->tap('Back to sign in')->assertSee('Welcome back')
        ->input('app-email', 'typing@example.test')->input('app-password', 'Private typing');
    $generation = $screen->instance()->render()->getData()['authGeneration'];
    $screen->firePoll('refreshPreview')->firePoll('refreshPreview')->assertSee('Sign in');
    expect($screen->instance()->render()->getData()['authGeneration'])->toBe($generation)
        ->and(appAuthRequests())->toBeEmpty()->and(appAuthRequests('live'))->toBeEmpty()
        ->and(json_encode($screen->tree()))->not->toContain('typing@example.test', 'Private typing');
    $screen->tap('Sign in')->wait()->assertSee('Private contact')->assertDontSee('Jump preview');
    expect(appAuthRequests()[0]->data())->toMatchArray(['email' => 'typing@example.test', 'password' => 'Private typing']);
})->with(['ios', 'android']);

test('uses the project form with local credential handlers on both platforms', function ($platform) {
    $data = appAuthData();
    $data['screens'][1]['auth_form'] = true;
    $data['screens'][1]['nodes'] = [
        ['type' => 'text', 'attrs' => ['text' => 'Your project login']],
        ['type' => 'text', 'attrs' => ['text' => 'Email'], 'control' => ['id' => 1, 'kind' => 'input', 'secure' => false, 'limit' => 255, 'multiline' => false, 'group' => substr(hash('sha256', 'form.email'), 0, 16)]],
        ['type' => 'text', 'attrs' => ['text' => 'Password'], 'control' => ['id' => 2, 'kind' => 'input', 'secure' => true, 'limit' => 255, 'multiline' => false, 'group' => 'aaabbbcccdddeeee']],
        ['type' => 'pressable', 'to' => '/s1', 'children' => [['type' => 'text', 'attrs' => ['text' => 'Continue']]]],
        ['type' => 'pressable', 'to' => '/s3', 'children' => [['type' => 'text', 'attrs' => ['text' => 'Reset access']]]],
    ];
    $preview = appAuthVisit(Http::response($data), platform: $platform)
        ->assertSee('Your project login')->assertSee('hush-demo.laravel.cloud')
        ->input('app-email', 'test@example.test')->input('app-password', 'password-demo');
    expect(json_encode($preview->tree()))->not->toContain('test@example.test', 'password-demo');
    $preview->tap('Continue')->wait();
    expect(appAuthRequests())->toHaveCount(1)
        ->and(appAuthRequests()[0]['mode'])->toBe('login');
    $preview->tap('Reset access')->assertSee('Reset password');
})->with(['ios', 'android']);

function deviceAuthData(bool $signedIn = false): array
{
    $data = appAuthData($signedIn);
    $data['auth']['device_scope'] = hash('sha256', 'studio-account-and-project');

    return $data;
}

function mockLivePrompt(object $state): void
{
    $prompt = Mockery::mock(PendingBiometric::class);
    $prompt->shouldReceive('id')->once()->andReturnUsing(function ($id) use ($state, $prompt) {
        $state->id = $id;

        return $prompt;
    });
    $prompt->shouldReceive('prompt')->once()->andReturn(true);
    Biometrics::shouldReceive('prompt')->once()->andReturn($prompt);
}

test('Live enrollment saves only after a matching biometric event and fresh account validation', function ($platform) {
    $state = new stdClass;
    mockLivePrompt($state);
    $handle = str_repeat('b', 64);
    SecureStorage::shouldReceive('get')->andReturn(null);
    SecureStorage::shouldReceive('delete')->once()->andReturn(true);
    SecureStorage::shouldReceive('set')->once()->withArgs(function ($key, $value) use ($handle) {
        return str_starts_with($key, 'jump.live.') && json_decode($value, true) === ['handle' => $handle, 'lock' => true];
    })->andReturn(true);
    $preview = appAuthVisit(Http::sequence()->push(deviceAuthData())->push(deviceAuthData(true)),
        Http::sequence()->push(['signed_in' => false, 'handle' => $handle])->push(['signed_in' => true]), platform: $platform);
    $preview->assertElement('checkbox')->check('live-device-lock')
        ->input('app-email', 'demo@example.test')->input('app-password', 'password-test')
        ->tap('Sign in')->wait()->assertSee('Confirm on your device to continue.')
        ->emitNative(Completed::class, ['success' => true, 'id' => 'wrong'])
        ->firePoll('refreshPreview')->assertDontSee('Private contact');
    expect(appAuthRequests())->toHaveCount(1)->and(appAuthRequests()[0]['challenge'])->toBeTrue()
        ->and(json_encode($preview->tree()))->not->toContain($handle);
    $preview->emitNative(Completed::class, ['success' => true, 'id' => $state->id])->assertSee('Private contact');
    expect(appAuthRequests()[1]['mode'])->toBe('resume')->and(appAuthRequests()[1]['handle'])->toBe($handle);
})->with(['ios', 'android']);

test('returning Live accounts wait for biometrics and cancellation stays on password login', function ($success) {
    $state = new stdClass;
    mockLivePrompt($state);
    $handle = str_repeat('c', 64);
    SecureStorage::shouldReceive('get')->andReturn(json_encode(['handle' => $handle, 'lock' => true]));
    $preview = appAuthVisit(Http::sequence()->push(deviceAuthData())->push(deviceAuthData(true)), Http::response(['signed_in' => true]));
    expect(appAuthRequests())->toBeEmpty()->and(appAuthRequests('live'))->toBeEmpty();
    $preview->emitNative(Completed::class, ['success' => $success, 'id' => $state->id]);
    if ($success) {
        $preview->assertSee('Private contact');
        expect(appAuthRequests()[0]['handle'])->toBe($handle);
    } else {
        $preview->assertSee('Sign in with your password to continue.')->assertDontSee('Private contact');
        expect(appAuthRequests())->toBeEmpty();
    }
})->with([true, false]);

test('an expired unlocked session clears secure storage and never loads account data', function () {
    SecureStorage::shouldReceive('get')->once()->andReturn(json_encode(['handle' => str_repeat('d', 64), 'lock' => false]));
    SecureStorage::shouldReceive('delete')->once()->andReturn(true);
    appAuthVisit(Http::response(deviceAuthData()), Http::response([], 422))
        ->assertSee('Your session expired. Sign in again.')->assertDontSee('Private contact');
    expect(appAuthRequests('live'))->toBeEmpty();
});

test('unchecked login remembers a valid session without opting in and logout removes it', function () {
    $handle = str_repeat('a', 64);
    SecureStorage::shouldReceive('get')->once()->andReturn(null);
    SecureStorage::shouldReceive('delete')->twice()->andReturn(true);
    SecureStorage::shouldReceive('set')->once()->withArgs(fn ($key, $value) => json_decode($value, true) === ['handle' => $handle, 'lock' => false])->andReturn(true);
    Biometrics::shouldReceive('prompt')->never();
    $preview = appAuthVisit(Http::sequence()->push(deviceAuthData())->push(deviceAuthData(true))->push(deviceAuthData()),
        Http::sequence()->push(['signed_in' => true, 'handle' => $handle])->push(['signed_in' => false]));
    $preview->input('app-email', 'demo@example.test')->input('app-password', 'password-test')
        ->tap('Sign in')->wait()->assertSee('Private contact')->call('requestLogout');
    $preview->call('submitAuth', $preview->instance()->render()->getData()['authGeneration'])->assertDontSee('Private contact');
    expect(appAuthRequests()[1]['mode'])->toBe('logout');
});
