<?php

namespace NativePHP\JumpClient\Commands;

use RuntimeException;

trait PatchesIosSymbols
{
    /** Native icons, tab items and title actions all consult this generated helper. */
    private function patchIosSymbols(): void
    {
        $file = $this->buildPath().'/NativePHP/NativeUI/IconHelper.swift';
        if (! is_file($file)) {
            return;
        }
        $source = file_get_contents($file);
        if (str_contains($source, 'private func jumpRequestedSymbol(')) {
            return;
        }

        $anchor = 'func getIconForName(_ iconName: String) -> String {';
        if (substr_count($source, $anchor) !== 1 || ! str_contains($source, 'func getManualMapping(')) {
            throw new RuntimeException('jump-client: iOS icon helper changed. Check the SF Symbols patch.');
        }
        // Preserve the upstream custom icon, exact symbol and Material alias
        // behavior. NativePHP trusts dotted names even on an older OS where
        // they do not exist, so check the result before SwiftUI draws it.
        $replacement = <<<'SWIFT'
        func getIconForName(_ iconName: String) -> String {
            let requested = jumpRequestedSymbol(iconName)
            if UIImage(systemName: requested) != nil { return requested }

            // Try normalized spellings, then successively older, simpler
            // variants. Keep explicit outline / fill choices when available.
            for name in [requested, iconName] where name.utf8.count <= 128 {
                var parts = name.lowercased().split { ".-_".contains($0) }
                while !parts.isEmpty {
                    let candidate = parts.joined(separator: ".")
                    if candidate != requested && UIImage(systemName: candidate) != nil { return candidate }
                    if let alias = getManualMapping(candidate), UIImage(systemName: alias) != nil { return alias }
                    parts.removeLast()
                }
            }

            return "questionmark.circle"
        }

        private func jumpRequestedSymbol(_ iconName: String) -> String {
        SWIFT;
        file_put_contents($file, str_replace($anchor, $replacement, $source));
    }
}
