<?php

namespace App\NativeComponents\Layouts;

use App\Icons\Android;
use App\Icons\Ios;
use Native\Mobile\Edge\Layouts\Builders\NavAction;
use Native\Mobile\Edge\Layouts\Builders\NavBar;
use Native\Mobile\Edge\Layouts\NativeLayout;
use Native\Mobile\Edge\NativeComponent;

/** A cold deep link has no previous screen, so also offer a direct route to Jump. */
class AppStackLayout extends NativeLayout
{
    public function usesNativeChrome(): bool
    {
        return true;
    }

    public function navBar(NativeComponent $screen): ?NavBar
    {
        return NavBar::make()
            ->back()
            ->title($screen->navTitle())
            ->action(
                NavAction::make('jump-home')
                    ->icon(ios: Ios::House, android: Android::Home)
                    ->url('/')
                    ->a11yLabel('Jump home')
            );
    }
}
