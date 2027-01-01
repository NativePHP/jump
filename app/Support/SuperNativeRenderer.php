<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Native\Mobile\Edge\NativeElementCollector as Collector;
use Native\Mobile\Edge\SharedValue;
use Native\Mobile\Edge\TailwindParser;
use Native\Mobile\Facades\Device;
use Native\Mobile\Facades\System;

/**
 * SuperNative sends display data. Only this local code chooses native elements,
 * their attributes and the component methods a tap may invoke.
 */
final class SuperNativeRenderer
{
    private const CONTAINERS = ['column', 'row', 'scroll_view', 'pressable'];

    private const LEAVES = ['text', 'image', 'icon', 'spacer'];

    private const IMAGE = '~^https://(?:images\.unsplash\.com|plus\.unsplash\.com|images\.pexels\.com|i\.pravatar\.cc|randomuser\.me|picsum\.photos)/[a-zA-Z0-9_/.,%=+?&-]+$~D';

    // Only the public file ID and content revision cross the preview boundary.
    private const PROJECT_FILE = '[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}/[a-f0-9]{16}';

    // Match the named clock formats in generated apps. Never accept raw PHP date patterns.
    private const CLOCK_FORMATS = [
        'date' => 'l, F j', 'date:long' => 'l, F j', 'date:full' => 'l, F j, Y', 'date:medium' => 'M j, Y',
        'date:short' => 'M j', 'date:numeric' => 'd/m/Y', 'date:us' => 'm/d/Y', 'date:iso' => 'Y-m-d',
        'date:weekday' => 'l', 'date:wkd' => 'D', 'date:month' => 'F Y', 'date:day' => 'j',
        'time' => 'g:i A', 'time:24' => 'H:i', 'datetime' => 'M j, g:i A',
    ];

    private SuperNativeControls $controls;

    private SuperNativeGestures $gestures;

    private string $search = '';

    private int $drawings = 0;

    private ?Carbon $clock = null;

    private array $screens = [];

    private array $colors = [];

    private array $destinations = [];

    private bool $hasSamples = false;

    private ?string $tabFont;

    /** @var array<string, true> */
    private array $fonts = [];

    private ?SuperNativeAccountForm $accountForm = null;

    private ?string $portraitPath = null;

    private bool $sample;

    private array $pressFeedback;

    private function __construct(array $data, ?SuperNativeLive $frame = null)
    {
        // Only bounded numeric values reach native gestures.
        $amount = static fn (string $key, int $min, int $max, int $fallback): int => is_int($data[$key] ?? null) && $data[$key] >= $min && $data[$key] <= $max ? $data[$key] : $fallback;
        $this->pressFeedback = match ($data['pressFeedback'] ?? null) {
            'Custom' => [
                'press-scale' => $amount('pressSize', 80, 115, 96) / 100,
                'press-opacity' => $amount('pressAlpha', 30, 100, 100) / 100,
                'press-translate-y' => $amount('pressOffset', -12, 12, 0),
            ],
            'Pop' => ['press-scale' => 1.05],
            'Sink' => ['press-scale' => 0.97, 'press-opacity' => 0.85, 'press-translate-y' => 3],
            'Scale' => ['press-scale' => 0.96],
            'Fade' => ['press-opacity' => 0.65],
            'Lift' => ['press-translate-y' => -2],
            default => [],
        };
        $this->sample = ! ($data['live'] ?? false);
        $screens = $data['screens'] ?? null;
        if (($data['version'] ?? null) !== 1 || (array_key_exists('live', $data) && ! is_bool($data['live']))
            || ! is_array($screens) || ! array_is_list($screens)) {
            throw new InvalidArgumentException('Unsupported preview.');
        }
        self::text($data['name'] ?? '', 100);
        $this->tabFont = $this->font($data['tab_font'] ?? null);
        foreach ($screens as $screen) {
            $path = $screen['path'] ?? null;
            if (! is_string($path) || ! preg_match('~^/s[0-9]{1,20}$~D', $path) || isset($this->screens[$path])) {
                throw new InvalidArgumentException('Invalid preview path.');
            }
            self::text($screen['name'] ?? '', 256);
            $this->screens[$path] = $screen;
        }
        if (! is_string($data['home'] ?? null) || ! isset($this->screens[$data['home']])) {
            throw new InvalidArgumentException('Missing preview home.');
        }
        if ($frame) {
            if (($data['live'] ?? false) !== true || ! isset($this->screens[$frame->screen['path']])) {
                throw new InvalidArgumentException('Unexpected live preview.');
            }
            $this->portraitPath = $frame->portraitPath;
            foreach ($frame->actions as $id => $action) {
                $this->destinations['action:'.$id] = true;
            }
        }
        foreach (['light', 'dark'] as $mode) {
            $palette = $data['theme'][$mode] ?? [];
            if (! is_array($palette) || count($palette) > 64) {
                throw new InvalidArgumentException('Invalid preview palette.');
            }
            foreach ($palette as $name => $hex) {
                if (is_string($name) && preg_match('/^[a-z-]{1,64}$/D', $name) && is_string($hex) && preg_match('/^#[a-fA-F0-9]{6}$/D', $hex)) {
                    $this->colors[$mode][$name] = $hex;
                }
            }
        }
    }

    /** Check every screen before replacing the current preview. */
    public static function validate(array $data): array
    {
        $renderer = new self($data);
        foreach ($renderer->screens as $screen) {
            $renderer->destinations = [];
            $renderer->checkScreen($screen);
            if (! ($data['live'] ?? false)) {
                $renderer->sampleScreen($screen, new SuperNativeSamples);
            }
        }

        return $renderer->colors;
    }

    private function sampleScreen(array $screen, SuperNativeSamples $samples): array
    {
        if ($this->hasSamples) {
            $screen = $samples->expand($screen);
            $this->destinations = $samples->destinations();
            $this->checkScreen($screen);
        }

        return $screen;
    }

    public static function validateLive(array $data, SuperNativeLive $frame): void
    {
        (new self($data, $frame))->checkScreen($frame->screen);
    }

    /**
     * V4 extends the outer screen's paint under the status area. The root is
     * Jump's, so copy just the full-size viewport's paint, never the layout,
     * header buttons, composer or a child card. System bars own their insets.
     */
    public static function shell(?array $data, string $path, ?SuperNativeLive $frame = null): array
    {
        if (! $data) {
            return ['class' => 'w-full h-full bg-theme-background safe-area', 'ref' => ''];
        }

        $renderer = new self($data, $frame);
        $screen = $frame?->screen ?? $renderer->screens[$path] ?? [];
        $top = isset($screen['nodes'][0]['top_bar']);
        $chrome = ($top && ! self::pinnedSearch($screen['nodes'][0]['top_bar'])) || self::usesNativeTabs($data, $screen['tabs'] ?? []);
        $viewport = $screen['nodes'][$top ? 1 : 0] ?? [];
        $paint = [];
        if (in_array($viewport['type'] ?? null, ['scroll_view', 'column'], true)) {
            $classes = explode(' ', $renderer->classes($viewport['attrs']['class'] ?? ''));
            if (in_array('w-full', $classes, true) && in_array('h-full', $classes, true)) {
                $paint = array_filter($classes, static fn ($class) => preg_match('/^(?:(?:dark|ios|android):)*(?:bg|from|via|to)-/', $class));
            }
        }
        if (! array_any($paint, static fn ($class) => str_starts_with($class, 'bg-'))) {
            array_unshift($paint, $renderer->classes('bg-theme-background'));
        }

        $paint = implode(' ', $paint);
        $ref = '';
        if (System::platform() === 'ios') {
            $header = $renderer->headerColors($screen, $paint);
            if ($header) {
                $ref = 'jump-supernative-header-'.substr($header['light'], 1).'-'.substr($header['dark'], 1);
            }
        }

        return ['class' => 'w-full h-full '.$paint.($chrome ? '' : ' safe-area'), 'ref' => $ref];
    }

