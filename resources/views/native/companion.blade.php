<column class="w-full h-full bg-[#090909]">
    <scroll-view class="w-full flex-1">
        <column class="safe-area w-full items-center">
            <column class="w-full max-w-[520] px-6 pt-4 pb-12 gap-4">
                <row class="w-full items-center justify-between">
                    <pressable @press="leave" class="py-3 pr-4"><text class="text-base text-[#FFAC78]">{{ $appInfo ? '‹  My apps' : '‹  Jump' }}</text></pressable>
                    @if ($account)
                        <pressable @press="refresh" class="py-3 pl-4"><text class="text-sm text-[#D1C9C2]">Refresh</text></pressable>
                    @endif
                </row>
                <text class="text-sm text-[#BDB6AE]">{{ $account ? $account['team'].'  /  '.$account['credits'].' credits' : 'SUPERNATIVE' }}</text>
                <text font="editorial" class="text-[40] text-[#FCFBF8]">{{ $appInfo['name'] ?? ($account ? 'My apps' : 'Connect Jump') }}</text>
                @if ($notice)
                    <text class="w-full text-base text-[#FFAD7A]">{{ $notice }}</text>
                @endif
                @if (!$account)
                    @if ($code)
                        <text class="text-base text-[#D5CFC9]">Enter this code in your SuperNative account within five minutes, then return here. Keep the code private.</text>
                        <text class="text-[36] font-mono text-white">{{ substr($code,0,4).'   '.substr($code,4) }}</text>
                        <pressable @press="browser" class="py-4 items-center bg-[#FF9959] rounded-full"><text class="text-base font-semibold text-[#18100B]">Open SuperNative</text></pressable>
                        <pressable @press="refresh" class="py-3 items-center"><text class="text-base text-white">I entered my code</text></pressable>
                    @else
                        <text class="text-base text-[#D5CFC9]">Describe an idea, preview your apps and review changes from your assistants.</text>
                        <pressable @press="startLogin" class="py-4 items-center bg-[#FF9959] rounded-full"><text class="text-base font-semibold text-[#18100B]">Sign in with SuperNative</text></pressable>
                    @endif
                @elseif ($pending)
                    <text class="text-xl font-semibold text-white">Review before starting</text>
                    <text class="w-full text-base text-[#D5CFC9]">{{ match($pending) {
                        'idea' => $prompt."\n\n".$account['price'].' credits for the design. API and server generation may use additional credits.',
                        'edit' => $prompt."\n\n".$account['edit_price'].' credits per edited screen. Review larger changes separately.',
                        'approve_plan' => 'Draw the proposed screens and plan any required API. Additional credits may apply.',
                        'build' => 'Start the native build and deploy server changes. This may update live infrastructure and incur hosting charges. Estimated cost in credits is '.$appInfo['cost'].'.',
                        'ios' => 'Send version '.$release['version'].' to TestFlight using the production configuration.',
                        'android' => 'Prepare a signed Android bundle for version '.$release['version'].' using the production configuration.',
                        default => 'Generate a First Users recommendation from your design.',
                    } }}</text>
                    <pressable @press="submit" class="py-4 items-center bg-[#FF9959] rounded-full"><text class="text-base font-semibold text-black">Confirm</text></pressable>
                    <pressable @press="cancel" class="py-3 items-center"><text class="text-base text-white">Cancel</text></pressable>
                @elseif ($release)
                    <text class="text-lg text-white">Production • {{ $release['version'] }} • {{ $release['sample'] ? 'Sample data' : 'Live data' }}</text>
                    <text class="text-base text-[#CAC4BE]">Source · {{ $release['source'] }}</text>
                    @foreach (['ios'=>'TestFlight','android'=>'Signed Android bundle'] as $platform=>$label)
                        @if ($release[$platform] || !$release['review'])
                            <text class="text-base text-[#FFAB76]">{{ $label.' · '.($release[$platform] ?: 'Save the current source in SuperNative first.') }}</text>
                        @else
                            <pressable @press="confirm('{{ $platform }}')" class="p-4 rounded-xl bg-[#272522]"><text class="text-base text-white">{{ $label }}</text></pressable>
                        @endif
                    @endforeach
                    <pressable @press="cancel" class="py-4"><text class="text-base text-white">Close review</text></pressable>
                @else
                    @if (!$appInfo)
                        @foreach ($account['requests'] as $item)
                            <column class="w-full p-4 rounded-2xl bg-[#241E19] gap-3">
                                <text class="text-sm text-[#FFAB76]">Approval requested</text>
                                <text class="text-base text-white">{{ $item['description'] }}</text>
                                <row class="w-full gap-4">
                                    <pressable @press="decide('{{ $item['id'] }}', 1)" class="py-3 pr-4"><text class="font-semibold text-[#FFAB76]">Approve</text></pressable>
                                    <pressable @press="decide('{{ $item['id'] }}', 0)" class="py-3 pr-4"><text class="text-white">Decline</text></pressable>
                                </row>
                            </column>
                        @endforeach
                    @else
                        <column class="gap-2 w-full">
                            <text class="text-base text-[#FFAB76]">{{ $appInfo['preview'] ? 'Ready for preview' : ($appInfo['failed'] ? 'Check failed screens in SuperNative' : ucfirst($appInfo['status'])) }}</text>
                            <text class="text-sm text-[#C2BCB7]">{{ $appInfo['finished'].' of '.$appInfo['screens'].' screens' }}</text>
                            @if ($appInfo['build'] || $appInfo['server'])
                                <text class="text-base text-white">Build · {{ $appInfo['step'] ?: ($appInfo['build'] ?: 'Waiting') }}     Server · {{ $appInfo['server'] ?: 'None' }}</text>
                            @endif
                            @if ($appInfo['preview'])
                                <pressable @press="preview" class="py-4 mt-2 items-center rounded-full bg-[#FF9959]"><text class="text-base font-semibold text-black">Open preview</text></pressable>
                            @elseif ($appInfo['plan'])
                                <text class="text-base text-white">{{ $appInfo['plan']['summary'] }}</text>
                                <text class="text-sm text-[#D5CFC9]">{{ implode('  ·  ', $appInfo['plan']['screens']) }}</text>
                                <pressable @press="confirm('approve_plan')" class="p-4 rounded-xl bg-[#272522]"><text class="text-base text-white">Approve design plan</text></pressable>
                            @endif
                        </column>
                    @endif
                    @if (!$appInfo || $appInfo['preview'])
                        <column class="w-full rounded-2xl bg-[#1D1C1A] gap-3 p-4">
                            <native:bare-text-input native:model="prompt" multiline min-lines="3" max-lines="8" max-length="2000" placeholder="{{ $appInfo ? 'What would you change?' : 'Describe your app idea…' }}" class="w-full text-base text-white"/>
                            @if (!$appInfo)
                                <toggle native:model="guided" label="Review plan before design" class="w-full"/>
                            @endif
                            <row class="w-full items-center justify-between">
                                <pressable @press="voice" class="py-3 pr-3"><text class="font-medium text-[#FFAB76]">{{ $listening ? 'Stop listening' : 'Dictate' }}</text></pressable>
                                @if (!$listening)
                                    <pressable @press="confirm('{{ $appInfo ? 'edit' : 'idea' }}')" class="rounded-full py-3 px-5 bg-[#FCFBF8]"><text class="text-sm font-semibold text-black">{{ $appInfo ? 'Review edit' : 'Create app' }}</text></pressable>
                                @endif
                            </row>
                        </column>
                    @endif
                    @if (!$appInfo)
                        @foreach ($account['projects'] as $item)
                            <pressable @press="openApp('{{ $item['id'] }}')" class="py-3 w-full">
                                <row class="w-full items-center justify-between gap-3">
                                    <column class="flex-1 gap-1">
                                        <text class="text-xl font-semibold text-white">{{ $item['name'] }}</text>
                                        <text class="text-sm text-[#BDB6AE]">{{ $item['preview'] ? 'Preview ready' : ucfirst($item['status']).'  ·  '.$item['finished'].'/'.$item['screens'] }}</text>
                                    </column>
                                    <text class="text-2xl text-[#FFAB76]">›</text>
                                </row>
                            </pressable>
                        @endforeach
                        <row class="w-full gap-5">
                            @if ($account['page'] > 1)<pressable @press="nextPage(-1)" class="py-3"><text class="text-white">Previous</text></pressable>@endif
                            @if ($account['more'])<pressable @press="nextPage(1)" class="py-3"><text class="text-white">More apps</text></pressable>@endif
                        </row>
                        @if (($canPush && $account['push_available']) || $account['alerts'])
                            <pressable @press="notifications" class="py-3"><text class="text-base text-[#FFAB76]">{{ $account['alerts'] ? 'Turn off preview alerts' : 'Notify me when previews are ready' }}</text></pressable>
                        @endif
                        <pressable @press="browser" class="py-3"><text class="text-base text-white">Devices and AI assistants</text></pressable>
                        <pressable @press="signOut" class="py-3"><text class="text-base text-[#BDB6AE]">Sign out</text></pressable>
                    @else
                        @if ($appInfo['preview'])
                            <text class="text-xl font-semibold text-white">Build and release</text>
                            @foreach (array_slice($appInfo['issues'],0,3) as $issue)
                                <text class="text-sm text-[#D5CFC9]">{{ $issue }}</text>
                            @endforeach
                            <pressable @press="confirm('build')" class="p-4 rounded-xl bg-[#272522]"><text class="text-base text-white">Review build and deployment</text></pressable>
                            <pressable @press="reviewRelease" class="p-4 rounded-xl bg-[#272522]"><text class="text-base text-white">Review store builds</text></pressable>
                            <text class="text-xl font-semibold text-white">First users</text>
                            @if ($appInfo['growth'])<text class="text-base text-white">{{ $appInfo['growth'] }}</text>@endif
                            <pressable @press="confirm('grow')" class="py-3"><text class="text-base text-[#FFAB76]">Suggest a growth experiment</text></pressable>
                        @endif
                        @php($metrics=$appInfo['metrics'])
                        <text class="text-xl font-semibold text-white">Activity</text>
                        @if ($metrics['day'])
                            <text class="text-base text-white">{{ $metrics['day'].'  ·  '.$metrics['active_users'].' active users  ·  '.$metrics['downloads'].' downloads' }}</text>
                            <text class="text-base text-white">{{ $metrics['currency'].' '.number_format($metrics['revenue_cents']/100,2).' revenue' }}</text>
                        @else
                            <text class="text-sm text-[#BDB6AE]">Connect daily reports under Devices and AI assistants to see usage and revenue.</text>
                        @endif
                        <text class="text-xl font-semibold text-white">Version history</text>
                        @forelse ($appInfo['versions'] as $version)
                            <pressable @press="preview({{ $version['number'] }})" class="py-3"><text class="text-base text-[#FFAB76]">{{ 'V'.$version['number'].'   '.$version['summary'].'  ›' }}</text></pressable>
                        @empty
                            <text class="text-sm text-[#BDB6AE]">Saved versions will appear here.</text>
                        @endforelse
                    @endif
                @endif
            </column>
        </column>
    </scroll-view>
</column>
