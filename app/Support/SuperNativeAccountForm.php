<?php

declare(strict_types=1);

namespace App\Support;

/** Only local credential handlers may receive input from a signed-out preview. */
final class SuperNativeAccountForm
{
    private array $fields = [];

    private int $submits = 0;

    private array $links = [];

    private function __construct(private string $path, private string $mode, private int $generation, private RequestButtons $buttons) {}

    public static function resolve(array $data, string $mode, int $generation, RequestButtons $buttons): ?self
    {
        $auth = $data['auth'] ?? [];
        $path = $auth[$mode] ?? null;
        if (! $path || ($auth['signed_in'] ?? null) !== false || ($data['live'] ?? null) !== true) {
            return null;
        }
        $screen = array_find($data['screens'], fn ($s) => $s['path'] === $path);
        if (($screen['auth_form'] ?? null) !== true || ! empty($screen['tabs']) || isset($screen['sheet'])) {
            return null;
        }
        $form = new self($path, $mode, $generation, $buttons);
        foreach (['login', 'register', 'forgot'] as $target) {
            if (isset($auth[$target]) && $target !== $mode) {
                $form->links[$auth[$target]] = $target;
            }
        }
        $expected = match ($mode) {
            'login' => ['email', 'password'],
            'register' => ['name', 'email', 'password'],
            'forgot' => ['email'],
        };
        if (! $form->scan($screen['nodes']) || $form->submits !== 1 || count($form->fields) !== count($expected)
            || array_diff($expected, $form->fields)) {
            return null;
        }

        return $form;
    }

    private function scan(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if (array_intersect(['top_bar', 'pluginIndex', 'preview', 'project_media', 'row_actions', 'tap_menu', 'pager'], array_keys($node))) {
                return false;
            }
            if (($node['type'] ?? '') === 'pressable' && ($node['to'] ?? '') === $this->path) {
                $this->submits++;
            }
            if ($control = $node['control'] ?? null) {
                if ($control['kind'] !== 'input' || $node['type'] !== 'text' || ! empty($control['multiline']) || isset($this->fields[$control['id']])) {
                    return false;
                }
                $field = match (true) {
                    ($control['secure'] ?? false) === true => 'password',
                    $control['group'] === substr(hash('sha256', 'form.email'), 0, 16) => 'email',
                    $control['group'] === substr(hash('sha256', 'form.name'), 0, 16) => 'name',
                    default => null,
                };
                if (! $field) {
                    return false;
                }
                $this->fields[$control['id']] = $field;
            }
            if (! $this->scan($node['children'] ?? [])) {
                return false;
            }
        }

        return true;
    }

    public function input(int $id): array
    {
        $field = $this->fields[$id];

        return [
            'ref' => 'app-'.$field, 'native-key' => "auth-{$this->generation}-$field",
            '_change' => "enterAuth({$this->generation}, '$field')",
            'secure' => $field === 'password', 'keyboard' => $field === 'name' ? 'text' : $field,
            'max-length' => 255,
        ];
    }

    public function press(string $target): ?string
    {
        if ($target === $this->path) {
            return $this->buttons->bind('submitAuth', $this->generation);
        }
        $mode = $target === 'back' && $this->mode !== 'login' ? 'login' : ($this->links[$target] ?? null);

        return $mode ? "authPage('$mode')" : null;
    }
}
