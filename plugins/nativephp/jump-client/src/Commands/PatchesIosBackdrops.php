<?php

namespace NativePHP\JumpClient\Commands;

use RuntimeException;

trait PatchesIosBackdrops
{
    /** Scale the monogram with its tile and immediately hide the original under the moving copy. */
    private function patchProjectIcons(): void
    {
        $dir = $this->buildPath().'/NativePHP/NativeRender/';
        $opacity = '.opacity(store.hidden.contains(ref) ? 0 : 1)';
        foreach ([
            'HeroFlightOverlay.swift' => [
                'flight.node.type == "text", target.width > 0',
                '(flight.node.type == "text" || flight.ref.hasPrefix("project-icon-")), target.width > 0',
            ],
            'NodeHeroModifier.swift' => [
                $opacity,
                $opacity."\n                ".'.animation(nil, value: store.hidden.contains(ref))',
            ],
        ] as $file => [$anchor, $replacement]) {
            if (! is_file($dir.$file)) {
                continue;
            }
            $source = file_get_contents($dir.$file);
            if (str_contains($source, $replacement)) {
                continue;
            }
            if (substr_count($source, $anchor) !== 1) {
                throw new RuntimeException("jump-client: check project icon transitions in {$file} for this Mobile version.");
            }
            file_put_contents($dir.$file, str_replace($anchor, $replacement, $source));
        }
    }

    /** Fade an opaque page as one layer. Only the front page owns taps and VoiceOver. */
    private function patchIosPageLayers(): void
    {
        $file = $this->buildPath().'/NativePHP/ContentView.swift';
        if (! is_file($file)) {
            return;
        }
        $original = $source = file_get_contents($file);
        $renderer = 'NativeTreeRenderer(tree: screen.tree)';
        $preview = 'JumpPreviewLayer(tree: screen.tree)';
        if (! str_contains($source, $preview)) {
            if (substr_count($source, $renderer) !== 1) {
                throw new RuntimeException('jump-client: ContentView changed. Check the preview renderer.');
            }
            $source = str_replace($renderer, $preview, $source);
        }
        if (str_contains($source, '.accessibilityHidden(screen.isOutgoing)')) {
            if ($source !== $original) {
                file_put_contents($file, $source);
            }

            return;
        }

        $transition = '.transition(nativeScreenTransition(for: nativeUIBridge.pendingTransition))';
        $swipe = '.modifier(RootBackSwipeModifier(role: screen.swipeRole))';
        if (substr_count($source, $transition) !== 1 || substr_count($source, $swipe) !== 1) {
            throw new RuntimeException('jump-client: ContentView changed. Check the screen transition layers.');
        }
        $indent = "\n                            ";
        file_put_contents($file, strtr($source, [
            $transition => '.compositingGroup()'.$indent.$transition,
            $swipe => $swipe.$indent.'.allowsHitTesting(!screen.isOutgoing)'.$indent.'.accessibilityHidden(screen.isOutgoing)',
        ]));
    }

    /** Keep the header paint outside the navigation and sheet content insets. */
    private function patchIosStatusBar(): void
    {
        $file = $this->buildPath().'/NativePHP/ContentView.swift';
        if (! is_file($file)) {
            return;
        }
        $source = file_get_contents($file);
        if (str_contains($source, 'JumpHeaderPaint.fixedDark(')) {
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
        // Apply once above the navigation stack. Outgoing screens must not
        // compete for the presentation's appearance during transitions.
        $scheme = <<<'SWIFT'
                .preferredColorScheme(
                    JumpHeaderPaint.fixedDark(nativeUIBridge.isActive ? nativeUIBridge.currentTree?.root : nil)
                        .map { $0 ? ColorScheme.dark : ColorScheme.light }
                )
        SWIFT;
        $addition = str_contains($source, 'JumpPreviewStatusBar(rgb:') ? $scheme : $scheme."\n".$overlay;
        file_put_contents($file, str_replace($anchor, $anchor."\n".$addition, $source));
    }

    /** SwiftUI extends shape fills through the status bar, but images stop at the safe edge. */
    private function patchIosBackdrops(): void
    {
        $this->patchIosStatusBar();
        $this->patchIosPageLayers();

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
