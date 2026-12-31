<?php

namespace NativePHP\JumpClient\Commands;

use RuntimeException;

trait PatchesAndroidFonts
{
    /** Install the Jump-only branch before Native UI caches a missing face as null. */
    private function patchAndroidFonts(): void
    {
        $file = $this->buildPath().'/app/src/nativephp/kotlin/com/nativephp/plugins/native_ui/ui/NativeUIFontResolver.kt';
        if (! is_file($file)) {
            $this->warn('jump-client: no Android NativeUIFontResolver in this shell.');

            return;
        }

        $source = file_get_contents($file);
        $marker = 'com.nativephp.jumpclient.JumpPreviewFonts.resolve(';
        if (str_contains($source, $marker)) {
            return;
        }

        $anchor = '        val token = aliases[token] ?: token';
        $cache = strpos($source, 'if (cache.containsKey(token))');
        if (substr_count($source, $anchor) !== 1 || $cache === false || strpos($source, $anchor) > $cache) {
            throw new RuntimeException('jump-client: Android font resolver changed. Check the font alias and cache hooks.');
        }

        $hook = <<<'KOTLIN'

                if (token.startsWith("snf1_")) {
                    return com.nativephp.jumpclient.JumpPreviewFonts.resolve(context, token) { face, weight ->
                        assetPath(context.assets, face)?.let { path ->
                            FontFamily(Font(path = path, assetManager = context.assets, weight = FontWeight(weight)))
                        }
                    }
                }
        KOTLIN;

        if (file_put_contents($file, str_replace($anchor, $anchor.$hook, $source)) === false) {
            throw new RuntimeException('jump-client: could not install the Android font resolver.');
        }
        $this->info('jump-client: enabled cached SuperNative preview fonts on Android.');
    }
}
