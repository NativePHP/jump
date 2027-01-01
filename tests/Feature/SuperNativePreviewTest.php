<?php

use App\Support\SuperNativeControls;
use App\Support\SuperNativeDrafts;
use App\Support\SuperNativeRenderer;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Native\Mobile\AsyncTask;
use Native\Mobile\Events\App\AppBackgrounded;
use Native\Mobile\Events\App\AppForegrounded;
use Native\Mobile\Events\Async\AsyncTaskFailed;
use Native\Mobile\Events\Async\AsyncTaskFinished;
use Native\Mobile\Events\Motion\ShakeDetected;
use Native\Mobile\Events\Scanner\CodeScanned;
use Native\Mobile\Events\Scanner\ScannerCancelled;
use Native\Mobile\Facades\Device;
use Native\Mobile\Support\AsyncTaskRunner;
use Native\Mobile\Support\AsyncTaskTransport;
use Native\Mobile\Testing\Native;
use Native\Mobile\Testing\TestableComponent;
use NativePHP\JumpClient\Facades\JumpClient;
use NativePHP\LocalNotifications\Facades\LocalNotifications;
use NativePHP\MediaPlayer\Facades\MediaPlayer;

const JUMP_PREVIEW_API = 'https://app.supernative.app/jump';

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

function scanJumpPreview(string $ticket, ?string $platform = null): TestableComponent
{
    $home = Native::visit('/', platform: $platform)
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

function feedbackPreview(mixed $feedback, mixed $frames = null): TestableComponent
{
    Http::fake([
        JUMP_PREVIEW_API.'/claim' => Http::response(['token' => str_repeat('f', 64), 'expires_at' => now()->addMinutes(20)->toIso8601String()]),
        JUMP_PREVIEW_API.'/relay' => $frames ?? Http::response(jumpPreviewSnapshot()),
        JUMP_PREVIEW_API.'/feedback' => $feedback,
        '*' => Http::response('', 404),
    ]);

    return scanJumpPreview(str_repeat('c', 64))->tap('View event')->emitNative(ShakeDetected::class);
}

function feedbackRequests(): array
{
    return Http::recorded(fn (Request $request) => $request->url() === JUMP_PREVIEW_API.'/feedback')
        ->map(fn (array $pair) => $pair[0])->values()->all();
}

function liveJumpScreen(string $text = 'Current events', int $index = 0): array
{
    $screen = jumpPreviewSnapshot()['screens'][$index];
    $screen['nodes'][0]['attrs']['text'] = $text;
    $screen['nodes'][] = ['type' => 'pressable', 'to' => 'action:23', 'children' => [
        ['type' => 'text', 'attrs' => ['text' => 'Update event']],
    ]];

    return [
        'screen' => $screen,
        'account' => 'Alex (demo)',
        'actions' => [
            [
                'id' => 23, 'key' => 'event_update', 'label' => 'Change event', 'method' => 'PATCH',
                'revision' => hash('sha256', 'update'), 'fields' => [
                    ['name' => 'title', 'label' => 'Name', 'type' => 'text', 'required' => true, 'options' => []],
                    ['name' => 'published', 'label' => 'Published', 'type' => 'toggle', 'required' => true, 'options' => []],
                    ['name' => 'type', 'label' => 'Activity', 'type' => 'select', 'required' => false, 'options' => ['Swim', 'Run']],
                    ['name' => 'starts', 'label' => 'Date', 'type' => 'date', 'required' => false, 'options' => []],
                ],
            ],
            [
                'id' => 24, 'key' => 'event-delete', 'label' => 'Remove event', 'method' => 'DELETE',
                'revision' => hash('sha256', 'delete'), 'fields' => [],
            ],
        ],
    ];
}

function liveJumpSnapshot(): array
{
    $snapshot = [...jumpPreviewSnapshot(), 'live' => true];
    // A screen name also appears in the header. Use separate sample content
    // to detect stale content without mistaking the header for a sample.
    $snapshot['screens'][0]['nodes'][0]['attrs']['text'] = 'Sample list';
    $snapshot['screens'][1]['nodes'][0]['attrs']['text'] = 'Sample detail';

    return $snapshot;
}

function liveJumpPreview(mixed $live, mixed $writes = null, mixed $frames = null, ?string $platform = null): TestableComponent
{
    Http::fake([
        JUMP_PREVIEW_API.'/claim' => Http::response(['token' => str_repeat('d', 64), 'expires_at' => now()->addMinutes(20)->toIso8601String()]),
        JUMP_PREVIEW_API.'/relay' => $frames ?? Http::response(liveJumpSnapshot()),
        JUMP_PREVIEW_API.'/live' => $live,
        JUMP_PREVIEW_API.'/action' => $writes ?? Http::response(['saved' => true]),
        JUMP_PREVIEW_API.'/feedback' => Http::response(['saved' => true]),
        '*' => Http::response('', 404),
    ]);

    return scanJumpPreview(str_repeat('t', 64), $platform);
}

function jumpNavigationBar(string $title, bool $back = true, array $actions = []): array
{
    return [
        'type' => 'row',
        'top_bar' => compact('title', 'back', 'actions') + ['display_mode' => 'inline', 'subtitle' => ''],
        'children' => [['type' => 'text', 'attrs' => ['text' => 'Legacy fallback']]],
    ];
}

it('refreshes clock text in cached previews at local midnight without another live read', function (bool $live) {
    $snapshot = $live ? liveJumpSnapshot() : jumpPreviewSnapshot();
    $frame = liveJumpScreen('{today} is user text');
    $screen = $live ? $frame['screen'] : $snapshot['screens'][0];
    $bar = jumpNavigationBar('', false);
    $bar['top_bar']['title_parts'] = [['clock' => 'date:long'], ' ', ['clock' => 'greeting']];
    $bar['top_bar']['subtitle_parts'] = ['At ', ['clock' => 'time']];
    array_unshift($screen['nodes'], $bar);
    $screen['nodes'][] = ['type' => 'text', 'attrs' => [
        'text' => '', 'text_parts' => [['clock' => 'date:short'], ' · ', ['clock' => 'time:24']],
    ]];
    if ($live) {
        $frame['screen'] = $screen;
    } else {
        $snapshot['screens'][0] = $screen;
    }

    Device::shouldReceive('getTimezone')->andReturn('America/New_York');
    $frames = Http::sequence()->push($snapshot)->push('', 304)->push('', 304);
    $preview = liveJumpPreview($live ? Http::response($frame) : null, frames: $frames);
    $this->travelTo('2026-12-18 04:59:00 UTC');
    $preview->firePoll('refreshPreview')->assertNavTitle('Thursday, December 17 Good evening')->assertSee('Dec 17 · 23:59');
    expect($preview->tree()['props']['subtitle'])->toBe('At 11:59 PM');
    $this->travelTo('2026-12-18 05:00:00 UTC');
    $preview->firePoll('refreshPreview')->assertNavTitle('Friday, December 18 Good morning')->assertSee('Dec 18 · 00:00');
    expect($preview->tree()['props']['subtitle'])->toBe('At 12:00 AM');
    if ($live) {
        $preview->assertSee('{today} is user text');
    }
    expect(liveJumpRequests('live'))->toHaveCount($live ? 1 : 0);
})->with(['sample' => false, 'live' => true]);

it('hoists a detail title and sends system Back to the preview history', function (string $platform) {
    $snapshot = jumpPreviewSnapshot('Contact Info');
    $snapshot['screens'][1]['nodes'] = [
        jumpNavigationBar('Contact info'),
        ['type' => 'text', 'attrs' => ['text' => 'Available']],
    ];
    $preview = liveJumpPreview(null, frames: Http::response($snapshot), platform: $platform)
        ->tap('View event')
        ->assertElement('native_root_stack')
        ->assertSee('Available')->assertDontSee('Done')->assertDontSee('Comment')
        ->assertDontSee('Legacy fallback')->assertDontSee('Back')->assertDontSee('Contact Info');

    expect($preview->tree()['props'])->toMatchArray(['title' => 'Contact info', 'display_mode' => 'inline', 'back' => true])
        ->and($preview->tree()['props']['hide_nav_bar'] ?? false)->toBeFalse();
    $preview->emitNative(ShakeDetected::class)->assertSee('Done')->assertSee('Comment')->assertDontSee('Back')
        ->assertNavTitle('Contact info')->tap('Hide')->assertDontSee('Done')->assertSee('Available')
        ->emitNative(ShakeDetected::class)->emitNative(ShakeDetected::class)->assertDontSee('Comment')
        ->pressBack()->assertSee('Upcoming events')->assertMissingElement('native_root_stack')
        ->tap('View event')->emitNative(ShakeDetected::class)->tap('Done')->assertMissingElement('native_root_stack')->assertSee('Return to Jump');
})->with(['ios', 'android']);

it('keeps the native title and tabs in their system slots when preview tools toggle', function () {
    $snapshot = jumpPreviewSnapshot();
    $snapshot['ios'] = ['tab_bar' => 'glass'];
    $snapshot['screens'][0]['tabs'] = [
        ['url' => '/s1', 'label' => 'Feed', 'icon' => 'home'],
        ['url' => '/s2', 'label' => 'Events', 'icon' => 'star'],
    ];
    array_unshift($snapshot['screens'][0]['nodes'], jumpNavigationBar('Today'));
    $preview = liveJumpPreview(null, frames: Http::response($snapshot), platform: 'ios');
    $preview->assertElement('native_root_tabs')->assertNavTitle('Today')
        ->assertDontSee('Legacy fallback')->assertDontSee('Done')->assertTabActive('Feed')
        ->emitNative(ShakeDetected::class)->assertSee('Comment')->assertNavTitle('Today')
        ->pressBack()->assertDontSee('Done')->assertNoNavigation()->assertTabActive('Feed');
    expect($preview->tree()['props']['back'] ?? false)->toBeFalse();
});

it('uses the live title and routes a native bar action only to the preview graph', function () {
    $frame = liveJumpScreen('Current events');
    array_unshift($frame['screen']['nodes'], jumpNavigationBar('People', false, [
        ['label' => 'Details', 'icon' => 'info', 'ios' => 'info.circle', 'to' => '/s2', '_press' => 'leavePreview'],
    ]));
    $detail = liveJumpScreen('Details loaded', 1);
    array_unshift($detail['screen']['nodes'], jumpNavigationBar('Online'));
    $preview = liveJumpPreview(Http::sequence()->push($frame)->push($detail)->push($frame), platform: 'ios');
    $preview->assertNavAction('sn-action-0')->assertDontSee('Legacy fallback');
    expect($preview->tree()['props']['title'])->toBe('People');
    $preview->tap('sn-action-0')->assertMissingElement('activity_indicator')->assertSee('Details loaded');
    expect($preview->tree()['props']['title'])->toBe('Online');
    $preview->pressBack()->assertSee('Current events');
    expect(liveJumpRequests('action'))->toBeEmpty();
});

it('renders enhanced title actions and filters only the active screen’s searchable rows', function (string $platform) {
    $snapshot = jumpPreviewSnapshot();
    $bar = jumpNavigationBar('Events', false);
    $bar['top_bar']['options'] = [
        'automatic' => true, 'scroll-behavior' => 'enterAlways', 'background-color' => '#009988', 'text-color' => '#ffffff',
        'search-placeholder' => 'Find an event', 'search-debounce-ms' => 0,
        'actions' => [
            ['label' => 'Details', 'to' => '/s2', 'show-label' => true],
            ['label' => 'Options', 'icon' => 'more_horiz', 'items' => [
                ['label' => 'See event', 'to' => '/s2'], ['divider' => true], ['label' => 'Remove', 'disabled' => true, 'destructive' => true],
            ]],
        ],
    ];
    array_unshift($snapshot['screens'][0]['nodes'], $bar);
    foreach (['Morning swim', 'Saturday hike'] as $text) {
        $snapshot['screens'][0]['nodes'][] = ['type' => 'text', 'search_row' => true, 'attrs' => compact('text')];
    }
    $revision = (new SuperNativeControls($snapshot['screens'][0]))->revision;
    $preview = liveJumpPreview(null, frames: Http::response($snapshot), platform: $platform);
    $preview->assertNavTitle('Events')->assertNavAction('sn-action-0')->assertNavAction('sn-action-1')
        ->assertElement('top_bar_action', fn ($node) => ($node['props']['divider'] ?? false) && empty($node['on_press']))
        ->assertElement('top_bar_action', fn ($node) => ($node['props']['label'] ?? '') === 'Remove' && $node['props']['destructive'])
        ->call('searchPreview', 'stale', 'swim')->assertSee('Saturday hike')
        ->call('searchPreview', $revision, 'Swim')->assertSee('Morning swim')->assertDontSee('Saturday hike')->assertSee('Upcoming events')
        ->call('searchPreview', $revision, '')->assertSee('Saturday hike')
        ->tap('sn-action-0')->assertSee('Return to list');
})->with(['ios', 'android']);

it('rejects unsafe toolbar data before replacing the preview', function (array $changes) {
    $snapshot = jumpPreviewSnapshot();
    $row = jumpNavigationBar('Detail');
    $row['top_bar'] = array_replace($row['top_bar'], $changes);
    array_unshift($snapshot['screens'][1]['nodes'], $row);
    SuperNativeRenderer::validate($snapshot);
})->with([
    'callback injection' => [['actions' => [['label' => 'Edit', 'to' => "back');leavePreview('"]]]],
    'unknown route' => [['actions' => [['label' => 'Edit', 'to' => '/s99']]]],
    'unapproved live action' => [['actions' => [['label' => 'Edit', 'to' => 'action:99']]]],
    'oversize' => [['title' => str_repeat('a', 2001)]],
    'unsupported mode' => [['display_mode' => 'custom']],
    'invalid back' => [['back' => 'true']],
    'untrusted logo' => [['options' => ['logo' => 'https://example.org/test.png']]],
    'project file traversal' => [['options' => ['project_logo' => '../secrets']]],
    'menu callback injection' => [['options' => ['actions' => [['label' => 'Menu', 'items' => [['label' => 'Exit', 'to' => "back');leavePreview('"]]]]]]],
    'nested menu' => [['options' => ['actions' => [['label' => 'More', 'items' => [['label' => 'Menu', 'items' => [['label' => 'X', 'to' => 'back']]]]]]]]],
])->throws(InvalidArgumentException::class);

function liveJumpRequests(string $endpoint = 'action'): array
{
    return Http::recorded(fn (Request $request) => $request->url() === JUMP_PREVIEW_API.'/'.$endpoint)
        ->map(fn (array $pair) => $pair[0])->values()->all();
}

beforeEach(function () {
    Http::preventStrayRequests();
    AsyncTask::fake();
});

afterEach(fn () => AsyncTask::clearFake());

test('the iOS tab style changes on a poll without leaving the current preview screen', function (bool $live) {
    $tabs = [
        ['url' => '/s1', 'label' => 'Events', 'icon' => 'home', 'ios' => 'house.fill'],
        ['url' => '/s2', 'label' => 'Details', 'icon' => 'star', 'ios' => 'star.fill'],
    ];
    $solid = $live ? liveJumpSnapshot() : jumpPreviewSnapshot();
    $solid['ios'] = ['tab_bar' => 'solid'];
    $solid['screens'][0]['tabs'] = $solid['screens'][1]['tabs'] = $tabs;
    $glass = [...$solid, 'ios' => ['tab_bar' => 'glass']];
    $frames = Http::sequence()->push($solid)->push($glass)->push($solid);
    $first = liveJumpScreen('Live events');
    $second = liveJumpScreen('Live detail', 1);
    $first['screen']['tabs'] = $second['screen']['tabs'] = $tabs;
    $detail = $live ? 'Live detail' : 'Morning swim';
    $preview = liveJumpPreview(Http::sequence()->push($first)->push($second)->push($second)
        ->push($first)->push($second)->push($second), frames: $frames, platform: 'ios');

    $preview->assertMissingElement('native_root_tabs')->tap('Details');
    $preview->assertMissingElement('activity_indicator');
    $preview->assertSee($detail)
        ->firePoll('refreshPreview')->assertSee($detail)
        ->assertElement('native_root_tabs')->assertTabActive('Details')
        ->assertHasTab('Events');
    expect($preview->tree()['props'])->toMatchArray(['current_uri' => '/supernative', 'tab_highlight' => 'sn-s2']);
    $preview->tap('sn-s1');
    $preview->assertMissingElement('activity_indicator');
    $preview->assertTabActive('Events')->assertSee($live ? 'Live events' : 'Upcoming events')->tap('sn-s2');
    $preview->assertMissingElement('activity_indicator');
    $preview->assertTabActive('Details')->assertSee($detail)
        ->firePoll('refreshPreview')->assertSee($detail)->assertMissingElement('native_root_tabs')
        ->assertSee('Events')->assertSee('Details');
    expect(array_column($preview->tree()['children'], 'ref'))->toContain('sn-solid-tabs');
    expect(liveJumpRequests('claim'))->toHaveCount(1);
    expect(liveJumpRequests('action'))->toBeEmpty();
})->with([false, true]);

test('android and older snapshots keep local tab controls and single destinations stay barless', function (string $platform, ?string $style, int $count) {
    $snapshot = jumpPreviewSnapshot();
    if ($style !== null) {
        $snapshot['ios']['tab_bar'] = $style;
    }
    $snapshot['screens'][0]['tabs'] = array_slice([
        ['url' => '/s1', 'label' => 'Events'],
        ['url' => '/s2', 'label' => 'Details'],
    ], 0, $count);
    $preview = liveJumpPreview(Http::response([], 404), frames: Http::response($snapshot), platform: $platform)
        ->assertSee('Upcoming events')->assertMissingElement('native_root_tabs');
    if ($count === 2) {
        $preview->tap('Details')->assertSee('Morning swim');
    } else {
        $preview->assertDontSee('Events');
    }
})->with([
    ['android', 'glass', 2],
    ['ios', null, 2],
    ['ios', 'other', 2],
    ['ios', 'glass', 1],
    ['ios', 'glass', 0],
]);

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

test('a preview can load, end and return to Jump without retaining project content or retrying', function () {
    Http::fake([
        JUMP_PREVIEW_API.'/claim' => Http::response(['token' => str_repeat('b', 64), 'expires_at' => now()->addMinutes(10)->toIso8601String()]),
        JUMP_PREVIEW_API.'/relay' => Http::sequence()->push(['updating' => true], 202)->push(jumpPreviewSnapshot())->pushStatus(410),
        '*' => Http::response('', 404),
    ]);

    scanJumpPreview(str_repeat('a', 64))
        ->assertSee('SuperNative is updating the preview…')->assertDontSee('ended.')->assertDontSee('Scan QR code')
        ->firePoll('refreshPreview')->assertSee('Upcoming events')->assertDontSee('Return to Jump')
        ->firePoll('refreshPreview')
        ->assertElement('column', fn (array $node) => ($node['props']['ref'] ?? null) === 'jump-preview-status')
        ->assertSkiaCanvas('supernative-mark')
        ->assertSkiaCanvas('jump-hero', fn (array $props) => $props['animated'] === true)
        ->assertSee('Preview')->assertSee('ended.')->assertSee('Show a new QR code in SuperNative, then scan it here to reconnect.')
        ->assertDontSee('Upcoming events')->assertDontSee('How it works')->assertSee('Scan QR code')
        ->firePoll('refreshPreview')->tap('Return to Jump')->assertWentBack()
        ->goBack()->assertSee('Scan QR code')->assertSee('Nearby servers')->assertNativeNotCalled('Scanner.Scan');

    expect(liveJumpRequests('relay'))->toHaveCount(3);
});

function scanFromPreviewStatus(TestableComponent $screen): string
{
    $screen->tap('Scan QR code')->assertNoNavigation();
    $scans = $screen->bridge()->callsTo('Scanner.Scan');

    return $scans[array_key_last($scans)]['params']['id'];
}

test('the ended preview scanner also accepts account based chat links', function () {
    $screen = Native::visit('/supernative');
    $id = scanFromPreviewStatus($screen);
    $path = '/jump/preview/12345678-1234-4123-abcd-123456789012';
    $screen->emitNative(CodeScanned::class, ['data' => 'https://app.supernative.app'.$path, 'format' => 'qr', 'id' => $id])
        ->assertReplacedWith($path)->assertNativeNotCalled('JumpClient.Connect');
    expect(app()->bound('jump.pending-supernative'))->toBeFalse();
});

test('rescanning replaces the expired screen and claims a fresh ticket exactly once', function (?string $platform) {
    $grant = fn (string $letter) => ['token' => str_repeat($letter, 64), 'expires_at' => now()->addMinutes(10)->toIso8601String()];
    Http::fake([
        JUMP_PREVIEW_API.'/claim' => Http::sequence()->push($grant('b'))->push($grant('d')),
        JUMP_PREVIEW_API.'/relay' => Http::sequence()->push(jumpPreviewSnapshot())->pushStatus(410)->push(jumpPreviewSnapshot('Fresh frame')),
        '*' => Http::response('', 404),
    ]);
    $ticket = str_repeat('c', 64);
    $qr = ['data' => 'jump://supernative?ticket='.$ticket, 'format' => 'qr'];
    $screen = scanJumpPreview(str_repeat('a', 64), $platform)->tap('View event')
        ->assertDontSee('Scan QR code')->call('scan')->assertNativeNotCalled('Scanner.Scan')
        ->firePoll('refreshPreview')->assertSee('ended.')->assertDontSee('Morning swim');
    $id = scanFromPreviewStatus($screen);
    $screen->emitNative(CodeScanned::class, $qr + ['id' => $id])->assertReplacedWith('/supernative');
    expect(json_encode($screen->navigationIntent()))->not->toContain($ticket);
    $fresh = $screen->follow()->assertSee('Upcoming events')->assertDontSee('ended.')
        ->emitNative(CodeScanned::class, $qr + ['id' => $id])->assertNoNavigation()
        ->tap('View event')->assertSee('Fresh frame');
    expect(json_encode($fresh->tree()))->not->toContain($ticket)
        ->and(app()->bound('jump.pending-supernative'))->toBeFalse()
        ->and(jumpPreviewRequests())->toBe([
            ['POST', JUMP_PREVIEW_API.'/claim', ['Bearer '.str_repeat('a', 64)], []],
            ['GET', JUMP_PREVIEW_API.'/relay', ['Bearer '.str_repeat('b', 64)], []],
            ['GET', JUMP_PREVIEW_API.'/relay', ['Bearer '.str_repeat('b', 64)], []],
            ['POST', JUMP_PREVIEW_API.'/claim', ['Bearer '.$ticket], []],
            ['GET', JUMP_PREVIEW_API.'/relay', ['Bearer '.str_repeat('d', 64)], []],
        ]);
    if ($platform === null) {
        $fresh->call('leavePreview')->assertWentBack()->goBack()->assertSee('Nearby servers')
            ->emitNative(CodeScanned::class, $qr + ['id' => $id])->assertNoNavigation();
    }
})->with(['ios', 'android', 'navigation stack' => [null]]);

test('cancelled, superseded, and invalid codes stay on the status screen with a working retry', function () {
    Http::fake([JUMP_PREVIEW_API.'/claim' => Http::response([], 410), '*' => Http::response('', 404)]);
    $screen = scanJumpPreview(str_repeat('a', 64));
    $qr = ['data' => 'jump://supernative?ticket='.str_repeat('b', 64), 'format' => 'qr'];
    $first = scanFromPreviewStatus($screen);
    $screen->emitNative(ScannerCancelled::class, ['id' => $first, 'cancelled' => true])
        ->emitNative(CodeScanned::class, $qr + ['id' => $first])->assertNoNavigation()->assertSee('Return to Jump');
    $second = scanFromPreviewStatus($screen);
    $third = scanFromPreviewStatus($screen);
    $screen->emitNative(CodeScanned::class, $qr + ['id' => $second])->assertNoNavigation()
        ->emitNative(CodeScanned::class, ['data' => $qr['data'].'&host=example.invalid&port=3000', 'id' => $third])
        ->assertNoNavigation()->assertNativeNotCalled('JumpClient.Connect')->assertDontSee($qr['data'])
        ->assertSee('That code didn’t work. Scan a new SuperNative or local Jump QR code.');
    $fourth = scanFromPreviewStatus($screen);
    $screen->emitNative(ScannerCancelled::class, ['id' => $fourth, 'reason' => 'permission_denied'])
        ->assertSee('Allow camera access in Settings, then scan a new QR code.')
        ->assertSee('Scan QR code')->tap('Return to Jump')->assertWentBack();
    expect(jumpPreviewRequests())->toHaveCount(1);
});

test('rescanning a local Jump code uses the launcher’s existing exit coaching', function (string $code) {
    Http::fake([JUMP_PREVIEW_API.'/claim' => Http::response([], 410), '*' => Http::response('', 404)]);
    $screen = scanJumpPreview(str_repeat('a', 64));
    $id = scanFromPreviewStatus($screen);
    $screen->emitNative(CodeScanned::class, ['data' => $code, 'format' => 'qr', 'id' => $id])
        ->assertWentBack()->goBack()->assertSet('showExitHint', true)->assertNativeNotCalled('JumpClient.Connect')
        ->tap('Got it — Jump in')->assertElement('activity_indicator')->wait()->assertNativeCalled('JumpClient.Connect', fn ($params) => $params['host'] === '10.0.0.11' && $params['port'] === '3000');
    expect(app()->bound('jump.pending-local'))->toBeFalse()->and(jumpPreviewRequests())->toHaveCount(1);
})->with(['jump://connect?host=10.0.0.11&port=3000', '{"host":"10.0.0.11","port":3000}']);

test('a rejected one-time scan cannot fetch screens or be replayed by reopening the route', function (string $platform) {
    $ticket = bin2hex(random_bytes(32));
    Http::fake([JUMP_PREVIEW_API.'/claim' => Http::response([], 410), '*' => Http::response('', 404)]);

    scanJumpPreview($ticket, $platform)->assertDontSee($ticket)->assertSkiaCanvas('jump-hero')
        ->assertSee('This code has expired or was already scanned. Show a new QR code in SuperNative.')
        ->assertDontSee('ended.')->call('refreshPreview');
    Native::visit('/supernative')->assertDontSee($ticket);
    expect(jumpPreviewRequests())->toBe([
        ['POST', JUMP_PREVIEW_API.'/claim', ['Bearer '.$ticket], []],
    ]);
})->with(['ios', 'android']);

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

test('the comment sheet keeps its screen identity across refreshes and sends text only by default', function () {
    JumpClient::shouldReceive('capturePreview')->once()->andReturn('private-screen');
    $preview = feedbackPreview(Http::response(['saved' => true], 201),
        Http::sequence()->push(jumpPreviewSnapshot())->push(jumpPreviewSnapshot('Evening swim')));

    $preview->assertElement('pressable', fn ($node) => ($node['props']['ref'] ?? null) === 'supernative-capture-preview')
        ->tap('Comment')
        ->assertElement('bottom_sheet', fn ($node) => $node['props']['visible'] && $node['children'][0]['type'] === 'scroll_view')
        ->assertElement('bare_text_input', fn ($node) => $node['props']['multiline'] && $node['props']['autofocus'] && $node['props']['max_length'] === 1000)
        ->assertSet('includeScreenshot', false)
        ->input('comment', '  Make the title easier to read.  ')
        ->firePoll('refreshPreview')->assertSee('Evening swim')->assertSee('Morning swim')
        ->call('go', 'back')->assertDontSee('Upcoming events');
    expect(json_encode($preview->tree()))->not->toContain('private-screen', str_repeat('f', 64));
    expect(feedbackRequests())->toBeEmpty();
    $preview->tap('Send to AI')->assertSee('Comment sent')->assertSet('comment', '')
        ->call('sendComment')->assertDontSee('Morning swim');

    $requests = feedbackRequests();
    expect($requests)->toHaveCount(1);
    $request = $requests[0];
    $fields = array_column($request->data(), 'contents', 'name');
    expect($request->method())->toBe('POST')
        ->and($request->header('Authorization'))->toBe(['Bearer '.str_repeat('f', 64)])
        ->and($request->isMultipart())->toBeTrue()
        ->and($fields['screen'])->toBe('/s2')
        ->and($fields['comment'])->toBe('Make the title easier to read.')
        ->and($fields['intent'])->toBe('edit')
        ->and($fields['request_id'])->toMatch('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/')
        ->and($request->hasFile('screenshot'))->toBeFalse()
        ->and($request->body())->not->toContain('private-screen');
});

test('screenshot opt-in is per comment and a retry reuses the original upload and id', function () {
    $jpeg = "\xff\xd8\xff".random_bytes(64)."\xff\xd9";
    JumpClient::shouldReceive('capturePreview')->twice()->andReturn($jpeg);
    $preview = feedbackPreview(Http::sequence()->pushStatus(503)->push(['saved' => true])->push(['saved' => true], 201));
    $preview->tap('Comment')->input('comment', 'Align these dates')->toggle('includeScreenshot', true)
        ->tap('Send to AI with screenshot')->assertSee('Couldn’t confirm delivery. Try sending again.')
        ->assertSet('comment', 'Align these dates')->assertSet('includeScreenshot', true);
    expect(json_encode($preview->tree(), JSON_THROW_ON_ERROR))->not->toContain(base64_encode($jpeg));
    $preview->tap('Send to AI with screenshot')->assertSee('Comment sent')
        ->tap('Comment')->assertSet('includeScreenshot', false)->input('comment', 'Next suggestion')
        ->tap('Send to AI');
    [$first, $retry, $another] = feedbackRequests();
    $id = static fn (Request $request) => array_column($request->data(), 'contents', 'name')['request_id'];
    expect($first->hasFile('screenshot', $jpeg, 'preview.jpg'))->toBeTrue()
        ->and($first->body())->toContain('Content-Type: image/jpeg')
        ->and($retry->hasFile('screenshot', $jpeg, 'preview.jpg'))->toBeTrue()
        ->and($another->hasFile('screenshot'))->toBeFalse()
        ->and($id($first))->toBe($id($retry))->not->toBe($id($another));
});

test('invalid input and dismissals never submit and missing camera support still allows comments', function () {
    Native::fakeBridge()->withoutCapability('JumpClient.CapturePreview');
    $preview = feedbackPreview(Http::response(['saved' => true]));
    $preview->tap('Comment')->assertMissingElement('toggle')
        ->input('comment', '  ')->tap('Send to AI')->assertSee('Enter a comment of 1–1,000 characters.')
        ->input('comment', str_repeat('a', 1001))->tap('Send to AI')->dismissSheet('closeComment')
        ->assertSet('comment', '')->tap('Comment')->input('comment', 'Draft')->tap('Cancel');
    expect(feedbackRequests())->toBeEmpty();
    $preview->tap('Comment')->assertSet('comment', '')->input('comment', 'Good')->tap('Send to AI')->assertSee('Comment sent');
    expect(feedbackRequests())->toHaveCount(1);
});

test('a removed screen never retargets a draft to the new home', function () {
    $next = jumpPreviewSnapshot();
    $next['screens'] = [['path' => '/s1', 'name' => 'Home', 'nodes' => []]];
    feedbackPreview(Http::response(['saved' => true]), Http::sequence()->push(jumpPreviewSnapshot())->push($next))
        ->tap('Comment')->input('comment', 'Fix the photo')->firePoll('refreshPreview')
        ->assertSee('This screen is no longer available. Copy your comment before closing.')
        ->assertSet('comment', 'Fix the photo')->assertDontSee('Send to AI')->call('sendComment');
    expect(feedbackRequests())->toBeEmpty();
});

test('feedback errors preserve input and the user can retry after correcting it', function () {
    $next = jumpPreviewSnapshot();
    $next['screens'] = [['path' => '/s1', 'name' => 'Home', 'nodes' => []]];
    feedbackPreview(Http::sequence()->pushStatus(422)->pushStatus(429)->pushStatus(409),
        Http::sequence()->push(jumpPreviewSnapshot())->push($next))
        ->tap('Comment')->input('comment', 'Try this')->tap('Send to AI')
        ->assertSee('Check your comment and attachment, then try again.')->assertSet('comment', 'Try this')
        ->input('comment', 'Updated')->tap('Send to AI')->assertSee('Too many comments. Wait a minute and try again.')
        ->tap('Send to AI')->assertSee('This screen is no longer available. Copy your comment before closing.')
        ->assertDontSee('Send to AI')->call('sendComment');
    $ids = array_map(fn ($req) => array_column($req->data(), 'contents', 'name')['request_id'], feedbackRequests());
    expect($ids)->toHaveCount(3)->and($ids[1])->toBe($ids[2])->not->toBe($ids[0]);
});

test('the edit notice covers the last good screen without needing a shake, then clears on refresh', function (string $platform) {
    $frames = Http::sequence()->push(jumpPreviewSnapshot())
        ->push(['updating' => true], 202)->push(['updating' => true], 202)
        ->push(jumpPreviewSnapshot('Evening swim'));
    liveJumpPreview(null, frames: $frames, platform: $platform)
        ->tap('View event')->assertDontSee('Keep browsing')
        ->firePoll('refreshPreview')->assertSee('Morning swim')->assertDontSee('Done')
        ->assertSee('Editing Morning swim')->assertSee('Your preview will refresh automatically.')
        ->assertElement('pressable', fn ($node) => ($node['props']['ref'] ?? null) === 'supernative-edit-progress'
            && str_contains($node['props']['a11y_label'] ?? '', 'Editing Morning swim'))
        ->assertElement('activity_indicator')
        ->firePoll('refreshPreview')->assertSee('Keep browsing')
        ->firePoll('refreshPreview')->assertSee('Evening swim')->assertDontSee('Keep browsing')
        ->tap('Return to list')->assertSee('Upcoming events');
})->with(['ios', 'android']);

test('the editing card is centered in the preview shell above the scroll view', function (string $platform) {
    $snapshot = jumpPreviewSnapshot();
    $snapshot['ios'] = ['tab_bar' => 'glass'];
    $snapshot['screens'][0]['name'] = 'Matches';
    $snapshot['screens'][0]['tabs'] = [
        ['url' => '/s1', 'label' => 'Matches', 'icon' => 'home'],
        ['url' => '/s2', 'label' => 'Events', 'icon' => 'star'],
    ];
    $snapshot['screens'][0]['nodes'] = [[
        'type' => 'scroll_view', 'attrs' => ['class' => 'w-full h-full'],
        'children' => array_fill(0, 80, ['type' => 'text', 'attrs' => ['text' => 'Message']]),
    ]];
    $frames = Http::sequence()->push($snapshot)->push(['updating' => true], 202);
    $preview = liveJumpPreview(null, frames: $frames, platform: $platform)
        ->firePoll('refreshPreview')->assertSee('Editing Matches');

    $root = $preview->tree();
    expect($root['type'])->toBe($platform === 'ios' ? 'native_root_tabs' : 'column');
    $shell = $platform === 'ios' ? collect($root['children'])->firstWhere('type', 'column') : $root;
    $overlay = collect($shell['children'])->sole('ref', 'supernative-edit-progress');
    expect($overlay['layout'])->toMatchArray([
        'position_type' => 1, 'position' => [0, 0, 0, 0],
        'align_items' => 1, 'justify_content' => 1,
    ]);
    // A fill-width child sticks to its leading edge when max-width clamps it.
    $card = $overlay['children'][0];
    expect($card['layout'])->toMatchArray(['max_width' => 316])
        ->not->toHaveKey('width')->not->toHaveKey('height');
    $preview->tap('Keep browsing')->assertDontSee('Editing Matches')->assertSee('Message');
})->with(['ios', 'android']);

test('hiding edit progress survives repeated polls without enabling stale live writes', function (string $platform) {
    $frames = Http::sequence()->push(liveJumpSnapshot())
        ->push(['updating' => true], 202)->push(['updating' => true], 202)
        ->push('', 304)->push(['updating' => true], 202)->pushStatus(410);
    liveJumpPreview(Http::response(liveJumpScreen()), frames: $frames, platform: $platform)
        ->firePoll('refreshPreview')->assertSee('Editing Upcoming events')
        ->tap('Keep browsing')->assertDontSee('Editing Upcoming events')
        ->firePoll('refreshPreview')->assertDontSee('Keep browsing')
        ->tap('Update event')->assertDontSee('Change event')->assertSee('Current events')
        ->firePoll('refreshPreview')->assertDontSee('Keep browsing')
        ->firePoll('refreshPreview')->assertSee('Editing Upcoming events')
        ->firePoll('refreshPreview')->assertSee('Return to Jump')->assertDontSee('Keep browsing');
    expect(liveJumpRequests())->toBeEmpty();
})->with(['ios', 'android']);

test('an interrupted edit distinguishes reconnection and clears on an unchanged screen', function () {
    $frames = Http::sequence()->push(jumpPreviewSnapshot(), 200, ['ETag' => '"'.hash('sha256', 'stable').'"'])
        ->push(['updating' => true], 202)->pushFailedConnection()
        ->push(['updating' => true], 202)->push('', 304);
    liveJumpPreview(null, frames: $frames)->firePoll('refreshPreview')->assertSee('Editing Upcoming events')
        ->firePoll('refreshPreview')->assertSee('Reconnecting…')->assertDontSee('Editing Upcoming events')
        ->firePoll('refreshPreview')->assertSee('Editing Upcoming events')->assertDontSee('Reconnecting…')
        ->firePoll('refreshPreview')->assertDontSee('Keep browsing')->assertSee('Upcoming events');
});

test('an edit keeps the visible screen and history until the ready replacement arrives', function () {
    $initial = '"'.hash('sha256', 'before').'"';
    $preview = feedbackPreview(Http::response(['id' => 12]), Http::sequence()
        ->push(jumpPreviewSnapshot(), 200, ['ETag' => $initial])
        ->push(['updating' => true], 202, ['ETag' => '"'.hash('sha256', 'transient').'"'])
        ->push(['updating' => true], 202)
        ->push(jumpPreviewSnapshot('Updated event'), 200, ['ETag' => '"'.hash('sha256', 'after').'"'])
        ->push('', 304));
    $view = fn () => $preview->instance()->render()->getData();
    $preview->firePoll('refreshPreview')->assertSee('Updating…')->assertSee('Morning swim')->assertDontSee('Upcoming events')
        ->call('openComment')->assertMissingElement('bare_text_input');
    expect($view())->toMatchArray(['screenName' => 'Morning swim', 'updating' => true, 'path' => '/s2']);
    $preview->firePoll('refreshPreview')->assertSee('Morning swim')
        ->firePoll('refreshPreview')->assertSee('Updated event')->assertDontSee('Upcoming events')->assertDontSee('Updating…');
    expect($view())->toMatchArray(['screenName' => 'Updated event', 'updating' => false, 'path' => '/s2']);
    $preview->tap('Back')->firePoll('refreshPreview')->assertSee('Upcoming events');
    $polls = liveJumpRequests('relay');
    expect(array_map(fn ($read) => $read->header('X-Jump-Screen'), $polls))
        ->toBe([[], ['/s2'], ['/s2'], ['/s2'], ['/s1']])
        ->and(array_map(fn ($read) => $read->header('If-None-Match'), array_slice($polls, 1, 3)))
        ->toBe([[$initial], [$initial], [$initial]]);
});

test('a comment racing an edit waits for recovery, preserving the original target and attachment', function () {
    JumpClient::shouldReceive('capturePreview')->once()->andReturn('private-jpeg');
    $preview = feedbackPreview(Http::sequence()->pushStatus(409)->push(['id' => 1], 201),
        Http::sequence()->push(jumpPreviewSnapshot(), 200, ['ETag' => '"'.hash('sha256', 'stable').'"'])
            ->push(['updating' => true], 202)->push('', 304));
    $view = fn () => $preview->instance()->render()->getData();
    $preview->tap('Comment')->input('comment', 'Keep the link')->toggle('includeScreenshot', true)
        ->tap('Send to AI with screenshot')->assertDontSee('This screen is no longer available.')->assertDontSee('Send to AI with screenshot')
        ->assertSet('comment', 'Keep the link')->assertSet('includeScreenshot', true)
        ->call('go', 'back')->call('sendComment');
    expect(feedbackRequests())->toHaveCount(1)
        ->and($view())->toMatchArray(['path' => '/s2', 'updating' => true, 'hasScreenshot' => true, 'sendingComment' => false]);
    $preview->firePoll('refreshPreview')->assertSee('Morning swim')->assertDontSee('Updating…');
    expect($view()['updating'])->toBeFalse()->and(feedbackRequests())->toHaveCount(1);
    $preview->tap('Send to AI with screenshot')->assertSee('Comment sent')->call('sendComment')
        ->assertSet('includeScreenshot', false)->assertSet('comment', '');
    expect($view())->toMatchArray(['hasScreenshot' => false, 'sendingComment' => false, 'commentTarget' => null]);
    $payloads = array_map(fn ($request) => array_column($request->data(), 'contents', 'name'), feedbackRequests());
    expect($payloads)->toHaveCount(2)->and($payloads[1]['request_id'])->toBe($payloads[0]['request_id'])
        ->and($payloads[1]['screen'])->toBe('/s2');
});

test('the send button shows progress until the native upload finishes', function (bool $attach) {
    $bridge = Native::fakeBridge()->respondTo('AsyncTask.Dispatch', ['success' => true]);
    JumpClient::shouldReceive('capturePreview')->once()->andReturn("\xff\xd8private-jpeg\xff\xd9");
    $preview = feedbackPreview(Http::response(['edit' => true], 201));
    AsyncTask::clearFake();
    $label = $attach ? 'Send to AI with screenshot' : 'Send to AI';
    $busy = $attach ? 'Sending with screenshot…' : 'Sending comment…';
    $preview->tap('Comment')->input('comment', 'Move the title')->toggle('includeScreenshot', $attach)
        ->tap($label);
    $bridge->assertCalledTimes('AsyncTask.Dispatch', 1);
    $id = $bridge->callsTo('AsyncTask.Dispatch')[0]['params']['id'];
    $payload = AsyncTaskTransport::readPayload($id);
    $preview->assertSee($busy)->assertElement('activity_indicator')
        ->assertElement('bottom_sheet', fn ($node) => $node['props']['visible'] && ($node['props']['permanent'] ?? false))
        ->assertElement('bare_text_input', fn ($node) => $node['props']['disabled'] ?? false)
        ->assertElement('toggle', fn ($node) => $node['props']['disabled'] ?? false)
        ->assertDontSee($label)->assertDontSee('Cancel')
        ->call('sendComment')->call('closeComment')->firePoll('refreshPreview')
        ->assertSee($busy)->assertSet('comment', 'Move the title');
    $bridge->assertCalledTimes('AsyncTask.Dispatch', 1);
    expect(feedbackRequests())->toBeEmpty()
        ->and(json_encode($preview->tree(), JSON_THROW_ON_ERROR))->not->toContain('private-jpeg', str_repeat('f', 64))
        ->and(str_contains($payload, 'private-jpeg'))->toBe($attach);

    $result = AsyncTaskRunner::invoke(unserialize($payload));
    expect(feedbackRequests())->toHaveCount(1)
        ->and(feedbackRequests()[0]->hasFile('screenshot'))->toBe($attach);
    $preview->emitNative(AsyncTaskFinished::class, ['id' => $id, 'result' => $result])
        ->assertSee('Sent to AI')->assertMissingElement('activity_indicator')->assertSet('comment', '');
})->with([false, true]);

test('a failed background upload unlocks the button without dropping the draft or screenshot', function () {
    $bridge = Native::fakeBridge()->respondTo('AsyncTask.Dispatch', ['success' => true]);
    JumpClient::shouldReceive('capturePreview')->once()->andReturn('private-jpeg');
    $preview = feedbackPreview(Http::response(['edit' => true], 201));
    AsyncTask::clearFake();
    $preview->tap('Comment')->input('comment', 'Adjust spacing')->toggle('includeScreenshot', true)
        ->tap('Send to AI with screenshot');
    $params = $bridge->callsTo('AsyncTask.Dispatch')[0]['params'];
    $preview->emitNative(AsyncTaskFailed::class, $params['timeoutPayload'])
        ->assertMissingElement('activity_indicator')->assertSee('Couldn’t confirm delivery. Try sending again.')
        ->assertSee('Send to AI with screenshot')->assertSet('comment', 'Adjust spacing')
        ->assertSet('includeScreenshot', true)->assertSee('Cancel');

    AsyncTask::fake();
    $preview->tap('Send to AI with screenshot')->assertSee('Sent to AI');
    expect(feedbackRequests())->toHaveCount(1)->and(feedbackRequests()[0]->hasFile('screenshot'))->toBeTrue();
});

test('a comment only submits once while in flight and dismissing another draft drops its photo', function () {
    JumpClient::shouldReceive('capturePreview')->twice()->andReturn('private-jpeg');
    $sending = false;
    $preview = feedbackPreview(function () use (&$preview, &$sending) {
        if (! $sending) {
            $sending = $preview->instance()->render()->getData()['sendingComment'];
            if ($sending) {
                $preview->instance()->sendComment();
            }
        }

        return Http::response(['id' => 27, 'edit' => true], 201);
    });
    $preview->tap('Comment')->input('comment', 'Adjust the text')->toggle('includeScreenshot', true)
        ->tap('Send to AI with screenshot')->assertSee('Sent to AI')->tap('Comment')
        ->toggle('includeScreenshot', true)->dismissSheet('closeComment')->assertSet('includeScreenshot', false);
    expect($sending)->toBeTrue()->and(feedbackRequests())->toHaveCount(1)
        ->and($preview->instance()->render()->getData())->toMatchArray(['sendingComment' => false, 'hasScreenshot' => false]);
});

test('revocation during an edit clears the retained preview and attachment and stops polling', function (int $status) {
    JumpClient::shouldReceive('capturePreview')->once()->andReturn('private-jpeg');
    $preview = feedbackPreview(Http::response(['id' => 27]),
        Http::sequence()->push(jumpPreviewSnapshot())->push(['updating' => true], 202)->pushStatus($status))
        ->tap('Comment')->input('comment', 'Draft')->toggle('includeScreenshot', true)
        ->firePoll('refreshPreview')->assertSee('Morning swim')->assertDontSee('Keep browsing')
        ->firePoll('refreshPreview')->assertSee('Return to Jump')->assertDontSee('Morning swim')
        ->assertSet('comment', '')->assertSet('includeScreenshot', false)->call('sendComment')->firePoll('refreshPreview');
    expect(feedbackRequests())->toBeEmpty()->and(liveJumpRequests('relay'))->toHaveCount(3)
        ->and($preview->instance()->render()->getData())->toMatchArray(['updating' => false, 'screenName' => '', 'hasScreenshot' => false]);
})->with([401, 403, 404, 410]);

test('live writes stay paused during a builder edit and are revalidated on recovery', function () {
    $frames = Http::sequence()->push(liveJumpSnapshot(), 200, ['ETag' => '"'.hash('sha256', 'before').'"'])
        ->push(['updating' => true], 202)->push('', 304);
    $changed = liveJumpScreen('New data');
    $changed['actions'][0]['revision'] = hash('sha256', 'replacement');
    $preview = liveJumpPreview(Http::sequence()->push(liveJumpScreen())->push($changed), null, $frames)
        ->tap('Update event')->input('live-field-0', 'Evening swim')->tap('Review changes')
        ->firePoll('refreshPreview')->assertSee('Current events')->assertDontSee('Keep browsing')->call('sendAction')->call('refreshLive');
    expect(liveJumpRequests('live'))->toHaveCount(1)->and(liveJumpRequests())->toBeEmpty();
    $preview->firePoll('refreshPreview')->assertSee('New data')->call('sendAction')
        ->assertSee('This action is no longer available. Close and refresh before continuing.');
    expect(liveJumpRequests('live'))->toHaveCount(2)->and(liveJumpRequests())->toBeEmpty();
});

test('revoked feedback access clears the preview and any pending comment', function (int $status) {
    feedbackPreview(Http::response([], $status))->tap('Comment')
        ->input('comment', 'Draft')->tap('Send to AI')->assertSet('comment', '')
        ->assertDontSee('Morning swim')->assertDontSee('Send to AI')->assertSee('Return to Jump')
        ->call('sendComment');
    expect(feedbackRequests())->toHaveCount(1);
})->with([401, 404, 410]);

test('a live grant loads only the active screen on navigation, manual refresh and newer designs', function () {
    $snapshot = liveJumpSnapshot();
    $frames = Http::sequence()
        ->push($snapshot, 200, ['ETag' => '"'.hash('sha256', 'one').'"'])
        ->push('', 304)
        ->push($snapshot, 200, ['ETag' => '"'.hash('sha256', 'two').'"']);
    liveJumpPreview(Http::sequence()
        ->push(liveJumpScreen())->push(liveJumpScreen('Details', 1))
        ->push(liveJumpScreen('Updated', 1))->push(liveJumpScreen('Refreshed', 1))
        ->push(liveJumpScreen('Back at home')), null, $frames)
        ->assertSee('Current events')->assertDontSee('Sample list')->assertDontSee('Done')->emitNative(ShakeDetected::class)->assertSee('Live')
        ->tap('View event')->assertMissingElement('activity_indicator')->assertSee('Details')->assertDontSee('Current events')
        ->firePoll('refreshPreview')->assertSee('Details')
        ->firePoll('refreshPreview')->assertSee('Updated')
        ->tap('Live')->assertSee('Alex (demo)')->assertSee('Remove event')
        ->tap('Refresh data')->assertElement('activity_indicator')->wait()->assertSee('Refreshed')
        ->tap('Return to list')->assertMissingElement('activity_indicator')->assertSee('Back at home');
    $reads = liveJumpRequests('live');
    expect(array_map(fn ($request) => $request->data(), $reads))
        ->toBe(array_map(fn ($path) => ['screen' => $path], ['/s1', '/s2', '/s2', '/s2', '/s1']));
    foreach ($reads as $read) {
        expect($read->method())->toBe('POST')->and($read->header('Authorization'))->toBe(['Bearer '.str_repeat('d', 64)]);
    }
    expect(liveJumpRequests())->toBeEmpty();
});

test('a live action opens a native form and sends only reviewed values after explicit confirmation', function () {
    $preview = liveJumpPreview(Http::sequence()->push(liveJumpScreen())->push(liveJumpScreen('Renamed')))
        ->tap('Update event')->assertSee('Change event')->assertSee('Review changes')
        ->call('sendAction')->tap('Review changes')->assertSee('Check the value for Name.')
        ->input('live-field-0', '  Evening swim  ')->toggle('live-field-1', true)
        ->select('live-field-2', 'Swim')->input('live-field-3', '2026-02-30')
        ->tap('Review changes')->assertSee('Check the value for Date.')
        ->input('live-field-3', '')->tap('Review changes')->assertSee('Evening swim')
        ->assertSee('Yes')->assertSee('Swim')->assertSee('This will change real data in the app.')
        ->call('go', '/s2')->call('openComment')->assertDontSee('Send to AI');
    expect(liveJumpRequests())->toBeEmpty();
    expect(json_encode($preview->tree(), JSON_THROW_ON_ERROR))->not->toContain(str_repeat('d', 64), hash('sha256', 'update'));
    $preview->tap('Send')->assertElement('activity_indicator')->wait()->emitNative(ShakeDetected::class)->assertSee('Saved')->assertSee('Renamed')->call('sendAction');
    $writes = liveJumpRequests();
    expect($writes)->toHaveCount(1);
    $body = json_decode($writes[0]->body(), true, flags: JSON_THROW_ON_ERROR);
    expect($writes[0]->method())->toBe('POST')
        ->and($writes[0]->header('Authorization'))->toBe(['Bearer '.str_repeat('d', 64)])
        ->and($body['request_id'])->toMatch('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D')
        ->and($body)->toBe([
            'screen' => '/s1', 'action_id' => 23, 'revision' => hash('sha256', 'update'),
            'values' => ['title' => 'Evening swim', 'published' => '1', 'type' => 'Swim'], 'request_id' => $body['request_id'],
        ]);
});

test('live actions use the selected keyboard while preserving field validation and multiline behavior', function (string $platform) {
    $frame = liveJumpScreen();
    $frame['actions'][0]['fields'] = [
        ['name' => 'title', 'label' => 'Name', 'type' => 'text', 'keyboard' => 'number', 'required' => true, 'options' => []],
        ['name' => 'email', 'label' => 'Email', 'type' => 'email', 'keyboard' => 'text', 'required' => true, 'options' => []],
        ['name' => 'amount', 'label' => 'Amount', 'type' => 'decimal', 'required' => false, 'options' => []],
        ['name' => 'notes', 'label' => 'Notes', 'type' => 'multiline', 'keyboard' => 'phone', 'required' => false, 'options' => []],
    ];
    $preview = liveJumpPreview(Http::response($frame), platform: $platform)->tap('Update event');
    foreach (['Name' => 'number', 'Email' => 'text', 'Amount' => 'decimal', 'Notes' => 'phone'] as $label => $keyboard) {
        $preview->assertElement('bare_text_input', fn (array $node) => ($node['props']['placeholder'] ?? null) === $label
            && ($node['props']['keyboard'] ?? null) === $keyboard
            && ($label !== 'Notes' || ($node['props']['multiline'] ?? false)));
    }
    $preview->input('live-field-0', 'Evening swim')->input('live-field-1', 'bad-email')
        ->tap('Review changes')->assertSee('Check the value for Email.')
        ->input('live-field-1', 'test@example.com')->tap('Review changes')->assertSee('Evening swim')->assertSee('test@example.com');
    expect(liveJumpRequests())->toBeEmpty();
})->with(['ios', 'android']);

test('deletion always needs explicit local confirmation, including an action without fields', function () {
    $preview = liveJumpPreview(Http::response(liveJumpScreen()))
        ->emitNative(ShakeDetected::class)->tap('Live')->tap('Remove event')->assertSee('This will delete real data in the app.')
        ->tap('Cancel')->call('sendAction')->tap('Live')->tap('Remove event')->dismissSheet('closeLive')
        ->tap('Live')->tap('Remove event');
    expect(liveJumpRequests())->toBeEmpty();
    $preview->tap('Delete')->assertElement('activity_indicator')->wait()->assertSee('Saved');
    expect(liveJumpRequests())->toHaveCount(1)->and(liveJumpRequests()[0]->body())->toContain('"values":{}');
});

test('sample previews cannot read or write live data via UI or crafted taps', function () {
    liveJumpPreview(Http::response(liveJumpScreen()), null, Http::response(jumpPreviewSnapshot()))
        ->assertDontSee('Live')->call('openLive')->call('refreshLive')->call('go', 'action:23')
        ->call('openAction', 23)->call('reviewAction')->call('sendAction')->assertDontSee('Review changes');
    expect(liveJumpRequests('live'))->toBeEmpty()->and(liveJumpRequests())->toBeEmpty();
});

test('live failure never falls back to a sample or an older screen and the user can manually recover', function () {
    liveJumpPreview(Http::sequence()->push(liveJumpScreen())->pushStatus(502)->pushStatus(403)->push(liveJumpScreen('Ready', 1)))
        ->tap('View event')->assertMissingElement('activity_indicator')->assertSee('Live data unavailable')->assertDontSee('Current events')->assertDontSee('Sample detail')
        ->assertDontSee('Comment')->call('go', 'action:23')->assertDontSee('Review changes')
        ->tap('Try again')->assertElement('activity_indicator')->wait()->assertSee('Sign in to the app in SuperNative, then scan a new live preview code.')
        ->tap('Try again')->assertElement('activity_indicator')->wait()->assertSee('Ready')->emitNative(ShakeDetected::class)->assertSee('Comment')->assertDontSee('Live data unavailable');
    expect(liveJumpRequests())->toBeEmpty();
});

test('invalid live frames fail closed before any linked actions or sample content appear', function (string $key, mixed $value) {
    $frame = liveJumpScreen();
    data_set($frame, $key, $value);
    liveJumpPreview(Http::response($frame))
        ->assertSee('Live data unavailable')->assertDontSee('Current events')->assertDontSee('Sample list')
        ->call('go', 'action:23')->call('openAction', 24)->call('sendAction')->assertDontSee('Review changes');
    expect(liveJumpRequests())->toBeEmpty();
})->with([
    ['screen.path', '/s2'],
    ['screen.nodes.2.to', 'action:99'],
    ['screen.nodes.2.to', "action:23');sendAction('"],
    ['screen.nodes.2.to', 'https://untrusted.test'],
    ['screen.nodes.2.type', 'web_view'],
    ['account', ''],
    ['actions.1.id', 23],
    ['actions.0.id', '23'],
    ['actions.0.revision', 'no'],
    ['actions.0.method', 'GET'],
    ['actions.0.fields.0.name', 'password'],
    ['actions.0.fields.0.type', 'password'],
    ['actions.0.fields.0.keyboard', 'numberPassword'],
    ['actions.0.fields.0.keyboard', 'unknown'],
    ['actions.0.fields.1.keyboard', 'number'],
    ['actions.0.fields.0.label', 'Enter your API key'],
    ['actions.0.fields.1.name', 'title'],
    ['actions.0.fields.1.required', 'false'],
    ['actions.0.fields.2.options.0', str_repeat('x', 61)],
]);

test('an edited action cannot be sent after the target account, action or screen changes', function (string $key, mixed $value) {
    $changed = liveJumpScreen('Changed');
    data_set($changed, $key, $value);
    liveJumpPreview(Http::sequence()->push(liveJumpScreen())->push($changed)->push(liveJumpScreen()))
        ->emitNative(ShakeDetected::class)->tap('Live')->tap('Change event')->input('live-field-0', 'Evening swim')->tap('Review changes')
        ->assertSee('Send')->firePoll('refreshPreview')
        ->assertSee('This action is no longer available. Close and refresh before continuing.')
        ->assertDontSee('Send')->firePoll('refreshPreview')->call('sendAction')->tap('Close');
    expect(liveJumpRequests())->toBeEmpty();
})->with([
    ['account', 'Another account'],
    ['actions.0.revision', hash('sha256', 'revision2')],
    ['screen.name', 'Different screen'],
]);

test('network failures keep an unchanged write id and never retry automatically', function () {
    $preview = liveJumpPreview(Http::response(liveJumpScreen()), Http::sequence()
        ->pushStatus(504)->pushStatus(502)->pushStatus(422)->pushStatus(409))
        ->tap('Update event')->input('live-field-0', 'Twilight')->tap('Review changes')->tap('Send')->assertElement('activity_indicator')->wait()
        ->assertSee('Couldn’t confirm the change. Check your live data before trying again.')
        ->firePoll('refreshPreview');
    expect(liveJumpRequests())->toHaveCount(1);
    $preview->tap('Send')->assertElement('activity_indicator')->wait()->tap('Send')->assertElement('activity_indicator')->wait()->assertSee('The app rejected the change. Check your entries and try again.')
        ->tap('Edit values')->input('live-field-0', 'Daybreak')->tap('Review changes')->tap('Send')->assertElement('activity_indicator')->wait()
        ->assertSee('This action changed or its result is uncertain. Refresh to check your data.')
        ->assertDontSee('Send')->assertDontSee('Current events')->call('sendAction');
    $ids = array_map(fn ($request) => $request->data()['request_id'], liveJumpRequests());
    expect($ids)->toHaveCount(4)->and($ids[0])->toBe($ids[1])->toBe($ids[2])->not->toBe($ids[3]);
});

test('an expired live grant clears pending form data and cannot be retried', function (int $status) {
    liveJumpPreview(Http::response(liveJumpScreen()), Http::response([], $status))
        ->tap('Update event')->input('live-field-0', 'Private draft')->tap('Review changes')->tap('Send')->assertElement('activity_indicator')->wait()
        ->assertSee('Return to Jump')->assertDontSee('Private draft')->assertDontSee('Live')
        ->call('sendAction')->call('refreshLive')->firePoll('refreshPreview');
    expect(liveJumpRequests())->toHaveCount(1)->and(liveJumpRequests('live'))->toHaveCount(1);
})->with([401, 404, 410]);

test('a live comment uses the displayed screen identity and remains separate from actions', function () {
    $live = liveJumpScreen('Details', 1);
    $live['screen']['name'] = 'Friday swim';
    liveJumpPreview(Http::sequence()->push(liveJumpScreen())->push($live))
        ->tap('View event')->assertMissingElement('activity_indicator')->emitNative(ShakeDetected::class)->tap('Comment')->assertSee('Friday swim')->call('openLive')
        ->call('refreshLive')->call('openAction', 24)->assertDontSee('Delete')
        ->input('comment', 'Move this date')->tap('Send to AI')->assertSee('Comment sent');
    expect(liveJumpRequests())->toBeEmpty()->and(liveJumpRequests('live'))->toHaveCount(2)
        ->and(array_column(feedbackRequests()[0]->data(), 'contents', 'name')['screen'])->toBe('/s2');
});

it('uses the custom contact header paint behind the status bar independently from the message list', function () {
    $snapshot = jumpPreviewSnapshot();
    $snapshot['theme'] = ['light' => ['surface' => '#EFCBA1', 'background' => '#EFEFEF'], 'dark' => ['surface' => '#121728', 'background' => '#232323']];
    $snapshot['screens'][0]['header_background'] = 'bg-theme-surface dark:bg-[#201230]';
    $snapshot['screens'][0]['nodes'] = [
        ['type' => 'scroll_view', 'attrs' => ['class' => 'w-full h-full bg-theme-background'], 'children' => $snapshot['screens'][0]['nodes']],
    ];
    $preview = liveJumpPreview(null, frames: Http::response($snapshot), platform: 'ios');
    expect($preview->tree()['props']['ref'] ?? null)->toBe('jump-supernative-header-EFCBA1-201230')
        ->and($preview->tree()['style']['bg_color'])->toBe('#EFEFEF')
        ->and($preview->tree()['layout']['safe_area'])->toBe(1);
    $preview->tap('View event')->assertSee('Morning swim');
    expect($preview->tree()['props']['ref'] ?? null)->toBe('jump-supernative-header-EFEFEF-232323');
});

it('reserves the iOS status area once above a custom conversation header', function (string $platform, string $spacing, int $top, int $bottom, bool $back = true, bool $wallpaper = false) {
    $snapshot = jumpPreviewSnapshot();
    $snapshot['screens'][0]['header_background'] = 'bg-[#AAFFCC]';
    $snapshot['screens'][0]['nodes'] = [
        ['type' => 'scroll_view', 'attrs' => ['class' => 'w-full h-full safe-area bg-white', 'scroll_anchor' => 'bottom'], 'children' => [
            ['type' => 'column', 'attrs' => ['class' => 'w-full items-stretch'], 'children' => [
                ['type' => 'row', 'attrs' => ['class' => "w-full bg-[#AAFFCC] px-4 {$spacing}"], 'children' => [
                    ['type' => 'pressable', 'to' => $back ? 'back' : '/s2', 'children' => [['type' => 'text', 'attrs' => ['text' => 'Back']]]],
                    ['type' => 'pressable', 'to' => '/s2', 'children' => [['type' => 'text', 'attrs' => ['text' => 'Open profile']]]],
                ]],
                ['type' => 'row', 'attrs' => ['class' => 'w-full pt-[56] pb-3'], 'children' => [['type' => 'text', 'attrs' => ['text' => 'History']]]],
            ]],
        ]],
    ];
    if ($wallpaper) {
        $scroll = $snapshot['screens'][0]['nodes'][0];
        $scroll['attrs']['class'] = 'absolute inset-0 safe-area';
        $snapshot['screens'][0]['nodes'][0] = ['type' => 'column', 'attrs' => ['class' => 'w-full h-full'], 'children' => [
            ['type' => 'column', 'attrs' => ['class' => 'absolute inset-0 bg-white']],
            $scroll,
        ]];
    }
    $preview = liveJumpPreview(null, frames: Http::response($snapshot), platform: $platform);
    $root = $preview->tree();
    $viewport = $root['children'][0]['children'][0];
    $scroll = $wallpaper ? $viewport['children'][1] : $viewport;
    [$header, $history] = $scroll['children'][0]['children'];
    expect($root['layout']['safe_area'])->toBe(1)
        ->and($root['props']['ref'] ?? '')->toBe($platform === 'ios' ? 'jump-supernative-header-AAFFCC-AAFFCC' : '')
        ->and($scroll['layout']['safe_area'] ?? 0)->toBe(0)
        ->and($scroll['props']['scroll_anchor'])->toBe('bottom')
        ->and($history['layout']['padding'][0])->toEqual(56)
        ->and($header['layout']['padding'])->toEqual([$top, 16, $bottom, 16]);
    $preview->tap('Open profile')->assertSee('Morning swim');
})->with([
    'mock status bar' => ['ios', 'pt-[56] pb-3', 12, 12],
    'wallpaper' => ['ios', 'pt-14 pb-4', 16, 16, true, true],
    'no bottom utility' => ['ios', 'pt-[56]', 6, 0],
    'normal header' => ['ios', 'pt-5 pb-3', 20, 12],
    'large heading' => ['ios', 'pt-[88] pb-3', 88, 12],
    'symmetric padding' => ['ios', 'py-14', 56, 56],
    'ordinary card' => ['ios', 'pt-[56] pb-3', 56, 12, false],
    'Android' => ['android', 'pt-[56] pb-3', 56, 12],
]);

it('marks the active live preview, never a sample or the next screen', function () {
    $frame = liveJumpScreen('Active');
    $frame['screen']['header_background'] = 'bg-[#7455AA] dark:bg-[#151515]';
    $detail = liveJumpScreen('Next', 1);
    $detail['screen']['header_background'] = 'bg-black';
    $preview = liveJumpPreview(Http::sequence()->push($frame)->push($detail), platform: 'ios');
    expect($preview->tree()['props']['ref'] ?? null)->toBe('jump-supernative-header-7455AA-151515');
    $preview->tap('View event')->assertMissingElement('activity_indicator')->assertSee('Next');
    expect($preview->tree()['props']['ref'] ?? '')->toBe('jump-supernative-header-000000-000000');
});

it('blends translucent header colors on the active viewport and ignores malformed paint', function () {
    $snapshot = jumpPreviewSnapshot();
    $snapshot['theme'] = ['light' => ['background' => '#FFFFFF'], 'dark' => ['background' => '#000000']];
    $snapshot['screens'][0]['header_background'] = 'bg-black/50 dark:bg-white/50';
    $snapshot['screens'][1]['header_background'] = 'bg-white text-black';
    $preview = liveJumpPreview(null, frames: Http::response($snapshot), platform: 'ios');
    expect($preview->tree()['props']['ref'] ?? null)->toBe('jump-supernative-header-7F7F7F-808080');
    $preview->tap('View event')->assertSee('Morning swim');
    expect($preview->tree()['props']['ref'] ?? '')->toBe('');
});

it('retains the solid header tint through native chrome hoisting', function () {
    $snapshot = jumpPreviewSnapshot();
    $snapshot['ios']['header'] = 'solid';
    $snapshot['screens'][0]['header_background'] = 'bg-[#EECBAA]';
    array_unshift($snapshot['screens'][0]['nodes'], jumpNavigationBar('Contacts', false));
    $root = liveJumpPreview(null, frames: Http::response($snapshot), platform: 'ios')->tree();
    expect($root['props']['background_color'])->toBe('#EECBAA')
        ->and($root['children'][0]['props']['ref'])->toBe('jump-supernative-header-EECBAA-EECBAA');
});

it('paints the project viewport behind native chrome and keeps chat history and its composer in place', function (string $platform) {
    $data = jumpPreviewSnapshot();
    $data['theme'] = ['light' => ['background' => '#112233'], 'dark' => ['background' => '#223344']];
    $data['screens'][0]['nodes'] = [
        jumpNavigationBar('Hush', false),
        ['type' => 'scroll_view', 'attrs' => ['class' => 'w-full h-full bg-[#FAEEE0] dark:bg-[#0A202E] safe-area', 'scroll_anchor' => 'bottom'], 'children' => [
            ['type' => 'text', 'attrs' => ['text' => 'First message']],
            ['type' => 'text', 'attrs' => ['text' => 'Last message']],
        ]],
        ['type' => 'column', 'attrs' => ['class' => 'w-full bg-[#EF1234]'], 'children' => [
            ['type' => 'pressable', 'to' => '/s2', 'children' => [['type' => 'text', 'attrs' => ['text' => 'Open profile']]]],
        ]],
    ];
    $preview = liveJumpPreview(null, frames: Http::response($data), platform: $platform);
    $preview->assertNavTitle('Hush')->assertDontSee('Legacy fallback');
    $root = $preview->tree()['children'][0];
    [$history, $composer] = $root['children'][0]['children'];

    expect($root['style']['bg_color'])->toBe('#FAEEE0')
        ->and($root['props']['dark_bg_color'])->toBe('#0A202E')
        ->and($root['layout']['safe_area'] ?? 0)->toBe(0)
        ->and($history['layout']['safe_area'] ?? 0)->toBe(0)
        ->and($history['props']['scroll_anchor'])->toBe('bottom')
        ->and(array_column(array_column($history['children'], 'props'), 'text'))->toBe(['First message', 'Last message'])
        ->and($composer['style']['bg_color'])->toBe('#EF1234');

    $preview->emitNative(ShakeDetected::class)->assertSee('Comment')->tap('Hide')->tap('Open profile')->assertSee('Morning swim');
    expect($preview->tree()['style']['bg_color'])->toBe('#112233')
        ->and($preview->tree()['props']['dark_bg_color'])->toBe('#223344')
        ->and($preview->tree()['layout']['safe_area'])->toBe(1);
})->with(['ios', 'android']);

it('leaves insets to real glass tabs and protects controls next to ordinary tabs', function (string $platform, string $style, bool $native) {
    $data = jumpPreviewSnapshot();
    $data['ios']['tab_bar'] = $style;
    $data['theme']['light']['surface'] = '#FAF7F1';
    $data['screens'][0]['tabs'] = [['url' => '/s1', 'label' => 'Chats'], ['url' => '/s2', 'label' => 'Contacts']];
    $data['screens'][0]['nodes'] = [[
        'type' => 'column',
        'attrs' => ['class' => 'w-full h-full bg-theme-surface absolute rounded-full p-8 safe-area-bottom'],
        'children' => [['type' => 'scroll_view', 'children' => $data['screens'][0]['nodes']]],
    ]];
    $preview = liveJumpPreview(null, frames: Http::response($data), platform: $platform)->assertSee('Upcoming events');
    $root = $native ? array_last($preview->tree()['children']) : $preview->tree();

    expect($root['layout']['safe_area'] ?? 0)->toBe($native ? 0 : 1)
        ->and($root['style']['bg_color'])->toBe('#FAF7F1')
        ->and($root['style']['border_radius'] ?? 0)->toBe(0)
        ->and($root['layout']['padding_top'] ?? 0)->toBe(0);
})->with([['ios', 'glass', true], ['ios', 'solid', false], ['android', 'glass', false]]);

it('uses the live screen color and ignores a nested card color when leaving it', function () {
    $frame = liveJumpScreen('Current events');
    $frame['screen']['nodes'] = [['type' => 'scroll_view', 'attrs' => ['class' => 'w-full h-full bg-[#204162]'], 'children' => $frame['screen']['nodes']]];
    $detail = liveJumpScreen('Real detail', 1);
    $detail['screen']['nodes'][0]['attrs']['class'] = 'bg-[#EF1234]';
    $preview = liveJumpPreview(Http::sequence()->push($frame)->push($detail), platform: 'ios');
    expect($preview->tree()['style']['bg_color'])->toBe('#204162');
    $preview->tap('View event')->assertMissingElement('activity_indicator')->assertSee('Real detail');
    expect($preview->tree()['style']['bg_color'])->not->toBe('#204162', '#EF1234')
        ->and($preview->tree()['layout']['safe_area'])->toBe(1);
});

it('extends only decorative layers behind a chat without moving the scroller, controls, or composer', function (string $platform) {
    $snapshot = jumpPreviewSnapshot();
    $layer = ['type' => 'image', 'attrs' => ['class' => 'absolute inset-0 object-cover', 'src' => 'https://images.unsplash.com/photo-123']];
    $overlay = ['type' => 'column', 'attrs' => ['class' => 'absolute w-full h-full bg-gradient-to-b from-black to-transparent']];
    $link = ['type' => 'pressable', 'to' => '/s2', 'attrs' => ['class' => 'absolute inset-0', 'ref' => 'jump-supernative-backdrop-fake'], 'children' => [['type' => 'text', 'attrs' => ['text' => 'Open profile']]]];
    $chip = ['type' => 'column', 'attrs' => ['class' => 'absolute inset-0'], 'children' => [$link]];
    $chat = ['type' => 'scroll_view', 'attrs' => ['class' => 'absolute top-0 right-0 bottom-0 left-0', 'scroll_anchor' => 'bottom'], 'children' => [$layer, ...$snapshot['screens'][0]['nodes']]];
    $snapshot['screens'][0]['nodes'] = [
        ['type' => 'column', 'attrs' => ['class' => 'w-full h-full bg-[#223344]'], 'children' => [$layer, $overlay, $chip, $chat]],
        ['type' => 'column', 'children' => [['type' => 'text', 'attrs' => ['text' => 'Composer']]]],
    ];
    $preview = liveJumpPreview(null, frames: Http::response($snapshot), platform: $platform);
    $preview->assertSee('Upcoming events')->assertSee('Composer');
    $tree = $preview->tree();
    [$viewport, $composer] = $tree['children'][0]['children'];
    [$image, $shade, $control, $scroller] = $viewport['children'];
    expect($tree['layout']['safe_area'])->toBe(1)
        ->and($image['props']['ref'] ?? null)->toBe($platform === 'ios' ? 'jump-supernative-backdrop-0' : null)
        ->and($shade['props']['ref'] ?? null)->toBe($platform === 'ios' ? 'jump-supernative-backdrop-1' : null)
        ->and($control['props']['ref'] ?? null)->toBeNull()
        ->and($control['children'][0]['props']['ref'] ?? null)->toBeNull()
        ->and($scroller['props']['ref'] ?? null)->toBeNull()
        ->and($scroller['props']['scroll_anchor'])->toBe('bottom')
        ->and($scroller['children'][0]['props']['ref'] ?? null)->toBeNull()
        ->and($composer['props']['ref'] ?? null)->toBeNull();
    $preview->tap('Open profile')->assertSee('Morning swim');
})->with(['ios', 'android']);

it('switches the timer highlight locally and preserves both lines across navigation and polling', function (string $platform) {
    $snapshot = jumpPreviewSnapshot();
    foreach ([15, 30, 45, 60] as $id) {
        $snapshot['screens'][0]['nodes'][] = [
            'type' => 'column',
            'attrs' => ['class' => 'flex-1 h-14 border '.($id === 30 ? 'bg-[#AA5522]' : 'bg-[#333333]')],
            'control' => ['kind' => 'choice', 'id' => $id, 'group' => str_repeat('a', 16), 'selected' => $id === 30],
            'children' => [
                ['type' => 'text', 'attrs' => ['text' => $id === 60 ? 'End' : (string) $id]],
                ['type' => 'text', 'attrs' => ['text' => $id === 60 ? 'of story' : 'min']],
            ],
        ];
    }
    $preview = liveJumpPreview(null, frames: Http::response($snapshot), platform: $platform);
    $match = static fn (int $id, string $color) => fn (array $node) => ($node['props']['ref'] ?? '') === 'preview-'.$id
        && str_contains(json_encode($node), $color);
    $preview->assertElement('pressable', $match(30, '#AA5522'))
        ->tap('preview-45')->assertElement('pressable', $match(45, '#AA5522'))
        ->assertElement('pressable', $match(30, '#333333'))
        ->tap('View event')->tap('Return to list')->firePoll('refreshPreview')
        ->assertElement('pressable', $match(45, '#AA5522'))
        ->tap('preview-60')->assertSee('of story')->assertElement('pressable', $match(60, '#AA5522'))
        ->call('pressPreview', str_repeat('0', 16), 30)->assertElement('pressable', $match(60, '#AA5522'));
    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/action'));
})->with(['ios', 'android']);

it('lets the phone edit fields and local state without accepting remote callbacks', function () {
    $snapshot = jumpPreviewSnapshot();
    $controls = [
        1 => ['kind' => 'input', 'limit' => 10],
        2 => ['kind' => 'checkbox', 'initial' => false],
        3 => ['kind' => 'toggle', 'initial' => true],
        4 => ['kind' => 'slider', 'min' => 0, 'max' => 100, 'initial' => 30, 'step' => 1],
        5 => ['kind' => 'select', 'initial' => 'Mint', 'options' => ['Mint', 'Coffee']],
        6 => ['kind' => 'change', 'op' => 'adjust', 'operand' => 1, 'initial' => 4],
        7 => ['kind' => 'read', 'initial' => 4, 'group' => str_repeat('6', 16), 'calc' => 'multiply:2'],
    ];
    foreach ($controls as $id => $control) {
        $snapshot['screens'][0]['nodes'][] = [
            'type' => 'text', 'attrs' => ['text' => 'Field '.$id, '_change' => 'sendAction'],
            'control' => $control + ['id' => $id, 'group' => str_repeat((string) $id, 16)],
        ];
    }
    $p = liveJumpPreview(null, frames: Http::response($snapshot), platform: 'ios');
    $p->input('preview-1', 'Hello world!')->assertElement('bare_text_input', fn ($n) => $n['props']['value'] === 'Hello worl')
        ->check('preview-2')->assertElement('checkbox', fn ($n) => $n['props']['value'])
        ->toggle('preview-3', false)->assertElement('toggle', fn ($n) => ! $n['props']['value'])
        ->slide('preview-4', 75)->assertElement('slider', fn ($n) => $n['props']['value'] == 75 && $n['layout']['height'] == 44)
        ->select('preview-5', 'Coffee')->assertElement('select', fn ($n) => $n['props']['value'] === 'Coffee')
        ->assertSee('8')->tap('preview-6')->assertSee('10');
    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/action'));
});

it('takes local input into the live review without sending a write', function () {
    $frame = liveJumpScreen('Morning');
    $frame['screen']['nodes'][] = ['type' => 'text', 'attrs' => ['text' => 'Event name'],
        'control' => ['id' => 8, 'kind' => 'input', 'limit' => 80, 'group' => substr(hash('sha256', 'form.title'), 0, 16)]];
    $p = liveJumpPreview(Http::response($frame));
    $p->input('preview-8', 'Evening swim')->tap('Update event')->assertElement('bare_text_input', fn ($n) => ($n['props']['ref'] ?? '') === 'live-field-0' && $n['props']['value'] === 'Evening swim');
    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/action'));
});

it('uses all dark gradient stops while preserving light colors, alpha and direction', function () {
    $snapshot = jumpPreviewSnapshot();
    foreach (['bg-gradient-to-t from-#FFFFFF dark:from-#0D1322 via-#FFFFFF80 dark:via-#0D132280 to-transparent',
        'bg-gradient-to-r from-#9EBFE426 to-#F4F6F8 dark:to-#182238'] as $class) {
        $snapshot['screens'][0]['nodes'][] = ['type' => 'column', 'attrs' => compact('class')];
    }
    liveJumpPreview(null, frames: Http::response($snapshot), platform: 'ios')
        ->assertElement('column', fn ($n) => ($n['props']['dark_gradient_stops'] ?? null) === '#0D1322,#800D1322,#00000000'
            && $n['props']['gradient_stops'] === '#FFFFFF,#80FFFFFF,#00000000' && $n['props']['gradient_dy'] == -1)
        ->assertElement('column', fn ($n) => ($n['props']['dark_gradient_stops'] ?? null) === '#269EBFE4,#182238' && $n['props']['gradient_dx'] == 1);
});

it('plays library files on tap only and stops preview audio before leaving', function (string $platform) {
    $snapshot = jumpPreviewSnapshot();
    $file = '12345678-1234-1234-1234-123456789abc/1234567890abcdef';
    $url = 'https://app.supernative.app/a/12345678-1234-1234-1234-123456789abc?v=1234567890abcdef';
    foreach (['audio/'.$file, 'pause', 'resume', 'stop', 'video/'.$file, 'request-notifications'] as $index => $operation) {
        $snapshot['screens'][0]['nodes'][] = [
            'type' => 'column',
            'project_media' => ['id' => $index + 1, 'operation' => $operation],
            'children' => [['type' => 'text', 'attrs' => ['text' => 'Control '.$index]]],
        ];
    }

    MediaPlayer::shouldReceive('play')->twice()->with($url)->ordered()->andReturn(true);
    MediaPlayer::shouldReceive('pause')->once();
    MediaPlayer::shouldReceive('resume')->once();
    MediaPlayer::shouldReceive('stop')->twice();
    LocalNotifications::shouldReceive('requestPermission')->once();
    MediaPlayer::shouldReceive('present')->once()->with($url)->andReturn(true);
    $preview = liveJumpPreview(null, frames: Http::response($snapshot), platform: $platform);
    $preview->call('pressMedia', str_repeat('0', 16), 1)->tap('preview-2')->tap('preview-4');
    MediaPlayer::shouldNotHaveReceived('play');
    MediaPlayer::shouldNotHaveReceived('stop');
    $preview->tap('preview-1')->tap('preview-2')->tap('preview-3')->tap('preview-4')
        ->tap('preview-5')->call('pressMedia', str_repeat('0', 16), 6)->tap('preview-6')->tap('preview-1')->call('leavePreview');
})->with(['ios', 'android']);

it('dispatches native tap gestures from the same button and follows edits after a poll', function (string $platform) {
    $snapshot = jumpPreviewSnapshot();
    $snapshot['screens'][0]['nodes'][1]['gestures'] = ['double_tap' => '/s2', 'long_press' => '/s2'];
    $changed = $snapshot;
    $changed['screens'][0]['nodes'][1]['gestures']['long_press'] = 'back';
    $preview = liveJumpPreview(null, frames: Http::sequence()->push($snapshot)->push($changed), platform: $platform);
    $preview->fireEvent('preview-gesture-1', TestableComponent::EVENT_PRESS, [], ['on_double_tap'])
        ->assertSee('Morning swim')->tap('Return to list')
        ->longPress('preview-gesture-1')->assertSee('Morning swim')->tap('Return to list')
        ->tap('View event')->assertSee('Morning swim')->tap('Return to list')
        ->firePoll('refreshPreview')
        ->longPress('preview-gesture-1')->assertSee('Upcoming events');
})->with(['ios', 'android']);

it('leaves a double-tapped zoomable image on screen and still follows a single tap', function () {
    $snapshot = jumpPreviewSnapshot();
    $snapshot['screens'][0]['nodes'][] = [
        'type' => 'image', 'to' => '/s2', 'attrs' => ['src' => 'https://images.unsplash.com/flowers'],
        'gestures' => ['double_tap' => 'zoom', 'zoom' => true],
    ];
    liveJumpPreview(null, frames: Http::response($snapshot))
        ->fireEvent('preview-gesture-1', TestableComponent::EVENT_PRESS, [], ['on_double_tap'])
        ->assertSee('Upcoming events')->tap('preview-gesture-1')->assertSee('Morning swim');
});

it('preserves gesture bindings across unchanged polls and re-centres only the released card', function (string $platform) {
    $snapshot = jumpPreviewSnapshot();
    $snapshot['screens'][0]['nodes'][] = [
        'type' => 'column', 'attrs' => ['class' => 'absolute top-0 w-full h-60'],
        'gestures' => ['swipe_right' => '/s2'],
        'children' => [['type' => 'column', 'attrs' => ['class' => 'w-full h-full'], 'children' => [[
            'type' => 'image', 'attrs' => ['src' => 'https://images.unsplash.com/flowers', 'class' => 'w-full h-full'],
            'gestures' => ['double_tap' => 'zoom'],
        ]]]],
    ];
    $preview = liveJumpPreview(null, frames: Http::sequence()->push($snapshot)->push('', 304), platform: $platform);
    $binding = static function (TestableComponent $preview, string $key): int {
        $value = null;
        $preview->assertElement('gesture_area', static function ($node) use ($key, &$value) {
            return isset($node['props'][$key]) && ($value = $node['props'][$key]);
        });

        return $value;
    };
    $drag = $binding($preview, 'pan-x-id');
    $zoom = $binding($preview, 'pinch-id');
    $preview->assertElement('column', fn ($node) => ($node['props']['translate-x_sv'] ?? null) === '__sv:'.$drag
        && $node['props']['rotate_sv'] === '__sv:'.$drag.'|interp:-300,300:-15,15')->firePoll('refreshPreview');
    expect($binding($preview, 'pan-x-id'))->toBe($drag)
        ->and($binding($preview, 'pinch-id'))->toBe($zoom);
    $preview->dragEnd('preview-gesture-1', 71.9)->assertSee('Upcoming events')
        ->dragEnd('preview-gesture-1', 90, -90)->assertSee('Upcoming events')
        ->dragEnd('preview-gesture-1', 100, 101)->assertSee('Upcoming events')
        ->dragEnd('preview-gesture-1', -100)->assertSee('Upcoming events');
    expect($binding($preview, 'pan-x-id'))->not->toBe($drag)
        ->and($binding($preview, 'pinch-id'))->toBe($zoom);
    $preview->dragEnd('preview-gesture-1', 72, -30)->assertSee('Morning swim');
})->with(['ios', 'android']);

it('routes live gestures only to the active screen’s review and never writes automatically', function () {
    $frame = liveJumpScreen();
    $frame['screen']['nodes'][] = [
        'type' => 'column', 'children' => [['type' => 'column']],
        'gestures' => ['swipe_left' => 'action:24', 'swipe_right' => 'action:23'],
    ];
    $frame['screen']['nodes'][0]['gestures'] = ['long_press' => 'action:23', 'double_tap' => 'action:24'];
    $preview = liveJumpPreview(Http::response($frame));
    $preview->dragEnd('preview-gesture-2', -72)->assertSee('This will delete real data in the app.')
        ->tap('Cancel')->dragEnd('preview-gesture-2', 100)->assertSee('Review changes')
        ->dismissSheet('closeLive')->longPress('preview-gesture-1')->assertSee('Review changes')
        ->dismissSheet('closeLive')->fireEvent('preview-gesture-1', TestableComponent::EVENT_PRESS, [], ['on_double_tap'])
        ->assertSee('This will delete real data in the app.');
    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/action'));
});

it('rejects undeclared live gesture actions', function () {
    $frame = liveJumpScreen();
    $frame['screen']['nodes'][0]['gestures'] = ['double_tap' => 'action:99'];
    liveJumpPreview(Http::response($frame))->assertSee('Live data unavailable')->assertDontSee('Current events');
});

it('ignores stale gesture callbacks when only a live action revision changes', function () {
    $frame = liveJumpScreen();
    $frame['screen']['nodes'][0]['gestures'] = ['long_press' => 'action:24'];
    $updated = $frame;
    $updated['actions'][1]['revision'] = hash('sha256', 'different record');
    $preview = liveJumpPreview(Http::sequence()->push($frame)->push($updated));
    $old = null;
    $preview->assertElement('text', static function ($node) use (&$old) {
        return ($node['ref'] ?? null) === 'preview-gesture-1' && ($old = $node['on_long_press']);
    })->call('refreshLive')
        ->fireEvent('preview-gesture-1', TestableComponent::EVENT_LONG_PRESS, ['callback_id' => $old])
        ->assertDontSee('This will delete real data in the app.')
        ->longPress('preview-gesture-1')->assertSee('This will delete real data in the app.');
    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/action'));
});

function jumpRowAction(string $group, string $label, string $target = '/s2', bool $confirm = false): array
{
    return compact('group', 'label', 'target', 'confirm') + ['color' => '#3950C2', 'icon' => 'archive', 'placement' => 'top'];
}

it('keeps the row tap, native menu and swipe reveal buttons on the same row', function (string $platform) {
    $snapshot = jumpPreviewSnapshot();
    $snapshot['screens'][0]['nodes'][1]['row_actions'] = [
        jumpRowAction('menu', 'View details'), jumpRowAction('left', 'Archive'), jumpRowAction('right', 'Remove', '/s2', true),
    ];
    $preview = liveJumpPreview(null, frames: Http::sequence()->push($snapshot), platform: $platform);
    $preview->assertElement('gesture_area')
        ->assertElement('pressable', fn ($node) => ($node['props']['has_context_menu'] ?? false) && isset($node['on_press']))
        ->tap('View event')->assertSee('Morning swim')->tap('Return to list')
        ->tap('Archive')->assertSee('Morning swim')->tap('Return to list')
        ->tap('Remove')->assertSee('Confirm Remove')->tap('Cancel')->assertSee('Upcoming events')
        ->tap('Remove')->tap('Confirm Remove')->assertSee('Morning swim');
})->with(['ios', 'android']);

it('uses paired iOS icons for menu and swipe actions while retaining older Material names', function (string $platform, string $group) {
    $snapshot = jumpPreviewSnapshot();
    $node = &$snapshot['screens'][0]['nodes'][0];
    $node['row_actions'] = [
        ['icon' => 'block', 'ios' => 'nosign'] + jumpRowAction('left', 'Close'),
    ];
    $field = $group === 'tap' ? 'tap_menu' : 'row_actions';
    $node[$field][] = ['icon' => 'back_hand', 'ios' => 'hand.raised'] + jumpRowAction($group, 'Block');
    $node[$field][] = jumpRowAction($group, 'Archive');

    liveJumpPreview(null, frames: Http::response($snapshot), platform: $platform)
        ->assertElement('top_bar_action', fn ($item) => ($item['props']['label'] ?? '') === 'Block'
            && $item['props']['icon'] === ($platform === 'ios' ? 'hand.raised' : 'back_hand'))
        ->assertElement('top_bar_action', fn ($item) => ($item['props']['label'] ?? '') === 'Archive' && $item['props']['icon'] === 'archive')
        ->assertElement('icon', fn ($item) => $item['props']['name'] === ($platform === 'ios' ? 'nosign' : 'block'))
        ->tap('Block')->assertSee('Morning swim');
})->with(['ios', 'android'])->with(['tap', 'menu']);

it('shows reactions on hold and sends approved live actions through review', function (string $platform) {
    $frame = liveJumpScreen();
    $frame['screen']['nodes'][0]['row_actions'] = [jumpRowAction('popover', '👍', 'action:23')];
    $preview = liveJumpPreview(Http::response($frame), platform: $platform);
    $preview->longPress('preview-row-1')
        ->assertElement('popover', fn ($node) => $node['props']['visible'] ?? false)
        ->tap('👍')->assertSee('Review changes');
    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/action'));
})->with(['ios', 'android']);

it('rejects undeclared row action destinations and malformed menu options', function (array $change) {
    $frame = liveJumpScreen();
    $frame['screen']['nodes'][0]['row_actions'] = [$change + jumpRowAction('menu', 'Save', 'action:23')];
    liveJumpPreview(Http::response($frame))->assertSee('Live data unavailable');
})->with([[['target' => 'action:99']], [['target' => "go('back')"]], [['group' => 'callback']], [['color' => 'red;']], [['confirm' => 'yes']]]);

it('navigates without an extra spinner when two buttons open the same destination', function (string $platform) {
    $frame = liveJumpScreen();
    $frame['screen']['nodes'][] = [
        'type' => 'pressable', 'to' => '/s2',
        'children' => [['type' => 'text', 'attrs' => ['text' => 'View from footer']]],
    ];
    $preview = liveJumpPreview(Http::sequence()->push($frame)->push(liveJumpScreen('Fresh detail', 1)), platform: $platform);
    $preview->tap('View from footer')->assertSee('Fresh detail')->assertMissingElement('activity_indicator');
    expect(liveJumpRequests('live'))->toHaveCount(2);
})->with(['android', 'ios']);

it('renders a native title menu with an actionable child instead of a parent callback', function (string $platform) {
    $snapshot = jumpPreviewSnapshot();
    $bar = jumpNavigationBar('Events', false);
    $bar['top_bar']['options']['actions'] = [[
        'label' => 'More', 'icon' => 'more_horiz', 'ios' => 'ellipsis',
        'items' => [['label' => 'Open details', 'to' => '/s2']],
    ]];
    array_unshift($snapshot['screens'][0]['nodes'], $bar);

    liveJumpPreview(null, frames: Http::response($snapshot), platform: $platform)
        ->assertElement('top_bar_action', fn ($node) => ($node['props']['label'] ?? null) === 'More'
            && empty($node['on_press']) && ($node['children'][0]['type'] ?? null) === 'top_bar_action'
            && ! empty($node['children'][0]['on_press']))
        ->tap('sn-action-0-0')->assertSee('Morning swim');
})->with(['ios', 'android']);

it('opens an anchored submenu for grouped toolbar actions and keeps disabled rows inert', function (string $platform) {
    $snapshot = jumpPreviewSnapshot();
    $bar = jumpNavigationBar('Events', false);
    $bar['top_bar']['options'] = [
        'actions' => [['label' => 'More', 'items' => [['label' => 'Legacy flattened', 'to' => '/s2']]]],
        'nested_actions' => [['label' => 'More', 'icon' => 'more_horiz', 'items' => [
            ['label' => 'See details', 'to' => '/s2'],
            ['label' => 'Manage chat', 'items' => [
                ['label' => 'Archive', 'disabled' => true, 'to' => '/s2'],
                ['divider' => true],
                ['label' => 'Remove chat', 'icon' => 'delete', 'ios' => 'trash', 'destructive' => true, 'to' => '/s2'],
            ]],
        ]]],
    ];
    array_unshift($snapshot['screens'][0]['nodes'], $bar);
    $revision = (new SuperNativeControls($snapshot['screens'][0]))->revision;
    $preview = liveJumpPreview(null, frames: Http::response($snapshot), platform: $platform);
    $preview->assertDontSee('Legacy flattened')->assertDontSee('Remove chat')
        ->call('previewSubmenu', $revision, 1, 'choose', 2)->assertSee('Upcoming events')
        ->call('previewSubmenu', 'stale', 1, 'open')->assertDontSee('Remove chat')
        ->tap('sn-action-0-1')->assertSee('Remove chat')->assertSee('Archive')
        ->assertElement('popover', fn ($node) => ($node['props']['visible'] ?? false) && $node['props']['placement'] === 'bottom')
        ->call('previewSubmenu', $revision, 1, 'choose', 0)->assertSee('Remove chat')
        ->call('previewSubmenu', $revision, 1, 'choose', 1)->assertSee('Remove chat')
        ->tap('preview-submenu-close')->assertDontSee('Remove chat')
        ->tap('sn-action-0-1')->tap('Remove chat')->assertSee('Morning swim')->assertMissingElement('popover');
})->with(['ios', 'android']);

it('retains live-data review when choosing a nested menu action', function (string $platform) {
    $frame = liveJumpScreen();
    $bar = jumpNavigationBar('Events', false);
    $bar['top_bar']['options']['nested_actions'] = [['label' => 'More', 'items' => [
        ['label' => 'Manage', 'items' => [['label' => 'Save message', 'to' => 'action:23']]],
    ]]];
    array_unshift($frame['screen']['nodes'], $bar);
    liveJumpPreview(Http::response($frame), platform: $platform)
        ->tap('sn-action-0-0')->tap('Save message')->assertSee('Review changes');
    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/action'));
})->with(['ios', 'android']);

it('attaches a native tap menu to a non-link with approved destinations', function (string $platform) {
    $snapshot = jumpPreviewSnapshot();
    $snapshot['screens'][0]['nodes'][0]['tap_menu'] = [jumpRowAction('tap', 'Open chat')];
    liveJumpPreview(null, frames: Http::response($snapshot), platform: $platform)
        ->assertElement('pressable', fn ($node) => ($node['props']['has_menu'] ?? false)
            && ! isset($node['on_press']) && ! empty($node['children'][0]['on_press']))
        ->tap('Open chat')->assertSee('Morning swim');
})->with(['ios', 'android']);

it('collapses legacy navigation links behind the native menu trigger', function (string $platform) {
    $snapshot = jumpPreviewSnapshot();
    $snapshot['screens'][0]['nodes'] = [[
        'type' => 'column', 'navigation_menu' => true,
        'tap_menu' => [jumpRowAction('tap', 'Open chat')],
        'children' => $snapshot['screens'][0]['nodes'],
    ]];
    liveJumpPreview(null, frames: Http::response($snapshot), platform: $platform)
        ->assertSee('Upcoming events')->assertDontSee('View event')
        ->tap('Open chat')->assertSee('Morning swim');
})->with(['ios', 'android']);

it('retains all ten navigation menu destinations and two swipe actions', function (string $platform) {
    $snapshot = jumpPreviewSnapshot();
    $snapshot['screens'][0]['nodes'][0]['tap_menu'] = array_map(fn ($i) => jumpRowAction('tap', 'Destination '.$i), range(1, 10));
    $snapshot['screens'][0]['nodes'][0]['row_actions'] = [jumpRowAction('left', 'Archive'), jumpRowAction('right', 'Pin')];
    liveJumpPreview(null, frames: Http::response($snapshot), platform: $platform)
        ->assertElement('gesture_area')
        ->assertSee('Destination 1')->tap('Destination 10')->assertSee('Morning swim');
})->with(['ios', 'android']);

it('keeps a native long press menu on a single message bubble', function (string $platform) {
    $snapshot = jumpPreviewSnapshot();
    $snapshot['screens'][0]['nodes'][0]['row_actions'] = [jumpRowAction('menu', 'Open chat')];
    liveJumpPreview(null, frames: Http::response($snapshot), platform: $platform)
        ->assertElement('pressable', fn ($node) => ($node['props']['has_context_menu'] ?? false) && ! isset($node['on_press']))
        ->tap('Open chat')->assertSee('Morning swim');
})->with(['ios', 'android']);

it('renders inline separators independently of confirmation without moving action targets', function (string $platform, string $group) {
    $snapshot = jumpPreviewSnapshot();
    $node = &$snapshot['screens'][0]['nodes'][0];
    $node['row_actions'] = [jumpRowAction('left', 'Archive')];
    $items = [
        ['dividerBefore' => true, 'destructive' => false] + jumpRowAction($group, 'Share', '/s2', true),
        ['dividerBefore' => true, 'destructive' => true] + jumpRowAction($group, 'Remove'),
        jumpRowAction($group, 'Legacy', '/s2', true),
    ];
    if ($group === 'tap') {
        $node['tap_menu'] = $items;
    } else {
        array_push($node['row_actions'], ...$items);
    }

    liveJumpPreview(null, frames: Http::response($snapshot), platform: $platform)
        ->assertElement('pressable', function ($node) use ($group) {
            if (! ($node['props'][$group === 'tap' ? 'has_menu' : 'has_context_menu'] ?? false)) {
                return false;
            }
            $menu = array_values(array_filter($node['children'], fn ($item) => $item['type'] === 'top_bar_action'));
            expect(array_column(array_column($menu, 'props'), 'id'))->toBe(['row-1-1', 'divider', 'row-1-2', 'row-1-3'])
                ->and($menu[1]['props']['divider'])->toBeTrue()
                ->and($menu[1]['on_press'] ?? null)->toBeNull()
                ->and($menu[0]['props']['destructive'] ?? false)->toBeFalse()
                ->and($menu[2]['props']['destructive'])->toBeTrue()
                ->and($menu[3]['props']['destructive'])->toBeTrue();

            return true;
        })
        ->tap('Share')->assertSee('Confirm Share')->tap('Cancel')
        ->tap('Remove')->assertSee('Morning swim')->tap('Return to list')
        ->tap('Legacy')->tap('Confirm Legacy')->assertSee('Morning swim')->tap('Return to list')
        ->tap('Archive')->assertSee('Morning swim');
})->with(['ios', 'android'])->with(['tap', 'menu']);

it('keeps sample menu styling when the preview takes over confirmation', function (string $platform) {
    $snapshot = jumpPreviewSnapshot();
    $snapshot['screens'][0]['nodes'][0]['sample_row_actions'] = [
        ['destructive' => false, 'icon' => 'flag', 'ios' => 'flag.fill'] + jumpRowAction('menu', 'Report', 'preview_report_message', true),
        ['dividerBefore' => true] + jumpRowAction('menu', 'Delete', 'preview_delete_message', true),
    ];
    liveJumpPreview(null, frames: Http::response($snapshot), platform: $platform)
        ->assertElement('top_bar_action', fn ($item) => ($item['props']['label'] ?? '') === 'Report' && empty($item['props']['destructive'])
            && $item['props']['icon'] === ($platform === 'ios' ? 'flag.fill' : 'flag'))
        ->assertElement('top_bar_action', fn ($item) => ($item['props']['divider'] ?? false) && empty($item['on_press']))
        ->assertElement('top_bar_action', fn ($item) => ($item['props']['label'] ?? '') === 'Delete' && $item['props']['destructive'])
        ->tap('Delete')->assertSee('Confirm Delete message')->tap('Cancel')
        ->tap('Report')->assertSee('Confirm Report message')->tap('Confirm Report message')->assertSee('Preview only · No report was sent.');
    Http::assertSentCount(2);
})->with(['ios', 'android']);

it('restores native menu order across navigation and local sample commands', function (string $platform, string $group) {
    $snapshot = jumpPreviewSnapshot();
    $node = &$snapshot['screens'][0]['nodes'][0];
    $field = $group === 'tap' ? 'tap_menu' : 'row_actions';
    $node['row_actions'] = [jumpRowAction('left', 'Archive')];
    $node[$field][] = ['dividerBefore' => true] + jumpRowAction($group, 'View chat');
    $first = $group === 'tap' ? 0 : 1;
    $node['sample_'.$field] = [
        ['order' => $first] + jumpRowAction($group, 'Reply', 'preview_reply'),
        ['order' => $first + 2, 'destructive' => true] + jumpRowAction($group, 'Mute', 'preview_mute'),
    ];
    liveJumpPreview(null, frames: Http::response($snapshot), platform: $platform)
        ->assertElement('pressable', function ($node) {
            $menu = array_filter($node['children'] ?? [], fn ($item) => $item['type'] === 'top_bar_action');

            return array_column(array_column($menu, 'props'), 'id') === ['row-1-1', 'divider', 'row-1-2', 'row-1-3'];
        })
        ->tap('Reply')->assertSee('Preview only · Reply. Nothing was sent.')
        ->tap('View chat')->assertSee('Morning swim')->tap('Return to list')
        ->tap('Mute')->assertSee('Preview only · Mute. Nothing was sent.');
    Http::assertSentCount(2);
})->with(['ios', 'android'])->with(['tap', 'menu']);

it('keeps a tap menu, a row swipe and an explicit confirmation on one preview row', function (string $platform) {
    $snapshot = jumpPreviewSnapshot();
    $snapshot['screens'][0]['nodes'][0]['tap_menu'] = [jumpRowAction('tap', 'Delete chat', '/s2', true)];
    $snapshot['screens'][0]['nodes'][0]['row_actions'] = [jumpRowAction('left', 'Archive')];
    liveJumpPreview(null, frames: Http::response($snapshot), platform: $platform)
        ->assertElement('gesture_area')
        ->tap('Delete chat')->assertSee('Confirm Delete chat')->tap('Cancel')
        ->tap('Archive')->assertSee('Morning swim')->tap('Return to list')
        ->tap('Delete chat')->tap('Confirm Delete chat')->assertSee('Morning swim');
})->with(['ios', 'android']);

it('opens an inline menu when holding a single image and preserves a separate image tap', function (string $platform) {
    $snapshot = jumpPreviewSnapshot();
    $snapshot['screens'][0]['nodes'][0] = [
        'type' => 'image', 'attrs' => ['src' => 'https://images.unsplash.com/landscape'], 'to' => '/s2',
        'row_actions' => [jumpRowAction('popover', 'See profile')],
    ];
    liveJumpPreview(null, frames: Http::response($snapshot), platform: $platform)
        ->longPress('preview-row-1')->assertElement('popover', fn ($node) => $node['props']['visible'] ?? false)
        ->tap('See profile')->assertSee('Morning swim')->tap('Return to list')
        ->tap('preview-row-1')->assertSee('Morning swim');
})->with(['ios', 'android']);

it('rejects invalid or conflicting tap menus and never treats menu data as a handler', function (array $change) {
    $snapshot = jumpPreviewSnapshot();
    $snapshot['screens'][0]['nodes'][0] = $change + [
        'type' => 'text', 'attrs' => ['text' => 'Message'],
        'tap_menu' => [jumpRowAction('tap', 'Details')],
    ];
    SuperNativeRenderer::validate($snapshot);
})->with([
    'missing items' => [['tap_menu' => []]],
    'malformed payload' => [['tap_menu' => 'Menu']],
    'malformed divider' => [['tap_menu' => [['dividerBefore' => 'yes'] + jumpRowAction('tap', 'Details')]]],
    'malformed destructive' => [['tap_menu' => [['destructive' => null] + jumpRowAction('tap', 'Details')]]],
    'invalid iOS icon' => [['tap_menu' => [['ios' => "hand.raised');go('back"] + jumpRowAction('tap', 'Details')]]],
    'iOS icon with no fallback' => [['row_actions' => [['ios' => 'nosign', 'icon' => ''] + jumpRowAction('left', 'Block')]]],
    'oversize iOS icon' => [['tap_menu' => [['ios' => str_repeat('x', 81)] + jumpRowAction('tap', 'Block')]]],
    'invalid iOS icon type' => [['sample_tap_menu' => [['ios' => ['nosign']] + jumpRowAction('tap', 'Reply', 'preview_reply')]]],
    'invalid sample menu order' => [['sample_tap_menu' => [['order' => 2] + jumpRowAction('tap', 'Reply', 'preview_reply')]]],
    'duplicate sample menu order' => [['sample_tap_menu' => array_fill(0, 2, ['order' => 1] + jumpRowAction('tap', 'Reply', 'preview_reply'))]],
    'invalid target' => [['tap_menu' => [jumpRowAction('tap', 'Exit', "back');leavePreview('")]]],
    'wrong group' => [['tap_menu' => [jumpRowAction('menu', 'Exit')]]],
    'legacy tap group' => [['row_actions' => [jumpRowAction('tap', 'Exit')]]],
    'too many items' => [['tap_menu' => array_fill(0, 11, jumpRowAction('tap', 'Exit'))]],
    'too many combined items' => [[
        'tap_menu' => array_fill(0, 10, jumpRowAction('tap', 'Open')),
        'row_actions' => array_fill(0, 3, jumpRowAction('left', 'Pin')),
    ]],
    'two menus' => [['row_actions' => [jumpRowAction('menu', 'More')]]],
    'two tap targets' => [['to' => '/s2']],
    'long press' => [['gestures' => ['long_press' => '/s2']]],
])->throws(InvalidArgumentException::class);

it('validates every destination and depth inside grouped toolbar actions', function (array $leaf) {
    $snapshot = jumpPreviewSnapshot();
    $bar = jumpNavigationBar('Events', false);
    $bar['top_bar']['options']['nested_actions'] = [['label' => 'Chat', 'items' => [
        ['label' => 'Manage', 'items' => [$leaf]],
    ]]];
    array_unshift($snapshot['screens'][0]['nodes'], $bar);
    SuperNativeRenderer::validate($snapshot);
})->with([
    'undeclared route' => [['label' => 'Unknown', 'to' => '/s1234']],
    'unknown live action' => [['label' => 'Delete', 'to' => 'action:1']],
    'callback injection' => [['label' => 'Exit', 'to' => "back');leavePreview('"]],
    'too many levels' => [['label' => 'Another level', 'items' => [['label' => 'Too deep', 'to' => 'back']]]],
])->throws(InvalidArgumentException::class);

it('previews report and delete on just the held sample message without an API write', function (string $platform) {
    $snapshot = jumpPreviewSnapshot();
    $snapshot['screens'][0]['nodes'] = array_map(fn ($message) => [
        'type' => 'row', 'sample_row' => true, 'children' => [
            ['type' => 'text', 'attrs' => ['text' => 'Time '.$message]],
            ['type' => 'text', 'attrs' => ['text' => $message], 'sample_row_actions' => [
                jumpRowAction('popover', 'Report', 'preview_report_message', true),
                jumpRowAction('popover', 'Delete', 'preview_delete_message', true),
            ]],
        ],
    ], ['Hello', 'Goodbye']);
    $preview = liveJumpPreview(null, frames: Http::response($snapshot), platform: $platform);
    $preview->longPress('preview-row-2')->tap('preview-row-2-item-1')->assertSee('Confirm Delete message')
        ->tap('Cancel')->assertSee('Goodbye')
        ->longPress('preview-row-1')->tap('Report')->tap('Confirm Report message')
        ->assertSee('Preview only · No report was sent.')->assertSee('Hello')
        ->longPress('preview-row-2')->tap('preview-row-2-item-1')->tap('Confirm Delete message')
        ->assertSee('Removed from this preview only.')->assertSee('Hello')->assertSee('Time Hello')
        ->assertDontSee('Goodbye')->assertDontSee('Time Goodbye');
    Http::assertSentCount(2);
    $preview->call('refreshPreview')->assertDontSee('Goodbye')->assertSee('Hello');
})->with(['ios', 'android']);

it('keeps sample taps, header actions, tap menus and gestures local', function (string $platform) {
    $snapshot = jumpPreviewSnapshot();
    $bar = jumpNavigationBar('Events', false);
    $bar['top_bar']['options']['actions'] = [['label' => 'Add', 'disabled' => true, 'sample_to' => 'preview_add_event']];
    $snapshot['screens'][0]['nodes'] = [
        $bar,
        ['type' => 'column', 'sample_to' => 'preview_save', 'children' => [['type' => 'text', 'attrs' => ['text' => 'Save']]]],
        ['type' => 'text', 'attrs' => ['text' => 'More'], 'sample_tap_menu' => [jumpRowAction('tap', 'Mute', 'preview_mute')]],
        ['type' => 'text', 'attrs' => ['text' => 'Hold'], 'sample_gestures' => ['long_press' => 'preview_reply', 'double_tap' => 'preview_like']],
        ['type' => 'column', 'sample_gestures' => ['swipe_left' => 'preview_pass'], 'children' => [['type' => 'column']]],
    ];
    $preview = liveJumpPreview(null, frames: Http::response($snapshot), platform: $platform);
    $preview->tap('Save')->assertSee('Preview only · Save. Nothing was sent.')
        ->tap('sn-action-0')->assertSee('Preview only · Add event. Nothing was sent.')
        ->tap('Mute')->assertSee('Preview only · Mute. Nothing was sent.')
        ->longPress('preview-gesture-1')->assertSee('Preview only · Reply. Nothing was sent.')
        ->call('previewGesture', (new SuperNativeControls($snapshot['screens'][0]))->revision, 1, 'double_tap')
        ->assertSee('Preview only · Like on')
        ->call('previewGesture', (new SuperNativeControls($snapshot['screens'][0]))->revision, 1, 'double_tap')
        ->assertSee('Preview only · Like off')
        ->dragEnd('preview-gesture-2', -100)->assertSee('Preview only · Pass. Nothing was sent.');
    Http::assertSentCount(2);
})->with(['ios', 'android']);

it('does not allow sample targets to navigate, run commands or write data', function (string $target) {
    $snapshot = jumpPreviewSnapshot();
    $snapshot['screens'][0]['nodes'][0]['sample_row_actions'] = [jumpRowAction('menu', 'Delete', $target)];
    SuperNativeRenderer::validate($snapshot);
})->with(['action:3', 'ix_foo', '/s2', 'preview_', "preview_do('x')", 'preview_'.str_repeat('a', 49)])
    ->throws(InvalidArgumentException::class);

it('ignores sample actions in live frames', function () {
    $frame = liveJumpScreen();
    $frame['screen']['nodes'][0]['sample_row_actions'] = [jumpRowAction('menu', 'Delete', 'preview_delete')];
    liveJumpPreview(Http::response($frame))->assertDontSee('Delete')
        ->call('go', 'sample:0000000000000000:0')->assertDontSee('Confirm Delete');
    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/action'));
});

it('invalidates pending sample confirmations when the designer replaces the screen', function () {
    $snapshot = jumpPreviewSnapshot();
    $snapshot['screens'][0]['nodes'][0]['sample_gestures'] = ['long_press' => 'preview_delete_event'];
    $replacement = $snapshot;
    $replacement['screens'][0]['nodes'][0]['attrs']['text'] = 'Changed event';
    $id = 'sample:'.(new SuperNativeControls($snapshot['screens'][0]))->revision.':0';
    liveJumpPreview(null, frames: Http::sequence()->push($snapshot)->push($replacement))
        ->longPress('preview-gesture-1')->assertSee('Confirm Delete event')
        ->call('refreshPreview')->assertSee('Changed event')->assertDontSee('Confirm Delete event')
        ->call('go', $id)->call('finishSample', $id, true)
        ->assertSee('Changed event')->assertDontSee('Confirm Delete event')->assertDontSee('Removed from this preview only.');
    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/action'));
});

test('Android can opt into system tabs on a new preview', function () {
    $snapshot = jumpPreviewSnapshot();
    $snapshot['android']['native_tabs'] = true;
    $snapshot['screens'][0]['tabs'] = [
        ['url' => '/s1', 'label' => 'Discover', 'icon' => 'explore'],
        ['url' => '/s2', 'label' => 'Matches', 'icon' => 'chat_bubble'],
    ];
    liveJumpPreview(Http::response([], 404), frames: Http::response($snapshot), platform: 'android')
        ->assertSee('Upcoming events')->assertElement('native_root_tabs');
});

it('renders the destination skeleton and ignores stale reads after quick back navigation', function (string $platform) {
    $bridge = Native::fakeBridge()->respondTo('AsyncTask.Dispatch', ['success' => true]);
    $preview = liveJumpPreview(Http::sequence()->push(liveJumpScreen())->push(liveJumpScreen('Old detail', 1))->push(liveJumpScreen('Fresh list')), platform: $platform);
    AsyncTask::clearFake();
    $preview->assertSee('Current events')->tap('View event')->assertMissingElement('activity_indicator')
        ->assertElement('column', fn ($node) => ($node['props']['ref'] ?? '') === 'live-skeleton')
        ->assertDontSee('Current events')->assertDontSee('Sample detail')->assertDontSee('Update event');
    $first = $bridge->callsTo('AsyncTask.Dispatch')[0]['params']['id'];
    $old = AsyncTaskRunner::invoke(unserialize(AsyncTaskTransport::readPayload($first)));
    $preview->call('go', 'back')->firePoll('refreshPreview')->assertDontSee('Sample list');
    $second = $bridge->callsTo('AsyncTask.Dispatch')[1]['params']['id'];
    $fresh = AsyncTaskRunner::invoke(unserialize(AsyncTaskTransport::readPayload($second)));
    $preview->emitNative(AsyncTaskFinished::class, ['id' => $second, 'result' => $fresh])
        ->assertSee('Fresh list')->assertMissingElement('activity_indicator')
        ->emitNative(AsyncTaskFinished::class, ['id' => $first, 'result' => $old])
        ->assertSee('Fresh list')->assertDontSee('Old detail');
})->with(['ios', 'android']);

it('highlights only declared parent tabs on nested preview screens', function () {
    $tabs = [['url' => '/s1'], ['url' => '/s2'], ['url' => '/s3']];
    foreach (['/s4' => '/s3', '/s5' => '/s2'] as $child => $parent) {
        $screen = ['tabs' => $tabs, 'active_tab' => $parent];
        expect(SuperNativeRenderer::activeTab($screen, $child))->toBe($parent)
            ->and(SuperNativeRenderer::activeTab($screen, '/s1'))->toBe('/s1');
    }
    expect(SuperNativeRenderer::activeTab(['tabs' => $tabs, 'active_tab' => '/s9'], '/s4'))->toBe('/s4');
});

test('a backgrounded preview suspends reads and resumes with its validator on the next tick', function (string $platform) {
    $tag = '"'.hash('sha256', 'one').'"';
    $frames = Http::sequence()->push(liveJumpSnapshot(), 200, ['ETag' => 'W/'.$tag])->push('', 304);
    $screen = liveJumpPreview(Http::response(liveJumpScreen()), frames: $frames, platform: $platform)
        ->emitNative(AppBackgrounded::class)->firePoll('refreshPreview')->firePoll('refreshPreview');
    expect(liveJumpRequests('relay'))->toHaveCount(1);
    $screen->emitNative(AppForegrounded::class, ['secondsAway' => 25])
        ->firePoll('refreshPreview')->assertSee('Current events');
    expect(liveJumpRequests('relay')[1]->header('If-None-Match'))->toBe([$tag])
        ->and(liveJumpRequests('live'))->toHaveCount(1);
})->with(['ios', 'android']);

test('idle heartbeats slow down but revoked grants still remove private data', function () {
    $tag = '"'.hash('sha256', 'one').'"';
    $frames = Http::sequence()->push(liveJumpSnapshot(), 200, ['ETag' => 'bad', 'X-Jump-Revision' => $tag])
        ->push('', 304)->push('', 304)->push('', 304)->pushStatus(410);
    $screen = liveJumpPreview(Http::response(liveJumpScreen()), frames: $frames)
        ->firePoll('refreshPreview')->firePoll('refreshPreview')->firePoll('refreshPreview');
    $this->travel(6)->seconds();
    $screen->firePoll('refreshPreview')->assertSee('Current events');
    expect(liveJumpRequests('relay'))->toHaveCount(4)
        ->and(liveJumpRequests('relay')[1]->header('If-None-Match'))->toBe([$tag]);
    $this->travel(4)->seconds();
    $screen->firePoll('refreshPreview')->assertSee('ended.')->assertDontSee('Current events');
});

test('transient relay outages back off and preserve the paired grant', function (int $status, int $seconds) {
    $frames = Http::sequence()->push(liveJumpSnapshot())->pushStatus($status)->push('', 304);
    $screen = liveJumpPreview(Http::response(liveJumpScreen()), frames: $frames)
        ->firePoll('refreshPreview')->assertSee('Reconnecting…')->firePoll('refreshPreview')->assertSee('Current events');
    expect(liveJumpRequests('relay'))->toHaveCount(2);
    $this->travel($seconds)->seconds();
    $screen->firePoll('refreshPreview')->assertDontSee('Reconnecting…')->assertSee('Current events');
    expect(liveJumpRequests('relay'))->toHaveCount(3)->and(liveJumpRequests('live'))->toHaveCount(1);
})->with([[503, 2], [429, 60]]);

test('a transient live read backs off and recovers without writes or sample content', function (int $status) {
    $frames = Http::sequence()->push(liveJumpSnapshot(), 200, ['ETag' => '"'.hash('sha256', 'one').'"'])
        ->push('', 304)->push('', 304)->push('', 304)->push('', 304);
    $screen = liveJumpPreview(Http::sequence()->pushStatus($status)->pushStatus($status)->push(liveJumpScreen('Recovered')), frames: $frames)
        ->firePoll('refreshPreview')->assertSee('Live data unavailable')->assertDontSee('Sample list');
    expect(liveJumpRequests('live'))->toHaveCount(1);
    $this->travel(10)->seconds();
    $screen->firePoll('refreshPreview')->assertSee('Live data unavailable');
    $this->travel(10)->seconds();
    $screen->firePoll('refreshPreview')->assertSee('Live data unavailable');
    expect(liveJumpRequests('live'))->toHaveCount(2);
    $this->travel(10)->seconds();
    $screen->firePoll('refreshPreview')->assertSee('Recovered');
    expect(liveJumpRequests('live'))->toHaveCount(3)->and(liveJumpRequests())->toBeEmpty();
})->with([502, 503, 504]);

test('a peer version change waits for an open draft to close then refreshes once', function (int $status) {
    $headers = fn ($id) => ['ETag' => '"'.hash('sha256', 'one').'"', 'X-Jump-Data-Version' => str_repeat($id, 32)];
    $frames = Http::sequence()->push(liveJumpSnapshot(), 200, $headers('a'))
        ->push($status === 304 ? '' : liveJumpSnapshot(), $status, $headers('b'))
        ->push('', 304, $headers('b'))->push('', 304, $headers('b'));
    $screen = liveJumpPreview(Http::sequence()->push(liveJumpScreen())->push(liveJumpScreen('Peer updated')), frames: $frames)
        ->tap('Update event')->input('live-field-0', 'Evening swim')->firePoll('refreshPreview')
        ->tap('Review changes')->assertSee('Evening swim');
    expect(liveJumpRequests('live'))->toHaveCount(1);
    $screen->call('closeLive')->firePoll('refreshPreview')->assertSee('Peer updated')->firePoll('refreshPreview');
    expect(liveJumpRequests('live'))->toHaveCount(2)->and(liveJumpRequests())->toBeEmpty();
})->with([304, 200]);

test('peer changes wait while typing inline before the review opens and resume after saving', function () {
    $frame = liveJumpScreen('Morning');
    $frame['screen']['nodes'][] = ['type' => 'text', 'attrs' => ['text' => 'Event name'],
        'control' => ['id' => 8, 'kind' => 'input', 'limit' => 80, 'group' => substr(hash('sha256', 'form.title'), 0, 16)]];
    $version = fn ($id) => ['X-Jump-Data-Version' => str_repeat($id, 32)];
    $frames = Http::sequence()->push(liveJumpSnapshot(), 200, $version('a'))
        ->push('', 304, $version('b'))->push('', 304, $version('c'));
    liveJumpPreview(Http::sequence()->push($frame)->push($frame)->push(liveJumpScreen('Another update')), frames: $frames)
        ->input('preview-8', 'Evening swim')->firePoll('refreshPreview')
        ->assertSee('Morning')->tap('Update event')->tap('Review changes')->assertSee('Evening swim')
        ->tap('Send')->wait()->firePoll('refreshPreview')->assertSee('Another update');
    expect(liveJumpRequests('live'))->toHaveCount(3)->and(liveJumpRequests())->toHaveCount(1);
});

it('submits only trusted playground quick actions with inline values once', function (bool $playground, bool $direct, bool $composer) {
    $frame = liveJumpScreen();
    $frame['actions'][0]['method'] = 'POST';
    $frame['actions'][0]['direct'] = $direct;
    $frame['actions'][0]['fields'] = $composer ? [$frame['actions'][0]['fields'][0]] : [];
    $frame['screen']['nodes'][] = ['type' => 'text', 'attrs' => ['text' => 'Message'],
        'control' => ['id' => 8, 'kind' => 'input', 'limit' => 80, 'group' => substr(hash('sha256', 'form.title'), 0, 16)]];
    $preview = liveJumpPreview(Http::response($frame), frames: Http::response([...liveJumpSnapshot(), 'playground' => $playground]));
    if ($composer) {
        $preview->input('preview-8', 'See you soon');
    }
    $preview->tap('Update event');
    $writes = liveJumpRequests();
    if ($playground && $direct) {
        expect($writes)->toHaveCount(1)->and((array) $writes[0]['values'])->toBe($composer ? ['title' => 'See you soon'] : []);
        $preview->assertDontSee('Review changes')->assertDontSee('This will change real data in the app.');
    } else {
        expect($writes)->toBeEmpty();
    }
})->with([[true, true, true], [true, true, false], [false, true, true], [true, false, false]]);

it('animates a full-screen reveal after a successful action only once', function (string $platform) {
    $deck = liveJumpScreen('Deck');
    $deck['actions'][0] = array_replace($deck['actions'][0], ['direct' => true, 'fields' => [], 'method' => 'POST']);
    $panel = $deck;
    $deck['screen']['tabs'] = [['url' => '/s1', 'label' => 'Explore'], ['url' => '/s2', 'label' => 'Contacts']];
    $panel['screen']['nodes'][0]['attrs']['text'] = 'Celebration';
    $panel['screen']['nodes'][] = ['type' => 'row', 'motion' => ['animate-duration' => 880, 'animate-loop' => true, 'scale' => 1.12], 'children' => [['type' => 'text', 'attrs' => ['text' => 'Heart']]]];
    $reads = Http::sequence()->push($deck)->push($panel)->push($panel)->push($deck)->push($deck);
    $preview = liveJumpPreview($reads, frames: Http::response([...liveJumpSnapshot(), 'playground' => true]), platform: $platform);
    $preview->assertSee('Deck')->tap('Update event')->assertSee('Celebration')
        ->assertNativeCalled('NativeUI.Transition.Set', fn ($params) => $params['type'] === 'scale_from_center');
    $preview->call('refreshLive')->tap('Update event')->assertSee('Deck')->tap('Update event');
    expect(array_column(array_column($preview->callsTo('NativeUI.Transition.Set'), 'params'), 'type'))->toBe(['scale_from_center', 'fade']);
})->with(['ios', 'android']);

it('loads imported rows on the initial relay without a revision header', function (string $platform) {
    $data = jumpPreviewSnapshot();
    $title = str_repeat('a', 16);
    $body = str_repeat('b', 16);
    $data['draft_scope'] = bin2hex(random_bytes(32));
    $data['library'] = ['keys' => [$title, $body], 'title' => $title, 'body' => $body, 'rows' => [[$title => 'First', $body => 'One'], [$title => 'Second', $body => 'Two']]];
    $card = &$data['screens'][0]['nodes'][1];
    $card['preview'] = 'repeat';
    $card['children'][0]['bindings'] = ['text' => $title];
    foreach ([$title, $body] as $i => $key) {
        $data['screens'][1]['nodes'][] = ['type' => 'text', 'attrs' => ['text' => 'Local'], 'control' => ['id' => $i + 1, 'kind' => 'input', 'type' => 'text', 'group' => $key, 'draft' => $key, 'initial' => '', 'limit' => 100, 'secure' => false, 'multiline' => false]];
    }
    Http::fake([
        JUMP_PREVIEW_API.'/claim' => Http::response(['token' => str_repeat('f', 64), 'expires_at' => now()->addMinutes(20)->toIso8601String()]),
        JUMP_PREVIEW_API.'/relay' => Http::response($data),
        '*' => Http::response('', 404),
    ]);
    scanJumpPreview(str_repeat('c', 64), $platform)->assertSee('Second')->tap('Second');
    expect(SuperNativeDrafts::restore($data)[$title])->toBe('Second');
})->with(['ios', 'android']);

it('navigates captured pager states only for a new valid page', function (string $platform) {
    $snapshot = jumpPreviewSnapshot();
    $snapshot['screens'][0]['nodes'][] = [
        'type' => 'column',
        'pager' => ['pages' => ['/s1', '/s2'], 'page' => 0, 'horizontal' => true],
        'children' => [['type' => 'column'], ['type' => 'column']],
    ];
    liveJumpPreview(null, frames: Http::response($snapshot), platform: $platform)
        ->call('importedPage', -1)->assertSee('Upcoming events')
        ->call('importedPage', 0)->assertSee('Upcoming events')
        ->call('importedPage', 1)->assertSee('Morning swim')
        ->call('importedPage', 0)->assertSee('Morning swim');
})->with(['ios', 'android']);

it('checks each imported native handler', function (string $platform) {
    $dir = getenv('SN_CURBSHOT_QA');
    $s = json_decode(file_get_contents("$dir/snapshot.json"), true, 64, JSON_THROW_ON_ERROR);
    $s['draft_scope'] = bin2hex(random_bytes(32));
    $p = liveJumpPreview(null, frames: Http::response($s), platform: $platform);
    $results = (require base_path('tests/Support/VerifyImportedControls.php'))($p, $s, json_decode(file_get_contents("$dir/supernative.json"), true), $platform, $dir);
    LocalNotifications::shouldReceive('requestPermission')->once();
    foreach (json_decode(file_get_contents("$dir/review.json"), true)['controls'] as $r) {
        $i = array_search($r['screen'], ['onboarding', 'intro-2', 'intro-3', 'intro-4'], true);
        if ($i === false) {
            continue;
        }
        $ref = new ReflectionProperty($p->instance(), 'current');
        $ref->setValue($p->instance(), $s['screens'][$i]['path']);
        $p->call('go', $s['screens'][$i]['path']);
        if ($r['event'] === 'on_page_change') {
            $target = ($i + 1) % 4;
            $p->call('importedPage', $target);
        } elseif ($r['label'] === 'Enable notifications') {
            if ($i !== 3) {
                continue;
            }
            $p->tap('preview-42');
            $target = $i;
        } else {
            $target = match ($r['label']) {
                'Continue' => $i + 1,'Back' => $i - 1,'Create your shop' => 4,'I already have a shop' => 5
            };
            $p->tap($r['label']);
        }
        $results[$r['id']] = $ref->getValue($p->instance()) === $s['screens'][$target]['path'] ? 'passed' : 'failed';
    }
    file_put_contents($dir.'/'.$platform.'-controls.json', json_encode(['snapshot' => hash_file('sha256', "$dir/snapshot.json"), 'controlResults' => $results], JSON_THROW_ON_ERROR));
    expect($results)->not->toBeEmpty()->not->toContain('failed');
})->with(['ios', 'android'])->skip(! getenv('SN_CURBSHOT_QA'),'Requires local Curbshot captures');

test('imported native controls use the project palette until the preview ends', function (string $platform) {
    $shell = \Native\Mobile\UI\Theme::all();
    $data = jumpPreviewSnapshot();
    $data['theme'] = [
        'light' => ['primary' => '#FED123', 'outline' => '#986543', 'on-surface' => '#FFFFFF'],
        'dark' => ['primary' => '#ABC123', 'outline' => '#875432', 'on-surface' => '#EEEEEE'],
        'fonts' => ['default' => 'untrusted'],
    ];
    $data['screens'][0]['native_frames'][$platform] = ['type' => 'column', 'children' => [
        ['type' => 'outlined_text_input', 'props' => ['placeholder' => 'Email']],
        ['type' => 'button', 'props' => ['variant' => 'ghost', 'label' => 'Next'], 'to' => '/s2'],
    ]];
    $frames = Http::sequence()->push($data)->push('', 410);
    $preview = liveJumpPreview(Http::response([]), frames: $frames, platform: $platform);
    $preview->assertNativeCalled('NativeUI.Theme.Set', fn ($p) => $p['light']['primary'] === '#FED123'
        && $p['dark']['outline'] === '#875432' && $p['light']['on-surface'] === '#FFFFFF'
        && ($p['fonts'] ?? []) === ($shell['fonts'] ?? []));
    expect(\Native\Mobile\UI\Theme::all())->toBe($shell);
    $preview->firePoll('refreshPreview')->assertNativeCalled('NativeUI.Theme.Set', fn ($p) => $p === $shell);
})->with(['ios', 'android']);

it('prefetches a deferred destination once and uses the cache on return', function (string $platform) {
    $bridge = Native::fakeBridge()->respondTo('AsyncTask.Dispatch', ['success' => true]);
    AsyncTask::clearFake();
    $frame = jumpPreviewSnapshot();
    $frame['paged'] = true;
    $frame['screens'][0]['revision'] = hash('sha256', 'list');
    $frame['screens'][1]['revision'] = hash('sha256', 'detail');
    $detail = $frame['screens'][1];
    $frame['screens'][1]['nodes'] = [];
    $frame['screens'][1]['deferred'] = true;
    $tag = '"'.str_repeat('e', 64).'"';
    Http::fake([
        JUMP_PREVIEW_API.'/claim' => Http::response(['token' => str_repeat('f', 64), 'expires_at' => now()->addMinutes(20)->toIso8601String()]),
        JUMP_PREVIEW_API.'/relay' => fn (Request $request) => $request->hasHeader('X-Jump-Page', '/s2')
            ? Http::response($detail)
            : Http::response($frame, 200, ['ETag' => $tag]),
        '*' => Http::response('', 404),
    ]);
    $preview = scanJumpPreview(str_repeat('c', 64), $platform)->assertSee('Upcoming events');
    $id = $bridge->callsTo('AsyncTask.Dispatch')[0]['params']['id'];
    $result = AsyncTaskRunner::invoke(unserialize(AsyncTaskTransport::readPayload($id)));
    $preview->tap('View event')->assertElement('column', fn ($node) => ($node['props']['ref'] ?? '') === 'live-skeleton')
        ->emitNative(AsyncTaskFinished::class, ['id' => $id, 'result' => $result])
        ->assertSee('Morning swim')->tap('Return to list')->assertSee('Upcoming events')
        ->tap('View event')->assertSee('Morning swim');
    expect($bridge->callsTo('AsyncTask.Dispatch'))->toHaveCount(1);
    Http::assertSent(fn (Request $request) => $request->hasHeader('X-Jump-Page', '/s2') && $request->hasHeader('If-Match', $tag));
})->with(['ios', 'android']);

it('bounds the page cache and invalidates edited destinations', function () {
    $cache = new App\Support\SuperNativePages;
    $index = jumpPreviewSnapshot();
    $index['screens'] = array_map(fn ($i) => ['path' => '/s'.$i, 'name' => 'Page', 'nodes' => [], 'tabs' => [], 'revision' => hash('sha256', (string) $i)], range(1, 12));
    $snapshot = $cache->merge($index, null);
    $cache->trim($snapshot, '/s1', '/s2');
    expect(array_column($snapshot['screens'], 'deferred'))->toHaveCount(4);
    foreach ($index['screens'] as &$page) {
        $page['deferred'] = true;
    }
    unset($page);
    $index['screens'][1]['revision'] = hash('sha256', 'updated');
    $fresh = $cache->merge($index, $snapshot);
    expect(isset($fresh['screens'][0]['deferred']))->toBeFalse()
        ->and($fresh['screens'][1]['deferred'])->toBeTrue();
    expect(fn () => $cache->install($fresh, '/s2', $snapshot['screens'][1]))->toThrow(InvalidArgumentException::class);
});

it('uses local model definitions before the editor loads without exposing them in live previews', function () {
    $key = str_repeat('a', 16);
    $data = ['draft_scope' => bin2hex(random_bytes(32)), 'screens' => [],
        'models' => [[['id' => 1, 'kind' => 'input', 'type' => 'text', 'group' => $key, 'draft' => $key, 'initial' => 'Sample', 'limit' => 100, 'secure' => false, 'multiline' => false]]]];
    expect(SuperNativeDrafts::restore($data))->toBe([$key => 'Sample'])
        ->and(SuperNativeDrafts::restore(['live' => true] + $data))->toBe([])
        ->and(SuperNativeDrafts::restore(['auth' => true] + $data))->toBe([]);
});

it('updates value labels and timed text from shared local properties', function () {
    $controls = new SuperNativeControls(['path' => '/s1', 'nodes' => []], ['drafts' => [
        'size' => 48, 'style' => 'Pop', 'body' => 'One two three four five six seven eight nine ten', 'speed' => 60,
    ]]);
    expect($controls->style(['text' => '[value] pt'], ['value' => 'size'])['text'])->toBe('48 pt')
        ->and($controls->style([], ['text' => 'body', 'animation' => 'style'], 1)['text'])->toBe('two')
        ->and($controls->style([], ['adapter' => 'scrolling-text', 'text' => 'body', 'scroll' => 'speed'], 1)['text'])->toStartWith('three four');
});

it('lets the preview switch native appearance without changing the source palette', function (string $platform) {
    $snapshot = jumpPreviewSnapshot();
    $snapshot['appearance'] = 'dark';
    $preview = liveJumpPreview(null, frames: Http::response($snapshot), platform: $platform);
    foreach (['Light', 'Dark', 'System'] as $mode) {
        $preview->emitNative(ShakeDetected::class)->assertSee($mode)->tap($mode)->assertDontSee('Comment');
        expect((new ReflectionProperty($preview->instance(), 'appearanceOverride'))->getValue($preview->instance()))->toBe(strtolower($mode));
    }
})->with(['ios', 'android']);

it('isolates simulated playback and restores the exact removed row', function () {
    $buttons = fn ($op) => ['type' => 'pressable', 'preview' => $op, 'children' => []];
    $nodes = [$buttons('play'), ['type' => 'row', 'children' => [
        ['type' => 'text', 'attrs' => ['text' => 'Caption']], $buttons('hide-row'),
    ]], $buttons('external-code')];
    expect(\App\Support\ImportedPlugins::actions($nodes))->toBe(['play', 'hide-row']);
    $view = \App\Support\ImportedPlugins::decorate($nodes, ['playing' => true, 'hidden' => [1 => true]]);
    expect($view[0]['children'][0]['attrs']['text'])->toBe('Pause')
        ->and($view[1]['children'])->toHaveCount(1)
        ->and($view[1]['children'][0]['pluginIndex'])->toBe(1)
        ->and($view[1]['children'][0]['children'][0]['attrs']['text'])->toBe('Undo removal')
        ->and(\App\Support\ImportedPlugins::decorate($nodes, [])[1]['children'][0]['attrs']['text'])->toBe('Caption');
});

it('fills the whole framed multiline editor and keeps typed text in the local preview', function (string $platform) {
    $data = jumpPreviewSnapshot();
    $data['draft_scope'] = bin2hex(random_bytes(32));
    $key = str_repeat('a', 16);
    $field = ['type' => 'text', 'attrs' => ['text' => '', 'class' => 'opacity-60 flex-1 text-theme-on-surface'],
        'control' => ['kind' => 'input', 'id' => 20, 'draft' => $key, 'group' => $key, 'initial' => '', 'limit' => 2000, 'multiline' => true]];
    $data['screens'][0]['nodes'][] = ['type' => 'row', 'attrs' => ['class' => 'w-full p-3 h-44 items-center'], 'children' => [$field]];
    $data['screens'][0]['nodes'][] = ['type' => 'text', 'attrs' => ['text' => 'Sample'], 'bindings' => ['text' => $key]];
    $preview = liveJumpPreview(null, frames: Http::response($data), platform: $platform);
    $preview->assertElement('bare_text_input', fn ($n) => ($n['props']['fills_height'] ?? false))
        ->input('preview-20', "First line\nSecond line")->assertSee('Second line');
    expect(SuperNativeDrafts::restore($data)[$key])->toBe("First line\nSecond line");
})->with(['ios','android']);

it('keeps record actions beside the tap target inside each spaced card', function () {
    $node = ['type' => 'pressable', 'preview' => 'repeat', 'attrs' => ['class' => 'w-full p-4 bg-theme-surface rounded-[20] items-stretch'],
        'children' => [['type' => 'icon', 'attrs' => ['name' => 'more_horiz']]]];
    $cards = \App\Support\SuperNativeLibrary::expand([$node], ['library' => ['rows' => [[], []]]], []);
    expect($cards[0]['attrs']['class'])->toContain('bg-theme-surface', 'rounded-[20]', 'mb-3')
        ->and($cards[1]['attrs']['class'])->not->toContain('mb-3')
        ->and(array_column($cards[0]['children'], 'type'))->toBe(['pressable', 'record_menu'])
        ->and($cards[0]['children'][0]['children'])->toBe([]);
});

test('workspace controls use the validated project tint and release it on exit', function (string $platform) {
    $shell = \Native\Mobile\UI\Theme::all();
    $data = jumpPreviewSnapshot();
    $data['designControls'] = true;
    $data['theme']['light']['primary'] = '#175844';
    $frames = Http::sequence()->push($data)->push('', 410);
    $preview = liveJumpPreview(Http::response([]), frames: $frames, platform: $platform);
    $preview->assertNativeCalled('NativeUI.Theme.Set', fn ($p) => $p['light']['primary'] === '#175844');
    $preview->firePoll('refreshPreview')->assertNativeCalled('NativeUI.Theme.Set', fn ($p) => $p === $shell);
})->with(['ios', 'android']);

test('native feedback is opt in and ignores invalid and repeated destinations', function (string $mode, int $count) {
    $preview = feedbackPreview(Http::response(), Http::response(jumpPreviewSnapshot() + ['tapFeedback' => $mode]));
    $preview->call('go', '/s2')->call('go', '/missing')
        ->assertNativeCalledTimes('Device.Vibrate', $count);
})->with([['navigation', 1], ['navigationAndSaves', 1], ['off', 0], ['unknown', 0]]);

test('live save feedback waits for a confirmed successful write', function (string $platform) {
    $snapshot = liveJumpSnapshot() + ['tapFeedback' => 'navigationAndSaves', 'saveNotice' => 'alert'];
    $preview = liveJumpPreview(Http::response(liveJumpScreen()), frames: Http::response($snapshot), platform: $platform)
        ->call('go', 'action:24')
        ->assertNativeNotCalled('Device.Vibrate')->assertNativeNotCalled('Dialog.Alert');
    $preview->tap('Delete')->wait()->assertNativeCalledTimes('Device.Vibrate', 1)
        ->assertNativeCalled('Dialog.Alert', fn ($alert) => $alert['title'] === 'Saved');
})->with(['ios', 'android']);

it('shows and dismisses a themed save alert after success', function (string $platform, string $style) {
    $snapshot = liveJumpSnapshot() + ['saveNotice' => 'alert', 'alertStyle' => $style];
    liveJumpPreview(Http::response(liveJumpScreen()), frames: Http::response($snapshot), platform: $platform)
        ->call('go', 'action:24')->assertDontSee('Your changes were saved.')
        ->tap('Delete')->wait()->assertNativeNotCalled('Dialog.Alert')
        ->assertSee('Your changes were saved.')->tap('OK')->assertDontSee('Your changes were saved.');
})->with(['ios', 'android'])->with(['app', 'accent']);

it('restores app tabs after leaving a screen with a classic override', function () {
    $snapshot = jumpPreviewSnapshot();
    $snapshot['ios'] = ['tab_bar' => 'glass'];
    $snapshot['screens'][0]['designOverrides'] = ['ios' => ['tab_bar' => 'solid'], 'home' => '/s2'];
    $snapshot['screens'][0]['tabs'] = $snapshot['screens'][1]['tabs'] = [
        ['url' => '/s1', 'label' => 'Events', 'icon' => 'home', 'ios' => 'house.fill'],
        ['url' => '/s2', 'label' => 'Details', 'icon' => 'star', 'ios' => 'star.fill'],
    ];
    $preview = liveJumpPreview(Http::sequence(), frames: Http::response($snapshot), platform: 'ios');
    $preview->assertMissingElement('native_root_tabs')->tap('Details')
        ->assertElement('native_root_tabs')->tap('sn-s1')->assertMissingElement('native_root_tabs');
});
