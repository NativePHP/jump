<?php

namespace App\Support;

/** Data-only subset of NativePHP. Raw callbacks and external URLs never cross the boundary. */
final class NativeFrame
{
    private int $count = 0;

    public function valid(mixed $node, int $depth = 1): bool
    {
        if (++$this->count > 200 || $depth > 18 || ! is_array($node) || array_diff(array_keys($node), explode(' ', 'type props layout style children preview local field to project_image')) || ! in_array($node['type'] ?? null, explode(' ', 'column row bottom_sheet icon image gesture_area signature_pad top_bar_action scroll_view pressable lazy_grid bare_text_input toggle refreshable outlined_text_input divider text activity_indicator button select native_root_stack'), true)) {
            return false;
        }
        foreach (['props' => 'tint_color label_color dark_tint_color dark_label_color background_color border_b text_color name alt secure title detents shows_indicators text_transform icon border_style keyboard focus_ref next_focus debounce_ms submit_label font_weight placeholder material_variant back leading_icon pen_color visible stroke_width sync_mode font_size gap border_r options color columns fit stack_depth font_name text clear_token a11y_hint letter_spacing read_only leading_icon_variant subtitle a11y_label variant text_align label border_l size border_t disabled value', 'layout' => 'align_items align_self aspect_ratio flex_direction flex_grow flex_shrink gap height justify_content max_width min_width overflow padding position position_type safe_area width', 'style' => 'bg_color border_color border_radius border_width elevation'] as $key => $allowed) {
            $attrs = $node[$key] ?? [];
            if (! is_array($attrs) || array_diff(array_keys($attrs), explode(' ', $allowed))) {
                return false;
            }
            foreach ($attrs as $name => $value) {
                if ($name === 'options' || (is_array($value) && in_array($name, ['padding', 'position'], true))) {
                    if (! is_array($value) || ! array_is_list($value) || count($value) > ($name === 'options' ? 50 : 4)) {
                        return false;
                    }
                    foreach ($value as $item) {
                        if ($name === 'options' ? (! is_string($item) || strlen($item) > 256) : (! is_numeric($item) || abs((float) $item) > 8192)) {
                            return false;
                        }
                    }
                } elseif (! is_scalar($value) || strlen((string) $value) > 4096 || (is_numeric($value) && $name !== 'text' && abs((float) $value) > 65536)) {
                    return false;
                }
                if (in_array($name, ['focus_ref', 'next_focus', 'debounce_ms', 'submit_label'], true)) {
                    if (! in_array($node['type'], ['bare_text_input', 'outlined_text_input'], true)) {
                        return false;
                    }
                    if ($name === 'debounce_ms' ? (! is_int($value) || $value < 0 || $value > 10000)
                        : (! is_string($value) || ! preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,63}$/D', $value))) {
                        return false;
                    }
                }
                if ($name === 'value' && ! in_array($node['type'], ['select', 'toggle'], true)) {
                    return false;
                }
                if ($name === 'columns' && (! is_int($value) || $value < 1 || $value > 32)) {
                    return false;
                }
            }
        }
        if (array_key_exists('preview', $node)) {
            $valid = match ($node['preview']) {
                'zoom' => $node['type'] === 'gesture_area',
                'signature' => $node['type'] === 'signature_pad',
                'refresh' => $node['type'] === 'refreshable',
                'select-item' => $node['type'] === 'pressable',
                'connect', 'save', 'purchase', 'restore', 'camera', 'share', 'export', 'remove', 'checkout',
                'sync', 'dashboard', 'privacy', 'terms', 'delete-account' => in_array($node['type'], ['button', 'pressable'], true),
                default => false,
            };
            if (! $valid || isset($node['local']) || isset($node['field']) || (isset($node['to']) && $node['preview'] !== 'select-item')) {
                return false;
            }
        }
        if (array_key_exists('local', $node) && (isset($node['field']) || isset($node['to']) || ! match ($node['local']) {
            'change' => in_array($node['type'], ['toggle', 'select', 'bare_text_input', 'outlined_text_input'], true) && empty($node['props']['secure']),
            'clear','reveal' => $node['type'] === 'button',
            default => false,
        })) {
            return false;
        }
        if (isset($node['field']) && (! is_int($node['field']) || $node['field'] < 0 || $node['field'] > 99 || ! in_array($node['type'], ['outlined_text_input', 'bare_text_input'], true))) {
            return false;
        }
        if (isset($node['to']) && ! is_string($node['to'])) {
            return false;
        }
        if (isset($node['project_image']) && (! is_string($node['project_image']) || $node['type'] !== 'image')) {
            return false;
        }
        $children = $node['children'] ?? [];
        if (! is_array($children) || ! array_is_list($children)) {
            return false;
        }
        foreach ($children as $child) {
            if (! $this->valid($child, $depth + 1)) {
                return false;
            }
        }

        return true;
    }
}
