<?php

use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->build = sys_get_temp_dir().'/jump-project-links-'.bin2hex(random_bytes(8));
});

afterEach(function () {
    File::deleteDirectory($this->build);
});

it('adds the preview domain on repeated iOS builds while preserving other entitlements', function (bool $docs) {
    $path = $this->build.'/NativePHP/NativePHP.entitlements';
    File::ensureDirectoryExists(dirname($path));
    $existing = $docs ? '<key>com.apple.developer.associated-domains</key><array><string>applinks:nativephp.com</string></array>' : '';
    File::put($path, '<plist><dict><key>other</key><true/>'.$existing.'</dict></plist>');
    foreach ([1, 2] as $pass) {
        $this->artisan('native:jump-client:patch-shell', ['--platform' => 'ios', '--build-path' => $this->build])->assertSuccessful();
        $xml = simplexml_load_file($path);
        $domains = $xml->xpath('/plist/dict/key[.="com.apple.developer.associated-domains"]/following-sibling::array[1]/string');
        expect(array_map('strval', $domains))->toBe($docs ? ['applinks:app.supernative.app', 'applinks:nativephp.com'] : ['applinks:app.supernative.app'])
            ->and($xml->xpath('/plist/dict/key[.="other"]/following-sibling::true'))->toHaveCount(1);
    }
})->with([true, false]);

it('keeps the HTTPS preview filter independent of docs and custom schemes on Android', function () {
    $relative = '/app/src/main/AndroidManifest.xml';
    $path = $this->build.$relative;
    File::ensureDirectoryExists(dirname($path));
    $manifest = File::get(base_path('vendor/nativephp/mobile/resources/androidstudio'.$relative));
    $docs = '<intent-filter><data android:scheme="https" android:host="nativephp.com" android:pathPrefix="/docs/mobile/" /></intent-filter>';
    File::put($path, str_replace('</activity>', $docs.'</activity>', $manifest));
    foreach ([1, 2] as $pass) {
        $this->artisan('native:jump-client:patch-shell', ['--platform' => 'android', '--build-path' => $this->build])->assertSuccessful();
        $xml = simplexml_load_file($path);
        $filter = '//activity[@android:name=".ui.MainActivity"]/intent-filter[@android:autoVerify="true"][data/@android:host="app.supernative.app"]';
        expect($xml->xpath($filter.'/data'))->toHaveCount(1)
            ->and($xml->xpath($filter.'/data[@android:scheme="https" and @android:pathPrefix="/jump/preview/"]'))->toHaveCount(1)
            ->and($xml->xpath($filter.'/category[@android:name="android.intent.category.BROWSABLE"]'))->toHaveCount(1)
            ->and($xml->xpath('//data[@android:host="nativephp.com" and @android:pathPrefix="/docs/mobile/"]'))->toHaveCount(1);
    }
});

it('keeps one-time sign-in URLs out of generated browser and router logs without changing delivery', function () {
    $browser = '/NativePHP/Bridge/Plugins/Browser/BrowserFunctions.swift';
    $router = '/NativePHP/DeepLinkRouter.swift';
    $android = '/app/src/nativephp/kotlin/com/nativephp/browser/BrowserFunctions.kt';
    foreach ([
        $browser => 'mobile-browser/resources/ios/BrowserFunctions.swift',
        $router => 'mobile/resources/xcode'.$router,
        $android => 'mobile-browser/resources/android/BrowserFunctions.kt',
    ] as $relative => $source) {
        File::ensureDirectoryExists(dirname($this->build.$relative));
        File::copy(base_path('vendor/nativephp/'.$source), $this->build.$relative);
    }
    foreach ([1, 2] as $pass) {
        foreach (['ios', 'android'] as $platform) {
            $this->artisan('native:jump-client:patch-shell', ['--platform' => $platform, '--build-path' => $this->build])->assertSuccessful();
        }
        expect(File::get($this->build.$browser))
            ->toContain('ASWebAuthenticationSession(url: url', 'DeepLinkRouter.shared.handle(url: callbackURL)')
            ->not->toContain('Auth session completed with callback:', 'Browser.OpenAuth called for URL:');
        expect(File::get($this->build.$router))->toContain('sendNativeEvent(eventName: "__deeplink"')
            ->not->toContain('dispatching __deeplink event:', 'Normalized to:', 'DeepLinkRouter.handle() called with:');
        expect(File::get($this->build.$android))->toContain('customTabsIntent.launchUrl')
            ->not->toContain('Opening URL for authentication: $url');
    }
});
