<?php

use App\Support\SuperNativeDrafts;
use App\Support\SuperNativeLibrary;

it('edits independent rows, persists the selection, handles empty state and isolates live sessions', function () {
    config(['cache.stores.file' => ['driver' => 'array']]);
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
