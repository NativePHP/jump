<?php

namespace NativePHP\JumpClient\Commands;

use Native\Mobile\Plugins\Commands\NativePluginHookCommand;

/**
 * After plugin sources are copied, re-apply the jump-client plugin's dual-mode fork to
 * the generated shell's NativeElementBridge on every build.
 *
 * The plugin's Swift/Kotlin (runtime + relay) ship as normal plugin resources
 * and are copied in automatically. But making tap events route to the remote
 * WebSocket when a Jump session is live requires a ONE-LINE fork inside the
 * shell's own NativeElementBridge — a file `native:install` regenerates and
 * would otherwise clobber. Running this as a `post_compile` hook re-inserts the
 * fork before each compile, idempotently, so it survives regeneration.
 *
 * On Android this hook also enables cleartext traffic for RELEASE builds
 * (see allowAndroidCleartext()) — without it, store builds cannot reach
 * plain-HTTP LAN dev servers at all.
 */
class PatchShellCommand extends NativePluginHookCommand
{
    use PatchesAndroidFonts;
    use PatchesAndroidHome;
    use PatchesIosBackdrops;
    use PatchesIosFonts;
    use PatchesIosSymbols;
    use PatchesPreviewLinks;

    protected $signature = 'native:jump-client:patch-shell';

    protected $description = 'Re-apply the Jump dual-mode event fork to the generated shell';

    /** Sentinel so the patch is applied at most once per file. */
    private const MARKER = 'JumpElementRuntime';

    private const ANDROID_RUNTIME_IMPORT = 'com.nativephp.jumpclient.JumpElementRuntime';

    /** Where the runtime lived before it moved out of the discovery plugin. */
    private const LEGACY_ANDROID_RUNTIME_IMPORT = 'com.nativephp.discovery.JumpElementRuntime';

    /**
     * On Mobile 4.9, native chrome suppresses the explicit transition because
     * it expects a change in the native path. All local preview pages share
     * one path. Keep normal navigation and ordinary poll frames untouched.
     */
    private function patchPreviewTransitions(string $file): string
    {
        $source = file_get_contents($file);
        if (str_contains($source, 'jumpPreviewSwap') || ! str_contains($source, 'nativeChromeContinuation')) {
            return $source;
        }
        $ios = $this->isIos();
        $let = $ios ? 'let' : 'val';
        $padding = $ios ? '            ' : '                        ';
        $anchor = $let." nativeChromeContinuation =\n"
            .$padding.'    (prevRootType == "native_root_stack" && newRootType == "native_root_stack") ||'."\n"
            .$padding.'    (prevRootType == "native_root_tabs"  && newRootType == "native_root_tabs")';
        if (substr_count($source, $anchor) !== 1) {
            throw new \RuntimeException('jump-client: check native chrome transition handling for this Mobile version.');
        }
        $previous = $ios ? 'previousTree?.root.props' : 'prev?.root?.props?';
        $uri = $ios ? 'getString("current_uri", default: "")' : 'getString("current_uri", "")';
        $replacement = $let." jumpPreviewSwap = update.isNav &&\n"
            .$padding."    tree.root.props.{$uri} == \"/supernative\" &&\n"
            .$padding."    {$previous}.{$uri} == \"/supernative\"\n"
            .$padding.str_replace('nativeChromeContinuation =', 'nativeChromeContinuation = !jumpPreviewSwap && (', $anchor).')';
        $source = str_replace($anchor, $replacement, $source);
        file_put_contents($file, $source);

        return $source;
    }

    public function handle(): int
    {
        $this->removeSignInUrlLogs();

        if ($this->isIos()) {
            $this->addIosPreviewDomain();
            $this->patchIosBackdrops();
            $this->patchIosFonts();
            $this->patchIosTitleFonts();
            $this->patchIosSymbols();

            return $this->patchIos();
        }

        if ($this->isAndroid()) {
            $this->addAndroidPreviewFilter();
            $this->patchAndroidFonts();
            $this->patchAndroidHome();
            $this->allowAndroidCleartext();

            return $this->patchAndroid();
        }

        return self::SUCCESS;
    }

