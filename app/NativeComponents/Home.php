<?php

namespace App\NativeComponents;

use App\NativeComponents\Concerns\InteractsWithDiscovery;
use App\NativeComponents\Concerns\SearchesDocs;
use App\NativeComponents\Layouts\JumpTabsLayout;
use App\Support\DiscoveredServers;
use App\Support\DocsIndex;
use Illuminate\View\View;
use Native\Mobile\Attributes\On;
use Native\Mobile\Edge\NativeComponent;
use Native\Mobile\Events\Scanner\CodeScanned;
use Native\Mobile\Facades\Scanner;

/**
 * Scanner tab — the Jump home / launcher.
 *
 * Marketing hero + Playground card + quick-access cards. LAN dev-server
 * discovery is now app-wide: the "N servers nearby" pill floats over every tab
 * from {@see JumpTabsLayout} and its state lives
 * in {@see DiscoveredServers} (fed via {@see InteractsWithDiscovery}).
 * Scanning a jump:// QR still connects from here.
 */
class Home extends NativeComponent
{
    use InteractsWithDiscovery;
    use SearchesDocs;

    protected bool $hidesNavBar = true;

    public bool $showHow = false;

    public function navTitle(): string
    {
        return 'Jump';
    }

    public function mount(): void
    {
        $this->startDiscovery();

        // Home is the first screen, so this is app launch: fetch the docs in
        // the background now so the Docs tab and search never wait on them.
        DocsIndex::refreshInBackground();
    }

    public function scan(): void
    {
        Scanner::scan()->prompt('Scan a Jump QR code');
    }

    /**
     * A scanned jump://connect?host=&port= QR connects to that dev server.
     * Routed through the trait's connect() so the first-time escape-hatch
     * coaching sheet gates this path too.
     */
    #[On(CodeScanned::class)]
    public function codeScanned(string $data): void
    {
        // Never treat a malformed cloud QR as a LAN host/port instruction.
        if (str_starts_with(strtolower($data), 'jump://supernative')) {
            if (preg_match('~^jump://supernative\?ticket=([a-zA-Z0-9]{64})$~D', $data, $match)) {
                // Keep this out of navigation URLs, history and public state.
                app()->instance('jump.pending-supernative', $match[1]);
                $this->navigate('/supernative');
            }

            return;
        }

        if (preg_match('#[?&]host=([^&]+).*?[?&]port=([^&]+)#', $data, $m)
            || preg_match('#"host"\s*:\s*"([^"]+)".*?"port"\s*:\s*"?([^",}]+)#', $data, $m)) {
            $this->connect(urldecode($m[1]), urldecode($m[2]));
        }
    }

    public function openHow(): void
    {
        $this->showHow = true;
    }

    /**
     * Idempotent close. The bottom-sheet fires @dismiss on its own slide-down
     * animation, so tapping the X (which also closes) must not toggle — a
     * toggle would flip false→true off the second event and reopen the sheet.
     */
    public function closeHow(): void
    {
        $this->showHow = false;
    }

    public function playground(): void
    {
        $this->navigate('/playground');
    }

    public function goDocs(): void
    {
        $this->navigate('/docs');
    }

    public function goVideos(): void
    {
        $this->navigate('/videos');
    }

    public function render(): View
    {
        return view('native.home');
    }
}