    /** Match the renderer's color parser. Only locally resolved hex pairs can mark the shell. */
    private function headerColors(array $screen, string $paint): ?array
    {
        $classes = $screen['header_background'] ?? '';
        if (! is_string($classes) || strlen($classes) > 300
            || ($classes !== '' && ! preg_match('~^(?:(?:(?:ios|dark):)*bg-(?:theme-[a-z-]+|\[#[a-f0-9]{3,8}\]|[a-z]+-\d{2,3}|white|black|transparent)(?:/\d{1,3})?(?: |$))+$~iD', $classes))) {
            return null;
        }
        $viewport = $screen['nodes'][isset($screen['nodes'][0]['top_bar']) ? 1 : 0] ?? [];
        if ($classes === '' && ($viewport['type'] ?? '') === 'column'
            && self::fullLayer($viewport['children'][0] ?? [])) {
            // The wallpaper extends through the status area on its own.
            return null;
        }
        $base = TailwindParser::parse($paint);
        $accent = TailwindParser::parse($this->classes($classes));
        $colors = [];
        foreach (['light', 'dark'] as $mode) {
            $bg = $mode === 'dark' ? ($base['dark']['bg'] ?? $base['bg'] ?? null) : ($base['bg'] ?? null);
            $fg = $mode === 'dark' ? ($accent['dark']['bg'] ?? $accent['bg'] ?? null) : ($accent['bg'] ?? null);
            $fallback = $this->colors[$mode]['background'] ?? $this->colors['light']['background'] ?? null;
            $color = self::over($fg, self::over($bg, $fallback));
            if ($color === null) {
                return null;
            }
            $colors[$mode] = $color;
        }

        return $colors;
    }

    /** NativePHP's parser returns RGB or ARGB. Composite translucent fills over the viewport. */
    private static function over(mixed $color, ?string $base): ?string
    {
        if (! is_string($color) || ! preg_match('/^#(?:[0-9a-f]{2})?[0-9a-f]{6}$/iD', $color)) {
            return $base;
        }
        if (strlen($color) === 7) {
            return $color;
        }
        $alpha = hexdec(substr($color, 1, 2)) / 255;
        if ($alpha >= 1) {
            return '#'.substr($color, 3);
        }
        if (! $base || $alpha <= 0) {
            return $base;
        }
        $rgb = '#';
        foreach ([1, 3, 5] as $channel) {
            $rgb .= sprintf('%02X', round($alpha * hexdec(substr($color, $channel + 2, 2))
                + (1 - $alpha) * hexdec(substr($base, $channel, 2))));
        }

        return $rgb;
    }

    private static function usesNativeTabs(array $data, array $tabs): bool
    {
        $native = match (System::platform()) {
            'ios' => ($data['ios']['tab_bar'] ?? null) === 'glass',
            'android' => ($data['android']['native_tabs'] ?? false) === true,
            default => false,
        };

        return $native && count($tabs) >= 2
            && count(array_unique(array_column($tabs, 'url'))) === count($tabs);
    }

    /** During a live read, only show trusted navigation chrome, never sample content or actions. */
    public static function loading(array $data, string $path, bool $back): void
    {
        $renderer = new self($data);
        $screen = $renderer->screens[$path];
        if (isset($screen['nodes'][0]['top_bar'])) {
            Collector::leaf('top_bar', ['title' => $screen['name'], 'display-mode' => 'inline', 'back' => $back]);
        }
        Collector::open('column', ['native-key' => 'preview-'.substr($path, 1), 'class' => 'w-full flex-1 px-5 pt-4 gap-4', 'ref' => 'live-skeleton', 'a11y-label' => 'Loading screen']);
        foreach (['w-full h-40', 'w-2/3 h-6', 'w-full h-4', 'w-1/2 h-4'] as $index => $size) {
            $pulse = ($data['loadEffect'] ?? '') === 'Still' ? [] : ['opacity' => 0.35, 'animate-loop' => true, 'animate-duration' => 700, 'animate-delay' => $index * 65];
            Collector::open('column', $pulse + ['class' => $renderer->classes($size.' rounded-xl bg-theme-on-surface/10')]);
            Collector::close();
        }
        Collector::close();
        $renderer->tabs($data, $screen, $path);
    }

    /** Only decorate repeated siblings, after validation. Leave authored motion intact. */
    private static function animateRows(array &$nodes, array $data, bool $enter, int &$remaining): void
    {
        foreach ($nodes as &$group) {
            if (! $remaining) {
                return;
            }
            if (empty($group['children']) || isset($group['motion']) || isset($group['gestures'])) {
                continue;
            }
            if (in_array($group['type'], ['column', 'scroll_view'], true)) {
                $rows = array_filter($group['children'], static fn ($item) => in_array($item['type'], ['row', 'pressable', 'column'], true) && ! isset($item['motion']) && ! isset($item['gestures']) && ! isset($item['top_bar']));
                $shape = static fn (array $item): string => $item['type'].':'.implode(',', array_column($item['children'] ?? [], 'type'));
                $counts = array_count_values(array_map($shape, $rows));
                $index = 0;
                foreach ($rows as $key => $row) {
                    if ($counts[$shape($row)] < 2) {
                        continue;
                    }
                    $effect = $data['listEntry'] ?? 'Rise';
                    $group['children'][$key]['motion'] = [
                        'opacity' => $enter ? 0.25 : 1,
                        'translate-y' => $enter && $effect === 'Rise' ? 14 : 0,
                        'scale' => $enter && $effect === 'Zoom' ? 0.88 : 1,
                        'animate-duration' => 260, 'animate-easing' => 'ease-out',
                        'animate-delay' => $index++ * max(0, min(100, (int) ($data['stagger'] ?? 45))),
                    ];
                    if (! --$remaining) {
                        return;
                    }
                }
            }
            self::animateRows($group['children'], $data, $enter, $remaining);
        }
    }

    /** Native stack coordination requires the actual stack at the root of an iOS frame. */
    public static function standaloneStack(?array $data, string $path): bool
    {
        if (! $data || ! empty($data['auth']) || ! empty($data['live']) || System::platform() !== 'ios') {
            return false;
        }
        $screen = (new self($data))->screens[$path] ?? [];

        return ($screen['native_frames']['ios']['type'] ?? null) === 'native_root_stack';
    }

    /** Append to the current Blade render, preserving the shell's callback registry. */
    public static function renderAccount(array $data, string $mode, int $generation, RequestButtons $buttons): bool
    {
        $form = SuperNativeAccountForm::resolve($data, $mode, $generation, $buttons);
        if (! $form) {
            return false;
        }
        $renderer = new self($data);
        $renderer->accountForm = $form;
        $screen = $renderer->screens[$data['auth'][$mode]];
        $renderer->checkScreen($screen);
        $renderer->controls = new SuperNativeControls($screen);
        $renderer->gestures = new SuperNativeGestures;
        $renderer->gestures->begin($renderer->controls->revision, null);
        Collector::open('column', ['class' => $renderer->classes('w-full flex-1 bg-theme-background'), 'native-key' => "account-$mode-$generation"]);
        $renderer->nodes($screen['nodes']);
        Collector::close();

        return true;
    }

