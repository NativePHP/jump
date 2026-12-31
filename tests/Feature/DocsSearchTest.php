<?php

use App\Support\DocsIndex;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Native\Mobile\Testing\Native;

test('searching from the docs reader returns matching pages with deep-link urls', function () {
    fakeDocsApi();

    $results = Native::visit('/docs')
        ->search('deep')
        ->searchResults();

    expect($results)->toHaveCount(1)
        ->and($results[0]['title'])->toBe('Deep Links')
        ->and($results[0]['subtitle'])->toBe('Concepts')
        ->and($results[0]['url'])->toBe('/docs/mobile/4/concepts/deep-links');
});

test('title matches rank above body matches', function () {
    fakeDocsApi();

    // "welcome" appears in Introduction's description/content only; "links"
    // is in the Deep Links title — a title hit must sort first.
    $results = Native::visit('/docs')->search('links')->searchResults();

    expect($results[0]['title'])->toBe('Deep Links');
});

test('legacy links retain docs search', function () {
    fakeDocsApi();

    foreach (['/docs', '/builds', '/videos'] as $uri) {
        $results = Native::visit($uri)->search('introduction')->searchResults();

        expect($results)->not->toBeEmpty()
            ->and($results[0]['url'])->toBe('/docs/mobile/4/getting-started/introduction');
    }
});

test('a blank query returns nothing', function () {
    fakeDocsApi();

    expect(Native::visit('/docs')->search('  ')->searchResults())->toBeEmpty();
});

test('search filters the cached corpus and survives an unreachable source', function () {
    // Warm the cache from a reachable source (as opening the docs reader would).
    fakeDocsApi();
    DocsIndex::sections();

    // Now the docs source is unreachable — the exact Android-emulator case
    // where a nativephp.test URL can't resolve. Per-keystroke search must NOT
    // re-fetch and fail; it filters the last good corpus from the cache.
    Http::fake([
        config('jump.docs_url') => fn () => throw new ConnectionException('unreachable'),
    ]);

    $results = Native::visit('/docs')->search('deep')->searchResults();

    expect($results)->toHaveCount(1)
        ->and($results[0]['url'])->toBe('/docs/mobile/4/concepts/deep-links');
});
