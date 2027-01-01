<?php

use App\Support\SuperNativeGestures;
use App\Support\SuperNativeMotion;
use App\Support\SuperNativeRenderer;
use Native\Mobile\Edge\CallbackRegistry;
use Native\Mobile\Edge\NativeElementCollector as Collector;

beforeEach(function () {
    $this->photo = ['type' => 'image', 'attrs' => ['src' => 'https://images.unsplash.com/mountain'], 'motion' => ['ref' => 'sn-photo-lake']];
    $this->motionPreview = [
        'version' => 1, 'theme' => ['light' => ['primary' => '#E64066'], 'dark' => ['primary' => '#FA98AC']],
        'home' => '/s1', 'screens' => [
            ['path' => '/s1', 'nodes' => [['type' => 'pressable', 'to' => '/s2', 'motion' => [
                'press-scale' => 0.95, 'press-opacity' => 0.7, 'press-translate-y' => 2,
                'animate-duration' => 1200, 'animate-loop' => true, 'animate-easing' => 'ease-out', 'scale' => 1.1,
            ], 'children' => [$this->photo]]]],
            ['path' => '/s2', 'nodes' => [$this->photo]],
        ],
    ];
});

it('keeps press feedback and pairs only matched photos on that route and its reverse', function () {
    $tree = Collector::capture(fn () => SuperNativeRenderer::render($this->motionPreview, '/s1'))->toArray(new CallbackRegistry);
    $button = $tree['children'][0];
    [$a, $b] = $this->motionPreview['screens'];
    expect($button['props']['press-scale'])->toEqual(0.95)
        ->and($button['props']['press-opacity'])->toEqual(0.7)
        ->and($button['props']['press-translate-y'])->toEqual(2)
        ->and($button['props']['animate-duration'])->toEqual(1200)
        ->and($button['props']['animate-loop'])->toBeTrue()
        ->and($button['children'][0]['props']['ref'])->toBe('sn-photo-lake')
        ->and(SuperNativeMotion::paired($a, $b, false))->toBeTrue()
        ->and(SuperNativeMotion::paired($b, $a, true))->toBeTrue()
        ->and(SuperNativeMotion::paired($b, $a, false))->toBeFalse()
        ->and(SuperNativeMotion::paired($a, $b + ['sharedPhoto' => 'Off'], false))->toBeFalse()
        ->and(SuperNativeMotion::paired($b, $a + ['sharedPhoto' => 'Off'], true))->toBeFalse();
    $b['nodes'][0]['motion']['ref'] = 'sn-photo-other';
    expect(SuperNativeMotion::paired($a, $b, false))->toBeFalse();
});

it('binds snap and trigger axes and multi-finger swipes while discarding stale actions', function () {
    $events = new SuperNativeGestures;
    $registry = new CallbackRegistry;
    $this->motionPreview['screens'][0]['nodes'] = array_map(fn ($drag) => [
        'type' => 'column', 'motion' => compact('drag'), 'children' => [['type' => 'column', 'children' => [['type' => 'text', 'attrs' => ['text' => 'Drag']]]]],
    ], [
        ['axis' => 'x', 'snap' => [-90, 0, 90]],
        ['axis' => 'y', 'trigger' => -72, 'to' => '/s2'],
        ['axis' => 'swipe', 'direction' => 'right', 'fingers' => 2, 'to' => 'back'],
    ]);
    $render = fn () => Collector::capture(fn () => SuperNativeRenderer::render($this->motionPreview, '/s1', gestures: $events))->toArray($registry);
    [$snap, $trigger, $swipe] = $render()['children'];
    expect($snap['props']['pan-x-snap'])->toBe('-90,0,90')
        ->and($snap['children'][0]['props']['translate-x_sv'])->toBe('__sv:'.$snap['props']['pan-x-id'])
        ->and($trigger['props']['pan-y-trigger'])->toEqual(-72)
        ->and($trigger['children'][0]['props']['translate-y_sv'])->toBe('__sv:'.$trigger['props']['pan-y-id'])
        ->and($swipe['props']['swipe-fingers'])->toEqual(2);
    [$revision, $id] = $registry->resolve($swipe['props']['on_swipe'])['args'];
    [$token, $target] = $registry->resolve($trigger['props']['on_trigger'])['args'];
    expect($events->motionDestination($token, $target, ''))->toBe('/s2')
        ->and($events->motionDestination($revision, $id, 'left'))->toBeNull()
        ->and($events->motionDestination($revision, $id, 'right'))->toBe('back')
        ->and($render()['children'][0]['props']['pan-x-id'])->toBe($snap['props']['pan-x-id']);
    $events->begin('changed', null);
    expect($events->motionDestination($revision, $id, 'right'))->toBeNull();
});

