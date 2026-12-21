<?php

namespace App\NativeComponents;

use App\NativeComponents\Concerns\InteractsWithDiscovery;
use App\Support\DiscoveredServers;
use App\Support\JumpCode;
use Illuminate\View\View;
use Native\Mobile\Attributes\On;
use Native\Mobile\Edge\NativeComponent;
use Native\Mobile\Edge\Transition;
use Native\Mobile\Events\Scanner\CodeScanned;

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

    public function myApps(): void
    {
        $this->navigate('/companion', ['fromButton' => true]);
    }

    public function scan(): void
    {
        $this->invalidCode = false;
        JumpCode::scan();
    }

    #[On(CodeScanned::class)]
    public function codeScanned(string $data, ?string $id = null): void
    {
        // A late result from a dismissed preview cannot launch a new session here.
        if (str_starts_with($id ?? '', 'reconnect-')) {
            return;
        }

        $code = JumpCode::parse($data);
        $this->invalidCode = $code === null;
        if (isset($code['project'])) {
            $this->navigate('/jump/preview/'.$code['project']);
        } elseif (isset($code['ticket'])) {
            app()->instance('jump.pending-supernative', $code['ticket']);
            $this->navigate('/supernative', transition: Transition::SlideFromBottom);
        } elseif ($code) {
            $this->connect($code['host'], $code['port']);
        }
    }

    public function onResume(): void
    {
        // Local sessions take over the launcher and need its first-run exit hint.
        if (app()->bound('jump.pending-local')) {
            $local = app('jump.pending-local');
            app()->forgetInstance('jump.pending-local');
            $this->connect($local['host'], $local['port']);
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