    public static function render(array $data, string $path, ?SuperNativeLive $frame = null, bool $canGoBack = true, array $values = [], ?SuperNativeGestures $gestures = null): void
    {
        $renderer = new self($data, $frame);
        if (($data['live'] ?? false) && ($frame?->screen['path'] ?? null) !== $path) {
            throw new InvalidArgumentException('Missing live screen.');
        }
        $screen = $frame?->screen ?? $renderer->screens[$path] ?? throw new InvalidArgumentException('Missing preview screen.');
        $renderer->checkScreen($screen);
        $renderer->menuRow = $values['menuRow'] ?? null;
        $renderer->confirmDelete = $values['confirmDelete'] ?? false;
        $renderer->tick = (int) ($values['previewTick'] ?? 0);
        $renderer->controls = new SuperNativeControls($screen, $values);
        $renderer->gestures = $gestures ?? new SuperNativeGestures;
        if (! $frame && empty($data['live']) && empty($data['auth']) && isset($screen['native_frames'][System::platform()])) {
            Collector::attachElement(ImportedElement::frame($screen['native_frames'][System::platform()], $screen['nodes'], $renderer->controls, $renderer->screens, $path, ImportedTheme::resolve($renderer->colors, $data['nativeTheme'] ?? null), $values['imported'] ?? [], System::platform()));

            return;
        }
        if (! $frame && empty($data['live']) && empty($data['auth']) && isset($data['appearance'])) {
            $renderer->plugins = $values['plugins'] ?? [];
            $renderer->plugins['playing'] ??= ! in_array('play', ImportedPlugins::actions($screen['nodes']), true);
            $screen['nodes'] = ImportedPlugins::decorate($screen['nodes'], $renderer->plugins);
        }
        $revision = $renderer->controls->revision;
        if (isset($screen['nodes'][0]['top_bar']['options']['search-placeholder'])) {
            $renderer->search = $values[$revision]['bar-query'] ?? '';
            if ($renderer->search !== '') {
                // A filtered list has different gesture targets. Reject callbacks from earlier rows.
                $revision = substr(hash('sha256', $revision.$renderer->search), 0, 16);
            }
        }
        if (! $frame && ! ($data['live'] ?? false)) {
            $revision = $renderer->gestures->samples->begin($revision);
            $screen = $renderer->sampleScreen($screen, $renderer->gestures->samples);
        }
        $renderer->gestures->begin($revision, $frame);
        $nodes = $screen['nodes'];
        if (! $frame && empty($data['live']) && empty($data['auth']) && ! empty($data['library']) && isset($values['drafts']['library'])) {
            $nodes = SuperNativeLibrary::expand($nodes, $values['drafts'], $data['library']);
        }
        if (isset($values['entering']) && ($data['listEntry'] ?? '') !== 'Off') {
            $remaining = 10;
            self::animateRows($nodes, $data, $values['entering'], $remaining);
        }
        // Only the first root row can represent system chrome. Replace its
        // v1 fallback in place, outside both the scroll view and content box.
        if (isset($nodes[0]['top_bar'])) {
            $renderer->topBar($nodes[0]['top_bar'], $data, $canGoBack, $screen);
            array_shift($nodes);
        } elseif (isset($nodes[0]) && ! empty($screen['header_background'])
            && System::platform() === 'ios' && ! self::usesNativeTabs($data, $screen['tabs'] ?? [])) {
            $renderer->fitCustomHeader($nodes[0]);
        }

        Collector::open('column', [
            'class' => $renderer->classes('w-full flex-1 bg-theme-background'),
            'native-key' => 'preview-'.substr($path, 1),
        ]);
        if (isset($screen['sheet']) && $canGoBack) {
            $renderer->gestures->scrolling->background($data, $frame, $values);
            SuperNativeScrolling::sheet($screen['sheet'], "go('back')", fn () => $renderer->nodes($nodes, false));
        } else {
            $renderer->nodes($nodes);
        }
        $renderer->gestures->submenus->render();
        if (! $frame && ($notice = $renderer->gestures->samples->notice())) {
            Collector::open('column', ['class' => 'absolute top-3 w-full items-center px-4']);
            Collector::leaf('text', ['class' => 'rounded-xl px-4 py-3 bg-[#181818] text-white text-center text-sm', 'text' => $notice]);
            Collector::close();
        }
        Collector::close();

        $renderer->tabs($data, $screen, $path);
    }

    private function tabs(array $data, array $screen, string $path): void
    {
        // Keep the bar outside the flexible content so short screens still
        // anchor it at the bottom. NativePHP hoists system chrome from here.
        $tabs = $screen['tabs'] ?? [];
        if (count($tabs) < 2) {
            return;
        }
        $path = self::activeTab($screen, $path);
        if (self::usesNativeTabs($data, $tabs)) {
            $this->nativeTabs($tabs, $path);
        } else {
            $this->solidTabs($tabs, $path);
        }
    }

    /**
     * The designer reserves 56pt for a mock 50pt status bar. A custom
     * navigation row can retain it even though Jump already applies the real
     * safe area. Only adjust the first header, never a card or a later row.
     */
    private function fitCustomHeader(array &$viewport): void
    {
        $scroll = &$viewport;
        if ($viewport['type'] === 'column') {
            // Fixed wallpaper layers precede the scrolling foreground.
            $last = array_key_last($viewport['children'] ?? []);
            if ($last === null || ! self::fullLayer($viewport['children'][$last])) {
                return;
            }
            $scroll = &$viewport['children'][$last];
        }
        if ($scroll['type'] !== 'scroll_view' || ($scroll['children'][0]['type'] ?? null) !== 'column'
            || ! isset($scroll['children'][0]['children'][0])) {
            return;
        }
        $header = &$scroll['children'][0]['children'][0];
        if (! in_array($header['type'], ['row', 'column'], true)
            || ! array_any($header['children'] ?? [], static fn ($node) => $node['type'] === 'pressable' && $node['to'] === 'back')) {
            return;
        }
        $spacing = TailwindParser::parse($this->classes($header['attrs']['class'] ?? ''));
        $bottom = $spacing['paddingBottom'] ?? $spacing['padding'] ?? 6;
        if (($spacing['paddingTop'] ?? null) == 56 && is_numeric($bottom) && $bottom >= 0 && $bottom <= 24) {
            $header['attrs']['class'] .= " pt-[{$bottom}]";
        }
    }

    /** Only family/weight tokens reach the native font cache, never URLs or paths. */
    private function font(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (! is_string($value) || strlen($value) > 80
            || ! preg_match('/^snf1_[A-Za-z0-9]+(?:_[A-Za-z0-9]+)*_[1-9]00$/D', $value)) {
            throw new InvalidArgumentException('Invalid preview font.');
        }
        $this->fonts[$value] = true;
        if (count($this->fonts) > 18) {
            throw new InvalidArgumentException('Too many preview font faces.');
        }

        return $value;
    }

    private function checkScreen(array $screen): void
    {
        $this->hasSamples = false;
        SuperNativeMotion::checkTransition($screen['enter'] ?? null);
        SuperNativeMotion::checkTransition($screen['exit'] ?? null);
        SuperNativeMotion::checkTransition($screen['back_transition'] ?? null);
        if (isset($screen['sheet'])) {
            SuperNativeScrolling::checkSheet($screen['sheet']);
        }
        $tabs = $screen['tabs'] ?? [];
        if (! is_array($tabs) || ! array_is_list($tabs) || count($tabs) > 5) {
            throw new InvalidArgumentException('Invalid preview tabs.');
        }
        foreach ($tabs as $tab) {
            if (! is_string($tab['url'] ?? null) || ! isset($this->screens[$tab['url']])) {
                throw new InvalidArgumentException('Unknown preview tab.');
            }
            self::text($tab['label'] ?? '', 80);
            SuperNativeMotion::checkTransition($tab['transition'] ?? null);
        }
        $count = 0;
        $this->checkNodes($screen['nodes'] ?? null, 1, $count);
        $bar = $screen['nodes'][0]['top_bar'] ?? null;
        if ($bar === null) {
            return;
        }
        if ($screen['nodes'][0]['type'] !== 'row' || ! is_array($bar)
            || ! is_bool($bar['back'] ?? null) || ! in_array($bar['display_mode'] ?? null, ['inline', 'large'], true)
            || ! is_array($bar['actions'] ?? null) || ! array_is_list($bar['actions']) || count($bar['actions']) > 3) {
            throw new InvalidArgumentException('Invalid preview top bar.');
        }
        $this->font($bar['font'] ?? null);
        self::text($bar['title'] ?? null, 2000);
        self::text($bar['subtitle'] ?? '', 2000);
        foreach ($bar['actions'] as $action) {
            SuperNativeMotion::checkTransition($action['transition'] ?? null);
            self::text($action['label'] ?? null, 80);
            $this->checkDestination($action['to'] ?? null);
        }
        $options = $bar['options'] ?? [];
        if (! is_array($options)
            || (isset($options['scroll-behavior']) && ! in_array($options['scroll-behavior'], ['collapse', 'pinned', 'enterAlways'], true))
            || (isset($options['project_logo']) && (! is_string($options['project_logo']) || ! preg_match('~^'.self::PROJECT_FILE.'$~D', $options['project_logo'])))) {
            throw new InvalidArgumentException('Invalid title bar options.');
        }
        foreach (['background-color', 'text-color'] as $color) {
            if (isset($options[$color]) && (! is_string($options[$color]) || ! preg_match('/^#[a-f0-9]{6}$/iD', $options[$color]))) {
                throw new InvalidArgumentException('Invalid title bar color.');
            }
        }
        foreach (['elevation' => 24, 'search-debounce-ms' => 2000] as $key => $max) {
            if (isset($options[$key]) && (! is_int($options[$key]) || $options[$key] < 0 || $options[$key] > $max)) {
                throw new InvalidArgumentException('Invalid bar setting.');
            }
        }
        self::text($options['search-placeholder'] ?? '', 120);
        self::checkBarImage($options['logo'] ?? null);
        $this->checkActions($options['actions'] ?? $bar['actions']);
        // Earlier clients receive the flattened, one-level actions above.
        if (array_key_exists('nested_actions', $options)) {
            $this->checkActions($options['nested_actions'], 2);
        }
    }

