@php
    // The account API supplies names and UUIDs. Keep each monogram stable as projects move between pages.
    $palette = ['#C6B5F5', '#9FD6CE', '#F6B688', '#B7CBF4', '#F2B7C8', '#CCD995', '#F1D389'];
    $swatch = $palette[crc32($project['id']) % count($palette)];
    $ready = $project['preview'];
    $state = match (true) {
        $ready => 'Preview ready',
        (bool) $project['failed'] => 'Needs attention',
        $project['status'] === 'review' => 'Plan ready',
        $project['status'] === 'generating' => 'Designing',
        default => ucfirst(str_replace('_', ' ', $project['status'])),
    };
    $progress = $ready ? $project['screens'].' '.($project['screens'] === 1 ? 'screen' : 'screens')
        : ($project['screens'] ? $project['finished'].'/'.$project['screens'].' screens' : null);
@endphp
<column ref="project-icon-{{ $project['id'] }}" class="{{ $large ? 'w-[66] h-[66] rounded-[18]' : 'w-[48] h-[48] rounded-[14]' }} items-center justify-center bg-[{{ $swatch }}]">
    <text font="editorial" class="{{ $large ? 'text-[43]' : 'text-[31]' }} text-[#231E25]">{{ mb_strtoupper(mb_substr(trim($project['name']), 0, 1)) }}</text>
</column>
<column class="flex-1 gap-1">
    <text class="w-full {{ $large ? 'text-[30] tracking-tight' : 'text-[18]' }} font-semibold text-[#FCFBF8]" :max-lines="$large ? 3 : 2">{{ $project['name'] }}</text>
    <row class="w-full gap-1 items-center">
        <column class="w-[16] h-[16] items-center justify-center">
            @if (!$large && $buttons->loading('openApp', $project['id']))
                <activity-indicator size="sm" color="#FFAB76" a11y-label="Opening {{ $project['name'] }}"/>
            @else
                <column class="w-[7] h-[7] rounded-full {{ $ready ? 'bg-[#86DBAB]' : ($project['failed'] ? 'bg-[#FF8882]' : 'bg-[#FFB16F]') }}"/>
            @endif
        </column>
        <text class="flex-1 text-sm text-[#C4C0BA]">{{ $state.($progress ? '  ·  '.$progress : '') }}</text>
    </row>
</column>
