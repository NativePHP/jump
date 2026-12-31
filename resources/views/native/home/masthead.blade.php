<row class="w-full px-5 pt-3 items-center justify-between">
    <row class="items-center gap-2">
        <skia-canvas :scene="App\Support\JumpSkia::mark()" fit="contain"
                     canvas-id="supernative-mark" class="w-[32] h-[32]"/>
        <text class="text-xl tracking-tight font-semibold text-[#FCFBF8]">SuperNative</text>
    </row>
    @if ($showHelp)
        <pressable @press="openHow">
            <row class="h-[44] items-center px-2 gap-2">
                <native:icon :ios="App\Icons\Ios::QuestionmarkCircle" :android="App\Icons\Android::HelpOutline" :size="18" color="#D9D5CF"/>
                <text class="text-sm font-medium text-[#D9D5CF]">How it works</text>
            </row>
        </pressable>
    @endif
</row>

<skia-canvas :scene="App\Support\JumpSkia::hero()" fit="contain" animated
             canvas-id="jump-hero" a11y-label="Jump" class="w-full h-[352]"/>