    private static function checkBarImage(mixed $image): void
    {
        if ($image !== null && (! is_string($image) || strlen($image) > 1024 || ! preg_match(self::IMAGE, $image))) {
            throw new InvalidArgumentException('Invalid title bar image.');
        }
    }

    private function checkActions(mixed $actions, int $levels = 1, bool $menu = false): void
    {
        if (! is_array($actions) || ! array_is_list($actions) || count($actions) > ($menu ? 12 : 8)) {
            throw new InvalidArgumentException('Invalid preview actions.');
        }
        foreach ($actions as $action) {
            $this->hasSamples = $this->hasSamples || isset($action['sample_to']);
            if ($menu && $action === ['divider' => true]) {
                continue;
            }
            self::text($action['label'] ?? null, 80);
            SuperNativeMotion::checkTransition($action['transition'] ?? null);
            self::checkBarImage($action['image'] ?? null);
            if (isset($action['items'])) {
                if ($levels === 0 || isset($action['to']) || empty($action['items'])) {
                    throw new InvalidArgumentException('Invalid preview menu.');
                }
                $this->checkActions($action['items'], $levels - 1, true);
            } elseif (($action['disabled'] ?? null) !== true) {
                $this->checkDestination($action['to'] ?? null);
            }
        }
    }

    private function checkDestination(mixed $to): void
    {
        if (! is_string($to) || ($to !== 'back' && ! isset($this->screens[$to]) && ! isset($this->destinations[$to]))) {
            throw new InvalidArgumentException('Invalid preview destination.');
        }
    }

    private function checkGestures(array $node): void
    {
        $gestures = $node['gestures'];
        $type = $node['type'] ?? null;
        $image = $type === 'image' || isset($node['project_image']);
        if (! is_array($gestures) || ! $gestures || count($gestures) > 5
            || ! in_array($type, ['row', 'column', 'pressable', 'text', 'icon', 'image'], true)
            || isset($node['control']) || isset($node['project_media']) || isset($node['drawing']) || isset($node['top_bar'])) {
            throw new InvalidArgumentException('Invalid preview gestures.');
        }
        foreach ($gestures as $name => $target) {
            if ($name === 'zoom' || ($name === 'double_tap' && $target === 'zoom')) {
                if (! $image || ($name === 'zoom' && $target !== true)) {
                    throw new InvalidArgumentException('Invalid preview zoom.');
                }

                continue;
            }
            if ($name === 'swipe_left' || $name === 'swipe_right') {
                if ($type !== 'column' || $image || ! is_array($node['children'] ?? null)
                    || count($node['children']) !== 1 || ($node['children'][0]['type'] ?? null) !== 'column') {
                    throw new InvalidArgumentException('Invalid preview card.');
                }
            } elseif ($name !== 'double_tap' && $name !== 'long_press') {
                throw new InvalidArgumentException('Invalid preview gesture.');
            }
            $this->checkDestination($target);
        }
    }

    private function checkNodes(mixed $nodes, int $depth, int &$count): void
    {
        if (! is_array($nodes) || ! array_is_list($nodes) || $depth > 40 || ($count += count($nodes)) > 2000) {
            throw new InvalidArgumentException('Invalid preview tree.');
        }
        foreach ($nodes as $node) {
            $this->hasSamples = $this->hasSamples || isset($node['sample_to']) || isset($node['sample_gestures'])
                || isset($node['sample_drag']) || isset($node['sample_row_actions']) || isset($node['sample_tap_menu']);
            $type = $node['type'] ?? '';
            $input = $node['attrs'] ?? [];
            $children = $node['children'] ?? [];
            if (! is_array($node) || ! is_array($input) || count($input) > 12 || ! is_string($input['class'] ?? '') || strlen($input['class'] ?? '') > 900) {
                throw new InvalidArgumentException('Invalid preview attributes.');
            }
            SuperNativeScrolling::checkNode($node);
            SuperNativeMotion::checkTransition($node['transition'] ?? null);
            foreach (['a11y-label' => 160, 'a11y-hint' => 240] as $attribute => $max) {
                if (isset($input[$attribute]) && (! is_string($input[$attribute]) || mb_strlen($input[$attribute]) > $max)) {
                    throw new InvalidArgumentException('Invalid accessibility text.');
                }
            }
            if (isset($node['pager'])) {
                $pager = $node['pager'];
                $pages = $pager['pages'] ?? null;
                if ($type !== 'column' || ! is_array($pages) || ! array_is_list($pages) || count($pages) < 2 || count($pages) > 10
                    || ! is_array($children) || count($children) !== count($pages) || ! is_int($pager['page'] ?? null)
                    || ! isset($pages[$pager['page']]) || ! is_bool($pager['horizontal'] ?? null)) {
                    throw new InvalidArgumentException('Invalid preview pager.');
                }
                foreach ($pages as $target) {
                    $this->checkDestination($target);
                }
            }
            if (isset($node['project_image'])) {
                if ($type !== 'column' || $children !== [] || isset($node['control']) || isset($node['drawing'])
                    || ! is_string($node['project_image']) || ! preg_match('~^'.self::PROJECT_FILE.'$~D', $node['project_image'])) {
                    throw new InvalidArgumentException('Invalid project image.');
                }
            }
            if (isset($node['project_media'])) {
                $media = $node['project_media'];
                if (! in_array($type, ['column', 'row'], true) || isset($node['project_image']) || isset($node['control']) || isset($node['drawing'])
                    || ! is_array($media) || count($media) !== 2 || ! is_int($media['id'] ?? null) || $media['id'] < 1 || $media['id'] > 10000
                    || ! is_string($media['operation'] ?? null)
                    || ! preg_match('~^(?:request-notifications|pause|resume|stop|(?:audio|video)/'.self::PROJECT_FILE.')$~D', $media['operation'])) {
                    throw new InvalidArgumentException('Invalid project playback.');
                }
            }
            if (isset($node['control'])) {
                if (isset($node['to']) || isset($node['top_bar']) || ! in_array($type, ['column', 'row', 'text', 'icon', 'spacer'], true)) {
                    throw new InvalidArgumentException('Invalid control target.');
                }
                SuperNativeControls::check($node['control']);
            }
            if (array_key_exists('row_actions', $node) || array_key_exists('tap_menu', $node)) {
                SuperNativeRowActions::check($node, $this->checkDestination(...));
            }
            if (array_key_exists('motion', $node)) {
                SuperNativeMotion::check($node, $this->checkDestination(...));
            }
            if (array_key_exists('gestures', $node)) {
                $this->checkGestures($node);
            }
            if ($type === 'pressable' || (isset($node['to']) && ($type === 'image' || isset($node['project_image'])))) {
                $this->checkDestination($node['to'] ?? null);
            }
            if (in_array($type, self::CONTAINERS, true)) {
                if ($children !== []) {
                    $this->checkNodes($children, $depth + 1, $count);
                }
            } elseif (! in_array($type, self::LEAVES, true) || $children !== []) {
                throw new InvalidArgumentException('Unsupported preview element.');
            } elseif ($type === 'text') {
                $this->font($input['font'] ?? null);
                self::text($input['text'] ?? '', 2000);
            } elseif ($type === 'image') {
                $src = $input['src'] ?? null;
                if ($src === 'jump:portrait' && $this->portraitPath !== null) {
                    continue;
                }
                if (! is_string($src) || strlen($src) > 1024 || ! preg_match(self::IMAGE, $src)) {
                    throw new InvalidArgumentException('Invalid preview image.');
                }
            }
        }
    }

    private static function text(mixed $value, int $limit): void
    {
        if (! is_string($value) || mb_strlen($value) > $limit) {
            throw new InvalidArgumentException('Invalid preview text.');
        }
    }

