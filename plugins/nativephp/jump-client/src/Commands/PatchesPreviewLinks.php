<?php

namespace NativePHP\JumpClient\Commands;

use RuntimeException;

// NativePHP's single deeplink_host setting already serves nativephp.com docs.
// The SuperNative association must coexist with that host on every rebuild.
trait PatchesPreviewLinks
{
    /** The browser hands a one-use sign-in code to the router. Keep both URLs out of debug logs. */
    private function removeSignInUrlLogs(): void
    {
        $files = $this->isIos() ? [
            '/NativePHP/Bridge/Plugins/Browser/BrowserFunctions.swift',
            '/NativePHP/DeepLinkRouter.swift',
        ] : ['/app/src/nativephp/kotlin/com/nativephp/browser/BrowserFunctions.kt'];

        foreach ($files as $relative) {
            $file = $this->buildPath().$relative;
            if (! is_file($file)) {
                continue;
            }
            $source = file_get_contents($file);
            $safe = preg_replace([
                '/^[ \t]*(?:print|DebugLogger\.shared\.log)\("[^\n]*\\\\\((?:callbackURL\.absoluteString|urlString|url|route|path|newURLString|pendingURL)\)[^\n]*\n/m',
                '/^[ \t]*Log\.d\("Browser\.OpenAuth",[^\n]*\$url\b[^\n]*\n/m',
            ], '', $source);
            if ($safe !== null && $safe !== $source) {
                file_put_contents($file, $safe);
            }
        }
    }

    private function addIosPreviewDomain(): void
    {
        $file = $this->buildPath().'/NativePHP/NativePHP.entitlements';
        if (! is_file($file)) {
            return;
        }
        $xml = file_get_contents($file);
        $domain = '<string>applinks:app.supernative.app</string>';
        if (str_contains($xml, $domain)) {
            return;
        }

        $key = '<key>com.apple.developer.associated-domains</key>';
        if (str_contains($xml, $key)) {
            $xml = preg_replace('~'.preg_quote($key, '~').'\s*<array>~', "$0\n\t\t".$domain, $xml, 1, $count);
        } else {
            $xml = preg_replace('~<dict>~', "$0\n\t".$key."\n\t<array>\n\t\t".$domain."\n\t</array>", $xml, 1, $count);
        }
        if (! $xml || $count !== 1) {
            throw new RuntimeException('jump-client: could not add the SuperNative associated domain.');
        }
        file_put_contents($file, $xml);
    }

    private function addAndroidPreviewFilter(): void
    {
        $file = $this->buildPath().'/app/src/main/AndroidManifest.xml';
        if (! is_file($file)) {
            return;
        }
        $xml = file_get_contents($file);
        if (! str_contains($xml, '<application') || str_contains($xml, 'android:host="app.supernative.app"')) {
            return;
        }

        // A separate filter avoids combining the docs and preview hosts and paths.
        $filter = <<<'XML'
                    <intent-filter android:autoVerify="true">
                        <action android:name="android.intent.action.VIEW" />
                        <category android:name="android.intent.category.DEFAULT" />
                        <category android:name="android.intent.category.BROWSABLE" />
                        <data android:scheme="https" android:host="app.supernative.app" android:pathPrefix="/jump/preview/" />
                    </intent-filter>
        XML;
        $xml = preg_replace('~<activity\b[^>]*android:name="[^"]*\.MainActivity"[^>]*>~', "$0\n".$filter, $xml, 1, $count);
        if (! $xml || $count !== 1) {
            throw new RuntimeException('jump-client: could not add the SuperNative preview intent filter.');
        }
        file_put_contents($file, $xml);
    }
}
