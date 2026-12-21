<?php

namespace App\NativeComponents;

use App\NativeComponents\Concerns\HasRequestButtons;
use App\Support\CompanionApi as Api;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Native\Mobile\Attributes\Lazy;
use Native\Mobile\Attributes\On;
use Native\Mobile\Attributes\Poll;
use Native\Mobile\Edge\NativeComponent;
use Native\Mobile\Edge\Transition;
use Native\Mobile\Events\PushNotification\TokenGenerated;
use Native\Mobile\Facades\Browser;
use Native\Mobile\Facades\PushNotifications;
use Throwable;

#[Lazy]
class Companion extends NativeComponent
{
    use HasRequestButtons;

    protected bool $hidesNavBar = true;

    public string $prompt = '';

    public bool $guided = false;

    private ?array $account = null;

    private ?array $appInfo = null;

    private ?array $release = null;

    private ?string $notice = null;

    private ?string $pending = null;

    private ?string $panel = null;

    private ?string $target = null;

    private bool $review = false;

    private bool $enrolling = false;

    private int $lastRefresh = 0;

    private int $page = 1;

    private ?string $lastScreen = null;

    private int $lastPage = 1;

    private ?string $requestId = null;

    private ?string $idea = null;

    private ?string $voiceId = null;

    private ?string $pushHash = null;

    public function mount(): void
    {
        $callback = $this->param('callback');
        if (is_string($callback) && $callback !== '') {
            $this->attempt(function () use ($callback) {
                $next = Api::finish($callback);
                if (! $next) {
                    $this->notice = 'Sign-in cancelled.';

                    return;
                }
                $this->target = $next['project'];
                $this->review = $next['review'];
            });
            $this->refresh();

            return;
        }

        $uuid = $this->param('uuid');
        $this->target = is_string($uuid) && Str::isUuid($uuid) ? $uuid : null;
        if ($uuid !== null && $this->target === null) {
            $this->notice = 'This project link is invalid. Request a new link from SuperNative.';
        }
        $this->review = $this->param('mode') === 'review';
        $this->refresh();
    }

    public function onResume(): void
    {
        // The router owns the return from a preview. Paint the saved screen
        // immediately and let its next poll refresh it after the dismissal.
        $this->lastScreen = null;
        if ($this->account) {
            $this->lastRefresh = 0;
        } else {
            $this->refresh();
        }
    }

    private function attempt(callable $run): void
    {
        $preview = $this->review ? null : $this->target;
        try {
            $run();
        } catch (Throwable $error) {
            if ($error->getCode() === 401) {
                // Resume the requested preview after reauthentication, even if
                // the previous token expired between the project and ticket calls.
                $this->resetAccount();
                $this->target = $preview;
            }
            $this->notice = get_class($error) === \RuntimeException::class
                ? $error->getMessage() : 'Could not reach SuperNative. Check your connection and try again.';
        }
    }

    private function resetAccount(): void
    {
        $this->panel = null;
        $this->account = $this->appInfo = $this->release = $this->pending = $this->target = $this->pushHash = null;
        $this->page = 1;
        $this->prompt = '';
        $this->requestId = $this->idea = null;
        $this->guided = $this->review = false;
        $this->enrolling = false;
        $this->cancelVoice();
    }

    public function refresh(): void
    {
        if ($this->buttons?->loading('refresh')) {
            $this->notice = null;
        }
        $this->lastRefresh = time();
        $this->attempt(function () {
            $account = Api::account($this->page);
            if (! $account) {
                if ($this->account) {
                    $this->resetAccount();
                }

                return;
            }
            $this->account = $account;
            if ($this->target) {
                $uuid = $this->target;
                $this->target = null;
                $this->appInfo = Api::call('GET', '/apps/'.$uuid);
                if ($this->review) {
                    $this->review = false;
                    $this->reviewRelease();
                } else {
                    $this->openPreview($uuid);
                }
            } elseif ($this->appInfo) {
                $this->appInfo = Api::call('GET', '/apps/'.$this->appInfo['id']);
            }
            if (($account['alerts'] || $this->enrolling) && config('nativephp.jump_push') && ($token = PushNotifications::getToken())) {
                $this->syncToken($token);
            }
        });
    }

    #[Poll(1000)]
    public function tick(): void
    {
        if ($this->voiceId) {
            $this->readVoice();

            return;
        }
        if ($this->pending || $this->release) {
            return;
        }
        $busy = $this->appInfo && (in_array($this->appInfo['status'], ['planning', 'generating']) || $this->appInfo['build'] === 'shipping');
        if ($this->account && time() - $this->lastRefresh >= ($busy ? 5 : 25)) {
            $this->refresh();
        }
    }

    public function startLogin(): void
    {
        $this->attempt(function () {
            $this->notice = null;
            // On iOS the authentication session delivers the callback to
            // Jump even when a development app also registers jump://.
            if (! Browser::auth(Api::start($this->target, $this->review))) {
                throw new \RuntimeException('Could not start sign-in. Tap Sign in to try again.');
            }
        });
    }

