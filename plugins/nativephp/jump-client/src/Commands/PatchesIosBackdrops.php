<?php

namespace NativePHP\JumpClient\Commands;

use RuntimeException;

trait PatchesIosBackdrops
{
    /** Keep the header paint outside the navigation and sheet content insets. */
    private function patchIosStatusBar(): void
    {
        $file = $this->buildPath().'/NativePHP/ContentView.swift';
        if (! is_file($file)) {
            return;
        }
        $source = file_get_contents($file);
        if (str_contains($source, 'JumpPreviewStatusBar(rgb:')) {
            return;
        }

        $anchor = <<<'SWIFT'
                .overlay {
                    HeroFlightOverlay()
                }
        SWIFT;
        if (substr_count($source, $anchor) !== 1) {
            throw new RuntimeException('jump-client: ContentView changed. Check the preview status bar patch.');
        }

        // One anchor for the current tree. Inactive tabs and outgoing screens
        // can stay mounted and must not leave a strip on top of the new view.
        $overlay = <<<'SWIFT'
                .overlay {
                    if nativeUIBridge.isActive, let root = nativeUIBridge.currentTree?.root,
                       let rgb = JumpHeaderPaint.rgb(in: root, dark: colorScheme == .dark) {
                        JumpPreviewStatusBar(rgb: rgb)
                            .allowsHitTesting(false)
                            .accessibilityHidden(true)
                            .transition(.identity)
                    }
                }
        SWIFT;
        file_put_contents($file, str_replace($anchor, $anchor."\n".$overlay, $source));
    }

    /** SwiftUI extends shape fills through the status bar, but images stop at the safe edge. */
    private function patchIosBackdrops(): void
    {
        $this->patchIosStatusBar();

        $file = $this->buildPath().'/NativePHP/Bridge/Plugins/NativeUI/NativeUIColumnRenderer.swift';
        if (! is_file($file)) {
            return;
        }
        $source = file_get_contents($file);
        if (str_contains($source, 'jump-supernative-backdrop-')) {
            return;
        }

        $anchor = <<<'SWIFT'
                            NodeView(node: child)
                                .equatable()
        SWIFT;
        if (substr_count($source, $anchor) !== 1 || ! str_contains($source, 'ForEach(children) { child in')) {
            throw new RuntimeException('jump-client: NativeUI column renderer changed. Check the preview backdrop patch.');
        }

        // GeometryReader fills the original absolute slot. Only its decoration
        // extends upward. Its bottom edge, siblings and keyboard sizing stay put.
        $replacement = <<<'SWIFT'
                            if child.layout?.positionType == PositionType.absolute,
                               child.props.getString("ref").hasPrefix("jump-supernative-backdrop-") {
                                GeometryReader { box in
                                    let top = max(0, box.frame(in: .global).minY)
                                    let height = box.size.height + top
                                    NodeView(node: child)
                                        .equatable()
                                        .environment(\.availableHeight, height)
                                        .frame(width: box.size.width, height: height)
                                        .offset(y: -top)
                                }
                                .allowsHitTesting(false)
                                .accessibilityHidden(true)
                            } else {
                                NodeView(node: child)
                                    .equatable()
                            }
        SWIFT;
        file_put_contents($file, str_replace($anchor, $replacement, $source));
    }
}