it('rejects untrusted motion attributes before native rendering', function () {
    foreach ([['_press' => 'stopPreview'], ['animate-easing' => 'bogus'], ['press-opacity' => -1], ['ref' => 'jump-camera'], ['drag' => ['axis' => 'y', 'trigger' => 12, 'to' => '/evil']], ['drag' => ['axis' => 'x', 'snap' => [20, 30]]]] as $motion) {
        $this->motionPreview['screens'][0]['nodes'] = [['type' => 'column', 'motion' => $motion, 'children' => [['type' => 'column']]]];
        expect(fn () => SuperNativeRenderer::validate($this->motionPreview))->toThrow(InvalidArgumentException::class);
    }
});

it('resolves sample trigger axes and discrete flicks to local commands only', function () {
    $events = new SuperNativeGestures;
    $registry = new CallbackRegistry;
    $this->motionPreview['screens'][0]['nodes'] = array_map(fn ($drag) => [
        'type' => 'column', 'sample_drag' => $drag, 'children' => [['type' => 'column']],
    ], [
        ['axis' => 'x', 'trigger' => -72, 'to' => 'preview_hide'],
        ['axis' => 'swipe', 'direction' => 'up', 'fingers' => 2, 'to' => 'preview_next'],
    ]);
    $tree = Collector::capture(fn () => SuperNativeRenderer::render($this->motionPreview, '/s1', gestures: $events))->toArray($registry);
    [$trigger, $swipe] = $tree['children'];
    [$rev, $id] = $registry->resolve($swipe['props']['on_swipe'])['args'];
    [$rev2, $id2] = $registry->resolve($trigger['props']['on_trigger'])['args'];
    expect($events->motionDestination($rev, $id, 'down'))->toBeNull();
    $events->samples->choose($events->motionDestination($rev, $id, 'up'));
    expect($events->samples->notice())->toContain('Next');
    $events->samples->choose($events->motionDestination($rev2, $id2, ''));
    expect($events->samples->notice())->toContain('Hide');
});

it('keeps both photo and heart loops on native image and row nodes', function () {
    $this->motionPreview['screens'][0]['nodes'] = [
        ['type' => 'image', 'attrs' => $this->photo['attrs'], 'motion' => ['animate-duration' => 2650, 'animate-loop' => true, 'translate-y' => -9, 'rotate' => 1.5]],
        ['type' => 'row', 'motion' => ['animate-duration' => 880, 'animate-loop' => true, 'scale' => 1.12], 'children' => [['type' => 'text', 'attrs' => ['text' => 'Heart']]]],
    ];
    $tree = Collector::capture(fn () => SuperNativeRenderer::render($this->motionPreview, '/s1'))->toArray(new CallbackRegistry);
    [$portrait,$heart] = $tree['children'];
    expect($portrait['props']['animate-loop'])->toBeTrue()
        ->and($portrait['props']['translate-y'])->toEqual(-9)
        ->and($heart['props']['animate-loop'])->toBeTrue()
        ->and($heart['props']['scale'])->toEqual(1.12);
});