    /** Combine only structured clock values. Ordinary text (including API data) stays literal. */
    private function displayText(array $input, string $key): string
    {
        $fallback = $input[$key] ?? '';
        $parts = $input[$key.'_parts'] ?? null;
        if (! is_array($parts) || ! $parts || ! array_is_list($parts) || count($parts) > 128) {
            return $fallback;
        }

        $text = '';
        foreach ($parts as $part) {
            if (is_string($part) && mb_strlen($part) <= 2000) {
                $text .= $part;

                continue;
            }
            if (! is_array($part) || array_keys($part) !== ['clock'] || ! is_string($part['clock'])) {
                return $fallback;
            }
            $format = $part['clock'];
            if (! isset(self::CLOCK_FORMATS[$format]) && ! in_array($format, ['greeting', 'date:smart'], true)) {
                return $fallback;
            }

            // One local instant for the whole frame, including a cached preview on a new poll.
            $now = $this->clock ??= rescue(
                static fn () => Carbon::now(Device::getTimezone() ?: 'UTC'),
                static fn () => Carbon::now('UTC'),
                report: false,
            );
            $text .= match ($format) {
                'greeting' => $now->hour < 12 ? 'Good morning' : ($now->hour < 18 ? 'Good afternoon' : 'Good evening'),
                'date:smart' => 'Today',
                default => $now->format(self::CLOCK_FORMATS[$format]),
            };
        }

        return mb_substr($text, 0, 2000);
    }

    /** Expand theme classes locally so the phone never changes the global Jump theme. */
    private function classes(string $classes): string
    {
        $result = [];
        foreach (preg_split('/\s+/', $classes, -1, PREG_SPLIT_NO_EMPTY) as $class) {
            if (str_starts_with($class, 'safe-area') || ! preg_match('~^[\w.:%/#\[\]-]{1,96}$~D', $class)
                || str_contains($class, '://') || preg_match('/\d{5}|\d[eE]-?\d/', preg_replace('/#[a-fA-F0-9]{3,8}/', '', $class))) {
                continue;
            }
            if (preg_match('~^((?:ios:|dark:)+)bg-theme-([a-z-]+)(/\d{1,3})?$~D', $class, $variant)
                && isset($this->colors['light'][$variant[2]])) {
                $light = $this->colors['light'][$variant[2]];
                $dark = $this->colors['dark'][$variant[2]] ?? $light;
                $opacity = $variant[3] ?? '';
                if (str_contains($variant[1], 'dark:')) {
                    $result[] = "{$variant[1]}bg-[{$dark}]{$opacity}";
                } else {
                    $result[] = "{$variant[1]}bg-[{$light}]{$opacity}";
                    $result[] = "dark:{$variant[1]}bg-[{$dark}]{$opacity}";
                }

                continue;
            }
            if (! preg_match('~^(bg|text|border)-theme-([a-z-]+)(/\d{1,3})?$~D', $class, $match) || ! isset($this->colors['light'][$match[2]])) {
                $result[] = $class;

                continue;
            }
            $light = $this->colors['light'][$match[2]];
            $dark = $this->colors['dark'][$match[2]] ?? $light;
            $opacity = $match[3] ?? '';
            $result[] = "{$match[1]}-[{$light}]{$opacity}";
            if ($dark !== $light) {
                $result[] = "dark:{$match[1]}-[{$dark}]{$opacity}";
            }
        }

        return implode(' ', $result);
    }

    public static function icon(mixed $name): ?string
    {
        return is_string($name) && preg_match('/^[a-zA-Z0-9_.-]{1,80}$/D', $name) ? $name : null;
    }

    /** Only a fixed, edge-to-edge layer of the viewport can be a wallpaper. */
    private static function fullLayer(array $node): bool
    {
        $classes = preg_split('/\s+/', $node['attrs']['class'] ?? '');

        return in_array('absolute', $classes, true) && (
            in_array('inset-0', $classes, true)
            || (! array_diff(['left-0', 'right-0', 'top-0', 'bottom-0'], $classes))
            || ! array_diff(['w-full', 'h-full'], $classes)
        );
    }

    private static function decorative(array $node): bool
    {
        if ($node['type'] === 'image') {
            return $node['attrs']['src'] !== 'jump:portrait';
        }

        return in_array($node['type'], ['column', 'row'], true)
            && array_all($node['children'] ?? [], self::decorative(...));
    }

    // NativePHP collects darkFrom, darkVia and darkTo on the base gradient.
    // Parsing dark: stops together loses all but the last nested gradient.
    private static function gradient(string $classes): ?array
    {
        if (! preg_match_all('/(?:^|\s)dark:((from|via|to)-#[a-fA-F0-9]{6}(?:[a-fA-F0-9]{2})?)(?=\s|$)/', $classes, $matches, PREG_SET_ORDER)) {
            return null;
        }
        $gradient = TailwindParser::parse($classes)['gradient'] ?? [];
        foreach ($matches as [, $class, $stop]) {
            $color = TailwindParser::parse($class)['gradient'][$stop] ?? null;
            if (isset($gradient[$stop]) && $color !== null) {
                $gradient['dark'.ucfirst($stop)] = $color;
            }
        }

        return $gradient;
    }

    private function control(array $node, array $attrs): void
    {
        $c = $node['control'];
        $id = $c['id'];
        $revision = $this->controls->revision;
        $args = "'{$revision}', {$id}";
        $attrs['ref'] = "preview-{$id}";
        $attrs['native-key'] = "control-{$revision}-{$id}";
        if (in_array($c['kind'], ['choice', 'change', 'radio', 'media'], true)) {
            $attrs['_press'] = $c['kind'] === 'media' ? "pressMedia({$args})" : "pressPreview({$args})";
            $children = $node['children'] ?? [];
            if ($node['type'] === 'row') {
                $attrs['class'] .= ' flex-row';
            } elseif ($c['kind'] === 'radio') {
                $on = $this->controls->picked($c);
                $children = [['type' => 'icon', 'attrs' => [
                    'name' => $on ? 'radio_button_checked' : 'radio_button_unchecked',
                    'ios' => $on ? 'largecircle.fill.circle' : 'circle',
                    'class' => 'text-theme-primary',
                ]]];
            } elseif (in_array($node['type'], ['text', 'icon'], true)) {
                unset($node['control']);
                $node['attrs']['class'] = implode(' ', preg_grep('/^(?:\w+:)*(?:text-|font-|tracking-|leading-)/', explode(' ', $attrs['class'])));
                $attrs['class'] .= ' items-center justify-center';
                $children = [$node];
            }
            Collector::open('pressable', $attrs);
            $this->nodes($children, false);
            Collector::close();

            return;
        }

        $attrs['_change'] = "changePreview({$args})";
        $value = $this->controls->value($c);
        $type = $c['kind'];
        if ($type === 'input') {
            $type = 'bare_text_input';
            $input = $node['attrs'] ?? [];
            $attrs['secure'] = $c['secure'] ?? false;
            $filled = ! $attrs['secure'] && ($c['filled'] ?? false);
            $text = $this->displayText($input, 'text');
            $attrs['placeholder'] = $filled ? '' : $text;
            $attrs['class'] = preg_replace('/^opacity-60\s*/', '', $attrs['class']);
            $attrs['max-length'] = $c['limit'];
            $attrs['multiline'] = ! $attrs['secure'] && ($c['multiline'] ?? false);
            if (in_array($c['keyboard'] ?? '', ['email', 'phone', 'number', 'decimal', 'url'], true)) {
                $attrs['keyboard'] = $c['keyboard'];
            }
            if (isset($input['font'])) {
                $attrs['font'] = $this->font($input['font']);
            }
            $value = (string) ($value ?? ($filled ? $text : ''));
        } elseif ($type === 'select') {
            $attrs['options'] = $c['options'];
        } elseif ($type === 'toggle' && $node['type'] === 'row') {
            // Native switches paint their own track and need room for the iOS thumb.
            $attrs['class'] = System::platform() === 'ios' ? 'w-[68] h-[34]' : 'w-[52] h-[32]';
        } elseif ($type === 'slider') {
            // The v1 fallback is just a painted four-point track.
            $attrs['class'] = 'w-full h-11';
            $attrs += ['min' => $c['min'], 'max' => $c['max'], 'step' => $c['step'] ?? 0];
        }

        Collector::leaf($type, $attrs + ['value' => $value]);
    }

    private function matchesSearch(array $node): bool
    {
        if ($node['type'] === 'text' && mb_stripos($this->displayText($node['attrs'] ?? [], 'text'), $this->search) !== false) {
            return true;
        }
        foreach ($node['children'] ?? [] as $child) {
            if ($this->matchesSearch($child)) {
                return true;
            }
        }

        return false;
    }

