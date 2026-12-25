<?php

namespace NativePHP\JumpClient\Commands;

use RuntimeException;

trait PatchesAndroidHome
{
    /** The launcher and preview status always have a near-black backdrop, even on a light device. */
    private function patchAndroidHome(): void
    {
        $file = $this->buildPath().'/app/src/main/java/com/nativephp/mobile/ui/MainActivity.kt';
        if (! is_file($file)) {
            return;
        }

        $source = file_get_contents($file);
        $oldCheck = 'getString("ref") == "jump-launcher"';
        $check = 'getString("ref")?.let { it == "jump-launcher" || it == "jump-preview-status" } == true';
        if (str_contains($source, 'val jumpLauncherVisible by remember')) {
            // Incremental builds can already have the launcher-only hook.
            if (! str_contains($source, $check) && (substr_count($source, $oldCheck) !== 1
                || file_put_contents($file, str_replace($oldCheck, $check, $source)) === false)) {
                throw new RuntimeException('jump-client: could not update the Android system bars hook.');
            }

            return;
        }

        $anchor = '                                    NativeUIContent()';
        if (substr_count($source, $anchor) !== 1 || ! str_contains($source, 'private fun configureStatusBar()')) {
            throw new RuntimeException('jump-client: review the Android system bars hook after shell changes.');
        }

        // React to screen changes, not every incoming preview frame. MainActivity
        // reapplies its configured style on configuration changes, so repeat the
        // override there and hand control back when entering a preview.
        $hook = <<<KOTLIN
                                            val jumpLauncherVisible by remember {
                                                derivedStateOf {
                                                    NativeUIBridge.currentTree.value?.root?.props?.{$check}
                                                }
                                            }
                                            if (jumpLauncherVisible) {
                                                DisposableEffect(androidx.compose.ui.platform.LocalConfiguration.current) {
                                                    val bars = WindowInsetsControllerCompat(window, window.decorView)
                                                    bars.isAppearanceLightStatusBars = false
                                                    bars.isAppearanceLightNavigationBars = false
                                                    onDispose { configureStatusBar() }
                                                }
                                            }
        KOTLIN;

        if (file_put_contents($file, str_replace($anchor, $hook."\n".$anchor, $source)) === false) {
            throw new RuntimeException('jump-client: could not install the launcher system bars hook.');
        }
    }
}
