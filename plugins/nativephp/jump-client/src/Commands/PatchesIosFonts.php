<?php

namespace NativePHP\JumpClient\Commands;

use RuntimeException;

trait PatchesIosFonts
{
    /** Wire in the preview-only font resolver after NativeUI regenerates its Swift sources. */
    private function patchIosFonts(): void
    {
        $file = $this->buildPath().'/NativePHP/Bridge/Plugins/NativeUI/NativeUIFontResolver.swift';
        if (! is_file($file)) {
            return;
        }

        $src = file_get_contents($file);
        if (str_contains($src, 'JumpPreviewFonts.shared.name(')) {
            return;
        }

        // Keep ordinary aliases and bundled fonts on NativeUI's normal path.
        // Preview tokens already identify one weight and must bypass both
        // sibling searches and the resolver's permanent cache of missing files.
        $changes = [
            '        let token = aliases[token] ?? token' => <<<'SWIFT'
                    let token = aliases[token] ?? token
                    if token.hasPrefix("snf1_") {
                        return JumpPreviewFonts.shared.name(for: token) { family, weight in
                            guard let face = weightSuffixes.first(where: { $0.value == weight }) else { return nil }
                            return resolve("\(family)-\(face.suffix)")
                        }
                    }
            SWIFT,
            '    static func weightedToken(_ token: String, weight: Font.Weight) -> String {' => <<<'SWIFT'
                static func weightedToken(_ token: String, weight: Font.Weight) -> String {
                    if token.hasPrefix("snf1_") { return token }
            SWIFT,
            '        let axisWeight = variableWeight(name, weight: weight)' => <<<'SWIFT'
                    let requested = token.hasPrefix("snf1_") ? Int(token.suffix(3)) : nil
                    let axisWeight = variableWeight(name, target: requested ?? weightValue(weight))
            SWIFT,
            "private static func variableWeight(_ postScriptName: String, weight: Font.Weight) -> CGFloat? {\n        let target = weightValue(weight)" => 'private static func variableWeight(_ postScriptName: String, target: Int) -> CGFloat? {',
        ];

        foreach ($changes as $anchor => $replacement) {
            if (substr_count($src, $anchor) !== 1) {
                throw new RuntimeException('jump-client: NativeUI font resolver changed. Check the iOS font patch.');
            }
            $src = str_replace($anchor, $replacement, $src);
        }
        file_put_contents($file, $src);
    }
}
