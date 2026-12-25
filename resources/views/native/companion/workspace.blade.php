@if ($screen === 'requests')
    @forelse ($account['requests'] as $item)
        <column :native:key="$item['id']" class="w-full p-4 rounded-[20] bg-[#1D1C1A] gap-3">
            <text class="text-sm font-semibold text-[#FFAB76]">{{ match ($item['action']) {
                'confirm_edit', 'edit' => 'Design change', 'create' => 'New app',
                'build' => 'Build and deploy', 'grow' => 'First users', default => 'Approval requested',
            } }}</text>
            <text class="w-full text-base text-white">{{ $item['description'] }}</text>
            <row class="w-full gap-3">
                <pressable :_press="$buttons->bind('decide', $item['id'], 0)" class="flex-1">
                    <row class="w-full justify-center py-3 rounded-full bg-[#302E2B] items-center gap-2">
                        @if ($buttons->loading('decide', $item['id'], 0))
                            <activity-indicator size="sm" color="#FFFFFF" a11y-label="Declining"/>
                        @endif
                        <text class="text-base font-medium text-white">Decline</text>
                    </row>
                </pressable>
                <pressable :_press="$buttons->bind('decide', $item['id'], 1)" class="flex-1">
                    <row class="w-full justify-center py-3 rounded-full bg-[#FF9959] items-center gap-2">
                        @if ($buttons->loading('decide', $item['id'], 1))
                            <activity-indicator size="sm" color="#20120A" a11y-label="Approving"/>
                        @endif
                        <text class="text-base font-semibold text-[#20120A]">Approve</text>
                    </row>
                </pressable>
            </row>
        </column>
    @empty
        <text class="text-base text-[#D5CFC9]">No requests are waiting for approval.</text>
    @endforelse
@else
    <column class="w-full bg-[#181818] rounded-[20] px-4 py-4 gap-1">
        <text class="w-full text-xl font-semibold text-white">{{ $account['team'] }}</text>
        <text class="text-base text-[#BDB6AE]">{{ number_format($account['credits']).' credits available' }}</text>
    </column>
    <column class="w-full bg-[#181818] rounded-[20] px-4">
        @if (($canPush && $account['push_available']) || $account['alerts'])
            <pressable :_press="$buttons->bind('notifications')" class="w-full">
                <row class="w-full items-center gap-2">
                    @if ($buttons->loading('notifications'))
                        <activity-indicator size="sm" color="#FFAB76" a11y-label="Updating alerts"/>
                    @endif
                    <text class="flex-1 py-4 text-base text-[#FFAB76]">{{ $account['alerts'] ? 'Turn off preview alerts' : 'Notify me when previews are ready' }}</text>
                </row>
            </pressable>
            <column class="w-full h-[1] bg-[#30302F]"/>
        @endif
        <pressable :_press="$buttons->bind('connections')" class="w-full">
            <row class="w-full items-center gap-2 py-4">
                <text class="flex-1 text-base text-white">Devices and AI assistants</text>
                @if ($buttons->loading('connections'))
                    <activity-indicator size="sm" color="#FFAB76" a11y-label="Opening connections"/>
                @else
                    <native:icon :ios="App\Icons\Ios::ArrowUpRight" :android="App\Icons\Android::OpenInNew" :size="18" color="#FFAB76"/>
                @endif
            </row>
        </pressable>
    </column>
    <pressable :_press="$buttons->bind('signOut')" class="w-full">
        <row class="w-full items-center justify-center gap-2">
            @if ($buttons->loading('signOut'))
                <activity-indicator size="sm" color="#FF998D" a11y-label="Signing out"/>
            @endif
            <text class="py-3 text-center text-base text-[#FF998D]">Sign out</text>
        </row>
    </pressable>
@endif
