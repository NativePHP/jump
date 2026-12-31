<?php

declare(strict_types=1);

namespace App\NativeComponents\Concerns;

use App\Support\SuperNativeLive;
use Illuminate\Support\Str;
use Native\Mobile\Attributes\On;
use Native\Mobile\Events\Camera\PermissionDenied;
use Native\Mobile\Events\Camera\PhotoCancelled;
use Native\Mobile\Events\Camera\PhotoTaken;
use Native\Mobile\Events\Gallery\MediaSelected;
use Native\Mobile\Facades\Camera;
use Throwable;

/** Only a local picker and an explicit second tap can send a profile photo. */
trait HandlesSuperNativePhoto
{
    private const PHOTO_LIMIT = 10 * 1024 * 1024;

    private ?string $photoPath = null;

    /** @var array{id:string,source:string,started:int,target:string}|null */
    private ?array $photoPicker = null;

    /** @var array{hash:string,extension:string,mime:string,target:string}|null */
    private ?array $photoReview = null;

    private function photoBusy(): bool
    {
        return $this->photoPicker !== null;
    }

    private function resetPhoto(): void
    {
        if ($this->photoPath !== null) {
            @unlink($this->photoPath);
        }
        $this->photoPath = $this->photoPicker = $this->photoReview = null;
    }

    public function previewLocalPhoto(): void
    {
        if (! $this->snapshot || ($this->snapshot['live'] ?? false) || ! $this->token || $this->expires <= time()
            || $this->updating || $this->liveOpen || $this->readError || $this->commentTarget || $this->needsAuth()) {
            return;
        }
        $this->resetPhoto();
        $this->liveOpen = true;
    }

    private function photoTarget(): ?string
    {
        if ($this->liveOpen && ! $this->editing && $this->snapshot && ! ($this->snapshot['live'] ?? false)
            && $this->token && $this->expires > time()) {
            return hash('sha256', 'local:'.$this->token.':'.$this->current);
        }
        if (! $this->liveOpen || $this->writeBlocked || ($this->editing['action']['method'] ?? null) !== 'PHOTO'
            || ! $this->liveSession() || ! $this->sameTarget()) {
            return null;
        }

        return hash('sha256', json_encode([$this->token, $this->editing], JSON_THROW_ON_ERROR));
    }

    public function chooseProfilePhoto(string $source): void
    {
        if (! in_array($source, ['camera', 'library'], true) || $this->photoBusy() || ! ($target = $this->photoTarget())) {
            return;
        }
        $this->resetPhoto();
        $this->writeError = null;
        try {
            $method = $source === 'camera' ? 'Camera.GetPhoto' : 'Camera.PickMedia';
            if (! function_exists('nativephp_can') || ! nativephp_can($method)) {
                $this->writeError = 'This version of Jump cannot open that picker.';

                return;
            }

            $id = 'sn-photo-'.Str::uuid();
            $this->photoPicker = ['id' => $id, 'source' => $source, 'started' => time(), 'target' => $target];
            // iOS returns an empty dictionary and reports the outcome by event.
            $picker = $source === 'camera' ? Camera::getPhoto() : Camera::pickImages('image', false, 1);
            $picker->id($id)->start();
        } catch (Throwable) {
            $this->resetPhoto();
            $this->writeError = 'Couldn’t open the photo picker. Try again.';
        }
    }

    #[On(PhotoTaken::class)]
    public function profilePhotoTaken(mixed $id = null, mixed $path = null): void
    {
        $this->finishPhoto('camera', $id, $path);
    }

    #[On(PhotoCancelled::class)]
    public function profilePhotoCancelled(mixed $id = null): void
    {
        $this->finishPhoto('camera', $id, null);
    }

    #[On(PermissionDenied::class)]
    public function profilePhotoDenied(mixed $id = null): void
    {
        $this->finishPhoto('camera', $id, null, 'Allow camera access in Settings or choose from your library.');
    }

    #[On(MediaSelected::class)]
    public function profilePhotoPicked(mixed $id = null, mixed $success = false, mixed $files = [], mixed $cancelled = false): void
    {
        $path = $success === true && ! $cancelled && is_array($files) && count($files) === 1 ? ($files[0]['path'] ?? null) : null;
        $this->finishPhoto('library', $id, $path, $cancelled ? null : 'Couldn’t read this photo. Choose another image.');
    }