    public function signOut(): void
    {
        $this->attempt(function () {
            Api::logout();
            $this->resetAccount();
            $this->notice = 'Signed out of this phone.';
        });
    }

    public function notifications(): void
    {
        $this->attempt(function () {
            if ($this->account['alerts']) {
                $this->enrolling = false;
                Api::call('PUT', '/notifications', ['token' => null]);
                $this->account['alerts'] = false;

                return;
            }
            $this->enrolling = true;
            $this->notice = 'Allow notifications in phone settings to get preview alerts.';
            PushNotifications::enroll()->id('jump-companion');
            if ($token = PushNotifications::getToken()) {
                $this->syncToken($token);
            }
        });
    }

    #[On(TokenGenerated::class)]
    public function syncToken(string $token, ?string $id = null): void
    {
        if (! $this->account || ! ($this->account['alerts'] || $this->enrolling) || strlen($token) < 16
            || ! in_array(PushNotifications::checkPermission(), ['granted', 'provisional', 'ephemeral'], true)) {
            return;
        }
        $this->attempt(function () use ($token) {
            $hash = hash('sha256', $token);
            if ($this->account['alerts'] && $this->pushHash === $hash) {
                return;
            }
            Api::call('PUT', '/notifications', ['token' => $token]);
            $this->pushHash = $hash;
            $this->account['alerts'] = true;
            $this->enrolling = false;
            $this->notice = 'Preview notifications are on.';
        });
    }

    public function openApp(string $id): void
    {
        if (Str::isUuid($id)) {
            $this->attempt(function () use ($id) {
                $this->appInfo = Api::call('GET', '/apps/'.$id);
                $this->panel = null;
                $this->notice = $this->pending = null;
                $this->prompt = '';
            });
        }
    }

    public function quickPreview(string $id): void
    {
        if (! Str::isUuid($id) || $this->appInfo || ! $this->account) {
            return;
        }
        $project = collect($this->account['projects'])->firstWhere('id', $id);
        if ($project && $project['preview']) {
            $this->notice = null;
            $this->attempt(fn () => $this->openPreview($id));
        }
    }

    public function showPanel(string $panel): void
    {
        if (! $this->account || $this->pending || $this->release) {
            return;
        }
        $available = $this->appInfo ? ['edit', 'history', 'build', 'activity', 'growth'] : ['create', 'requests', 'account'];
        if (! in_array($panel, $available, true)) {
            return;
        }
        $this->notice = null;
        $this->panel = $panel;
    }

    public function connections(): void
    {
        $this->attempt(function () {
            if (! Browser::open(Api::HOST.'/connect')) {
                throw new \RuntimeException('Could not open SuperNative in your browser.');
            }
        });
    }

    public function nextPage(int $delta): void
    {
        $this->page = max(1, ($this->account['page'] ?? 1) + ($delta > 0 ? 1 : -1));
        $this->refresh();
        $this->page = $this->account['page'] ?? 1;
    }

    public function preview(int $version = 0): void
    {
        if (! $this->appInfo) {
            return;
        }
        $this->notice = null;
        $this->attempt(fn () => $this->openPreview($this->appInfo['id'], $version));
    }

    private function openPreview(string $id, int $version = 0): void
    {
        $result = Api::call('POST', '/apps/'.$id.'/preview', $version ? ['version' => $version] : []);
        app()->instance('jump.pending-supernative', $result['ticket']);
        $this->navigate('/supernative', ['fromButton' => $this->buttons?->busy() === true], Transition::SlideFromBottom);
    }

    public function confirm(string $action): void
    {
        if ($action === 'idea' && mb_strlen(trim($this->prompt)) < 8) {
            $this->notice = 'Describe your idea in at least 8 characters.';

            return;
        }
        if ($action === 'edit' && trim($this->prompt) === '') {
            $this->notice = 'Describe the change you want to make.';

            return;
        }
        $this->notice = null;
        $this->pending = $action;
    }

    public function cancel(): void
    {
        if ($this->pending) {
            $this->pending = null;

            return;
        }
        $this->release = null;
    }

    public function submit(): void
    {
        $action = $this->pending;
        if (! $action) {
            return;
        }
        $this->pending = null;
        $this->attempt(function () use ($action) {
            if ($action === 'idea') {
                $prompt = trim($this->prompt);
                if ($this->idea !== $prompt) {
                    $this->requestId = (string) Str::uuid();
                    $this->idea = $prompt;
                }
                $result = Api::call('POST', '/apps', ['prompt' => $prompt, 'price' => $this->account['price'],
                    'request_id' => $this->requestId, 'mode' => $this->guided ? 'guided' : 'auto']);
                $this->idea = null;
            } else {
                $fields = match ($action) {
                    'edit' => ['prompt' => trim($this->prompt)],
                    'approve_plan' => ['version' => $this->appInfo['plan']['version']],
                    'build' => ['cost' => $this->appInfo['cost']],
                    'ios','android' => ['platform' => $action, 'review' => $this->release['review']],
                    'grow' => [],
                };
                $result = $this->action(in_array($action, ['ios', 'android']) ? 'release' : $action, $fields);
            }
            $this->release = null;
            $this->prompt = '';
            $this->afterAction($result);
        });
    }

