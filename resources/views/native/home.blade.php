<column ref="jump-launcher" class="w-full h-full bg-[#090909]">
    <scroll-view class="w-full flex-1">
        <column class="w-full safe-area items-center pb-8">
            @include('native.home.masthead', ['showHelp' => true])

            <column class="w-full max-w-[460] items-center px-6">
                <row class="w-full items-center justify-center gap-2">
                    <text class="text-4xl tracking-tight font-medium text-[#FCFBF8]">Your app,</text>
                    <text font="editorial" class="text-[42] text-[#FCFBF8]">live.</text>
                </row>
                <text class="w-full text-base text-center text-[#B9B5AE] leading-relaxed pt-3">Sign in to create an app or scan a code to preview one.</text>

                @if ($invalidCode)
                    <text class="w-full text-sm text-center text-[#FFAB79] pt-4">That code didn’t work. Show a new QR code in SuperNative and scan again.</text>
                @endif

                <pressable :_press="$buttons->bind('myApps')" class="w-full py-4 mt-5 rounded-full bg-[#FB995F] items-center">
                    <row class="items-center justify-center gap-2">
                        @if ($buttons->loading('myApps'))
                            <activity-indicator size="sm" color="#17110B" a11y-label="Loading apps"/>
                        @endif
                        <text class="font-semibold text-base text-[#17110B]">My apps</text>
                    </row>
                </pressable>
                @include('native.home.scan-button')
                <pressable @press="toggleServers" class="w-full mt-3">
                    <row class="w-full items-center justify-center gap-2 px-3 py-4 rounded-full border border-[#363330]">
                        <skia-canvas :scene="App\Support\JumpSkia::radar()" fit="contain" animated
                                     canvas-id="radar" class="w-[22] h-[22]"/>
                        <text class="text-base font-medium text-[#FCFBF8]">{{ count($servers) === 0 ? 'Nearby servers' : (count($servers) === 1 ? '1 server nearby' : count($servers).' servers nearby') }}</text>
                    </row>
                </pressable>
            </column>
        </column>
    </scroll-view>

    <bottom-sheet :visible="$showHow" @dismiss="closeHow" detents="large">
        <scroll-view class="w-full h-full bg-theme-surface">
            <column class="w-full px-6 pt-5 pb-10 gap-6">
                <row class="w-full items-center justify-between">
                    <text class="text-2xl font-semibold text-theme-on-surface">How it works</text>
                    <pressable @press="closeHow" class="p-3" a11y-label="Close">
                        <native:icon :ios="App\Icons\Ios::Xmark" :android="App\Icons\Android::Close" :size="20" :color="theme('on-surface-variant')"/>
                    </pressable>
                </row>
                @foreach ([
                    ['Open your project', 'Go to studio.supernative.app on your computer. In the canvas, choose Preview in Jump.'],
                    ['Connect this phone', 'Show the QR code on your computer, then tap Scan QR code in Jump. Each code works once.'],
                    ['Preview and give feedback', 'Watch your edits appear here. Shake your phone to show the controls, send a comment or leave the preview.'],
                ] as $index => [$title, $body])
                    <row class="w-full items-start gap-4">
                        <text class="font-mono text-sm text-[#BC5019] dark:text-[#FF985B] pt-1">0{{ $index + 1 }}</text>
                        <column class="flex-1 gap-1">
                            <text class="font-semibold text-lg text-theme-on-surface">{{ $title }}</text>
                            <text class="text-base leading-relaxed text-theme-on-surface-variant">{{ $body }}</text>
                        </column>
                    </row>
                @endforeach
                <column class="w-full gap-2 p-4 rounded-2xl bg-theme-surface-variant">
                    <text class="text-base font-semibold text-theme-on-surface">Working locally?</text>
                    <text class="text-base leading-relaxed text-theme-on-surface-variant">Run php artisan native:jump on your computer. On the same Wi-Fi, scan the terminal QR code or tap Nearby servers. No SuperNative account needed.</text>
                </column>
            </column>
        </scroll-view>
    </bottom-sheet>
    @include('native.home.connection-sheets')
</column>
