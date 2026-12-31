<?php

use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Native\Mobile\AsyncTask;
use Native\Mobile\Events\Motion\ShakeDetected;
use Native\Mobile\Testing\Native;
use Native\Mobile\Testing\TestableComponent;
use NativePHP\JumpClient\Facades\JumpClient;

const SIMULATOR_API = 'https://app.supernative.app/jump';

function simulatorVisit(array $stack): array
{
    return ['X-Jump-Navigation' => json_encode(['id' => (string) Str::uuid(), 'stack' => $stack], JSON_THROW_ON_ERROR)];
}

function simulatorSnapshot(?bool $signedIn = null): array
{
    $pages = ['/s1' => 'Chats', '/s2' => 'Contacts', '/s3' => 'New group', '/s4' => 'Login', '/s5' => 'Register', '/s6' => 'Logout'];
    $data = ['version' => 1, 'name' => 'Hush', 'home' => '/s1', 'live' => $signedIn !== null];
    foreach ($pages as $path => $name) {
        $data['screens'][] = ['path' => $path, 'name' => $name, 'nodes' => [['type' => 'text', 'attrs' => ['text' => "Sample $name"]]]];
    }
    if ($signedIn !== null) {
        $data['auth'] = [
            'host' => 'hush-demo.laravel.cloud', 'signed_in' => $signedIn,
            'login' => '/s4', 'register' => '/s5', 'forgot' => null, 'logout' => '/s6',
        ];
    }

    return $data;
}

function simulatorPreview(ResponseSequence $frames): TestableComponent
{
    Http::preventStrayRequests();
    Http::fake([
        SIMULATOR_API.'/claim' => Http::response(['token' => str_repeat('a', 64), 'expires_at' => now()->addMinutes(20)->toIso8601String()]),
        SIMULATOR_API.'/relay' => $frames,
        SIMULATOR_API.'/feedback' => Http::response(['edit' => true], 201),
        SIMULATOR_API.'/live' => function (Request $request) {
            $screen = array_column(simulatorSnapshot()['screens'], null, 'path')[$request['screen']];
            $screen['nodes'][0]['attrs']['text'] = 'Live '.$screen['name'];

            return Http::response(['account' => 'Alex', 'screen' => $screen, 'actions' => []]);
        },
    ]);
    app()->instance('jump.pending-supernative', str_repeat('A', 64));

    return Native::visit('/supernative', platform: 'ios');
}

test('the native Back button follows paired canvas history without replaying the visit', function () {
    $snapshot = simulatorSnapshot();
    array_unshift($snapshot['screens'][2]['nodes'], [
        'type' => 'row',
        'top_bar' => ['title' => 'New group', 'display_mode' => 'inline', 'back' => true, 'actions' => []],
    ]);
    $visit = simulatorVisit(['/s1', '/s2', '/s3']);
    $preview = simulatorPreview(Http::sequence()->push($snapshot, 200, $visit)->push('', 304, $visit));
    $preview->assertNavTitle('New group')->assertDontSee('Done')->assertDontSee('Back')
        ->emitNative(ShakeDetected::class)->assertSee('Done')->tap('Hide')
        ->pressBack()->assertSee('Sample Contacts')->assertMissingElement('native_root_stack')
        ->firePoll('refreshPreview')->assertSee('Sample Contacts')
        ->pressBack()->assertSee('Sample Chats')->assertNoNavigation();
});

test('the latest simulator stack follows pushes, tabs and back once even with unchanged markup', function () {
    $push = simulatorVisit(['/s2', '/s3']);
    $frames = Http::sequence()->push(simulatorSnapshot(), 200, $push)
        ->push('', 304, $push)
        ->push('', 304, simulatorVisit(['/s1', '/s2']))
        ->push('', 304, simulatorVisit(['/s2']))
        ->push('', 304, simulatorVisit(['/s1']))
        ->push('', 304, simulatorVisit(['/s2', '/s3']))
        ->push(simulatorSnapshot(), 200, simulatorVisit(['/s2']));
    $preview = simulatorPreview($frames);
    $history = fn () => $preview->instance()->render()->getData()['canGoBack'];
    $preview->assertSee('Sample New group')->call('go', 'back')->assertSee('Sample Contacts')
        ->firePoll('refreshPreview')->assertSee('Sample Contacts')
        ->firePoll('refreshPreview')->assertSee('Sample Contacts');
    expect($history())->toBeTrue();
    $preview->firePoll('refreshPreview')->assertSee('Sample Contacts');
    expect($history())->toBeFalse();
    $preview->firePoll('refreshPreview')->assertSee('Sample Chats')
        ->firePoll('refreshPreview')->assertSee('Sample New group')
        ->firePoll('refreshPreview')->assertSee('Sample Contacts');
    expect($history())->toBeFalse();
});