    /**
     * Permit cleartext (plain http/ws) traffic in RELEASE builds.
     *
     * Jump sessions ARE plain HTTP to LAN dev servers (the /jump/info
     * handshake, the ws:// bridge socket, the runloop-drive GET), and Android
     * blocks cleartext in release builds via the shell's
     * network_security_config.xml (`cleartextTrafficPermitted="false"`; only
     * debug builds get the permissive src/debug overlay). Android offers no
     * IP-range scoping for cleartext, so the base-config flag is the only
     * lever. The whole 9-line resource is rewritten each build — idempotent,
     * and immune to the anchor-drift problems of string-patching. The
     * AndroidManifest is untouched (it already points at this file).
     */
    private function allowAndroidCleartext(): void
    {
        $file = $this->buildPath().'/app/src/main/res/xml/network_security_config.xml';
        if (! is_file($file)) {
            $this->warn("jump-client: network_security_config.xml not found at {$file} — cleartext NOT enabled; release builds cannot reach LAN dev servers.");

            return;
        }

        if (str_contains(file_get_contents($file), '[jump-client] cleartext')) {
            $this->info('jump-client: release cleartext already enabled.');

            return;
        }

        file_put_contents($file, <<<'XML'
        <?xml version="1.0" encoding="utf-8"?>
        <network-security-config>
            <!-- [jump-client] cleartext enabled: Jump connects to plain-HTTP LAN dev
                 servers, which release builds block by default. Rewritten on every
                 build by native:jump-client:patch-shell (post_compile hook). -->
            <base-config cleartextTrafficPermitted="true">
                <trust-anchors>
                    <certificates src="system" />
                </trust-anchors>
            </base-config>
        </network-security-config>
        XML);

        $this->info('jump-client: enabled release cleartext in network_security_config.xml.');
    }

