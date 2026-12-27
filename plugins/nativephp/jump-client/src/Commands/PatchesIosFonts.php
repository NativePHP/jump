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
        // Imported font menus may select a built-in iOS face without a bundled file.
        if (! str_contains($src, 'let previewSystemFaces')) {
            $anchor = '        let token = aliases[token] ?? token';
            if (substr_count($src, $anchor) !== 1) {
                throw new RuntimeException('jump-client: NativeUI font resolver changed. Check the iOS system fonts.');
            }
            $src = str_replace($anchor, $anchor."\n".<<<'SWIFT'
                    let previewSystemFaces = ["HelveticaNeue-Bold", "AvenirNext-Bold", "Georgia-Bold",
                                              "Baskerville-Bold", "Optima-Bold", "ChalkboardSE-Bold"]
                    if previewSystemFaces.contains(token), UIFont(name: token, size: 16) != nil { return token }
            SWIFT, $src);
        }
        if (str_contains($src, 'JumpPreviewFonts.shared.name(')) {
            file_put_contents($file, $src);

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

    /** iOS draws large titles itself. Give its bar the preview's downloaded font. */
    private function patchIosTitleFonts(): void
    {
        $dir = $this->buildPath().'/NativePHP/NativeRender/';
        $mode = '            .navigationBarTitleDisplayMode(titleDisplayMode)'."\n";
        foreach ([
            'NativeRootStackRenderer.swift' => [
                '.navigationTitle(title)'."\n".$mode => 'font_name',
                '.font(chromeFontName.map { .custom($0, size: 17).weight(.semibold) } ?? .headline)' => '.font(JumpPreviewTitleFont.inline(chromeFontName, token: root.props.getString("font_name", default: "")))',
            ],
            'NativeRootTabsRenderer.swift' => ['.navigationTitle(title)'."\n".$mode => 'nav_font_name'],
        ] as $name => $changes) {
            if (! is_file($dir.$name)) {
                continue;
            }
            $source = file_get_contents($dir.$name);
            if (str_contains($source, 'JumpPreviewTitleFont(')) {
                continue;
            }
            foreach ($changes as $anchor => $change) {
                if (substr_count($source, $anchor) !== 1) {
                    throw new RuntimeException("jump-client: {$name} changed. Check the preview title fonts.");
                }
                $source = str_replace($anchor, str_ends_with($change, 'font_name')
                    ? $anchor.'            .background { JumpPreviewTitleFont(root, font: "'.$change.'") }'."\n"
                    : $change, $source);
            }
            file_put_contents($dir.$name, $source);
        }
    }
}
