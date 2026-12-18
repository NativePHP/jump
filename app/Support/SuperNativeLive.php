<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Str;
use InvalidArgumentException;

/** A screen and its permitted actions arrive together, never as executable handlers. */
final readonly class SuperNativeLive
{
    private const TYPES = ['text', 'multiline', 'email', 'phone', 'number', 'decimal', 'url', 'date', 'select', 'toggle', 'emoji'];

    private const KEYBOARDS = ['text', 'number', 'email', 'phone', 'url', 'decimal'];

    private const SENSITIVE = '/pass[\s_-]?(?:word|wd|phrase|code)|secret|(?:api|private)[\s_-]?key|token|credential|bearer|authorization|\b(?:auth|pin|otp|mfa)\b/i';

    private function __construct(
        public array $screen,
        public string $account,
        public array $actions,
        public ?string $portraitPath,
    ) {}

    public function __destruct()
    {
        if ($this->portraitPath !== null) {
            @unlink($this->portraitPath);
        }
    }

    /** This directory is supplied by the NativePHP shell on iOS and Android. */
    public static function tempDirectory(): string
    {
        $root = getenv('NATIVEPHP_TEMPDIR');
        if (! is_string($root) || ! str_starts_with($root, '/') || ! ($directory = realpath($root)) || ! is_dir($directory)) {
            throw new InvalidArgumentException('No private photo directory.');
        }

        return $directory;
    }

    /** Native image elements resolve absolute device paths. Never accept one from the API. */
    private static function portrait(mixed $encoded): ?string
    {
        if ($encoded === null) {
            return null;
        }
        if (! is_string($encoded) || strlen($encoded) > 273068 || ! ($jpeg = base64_decode($encoded, true))
            || strlen($jpeg) > 204800 || ! str_starts_with($jpeg, "\xff\xd8\xff") || ! str_ends_with($jpeg, "\xff\xd9")) {
            throw new InvalidArgumentException('Invalid profile image.');
        }
        $size = @getimagesizefromstring($jpeg);
        if (! $size || $size[2] !== IMAGETYPE_JPEG || min($size[0], $size[1]) < 1 || max($size[0], $size[1]) > 2048) {
            throw new InvalidArgumentException('Invalid profile image.');
        }
        $directory = self::tempDirectory();
        $path = @tempnam($directory, 'jump-profile-');
        if ($path === false || dirname($path) !== $directory || @file_put_contents($path, $jpeg) !== strlen($jpeg)) {
            if ($path !== false) {
                @unlink($path);
            }
            throw new InvalidArgumentException('Cannot display this profile image.');
        }

        return $path;
    }

    public static function fromResponse(array $snapshot, string $path, array $payload): self
    {
        $screen = $payload['screen'] ?? null;
        $account = $payload['account'] ?? null;
        $actions = $payload['actions'] ?? null;
        if (($snapshot['live'] ?? null) !== true || ($screen['path'] ?? null) !== $path
            || ! self::label($screen['name'] ?? null, 256) || ! self::label($account, 255)
            || ! is_array($actions) || ! array_is_list($actions) || count($actions) > 20) {
            throw new InvalidArgumentException('Invalid live preview.');
        }
        $allowed = [];
        foreach ($actions as $action) {
            $id = $action['id'] ?? null;
            $fields = $action['fields'] ?? null;
            if (! is_int($id) || $id < 1 || isset($allowed[$id])
                || ! is_string($action['key'] ?? null) || ! preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $action['key'])
                || ! is_string($action['revision'] ?? null) || ! preg_match('/^[a-f0-9]{64}$/D', $action['revision'])
                || ! self::label($action['label'] ?? null, 80)
                || ! in_array($action['method'] ?? null, ['POST', 'PATCH', 'PUT', 'DELETE', 'PHOTO', 'LOGOUT'], true)
                || (in_array($action['method'], ['PHOTO', 'LOGOUT'], true) && $fields !== [])
                || ! is_array($fields) || ! array_is_list($fields) || count($fields) > 30) {
                throw new InvalidArgumentException('Invalid live action.');
            }
            $names = [];
            foreach ($fields as $field) {
                $name = $field['name'] ?? null;
                $options = $field['options'] ?? null;
                if (! is_string($name) || ! preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,39}$/D', $name) || isset($names[$name])
                    || ! self::label($field['label'] ?? null, 80)
                    || preg_match(self::SENSITIVE, $name.' '.$field['label'])
                    || ! in_array($field['type'] ?? null, self::TYPES, true) || ! is_bool($field['required'] ?? null)
                    || (isset($field['keyboard']) && (! in_array($field['keyboard'], self::KEYBOARDS, true)
                        || ($field['type'] !== 'multiline' && ! in_array($field['type'], self::KEYBOARDS, true))))
                    || ! is_array($options) || ! array_is_list($options) || count($options) > 30
                    || ($field['type'] === 'select' && ! $options)) {
                    throw new InvalidArgumentException('Invalid live field.');
                }
                foreach ($options as $option) {
                    if (! self::label($option, 60)) {
                        throw new InvalidArgumentException('Invalid live option.');
                    }
                }
                $names[$name] = true;
            }
            $allowed[$id] = $action;
        }
        $frame = new self($screen, $account, $allowed, self::portrait($payload['portrait'] ?? null));
        SuperNativeRenderer::validateLive($snapshot, $frame);

        return $frame;
    }

    private static function label(mixed $value, int $length): bool
    {
        return is_string($value) && trim($value) !== '' && mb_strlen($value) <= $length
            && ! preg_match('/[\x00-\x1f\x7f\x{202a}-\x{202e}\x{2066}-\x{2069}]/u', $value);
    }

    /** Only reviewed, declared fields may leave the device. */
    public function review(int $id, array $inputs): array
    {
        $values = [];
        foreach ($this->actions[$id]['fields'] as $index => $field) {
            $value = trim($inputs[$index] ?? ($field['type'] === 'toggle' && $field['required'] ? '0' : ''));
            if ($value === '' && ! $field['required']) {
                continue;
            }
            $valid = match ($field['type']) {
                'toggle' => in_array($value, ['0', '1'], true),
                'select' => in_array($value, $field['options'], true),
                'number' => filter_var($value, FILTER_VALIDATE_INT) !== false,
                'decimal' => filter_var($value, FILTER_VALIDATE_FLOAT) !== false && is_finite((float) $value),
                'email' => filter_var($value, FILTER_VALIDATE_EMAIL),
                'url' => preg_match('~^https?://~i', $value) && filter_var($value, FILTER_VALIDATE_URL),
                'date' => preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $date)
                    && checkdate((int) $date[2], (int) $date[3], (int) $date[1]),
                default => true,
            };
            if (str_starts_with($field['name'], 'path_') && ! preg_match('/^[1-9][0-9]{0,18}$/D', $value)
                && ! Str::isUuid($value) && ! Str::isUlid($value)) {
                throw new InvalidArgumentException('Enter a valid record ID for '.$field['label'].'.');
            }
            if (! $valid || $value === '' || mb_strlen($value) > 2000 || ! mb_check_encoding($value, 'UTF-8')
                || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $value)) {
                throw new InvalidArgumentException('Check the value for '.$field['label'].'.');
            }
            $values[$field['name']] = $value;
        }
        if (strlen(json_encode($values, JSON_THROW_ON_ERROR)) > 32768) {
            throw new InvalidArgumentException('Shorten your entries before sending.');
        }

        return $values;
    }
}
