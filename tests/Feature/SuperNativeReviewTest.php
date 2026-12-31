<?php

use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Http;
use Native\Mobile\AsyncTask;
use Native\Mobile\Events\Motion\ShakeDetected;
use Native\Mobile\Events\Scanner\CodeScanned;
use Native\Mobile\Testing\Native;
use Native\Mobile\Testing\TestableComponent;
use NativePHP\JumpClient\Facades\JumpClient;

const REVIEW_API = 'https://app.supernative.app/jump';

beforeEach(fn () => AsyncTask::fake());
afterEach(fn () => AsyncTask::clearFake());

function reviewSnapshot(string $label = 'New group', bool $live = false): array
{
    return [
        'version' => 1, 'name' => 'Hush', 'home' => '/s1', 'live' => $live,
        'screens' => [
            ['path' => '/s1', 'name' => 'Contacts', 'nodes' => [
                ['type' => 'text', 'attrs' => ['text' => $label]],
                ['type' => 'pressable', 'to' => '/s2', 'children' => [
                    ['type' => 'text', 'attrs' => ['text' => 'Open chats']],
                ]],
            ]],
            ['path' => '/s2', 'name' => 'Chats', 'nodes' => [
                ['type' => 'pressable', 'to' => '/s1', 'children' => [
                    ['type' => 'text', 'attrs' => ['text' => 'Open contacts']],
                ]],
            ]],
        ],
    ];
}

function reviewLiveScreen(string $label): array
{
    return ['account' => 'Test', 'actions' => [], 'screen' => reviewSnapshot($label)['screens'][0]];
}

function reviewPreview(ResponseSequence $frames, ?ResponseSequence $live = null, bool $edit = true): TestableComponent
{
    Http::preventStrayRequests();
    Http::fake([
        REVIEW_API.'/claim' => Http::response(['token' => str_repeat('d', 64), 'expires_at' => now()->addMinutes(20)->toIso8601String()]),
        REVIEW_API.'/relay' => $frames,
        REVIEW_API.'/live' => $live ?? Http::response('', 404),
        REVIEW_API.'/feedback' => Http::response(['id' => 123, 'edit' => $edit], 201),
        '*' => Http::response('', 404),
    ]);

    return Native::visit('/', platform: 'ios')
        ->emitNative(CodeScanned::class, ['data' => 'jump://supernative?ticket='.str_repeat('a', 64), 'format' => 'qr'])
        ->follow()->emitNative(ShakeDetected::class)->tap('Comment')->input('comment', 'Make the button full width');
}

function reviewRequests(string $endpoint): array
{
    return Http::recorded(fn (Request $request) => $request->url() === REVIEW_API.'/'.$endpoint)
        ->map(fn ($pair) => $pair[0])->values()->all();
}

test('a phone edit asks for review once on its completed screen, even when returning to a cached frame', function () {
    $etag = '"'.hash('sha256', 'contacts').'"';
    $preview = reviewPreview(Http::sequence()
        ->push(reviewSnapshot())
        ->push(['updating' => true], 202)
        ->push(reviewSnapshot('Updated contacts'), 200, ['ETag' => $etag])
        ->push('', 304, ['X-Jump-Edit-Result' => 'changed'])
        ->push('', 304));

    $preview->tap('Send to AI')->assertDontSee('Did this fix it?')
        ->firePoll('refreshPreview')->assertSee('Updating…')->assertDontSee('Did this fix it?')
        ->tap('Open chats')->firePoll('refreshPreview')->assertSee('Chats')->assertDontSee('Did this fix it?')
        ->tap('Back')->assertSee('Updated contacts')->firePoll('refreshPreview')
        ->assertSee('Did this fix it?')->assertSee('Needs work')->assertDontSee('Comment')
        ->assertElement('pressable', fn ($node) => ($node['props']['ref'] ?? null) === 'supernative-capture-preview')
        ->tap('Looks good')->assertDontSee('Did this fix it?')
        ->firePoll('refreshPreview')->assertDontSee('Did this fix it?');

    $requests = reviewRequests('feedback');
    expect($requests)->toHaveCount(1);
    $id = array_column($requests[0]->data(), 'contents', 'name')['request_id'];
    $polls = reviewRequests('relay');
    expect(array_map(fn (Request $read) => $read->header('X-Jump-Edit'), $polls))
        ->toBe([[], [$id], [], [$id], []])
        ->and($polls[3]->header('If-None-Match'))->toBe([$etag]);
});

