@php
    $title = match ($screen) {
        'create' => 'New app', 'edit' => 'Edit design', 'history' => 'Version history',
        'build' => 'Build and release', 'activity' => 'Activity', 'growth' => 'First users',
        'account' => 'Account', 'requests' => 'Approvals', 'release' => 'Store builds',
        'confirm' => 'Review before starting', default => null,
    };
    $back = match (true) {
        $pending !== null, $release !== null => 'Back',
        $appInfo && $panel => 'Project',
        $appInfo !== null, $panel !== null => 'My apps',
        default => 'Jump',
    };
@endphp
<column class="w-full h-full bg-[#090909]">
    <column class="safe-area w-full flex-1 items-center">
        <row class="w-full max-w-[540] items-center justify-between px-5 pt-1">
            <pressable :_press="$screen === 'project' ? $buttons->bind('leave') : 'leave'" ref="companion-back">
                <row class="items-center h-[48] gap-1 pr-4">
                    @if ($buttons->loading('leave'))
                        <activity-indicator size="sm" color="#FFAB76" a11y-label="Refreshing apps"/>
                    @else
                        <native:icon :ios="App\Icons\Ios::ChevronLeft" :android="App\Icons\Android::ArrowBack" :size="17" color="#FFAB76"/>
                    @endif
                    <text class="text-base font-medium text-[#FFAB76]">{{ $back }}</text>
                </row>
            </pressable>
            @if (in_array($screen, ['library', 'project', 'requests', 'activity', 'build', 'history']))
                <row class="items-center">
                    <pressable :_press="$buttons->bind('refresh')" a11y-label="Refresh" ref="refresh">
                        <row class="w-[44] h-[44] items-center justify-center">
                            @if ($buttons->loading('refresh'))
                                <activity-indicator size="sm" color="#FFAB76" a11y-label="Refreshing"/>
                            @else
                                <native:icon :ios="App\Icons\Ios::ArrowClockwise" :android="App\Icons\Android::Refresh" :size="19" color="#D5D2CE"/>
                            @endif
                        </row>
                    </pressable>
                    @if ($screen === 'library')
                        <pressable @press="showPanel('account')" a11y-label="Account" ref="account">
                            <row class="w-[44] h-[44] items-center justify-center">
                                <native:icon :ios="App\Icons\Ios::Gearshape" :android="App\Icons\Android::Settings" :size="21" color="#F4F2EF"/>
                            </row>
                        </pressable>
                    @endif
                </row>
            @endif
        </row>
        <scroll-view :native:key="$screen.'-'.($appInfo['id'] ?? $account['page'] ?? 1)" class="w-full flex-1">
            <column class="w-full items-center">
                <column class="w-full max-w-[540] px-5 pt-3 pb-12 gap-5">
                    @if ($title)
                        <column class="w-full gap-1">
                            @if ($appInfo)
                                <text class="w-full text-sm font-medium text-[#BDB6AE]" :max-lines="1">{{ $appInfo['name'] }}</text>
                            @endif
                            <text class="w-full text-3xl font-semibold tracking-tight text-[#FCFBF8]">{{ $title }}</text>
                        </column>
                    @endif
                    @if ($notice && !$buttons->busy())
                        <text class="w-full text-base text-[#FFAD7A]">{{ $notice }}</text>
                    @endif
                    @if ($screen === 'login')
                        <text class="text-sm text-[#BDB6AE]">SUPERNATIVE</text>
                        <text font="editorial" class="text-[40] text-[#FCFBF8]">Connect Jump</text>
                        <text class="text-base text-[#D5CFC9]">Sign in through your browser to create apps, open previews and review requests from your assistants.</text>
                        <pressable :_press="$buttons->bind('startLogin')" class="w-full">
                            <row class="w-full py-4 items-center justify-center bg-[#FF9959] rounded-full gap-2">
                                @if ($buttons->loading('startLogin'))
                                    <activity-indicator size="sm" color="#20120A" a11y-label="Opening sign-in"/>
                                @endif
                                <text class="text-base font-semibold text-[#18100B]">Sign in with SuperNative</text>
                            </row>
                        </pressable>
                    @elseif ($screen === 'library')
                        @include('native.companion.library')
                    @elseif ($screen === 'project')
                        @include('native.companion.project')
                    @elseif ($screen === 'create' || $screen === 'edit')
                        @include('native.companion.composer')
                    @elseif ($screen === 'account' || $screen === 'requests')
                        @include('native.companion.workspace')
                    @elseif ($screen === 'confirm' || $screen === 'release')
                        @include('native.companion.review')
                    @else
                        @include('native.companion.tools')
                    @endif
                </column>
            </column>
        </scroll-view>
    </column>
</column>