    private function finishPhoto(string $source, mixed $id, mixed $path, ?string $message = null): void
    {
        $picker = $this->photoPicker;
        if (! $picker || $picker['id'] !== $id || $picker['source'] !== $source) {
            return;
        }
        $this->photoPicker = null;
        if ($picker['target'] !== $this->photoTarget()) {
            return;
        }
        if ($path === null) {
            $this->writeError = $message;

            return;
        }

        $this->writeError = 'Choose a JPEG, PNG or WebP image up to 10 MB.';
        try {
            // Both camera plugins return new copies in the app's temporary
            // folder. Never read or remove a file named by a remote screen.
            $root = SuperNativeLive::tempDirectory();
            $directory = $root.($source === 'camera' ? '' : '/Gallery');
            $pattern = $source === 'camera'
                ? '/^captured_(?:photo_)?(\d{13})\.jpg$/D'
                : '/^gallery_selected_(\d{13})(?:_0\.[a-zA-Z0-9]{1,8})?$/D';
            if (! is_string($path) || ! str_starts_with($path, '/') || str_contains($path, "\0")
                || ! preg_match($pattern, basename($path), $matches)
                || (int) $matches[1] < ($picker['started'] - 1) * 1000 || (int) $matches[1] > (time() + 1) * 1000
                || is_link($path) || realpath($path) !== $directory.'/'.basename($path) || ! is_file($path)) {
                return;
            }
            // Rename only the picker's disposable copy to a random private
            // name. It is discarded on cancel, refresh, logout, or submission.
            $review = @tempnam($root, 'jump-review-');
            if (! $review || dirname($review) !== $root || ! @rename($path, $review)) {
                if ($review) {
                    @unlink($review);
                }

                return;
            }
            $this->photoPath = $review;
            @chmod($review, 0600);
            $bytes = @file_get_contents($review, false, null, 0, self::PHOTO_LIMIT + 1);
            $size = $bytes && strlen($bytes) <= self::PHOTO_LIMIT ? @getimagesizefromstring($bytes) : false;
            if (! $size || min($size[0], $size[1]) < 1 || $size[0] * $size[1] > 50000000) {
                return;
            }
            $extension = match ($size[2]) {
                IMAGETYPE_JPEG => 'jpg',
                IMAGETYPE_PNG => 'png',
                IMAGETYPE_WEBP => 'webp',
                default => null,
            };
            if ($extension) {
                $this->photoReview = ['hash' => hash('sha256', $bytes), 'extension' => $extension, 'mime' => $size['mime'], 'target' => $picker['target']];
                $this->writeError = null;
            }
        } catch (Throwable) {
            $this->writeError = 'Couldn’t read this photo. Choose another image.';
        } finally {
            if (! $this->photoReview) {
                $this->resetPhoto();
            }
        }
    }

    public function uploadProfilePhoto(): void
    {
        $review = $this->photoReview;
        if (! ($this->snapshot['live'] ?? false) || ! $review || ! $this->photoPath || $review['target'] !== $this->photoTarget()) {
            return;
        }

        $bytes = ! is_link($this->photoPath) ? @file_get_contents($this->photoPath, false, null, 0, self::PHOTO_LIMIT + 1) : false;
        $this->resetPhoto();
        if (! $bytes || ! hash_equals($review['hash'], hash('sha256', $bytes))) {
            $this->writeError = 'The photo changed. Choose it again before uploading.';

            return;
        }

        $this->writeBlocked = true;
        $this->writeError = 'Couldn’t confirm the upload. Close and refresh before choosing another photo.';
        try {
            $response = $this->request($this->token)
                ->withHeaders(['X-Jump-Photo-Messages' => '1'])
                ->attach('photo', $bytes, 'profile.'.$review['extension'], ['Content-Type' => $review['mime']])
                ->post(self::BASE.'/photo', [
                    'screen' => $this->editing['path'],
                    'action_id' => (string) $this->editing['action']['id'],
                    'revision' => $this->editing['action']['revision'],
                    'request_id' => (string) Str::uuid(),
                ]);
            if ($response->ok() && $response->json('saved') === true) {
                $this->closeLive();
                $this->showSaved();
                $this->loadLive();
            } elseif (in_array($response->status(), [401, 404, 410], true)) {
                $this->endPreview();
            } elseif ($response->status() === 403 && $this->authHost !== null) {
                $this->reloadAccount(true);
            } elseif (in_array($response->status(), [403, 409], true)) {
                $this->closeLive();
                $this->frame = null;
                $this->readError = 'This profile is unavailable. Refresh to check the account.';
            } elseif ($response->status() === 422) {
                $this->writeError = 'The app rejected the image. Close and choose another photo.';
            }
        } catch (Throwable) {
            // A timeout can happen after the server saved it. Never resubmit.
        }
    }
}
