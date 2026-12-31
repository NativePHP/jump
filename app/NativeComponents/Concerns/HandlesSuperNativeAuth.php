<?php

declare(strict_types=1);

namespace App\NativeComponents\Concerns;

use Illuminate\Support\Str;
use InvalidArgumentException;
use SensitiveParameter;
use Throwable;

/** Authentication belongs to the previewed app and lasts only for this grant. */
trait HandlesSuperNativeAuth
{
    use RemembersLiveAccount;

    private const AUTH_PAGES = ['login' => 'Sign in', 'register' => 'Create account', 'forgot' => 'Reset password'];

    private ?string $authHost = null;

    private string $authMode = 'login';

    private int $authGeneration = 0;

    /** Private input buffer. Never echo credentials into the native render tree. */
    private array $authInput = [];

    private bool $authBusy = false;

    private bool $checkingAccess = false;

    private ?string $authError = null;

    private ?string $authNotice = null;

    private ?array $authAttempt = null;

    private ?array $logoutTarget = null;

    private function needsAuth(): bool
    {
        return $this->authHost !== null && ($this->snapshot['auth']['signed_in'] ?? null) !== true;
    }

    private function acceptAuth(array $data): void
    {
        $auth = $data['auth'] ?? null;
        if ($auth === null && $this->authHost === null) {
            return;
        }
        $host = $auth['host'] ?? null;
        if (($data['live'] ?? false) !== true || ! is_bool($auth['signed_in'] ?? null)
            || ! is_string($host) || strlen($host) > 253
            || ! preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+laravel\.cloud$/iD', $host)
            || ($this->authHost !== null && $this->authHost !== $host)) {
            throw new InvalidArgumentException('Invalid preview sign-in destination.');
        }
        foreach (['login', 'register', 'forgot', 'logout'] as $key) {
            $path = $auth[$key] ?? null;
            if ($path !== null && (! is_string($path) || ! preg_match('~^/s[1-9][0-9]{0,17}$~D', $path))) {
                throw new InvalidArgumentException('Invalid sign-in screen.');
            }
        }
        $key = $this->deviceScope($auth);
        if ($this->authHost !== null && $this->deviceKey !== $key) {
            throw new InvalidArgumentException('The sign-in scope changed.');
        }
        $this->deviceKey = $key;
        $this->authHost = $host;
        $old = $this->snapshot['auth'] ?? null;
        if (($old['signed_in'] ?? null) !== $auth['signed_in']) {
            $this->clearAccountContent();
            $this->resetAuthForm();
        } elseif (! $auth['signed_in'] && (($old[$this->authMode] ?? null) !== ($auth[$this->authMode] ?? null)
            || ($data['name'] ?? '') !== ($this->snapshot['name'] ?? '')
            || array_find($data['screens'], fn ($s) => $s['path'] === ($auth[$this->authMode] ?? null))
                !== array_find($this->snapshot['screens'] ?? [], fn ($s) => $s['path'] === ($auth[$this->authMode] ?? null)))) {
            $this->resetAuthForm();
            $this->authNotice = 'The app changed. Check the destination before signing in.';
        }
    }

    private function resetAuthForm(string $mode = 'login'): void
    {
        $this->useBiometrics = false;
        $this->authMode = $mode;
        $this->authInput = [];
        $this->authError = $this->authNotice = $this->authAttempt = $this->logoutTarget = null;
        $this->authGeneration++;
    }

    private function canAuthenticate(): bool
    {
        if ($this->challenge || $this->authBusy || ! $this->token || ! $this->snapshot || ! $this->authHost || $this->updating) {
            return false;
        }
        if ($this->expires <= time()) {
            $this->endPreview();

            return false;
        }

        return true;
    }

    public function authPage(string $mode): void
    {
        if ($this->needsAuth() && $this->canAuthenticate() && isset(self::AUTH_PAGES[$mode])) {
            $this->resetAuthForm($mode);
            $this->current = $this->snapshot['auth'][$mode] ?? '';
        }
    }