test('live navigation loads exactly the selected screen once and excludes auth pages from back history', function () {
    $move = simulatorVisit(['/s4', '/s2']);
    $preview = simulatorPreview(Http::sequence()
        ->push(simulatorSnapshot(true), 200, ['ETag' => '"'.str_repeat('a', 64).'"'])
        ->push('', 304, $move)->push('', 304, $move)
        ->push('', 304, simulatorVisit(['/s6']))
        ->push('', 304, simulatorVisit(['/s5']))
        ->push(simulatorSnapshot(true), 200, simulatorVisit(['/s3']) + ['ETag' => '"'.str_repeat('a', 64).'"']));
    $preview->assertSee('Live Chats')
        ->firePoll('refreshPreview')->assertSee('Live Contacts')->assertDontSee('Live Chats')->assertDontSee('Sample Contacts');
    expect($preview->instance()->render()->getData()['canGoBack'])->toBeFalse();
    $preview->firePoll('refreshPreview')->firePoll('refreshPreview')->firePoll('refreshPreview')->assertSee('Live Contacts')
        ->firePoll('refreshPreview')->assertSee('Live New group');
    $reads = Http::recorded(fn ($request) => $request->url() === SIMULATOR_API.'/live');
    expect($reads->map(fn ($pair) => $pair[0]['screen'])->values()->all())->toBe(['/s1', '/s2', '/s3']);
    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/auth'));
});

test('the simulator can switch empty auth screens but cannot bypass login or reset typed credentials', function () {
    $preview = simulatorPreview(Http::sequence()->push(simulatorSnapshot(false), 200, simulatorVisit(['/s2']))
        ->push('', 304, simulatorVisit(['/s5']))->push('', 304, simulatorVisit(['/s4']))
        ->push('', 304, simulatorVisit(['/s3'])));
    $preview->assertSee('Sign in')->assertDontSee('Sample Contacts')
        ->firePoll('refreshPreview')->assertSee('Name');
    $generation = $preview->instance()->render()->getData()['authGeneration'];
    $preview->call('enterAuth', $generation, 'name', 'Alex')
        ->firePoll('refreshPreview')->firePoll('refreshPreview')->assertSee('Name')->assertDontSee('Sample New group');
    expect($preview->instance()->render()->getData()['authGeneration'])->toBe($generation);
    Http::assertNotSent(fn ($request) => $request->url() === SIMULATOR_API.'/live');
});

test('open comments and live forms stay on the original screen', function () {
    $first = simulatorVisit(['/s2']);
    $second = simulatorVisit(['/s3']);
    JumpClient::shouldReceive('capturePreview')->once()->andReturn('private-jpeg');
    $preview = simulatorPreview(Http::sequence()->push(simulatorSnapshot(true))
        ->push('', 304, $first)->push('', 304, $first)
        ->push('', 304, $second)->push('', 304, $second)
        ->push('', 304, simulatorVisit(['/s2'])));
    $preview->call('openComment')->input('comment', 'Keep this draft')->firePoll('refreshPreview')
        ->assertSet('comment', 'Keep this draft')->assertSee('Live Chats')
        ->tap('Cancel')->firePoll('refreshPreview')->assertSee('Live Chats')
        ->call('openLive')->firePoll('refreshPreview')->call('closeLive')
        ->firePoll('refreshPreview')->assertSee('Live Chats')
        ->firePoll('refreshPreview')->assertSee('Live Contacts');
});

test('a simulator move cannot transfer the previous screen edit receipt', function () {
    AsyncTask::fake();
    try {
        $move = simulatorVisit(['/s2']);
        JumpClient::shouldReceive('capturePreview')->once()->andReturn(null);
        $preview = simulatorPreview(Http::sequence()->push(simulatorSnapshot())
            ->push(['updating' => true], 202, $move)
            ->push('', 304, $move + ['X-Jump-Edit-Result' => 'changed'])
            ->push('', 304, ['X-Jump-Edit-Result' => 'changed']));
        $preview->call('openComment')->input('comment', 'Change the title')->tap('Send to AI')
            ->firePoll('refreshPreview')->assertSee('Sample Chats')
            ->firePoll('refreshPreview')->assertSee('Sample Contacts');
        expect($preview->instance()->render()->getData()['editResult'])->toBeNull();
        $preview->call('go', '/s1')->firePoll('refreshPreview');
        expect($preview->instance()->render()->getData()['editResult'])->toBe('changed');
    } finally {
        AsyncTask::clearFake();
    }
});

test('invalid or unknown simulator targets cannot navigate or trigger actions', function () {
    $frames = Http::sequence()->push(simulatorSnapshot())
        ->push('', 304, ['X-Jump-Navigation' => 'not-json'])
        ->push('', 304, ['X-Jump-Navigation' => '{"id":"bad","stack":["/s2"]}']);
    foreach ([[], ['/s25'], [['/s2']], ['action:1'], ['https://example.test'], array_fill(0, 34, '/s2')] as $stack) {
        $frames->push('', 304, simulatorVisit($stack));
    }
    $preview = simulatorPreview($frames);
    for ($i = 0; $i < 8; $i++) {
        $preview->firePoll('refreshPreview')->assertSee('Sample Chats');
    }
    Http::assertSentCount(10);
});
