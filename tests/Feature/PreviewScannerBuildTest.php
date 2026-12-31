<?php

use Illuminate\Support\Facades\File;

test('iOS Jump keeps QR tickets out of scanner logs after plugin compilation', function () {
    $manifest = json_decode(file_get_contents(base_path('plugins/nativephp/jump-client/nativephp.json')), true, flags: JSON_THROW_ON_ERROR);
    $command = $manifest['hooks']['post_compile'];
    $build = sys_get_temp_dir().'/jump-scanner-'.bin2hex(random_bytes(10));
    $scanner = $build.'/NativePHP/Bridge/Plugins/Scanner/ScannerViewController.swift';
    $bridge = $build.'/NativePHP/NativeRender/NativeElementBridge.swift';
    try {
        File::ensureDirectoryExists(dirname($scanner));
        File::ensureDirectoryExists(dirname($bridge));
        File::put($bridge, 'private static func writeEvent(type: Int, callbackId: Int, nodeId: Int, data: Data?) -> Bool {');
        File::copy(base_path('vendor/nativephp/mobile-scanner/resources/ios/ScannerViewController.swift'), $scanner);
        foreach ([1, 2] as $attempt) {
            $this->artisan($command, ['--platform' => 'ios', '--build-path' => $build])->assertSuccessful();
            expect(File::get($scanner))->toContain('LaravelBridge.shared.send?(eventClass, payload)')
                ->not->toMatch('/print\(.*\\\\\((data|payload)\)/');
            expect(substr_count(File::get($bridge), 'JumpElementRuntime.shared.isActive'))->toBe(1);
        }
    } finally {
        File::deleteDirectory($build);
    }
});
