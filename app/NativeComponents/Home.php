<?php

namespace App\NativeComponents;

use App\NativeComponents\Concerns\InteractsWithDiscovery;
use App\Support\DiscoveredServers;
use Illuminate\View\View;
use Native\Mobile\Attributes\On;
use Native\Mobile\Edge\NativeComponent;
use Native\Mobile\Events\Scanner\CodeScanned;
use Native\Mobile\Facades\Scanner;

/** SuperNative preview launcher. LAN discovery remains available alongside cloud QR pairing. */
class Home extends NativeComponent
{
    use InteractsWithDiscovery;

    protected bool $hidesNavBar = true;

    public bool $showHow = false;

    public bool $invalidCode = false;

    public function navTitle(): string
    {
        return 'Jump';
    }

    public function mount(): void
    {
        $this->startDiscovery();
    }

    public function scan(): void
    {
        $this->invalidCode = false;
        Scanner::scan()->prompt('Scan a SuperNative or local Jump QR code');
    }

    /**
     * A scanned jump://connect?host=&port= QR connects to that dev server.
     * Routed through the trait's connect() so the first-time escape-hatch
     * coaching sheet gates this path too.
     */
    #[On(CodeScanned::class)]
    public function codeScanned(string $data): void
    {
        $this->invalidCode = false;
        // Never treat a malformed cloud QR as a LAN host/port instruction.
        if (str_starts_with(strtolower($data), 'jump://supernative')) {
            if (preg_match('~^jump://supernative\?ticket=([a-zA-Z0-9]{64})$~D', $data, $match)) {
                // Keep this out of navigation URLs, history and public state.
                app()->instance('jump.pending-supernative', $match[1]);
                $this->navigate('/supernative');
            } else {
                $this->invalidCode = true;
            }

            return;
        }

        if (preg_match('#[?&]host=([^&]+).*?[?&]port=([^&]+)#', $data, $m)
            || preg_match('#"host"\s*:\s*"([^"]+)".*?"port"\s*:\s*"?([^",}]+)#', $data, $m)) {
            $this->connect(urldecode($m[1]), urldecode($m[2]));
        } else {
            $this->invalidCode = true;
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

    public function render(): View
    {
        return view('native.home', ['servers' => app(DiscoveredServers::class)->all()]);
    }
}
