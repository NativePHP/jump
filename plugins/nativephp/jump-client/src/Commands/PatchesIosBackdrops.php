<?php

namespace NativePHP\JumpClient\Commands;

use RuntimeException;

trait PatchesIosBackdrops
{
    /** SwiftUI extends shape fills through the status bar, but images stop at the safe edge. */
    private function patchIosBackdrops(): void
    {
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
