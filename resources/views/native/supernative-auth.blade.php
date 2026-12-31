{{-- Keep the destination and exit control outside the app-branded, scrollable form. --}}
<column class="w-full items-center">
    <column class="w-full max-w-[480] px-5 pt-1 pb-3 gap-1">
        <row class="w-full items-center gap-2">
            <column class="w-8 h-8 items-center justify-center rounded-full bg-[#090909]">
                <skia-canvas :scene="App\Support\JumpSkia::mark()" fit="contain"
                    canvas-id="jump-account-mark" class="w-6 h-6"/>
            </column>
            <text class="flex-1 text-base font-semibold tracking-tight text-theme-on-surface">Jump preview</text>
            <pressable @press="leavePreview" class="h-[48] px-3 justify-center">
                <text class="text-base font-semibold text-theme-on-surface">Done</text>
            </pressable>
        </row>
        <row class="w-full items-center gap-2">
            <native:icon :ios="App\Icons\Ios::Lock" :android="App\Icons\Android::Lock" :size="16" :color="theme('on-surface-variant')"/>
            <column class="flex-1">
                <text class="text-xs text-theme-on-surface-variant">SuperNative sends your app credentials to</text>
                <text class="w-full text-sm font-semibold text-theme-on-surface">{{ $authHost }}</text>
            </column>
        </row>
        @if ($deviceAvailable && !$deviceLocked)
            <checkbox ref="live-device-lock" :value="$useBiometrics" label="Use biometrics on this device" @change="chooseBiometrics"/>
        @endif
    </column>
</column>
@if ($deviceLocked)
    <text class="px-5 py-3 text-theme-on-surface">Confirm on your device to continue.</text>
@elseif (\App\Support\SuperNativeRenderer::renderAccount($data, $authPage, $authGeneration, $buttons))
    @if ($authError || $authNotice)
        <text class="px-5 py-2 text-theme-on-surface">{{ $authError ?? $authNotice }}</text>
    @endif
    @if ($buttons->busy())
        <activity-indicator size="sm" a11y-label="Submitting"/>
    @endif
@else
<scroll-view class="w-full flex-1">
    <column class="w-full items-center">
        <column class="w-full max-w-[480] px-5 pt-2 pb-10 gap-5">
            <row class="w-full rounded-3xl bg-[{{ $authColor }}] pl-5 pr-3 py-4 items-center gap-2">
                <column class="flex-1 gap-1">
                    <text class="text-sm font-medium {{ $authInk }}">{{ match ($authPage) {
                        'register' => 'Create your account',
                        'forgot' => 'Reset password',
                        default => 'Welcome back',
                    } }}</text>
                    <text font="editorial" :max-lines="2" class="w-full text-[40] {{ $authInk }}">{{ $data['name'] ?? 'App preview' }}</text>
                </column>
                <skia-canvas :scene="App\Support\JumpSkia::accountSeal($authInk === 'text-black')" fit="contain"
                    canvas-id="jump-account-seal" class="w-[84] h-[84]"/>
            </row>
            @if ($authNotice)
                <text class="text-sm text-theme-on-surface">{{ $authNotice }}</text>
            @endif
            <column :native:key="'auth-form-'.$authGeneration" class="w-full gap-4">
                @if ($authPage === 'register')
                    <column class="w-full gap-2">
                        <text class="text-sm font-semibold text-theme-on-surface">Name</text>
                        <native:bare-text-input ref="app-name" @change="enterAuth({{ $authGeneration }}, 'name')"
                            placeholder="Your name" max-length="255" class="w-full rounded-2xl px-4 py-4 bg-theme-surface-variant text-base text-theme-on-surface"/>
                    </column>
                @endif
                <column class="w-full gap-2">
                    <text class="text-sm font-semibold text-theme-on-surface">Email</text>
                    <native:bare-text-input ref="app-email" @change="enterAuth({{ $authGeneration }}, 'email')"
                        placeholder="you@example.com" keyboard="email" autocapitalize="none" max-length="255"
                        class="w-full rounded-2xl px-4 py-4 bg-theme-surface-variant text-base text-theme-on-surface"/>
                </column>
                @if ($authPage !== 'forgot')
                    <column class="w-full gap-2">
                        <text class="text-sm font-semibold text-theme-on-surface">Password</text>
                        <native:bare-text-input ref="app-password" @change="enterAuth({{ $authGeneration }}, 'password')"
                            secure keyboard="password" :placeholder="$authPage === 'register' ? 'At least 8 characters' : 'Your app password'"
                            max-length="255" class="w-full rounded-2xl px-4 py-4 bg-theme-surface-variant text-base text-theme-on-surface"/>
                    </column>
                @endif
            </column>
            @if ($authError && !$buttons->busy())
                <text class="text-sm text-theme-destructive">{{ $authError }}</text>
            @endif
            @if ($updating)
                <text class="text-center text-sm text-theme-on-surface-variant">Updating the app preview…</text>
            @else
                <pressable :_press="$buttons->bind('submitAuth', $authGeneration)" class="w-full items-center py-4 rounded-full bg-[{{ $authColor }}]">
                    <row class="items-center justify-center gap-2">
                        @if ($buttons->loading('submitAuth', $authGeneration))
                            <activity-indicator size="sm" color="{{ $authInk === 'text-black' ? '#111111' : '#FFFFFF' }}" a11y-label="Submitting"/>
                        @endif
                        <text class="text-base font-semibold {{ $authInk }}">{{ $authPage === 'forgot' ? 'Send reset link' : $authTitle }}</text>
                    </row>
                </pressable>
                @if ($authPage === 'login')
                    <row class="w-full items-center justify-between">
                        <pressable @press="authPage('register')" class="min-h-12 justify-center py-3">
                            <text class="font-semibold text-theme-on-surface">Create account</text>
                        </pressable>
                        <pressable @press="authPage('forgot')" class="min-h-12 justify-center py-3">
                            <text class="text-sm text-theme-on-surface-variant">Forgot password?</text>
                        </pressable>
                    </row>
                @else
                    <pressable @press="authPage('login')" class="w-full py-3 items-center">
                        <text class="font-semibold text-theme-on-surface">Back to sign in</text>
                    </pressable>
                @endif
            @endif
        </column>
    </column>
</scroll-view>

@endif
