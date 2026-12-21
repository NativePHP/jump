<?php

namespace App\Providers;

use App\Support\RequestButtonLoop;
use Illuminate\Support\ServiceProvider;
use Native\Mobile\Edge\NativeComponent;
use Native\Mobile\Providers\BiometricsServiceProvider;
use Native\Mobile\Providers\BrowserServiceProvider;
use Native\Mobile\Providers\CameraServiceProvider;
use Native\Mobile\Providers\GeolocationServiceProvider;
use Native\Mobile\Providers\NetworkServiceProvider;
use Native\Mobile\Providers\PushNotificationsServiceProvider;
use Native\Mobile\Providers\ScannerServiceProvider;
use Native\Mobile\Providers\SecureStorageServiceProvider;
use Native\Mobile\Providers\ShareServiceProvider;
use Native\Mobile\Skia\SkiaServiceProvider;
use Native\Mobile\UI\NativeUIServiceProvider;
use NativePHP\Clipboard\ClipboardServiceProvider;
use NativePHP\Discovery\DiscoveryServiceProvider;
use NativePHP\JumpClient\JumpClientServiceProvider;
use NativePHP\LocalNotifications\LocalNotificationsServiceProvider;
use NativePHP\MediaPlayer\MediaPlayerServiceProvider;
use Nativephp\MobileOta\OtaServiceProvider;

class NativeServiceProvider extends ServiceProvider
{
    /**
     * Register services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        NativeComponent::extend(RequestButtonLoop::instance());
    }

    /**
     * The NativePHP plugins to enable.
     *
     * Only plugins listed here will be compiled into your native builds.
     * This is a security measure to prevent transitive dependencies from
     * automatically registering plugins without your explicit consent.
     *
     * @return array<int, class-string<ServiceProvider>>
     */
    public function plugins(): array
    {
        return [
            NativeUIServiceProvider::class,
            SkiaServiceProvider::class,
            DiscoveryServiceProvider::class,
            JumpClientServiceProvider::class,
            ClipboardServiceProvider::class,
            BrowserServiceProvider::class,
            ShareServiceProvider::class,
            ScannerServiceProvider::class,
            CameraServiceProvider::class,
            NetworkServiceProvider::class,
            SecureStorageServiceProvider::class,
            BiometricsServiceProvider::class,
            GeolocationServiceProvider::class,
            MediaPlayerServiceProvider::class,
            LocalNotificationsServiceProvider::class,
            OtaServiceProvider::class,
            ...(config('nativephp.jump_push') ? [PushNotificationsServiceProvider::class] : []),
        ];
    }
}
