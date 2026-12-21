<text class="text-xl font-bold text-theme-on-surface">{{ $editing['action']['label'] }}</text>
@if ($writeError && !$buttons->busy())
    <text class="text-sm text-theme-destructive">{{ $writeError }}</text>
@endif
@if (! $writeBlocked)
    @if ($photoBusy)
        <text class="text-sm text-theme-on-surface-variant">Waiting for the photo picker…</text>
    @else
        @if ($photoPath)
            <image :native:key="$photoPath" :src="$photoPath" alt="Selected profile photo" fit="contain" class="w-full h-56 rounded-2xl"/>
            <text class="text-sm text-theme-on-surface-variant">Uploading will change the profile photo for {{ $editing['account'] }}.</text>
            <pressable :_press="$buttons->bind('uploadProfilePhoto')" class="w-full py-4 items-center rounded-2xl bg-theme-primary">
                <row class="items-center justify-center gap-2">
                    @if ($buttons->loading('uploadProfilePhoto'))
                        <activity-indicator size="sm" color="#FFFFFF" a11y-label="Uploading photo"/>
                    @endif
                    <text class="font-semibold text-theme-on-primary">Upload photo</text>
                </row>
            </pressable>
        @else
            <text class="text-sm text-theme-on-surface-variant">Review your photo here before uploading it.</text>
        @endif
        <pressable @press="chooseProfilePhoto('camera')" class="w-full py-4 items-center rounded-2xl bg-theme-surface-variant">
            <text class="font-semibold text-theme-on-surface">Take photo</text>
        </pressable>
        <pressable @press="chooseProfilePhoto('library')" class="w-full py-4 items-center rounded-2xl bg-theme-surface-variant">
            <text class="font-semibold text-theme-on-surface">Choose from library</text>
        </pressable>
    @endif
@endif
