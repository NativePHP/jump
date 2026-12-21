@if ($pending)
    <text class="w-full text-base text-[#D5CFC9]">{{ match($pending) {
        'idea' => $prompt."\n\n".$account['price'].' credits for the design. API and server generation may use additional credits.',
        'edit' => $prompt."\n\n".$account['edit_price'].' credits per edited screen. Review larger changes separately.',
        'approve_plan' => 'Draw the proposed screens and plan any required API. Additional credits may apply.',
        'build' => 'Start the native build and deploy server changes. This may update live infrastructure and incur hosting charges. Estimated cost in credits is '.$appInfo['cost'].'.',
        'ios' => 'Send version '.$release['version'].' to TestFlight using the production configuration.',
        'android' => 'Prepare a signed Android bundle for version '.$release['version'].' using the production configuration.',
        default => 'Generate a First Users recommendation from your design.',
    } }}</text>
    <pressable :_press="$buttons->bind('submit')" class="w-full">
        <row class="w-full justify-center py-4 bg-[#FF9959] rounded-full items-center gap-2">
            @if ($buttons->loading('submit'))
                <activity-indicator size="sm" color="#20120A" a11y-label="Submitting"/>
            @endif
            <text class="text-base font-semibold text-black">Confirm</text>
        </row>
    </pressable>
    <pressable @press="cancel" class="w-full"><text class="w-full text-center py-3 text-base text-white">Cancel</text></pressable>
@else
    <text class="text-lg text-white">Production · {{ $release['version'] }} · {{ $release['sample'] ? 'Sample data' : 'Live data' }}</text>
    <text class="text-base text-[#CAC4BE]">Source · {{ $release['source'] }}</text>
    @foreach (['ios' => 'TestFlight', 'android' => 'Signed Android bundle'] as $platform => $label)
        @if ($release[$platform] || !$release['review'])
            <text class="w-full text-base text-[#FFAB76]">{{ $label.' · '.($release[$platform] ?: 'Save the current source in SuperNative first.') }}</text>
        @else
            <pressable @press="confirm('{{ $platform }}')" class="w-full">
                <row class="w-full p-4 rounded-xl bg-[#272522]"><text class="text-base text-white">{{ $label }}</text></row>
            </pressable>
        @endif
    @endforeach
    <pressable @press="cancel" class="w-full"><text class="w-full text-center py-4 text-base text-white">Close review</text></pressable>
@endif