    /** Destinations and transition names are both validated before rendering. */
    private function link(string $to, ?string $transition): string
    {
        return $transition === null ? "go('{$to}')" : "go('{$to}', '{$transition}')";
    }

    private ?int $menuRow = null;

    private bool $confirmDelete = false;

    private array $plugins = [];

    private int $tick = 0;

    private function nodes(array $nodes, bool $root = true, bool $backdrop = false, ?SharedValue $drag = null, array $rowAttrs = []): void
    {
        foreach ($nodes as $index => $node) {
            if ($this->search !== '' && ($node['search_row'] ?? false) === true && ! $this->matchesSearch($node)) {
                continue;
            }
            $kind = $node['type'];
            if ($kind === 'record_menu') {
                $row = $node['index'];
                $actions = $this->menuRow !== $row ? ['menu' => '•••'] : ($this->confirmDelete
                    ? ['remove' => 'Confirm delete', 'menu' => 'Cancel']
                    : ['repeat' => 'Edit', 'duplicate' => 'Duplicate', 'confirm' => 'Delete', 'menu' => 'Close']);
                Collector::open('column', ['class' => 'items-center']);
                foreach ($actions as $operation => $label) {
                    Collector::open('pressable', ['class' => 'p-3 min-h-11 min-w-11', 'a11y-label' => $label === '•••' ? 'More options' : $label, '_press' => "localPreview('{$this->controls->revision}', '$operation', $row)"]);
                    Collector::leaf('text', ['text' => $label, 'class' => $this->classes('text-theme-primary font-semibold')]);
                    Collector::close();
                }
                Collector::close();

                continue;
            }
            $transition = $node['transition'] ?? null;
            if (isset($node['row_actions']) || isset($node['tap_menu'])) {
                $items = array_merge($node['row_actions'] ?? [], $node['tap_menu'] ?? []);
                // The original Menu element keeps its expanded links after
                // the title for clients that do not understand tap_menu.
                if (($node['navigation_menu'] ?? false) === true && isset($node['tap_menu'], $node['children'][0]) && $kind === 'column') {
                    $node['children'] = [$node['children'][0]];
                }
                unset($node['row_actions'], $node['tap_menu']);
                $this->gestures->rows->render($items, $kind === 'pressable', fn (array $attrs) => $this->nodes([$node], $root, $backdrop, $drag, $attrs), $transition);

                continue;
            }
            $control = $node['control'] ?? null;
            if (($control['kind'] ?? null) === 'choice') {
                $node = $this->controls->choice($node);
            }
            $input = $node['attrs'] ?? [];
            $links = $kind === 'text' && is_array($node['bindings'] ?? null) ? $node['bindings'] : [];
            if ($links) {
                if ($this->controls->bound($links, 'visible') === false) {
                    continue;
                }
                $input = $this->controls->style($input, $links, $this->tick, $this->plugins);
                if (in_array($links['adapter'] ?? null, ['camera-surface', 'video-surface', 'unsupported'], true)) {
                    $input['text'] = match ($links['adapter']) {
                        'camera-surface' => (($this->plugins['rear'] ?? false) ? 'Rear' : 'Front').' camera · simulation only',
                        'video-surface' => 'Video preview · simulation only',
                        default => 'Requires a custom build',
                    };
                    unset($input['text_parts']);
                }
            }
            if ($kind === 'column') {
                foreach ($node['children'] ?? [] as $child) {
                    $position = $this->controls->bound($child['bindings'] ?? [], 'position');
                    if (in_array($position, ['Top', 'Center', 'Bottom'], true)) {
                        $input['class'] = preg_replace('/\bjustify-(start|center|end)\b/', '', $input['class'] ?? '').' justify-'.match ($position) {
                            'Top' => 'start', 'Center' => 'center', default => 'end',
                        };
                    }
                }
            }
            $class = $this->classes($input['class'] ?? '');
            // A bound sample and its dedicated container must fit whole native lines.
            $sample = $kind === 'column' && count($node['children'] ?? []) === 1
                ? $node['children'][0] : $node;
            if (($sample['type'] ?? null) === 'text' && isset($sample['bindings']['lines'])) {
                $class = preg_replace('~(?<!\S)((?:(?:ios|android|dark):)*)h-(\d+(?:\.\d+)?|\[\d+\])(?!\S)~', '$1min-h-$2', $class);
            }
            // Full-height designs share the screen with their tabs.
            if ($root) {
                $class = preg_replace('/(?<!\S)h-full(?!\S)/', 'flex-1', $class);
            }
            $attrs = ['class' => $class] + array_intersect_key($input, ['a11y-label' => true, 'a11y-hint' => true]);
            $attrs += $rowAttrs;
            if ($kind === 'pressable') {
                $attrs += $this->pressFeedback;
            }
            if ($drag) {
                $attrs['translate-x'] = $drag;
                $attrs['rotate'] = $drag->interpolate([-300, 300], [-15, 15]);
            }
            if (isset($node['row_key'])) {
                $attrs['native-key'] = $node['row_key'];
            }
            if (isset($node['scrolling'])) {
                $this->gestures->scrolling->render($node, $attrs, fn (array $children) => $this->nodes($children, false));

                continue;
            }
            if ($gradient = self::gradient($class)) {
                $attrs['gradient'] = $gradient;
            }
            if (($node['local_photo'] ?? false) === true && $kind === 'text' && $this->sample) {
                Collector::open('pressable', ['class' => 'rounded-xl px-4 py-3 bg-theme-surface-variant', '_press' => 'previewLocalPhoto']);
                Collector::leaf('text', ['text' => 'Preview photo picker', 'class' => 'text-theme-on-surface font-semibold']);
                Collector::close();

                continue;
            }
            if (isset($node['project_media'])) {
                $node['control'] = ['kind' => 'media', 'id' => $node['project_media']['id']];
                $this->control($node, $attrs);

                continue;
            }
            if ($control && $this->accountForm) {
                $attrs['class'] = preg_replace('/^opacity-60\s*/', '', $attrs['class']);
                $attrs['placeholder'] = $this->displayText($input, 'text');
                Collector::leaf('bare_text_input', $this->accountForm->input($control['id']) + $attrs);

                continue;
            }
            if ($control) {
                if ($control['kind'] === 'read') {
                    $input['text'] = $this->controls->label($control);
                    unset($input['text_parts']);
                } else {
                    $this->control($node, $attrs);

                    continue;
                }
            }
            if ($kind === 'column' && empty($node['children']) && isset($node['drawing'])
                && ++$this->drawings <= 16 && SuperNativeDrawing::render($node['drawing'], $class)) {
                continue;
            }
            if ($backdrop && self::fullLayer($node) && self::decorative($node)) {
                // Local marker only. The iOS renderer expands this fixed paint,
                // never the scroller or the controls in front of it.
                $attrs['ref'] = 'jump-supernative-backdrop-'.$index;
                $attrs['morph'] = 'none';
                $attrs['class'] .= ' inset-0';
            }
            if (isset($node['project_image'])) {
                // Older clients display the empty layout column. Never accept
                // an arbitrary host, local path, or auth token from a screen.
                $kind = 'image';
                $input['src'] = 'https://app.supernative.app/jump/assets/'.$node['project_image'];
            }
            if (isset($node['motion']['drag'])) {
                $axis = $node['motion']['drag']['axis'];
                $attrs += $this->gestures->motion($node['motion']['drag'], $transition);
                $inner = $node['children'][0];
                $moving = ['class' => $this->classes($inner['attrs']['class'] ?? '')];
                if ($axis !== 'swipe') {
                    $moving['translate-'.$axis] = $attrs['pan-'.$axis];
                }
                Collector::open('gesture_area', $attrs);
                Collector::open('column', $moving);
                $this->nodes($inner['children'] ?? [], false);
                Collector::close();
                Collector::close();

                continue;
            }
            $attrs += $node['motion'] ?? [];
            if (isset($node['gestures'])) {
                $attrs += $this->gestures->attributes($node['gestures'], isset($node['to']), $transition);
                if (isset($node['motion']['ref'])) {
                    unset($attrs['morph']);
                }
            }
            if (isset($attrs['_dragEnd'])) {
                // Keep the outer card frame stationary and move its single content column.
                Collector::open('gesture_area', $attrs);
                $this->nodes($node['children'], false, false, $attrs['pan-x']);
                Collector::close();

                continue;
            }
            if (isset($node['pager'])) {
                $pager = $node['pager'];
                $count = count($pager['pages']);
                Collector::open('pager', $attrs + ['count' => $count, 'from' => 0, 'to' => $count - 1, 'page' => $pager['page'], 'horizontal' => $pager['horizontal'], 'report-on-settle' => true, 'on-page-change' => 'importedPage']);
                $this->nodes($node['children'], false);
                Collector::close();

                continue;
            }
            if (in_array($kind, self::CONTAINERS, true)) {
                if ($kind === 'scroll_view' && ($input['horizontal'] ?? null) === true) {
                    $attrs['horizontal'] = true;
                    // Older previews omitted this flag. Keep their rows scrollable
                    // with the same hidden indicator as a generated app.
                    $attrs['shows-indicators'] = ($input['shows_indicators'] ?? null) === true;
                } elseif ($kind === 'scroll_view' && ($input['scroll_anchor'] ?? null) === 'bottom') {
                    $attrs['scroll-anchor'] = 'bottom';
                }
                if ($kind === 'pressable') {
                    $op = $node['preview'] ?? '';
                    if (isset($node['pluginIndex'])) {
                        $attrs['_press'] = "pluginPreview('{$this->controls->revision}', {$node['pluginIndex']})";
                    } elseif (in_array($op, ['repeat', 'create', 'delete', 'record-video', 'photo-picker'], true)) {
                        $index = (int) ($node['row_index'] ?? 0);
                        $attrs['_press'] = "localPreview('{$this->controls->revision}', '$op', $index)";
                    } else {
                        $attrs['_press'] = $this->accountForm ? $this->accountForm->press($node['to']) : $this->link($node['to'], $transition);
                    }
                }
                $children = $node['children'] ?? [];
                if ($kind === 'row' && count($children) === 1 && ! empty($children[0]['control']['multiline'])
                    && preg_match('/(?:^| )min-h-/', $class)) {
                    $attrs['class'] = preg_replace('/\bitems-center\b/', 'items-start', $attrs['class']);
                }
                Collector::open($kind, $attrs);
                // In a row flex-1 fills width only. Give a framed editor the
                // available height so blank space also accepts focus and taps.
                if ($kind === 'row' && preg_match('/(?:^|\s)h-(?:[1-9]\d*|\[\d+(?:px)?\])(?:\s|$)/', $class)) {
                    foreach ($children as $i => $child) {
                        if (($child['control']['kind'] ?? '') === 'input' && ! empty($child['control']['multiline'])
                            && empty($child['control']['secure']) && ! preg_match('/(?:^|\s)h-/', $child['attrs']['class'] ?? '')) {
                            $children[$i]['attrs']['class'] = trim(($child['attrs']['class'] ?? '').' h-full');
                        }
                    }
                }
                $last = $children[array_key_last($children)] ?? null;
                if (($last['scrolling']['kind'] ?? null) === 'sheet_pane') {
                    $last = $children[count($children) - 2] ?? null;
                }
                // NativeMarkup places the fixed background layers first, then
                // a full-size scrolling foreground. Leave all other trees alone.
                $layers = $root && $index === 0 && $kind === 'column'
                    && ! array_diff(['w-full', 'h-full'], preg_split('/\s+/', $input['class'] ?? ''))
                    && ($last['type'] ?? null) === 'scroll_view' && self::fullLayer($last)
                    && System::platform() === 'ios';
                $this->nodes($children, false, $layers);
                Collector::close();

                continue;
            }
            if ($kind === 'text') {
                $attrs['text'] = $this->displayText($input, 'text');
                if (is_int($input['tracking'] ?? null) || is_float($input['tracking'] ?? null)) {
                    $attrs['letter-spacing'] = max(-5, min(12, $input['tracking']));
                }
                if (isset($links['lines'])) {
                    $attrs['max-lines'] = min(20, max(1, (int) $links['lines']));
                }
                if ($links && ($face = $this->controls->face($links)) !== null) {
                    unset($attrs['font'],$input['font']);
                    if ($face === '' && isset($links['size'])) {
                        $attrs['font_weight'] = 7;
                        if (System::platform() === 'ios') {
                            $attrs['font'] = 'HelveticaNeue-Bold';
                        }
                    }
                    if ($face !== '') {
                        $attrs['font'] = $face;
                    }
                }
                if (isset($input['font'])) {
                    $attrs['font'] = $input['font'];
                }
            } elseif ($kind === 'image') {
                if (isset($node['to'])) {
                    $attrs['_press'] = $this->accountForm ? $this->accountForm->press($node['to']) : $this->link($node['to'], $transition);
                }
                $image = [
                    'src' => $input['src'] === 'jump:portrait' ? $this->portraitPath : $input['src'],
                    'fit' => in_array('object-contain', explode(' ', $class), true) ? 'contain' : 'cover',
                ];
                if (isset($attrs['zoom'])) {
                    if (isset($node['motion']['ref'])) {
                        $image['ref'] = $attrs['ref'];
                        unset($attrs['ref']);
                    }
                    Collector::open('gesture_area', $attrs);
                    Collector::leaf('image', $image + [
                        'class' => 'w-full h-full', 'scale' => $attrs['zoom'],
                        'translate-x' => $attrs['pan-x'], 'translate-y' => $attrs['pan-y'],
                    ]);
                    Collector::close();

                    continue;
                }
                $attrs += $image;
            } elseif ($kind === 'icon') {
                foreach (['name', 'ios', 'android'] as $key) {
                    if ($icon = self::icon($input[$key] ?? null)) {
                        $attrs[$key] = $icon;
                    }
                }
                if (is_int($input['size'] ?? null)) {
                    $attrs['size'] = min(160, max(1, $input['size']));
                }
            }
            if ($kind === 'text' && ! $links && isset($input['emphasis']) && ! isset($input['text_parts'])
                && self::emphasizedText($attrs, $input['emphasis'])) {
                continue;
            }
            Collector::leaf($kind, $attrs);
        }
    }