test('a hidden review stays out of the app until shake and preserves the current draft', function () {
    JumpClient::shouldReceive('capturePreview')->once()->andReturn(null);
    $preview = reviewPreview(Http::sequence()->push(reviewSnapshot())
        ->push(reviewSnapshot('Updated screen'), 200, ['X-Jump-Edit-Result' => 'changed']));
    $preview->emitNative(ShakeDetected::class)->assertSet('comment', 'Make the button full width')
        ->tap('Send to AI')->tap('Hide')->assertDontSee('Comment')
        ->firePoll('refreshPreview')->assertSee('Updated screen')
        ->assertDontSee('Did this fix it?')->assertDontSee('Needs work')->assertDontSee('Done')
        ->emitNative(ShakeDetected::class)->assertSee('Did this fix it?')->assertSee('Needs work')
        ->tap('Looks good')->tap('Hide')->assertSee('Updated screen')->assertDontSee('Done');
    expect(reviewRequests('feedback'))->toHaveCount(1);
});

test('needs work takes a fresh capture only on tap and keeps follow-up attachments optional', function () {
    JumpClient::shouldReceive('capturePreview')->times(3)->andReturn('before', 'cancelled', 'after');
    $preview = reviewPreview(Http::sequence()->push(reviewSnapshot())
        ->push(reviewSnapshot('Full width button'), 200, ['X-Jump-Edit-Result' => 'changed']));

    $preview->toggle('includeScreenshot', true)->tap('Send to AI with screenshot')
        ->firePoll('refreshPreview')->assertSee('Full width button')->assertSee('Did this fix it?')
        ->tap('Needs work')->assertSet('includeScreenshot', false)->assertSet('comment', '')
        ->tap('Cancel')->assertSee('Did this fix it?');
    expect(reviewRequests('feedback'))->toHaveCount(1);
    // The iOS bridge authorizes one capture from this local pressable only.
    $preview->tap('supernative-capture-preview')->input('comment', 'Increase the padding')
        ->toggle('includeScreenshot', true)->tap('Send to AI with screenshot')
        ->assertDontSee('Did this fix it?');

    [$first, $followUp] = reviewRequests('feedback');
    $fields = fn (Request $r) => array_column($r->data(), 'contents', 'name');
    expect($first->hasFile('screenshot', 'before', 'preview.jpg'))->toBeTrue()
        ->and($followUp->hasFile('screenshot', 'after', 'preview.jpg'))->toBeTrue()
        ->and($fields($followUp)['request_id'])->not->toBe($fields($first)['request_id'])
        ->and($fields($followUp)['screen'])->toBe('/s1');
});

test('a pending review survives a screen temporarily leaving the ready list while on another screen', function () {
    $partial = [...reviewSnapshot(), 'home' => '/s2', 'screens' => [['path' => '/s2', 'name' => 'Chats', 'nodes' => []]]];
    reviewPreview(Http::sequence()->push(reviewSnapshot())->push($partial)
        ->push(reviewSnapshot('Changed button'), 200, ['ETag' => '"'.hash('sha256', 'button').'"'])
        ->push('', 304, ['X-Jump-Edit-Result' => 'changed']))
        ->tap('Send to AI')->tap('Open chats')
        ->firePoll('refreshPreview')->assertSee('Chats')->assertDontSee('Open contacts')
        ->firePoll('refreshPreview')->assertDontSee('Did this fix it?')
        ->tap('Open contacts')->assertSee('Changed button')
        ->firePoll('refreshPreview')->assertSee('Did this fix it?');
});

