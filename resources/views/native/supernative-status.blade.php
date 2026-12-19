<column ref="jump-preview-status" class="w-full h-full bg-[#090909]">
    <scroll-view class="w-full flex-1">
        <column class="w-full safe-area items-center pb-8">
            @include('native.home.masthead', ['showHelp' => false])

            <column class="w-full max-w-[460] items-center px-6">
                @if ($connecting)
                    <row class="w-full items-center justify-center gap-2">
                        <activity-indicator size="sm" color="#FF752F"/>
                        <text class="text-lg font-medium text-[#FCFBF8]">{{ $message ?? 'Connecting to SuperNative…' }}</text>
                    </row>
                @else
                    <row class="w-full items-center justify-center gap-2">
                        <text class="text-4xl tracking-tight font-medium text-[#FCFBF8]">{{ $message ? 'Can’t' : 'Preview' }}</text>
                        <text font="editorial" class="text-[42] text-[#FCFBF8]">{{ $message ? 'preview.' : 'ended.' }}</text>
                    </row>
                    <text class="w-full text-base text-center text-[#B9B5AE] leading-relaxed pt-3">{{ $message ?? 'To reconnect, show a new QR code in SuperNative and scan it with Jump.' }}</text>
                @endif

                <pressable @press="leavePreview" class="w-full pt-7" a11y-label="Return to Jump">
                    <row class="w-full items-center justify-center gap-3 py-4 bg-[#FF752F] rounded-full">
                        <native:icon :ios="App\Icons\Ios::ArrowLeft" :android="App\Icons\Android::ArrowBack" :size="22" color="#100B08"/>
                        <text class="text-lg font-semibold text-[#100B08]">Return to Jump</text>
                    </row>
                </pressable>
            </column>
        </column>
    </scroll-view>
</column>
