<column class="w-full rounded-[20] bg-[#1D1C1A] gap-3 p-4">
    <native:bare-text-input native:model="prompt" multiline min-lines="5" max-lines="10" max-length="2000" placeholder="{{ $appInfo ? 'What would you change?' : 'Describe your app idea…' }}" class="w-full text-base text-white"/>
    <pressable @press="voice">
        <row class="items-center gap-2 py-3">
            <native:icon :ios="App\Icons\Ios::Mic" :android="App\Icons\Android::Mic" :size="18" color="#FFAB76"/>
            <text class="font-medium text-base text-[#FFAB76]">{{ $listening ? 'Stop listening' : 'Dictate' }}</text>
        </row>
    </pressable>
</column>
@if (!$appInfo)
    <row class="w-full items-center gap-3 py-1">
        <text class="flex-1 text-base text-[#F4F2EF]">Review plan before design</text>
        <toggle native:model="guided" a11y-label="Review plan before design"/>
    </row>
@endif
@if (!$listening)
    <pressable @press="confirm('{{ $appInfo ? 'edit' : 'idea' }}')" class="w-full">
        <row class="w-full items-center justify-center rounded-full bg-[#FF9959] py-4">
            <text class="text-base font-semibold text-[#20120A]">{{ $appInfo ? 'Review edit' : 'Create app' }}</text>
        </row>
    </pressable>
@endif
<text class="w-full text-sm text-center text-[#BDB6AE]">{{ $account['credits'].' credits available' }}</text>
