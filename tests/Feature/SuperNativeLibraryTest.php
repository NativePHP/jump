<?php

use App\Support\SuperNativeControls;
use App\Support\SuperNativeDrafts;
use App\Support\SuperNativeLibrary;

it('edits independent rows, persists the selection, handles empty state and isolates live sessions', function () {
    config(['cache.stores.file' => ['driver' => 'array'], 'cache.stores.preview_drafts' => ['driver' => 'array']]);
    $title = str_repeat('a', 16);
    $body = str_repeat('b', 16);
    $nodes = [];
    foreach ([$title, $body] as $i => $key) {
        $nodes[] = ['type' => 'text', 'control' => ['id' => $i + 1, 'kind' => 'input', 'group' => $key, 'draft' => $key, 'initial' => '', 'limit' => 100]];
    }
    $data = ['draft_scope' => bin2hex(random_bytes(32)), 'screens' => [['path' => '/s1', 'nodes' => $nodes]],
        'library' => ['keys' => [$title, $body], 'title' => $title, 'body' => $body, 'rows' => [[$title => 'First', $body => 'One'], [$title => 'Second', $body => 'Two']]]];
    $drafts = SuperNativeDrafts::restore($data);
    expect($drafts[$title])->toBe('First');
    $drafts[$title] = 'Changed';
    expect(SuperNativeLibrary::select($drafts, 'repeat', 1))->toBeTrue()->and($drafts[$title])->toBe('Second');
    SuperNativeDrafts::save($data, $drafts);
    $drafts = SuperNativeDrafts::restore($data);
    expect($drafts[$body])->toBe('Two')->and(SuperNativeLibrary::select($drafts, 'repeat', 0))->toBeTrue()->and($drafts[$title])->toBe('Changed');
    expect(SuperNativeLibrary::select($drafts, 'repeat', 5))->toBeFalse();
    foreach ([1, 2] as $n) {
        expect(SuperNativeLibrary::select($drafts, 'delete', 0))->toBeTrue();
    }
    SuperNativeDrafts::save($data, $drafts);
    $drafts = SuperNativeDrafts::restore($data);
    $empty = SuperNativeLibrary::expand([['preview' => 'repeat']], $drafts, $data['library']);
    expect($empty[0]['attrs']['text'])->toContain('No items')->and(SuperNativeLibrary::select($drafts, 'create', 0))->toBeTrue()->and($drafts[$body])->toBe('');
    for ($i = 1; $i < 20; $i++) {
        SuperNativeLibrary::select($drafts, 'create', 0);
    }
    expect(SuperNativeLibrary::select($drafts, 'create', 0))->toBeFalse()->and(SuperNativeDrafts::restore(['live' => true] + $data))->toBe([]);
});

it('keeps swatches in place and restores each script’s styling after switching and reopening', function () {
    config(['cache.stores.file' => ['driver' => 'array'], 'cache.stores.preview_drafts' => ['driver' => 'array']]);
    [$title, $body, $font, $size, $color, $align] = $keys = array_map(fn ($letter) => str_repeat($letter, 16), range('a', 'f'));
    $nodes = [];
    foreach ([$title, $body] as $key) {
        $nodes[] = ['type' => 'text', 'control' => ['kind' => 'input', 'initial' => '', 'limit' => 100, 'draft' => $key]];
    }
    $nodes[] = ['type' => 'text', 'control' => ['kind' => 'select', 'initial' => 'System', 'options' => ['System', 'Georgia', 'Optima'], 'draft' => $font]];
    $nodes[] = ['type' => 'text', 'control' => ['kind' => 'slider', 'initial' => 32, 'min' => 20, 'max' => 64, 'draft' => $size]];
    foreach (['#FFFFFF', '#FDE047', '#67E8F9'] as $i => $hex) {
        $nodes[] = ['type' => 'column', 'attrs' => ['class' => 'rounded-full'], 'control' => ['kind' => 'choice', 'option' => $hex, 'draft' => $color, 'selected' => $i === 0],
            'children' => [['type' => 'column', 'attrs' => ['class' => "bg-[$hex] rounded-full"]]]];
    }
    foreach (['Left', 'Center'] as $i => $label) {
        $nodes[] = ['type' => 'column', 'attrs' => ['class' => $i === 0 ? 'bg-theme-primary' : 'bg-theme-surface'], 'control' => ['kind' => 'choice', 'option' => $label, 'draft' => $align, 'selected' => $i === 0]];
    }
    foreach ($nodes as $id => $node) {
        $nodes[$id]['control'] += ['id' => $id, 'group' => $node['control']['draft']];
    }
    $screen = ['path' => '/s1', 'nodes' => $nodes];
    $data = ['draft_scope' => bin2hex(random_bytes(32)), 'screens' => [$screen], 'library' => compact('keys', 'title', 'body') + ['rows' => [[$title => 'One'], [$title => 'Two']]]];
    $drafts = SuperNativeDrafts::restore($data);
    foreach ([['Georgia', 64, 5, 8], ['Optima', 20, 6, 7]] as $index => [$face,$points,$swatch,$alignment]) {
        SuperNativeLibrary::select($drafts, 'repeat', $index);
        foreach ([2 => $face, 3 => $points, $swatch => null, $alignment => null] as $id => $value) {
            $controls = new SuperNativeControls($screen, ['drafts' => $drafts]);
            expect($controls->update($controls->revision, $id, $value, $value === null))->not->toBeNull();
            $drafts = $controls->change($id) + $drafts;
            SuperNativeLibrary::sync($drafts);
            SuperNativeDrafts::save($data, $drafts);
        }
    }
    $drafts = SuperNativeDrafts::restore($data);
    foreach ([1, 0, 1] as $index) {
        expect(SuperNativeLibrary::select($drafts, 'repeat', $index))->toBeTrue();
        $controls = new SuperNativeControls($screen, ['drafts' => $drafts]);
        expect($controls->value($nodes[2]['control']))->toBe($index ? 'Optima' : 'Georgia')
            ->and($controls->value($nodes[3]['control']))->toEqual($index ? 20 : 64)
            ->and($controls->face(['font' => $font]))->toBe($index ? 'Optima-Bold' : 'Georgia-Bold')
            ->and($controls->choice($nodes[$index ? 7 : 8])['attrs']['class'])->toBe('bg-theme-primary');
        $style = $controls->style([], compact('size', 'color', 'align'));
        expect($style['class'])->toContain(...($index ? ['text-[20]', 'text-[#67E8F9]', 'text-left'] : ['text-[64]', 'text-[#FDE047]', 'text-center']));
        foreach ([4, 5, 6] as $id) {
            $choice = $controls->choice($nodes[$id]);
            expect($choice['children'])->toBe($nodes[$id]['children'])
                ->and(str_contains($choice['attrs']['class'], 'border-2'))->toBe($id === 5 + $index);
        }
    }
});
