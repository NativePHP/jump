<?php

use Illuminate\Support\Facades\File;

it('records the local Android press once before PHP sees it and never logs a QR ticket', function () {
    $manifest = json_decode(File::get(base_path('plugins/nativephp/jump-client/nativephp.json')), true, flags: JSON_THROW_ON_ERROR);
    $capture = collect($manifest['bridge_functions'])->firstWhere('name', 'JumpClient.CapturePreview');
    expect($capture['android'])->toBe('com.nativephp.jumpclient.JumpClientFunctions.CapturePreview');

    $temp = sys_get_temp_dir().'/jump-android-capture-'.bin2hex(random_bytes(12));
    $path = '/app/src/main/java/com/nativephp/mobile/ui/nativerender/NativeElementBridge.kt';
    $file = $temp.$path;
    $scanner = $temp.'/app/src/nativephp/kotlin/com/nativephp/scanner/ScannerActivity.kt';
    $hook = $manifest['hooks']['post_compile'];
    $press = 'JumpClientFunctions.CapturePreview.recordPress(callbackId, nodeId)';

    try {
        File::ensureDirectoryExists(dirname($file));
        File::ensureDirectoryExists(dirname($scanner));
        File::copy(base_path('vendor/nativephp/mobile/resources/androidstudio'.$path), $file);
        File::copy(base_path('vendor/nativephp/mobile-scanner/resources/android/ScannerActivity.kt'), $scanner);
        foreach ([1, 2, 3] as $attempt) {
            if ($attempt === 2) {
                // A previously built shell already has its event fork, without the press hook.
                File::put($file, str_replace('com.nativephp.jumpclient.'.$press, '', File::get($file)));
            }
            $this->artisan($hook, ['--platform' => 'android', '--build-path' => $temp])->assertSuccessful();
            $source = File::get($file);
            expect(substr_count($source, $press))->toBe(1)
                ->and(strpos($source, $press))->toBeLessThan(strpos($source, 'writeEvent(EventType.PRESS,'))
                ->and(File::get($scanner))->toContain('NativeActionCoordinator.dispatchEvent(mainActivity, eventClass, payload.toString())')
                ->not->toMatch('/Log\.[a-z]\(.*\$\{?(?:data|payload)\b/');
        }
    } finally {
        File::deleteDirectory($temp);
    }
});

it('blocks preview capture in the remote bridge before looking up the function', function () {
    $relay = File::get(base_path('plugins/nativephp/jump-client/resources/android/JumpBridgeRelay.kt'));
    $method = strstr($relay, 'private fun handleBridgeCall(');
    expect($method)->toContain('if (method == "JumpClient.CapturePreview")', 'BridgeFunctionRegistry.shared.get(method)')
        ->and(strpos($method, 'if (method == "JumpClient.CapturePreview")'))->toBeLessThan(strpos($method, 'BridgeFunctionRegistry.shared.get(method)'));
});

it('drops legacy alarm permissions from existing Android shells and preserves preview permissions', function () {
    $temp = sys_get_temp_dir().'/jump-android-permissions-'.bin2hex(random_bytes(10));
    $file = $temp.'/app/src/main/AndroidManifest.xml';
    $notifications = $temp.'/app/src/nativephp/kotlin/com/nativephp/localnotifications/LocalNotificationFunctions.kt';

    try {
        File::ensureDirectoryExists(dirname($file));
        File::put($file, <<<'XML'
        <manifest xmlns:android="http://schemas.android.com/apk/res/android">
            <uses-permission android:name="android.permission.CAMERA" />
            <uses-permission android:name="android.permission.SCHEDULE_EXACT_ALARM" />
            <uses-permission android:name="android.permission.USE_EXACT_ALARM"/>
            <uses-permission android:name="android.permission.RECEIVE_BOOT_COMPLETED" />
            <uses-permission android:name="android.permission.ACCESS_NETWORK_STATE" />
        </manifest>
        XML);
        File::ensureDirectoryExists(dirname($notifications));
        File::copy(base_path('vendor/nativephp/mobile-local-notifications/resources/android/LocalNotificationFunctions.kt'), $notifications);
        foreach ([1, 2] as $attempt) {
            $this->artisan('native:jump-client:patch-shell', ['--platform' => 'android', '--build-path' => $temp])->assertSuccessful();
            expect(File::get($file))->toContain('android.permission.CAMERA', 'android.permission.ACCESS_NETWORK_STATE', 'RECEIVE_BOOT_COMPLETED')
                ->not->toContain('EXACT_ALARM');
            $source = File::get($notifications);
            expect(substr_count($source, 'Build.VERSION_CODES.S && !alarmManager.canScheduleExactAlarms()'))->toBe(2)
                ->and(substr_count($source, 'alarmManager.setAndAllowWhileIdle(AlarmManager.RTC_WAKEUP, triggerAtMillis, pendingIntent)'))->toBe(2)
                ->and(substr_count($source, 'alarmManager.setExactAndAllowWhileIdle('))->toBe(2)
                ->and(substr_count($source, 'alarmManager.setExact('))->toBe(2);
        }
    } finally {
        File::deleteDirectory($temp);
    }
});

it('requests a full local frame after leaving remote native UI even when Home has not changed', function () {
    $source = File::get(base_path('plugins/nativephp/jump-client/resources/android/JumpBridgeRelay.kt'));
    $exit = str($source)->between('fun exitToJump() {', 'private fun fetchWsPortAndConnect()')->toString();
    $resume = 'NativeElementBridge.sendNativeEvent("__jumpResume", "{}")';
    $refresh = 'NativeElementBridge.nativeElementWriteEvent(EventType.FULL_FRAME, 0, 0, null)';
    expect($exit)->toContain('JumpElementRuntime.endSession()', $resume, $refresh)
        ->and(substr_count($exit, $refresh))->toBe(1)
        ->and(strpos($exit, 'JumpElementRuntime.endSession()'))->toBeLessThan(strpos($exit, $resume))
        ->and(strstr($exit, $resume))->toMatch('/if \(elementLive\) \{[^}]+EventType\.FULL_FRAME/');
});
