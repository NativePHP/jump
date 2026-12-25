<?php

use App\Support\SuperNativeRenderer;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Native\Mobile\Edge\Transition;
use Native\Mobile\Events\Async\AsyncTaskFinished;
use Native\Mobile\Support\AsyncTaskRunner;
use Native\Mobile\Support\AsyncTaskTransport;
use Native\Mobile\Testing\Native;
use Native\Mobile\Testing\TestableComponent;

function previewTransitionsData(): array
{
    $screen = static fn ($path, $title, $to) => [
        'path' => $path,
        'name' => $title,
        'nodes' => [
            ['type' => 'row', 'top_bar' => ['title' => $title, 'back' => $to === 'back', 'display_mode' => 'inline', 'actions' => []]],
            ['type' => 'pressable', 'to' => $to, 'children' => [['type' => 'text', 'attrs' => ['text' => $to === 'back' ? 'Close' : 'Open']]]],
        ],
    ];

    return [
        'version' => 1, 'home' => '/s1',
        'screens' => [$screen('/s1', 'Trips', '/s2'), $screen('/s2', 'Trail', 'back')],
    ];
}

function previewTransitions(array $data, string $platform = 'ios', ?array $visits = null, mixed $live = null): TestableComponent
{
    $api = 'https://app.supernative.app/jump';
    $frames = Http::sequence()->push($data, 200, ['ETag' => '"'.str_repeat('a', 64).'"']);
    foreach ($visits ?? [] as $visit) {
        $frames->push('', 304, ['X-Jump-Navigation' => json_encode($visit, JSON_THROW_ON_ERROR)]);
    }
    Http::preventStrayRequests();
    Http::fake([
        $api.'/claim' => Http::response(['token' => str_repeat('b', 64), 'expires_at' => now()->addMinutes(10)->toIso8601String()]),
        $api.'/relay' => $frames,
        $api.'/live' => $live ?? Http::response('', 404),
    ]);
    app()->instance('jump.pending-supernative', str_repeat('A', 64));

    return Native::visit('/supernative', platform: $platform);
}

it('sends every per-link transition to the native bridge even between two title bars', function (string $name) {
    $data = previewTransitionsData();
    $data['screens'][0]['nodes'][1]['transition'] = $name;
    $data['screens'][1]['enter'] = 'slide_from_bottom';
    $data['screens'][1]['exit'] = 'slide_to_bottom';

    $preview = previewTransitions($data)
        ->assertNavTitle('Trips')
        ->assertNativeNotCalled('NativeUI.Transition.Set')
        ->tap('Open')->assertNavTitle('Trail')
        ->assertNativeCalled('NativeUI.Transition.Set', fn ($params) => $params === ['type' => $name])
        ->pressBack()->assertNavTitle('Trips')
        ->assertNativeCalled('NativeUI.Transition.Set', fn ($params) => $params === ['type' => 'slide_to_bottom'])
        ->assertNativeCalledTimes('NativeUI.Transition.Set', 2);
    expect($preview->tree()['props']['current_uri'])->toBe('/supernative');
})->with(array_column(Transition::cases(), 'value'));

it('uses screen defaults, native Back override and per-button exit independently', function () {
    $data = previewTransitionsData();
    $data['screens'][1] += ['enter' => 'scale_from_center', 'exit' => 'slide_from_left', 'back_transition' => 'none'];
    $data['screens'][1]['nodes'][1]['transition'] = 'fade_from_bottom';
    previewTransitions($data, 'android')
        ->tap('Open')
        ->assertNativeCalled('NativeUI.Transition.Set', fn ($p) => $p['type'] === 'scale_from_center')
        ->pressBack()
        ->assertNativeCalled('NativeUI.Transition.Set', fn ($p) => $p['type'] === 'none')
        ->tap('Open')->tap('Close')
        ->assertNativeCalled('NativeUI.Transition.Set', fn ($p) => $p['type'] === 'fade_from_bottom')
        ->assertNativeCalledTimes('NativeUI.Transition.Set', 4);
});

