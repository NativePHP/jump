<?php

namespace NativePHP\JumpClient\Commands;

use RuntimeException;

trait PatchesAndroidHome
{
    /** The launcher always has a near-black backdrop, even on a light device. */
    private function patchAndroidHome(): void
    {
        $file = $this->buildPath().'/app/src/main/java/com/nativephp/mobile/ui/MainActivity.kt';
        if (! is_file($file)) {
            return;
        }

        $source = file_get_contents($file);
        if (str_contains($source, 'val jumpLauncherVisible by remember')) {
            return;
        }

        $anchor = '                                    NativeUIContent()';
        if (substr_count($source, $anchor) !== 1 || ! str_contains($source, 'private fun configureStatusBar()')) {
            throw new RuntimeException('jump-client: review the Android system bars hook after shell changes.');
        }

        // React to screen changes, not every incoming preview frame. MainActivity
        // reapplies its configured style on configuration changes, so repeat the
        // override there and hand control back as soon as the launcher leaves.
        $hook = <<<'KOTLIN'
                                            val jumpLauncherVisible by remember {
                                                derivedStateOf {
                                                    NativeUIBridge.currentTree.value?.root?.props?.getString("ref") == "jump-launcher"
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
