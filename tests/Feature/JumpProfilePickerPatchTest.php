<?php

use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->build = sys_get_temp_dir().'/jump-picker-'.bin2hex(random_bytes(8));
    $this->camera = $this->build.'/NativePHP/Bridge/Plugins/Camera/CameraFunctions.swift';
    File::ensureDirectoryExists(dirname($this->camera));
    File::copy(base_path('vendor/nativephp/mobile-camera/resources/ios/CameraFunctions.swift'), $this->camera);
});

afterEach(function () {
    File::deleteDirectory($this->build);
});

it('patches the installed iOS picker once and limits photo conversion to Jump profile actions', function () {
    $options = ['--platform' => 'ios', '--build-path' => $this->build];
    $this->artisan('native:jump-client:patch-shell', $options)->assertSuccessful();
    $swift = File::get($this->camera);

    expect(substr_count($swift, 'JumpProfilePicker.present(picker, from: rootVC, id: id)'))->toBe(2)
        ->and(substr_count($swift, 'rootVC.present(picker, animated: true)'))->toBe(1) // video
        ->and($swift)->toContain('id?.hasPrefix("sn-photo-") == true')
        ->toContain('while let next = presenter.presentedViewController')
        ->toContain('JumpProfilePicker.matches(id) ? .compatible : .current')
        ->toContain('profile: JumpProfilePicker.matches(capturedId)')
        ->toContain('profile ? JumpProfilePicker.jpeg(image) : image.jpegData')
        ->toContain('kCGImageSourceCreateThumbnailWithTransform: true')
        ->toContain('kCGImageSourceThumbnailMaxPixelSize: 2048')
        ->toContain('rendered.jpegData(compressionQuality: 0.88)')
        ->toContain('let fileExtension = profile ? "jpg"')
        ->toContain('gallery_selected_\(timestamp)_\(index).\(fileExtension)')
        ->toContain('captured_photo_\(timestamp).jpg');

    $this->artisan('native:jump-client:patch-shell', $options)->assertSuccessful();
    expect(File::get($this->camera))->toBe($swift);
});

it('leaves the camera source untouched if a plugin change breaks a patch anchor', function () {
    $swift = str_replace('func copyFileToCache', 'func renamedMethod', File::get($this->camera));
    File::put($this->camera, $swift);
    expect(fn () => $this->artisan('native:jump-client:patch-shell', [
        '--platform' => 'ios', '--build-path' => $this->build,
    ])->run())->toThrow(RuntimeException::class, 'camera plugin changed');
    expect(File::get($this->camera))->toBe($swift);
});