    /** Preserve the complete literal text even when a style range is invalid. */
    private static function emphasizedText(array $attrs, mixed $ranges): bool
    {
        if (! is_array($ranges) || ! $ranges || count($ranges) > 24) {
            return false;
        }
        $text = $attrs['text'];
        $end = 0;
        $runs = [];
        foreach ($ranges as $range) {
            if (! is_array($range) || ! array_is_list($range) || count($range) !== 3
                || ! is_int($range[0]) || ! is_int($range[1]) || $range[0] < $end
                || $range[1] < 1 || mb_strlen($text) < $range[0] + $range[1]
                || ! in_array($range[2], ['medium', 'semibold', 'bold', 'extrabold'], true)) {
                return false;
            }
            [$offset, $length, $weight] = $range;
            if ($offset > $end) {
                $runs[] = ['text' => mb_substr($text, $end, $offset - $end)];
            }
            $runs[] = ['text' => mb_substr($text, $offset, $length), 'class' => 'font-'.$weight];
            $end = $offset + $length;
        }
        if ($end < mb_strlen($text)) {
            $runs[] = ['text' => mb_substr($text, $end)];
        }
        unset($attrs['text']);
        Collector::open('text', $attrs);
        foreach ($runs as $run) {
            Collector::leaf('text', $run);
        }
        Collector::close();

        return true;
    }

    private static function pinnedSearch(array $bar): bool
    {
        $options = $bar['options'] ?? [];

        return isset($options['search-placeholder']) && ($options['scroll-behavior'] ?? '') === 'pinned'
            && $bar['display_mode'] === 'large' && ! $bar['back'] && ! $bar['actions']
            && empty($options['nested_actions']) && empty($options['actions']) && empty($bar['subtitle'])
            && ! isset($options['logo']) && ! isset($options['project_logo']) && ! isset($options['background-color'])
            && empty($options['custom']) && empty($options['automatic']);
    }