it('uses paired photos before a screen default and after a chosen action', function () {
    $data = previewTransitionsData();
    $photo = ['type' => 'image', 'attrs' => ['src' => 'https://images.unsplash.com/mountain'], 'motion' => ['ref' => 'sn-photo-place']];
    $data['screens'][0]['nodes'][1]['children'][] = $photo;
    $data['screens'][1]['nodes'][] = $photo;
    $data['screens'][1]['enter'] = 'fade';
    $data['screens'][1]['nodes'][1]['transition'] = 'parallax_push';
    previewTransitions($data)->tap('Open')
        ->assertNativeCalled('NativeUI.Transition.Set', fn ($p) => $p['type'] === 'morph')
        ->tap('Close')->assertNativeCalled('NativeUI.Transition.Set', fn ($p) => $p['type'] === 'parallax_push');
});

it('binds a transition to the gesture that opened the page', function () {
    $data = previewTransitionsData();
    $data['screens'][0]['nodes'][] = ['type' => 'text', 'attrs' => ['text' => 'Hold me'], 'gestures' => ['long_press' => '/s2'], 'transition' => 'fade_from_bottom'];
    previewTransitions($data)->longPress('preview-gesture-1')->assertNavTitle('Trail')
        ->assertNativeCalled('NativeUI.Transition.Set', fn ($p) => $p['type'] === 'fade_from_bottom');
});

it('inherits a normal push and Back when both screens are unconfigured', function () {
    previewTransitions(previewTransitionsData())
        ->tap('Open')->assertNativeCalled('NativeUI.Transition.Set', fn ($p) => $p['type'] === 'slide_from_right')
        ->pressBack()->assertNativeCalled('NativeUI.Transition.Set', fn ($p) => $p['type'] === 'slide_from_left');
});

it('honors tab overrides and defaults on a native tab bar', function () {
    $data = previewTransitionsData();
    $data['ios']['tab_bar'] = 'glass';
    $data['screens'][0]['tabs'] = $data['screens'][1]['tabs'] = [
        ['url' => '/s1', 'label' => 'All trips', 'transition' => 'none'],
        ['url' => '/s2', 'label' => 'This trail'],
    ];
    previewTransitions($data)->assertHasTab('All trips')
        ->tap('sn-s2')->assertTabActive('This trail')->assertNativeCalled('NativeUI.Transition.Set', fn ($p) => $p['type'] === 'fade')
        ->tap('sn-s1')->assertTabActive('All trips')->assertNativeCalled('NativeUI.Transition.Set', fn ($p) => $p['type'] === 'none');
});

it('uses the tapped title bar action and the confirmed swipe action', function () {
    $data = previewTransitionsData();
    $data['screens'][0]['nodes'][0]['top_bar']['actions'][] = ['label' => 'Map', 'to' => '/s2', 'transition' => 'fade'];
    $data['screens'][0]['nodes'][1]['row_actions'][] = [
        'group' => 'left', 'label' => 'Archive', 'target' => '/s2', 'transition' => 'scale_from_center',
        'confirm' => true, 'color' => '#3950C2', 'icon' => 'archive', 'placement' => 'top',
    ];
    previewTransitions($data)
        ->tap('Archive')->assertNativeNotCalled('NativeUI.Transition.Set')
        ->tap('Confirm Archive')->assertNavTitle('Trail')
        ->assertNativeCalled('NativeUI.Transition.Set', fn ($p) => $p['type'] === 'scale_from_center')
        ->pressBack()->press('sn-action-0')->assertNavTitle('Trail')
        ->assertNativeCalled('NativeUI.Transition.Set', fn ($p) => $p['type'] === 'fade');
});

