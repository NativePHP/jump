@if ($screen === 'build')
    <column class="w-full p-4 rounded-[20] bg-[#181818] gap-4">
        @foreach (['Build' => $appInfo['step'] ?: ($appInfo['build'] ?: 'Not started'), 'Server' => $appInfo['server'] ?: 'Not connected'] as $label => $status)
            <row class="w-full items-center gap-4">
                <text class="text-base text-[#BDB6AE]">{{ $label }}</text>
                <text class="flex-1 text-base text-right font-medium text-white">{{ ucfirst(str_replace('_', ' ', $status)) }}</text>
            </row>
        @endforeach
    </column>
    @if ($appInfo['issues'])
        <column class="w-full gap-2">
            <text class="text-lg font-semibold text-white">Before you build</text>
            @foreach ($appInfo['issues'] as $issue)
                <text class="w-full text-base text-[#D5CFC9]">{{ $issue }}</text>
            @endforeach
        </column>
    @endif
    @if ($appInfo['preview'])
        <pressable @press="confirm('build')" class="w-full">
            <row class="w-full px-4 py-4 justify-center rounded-full bg-[#FF9959]">
                <text class="text-base font-semibold text-[#20120A]">Review build and deployment</text>
            </row>
        </pressable>
        <pressable @press="reviewRelease" class="w-full">
            <row class="w-full py-4 justify-center rounded-full bg-[#272522]">
                <text class="text-base font-medium text-white">Review store builds</text>
            </row>
        </pressable>
    @endif
@elseif ($screen === 'growth')
    <text class="w-full text-base leading-relaxed text-white">{{ $appInfo['growth'] ?: 'Get a suggestion for finding the first people to try your app.' }}</text>
    <pressable @press="confirm('grow')" class="w-full">
        <row class="w-full justify-center py-4 rounded-full bg-[#FF9959]">
            <text class="text-base font-semibold text-[#20120A]">Suggest a growth experiment</text>
        </row>
    </pressable>
@elseif ($screen === 'activity')
    @php($metrics = $appInfo['metrics'])
    @if ($metrics['day'])
        <text class="text-base text-[#BDB6AE]">{{ $metrics['day'] }}</text>
        <column class="w-full px-4 rounded-[20] bg-[#181818]">
            @foreach (['Active users' => number_format($metrics['active_users']), 'Downloads' => number_format($metrics['downloads']), 'Revenue' => $metrics['currency'].' '.number_format($metrics['revenue_cents']/100, 2)] as $label => $value)
                <row class="w-full gap-2 py-4 items-center">
                    <text class="text-base text-[#BDB6AE]">{{ $label }}</text>
                    <text class="flex-1 text-right text-lg font-semibold text-white">{{ $value }}</text>
                </row>
            @endforeach
        </column>
    @else
        <text class="w-full text-base text-[#D5CFC9]">Connect daily reports to see active users, downloads and revenue.</text>
        <pressable @press="connections" class="py-3"><text class="text-base font-medium text-[#FFAB76]">Devices and AI assistants</text></pressable>
    @endif
@elseif ($screen === 'history')
    @if ($appInfo['versions'])
        <text class="w-full text-base text-[#D5CFC9]">Tap a version to preview it. Your current design stays the same.</text>
        <column class="w-full px-4 rounded-[20] bg-[#181818]">
            @foreach ($appInfo['versions'] as $version)
                @if (!$loop->first)
                    <column class="w-full h-[1] bg-[#30302F]"/>
                @endif
                <pressable @press="preview({{ $version['number'] }})" class="w-full">
                    <row class="w-full items-center py-4 gap-3">
                        <text class="font-semibold text-base text-[#FFAB76]">{{ 'V'.$version['number'] }}</text>
                        <text class="flex-1 text-base text-white">{{ $version['summary'] }}</text>
                        <native:icon :ios="App\Icons\Ios::PlayFill" :android="App\Icons\Android::PlayArrow" :size="15" color="#FFAB76"/>
                    </row>
                </pressable>
            @endforeach
        </column>
    @else
        <text class="w-full text-base text-[#BDB6AE]">Saved versions will appear here.</text>
    @endif
@endif
