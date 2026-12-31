<row class="w-full items-center gap-4">
    @include('native.companion.identity', ['project' => $appInfo, 'large' => true])
</row>
@if ($appInfo['preview'])
    <pressable :_press="$buttons->bind('preview')" class="w-full">
        <row class="w-full items-center justify-center gap-2 py-4 rounded-full bg-[#FF9959]">
            @if ($buttons->loading('preview'))
                <activity-indicator size="sm" color="#20120A" a11y-label="Opening preview"/>
            @else
                <native:icon :ios="App\Icons\Ios::PlayFill" :android="App\Icons\Android::PlayArrow" :size="17" color="#20120A"/>
            @endif
            <text class="text-base font-semibold text-[#20120A]">Open preview</text>
        </row>
    </pressable>
@elseif ($appInfo['plan'])
    <column class="w-full rounded-2xl bg-[#1B1918] gap-3 p-4">
        <text class="text-lg font-semibold text-white">Design plan</text>
        <text class="w-full text-base text-[#D5CFC9]">{{ $appInfo['plan']['summary'] }}</text>
        <text class="w-full text-sm text-[#C2BCB7]">{{ implode('  ·  ', $appInfo['plan']['screens']) }}</text>
        <pressable @press="confirm('approve_plan')" class="w-full">
            <row class="w-full py-4 bg-[#FF9959] items-center justify-center rounded-full">
                <text class="text-base font-semibold text-[#20120A]">Approve design plan</text>
            </row>
        </pressable>
    </column>
@elseif ($appInfo['failed'])
    <text class="w-full text-base text-[#FFB481]">Check failed screens in SuperNative before previewing this app.</text>
@else
    <text class="w-full text-base text-[#C2BCB7]">The preview will appear here when all screens are ready.</text>
@endif
@php
    $design = [];
    if ($appInfo['preview']) {
        $design[] = ['edit', 'Edit design', App\Icons\Ios::SquareAndPencil, App\Icons\Android::Edit, null];
    }
    $design[] = ['history', 'Version history', App\Icons\Ios::ClockArrowCirclepath, App\Icons\Android::History, count($appInfo['versions']) ?: null];
    if ($appInfo['preview'] || $appInfo['build'] || $appInfo['server']) {
        $design[] = ['build', 'Build and release', App\Icons\Ios::SquareAndArrowUp, App\Icons\Android::FileUpload, $appInfo['build'] ? ucfirst($appInfo['build']) : null];
    }
    $insights = [['activity', 'Activity', App\Icons\Ios::ChartBar, App\Icons\Android::BarChart, null]];
    if ($appInfo['preview']) {
        $insights[] = ['growth', 'First users', App\Icons\Ios::Megaphone, App\Icons\Android::Campaign, null];
    }
@endphp
@foreach (['Project' => $design, 'Growth' => $insights] as $heading => $actions)
    <column class="w-full gap-2">
        <text class="text-sm font-medium text-[#BDB6AE] pl-1">{{ $heading }}</text>
        <column class="w-full rounded-[20] px-4 bg-[#181818]">
            @foreach ($actions as [$key, $label, $ios, $android, $summary])
                @if (!$loop->first)
                    <column class="w-full h-[1] bg-[#30302F]"/>
                @endif
                <pressable @press="showPanel('{{ $key }}')" class="w-full">
                    <row class="w-full items-center gap-3 py-4">
                        <row class="w-[26] h-[26] items-center justify-center">
                            <native:icon :ios="$ios" :android="$android" :size="21" color="#FFAB76"/>
                        </row>
                        <text class="flex-1 text-base font-medium text-[#FCFBF8]">{{ $label }}</text>
                        @if ($summary)
                            <text :max-lines="1" class="text-sm text-[#BDB6AE]">{{ $summary }}</text>
                        @endif
                        <native:icon :ios="App\Icons\Ios::ChevronRight" :android="App\Icons\Android::ChevronRight" :size="14" color="#989693"/>
                    </row>
                </pressable>
            @endforeach
        </column>
    </column>
@endforeach