    private function topBar(array $bar, array $data, bool $canGoBack, array $screen): void
    {
        $attrs = [
            'title' => $this->displayText($bar, 'title'),
            'display-mode' => $bar['display_mode'],
            'back' => $bar['back'] && $canGoBack,
        ];
        if (isset($bar['font'])) {
            $attrs['font-name'] = $bar['font'];
        }
        $subtitle = $this->displayText($bar, 'subtitle');
        if ($subtitle !== '') {
            $attrs['subtitle'] = $subtitle;
        }
        $solid = System::platform() === 'ios'
            ? ($data['ios']['header'] ?? null) === 'solid'
            : ($data['android']['style'] ?? null) === 'classic';
        if ($solid) {
            $mode = System::isDarkMode() ? 'dark' : 'light';
            $header = System::platform() === 'ios' ? $this->headerColors($screen, $this->classes($screen['nodes'][1]['attrs']['class'] ?? '')) : null;
            $attrs['background-color'] = $header[$mode] ?? $this->colors[$mode]['background'] ?? $this->colors['light']['background'] ?? null;
        }

        $options = $bar['options'] ?? [];
        foreach (['scroll-behavior', 'background-color', 'text-color', 'elevation', 'search-placeholder', 'search-debounce-ms'] as $key) {
            if (isset($options[$key])) {
                $attrs[$key] = $options[$key];
            }
        }
        if (($options['custom'] ?? false) === true) {
            $attrs['custom'] = true;
        }
        if (($options['automatic'] ?? false) === true) {
            $attrs['display-mode'] = 'automatic';
        }
        // Pinned search-only bars do not need a second navigation row.
        // Keep collapsible, menu and detail bars on the OS navigation stack.
        if (self::pinnedSearch($bar)) {
            Collector::open('column', ['class' => $this->classes('w-full px-4 pt-1 pb-3 gap-3 bg-theme-background')]);
            Collector::leaf('text', ['text' => $attrs['title'], 'font' => $bar['font'] ?? null, 'class' => $this->classes('text-[34] font-bold text-theme-on-surface')]);
            Collector::open('row', ['class' => $this->classes('w-full h-11 items-center gap-2 px-3 rounded-xl border border-theme-outline bg-theme-surface')]);
            Collector::leaf('icon', ['name' => 'search', 'ios' => 'magnifyingglass', 'android' => 'search', 'size' => 20, 'class' => $this->classes('text-theme-on-surface-variant')]);
            Collector::leaf('bare_text_input', [
                'placeholder' => $attrs['search-placeholder'], 'value' => $this->search, 'max-length' => 200,
                'class' => $this->classes('flex-1 text-[17] text-theme-on-surface'),
                '_change' => "searchPreview('{$this->controls->revision}')",
            ]);
            Collector::close();
            Collector::close();

            return;
        }
        if (isset($attrs['search-placeholder'])) {
            $attrs['search-on-query'] = "searchPreview('{$this->controls->revision}')";
        }
        if (in_array($data['appearance'] ?? null, ['dark', 'light'], true)) {
            $dark = $data['appearance'] === 'dark';
            $attrs['background-color'] = $this->colors[$data['appearance']]['background'] ?? ($dark ? '#111111' : '#FFFFFF');
            // A single-palette import may use a dark background in both modes.
            $rgb = sscanf(substr($attrs['background-color'], 1, 6), '%02x%02x%02x');
            $linear = array_map(static fn ($v) => $v <= 10 ? $v / 3294.6 : (($v / 255 + .055) / 1.055) ** 2.4, $rgb);
            $attrs['text-color'] = .2126 * $linear[0] + .7152 * $linear[1] + .0722 * $linear[2] > .179 ? '#000000' : '#FFFFFF';
        }
        Collector::open('top_bar', $attrs);
        $logo = isset($options['project_logo']) ? 'https://app.supernative.app/jump/assets/'.$options['project_logo'] : ($options['logo'] ?? null);
        if ($logo !== null) {
            Collector::open('top_bar_title', []);
            Collector::leaf('image', ['src' => $logo, 'class' => 'w-[112] h-[24]', 'fit' => 'contain']);
            Collector::close();
        }
        $create = SuperNativeLibrary::destination($screen['nodes'], 'create');
        $this->actions($options['nested_actions'] ?? $options['actions'] ?? $bar['actions'], create: $create);
        Collector::close();
    }

    private function actions(array $actions, ?string $parentId = null, ?string $create = null): void
    {
        foreach ($actions as $index => $action) {
            $id = ($parentId ?? 'sn-action').'-'.$index;
            if ($action === ['divider' => true]) {
                Collector::leaf('top_bar_action', ['id' => $id, 'divider' => true]);

                continue;
            }
            $props = [
                'id' => $id, 'ref' => $id,
                'label' => $action['label'],
                'icon' => self::icon($action['icon'] ?? null),
                'ios-icon' => self::icon($action['ios'] ?? null),
                'android-icon' => self::icon($action['icon'] ?? null),
            ];
            foreach (['disabled', 'destructive', 'show-label'] as $flag) {
                if (($action[$flag] ?? false) === true) {
                    $props[$flag] = true;
                }
            }
            if (isset($action['image'])) {
                $props['image'] = $action['image'];
            }
            if (isset($action['items']) && $parentId === null) {
                Collector::open('top_bar_action', $props);
                $this->actions($action['items'], $id);
                Collector::close();
            } else {
                // Never accept a callback or external destination from a snapshot.
                if (! isset($props['disabled'])) {
                    $props['_press'] = isset($action['items'])
                        ? $this->gestures->submenus->register($action)
                        : $this->link($action['to'], $action['transition'] ?? null);
                }
                if ($create && ($action['to'] ?? null) === $create && ($action['icon'] ?? null) === 'add' && ! isset($props['disabled'])) {
                    $props['_press'] = "localPreview('{$this->controls->revision}', 'create', 0)";
                }
                Collector::leaf('top_bar_action', $props);
            }
        }
    }

    public static function activeTab(array $screen, string $path): string
    {
        $urls = array_column($screen['tabs'] ?? [], 'url');
        $parent = $screen['active_tab'] ?? null;

        return ! in_array($path, $urls, true) && is_string($parent) && in_array($parent, $urls, true) ? $parent : $path;
    }

    public static function tabId(string $path): string
    {
        return 'sn-'.substr($path, 1);
    }

    private function nativeTabs(array $tabs, string $path): void
    {
        $mode = System::isDarkMode() ? 'dark' : 'light';
        Collector::open('bottom_nav', [
            'font-name' => $this->tabFont,
            'active-color' => $this->colors[$mode]['primary'] ?? $this->colors['light']['primary'] ?? null,
            'hide-on-push' => false,
        ]);
        foreach ($tabs as $tab) {
            $to = $tab['url'];
            Collector::leaf('bottom_nav_item', [
                'id' => self::tabId($to),
                'ref' => self::tabId($to),
                'label' => $tab['label'] ?? '',
                'icon' => self::icon($tab['icon'] ?? null) ?? 'circle',
                'ios' => self::icon($tab['ios'] ?? null),
                'active' => $to === $path,
                // Each tab hosts the same Jump component. Only go() handles preview paths.
                'url' => '/supernative',
                '_press' => $this->link($to, $tab['transition'] ?? null),
            ]);
        }
        Collector::close();
    }

    private function solidTabs(array $tabs, string $path): void
    {
        Collector::open('row', ['ref' => 'sn-solid-tabs', 'class' => $this->classes('w-full bg-theme-surface border-t border-theme-outline')]);
        foreach ($tabs as $tab) {
            $to = $tab['url'];
            $active = $to === $path;
            $color = $this->classes($active ? 'text-theme-primary' : 'text-theme-on-surface-variant');
            Collector::open('pressable', ['class' => 'flex-1', '_press' => $this->link($to, $tab['transition'] ?? null)]);
            Collector::open('column', ['class' => 'w-full items-center gap-1 pb-2']);
            // Keep the active tab distinct even when the app's colors are similar.
            Collector::open('column', ['class' => $this->classes('w-9 h-1 rounded-full'.($active ? ' bg-theme-primary' : ''))]);
            Collector::close();
            Collector::leaf('icon', [
                'name' => self::icon($tab['icon'] ?? null) ?? 'circle',
                'ios' => self::icon($tab['ios'] ?? null),
                'size' => 20,
                'class' => $color,
            ]);
            Collector::leaf('text', ['font' => $this->tabFont, 'text' => $tab['label'] ?? '', 'class' => 'text-[11] text-center '.($active ? 'font-bold ' : 'font-medium ').$color]);
            Collector::close();
            Collector::close();
        }
        Collector::close();
    }
}
