<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Native\Mobile\Events\Scanner\CodeScanned;
use Native\Mobile\Testing\Native;
use Native\Mobile\Testing\TestableComponent;

const JUMP_PREVIEW_API = 'https://supernative-builder-production-bgbqxh.laravel.cloud/jump';

function jumpPreviewSnapshot(string $detail = 'Morning swim'): array
{
    $screen = static fn (string $path, string $name, string $to, string $button) => [
        'path' => $path,
        'name' => $name,
        'tabs' => [],
        'nodes' => [
            ['type' => 'text', 'attrs' => ['text' => $name]],
            ['type' => 'pressable', 'to' => $to, 'children' => [
                ['type' => 'text', 'attrs' => ['text' => $button]],
            ]],
        ],
    ];

    return [
        'version' => 1,
        'name' => 'Ripple',
        'home' => '/s1',
        'theme' => ['light' => ['primary' => '#004677']],
        'screens' => [
            $screen('/s1', 'Upcoming events', '/s2', 'View event'),
            $screen('/s2', $detail, 'back', 'Return to list'),
        ],
    ];
}

function scanJumpPreview(string $ticket): TestableComponent
{
    $home = Native::visit('/')
        ->emitNative(CodeScanned::class, ['data' => 'jump://supernative?ticket='.$ticket, 'format' => 'qr'])
        ->assertNavigatedTo('/supernative')
        ->assertNativeNotCalled('JumpClient.Connect');

    expect(json_encode($home->navigationIntent(), JSON_THROW_ON_ERROR))->not->toContain($ticket);

    return $home->follow();
}

function jumpPreviewRequests(): array
{
    // Jump home can also refresh docs. Count all preview traffic and any
    // authenticated request, so a credential sent to the wrong host fails too.
    return Http::recorded(fn (Request $request) => str_starts_with($request->url(), JUMP_PREVIEW_API)
        || $request->hasHeader('Authorization'))
        ->map(fn (array $pair) => [
            $pair[0]->method(),
            $pair[0]->url(),
            $pair[0]->header('Authorization'),
            $pair[0]->header('If-None-Match'),
        ])->values()->all();
}

beforeEach(function () {
    Http::preventStrayRequests();
});

test('a scan opens a native preview, refreshes in place and handles screen taps locally', function () {
    // Builder tickets use Str::random(), while the exchanged reader token is hex.
    $ticket = str_repeat('sN7QxwA1', 8);
    $token = bin2hex(random_bytes(32));
    $etag = '"'.hash('sha256', 'first').'"';
    Http::fake([
        JUMP_PREVIEW_API.'/claim' => Http::response(['token' => $token, 'expires_at' => now()->addMinutes(20)->toIso8601String()]),
        JUMP_PREVIEW_API.'/relay' => Http::sequence()
            ->push(jumpPreviewSnapshot(), 200, ['ETag' => $etag])
            ->push('', 304, ['ETag' => $etag])
            ->push(jumpPreviewSnapshot('Afternoon swim'), 200, ['ETag' => '"'.hash('sha256', 'second').'"']),
        '*' => Http::response('', 404),
    ]);

    $preview = scanJumpPreview($ticket)
        ->assertSee('Upcoming events')
        ->tap('View event')->assertSee('Morning swim')
        ->firePoll('refreshPreview')->assertSee('Morning swim')
        ->firePoll('refreshPreview')->assertSee('Afternoon swim')->assertDontSee('Morning swim')
        ->tap('Return to list')->assertSee('Upcoming events');

    expect(json_encode($preview->tree(), JSON_THROW_ON_ERROR))->not->toContain($token, $ticket);
    $preview->call('leavePreview')->assertWentBack();

    expect(jumpPreviewRequests())->toBe([
        ['POST', JUMP_PREVIEW_API.'/claim', ['Bearer '.$ticket], []],
        ['GET', JUMP_PREVIEW_API.'/relay', ['Bearer '.$token], []],
        ['GET', JUMP_PREVIEW_API.'/relay', ['Bearer '.$token], [$etag]],
        ['GET', JUMP_PREVIEW_API.'/relay', ['Bearer '.$token], [$etag]],
    ]);
});

test('revocation clears the current frame and stops reads even when the component remains mounted', function () {
    $ticket = bin2hex(random_bytes(32));
    $token = bin2hex(random_bytes(32));
    Http::fake([
        JUMP_PREVIEW_API.'/claim' => Http::response(['token' => $token, 'expires_at' => now()->addMinutes(20)->toIso8601String()]),
        JUMP_PREVIEW_API.'/relay' => Http::sequence()->push(jumpPreviewSnapshot())->pushStatus(410),
        '*' => Http::response('', 404),
    ]);

    scanJumpPreview($ticket)
        ->assertSee('Upcoming events')
        ->firePoll('refreshPreview')->assertDontSee('Upcoming events')
        ->call('refreshPreview')->assertDontSee('Upcoming events');
    expect(jumpPreviewRequests())->toBe([
        ['POST', JUMP_PREVIEW_API.'/claim', ['Bearer '.$ticket], []],
        ['GET', JUMP_PREVIEW_API.'/relay', ['Bearer '.$token], []],
        ['GET', JUMP_PREVIEW_API.'/relay', ['Bearer '.$token], []],
    ]);
});

test('a rejected one-time scan cannot fetch screens or be replayed by reopening the route', function () {
    $ticket = bin2hex(random_bytes(32));
    Http::fake([JUMP_PREVIEW_API.'/claim' => Http::response([], 410), '*' => Http::response('', 404)]);

    scanJumpPreview($ticket)->assertDontSee($ticket)->call('refreshPreview');
    Native::visit('/supernative')->assertDontSee($ticket);
    expect(jumpPreviewRequests())->toBe([
        ['POST', JUMP_PREVIEW_API.'/claim', ['Bearer '.$ticket], []],
    ]);
});

test('invalid preview codes cannot select a server or start a remote session', function (string $code) {
    Http::fake();
    Native::visit('/')->emitNative(CodeScanned::class, ['data' => $code, 'format' => 'qr'])
        ->assertNoNavigation()
        ->assertSet('showExitHint', false)
        ->assertNativeNotCalled('JumpClient.Connect');
    expect(jumpPreviewRequests())->toBeEmpty();
})->with([
    'short ticket' => 'jump://supernative?ticket=123',
    'another scheme' => 'https://supernative?ticket='.str_repeat('a', 64),
    'host override' => 'jump://supernative?ticket='.str_repeat('a', 64).'&host=example.invalid&port=3000',
]);

test('a normal Jump QR still goes through the local discovery connection flow', function () {
    Http::fake();
    Native::visit('/')->emitNative(CodeScanned::class, ['data' => 'jump://connect?host=192.168.1.2&port=3000', 'format' => 'qr'])
        ->assertNoNavigation()
        ->assertSet('pendingHost', '192.168.1.2')
        ->assertSet('pendingPort', '3000')
        ->assertSet('showExitHint', true);
    expect(jumpPreviewRequests())->toBeEmpty();
});
