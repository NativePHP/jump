{{-- Preview controls float above the canvas and never reserve space in the app's navigation bar. --}}
<column class="{{ $needsAuth || $readError ? 'w-full' : 'absolute left-3 right-3 bottom-3' }} py-2 gap-1 bg-theme-surface border border-theme-outline rounded-2xl shadow-lg">
    @if(isset($data['appearance']))
        <row class="w-full items-center justify-around">
            @foreach(['system', 'light', 'dark'] as $mode)
                @php($changeMode = "previewAppearance('$mode')")
                <pressable :_press="$changeMode" class="p-3">
                    <text class="text-theme-on-surface">{{ ucfirst($mode) }}</text>
                </pressable>
            @endforeach
        </row>
    @endif
    <row class="w-full items-center gap-2 px-3">
        @if ($canGoBack && ! ($nativeBar['back'] ?? false))
            @php($backAction = ($data['live'] ?? false) ? $buttons->bind('go', 'back') : "go('back')")
            <pressable :_press="$backAction" class="p-2">
                @if ($buttons->loading('go', 'back'))
                    <activity-indicator size="sm" a11y-label="Going back"/>
                @else
                    <text class="text-sm font-semibold text-theme-primary">Back</text>
                @endif
            </pressable>
        @endif
        <column class="flex-1">
            <text :max-lines="1" class="text-xs font-bold text-theme-primary">{{ $updating ? 'Updating…' : ($commentSent ? ($editSent ? 'Sent to AI' : 'Comment sent') : ($saved ? 'Saved' : ($message && $data ? $message : ($data['name'] ?? 'SUPERNATIVE')))) }}</text>
            <text :max-lines="1" class="text-sm font-semibold text-theme-on-surface">{{ $screenName ?: 'Preview' }}</text>
        </column>
        @if (! $needsAuth && ! $readError)
            <pressable @press="togglePreviewTools" class="p-3">
                <text class="text-sm font-semibold text-theme-on-surface-variant">Hide</text>
            </pressable>
        @endif
    </row>
    <row class="w-full justify-end items-center gap-2 px-3">
        @if (($data['live'] ?? false) && ! $updating && ! $needsAuth)
            <pressable @press="openLive" class="px-3 py-3 rounded-full bg-theme-surface-variant">
                <text class="text-sm font-bold text-theme-primary">Live</text>
            </pressable>
        @endif
        @if ($data && ! $readError && ! $updating && ! $needsAuth && ! $editResult)
            <pressable ref="supernative-capture-preview" @press="openComment" class="px-3 py-3 rounded-full bg-theme-primary">
                <text class="text-sm font-semibold text-theme-on-primary">Comment</text>
            </pressable>
        @endif
        <pressable @press="leavePreview" class="px-4 py-3 rounded-full bg-theme-surface-variant">
            <text class="text-sm font-semibold text-theme-on-surface">Done</text>
        </pressable>
    </row>
    @if ($editResult)
        <row class="w-full items-center gap-1 px-3 py-1">
            <text class="flex-1 text-sm font-semibold text-theme-on-surface">{{ match ($editResult) {
                'changed' => 'Did this fix it?',
                'failed' => 'The edit failed.',
                default => 'No changes were made.',
            } }}</text>
            <pressable @press="dismissEditReview" class="px-2 py-3">
                <text class="text-sm font-semibold text-theme-on-surface">{{ $editResult === 'changed' ? 'Looks good' : 'Dismiss' }}</text>
            </pressable>
            <pressable ref="supernative-capture-preview" @press="openComment" class="rounded-full px-3 py-3 bg-theme-primary">
                <text class="text-sm font-semibold text-theme-on-primary">Needs work</text>
            </pressable>
        </row>
    @endif
</column>
