@if (!$profilePicker)
<text class="text-xl font-bold text-theme-on-surface">{{ $editing['action']['label'] }}</text>
@endif
@if ($writeError && !$buttons->busy())
    <text class="text-sm text-theme-destructive">{{ $writeError }}</text>
@endif
@if (! $writeBlocked)
    @if ($photoBusy)
        <text class="text-sm text-theme-on-surface-variant">Waiting for the photo picker…</text>
    @else
        @if ($photoPath)
            <image :native:key="$photoPath" :src="$photoPath" alt="Selected photo" fit="contain" class="w-full h-56 rounded-2xl"/>
            @if (($editing['action']['photo_message'] ?? false) === true)
                <text class="text-sm text-theme-on-surface-variant">Send this photo to the current match as {{ $editing['account'] }}?</text>
            @else
                <text class="text-sm text-theme-on-surface-variant">Uploading will change the profile photo for {{ $editing['account'] }}.</text>
            @endif
            <pressable :_press="$buttons->bind('uploadProfilePhoto')" class="w-full py-4 items-center rounded-2xl bg-theme-primary">
                <row class="items-center justify-center gap-2">
                    @if ($buttons->loading('uploadProfilePhoto'))
                        <activity-indicator size="sm" color="#FFFFFF" a11y-label="Uploading photo"/>
                    @endif
                    <text class="font-semibold text-theme-on-primary">{{ ($editing['action']['photo_message'] ?? false) === true ? 'Send photo' : 'Upload photo' }}</text>
                </row>
            </pressable>
        @else
            <text class="text-sm text-theme-on-surface-variant">Review your photo here before uploading it.</text>
        @endif
        @include('native.supernative-picker-buttons')
    @endif
@endif
