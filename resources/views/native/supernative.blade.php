@if (! $needsAuth && ! $loadingScreen && ! $readError && ! $toolsOpen && ! $reconnecting && ! $showEditProgress && ! $commentTarget && ! $liveOpen && ! $frame && \App\Support\SuperNativeRenderer::standaloneStack($data, $path))
    @php(\App\Support\SuperNativeRenderer::render($data, $path, null, $canGoBack, $previewValues ?? [], $previewGestures ?? null))
@else
@php($shell = \App\Support\SuperNativeRenderer::shell($needsAuth || $readError ? null : $data, $path, $frame))
<column :native-poll="(($entering ?? false) || ($success ?? false)) ? 65 : 0" class="{{ $shell['class'] }}" ref="{{ $shell['ref'] }}">
    @if ($needsAuth && $data)
        @include('native.supernative-auth')
    @elseif ($loadingScreen)
        @php(\App\Support\SuperNativeRenderer::loading($data, $path, $canGoBack))
    @elseif ($readError)
        <column class="w-full flex-1 px-8 items-center justify-center gap-4">
            <text class="text-lg font-semibold text-theme-on-surface">Live data unavailable</text>
            <text class="text-center text-theme-on-surface-variant">{{ $readError }}</text>
            <pressable :_press="$buttons->bind('refreshLive')" class="rounded-xl px-5 py-4 bg-theme-primary">
                <row class="items-center justify-center gap-2">
                    @if ($buttons->loading('refreshLive'))
                        <activity-indicator size="sm" color="#FFFFFF" a11y-label="Refreshing"/>
                    @endif
                    <text class="font-semibold text-theme-on-primary">Try again</text>
                </row>
            </pressable>
        </column>
    @else
        @php(\App\Support\SuperNativeRenderer::render($data, $path, $frame, $canGoBack, $previewValues ?? [], $previewGestures ?? null))
    @endif
    @if ($data && ! $needsAuth && ($toolsOpen || $readError))
        @include('native.supernative-tools')
    @endif
    @if ($reconnecting && ! $showEditProgress && ! $toolsOpen && ! $readError && ! $liveOpen && ! $commentTarget)
        <column class="absolute bottom-4 left-4 right-4 bg-theme-surface rounded-2xl py-2 px-4 shadow-lg">
            <text class="text-center text-sm text-theme-on-surface">Reconnecting…</text>
        </column>
    @endif
    @if ($showEditProgress)
        @php($progressTitle = $reconnecting ? 'Reconnecting…' : 'Editing '.($screenName ?: 'this screen'))
        <pressable ref="supernative-edit-progress" @press="dismissEditProgress"
            a11y-label="{{ $progressTitle }}. Your preview will refresh automatically. Keep browsing."
            class="absolute top-0 bottom-0 left-0 right-0 bg-black/40 items-center justify-center px-6">
            <column class="max-w-[316] items-center rounded-3xl bg-[#181716] border border-[#393633] shadow-lg p-6">
                <activity-indicator size="sm" color="#FF752F"/>
                <text :max-lines="2" class="w-full text-center text-xl font-semibold text-[#FCFBF8] mt-4">{{ $progressTitle }}</text>
                <text class="w-full text-center text-sm text-[#C6C2BD] mt-2">Your preview will refresh automatically.</text>
                <row class="w-full min-h-12 py-2 items-center justify-center mt-5 rounded-full bg-[#302E2B]">
                    <text class="text-sm font-semibold text-[#FCFBF8]">Keep browsing</text>
                </row>
            </column>
        </pressable>
    @endif
    @if ($data && ! ($data['live'] ?? false) && ! $updating && ($sample = $previewGestures?->samples->pending()))
        <bottom-sheet :visible="true" title="Preview only" :_dismiss="'finishSample(\''.$sample['id'].'\')'" detents="medium">
            <column class="w-full gap-4 px-5 pt-4 pb-8">
                <text class="text-lg font-semibold text-theme-on-surface">{{ $sample['label'] }}?</text>
                <text class="text-sm text-theme-on-surface-variant">This only affects your preview. Nothing will be sent to a server.</text>
                <pressable :_press="'finishSample(\''.$sample['id'].'\', true)'" class="w-full h-14 justify-center items-center rounded-2xl bg-theme-primary">
                    <text class="font-semibold text-theme-on-primary">Confirm {{ $sample['label'] }}</text>
                </pressable>
                <pressable :_press="'finishSample(\''.$sample['id'].'\')'" class="w-full py-3 items-center">
                    <text class="font-semibold text-theme-on-surface-variant">Cancel</text>
                </pressable>
            </column>
        </bottom-sheet>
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
    @if ($data && !($data['live'] ?? false) && $liveOpen)
        <bottom-sheet :visible="$liveOpen" title="Preview photo" @dismiss="closeLive" detents="large">
            <scroll-view class="w-full h-full">
                <column class="w-full gap-4 px-5 pt-4 pb-8">
                    <text class="text-sm text-theme-on-surface-variant">This photo stays on your phone and is discarded when you close the preview.</text>
                    @if ($writeError)
                        <text class="text-theme-destructive">{{ $writeError }}</text>
                    @endif
                    @if ($photoPath)
                        <image :native:key="$photoPath" :src="$photoPath" alt="Selected photo" fit="contain" class="w-full h-56 rounded-2xl"/>
                    @endif
                    @if ($photoBusy)
                        <text class="text-theme-on-surface">Waiting for the photo picker…</text>
                    @else
                        @include('native.supernative-picker-buttons')
                    @endif
                    <pressable @press="closeLive" class="w-full py-4 items-center rounded-2xl bg-theme-primary">
                        <text class="text-theme-on-primary font-semibold">Close photo preview</text>
                    </pressable>
                </column>
            </scroll-view>
        </bottom-sheet>
    @endif
    @if (($data['live'] ?? false) && ! $needsAuth)
        @php($profilePicker = ($editing['action']['method'] ?? null) === 'PHOTO' && empty($editing['action']['photo_message']))
        @if ($liveOpen && $profilePicker)
            <column class="w-full px-5 pt-3 pb-5 gap-3 bg-theme-background">
                <row class="w-full items-center justify-between">
                    <text class="flex-1 font-semibold text-theme-on-surface">Change profile photo</text>
                    @if (!$buttons->busy())
                        <pressable @press="closeLive" class="min-h-11 px-3 justify-center">
                            <text class="text-theme-primary">{{ $writeBlocked ? 'Close' : 'Cancel' }}</text>
                        </pressable>
                    @endif
                </row>
                @if ($updating)
                    <text class="text-theme-on-surface-variant">Updating this screen…</text>
                @else
                    @include('native.supernative-photo')
                @endif
            </column>
        @else
        <bottom-sheet :visible="$liveOpen" title="Live data" :permanent="$buttons->busy()" @dismiss="closeLive" detents="large">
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
                            @if ($authError && !$buttons->busy())
                                <text class="text-theme-destructive">{{ $authError }}</text>
                            @endif
                            <pressable :_press="$buttons->bind('submitAuth', $authGeneration)" class="w-full py-4 items-center rounded-2xl bg-theme-destructive">
                                <row class="items-center justify-center gap-2">
                                    @if ($buttons->loading('submitAuth', $authGeneration))
                                        <activity-indicator size="sm" color="#FFFFFF" a11y-label="Logging out"/>
                                    @endif
                                    <text class="font-semibold text-theme-on-primary">Confirm log out</text>
                                </row>
                            </pressable>
                        @elseif (! $editing)
                            @if ($readError)
                                <text class="text-theme-destructive">{{ $readError }}</text>
                            @endif
                            <pressable :_press="$buttons->bind('refreshLive')" class="w-full rounded-2xl bg-theme-primary py-4 items-center">
                                <row class="items-center justify-center gap-2">
                                    @if ($buttons->loading('refreshLive'))
                                        <activity-indicator size="sm" color="#FFFFFF" a11y-label="Refreshing"/>
                                    @endif
                                    <text class="font-semibold text-theme-on-primary">Refresh data</text>
                                </row>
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
                                                :keyboard="$field['keyboard'] ?? (in_array($field['type'], ['email', 'phone', 'number', 'decimal', 'url'], true) ? $field['type'] : 'text')"
                                                max-length="2000" class="w-full p-4 rounded-2xl bg-theme-surface-variant text-theme-on-surface"/>
                                        @endif
                                    </column>
                                @endif
                            @endforeach
                            @if ($writeError && !$buttons->busy())
                                <text class="text-sm text-theme-destructive">{{ $writeError }}</text>
                            @endif
                            @if (! $writeBlocked)
                                @if ($review !== null)
                                    <pressable :_press="$buttons->bind('sendAction')" class="w-full py-4 items-center rounded-2xl {{ $deleting ? 'bg-theme-destructive' : 'bg-theme-primary' }}">
                                        <row class="items-center justify-center gap-2">
                                            @if ($buttons->loading('sendAction'))
                                                <activity-indicator size="sm" color="#FFFFFF" a11y-label="Submitting"/>
                                            @endif
                                            <text class="font-semibold text-theme-on-primary">{{ $deleting ? 'Delete' : 'Send' }}</text>
                                        </row>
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
    @endif
    @if ($saveAlert ?? null)
        <pressable ref="save-alert" @press="dismissSaveAlert" class="absolute top-0 bottom-0 left-0 right-0 bg-black/40 items-center justify-center px-6">
            <column :scale="($success ?? false) && ($data['saveEffect'] ?? 'Pop') === 'Pop' ? 0.88 : 1" :translate-y="($success ?? false) && ($data['saveEffect'] ?? 'Pop') === 'Rise' ? 14 : 0" animate-duration="260" class="w-full max-w-[316] items-center rounded-3xl shadow-lg p-6 gap-3 {{ $saveAlert === 'accent' ? 'bg-theme-primary' : 'bg-theme-surface' }}">
                <text class="text-xl font-bold {{ $saveAlert === 'accent' ? 'text-theme-on-primary' : 'text-theme-on-surface' }}">Saved</text>
                <text class="{{ $saveAlert === 'accent' ? 'text-theme-on-primary' : 'text-theme-on-surface' }}">Your changes were saved.</text>
                <pressable @press="dismissSaveAlert" class="w-full rounded-full py-3 items-center {{ $saveAlert === 'accent' ? 'bg-theme-on-primary' : 'bg-theme-primary' }}">
                    <text class="font-semibold {{ $saveAlert === 'accent' ? 'text-theme-primary' : 'text-theme-on-primary' }}">OK</text>
                </pressable>
            </column>
        </pressable>
    @endif
</column>
@endif
