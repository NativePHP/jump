<bottom-sheet :visible="$showServers" @dismiss="closeServers" detents="medium,large">
    <scroll-view class="w-full h-full bg-theme-surface">
        <column class="w-full px-5 pt-5 pb-8 gap-1">
            <text class="text-2xl font-semibold text-theme-on-surface pb-2">Nearby servers</text>
            @forelse ($servers as $server)
                <pressable :_press="$buttons->bind('connect', $server['host'], $server['port'])">
                    <row class="w-full items-center gap-3 py-3">
                        <native:icon :ios="App\Icons\Ios::Wifi" :android="App\Icons\Android::Wifi" :size="18" color="#FF985B"/>
                        <column class="flex-1 gap-1">
                            <text class="text-base font-medium text-theme-on-surface">{{ $server['name'] }}</text>
                            <text class="text-xs font-mono text-theme-on-surface-variant">{{ $server['host'] }}:{{ $server['port'] }}</text>
                        </column>
                        @if ($buttons->loading('connect', $server['host'], $server['port']))
                            <activity-indicator size="sm" color="#FFAB76" a11y-label="Connecting"/>
                        @else
                            <native:icon :ios="App\Icons\Ios::ArrowRight" :android="App\Icons\Android::ArrowForward" :size="14" color="#FF985B"/>
                        @endif
                    </row>
                </pressable>
            @empty
                <text class="text-base leading-relaxed text-theme-on-surface-variant">Looking for servers on your local network. Keep your phone and computer on the same Wi-Fi and start your Jump server.</text>
            @endforelse
        </column>
    </scroll-view>
</bottom-sheet>

{{--
    Escape-hatch coaching sheet. Interjected by
    InteractsWithDiscovery::connect() before every Jump until the user
    opts out via the checkbox (flag kept in the cache table / device
    SQLite) — once connected, the remote app owns the whole screen, so
    the exit gesture must be taught BEFORE handoff.
--}}
<bottom-sheet :visible="$showExitHint" @dismiss="dismissExitHint" detents="medium">
    <scroll-view class="w-full h-full bg-theme-surface">
        <column class="w-full px-6 pt-6 pb-10 gap-5">
            <text class="text-2xl font-black text-theme-on-surface">Before you Jump</text>
            <text class="text-base text-theme-on-surface-variant">The app you're connecting to will take over this screen — here's how to get back:</text>

            <row class="w-full items-center gap-4 py-4 px-5 bg-theme-surface-variant rounded-2xl">
                <native:icon :ios="App\Icons\Ios::HandDraw" :android="App\Icons\Android::Gesture" :size="34" color="#FF985B"/>
                <column class="flex-1 gap-1">
                    <text class="text-base font-bold text-theme-on-surface">Swipe right with three fingers</text>
                    <text class="text-sm text-theme-on-surface-variant">Anywhere on the screen, any time — you'll land right back here.</text>
                </column>
                <native:icon :ios="App\Icons\Ios::ArrowRight" :android="App\Icons\Android::ArrowForward" :size="20" color="#FF985B"/>
            </row>

            <row class="w-full items-center px-3 py-2 rounded-xl bg-theme-surface">
                <checkbox :value="$dontShowExitHintAgain" label="Don't show this again" @change="setDontShowExitHintAgain"/>
            </row>

            <pressable :_press="$buttons->bind('connectPending')">
                <row class="w-full items-center justify-center py-4 bg-[#FF752F] rounded-full gap-2">
                    @if ($buttons->loading('connectPending'))
                        <activity-indicator size="sm" color="#100B08" a11y-label="Connecting"/>
                    @endif
                    <text class="text-base font-bold text-[#100B08]">Got it — Jump in</text>
                </row>
            </pressable>
        </column>
    </scroll-view>
</bottom-sheet>
