<p align="center">
  <a href="https://app.supernative.app/">
    <img src="public/icon.png" width="92" alt="Jump">
  </a>
</p>

<h1 align="center">Jump by SuperNative</h1>

<p align="center">Preview your app on iPhone or Android as you build it.</p>

## Preview a SuperNative project

1. Open your project in [SuperNative](https://app.supernative.app/) and select **Preview in Jump** in the canvas.
2. Show the QR code. In Jump, tap **Scan QR code** and point your phone at the code. Each code works once.
3. Try the app on your phone. Shake to bring up the preview controls. Choose **Comment** to request a change and optionally include a screenshot, or **Done** to return home.

When you use live data, the preview can read and write to your project's API. Use a test account when you want to keep test data separate.

### Test choices, fields and drawings

Select a timer option, change a switch or type in a field. Sample edits are local to this preview. You can visit another screen and return to see your selection. Editing the design or ending the session can reset it. With live data, check any prefilled fields and review the action before confirming a write.

A selected duration is a choice. Playing audio or starting a countdown requires app logic. Jump renders supported static SVG artwork through its bundled Skia plugin. Check photo overlays in both appearances on your phone. If you see only labels or empty artwork, use a current Jump build and scan a fresh code.

## Connect a local project

Jump still supports the [NativePHP Mobile](https://nativephp.com/docs/mobile) CLI. Connect the phone and computer to the same network, then run this in the Laravel project you want to preview.

```bash
php artisan native:jump
```

- Tap **Scan QR code** and scan the terminal code, or tap **Nearby servers** and choose the project advertised on your network.
- Allow local network access if prompted. If discovery is blocked, you can still scan the QR code when the phone can reach your computer.
- Swipe right with three fingers to leave a local session and return to Jump.

## How Jump works

Jump uses NativePHP v4, SwiftUI and Jetpack Compose. The launcher renders its bundled eclipse, type and fireflies with the Skia plugin. The native animation clock respects reduced motion. The launcher works offline without fetching tutorials or documentation.

| Path | Behavior |
| --- | --- |
| `/` | `Home` provides the QR scanner, local discovery and connection instructions. |
| `/supernative` | `SuperNativePreview` claims a single-use ticket, renders the project and handles feedback. |
| Local CLI | `InteractsWithDiscovery` listens for `_jump._tcp` servers and passes the selected host and port to `JumpClient`. The same handler supports CLI and older JSON QR codes. |
| Legacy links | `/docs`, nested `/docs/mobile/…` links, `/videos`, `/builds`, `/settings` and `/playground` open in a plain stack with a shortcut home. |

The launcher's tab bar is gone. A preview keeps its own navigation. Native components live in `app/NativeComponents` and their views in `resources/views/native`. See [NativeServiceProvider](app/Providers/NativeServiceProvider.php) for the compiled plugin list.

## Build Jump locally

Use PHP 8.4+, Composer and either Xcode for iOS or the Android SDK for Android. Install the app's dependencies from this repository. For a fresh checkout, create your local environment and generate an app key.

```bash
composer install
cp -n .env.example .env
php artisan key:generate
php artisan native:run
```

Generated native projects and build logs live under the ignored `nativephp/` directory. The `./native` wrapper also supports `./native run`, `./native jump` and `./native install`.

Run the launcher, compatibility and preview tests with the following command.

```bash
php vendor/bin/pest tests/Feature/JumpHomeTest.php tests/Feature/DocsDeepLinkTest.php tests/Feature/SuperNativePreviewTest.php
```

## License

Jump is licensed under the [MIT license](https://opensource.org/licenses/MIT). The bundled Instrument Serif font uses the [SIL Open Font License](resources/fonts/InstrumentSerif-LICENSE.txt).