    /**
     * A live portrait can have a new file path on every page. Keep the pixels
     * that are already on screen for the flight instead of decoding a second
     * copy inside a moving, fixed-size destination node.
     */
    private function patchPreviewPhotos(): void
    {
        $dir = $this->buildPath().'/NativePHP/NativeRender/';
        if (! is_file($dir.'HeroFlightStore.swift') || ! is_file($dir.'HeroFlightOverlay.swift')) {
            return;
        }
        $capture = <<<'SWIFT'
                NativeUIImageMorph.shared.show(Array(jumpPhotos.keys))
                jumpPhotos.removeAll()
                for ref in matched where ref.hasPrefix("sn-photo-") && incomingNodes[ref]?.type == "image" {
                    jumpPhotos[ref] = NativeUIImageMorph.shared.onScreen(ref)
                }
                NativeUIImageMorph.shared.hide(Array(jumpPhotos.keys))
        SWIFT;
        $draw = <<<'SWIFT'
                if let photo = flight.jumpPhoto {
                    let radius = arrived ? CGFloat(flight.node.style?.borderRadius ?? 0) : photo.radius
                    photo.image.resizable()
                        .aspectRatio(contentMode: .fill)
                        .frame(width: rect.width, height: rect.height)
                        .clipShape(RoundedRectangle(cornerRadius: min(radius, min(rect.width, rect.height) / 2)))
                } else if flight.node.type == "text", target.width > 0, target.height > 0 {
        SWIFT;
        $changes = [
            'HeroFlightStore.swift' => [
                '    private var liveFrames:' => "    private var jumpPhotos: [String: NativeUIImageMorph.Drawn] = [:]\n    private var liveFrames:",
                '        let node: NativeUINode' => "        let jumpPhoto: NativeUIImageMorph.Drawn?\n        let node: NativeUINode",
                '        hidden = matched' => $capture."\n        hidden = matched",
                '        flights.removeAll()' => "        NativeUIImageMorph.shared.show(Array(jumpPhotos.keys))\n        jumpPhotos.removeAll()\n        flights.removeAll()",
                '        flights.append(Flight(' => "        let jumpPhoto = jumpPhotos[ref]\n        flights.append(Flight(",
                '            node: node,' => "            jumpPhoto: jumpPhoto,\n            node: node,",
                '        let delay = timedFromTakeOff ?' => "        let timedFromTakeOff = timedFromTakeOff || jumpPhoto != nil\n        let delay = timedFromTakeOff ?",
                '        hidden.remove(ref)' => "        if jumpPhotos.removeValue(forKey: ref) != nil { NativeUIImageMorph.shared.show([ref]) }\n        hidden.remove(ref)",
            ],
            'HeroFlightOverlay.swift' => [
                '        if flight.node.type == "text", target.width > 0, target.height > 0 {' => $draw,
            ],
        ];
        // In a swap both screens have the same route. A cached lookup would
        // render the new page underneath itself as the previous page exits.
        if (is_file($dir.'NativeRootStackRenderer.swift')) {
            $changes['NativeRootStackRenderer.swift'] = [
                '        if let cached = coordinator.rootNodeCache[uri] {' => <<<'SWIFT'
                        if uri == "/supernative" && node.props.getString("current_uri", default: "") == uri {
                            renderRoot(node, isRoot: isRoot)
                        } else if let cached = coordinator.rootNodeCache[uri] {
                SWIFT,
            ];
        }
        foreach ($changes as $file => $edits) {
            $source = file_get_contents($dir.$file);
            if (str_contains($source, 'jumpPhoto') || str_contains($source, 'if uri == "/supernative" && node.props')) {
                continue;
            }
            foreach ($edits as $anchor => $replacement) {
                if (substr_count($source, $anchor) !== 1) {
                    throw new \RuntimeException("jump-client: check photo transitions in {$file} for this Mobile version.");
                }
                $source = str_replace($anchor, $replacement, $source);
            }
            file_put_contents($dir.$file, $source);
        }
    }

    private function patchIos(): int
    {
        $this->patchPreviewPhotos();
        $this->patchProjectIcons();
        $this->patchIosProfilePicker();

        // This scanner can now receive one-time project credentials. The
        // upstream plugin prints both the scan and its full event payload.
        // Omit those debug lines each time the iOS plugin is regenerated.
        $scanner = $this->buildPath().'/NativePHP/Bridge/Plugins/Scanner/ScannerViewController.swift';
        if (is_file($scanner)) {
            $source = file_get_contents($scanner);
            $safe = preg_replace('/^[ \t]*print\("[^\n]*\\\\\((?:data|payload)\)[^\n]*\n/m', '', $source);
            if ($safe !== null && $safe !== $source) {
                file_put_contents($scanner, $safe);
                $this->info('jump-client: removed iOS scan payload logging.');
            }
        }

        $file = $this->buildPath().'/NativePHP/NativeRender/NativeElementBridge.swift';
        if (! is_file($file)) {
            $this->warn("jump-client: iOS NativeElementBridge not found at {$file} — skipping fork.");

            return self::SUCCESS;
        }

        $src = $this->patchPreviewTransitions($file);
        // Only a SwiftUI press can authorize one local feedback image. This
        // hook is independent of the pre-existing remote event fork.
        $tap = 'JumpClientFunctions.CapturePreview.recordPress(callbackId, nodeId: nodeId)';
        if (! str_contains($src, $tap)) {
            $anchor = 'static func sendPressEvent(_ callbackId: Int, nodeId: Int) {';
            if (substr_count($src, $anchor) === 1) {
                $src = str_replace($anchor, $anchor."\n        ".$tap, $src);
                file_put_contents($file, $src);
                $this->info('jump-client: installed local preview press guard.');
            } else {
                $this->warn('jump-client: no iOS press anchor. Preview capture is unavailable.');
            }
        }
        if (str_contains($src, self::MARKER)) {
            $this->info('jump-client: iOS event fork already present.');

            return self::SUCCESS;
        }

        // mobile 4.8 made writeEvent() return Bool (true when the event was
        // queued), so accept the signature with or without the return type.
        $pattern = '/private static func writeEvent\(type: Int, callbackId: Int, nodeId: Int, data: Data\?\)( -> Bool)? \{/';
        if (! preg_match($pattern, $src, $match)) {
            $this->warn('jump-client: could not find writeEvent() anchor in iOS shell — fork NOT applied.');

            return self::SUCCESS;
        }

        $anchor = $match[0];
        $return = ($match[1] ?? '') !== '' ? 'return true' : 'return';

        $injection = $anchor."\n"
            ."        // [jump-client] dual-mode fork: route taps to the remote WebSocket\n"
            ."        // when a Jump session is live, instead of embedded shared memory.\n"
            ."        if JumpElementRuntime.shared.isActive {\n"
            ."            JumpElementRuntime.shared.enqueueRawEvent(type: type, callbackId: callbackId, nodeId: nodeId, data: data)\n"
            ."            {$return}\n"
            ."        }\n";

        file_put_contents($file, str_replace($anchor, $injection, $src));
        $this->info('jump-client: applied iOS event fork to NativeElementBridge.swift.');

        return self::SUCCESS;
    }

    /** Jump's Live controls already present a sheet. Keep ordinary plugin calls unchanged. */
    private function patchIosProfilePicker(): void
    {
        $file = $this->buildPath().'/NativePHP/Bridge/Plugins/Camera/CameraFunctions.swift';
        if (! is_file($file)) {
            return;
        }
        $src = file_get_contents($file);
        if (str_contains($src, 'private enum JumpProfilePicker')) {
            return;
        }

        // Match the installed camera plugin precisely. Never write a partial
        // patch if an upstream update moves the delegate or changes its API.
        $changes = [
            'import PhotosUI' => "import PhotosUI\nimport ImageIO",
            "picker.delegate = CameraPhotoDelegate.shared\n                rootVC.present(picker, animated: true)" => "picker.delegate = CameraPhotoDelegate.shared\n                JumpProfilePicker.present(picker, from: rootVC, id: id)",
            "picker.delegate = self\n\n        rootVC.present(picker, animated: true)" => "picker.delegate = self\n\n        JumpProfilePicker.present(picker, from: rootVC, id: id)",
            'configuration.preferredAssetRepresentationMode = .current' => 'configuration.preferredAssetRepresentationMode = JumpProfilePicker.matches(id) ? .compatible : .current',
            '    func openGallery(mediaType:' => "    @MainActor\n    func openGallery(mediaType:",
            'guard let image = info[.originalImage] as? UIImage else {' => "let profile = JumpProfilePicker.matches(pendingPhotoId)\n        guard let image = info[.originalImage] as? UIImage else {",
            'guard let jpegData = image.jpegData(compressionQuality: 0.9) else {' => 'guard let jpegData = profile ? JumpProfilePicker.jpeg(image) : image.jpegData(compressionQuality: 0.9) else {',
            "                    print(\"❌ Failed to convert image to JPEG\")\n                    return" => '                    throw CocoaError(.fileWriteUnknown)',
            'self.copyFileToCache(url: url, index: index, type: "image")' => 'self.copyFileToCache(url: url, index: index, type: "image", profile: JumpProfilePicker.matches(capturedId))',
            'func copyFileToCache(url: URL, index: Int, type: String, completion:' => 'func copyFileToCache(url: URL, index: Int, type: String, profile: Bool = false, completion:',
            'let fileExtension = url.pathExtension.isEmpty' => 'let fileExtension = profile ? "jpg" : url.pathExtension.isEmpty',
            '            try fileManager.copyItem(at: url, to: destinationURL)' => <<<'SWIFT'
                        if profile {
                            guard let jpeg = JumpProfilePicker.thumbnail(url) else {
                                completion(nil)
                                return
                            }
                            try jpeg.write(to: destinationURL, options: .atomic)
                        } else {
                            try fileManager.copyItem(at: url, to: destinationURL)
                        }
            SWIFT,
        ];
        foreach ($changes as $anchor => $replacement) {
            if (substr_count($src, $anchor) !== 1) {
                throw new \RuntimeException('jump-client: camera plugin changed. Check the iOS profile picker patch.');
            }
            $src = str_replace($anchor, $replacement, $src);
        }
        $src .= <<<'SWIFT'

        private enum JumpProfilePicker {
            static func matches(_ id: String?) -> Bool {
                id?.hasPrefix("sn-photo-") == true
            }

            @MainActor
            static func present(_ picker: UIViewController, from root: UIViewController, id: String?) {
                var presenter = root
                if matches(id) {
                    while let next = presenter.presentedViewController { presenter = next }
                }
                presenter.present(picker, animated: true)
            }

            // Downsample at decode time, including HEIC and mirrored photos.
            static func thumbnail(_ url: URL) -> Data? {
                let options: [CFString: Any] = [
                    kCGImageSourceCreateThumbnailFromImageAlways: true,
                    kCGImageSourceCreateThumbnailWithTransform: true,
                    kCGImageSourceThumbnailMaxPixelSize: 2048
                ]
                guard let source = CGImageSourceCreateWithURL(url as CFURL, nil),
                      let image = CGImageSourceCreateThumbnailAtIndex(source, 0, options as CFDictionary)
                else { return nil }
                return jpeg(UIImage(cgImage: image))
            }

            // Draw onto fresh pixels so neither orientation nor GPS/EXIF
            // depends on metadata surviving upload.
            static func jpeg(_ image: UIImage) -> Data? {
                let size = image.size
                guard min(size.width, size.height) > 0 else { return nil }
                let scale = min(image.scale, 2048 / max(size.width, size.height))
                let output = CGSize(width: max(1, floor(size.width * scale)), height: max(1, floor(size.height * scale)))
                let format = UIGraphicsImageRendererFormat()
                format.scale = 1
                format.opaque = true
                let rendered = UIGraphicsImageRenderer(size: output, format: format).image { context in
                    let bounds = CGRect(origin: .zero, size: output)
                    UIColor.white.setFill()
                    context.fill(bounds)
                    image.draw(in: bounds)
                }
                return rendered.jpegData(compressionQuality: 0.88)
            }
        }

        SWIFT;
        file_put_contents($file, $src);
    }

    private function patchAndroid(): int
    {
        // Jump previews local notifications, but is not an alarm clock or calendar.
        // Keep boot rescheduling and notification delivery without requesting
        // exact-alarm access, including when rebuilding an existing shell.
        $manifest = $this->buildPath().'/app/src/main/AndroidManifest.xml';
        if (is_file($manifest)) {
            $xml = file_get_contents($manifest);
            $updated = preg_replace('/[ \t]*<uses-permission\s+android:name="android\.permission\.(?:SCHEDULE|USE)_EXACT_ALARM"\s*\/>/', '', $xml);
            if ($updated !== null && $updated !== $xml) {
                file_put_contents($manifest, $updated);
            }
        }

        $notifications = $this->buildPath().'/app/src/nativephp/kotlin/com/nativephp/localnotifications/LocalNotificationFunctions.kt';
        if (is_file($notifications)) {
            $source = file_get_contents($notifications);
            // Both the first alarm and its recurrence take this scheduling path.
            // On Android 12+ fall back to inexact delivery unless allowed.
            $safe = preg_replace(
                '/^([ \t]*)if \(Build\.VERSION\.SDK_INT >= Build\.VERSION_CODES\.M\) \{\R\1    alarmManager\.setExactAndAllowWhileIdle\(/m',
                <<<'KT'
                $1if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S && !alarmManager.canScheduleExactAlarms()) {
                $1    alarmManager.setAndAllowWhileIdle(AlarmManager.RTC_WAKEUP, triggerAtMillis, pendingIntent)
                $1} else if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
                $1    alarmManager.setExactAndAllowWhileIdle(
                KT,
                $source,
            );
            if ($safe !== null && $safe !== $source) {
                file_put_contents($notifications, $safe);
            }
        }

        // The scanner receives one-time SuperNative tickets. Keep the scan and
        // the JSON event payload out of Android logs, as on iOS.
        $scanner = $this->buildPath().'/app/src/nativephp/kotlin/com/nativephp/scanner/ScannerActivity.kt';
        if (is_file($scanner)) {
            $source = file_get_contents($scanner);
            $safe = preg_replace('/^[ \t]*Log\.d\([^\n]*\$\{?(?:data|payload)\b[^\n]*\n/m', '', $source);
            if ($safe !== null && $safe !== $source) {
                file_put_contents($scanner, $safe);
            }
        }

        $file = $this->buildPath().'/app/src/main/java/com/nativephp/mobile/ui/nativerender/NativeElementBridge.kt';
        if (! is_file($file)) {
            $this->warn("jump-client: Android NativeElementBridge not found at {$file} — skipping fork.");

            return self::SUCCESS;
        }

        $src = $this->patchPreviewTransitions($file);

        // Patch previously installed shells too, before returning for an existing fork.
        $record = 'com.nativephp.jumpclient.JumpClientFunctions.CapturePreview.recordPress(callbackId, nodeId)';
        if (! str_contains($src, $record)) {
            $patched = preg_replace('/(fun sendPressEvent\(callbackId: Int, nodeId: Int[^\n]*\{)/', "$1\n            ".$record, $src, 1, $count);
            if ($patched === null || $count !== 1) {
                throw new \RuntimeException('jump-client: check the Android press event signature before enabling preview capture.');
            }
            $src = $patched;
            file_put_contents($file, $src);
        }

        // A shell patched before the runtime moved out of the discovery plugin
        // imports it from the old package, which no longer exists.
        if (str_contains($src, 'import '.self::LEGACY_ANDROID_RUNTIME_IMPORT)) {
            $src = str_replace('import '.self::LEGACY_ANDROID_RUNTIME_IMPORT, 'import '.self::ANDROID_RUNTIME_IMPORT, $src);
            file_put_contents($file, $src);
            $this->info('jump-client: moved Android event fork import to com.nativephp.jumpclient.');
        }

        if (str_contains($src, self::MARKER)) {
            $this->info('jump-client: Android event fork already present.');

            return self::SUCCESS;
        }

        // send*() helpers all call the JNI `nativeElementWriteEvent(EventType.…)`.
        // That external fun can't be edited, so route every call site through a
        // Kotlin `writeEvent` funnel that forks to the remote runtime when a
        // Jump session is live. (The funnel's own call uses the lowercase
        // `type` arg, so it's never rewritten by the replace below.)
        $anchor = 'fun sendPressEvent(callbackId: Int, nodeId: Int';
        if (! str_contains($src, $anchor) || ! str_contains($src, 'nativeElementWriteEvent(EventType.')) {
            $this->warn('jump-client: could not find send*/nativeElementWriteEvent anchors — Android fork NOT applied.');

            return self::SUCCESS;
        }

        // 1. import the runtime (after the package line)
        $src = preg_replace(
            '/^(package com\.nativephp\.mobile\.ui\.nativerender.*$)/m',
            "$1\n\nimport ".self::ANDROID_RUNTIME_IMPORT,
            $src,
            1
        );

        // 2. inject the funnel just before the first send* helper
        $funnel = <<<'KT'
        // [jump-client] dual-mode fork: route taps to the remote WebSocket when a
        // Jump session is live, instead of the embedded JNI event ring.
        // Returns what nativeElementWriteEvent returns (mobile 4.8+), since
        // postNativeEventToQueue uses the result in an expression.
        private fun writeEvent(type: Int, callbackId: Int, nodeId: Int, data: ByteArray?): Boolean {
            if (JumpElementRuntime.isActive) {
                JumpElementRuntime.enqueueRawEvent(type, callbackId, nodeId, data)
                return true
            }
            return nativeElementWriteEvent(type, callbackId, nodeId, data)
        }

        KT;
        $src = preg_replace('/(\s*)('.preg_quote($anchor, '/').')/', "\n\n{$funnel}$1$2", $src, 1);

        // 3. route every send* call site through the funnel
        $src = str_replace('nativeElementWriteEvent(EventType.', 'writeEvent(EventType.', $src);

        file_put_contents($file, $src);
        $this->info('jump-client: applied Android event fork to NativeElementBridge.kt.');

        return self::SUCCESS;
    }
}