it('animates to the destination before the live read and keeps failed reads out of the UI', function () {
    $bridge = Native::fakeBridge()->respondTo('AsyncTask.Dispatch', ['success' => true]);
    $data = previewTransitionsData();
    $data['live'] = true;
    $data['screens'][1]['enter'] = 'slide_from_bottom';
    $frame = fn ($index) => ['screen' => $data['screens'][$index], 'account' => 'Hiker', 'actions' => []];
    $reads = Http::sequence()->push($frame(0))->push($frame(1))->push('', 409);
    $preview = previewTransitions($data, live: $reads)
        ->tap('Open')->assertNavTitle('Trail')->assertMissingElement('activity_indicator')->assertDontSee('Close')
        ->assertNativeCalled('NativeUI.Transition.Set', fn ($p) => $p['type'] === 'slide_from_bottom');
    $complete = function ($index) use ($bridge, $preview) {
        $id = $bridge->callsTo('AsyncTask.Dispatch')[$index]['params']['id'];
        $result = AsyncTaskRunner::invoke(unserialize(AsyncTaskTransport::readPayload($id)));

        return $preview->emitNative(AsyncTaskFinished::class, ['id' => $id, 'result' => $result]);
    };
    $complete(0)->assertMissingElement('activity_indicator')->assertSee('Close')
        ->assertNativeCalledTimes('NativeUI.Transition.Set', 1)
        ->pressBack()->assertNavTitle('Trips')->assertMissingElement('activity_indicator');
    $complete(1)->assertSee('Live data unavailable')->assertDontSee('Open')->assertDontSee('Close');
});

it('only transitions when a relay moves the screen and validates its override', function () {
    $data = previewTransitionsData();
    $data['screens'][1]['exit'] = 'slide_to_bottom';
    $go = ['id' => (string) Str::uuid(), 'stack' => ['/s1', '/s2'], 'transition' => 'parallax_push'];
    $back = ['id' => (string) Str::uuid(), 'stack' => ['/s1']];
    $bad = ['id' => (string) Str::uuid(), 'stack' => ['/s1'], 'transition' => ['custom']];
    previewTransitions($data, visits: [$go, $go, $bad, $back])
        ->firePoll('refreshPreview')->assertNavTitle('Trail')
        ->assertNativeCalled('NativeUI.Transition.Set', fn ($p) => $p['type'] === 'parallax_push')
        ->firePoll('refreshPreview')->firePoll('refreshPreview')->assertNavTitle('Trail')
        ->assertNativeCalledTimes('NativeUI.Transition.Set', 1)
        ->firePoll('refreshPreview')->assertNavTitle('Trips')
        ->assertNativeCalled('NativeUI.Transition.Set', fn ($p) => $p['type'] === 'slide_to_bottom');
});

it('leaves the native bottom sheet in charge of both directions', function () {
    $data = previewTransitionsData();
    $data['screens'][1]['sheet'] = ['detents' => 'medium,large', 'permanent' => false];
    $data['screens'][1]['enter'] = 'fade';
    previewTransitions($data)->tap('Open')->assertElement('bottom_sheet')->pressBack()->assertNavTitle('Trips')
        ->assertNativeNotCalled('NativeUI.Transition.Set');
});

it('rejects transition names before constructing native callbacks', function (string $where) {
    $data = previewTransitionsData();
    data_set($data, 'screens.0.'.$where, "fade');go('back");
    SuperNativeRenderer::validate($data);
})->with(['enter', 'exit', 'back_transition', 'nodes.1.transition'])->throws(InvalidArgumentException::class);

it('patches only same-route local preview navigation for native chrome and survives regeneration', function (string $os, string $folder, string $path) {
    $build = sys_get_temp_dir().'/jump-transition-'.bin2hex(random_bytes(10));
    $file = $build.$path;
    $options = ['--platform' => $os, '--build-path' => $build];
    try {
        File::ensureDirectoryExists(dirname($file));
        File::copy(base_path('vendor/nativephp/mobile/resources/'.$folder.$path), $file);
        $this->artisan('native:jump-client:patch-shell', $options)->assertSuccessful();
        $patched = File::get($file);
        expect($patched)->toContain('nativeChromeContinuation = !jumpPreviewSwap && (', 'jumpPreviewSwap = update.isNav &&')
            ->and(substr_count($patched, '== "/supernative"'))->toBe(2);
        $this->artisan('native:jump-client:patch-shell', $options)->assertSuccessful();
        expect(File::get($file))->toBe($patched);
        // A core change must not leave Jump reporting support while suppressing swaps.
        $upstream = File::get(base_path('vendor/nativephp/mobile/resources/'.$folder.$path));
        File::put($file, str_replace('newRootType == "native_root_stack"', 'usesNewStack', $upstream));
        expect(fn () => $this->artisan('native:jump-client:patch-shell', $options)->run())
            ->toThrow(RuntimeException::class, 'check native chrome transition handling');
    } finally {
        File::deleteDirectory($build);
    }
})->with([
    ['ios', 'xcode', '/NativePHP/NativeRender/NativeElementBridge.swift'],
    ['android', 'androidstudio', '/app/src/main/java/com/nativephp/mobile/ui/nativerender/NativeElementBridge.kt'],
]);

