<?php

declare(strict_types=1);

namespace App\NativeComponents\Concerns;

use Illuminate\Support\Str;
use Native\Mobile\Attributes\On;
use Native\Mobile\Events\Biometric\Completed;
use Native\Mobile\Facades\Biometrics;
use Native\Mobile\Facades\Dialog;
use Native\Mobile\Facades\SecureStorage;
use Throwable;

/** The phone holds only an opaque handle. A new Live grant is always required. */
trait RemembersLiveAccount
{
    private ?string $deviceKey = null;

    private bool $useBiometrics = false;

    private bool $checkedDevice = false;

    private ?string $challenge = null;

    private ?string $pendingHandle = null;

    private int $challengeDeadline = 0;

    private function deviceScope(array $auth): ?string
    {
        $scope = $auth['device_scope'] ?? null;

        return is_string($scope) && preg_match('/^[a-f0-9]{64}$/D', $scope)
            ? 'jump.live.'.hash('sha256', $auth['host'].'|'.$scope) : null;
    }

    public function chooseBiometrics(bool $value): void
    {
        if ($this->deviceKey && $this->authMode === 'login' && $this->needsAuth() && $this->canAuthenticate()) {
            $this->useBiometrics = $value;
        }
    }

    private function forgetDevice(): void
    {
        if ($this->deviceKey) {
            rescue(fn () => SecureStorage::delete($this->deviceKey), false, report: false);
        }
    }

    private function checkDevice(): void
    {
        if ($this->checkedDevice || ! $this->deviceKey || $this->authBusy || $this->authMode !== 'login') {
            return;
        }
        $this->checkedDevice = true;
        $raw = rescue(fn () => SecureStorage::get($this->deviceKey), null, report: false);
        $saved = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_bool($saved['lock'] ?? null) || ! is_string($saved['handle'] ?? null)
            || ! preg_match('/^[a-f0-9]{64}$/D', $saved['handle'])) {
            return;
        }
        if ($saved['lock']) {
            $this->promptDevice();

            return;
        }
        $this->resumeDevice($saved['handle']);
    }

    private function rememberDevice(string $handle, bool $lock): void
    {
        if ($this->deviceKey && ! rescue(fn () => SecureStorage::set($this->deviceKey, json_encode(['handle' => $handle, 'lock' => $lock], JSON_THROW_ON_ERROR)), false, report: false)) {
            Dialog::toast('Could not save this sign-in. Sign in again next time.');
        }
    }

    private function promptDevice(?string $enrolling = null): void
    {
        $this->pendingHandle = $enrolling;
        $this->challenge = bin2hex(random_bytes(16));
        $this->challengeDeadline = time() + 60;
        if (! rescue(fn () => Biometrics::prompt()->id($this->challenge)->prompt(), false, report: false)) {
            $this->deviceVerified(false, $this->challenge);
        }
    }

    #[On(Completed::class)]
    public function deviceVerified(bool $success, ?string $id = null): void
    {
        if (! $this->challenge || $id !== $this->challenge) {
            return;
        }
        $enrolling = $this->pendingHandle;
        $this->challenge = $this->pendingHandle = null;
        if (! $this->token || ! $this->deviceKey || $this->expires <= time()) {
            $this->endPreview();

            return;
        }
        if (! $success || time() >= $this->challengeDeadline) {
            if ($enrolling) {
                $this->useBiometrics = false;
                $this->authNotice = 'Biometrics were not enabled. Sign in again to continue.';
            } else {
                $this->authNotice = 'Sign in with your password to continue.';
            }

            return;
        }
        if ($enrolling) {
            $this->resumeDevice($enrolling, true);

            return;
        }
        $raw = rescue(fn () => SecureStorage::get($this->deviceKey), null, report: false);
        $saved = is_string($raw) ? json_decode($raw, true) : null;
        if (($saved['lock'] ?? null) === true && is_string($saved['handle'] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $saved['handle'])) {
            $this->resumeDevice($saved['handle']);
        }
    }

    private function resumeDevice(#[\SensitiveParameter] string $handle, bool $enrolling = false): void
    {
        $this->authBusy = true;
        try {
            $response = self::request($this->token)->post(self::BASE.'/auth', [
                'mode' => 'resume', 'request_id' => (string) Str::uuid(), 'handle' => $handle,
            ]);
            if ($response->ok() && $response->json('signed_in') === true) {
                if ($enrolling) {
                    $this->rememberDevice($handle, true);
                }
                $this->reloadAccount();

                return;
            }
            if (in_array($response->status(), [401, 404, 410], true)) {
                $this->endPreview();

                return;
            }
            if ($response->status() === 422) {
                $this->forgetDevice();
                $this->authNotice = 'Your session expired. Sign in again.';

                return;
            }
        } catch (Throwable) {
            // A temporary failure must not discard the saved session.
        } finally {
            $this->authBusy = false;
        }
        $this->authNotice = 'Could not check your session. Reopen Live to retry or sign in again.';
    }

    private function resetDevice(): void
    {
        $this->deviceKey = $this->pendingHandle = $this->challenge = null;
        $this->checkedDevice = $this->useBiometrics = false;
    }
}
