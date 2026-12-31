<?php

namespace App\Support;

use Native\Mobile\Skia\Animation;
use Native\Mobile\Skia\Node;
use Native\Mobile\Skia\Paint;
use Native\Mobile\Skia\Scene;

/** Native-clock scenes for Jump. The home screen is fully local, including its type and artwork. */
class JumpSkia
{
    /** The SuperNative crescent and solar flare from the web wordmark. */
    public static function mark(): Scene
    {
        return Scene::make(32, 32)->add(
            Node::circle(16, 16, 13, Paint::fill()->linearGradient(5, 28, 28, 4,
                ['#FF4F0000', '#FF4F0080', '#FF6A12', '#FFA64A', '#FFE3BD'], [0, 0.36, 0.68, 0.88, 1])),
            Node::circle(14.1, 17.9, 12.1, Paint::fill('#090909')),
            Node::circle(24.2, 7.8, 6, Paint::fill()->radialGradient(24.2, 7.8, 6,
                ['#FFF8EF', '#FFC884', '#FF6A1266', '#FF4F0000'], [0, 0.26, 0.6, 1])),
        );
    }

    /** Stationery for the trusted account card. No project assets or instructions. */
    public static function accountSeal(bool $darkInk): Scene
    {
        $ink = $darkInk ? '#111111' : '#FFFFFF';
        $scene = Scene::make(88, 88);
        for ($i = 0; $i < 12; $i++) {
            $angle = deg2rad(30 * $i);
            $scene->add(Node::circle(
                44 + 18 * cos($angle), 44 + 18 * sin($angle), 23,
                Paint::stroke($ink, 1.2)->opacity(0.55),
            ));
        }

        return $scene->add(Node::circle(44, 44, 3, Paint::fill($ink)));
    }

    public static function hero(): Scene
    {
        // The photographed rim is centred at (49.5%, 37.1%) of the square image.
        // Keep the horizon still. Only the glint and a few floating embers move.
        $scene = Scene::make(390, 346)
            ->asset('eclipse', file_get_contents(resource_path('images/supernative-eclipse.webp')))
            ->asset('serif', file_get_contents(resource_path('fonts/InstrumentSerif-Italic.ttf')), 'font')
            ->add(
                Node::image('eclipse', 0, 0, 390, 390),
                Node::rect(0, 0, 390, 346, Paint::fill()->linearGradient(0, 0, 0, 346,
                    ['#090909', '#09090900', '#09090900', '#090909'], [0, 0.13, 0.79, 1])),
                Node::rect(0, 0, 390, 346, Paint::fill()->linearGradient(0, 0, 390, 0,
                    ['#090909', '#09090900', '#09090900', '#090909'], [0, 0.1, 0.9, 1])),
                Node::text('Jump', 134, 161, 66, Paint::fill('#FCFBF8'), 'serif'),
                Node::circle(0, 0, 48, Paint::fill()->radialGradient(0, 0, 48, ['#FFF9DE', '#FF9C4277', '#FF590000']))
                    ->transform(257.8, 80.7, scaleY: 0.08)
                    ->animate('opacity', Animation::between(0.18, 0.95, 3.75, 'easeInOut', 'mirror'))
                    ->animate('scaleX', Animation::between(0.55, 1.2, 3.75, 'easeInOut', 'mirror')),
            );

        // Deterministic angles and lifetimes keep the scene stable through LAN events.
        // Skia owns playback and automatically pauses on devices with reduced motion.
        for ($i = 0; $i < 26; $i++) {
            $angle = deg2rad($i * 137.508);
            $duration = 5 + fmod(($i + 1) * 0.372, 1) * 5;
            $distance = 118 + ($i * 13 % 22);
            $drift = $i * 7 % 19 - 9;
            $x = cos($angle);
            $y = sin($angle);
            $scene->add(
                Node::circle(0, 0, 4, Paint::fill()->radialGradient(0, 0, 4,
                    ['#FFFBDC', '#FFDA80', '#FF832570', '#FF520000'], [0, 0.14, 0.34, 1]))
                    ->animate('translateX', Animation::between(193 + 92 * $x, 193 + $distance * $x - $drift * $y, $duration, 'easeOut'))
                    ->animate('translateY', Animation::between(145 + 91 * $y, 145 + $distance * $y + $drift * $x, $duration, 'easeOut'))
                    ->animate('opacity', Animation::sequence(
                        Animation::between(0, 0.94, $duration * 0.16, 'easeOut', 'once'),
                        Animation::between(0.94, 0, $duration * 0.84, 'easeInOut', 'once'),
                    )->repeat()),
            );
        }

        return $scene;
    }

