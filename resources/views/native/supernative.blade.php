<column class="w-full h-full bg-theme-background safe-area">
    <row class="w-full items-center gap-2 px-4 py-2 bg-theme-surface">
        @if ($canGoBack)
            <pressable @press="go('back')" class="p-2">
                <text class="text-sm font-semibold text-theme-primary">Back</text>
            </pressable>
        @endif
        <column class="flex-1">
            <text class="text-xs font-bold text-theme-primary">SUPERNATIVE</text>
            <text class="text-sm font-semibold text-theme-on-surface">{{ $data['name'] ?? 'Preview' }}</text>
        </column>
        @if ($data)
            <text class="text-xs text-theme-on-surface-variant">{{ $message ?? 'Live preview' }}</text>
        @endif
        <pressable @press="leavePreview" class="px-4 py-3 rounded-full bg-theme-surface-variant">
            <text class="text-sm font-semibold text-theme-on-surface">Done</text>
        </pressable>
    </row>
    @if ($data)
        @php(\App\Support\SuperNativeRenderer::render($data, $path))
    @else
        <column class="w-full flex-1 px-8 items-center justify-center gap-5">
            <text class="text-lg font-semibold text-center text-theme-on-surface">{{ $message ?? 'Connecting to SuperNative…' }}</text>
            <pressable @press="leavePreview" class="rounded-xl px-5 py-4 bg-theme-primary">
                <text class="font-semibold text-theme-on-primary">Return to Jump</text>
            </pressable>
        </column>
    @endif
</column>
