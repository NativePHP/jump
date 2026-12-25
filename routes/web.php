<?php

use App\NativeComponents\Builds;
use App\NativeComponents\Companion;
use App\NativeComponents\Docs;
use App\NativeComponents\Home;
use App\NativeComponents\Layouts\AppStackLayout;
use App\NativeComponents\Playground;
use App\NativeComponents\Settings;
use App\NativeComponents\SuperNativePreview;
use App\NativeComponents\Videos;
use Illuminate\Support\Facades\Route;

Route::native('/supernative', SuperNativePreview::class)->name('supernative.preview');

Route::native('/companion', Companion::class)->name('companion');
Route::native('/companion/callback/{callback}', Companion::class)->name('companion.callback');
Route::native('/companion/{mode}/{uuid}', Companion::class)->name('companion.review');
Route::native('/companion/{uuid}', Companion::class)->name('companion.app');
Route::native('/jump/preview/{uuid}', Companion::class)->name('companion.preview');

Route::native('/', Home::class)->name('home');

// Preserve links from previous versions without showing the old tabs on Home.
Route::nativeGroup(AppStackLayout::class, function () {
    Route::native('/builds', Builds::class)->name('builds');
    Route::native('/docs', Docs::class)->name('docs');
    // Everything under /docs/mobile/ is claimed as an Android app link (see
    // NATIVEPHP_DEEPLINK_PATHS), so every depth the website serves needs a route
    // here — an unrouted one opens the app and dead-ends on a local 404.
    Route::native('/docs/mobile/{version}', Docs::class)->name('docs.version');
    Route::native('/docs/mobile/{version}/{section}', Docs::class)->name('docs.section');
    Route::native('/docs/mobile/{version}/{section}/{page}', Docs::class)->name('docs.page');
    // Nested sections ("plugins/core") make the website path one segment
    // deeper. Without this the Core Plugins pages have no route at all — both
    // a link from the site and a tap on a search result dead-end on a 404.
    Route::native('/docs/mobile/{version}/{section}/{subsection}/{page}', Docs::class)->name('docs.page.nested');
    Route::native('/videos', Videos::class)->name('videos');
    Route::native('/settings', Settings::class)->name('settings');
    Route::native('/playground', Playground\Home::class)->name('playground');
});