it('keeps the visible photo in flight while a live screen loads its replacement', function () {
    $build = sys_get_temp_dir().'/jump-flight-'.bin2hex(random_bytes(10));
    $folder = '/NativePHP/NativeRender/';
    $files = ['HeroFlightStore.swift', 'HeroFlightOverlay.swift', 'NativeRootStackRenderer.swift', 'NodeHeroModifier.swift'];
    try {
        File::ensureDirectoryExists($build.$folder);
        foreach ($files as $file) {
            File::copy(base_path('vendor/nativephp/mobile/resources/xcode'.$folder.$file), $build.$folder.$file);
        }
        $options = ['--platform' => 'ios', '--build-path' => $build];
        $this->artisan('native:jump-client:patch-shell', $options)->assertSuccessful();
        $this->artisan('native:jump-client:patch-shell', $options)->assertSuccessful();
        $store = File::get($build.$folder.$files[0]);
        $view = File::get($build.$folder.$files[1]);
        expect(substr_count($store, 'NativeUIImageMorph.shared.onScreen(ref)'))->toBe(1)
            ->and($store)->toContain('ref.hasPrefix("sn-photo-")', 'jumpPhotos.removeValue(forKey: ref)', 'timedFromTakeOff || jumpPhoto != nil')
            ->and($store)->toContain('NativeUIImageMorph.shared.hide(Array(jumpPhotos.keys))', 'NativeUIImageMorph.shared.show([ref])')
            ->and(File::get($build.$folder.$files[2]))->toContain('if uri == "/supernative" && node.props', 'renderRoot(node, isRoot: isRoot)')
            ->and(substr_count($view, 'photo.image.resizable()'))->toBe(1)
            ->and(substr_count($view, 'flight.ref.hasPrefix("project-icon-")'))->toBe(1)
            ->and(substr_count(File::get($build.$folder.$files[3]), '.animation(nil, value: store.hidden.contains(ref))'))->toBe(1)
            ->and($view)->toContain('NodeView(node: flight.node)');
    } finally {
        File::deleteDirectory($build);
    }
});

it('keeps the preview contract aligned with the pinned mobile renderers', function () {
    $ios = File::get(base_path('vendor/nativephp/mobile/resources/xcode/NativePHP/NativeRender/ScreenTransitions.swift'));
    $android = File::get(base_path('vendor/nativephp/mobile/resources/androidstudio/app/src/main/java/com/nativephp/mobile/ui/nativerender/NativeUIRenderer.kt'));
    foreach (Transition::cases() as $case) {
        expect($ios)->toContain('case "'.$case->value.'"')
            ->and($android)->toContain('"'.$case->value.'" ->');
    }
    expect(File::get(base_path('vendor/nativephp/mobile-ui/resources/ios/NativeUITransitionFunctions.swift')))
        ->toContain('UIAccessibility.isReduceMotionEnabled');
});

it('waits for a nested menu leaf before applying its transition', function (string $platform) {
    $data = previewTransitionsData();
    $data['screens'][0]['nodes'][0]['top_bar']['options']['nested_actions'] = [['label' => 'More', 'items' => [
        ['label' => 'Maps', 'items' => [
            ['label' => 'Open map', 'to' => '/s2', 'transition' => 'fade_from_bottom'],
            ['label' => 'More options', 'disabled' => true],
            ['divider' => true],
            ['label' => 'Favorite', 'to' => '/s2'],
            ['label' => 'Archive', 'to' => '/s2'],
        ]],
    ]]];
    previewTransitions($data, $platform)
        ->tap('sn-action-0-0')->assertNativeNotCalled('NativeUI.Transition.Set')
        ->tap('Open map')->assertNavTitle('Trail')
        ->assertNativeCalled('NativeUI.Transition.Set', fn ($p) => $p['type'] === 'fade_from_bottom');
})->with(['ios', 'android']);
