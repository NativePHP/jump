<column class="w-full h-full bg-theme-background safe-area">
    <row class="w-full items-center py-2 bg-theme-surface {{ ($data['live'] ?? false) ? 'gap-1 px-2' : 'gap-2 px-3' }}">
        @if ($canGoBack)
            <pressable @press="go('back')" class="p-2">
                <text class="text-sm font-semibold text-theme-primary">Back</text>
            </pressable>
        @endif
        <column class="flex-1">
            <text :max-lines="1" class="text-xs font-bold text-theme-primary">{{ $updating ? 'Updating…' : ($commentSent ? ($editSent ? 'Sent to AI' : 'Comment sent') : ($saved ? 'Saved' : ($message && $data ? $message : ($data['name'] ?? 'SUPERNATIVE')))) }}</text>
            <text :max-lines="1" class="text-sm font-semibold text-theme-on-surface">{{ $screenName ?: 'Preview' }}</text>
        </column>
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
        <row class="w-full items-center gap-1 px-3 py-1 bg-theme-surface-variant">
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
    @if ($needsAuth && $data)
        @include('native.supernative-auth')
    @elseif ($readError)
        <column class="w-full flex-1 px-8 items-center justify-center gap-4">
            <text class="text-lg font-semibold text-theme-on-surface">Live data unavailable</text>
            <text class="text-center text-theme-on-surface-variant">{{ $readError }}</text>
            <pressable @press="refreshLive" class="rounded-xl px-5 py-4 bg-theme-primary">
                <text class="font-semibold text-theme-on-primary">Try again</text>
            </pressable>
        </column>
    @elseif ($data)
        @php(\App\Support\SuperNativeRenderer::render($data, $path, $frame))
    @else
        <column class="w-full flex-1 px-8 items-center justify-center gap-5">
            <text class="text-lg font-semibold text-center text-theme-on-surface">{{ $message ?? 'Connecting to SuperNative…' }}</text>
            <pressable @press="leavePreview" class="rounded-xl px-5 py-4 bg-theme-primary">
                <text class="font-semibold text-theme-on-primary">Return to Jump</text>
            </pressable>
        </column>
    @endif
    <bottom-sheet :visible="$commentTarget !== null" title="Add comment" :permanent="$sendingComment" @dismiss="closeComment" detents="large">
        @if ($commentTarget)
            <scroll-view class="w-full h-full">
                <column class="w-full gap-4 px-5 pt-4 pb-8">
                    <column class="w-full gap-1">
                        <text class="text-sm text-theme-on-surface-variant">{{ $data['name'] ?? 'SuperNative' }}</text>
                        <text class="text-lg font-semibold text-theme-on-surface">{{ $commentTarget['name'] }}</text>
                    </column>
                    <native:bare-text-input native:model="comment" :disabled="$sendingComment" placeholder="What would you change on this screen?"
                        multiline autofocus min-lines="3" max-lines="6" max-length="1000"
                        class="w-full p-4 text-base rounded-2xl bg-theme-surface-variant text-theme-on-surface"/>
                    @if ($hasScreenshot)
                        <toggle native:model="includeScreenshot" :disabled="$sendingComment" label="Include screenshot" class="w-full"/>
                    @elseif (! $screenUnavailable)
                        <text class="text-sm text-theme-on-surface-variant">Screenshot unavailable. You can still send your comment.</text>
                    @endif
                    @if ($commentError)
                        <text class="text-sm text-theme-destructive">{{ $commentError }}</text>
                    @endif
                    @if ($updating)
                        <text class="text-sm text-theme-on-surface-variant">This screen is updating. Your comment will stay here until it's ready.</text>
                    @elseif (! $screenUnavailable)
                        <text class="text-sm text-theme-on-surface-variant">Sending starts an AI edit on this screen. Your comment and any attached screenshot go to SuperNative’s AI and project chat.</text>
                        @if ($sendingComment)
                            <row class="w-full h-14 items-center justify-center gap-2 rounded-2xl bg-theme-primary">
                                <activity-indicator size="sm" color="#FFFFFF"/>
                                <text class="font-semibold text-theme-on-primary">{{ $includeScreenshot ? 'Sending with screenshot…' : 'Sending comment…' }}</text>
                            </row>
                        @else
                            <pressable @press="sendComment" class="w-full h-14 justify-center items-center rounded-2xl bg-theme-primary">
                                <text class="font-semibold text-theme-on-primary">{{ $includeScreenshot ? 'Send to AI with screenshot' : 'Send to AI' }}</text>
                            </pressable>
                        @endif
                    @endif
                    @unless ($sendingComment)
                        <pressable @press="closeComment" class="w-full py-3 items-center">
                            <text class="font-semibold text-theme-on-surface-variant">Cancel</text>
                        </pressable>
                    @endunless
                </column>
            </scroll-view>
        @endif
    </bottom-sheet>
    @if (($data['live'] ?? false) && ! $needsAuth)
        <bottom-sheet :visible="$liveOpen" title="Live data" @dismiss="closeLive" detents="large">
            @if ($liveOpen)
                <scroll-view class="w-full h-full">
                    <column class="w-full gap-4 px-5 pt-4 pb-8">
                        @if ($editing || $frame)
                            <column class="w-full gap-1">
                                <text class="text-sm text-theme-on-surface-variant">{{ $editing['account'] ?? $frame->account }}</text>
                                <text class="text-lg font-semibold text-theme-on-surface">{{ $editing['name'] ?? $frame->screen['name'] }}</text>
                            </column>
                        @endif
                        @if ($updating)
                            <text class="text-sm text-theme-on-surface-variant">Updating this screen. Live actions will return when it's ready.</text>
                        @elseif ($confirmingLogout)
                            <text class="text-xl font-bold text-theme-on-surface">Log out of {{ $data['name'] ?? 'this app' }}?</text>
                            <text class="text-sm text-theme-on-surface-variant">{{ $authHost }}</text>
                            @if ($authError)
                                <text class="text-theme-destructive">{{ $authError }}</text>
                            @endif
                            <pressable @press="submitAuth({{ $authGeneration }})" class="w-full py-4 items-center rounded-2xl bg-theme-destructive">
                                <text class="font-semibold text-theme-on-primary">Confirm log out</text>
                            </pressable>
                        @elseif (! $editing)
                            @if ($readError)
                                <text class="text-theme-destructive">{{ $readError }}</text>
                            @endif
                            <pressable @press="refreshLive" class="w-full rounded-2xl bg-theme-primary py-4 items-center">
                                <text class="font-semibold text-theme-on-primary">Refresh data</text>
                            </pressable>
                            @if ($frame && $frame->actions)
                                <text class="text-sm font-semibold text-theme-on-surface-variant">Actions on this screen</text>
                                @foreach ($frame->actions as $item)
                                    <pressable @press="openAction({{ $item['id'] }})" class="w-full p-4 rounded-2xl bg-theme-surface-variant">
                                        <text class="font-semibold text-theme-on-surface">{{ $item['label'] }}</text>
                                    </pressable>
                                @endforeach
                            @elseif ($frame)
                                <text class="text-sm text-theme-on-surface-variant">This screen has no write actions.</text>
                            @endif
                            @if ($authHost)
                                <pressable @press="requestLogout" class="w-full py-3 items-center">
                                    <text class="font-semibold text-theme-destructive">Log out</text>
                                </pressable>
                            @endif
                        @elseif ($editing['action']['method'] === 'PHOTO')
                            @include('native.supernative-photo')
                        @else
                            @php($action = $editing['action'])
                            @php($deleting = $action['method'] === 'DELETE')
                            <text class="text-xl font-bold text-theme-on-surface">{{ $action['label'] }}</text>
                            @if ($review !== null)
                                <text class="font-semibold text-theme-destructive">{{ $deleting ? 'This will delete real data in the app.' : 'This will change real data in the app.' }}</text>
                            @endif
                            @foreach ($action['fields'] as $index => $field)
                                @if ($review === null || isset($review[$field['name']]))
                                    <column class="w-full gap-2">
                                        <text class="text-sm font-semibold text-theme-on-surface-variant">{{ $field['label'].($review === null && ! $field['required'] ? ' (optional)' : '') }}</text>
                                        @if ($review !== null)
                                            <text class="text-theme-on-surface">{{ $field['type'] === 'toggle' ? ($review[$field['name']] === '1' ? 'Yes' : 'No') : $review[$field['name']] }}</text>
                                        @elseif ($field['type'] === 'toggle')
                                            <toggle ref="live-field-{{ $index }}" :value="($inputs[$index] ?? '0') === '1'" @change="liveInput({{ $index }})"/>
                                        @elseif ($field['type'] === 'select')
                                            <native:select ref="live-field-{{ $index }}" :value="$inputs[$index] ?? ''" @change="liveInput({{ $index }})"
                                                :options="$field['options']" placeholder="Choose an option" class="w-full"/>
                                        @else
                                            <native:bare-text-input ref="live-field-{{ $index }}" :value="$inputs[$index] ?? ''" @change="liveInput({{ $index }})"
                                                :multiline="$field['type'] === 'multiline'" :min-lines="$field['type'] === 'multiline' ? 3 : 1"
                                                :placeholder="$field['type'] === 'date' ? 'YYYY-MM-DD' : $field['label']"
                                                :keyboard="in_array($field['type'], ['email', 'phone', 'number', 'decimal', 'url'], true) ? $field['type'] : 'text'"
                                                max-length="2000" class="w-full p-4 rounded-2xl bg-theme-surface-variant text-theme-on-surface"/>
                                        @endif
                                    </column>
                                @endif
                            @endforeach
                            @if ($writeError)
                                <text class="text-sm text-theme-destructive">{{ $writeError }}</text>
                            @endif
                            @if (! $writeBlocked)
                                @if ($review !== null)
                                    <pressable @press="sendAction" class="w-full py-4 items-center rounded-2xl {{ $deleting ? 'bg-theme-destructive' : 'bg-theme-primary' }}">
                                        <text class="font-semibold text-theme-on-primary">{{ $deleting ? 'Delete' : 'Send' }}</text>
                                    </pressable>
                                    @if ($action['fields'])
                                        <pressable @press="editAction" class="w-full py-3 items-center">
                                            <text class="font-semibold text-theme-primary">Edit values</text>
                                        </pressable>
                                    @endif
                                @else
                                    <pressable @press="reviewAction" class="w-full py-4 items-center rounded-2xl bg-theme-primary">
                                        <text class="font-semibold text-theme-on-primary">Review changes</text>
                                    </pressable>
                                @endif
                            @endif
                        @endif
                        <pressable @press="closeLive" class="w-full py-3 items-center">
                            <text class="font-semibold text-theme-on-surface-variant">{{ $confirmingLogout || ($editing && ! $writeBlocked) ? 'Cancel' : 'Close' }}</text>
                        </pressable>
                    </column>
                </scroll-view>
            @endif
        </bottom-sheet>
    @endif
</column>
