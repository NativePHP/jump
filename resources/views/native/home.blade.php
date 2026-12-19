<column ref="jump-launcher" class="w-full h-full bg-[#090909]">
    <scroll-view class="w-full flex-1">
        <column class="w-full safe-area items-center pb-8">
            <row class="w-full px-5 pt-3 items-center justify-between">
                <row class="items-center gap-2">
                    <skia-canvas :scene="App\Support\JumpSkia::mark()" fit="contain"
                                 canvas-id="supernative-mark" class="w-[32] h-[32]"/>
                    <text class="text-xl tracking-tight font-semibold text-[#FCFBF8]">SuperNative</text>
                </row>
                <pressable @press="openHow">
                    <row class="h-[44] items-center px-2 gap-2">
                        <native:icon :ios="App\Icons\Ios::QuestionmarkCircle" :android="App\Icons\Android::HelpOutline" :size="18" color="#D9D5CF"/>
                        <text class="text-sm font-medium text-[#D9D5CF]">How it works</text>
                    </row>
                </pressable>
            </row>

            <skia-canvas :scene="App\Support\JumpSkia::hero()" fit="contain" animated
                         canvas-id="jump-hero" a11y-label="Jump" class="w-full h-[352]"/>

            <column class="w-full max-w-[460] items-center px-6">
                <row class="w-full items-center justify-center gap-2">
                    <text class="text-4xl tracking-tight font-medium text-[#FCFBF8]">Your app,</text>
                    <text font="editorial" class="text-[42] text-[#FCFBF8]">live.</text>
                </row>
                <text class="w-full text-base text-center text-[#B9B5AE] leading-relaxed pt-3">In SuperNative, choose Preview in Jump and scan the code to open your app here.</text>

                @if ($invalidCode)
                    <text class="w-full text-sm text-center text-[#FFAB79] pt-4">That code didn’t work. Show a new QR code in SuperNative and scan again.</text>
                @endif

                <pressable @press="scan" class="w-full pt-7">
                    <row class="w-full items-center justify-center gap-3 py-4 bg-[#FF752F] rounded-full">
                        <native:icon :ios="App\Icons\Ios::QrcodeViewfinder" :android="App\Icons\Android::QrCodeScanner" :size="23" color="#100B08"/>
                        <text class="text-lg font-semibold text-[#100B08]">Scan QR code</text>
                    </row>
                </pressable>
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
                    ['Open your project', 'Go to app.supernative.app on your computer. In the canvas, choose Preview in Jump.'],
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
