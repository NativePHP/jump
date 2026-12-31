<?php

use Illuminate\Support\Facades\File;
use Native\Mobile\Edge\NativeComponent;
use Native\Mobile\Testing\Native;

test('a native session can end with exactly the same launcher frame', function () {
    $home = Native::visit('/', platform: 'ios');
    $previous = $home->tree()['_hash'];
    $home->emitNative('__jumpResume')->assertSee('Scan QR code');
    expect($previous)->not->toBeEmpty()
        ->and($home->tree()['_hash'])->toBe($previous);
});

test('iOS requests a complete local frame after leaving a streamed app even if the launcher is unchanged', function () {
    $ios = base_path('plugins/nativephp/jump-client/resources/ios');
    $relay = File::get($ios.'/JumpBridgeRelay.swift');
    $exit = str($relay)->between('func exitToJump() {', 'deinit {')->toString();

    expect($exit)->toContain('JumpElementRuntime.shared.endSession()')
        ->toMatch('/sendNativeEvent\(eventName: "__jumpResume".*?\n\s*if elementLive \{\s*.*?NativeElementBridge\.nativeElementWriteEvent\(Int32\(EventType\.fullFrame\), 0, 0, nil, 0\)/s')
        ->and($relay)->toContain('self?.exitToJump()')
        ->and(File::get($ios.'/JumpEscapeHatchGesture.swift'))->toContain('JumpBridgeRelay.shared.exitToJump()')
        ->and(File::get(base_path('vendor/nativephp/mobile/resources/xcode/NativePHP/NativeRender/NativeUINode.swift')))
        ->toMatch('/static let fullFrame\s*=\s*'.NativeComponent::EVENT_FULL_FRAME.'\b/');
});

test('the iOS renderer restores only the local launcher and cancels delayed navigation on exit', function () {
    $runtime = File::get(base_path('plugins/nativephp/jump-client/resources/ios/JumpElementRuntime.swift'));
    $release = str($runtime)->between('private func releaseRenderer() {', 'func endSession()')->toString();

    expect($runtime)->toContain('local.root.props.getString("ref") == "jump-launcher"', 'self.sessionGeneration == generation')
        ->not->toContain('NativeUIBridge.shared.currentTree = nil', 'NativeUIBridge.shared.isActive = false')
        ->and(substr_count($runtime, 'self.releaseRenderer()'))->toBe(2)
        ->and($release)->toContain('pendingPublishJson = nil', 'launcherTree = nil', 'ui.screenKey = ui.nextScreenKey()', 'ui.currentTree = home', 'ui.isActive = true');
});
