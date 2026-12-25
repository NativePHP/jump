<scroll-view class="w-full flex-1">
    <column class="w-full px-6 pt-4 pb-10 gap-5">
        <column class="w-full gap-2">
            <column class="w-12 h-1 rounded-full bg-[{{ $authColor }}]"></column>
            <text class="text-3xl font-bold text-theme-on-surface">{{ $data['name'] ?? 'App preview' }}</text>
            <text class="text-base font-semibold text-theme-on-surface">{{ $authTitle }}</text>
            <text class="text-sm text-theme-on-surface-variant">Use your app account here. SuperNative sends your details to</text>
            <text class="text-sm font-semibold text-theme-on-surface">{{ $authHost }}</text>
        </column>
        @if ($authNotice)
            <text class="text-sm text-theme-on-surface">{{ $authNotice }}</text>
        @endif
        <column :native:key="'auth-form-'.$authGeneration" class="w-full gap-4">
            @if ($authPage === 'register')
                <column class="w-full gap-2">
                    <text class="text-sm font-semibold text-theme-on-surface">Name</text>
                    <native:bare-text-input ref="app-name" @change="enterAuth({{ $authGeneration }}, 'name')"
                        placeholder="Your name" max-length="255" class="w-full rounded-2xl p-4 bg-theme-surface-variant text-theme-on-surface"/>
                </column>
            @endif
            <column class="w-full gap-2">
                <text class="text-sm font-semibold text-theme-on-surface">Email</text>
                <native:bare-text-input ref="app-email" @change="enterAuth({{ $authGeneration }}, 'email')"
                    placeholder="you@example.com" keyboard="email" autocapitalize="none" max-length="255"
                    class="w-full rounded-2xl p-4 bg-theme-surface-variant text-theme-on-surface"/>
            </column>
            @if ($authPage !== 'forgot')
                <column class="w-full gap-2">
                    <text class="text-sm font-semibold text-theme-on-surface">Password</text>
                    <native:bare-text-input ref="app-password" @change="enterAuth({{ $authGeneration }}, 'password')"
                        secure keyboard="password" :placeholder="$authPage === 'register' ? 'At least 8 characters' : 'Your app password'"
                        max-length="255" class="w-full rounded-2xl p-4 bg-theme-surface-variant text-theme-on-surface"/>
                </column>
            @endif
        </column>
        @if ($authError && !$buttons->busy())
            <text class="text-sm text-theme-destructive">{{ $authError }}</text>
        @endif
        @if (! $updating)
            <pressable :_press="$buttons->bind('submitAuth', $authGeneration)" class="w-full items-center py-4 rounded-2xl bg-[{{ $authColor }}]">
                <row class="items-center justify-center gap-2">
                    @if ($buttons->loading('submitAuth', $authGeneration))
                        <activity-indicator size="sm" color="{{ $authInk === 'text-black' ? '#111111' : '#FFFFFF' }}" a11y-label="Submitting"/>
                    @endif
                    <text class="font-semibold {{ $authInk }}">{{ $authPage === 'forgot' ? 'Send reset link' : $authTitle }}</text>
                </row>
            </pressable>
            @if ($authPage === 'login')
                <row class="w-full items-center justify-between">
                    <pressable @press="authPage('register')" class="py-3">
                        <text class="font-semibold text-theme-on-surface">Create account</text>
                    </pressable>
                    <pressable @press="authPage('forgot')" class="py-3">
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
</scroll-view>
