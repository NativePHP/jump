<column class="w-full gap-1">
    <row class="w-full items-center justify-between gap-3">
        <text class="flex-1 text-[36] font-semibold tracking-tight text-[#FCFBF8]">My apps</text>
        <pressable @press="showPanel('create')">
            <row class="h-[44] px-4 items-center justify-center gap-2 rounded-full bg-[#FF9959]">
                <native:icon :ios="App\Icons\Ios::Plus" :android="App\Icons\Android::Add" :size="16" color="#20120A"/>
                <text class="font-semibold text-[15] text-[#20120A]">New app</text>
            </row>
        </pressable>
    </row>
    <text class="w-full text-sm text-[#BDB6AE]">{{ $account['team'].'  ·  '.number_format($account['credits']).' credits' }}</text>
</column>
@if ($account['requests'])
    <pressable @press="showPanel('requests')" class="w-full">
        <row class="w-full items-center px-4 py-4 gap-3 bg-[#2B1E16] rounded-2xl">
            <native:icon :ios="App\Icons\Ios::TrayFull" :android="App\Icons\Android::Inbox" :size="21" color="#FFAC78"/>
            <text class="flex-1 text-base font-medium text-[#FFBE91]">Approvals</text>
            <text class="text-sm font-semibold text-[#FFBE91]">{{ count($account['requests']).' pending' }}</text>
            <native:icon :ios="App\Icons\Ios::ChevronRight" :android="App\Icons\Android::ChevronRight" :size="14" color="#FFAC78"/>
        </row>
    </pressable>
@endif
@if ($account['projects'])
    <column class="w-full rounded-[22] bg-[#181818] px-4">
        @foreach ($account['projects'] as $item)
            @if (!$loop->first)
                <column class="w-full h-[1] bg-[#30302F]"/>
            @endif
            <row class="w-full items-center gap-2">
                <pressable :_press="$buttons->bind('openApp', $item['id'])" class="flex-1" a11y-label="{{ $item['name'] }} details">
                    <row class="w-full items-center gap-3 py-4">
                        @include('native.companion.identity', ['project' => $item, 'large' => false])
                        @if ($buttons->loading('openApp', $item['id']))
                            <activity-indicator size="sm" color="#FFAB76" a11y-label="Opening {{ $item['name'] }}"/>
                        @elseif (!$item['preview'])
                            <native:icon :ios="App\Icons\Ios::ChevronRight" :android="App\Icons\Android::ChevronRight" :size="15" color="#A19D99"/>
                        @endif
                    </row>
                </pressable>
                @if ($item['preview'])
                    <pressable :_press="$buttons->bind('quickPreview', $item['id'])" a11y-label="Preview {{ $item['name'] }}" ref="preview-{{ $item['id'] }}">
                        <row class="items-center justify-center rounded-full w-[44] h-[44] bg-[#33251D]">
                            @if ($buttons->loading('quickPreview', $item['id']))
                                <activity-indicator size="sm" color="#FFAB76" a11y-label="Opening preview"/>
                            @else
                                <native:icon :ios="App\Icons\Ios::PlayFill" :android="App\Icons\Android::PlayArrow" :size="17" color="#FFAA73"/>
                            @endif
                        </row>
                    </pressable>
                @endif
            </row>
        @endforeach
    </column>
@else
    <column class="w-full items-center py-10 px-5 gap-3 bg-[#181818] rounded-[22]">
        <native:icon :ios="App\Icons\Ios::SquareGrid2x2" :android="App\Icons\Android::Apps" :size="30" color="#FFAC78"/>
        <text class="text-xl font-semibold text-white">{{ $account['page'] > 1 ? 'No more apps' : 'No apps yet' }}</text>
        @if ($account['page'] === 1)
            <text class="w-full text-center text-base text-[#BDB6AE]">Tap New app to describe an idea. Apps you create in SuperNative will appear here too.</text>
        @endif
    </column>
@endif
@if ($account['page'] > 1 || $account['more'])
    <row class="w-full items-center justify-between">
        @if ($account['page'] > 1)
            <pressable :_press="$buttons->bind('nextPage', -1)" class="py-3">
                <row class="items-center justify-center gap-2">
                    @if ($buttons->loading('nextPage', -1))
                        <activity-indicator size="sm" color="#FFAB76" a11y-label="Loading apps"/>
                    @endif
                    <text class="text-base text-[#FFAC78]">Previous</text>
                </row>
            </pressable>
        @endif
        <text class="text-sm text-[#BDB6AE]">{{ 'Page '.$account['page'] }}</text>
        @if ($account['more'])
            <pressable :_press="$buttons->bind('nextPage', 1)" class="py-3">
                <row class="items-center justify-center gap-2">
                    @if ($buttons->loading('nextPage', 1))
                        <activity-indicator size="sm" color="#FFAB76" a11y-label="Loading apps"/>
                    @endif
                    <text class="text-base text-[#FFAC78]">More apps</text>
                </row>
            </pressable>
        @endif
    </row>
@endif