    public function enterAuth(int $generation, string $field, #[SensitiveParameter] string $value): void
    {
        if ($generation !== $this->authGeneration || ! $this->needsAuth() || ! $this->canAuthenticate()) {
            return;
        }
        if ($field === 'email' || ($field === 'name' && $this->authMode === 'register')
            || ($field === 'password' && $this->authMode !== 'forgot')) {
            $this->authInput[$field] = $value;
            $this->authError = $this->authNotice = null;
        }
    }

    public function requestLogout(): void
    {
        if (! $this->liveSession() || ! $this->authHost || $this->editing || $this->commentTarget || $this->logoutTarget) {
            return;
        }
        $this->resetAuthForm();
        $this->liveOpen = true;
        $this->logoutTarget = ['path' => $this->current, 'account' => $this->frame?->account];
    }

    /** A fresh relay is authoritative. Do not reuse the old user's screen or ETag. */
    private function reloadAccount(bool $checkOnly = false): void
    {
        $this->clearAccountContent();
        $this->resetAuthForm();
        $this->snapshot = $this->etag = null;
        $this->message = 'Checking account…';
        $this->checkingAccess = $checkOnly;
        try {
            $this->refreshPreview();
        } finally {
            $this->checkingAccess = false;
        }
    }

    public function submitAuth(int $generation): void
    {
        if ($generation !== $this->authGeneration || ! $this->canAuthenticate()) {
            return;
        }
        $mode = $this->authMode;
        $fields = [];
        if ($this->logoutTarget) {
            if (! $this->liveOpen || $this->needsAuth() || $this->logoutTarget['path'] !== $this->current
                || $this->logoutTarget['account'] !== $this->frame?->account) {
                $this->closeLive();

                return;
            }
            $mode = 'logout';
            $this->forgetDevice();
        } elseif ($this->needsAuth()) {
            $email = trim($this->authInput['email'] ?? '');
            $name = trim($this->authInput['name'] ?? '');
            $password = $this->authInput['password'] ?? '';
            if ($mode === 'register' && ($name === '' || mb_strlen($name) > 255)) {
                $this->authError = 'Enter your name.';

                return;
            }
            if (! filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 255) {
                $this->authError = 'Enter a valid email address.';

                return;
            }
            if ($mode !== 'forgot' && ($password === '' || mb_strlen($password) > 255
                || ($mode === 'register' && mb_strlen($password) < 8))) {
                $this->authError = $mode === 'register' ? 'Choose a password of 8–255 characters.' : 'Enter your password.';

                return;
            }
            $fields = ['email' => $email];
            if ($mode === 'register') {
                $fields['name'] = $name;
            }
            if ($mode !== 'forgot') {
                $fields['password'] = $password;
            }
        } else {
            return;
        }

        if ($this->deviceKey && $mode === 'login') {
            $fields['remember'] = true;
            $fields['challenge'] = $this->useBiometrics;
        }
        $signature = hash_hmac('sha256', serialize([$mode, $fields]), $this->token);
        if (($this->authAttempt['signature'] ?? null) !== $signature) {
            $this->authAttempt = ['signature' => $signature, 'id' => (string) Str::uuid()];
        }
        $this->authBusy = true;
        $this->authError = $this->authNotice = null;
        // Fresh field identities clear native text buffers and reject delayed
        // edits and repeat taps from the submitted form.
        $this->authInput = [];
        $this->authGeneration++;
        try {
            $response = $this->request($this->token)->post(self::BASE.'/auth', [
                'mode' => $mode, 'request_id' => $this->authAttempt['id'], ...$fields,
            ]);
            if (in_array($response->status(), [401, 404, 410], true)) {
                $this->endPreview();

                return;
            }
            if ($response->status() === 403) {
                $this->reloadAccount(true);

                return;
            }
            if ($response->ok() && is_bool($response->json('signed_in'))) {
                if ($this->deviceKey && in_array($mode, ['login', 'register'], true)) {
                    $this->forgetDevice();
                    $handle = $response->json('handle');
                    if ($mode === 'login' && is_string($handle) && preg_match('/^[a-f0-9]{64}$/D', $handle)) {
                        if ($this->useBiometrics) {
                            $this->promptDevice($handle);

                            return;
                        }
                        if ($response->json('signed_in') === true) {
                            $this->rememberDevice($handle, false);
                        }
                    }
                }
                $this->reloadAccount();
                if ($this->needsAuth()) {
                    if ($mode === 'forgot' && $response->json('sent') === true) {
                        $this->authNotice = 'Check your email for a password reset link.';
                    } elseif ($mode === 'register') {
                        $this->authNotice = 'Sign in to continue with your new account.';
                    } elseif ($mode !== 'logout') {
                        $this->authError = 'Sign-in could not be confirmed. Please try again.';
                    }
                } elseif ($mode === 'logout' && $this->snapshot) {
                    $this->endPreview('Sign-out could not be confirmed. Scan a new preview code.');
                }

                return;
            }
            $this->authError = match ($response->status()) {
                409 => 'The app changed. Check SuperNative and scan a new code.',
                422 => 'The app rejected this request. Check your details and try again.',
                429 => 'Too many requests. Wait a minute before trying again.',
                default => 'Couldn’t confirm this request. Check your account before trying again.',
            };
        } catch (Throwable) {
            $this->authError = 'Couldn’t confirm this request. Check your connection before trying again.';
        } finally {
            $this->authBusy = false;
        }
    }

    private function authView(): array
    {
        $color = $this->snapshot['theme']['light']['primary'] ?? null;
        $color = is_string($color) && preg_match('/^#[a-f0-9]{6}$/iD', $color) ? $color : '#F66A27';
        [$r, $g, $b] = array_map(static function (string $hex): float {
            $v = hexdec($hex) / 255;

            return $v <= 0.04045 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        }, str_split(substr($color, 1), 2));

        return [
            'needsAuth' => $this->needsAuth(), 'authHost' => $this->authHost,
            'authPage' => $this->authMode, 'authTitle' => self::AUTH_PAGES[$this->authMode],
            'authGeneration' => $this->authGeneration, 'confirmingLogout' => $this->logoutTarget !== null,
            'authError' => $this->authError, 'authNotice' => $this->authNotice,
            'deviceAvailable' => $this->deviceKey !== null && $this->authMode === 'login',
            'deviceLocked' => $this->challenge !== null,
            'useBiometrics' => $this->useBiometrics,
            'authColor' => $color,
            'authInk' => 0.2126 * $r + 0.7152 * $g + 0.0722 * $b > 0.179 ? 'text-black' : 'text-white',
        ];
    }
}