    /**
     * Quiet backdrop for a docs section card (160×140): a soft red glow behind
     * the centered icon that slowly breathes, plus two faint dots orbiting it.
     * `$seed` (the card's index) shifts speeds and phase so a grid of cards
     * never pulses in sync. Transparent, low alpha — it should barely register.
     */
    public static function sectionCard(int $seed = 0): Scene
    {
        $breath = 3.6 + ($seed % 4) * 0.45;
        $orbit = 16 + ($seed % 5) * 2.5;
        $hold = fn (float $secs) => Animation::between(0, 0, max($secs, 0.001), 'linear', 'once');
        $delay = ($seed % 4) * 0.7;

        $pulse = fn (float $from, float $to) => Animation::sequence(
            Animation::between($from, $from, max($delay, 0.001), 'linear', 'once'),
            Animation::between($from, $to, $breath, 'easeInOut', 'once'),
            Animation::between($to, $from, $breath, 'easeInOut', 'once'),
        )->repeat('loop');

        $scene = Scene::make(160, 140)->add(
            Node::circle(0, 0, 66, Paint::fill()->radialGradient(0, 0, 66, ['#EF444438', '#EF444400']))
                ->transform(80, 54)
                ->animate('scaleX', $pulse(0.85, 1.15))
                ->animate('scaleY', $pulse(0.85, 1.15))
                ->animate('opacity', $pulse(0.55, 1)),
        );

        foreach ([[34, 2.2, 1, '#EF4444', 0.0], [48, 1.6, -1, '#FFB86B', 90.0]] as [$radius, $size, $dir, $color, $offset]) {
            $scene->add(
                Node::group([Node::circle($radius, 0, $size, Paint::fill($color)->opacity(0.55))])
                    ->transform(80, 54, $offset)
                    ->animate('rotation', Animation::between($offset, $offset + 360 * $dir, $orbit, 'linear', 'loop')),
            );
        }

        return $scene;
    }

    /** Spinning red sweep ring with a pulsing core — the loading indicator. */
    public static function loader(): Scene
    {
        $c = 40;

        return Scene::make(80, 80)->add(
            Node::circle($c, $c, 26, Paint::stroke('#DC262633', 4)),
            Node::circle(0, 0, 26, Paint::stroke('#DC2626', 4)->cap('round')->sweepGradient(0, 0, ['#DC262600', '#DC2626', '#FFB86B']))
                ->transform($c, $c)
                ->animate('rotation', Animation::between(0, 360, 1.1, 'linear', 'loop')),
            Node::circle(0, 0, 5, Paint::fill('#DC2626'))
                ->transform($c, $c)
                ->animate('scaleX', Animation::between(0.7, 1.15, 0.8, 'easeInOut', 'mirror'))
                ->animate('scaleY', Animation::between(0.7, 1.15, 0.8, 'easeInOut', 'mirror')),
        );
    }

    /** Expanding ripples while discovering nearby servers. */
    public static function radar(): Scene
    {
        $scene = Scene::make(32, 32)->add(Node::circle(16, 16, 3, Paint::fill('#FF985B')));

        foreach ([1.7, 2.6] as $secs) {
            $scene->add(
                Node::circle(0, 0, 8, Paint::stroke('#FF985B', 1.6))
                    ->transform(16, 16)
                    ->animate('scaleX', Animation::between(0.4, 1.8, $secs, 'easeOut', 'loop'))
                    ->animate('scaleY', Animation::between(0.4, 1.8, $secs, 'easeOut', 'loop'))
                    ->animate('opacity', Animation::between(0.85, 0, $secs, 'easeOut', 'loop')),
            );
        }

        return $scene;
    }

    /** Soft pulsing orb with two orbiting sparks — idle/empty states. */
    public static function idle(): Scene
    {
        $scene = Scene::make(120, 90)->add(
            Node::circle(0, 0, 26, Paint::fill()->radialGradient(0, 0, 26, ['#DC262655', '#DC262600']))
                ->transform(60, 45)
                ->animate('scaleX', Animation::between(0.85, 1.1, 2.4, 'easeInOut', 'mirror'))
                ->animate('scaleY', Animation::between(0.85, 1.1, 2.4, 'easeInOut', 'mirror')),
            Node::circle(60, 45, 4, Paint::fill('#DC2626')),
        );

        foreach ([[26, 6, 4.8, 1, '#FFB86B'], [36, 4.5, 7.2, -1, '#DC2626']] as [$radius, $size, $secs, $dir, $color]) {
            $scene->add(
                Node::group([Node::circle($radius, 0, $size / 2, Paint::fill($color))])
                    ->transform(60, 45)
                    ->animate('rotation', Animation::between(0, 360 * $dir, $secs, 'linear', 'loop')),
            );
        }

        return $scene;
    }
}
