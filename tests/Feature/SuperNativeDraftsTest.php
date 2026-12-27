<?php

use App\Support\SuperNativeControls;
use App\Support\SuperNativeDrafts;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;

it('restores only scoped preview controls and applies safe literal styles', function () {
    config(['cache.stores.file' => ['driver' => 'array'], 'cache.stores.preview_drafts' => ['driver' => 'array']]);
    $key = str_repeat('a', 16);
    $entry = ['kind' => 'input', 'group' => $key, 'id' => 1, 'limit' => 100, 'initial' => 'Start', 'draft' => $key];
    $screen = ['path' => '/s1', 'nodes' => [['type' => 'text', 'control' => $entry], ['type' => 'text', 'control' => ['id' => 2, 'group' => str_repeat('b', 16), 'draft' => str_repeat('c', 16), 'secure' => true] + $entry]]];
    $data = ['screens' => [$screen], 'draft_scope' => str_repeat('d', 64)];
    expect(SuperNativeDrafts::restore($data))->toBe([$key => 'Start']);
    $controls = new SuperNativeControls($screen);
    $controls->update($controls->revision, 1, 'My script', false);
    expect($controls->change(2))->toBe([]);
    SuperNativeDrafts::save($data, $controls->change(1));
    expect(SuperNativeDrafts::restore($data))->toBe([$key => 'My script'])
        ->and(SuperNativeDrafts::restore(['live' => true] + $data))->toBe([])
        ->and(SuperNativeDrafts::restore(['draft_scope' => str_repeat('e', 64)] + $data))->toBe([$key => 'Start']);
    $controls = new SuperNativeControls($screen, ['drafts' => SuperNativeDrafts::restore($data) + ['size' => 54, 'color' => '#FF6622', 'align' => 'Center', 'font' => 'Georgia']]);
    $links = ['text' => $key, 'size' => 'size', 'color' => 'color', 'align' => 'align', 'font' => 'font'];
    expect($controls->style(['class' => 'text-4xl text-white text-left', 'text' => 'Initial', 'text_parts' => ['bad']], $links))->toBe(['class' => 'text-[54] text-[#FF6622] text-center', 'text' => 'My script'])
        ->and($controls->face($links))->toBe('Georgia-Bold');
});

it('keeps encrypted edits through framework cache clears and expires them after 30 days', function () {
    $path = sys_get_temp_dir().'/jump-drafts-'.bin2hex(random_bytes(8));
    config(['cache.stores.file' => ['driver' => 'array'], 'cache.stores.preview_drafts.path' => $path]);
    $field = str_repeat('a', 16);
    $control = ['kind' => 'input', 'group' => $field, 'id' => 1, 'limit' => 100, 'initial' => 'Start', 'draft' => $field];
    $data = ['screens' => [['path' => '/s1', 'nodes' => [['type' => 'text', 'control' => $control]]]], 'draft_scope' => bin2hex(random_bytes(32))];
    $key = 'sn:import:'.$data['draft_scope'];
    try {
        $old = Cache::store('file');
        $old->put($key, encrypt(json_encode([$field => 'Old draft']), false), 3600);
        expect(SuperNativeDrafts::restore($data)[$field])->toBe('Old draft');
        SuperNativeDrafts::save($data, [$field => 'New draft']);
        expect($old->has($key))->toBeFalse();
        $old->flush();
        Cache::forgetDriver('preview_drafts');
        expect(Cache::store('preview_drafts')->get($key))->not->toContain('New draft')
            ->and(SuperNativeDrafts::restore($data)[$field])->toBe('New draft');
        $this->travel(31)->days();
        expect(SuperNativeDrafts::restore($data)[$field])->toBe('Start');
    } finally {
        File::deleteDirectory($path);
    }
});