test('unrelated refreshes, old notes and superseded edits never ask for approval', function (bool $edit, ?string $result) {
    $headers = $result === null ? [] : ['X-Jump-Edit-Result' => $result];
    reviewPreview(Http::sequence()->push(reviewSnapshot())
        ->push(reviewSnapshot('Another change'), 200, $headers), edit: $edit)
        ->tap('Send to AI')->firePoll('refreshPreview')->assertSee('Another change')
        ->assertDontSee('Did this fix it?')->assertDontSee('Looks good')->assertDontSee('Needs work');
})->with([[true, null], [false, 'changed'], [true, 'superseded']]);

test('edits with no visible result can be dismissed without approving or resubmitting', function (string $result, string $message) {
    reviewPreview(Http::sequence()->push(reviewSnapshot(), 200, ['ETag' => '"'.hash('sha256', 'original').'"'])
        ->push('', 304, ['X-Jump-Edit-Result' => $result])->push('', 304))
        ->tap('Send to AI')->firePoll('refreshPreview')
        ->assertSee($message)->assertSee('Needs work')->assertDontSee('Did this fix it?')->assertDontSee('Looks good')
        ->tap('Dismiss')->firePoll('refreshPreview')->assertDontSee('Dismiss');
    expect(reviewRequests('feedback'))->toHaveCount(1);
})->with([['unchanged', 'No changes were made.'], ['failed', 'The edit failed.']]);

test('a live edit waits for the updated live screen to load before offering review', function () {
    $headers = ['X-Jump-Edit-Result' => 'changed'];
    $preview = reviewPreview(Http::sequence()->push(reviewSnapshot(live: true))
        ->push(reviewSnapshot('Sample content', true), 200, $headers),
        Http::sequence()->push(reviewLiveScreen('Live contacts'))->pushStatus(503)->push(reviewLiveScreen('Updated live contacts'), 200, $headers));

    $preview->tap('Send to AI')->firePoll('refreshPreview')->assertSee('Live data unavailable')
        ->assertDontSee('Sample content')->assertDontSee('Did this fix it?')
        ->tap('Try again')->assertElement('activity_indicator')->assertDontSee('Did this fix it?')
        ->wait()->assertMissingElement('activity_indicator')->assertSee('Updated live contacts')->assertSee('Did this fix it?');
    $id = array_column(reviewRequests('feedback')[0]->data(), 'contents', 'name')['request_id'];
    expect(array_map(fn (Request $read) => $read->header('X-Jump-Edit'), reviewRequests('live')))
        ->toBe([[], [$id], [$id]]);
});

test('a newer live revision arriving between the relay and the data read cannot be approved as the phone edit', function () {
    reviewPreview(Http::sequence()->push(reviewSnapshot(live: true))
        ->push(reviewSnapshot('Sample content', true), 200, ['X-Jump-Edit-Result' => 'changed']),
        Http::sequence()->push(reviewLiveScreen('Live contacts'))
            ->push(reviewLiveScreen('Newer revision'), 200, ['X-Jump-Edit-Result' => 'superseded']))
        ->tap('Send to AI')->firePoll('refreshPreview')->assertSee('Newer revision')
        ->assertDontSee('Did this fix it?')->assertDontSee('Looks good');
});

test('a late result on a cached live screen refreshes its data only once and stays dismissed', function () {
    $receipt = ['X-Jump-Edit-Result' => 'changed'];
    $etag = ['ETag' => '"'.hash('sha256', 'changed').'"'];
    $preview = reviewPreview(Http::sequence()->push(reviewSnapshot(live: true))
        ->push(reviewSnapshot('Updated layout', true), 200, $etag)
        ->push('', 304, $receipt)->push('', 304, $receipt)->push('', 304),
        Http::sequence()->push(reviewLiveScreen('Original'))->push(reviewLiveScreen('New layout'))
            ->push(reviewLiveScreen('New layout'), 200, $receipt));

    $preview->tap('Send to AI')->firePoll('refreshPreview')->assertSee('New layout')->assertDontSee('Did this fix it?')
        ->firePoll('refreshPreview')->assertSee('Did this fix it?')
        ->firePoll('refreshPreview')->assertSee('Did this fix it?')
        ->tap('Looks good')->firePoll('refreshPreview')->assertDontSee('Did this fix it?')->assertSee('Comment');
    expect(reviewRequests('live'))->toHaveCount(3);
    expect(reviewRequests('feedback'))->toHaveCount(1);
});