    private function action(string $name, array $fields = []): array
    {
        return Api::call('POST', '/apps/'.$this->appInfo['id'].'/action', ['action' => $name] + $fields);
    }

    public function reviewRelease(): void
    {
        $this->attempt(function () {
            $this->release = $this->action('review_release')['release'];
        });
    }

    public function decide(string $id, int $accept): void
    {
        if (Str::isUuid($id)) {
            $this->attempt(fn () => $this->afterAction(Api::call('POST', '/requests/'.$id, ['approve' => (bool) $accept])));
        }
    }

    private function afterAction(array $result): void
    {
        $this->notice = $result['notice'] ?? null;
        if (isset($result['review'])) {
            $this->notice = 'Review the proposed change and credit cost below.';
            $this->appInfo = null;
            $this->panel = 'requests';
        } elseif (isset($result['id'])) {
            $this->prompt = '';
            $this->appInfo = Api::call('GET', '/apps/'.$result['id']);
            $this->panel = $this->panel === 'growth' ? 'growth' : null;
        }
        $this->refresh();
    }

    public function leave(): void
    {
        $this->cancelVoice();
        $this->notice = null;
        if ($this->pending || $this->release) {
            $this->cancel();

            return;
        }
        if ($this->panel) {
            $this->panel = null;

            return;
        }
        if ($this->appInfo) {
            // Returning to the loaded page should never wait on a round trip.
            foreach ($this->account['projects'] as $index => $item) {
                if ($item['id'] === $this->appInfo['id']) {
                    $this->account['projects'][$index] = array_intersect_key($this->appInfo, $item) + $item;
                    break;
                }
            }
            $this->appInfo = null;
            $this->prompt = '';
            $this->lastRefresh = 0;
        } elseif ($this->data('fromButton')) {
            $this->back(Transition::SlideFromLeft);
        } else {
            $this->replace('/', transition: Transition::SlideFromLeft);
        }
    }

    public function onBackPressed(): void
    {
        $this->leave();
    }

    public function voice(): void
    {
        if ($this->voiceId) {
            $this->readVoice('stop');

            return;
        }
        $this->voiceId = Str::random(20);
        $this->readVoice('start');
    }

    private function cancelVoice(): void
    {
        if ($this->voiceId) {
            $this->readVoice('cancel');
        }
        $this->voiceId = null;
    }

    private function readVoice(string $action = 'read'): void
    {
        $data = function_exists('nativephp_call') ? json_decode((string) nativephp_call('JumpClient.Dictate',
            json_encode(['id' => $this->voiceId, 'action' => $action])), true) : null;
        if (($data['state'] ?? null) === 'listening') {
            return;
        }
        $this->voiceId = null;
        if (filled($data['text'] ?? null)) {
            $this->prompt = trim($this->prompt.' '.$data['text']);
            $this->notice = 'Review your words before sending.';
        } elseif ($action !== 'cancel') {
            $this->notice = 'Speech input unavailable. Type or use keyboard dictation.';
        }
    }

    /** The companion's pages share one route. Only animate a change of destination. */
    private function stagePageChange(string $screen): void
    {
        if ($this->hasNavigationIntent()) {
            return;
        }
        $from = $this->lastScreen;
        $page = $this->account['page'] ?? 1;
        $previousPage = $this->lastPage;
        $this->lastScreen = $screen;
        $this->lastPage = $page;
        if ($from === null || ($from === $screen && ($screen !== 'library' || $previousPage === $page))) {
            return;
        }

        $modal = ['create', 'edit', 'release', 'confirm'];
        $transition = match (true) {
            $from === 'login', $screen === 'login' => Transition::Fade,
            $from === $screen => $page > $previousPage ? Transition::SlideFromRight : Transition::SlideFromLeft,
            $from === 'library' && $screen === 'project',
            $from === 'project' && $screen === 'library' => Transition::Morph,
            $screen === 'confirm' => Transition::SlideFromBottom,
            in_array($from, $modal, true) => Transition::SlideToBottom,
            in_array($screen, $modal, true) => Transition::SlideFromBottom,
            $screen === 'library', $screen === 'project' && $from !== 'requests' => Transition::SlideFromLeft,
            default => Transition::SlideFromRight,
        };

        if (function_exists('nativephp_call')) {
            nativephp_call('NativeUI.Transition.Set', json_encode(['type' => $transition->value], JSON_THROW_ON_ERROR));
        }
    }

    public function render(): View
    {
        $screen = match (true) {
            ! $this->account => 'login',
            $this->pending !== null => 'confirm',
            $this->release !== null => 'release',
            default => $this->panel ?? ($this->appInfo ? 'project' : 'library'),
        };
        $this->stagePageChange($screen);

        return view('native.companion', ['account' => $this->account, 'appInfo' => $this->appInfo,
            'screen' => $screen, 'panel' => $this->panel,
            'pending' => $this->pending, 'release' => $this->release, 'notice' => $this->notice, 'listening' => (bool) $this->voiceId,
            'canPush' => config('nativephp.jump_push', false)]);
    }
}
