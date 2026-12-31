<?php

use App\Support\SuperNativeLive;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Native\Mobile\Events\Camera\PermissionDenied;
use Native\Mobile\Events\Camera\PhotoCancelled;
use Native\Mobile\Events\Camera\PhotoTaken;
use Native\Mobile\Events\Gallery\MediaSelected;
use Native\Mobile\Events\Motion\ShakeDetected;
use Native\Mobile\Testing\Native;
use Native\Mobile\Testing\TestableComponent;

const PHOTO_PREVIEW_API = 'https://app.supernative.app/jump';

beforeEach(function () {
    Http::preventStrayRequests();
    $this->oldTemp = getenv('NATIVEPHP_TEMPDIR');
    $this->root = realpath(sys_get_temp_dir()).'/jump-photo-'.Str::uuid();
    mkdir($this->root.'/Gallery', 0700, true);
    putenv('NATIVEPHP_TEMPDIR='.$this->root);
    $this->jpeg = UploadedFile::fake()->image('portrait.jpg', 32, 32)->get();
});

afterEach(function () {
    putenv($this->oldTemp === false ? 'NATIVEPHP_TEMPDIR' : 'NATIVEPHP_TEMPDIR='.$this->oldTemp);
    File::deleteDirectory($this->root);
});

function jumpProfileFrame(?string $jpeg = null): array
{
    $children = [['type' => 'text', 'attrs' => ['text' => 'My avatar']]];
    if ($jpeg !== null) {
        $children[] = ['type' => 'image', 'attrs' => ['src' => 'jump:portrait']];
    }

    return [
        'account' => 'user@example.test',
        'portrait' => $jpeg === null ? null : base64_encode($jpeg),
        'screen' => ['path' => '/s7', 'name' => 'Profile', 'nodes' => [
            ['type' => 'pressable', 'to' => 'action:42', 'children' => $children],
        ]],
        'actions' => [[
            'id' => 42, 'key' => 'avatar', 'method' => 'PHOTO', 'label' => 'Change profile photo',
            'revision' => hash('sha256', 'photo'), 'fields' => [],
        ]],
    ];
}

function visitJumpProfile(mixed $live = null, mixed $upload = null): TestableComponent
{
    Http::fake([
        PHOTO_PREVIEW_API.'/claim' => Http::response(['token' => str_repeat('a', 64), 'expires_at' => now()->addMinutes(20)->toIso8601String()]),
        PHOTO_PREVIEW_API.'/relay' => Http::response([
            'version' => 1, 'name' => 'Hush', 'home' => '/s7', 'live' => true,
            'auth' => ['host' => 'hush-test.laravel.cloud', 'signed_in' => true],
            'screens' => [['path' => '/s7', 'name' => 'Profile', 'nodes' => []]],
        ]),
        PHOTO_PREVIEW_API.'/live' => $live ?? Http::response(jumpProfileFrame()),
        PHOTO_PREVIEW_API.'/photo' => $upload ?? Http::response(['saved' => true]),
    ]);
    app()->instance('jump.pending-supernative', str_repeat('x', 64));

    return Native::visit('/supernative');
}

function jumpPhotoPicker(TestableComponent $preview, string $source = 'camera'): string
{
    $camera = $source === 'camera';
    $method = $camera ? 'Camera.GetPhoto' : 'Camera.PickMedia';
    $preview->tap($camera ? 'Take photo' : 'Choose from library')->assertSee('Waiting for the photo picker');
    $params = collect($preview->bridge()->calls)->where('method', $method)->last()['params'];
    expect($params['id'])->toStartWith('sn-photo-');
    if (! $camera) {
        expect($params)->toMatchArray(['mediaType' => 'image', 'multiple' => false, 'maxItems' => 1]);
    }

    return $params['id'];
}

function jumpPhotoFile(string $bytes, string $source = 'camera'): string
{
    $time = (int) (microtime(true) * 1000);
    $path = SuperNativeLive::tempDirectory().($source === 'camera'
        ? '/captured_photo_'.$time.'.jpg' : '/Gallery/gallery_selected_'.$time.'_0.jpg');
    file_put_contents($path, $bytes);

    return $path;
}

test('the avatar opens local review and only an explicit upload sends the checked photo once', function (string $source) {
    $preview = visitJumpProfile(Http::sequence()->push(jumpProfileFrame())->push(jumpProfileFrame($this->jpeg)))
        ->tap('My avatar')->assertSee('Change profile photo')->assertDontSee('Live data')->assertSee('Review your photo')
        ->call('reviewAction')->call('sendAction')->call('uploadProfilePhoto')->assertDontSee('Upload photo');
    $id = jumpPhotoPicker($preview, $source);
    $path = jumpPhotoFile($this->jpeg, $source);
    if ($source === 'camera') {
        $preview->emitNative(PhotoTaken::class, ['id' => $id, 'path' => $path]);
    } else {
        $preview->emitNative(MediaSelected::class, ['id' => $id, 'success' => true, 'files' => [['path' => $path]]]);
    }
    $preview->assertSee('Upload photo')->assertSee('user@example.test');
    $copy = $preview->instance()->render()->getData()['photoPath'];
    expect($copy)->toStartWith($this->root.'/jump-review-')
        ->and(file_exists($path))->toBeFalse()->and(file_get_contents($copy))->toBe($this->jpeg);
    Http::assertSentCount(3);
    $preview->tap('Upload photo')->assertElement('activity_indicator')->wait()->emitNative(ShakeDetected::class)->assertSee('Saved')->assertDontSee('Upload photo')->call('uploadProfilePhoto');
    Http::assertSentCount(5);
    Http::assertSent(function (Request $request) {
        if ($request->url() !== PHOTO_PREVIEW_API.'/photo') {
            return false;
        }
        $fields = array_column($request->data(), 'contents', 'name');

        return $request->method() === 'POST' && $request->hasHeader('Authorization', 'Bearer '.str_repeat('a', 64))
            && $request->hasFile('photo', $this->jpeg, 'profile.jpg')
            && $fields['screen'] === '/s7' && $fields['action_id'] === '42'
            && $fields['revision'] === hash('sha256', 'photo') && Str::isUuid($fields['request_id']);
    });
    $portrait = $preview->instance()->render()->getData()['frame']->portraitPath;
    expect(file_exists($copy))->toBeFalse()->and($portrait)->toStartWith($this->root.'/jump-profile-')
        ->and(file_get_contents($portrait))->toBe($this->jpeg);
    $preview->assertElement('image', fn ($node) => $node['props']['src'] === $portrait)
        ->tap('Done')->assertWentBack();
    expect(file_exists($portrait))->toBeFalse();
})->with(['camera', 'library']);

test('cancelled and denied pickers leave the user free to try again and stale results cannot restart them', function () {
    $preview = visitJumpProfile()->emitNative(ShakeDetected::class)->tap('Live')->tap('Change profile photo');
    $first = jumpPhotoPicker($preview);
    $preview->emitNative(PhotoCancelled::class, ['id' => $first])->assertSee('Choose from library');
    $second = jumpPhotoPicker($preview, 'library');
    $path = jumpPhotoFile($this->jpeg);
    $preview->emitNative(PhotoTaken::class, ['id' => $first, 'path' => $path])->assertSee('Waiting for the photo picker')
        ->emitNative(MediaSelected::class, ['id' => $second, 'success' => false, 'cancelled' => true])
        ->assertDontSee('Upload photo')->assertSee('Take photo');
    $third = jumpPhotoPicker($preview);
    $preview->emitNative(PermissionDenied::class, ['id' => $third, 'action' => 'photo'])->assertSee('Allow camera access')
        ->tap('Cancel')->call('uploadProfilePhoto')->assertDontSee('Upload photo');
    expect(file_exists($path))->toBeTrue();
    Http::assertSentCount(3);
});

test('review cannot send a photo after cancellation, account or revision change, or file replacement', function (string $reason) {
    $next = jumpProfileFrame();
    if ($reason === 'account') {
        $next['account'] = 'other@example.test';
    } else {
        $next['actions'][0]['revision'] = hash('sha256', 'changed');
    }
    $preview = visitJumpProfile(Http::sequence()->push(jumpProfileFrame())->push($next))->tap('My avatar');
    $id = jumpPhotoPicker($preview);
    $preview->emitNative(PhotoTaken::class, ['id' => $id, 'path' => jumpPhotoFile($this->jpeg)])->assertSee('Upload photo');
    $copy = $preview->instance()->render()->getData()['photoPath'];
    match ($reason) {
        'cancel' => $preview->tap('Cancel'),
        'replace' => file_put_contents($copy, 'replacement'),
        default => $preview->firePoll('refreshPreview')->assertSee('This action is no longer available'),
    };
    $preview->call('uploadProfilePhoto')->assertDontSee('Upload photo');
    expect(file_exists($copy))->toBeFalse();
    Http::assertNotSent(fn (Request $request) => $request->url() === PHOTO_PREVIEW_API.'/photo');
})->with(['cancel', 'account', 'revision', 'replace']);

test('a missing picker, untrusted file or malformed photo cannot send data', function () {
    $preview = visitJumpProfile()->tap('My avatar');
    $preview->bridge()->withoutCapability('Camera.PickMedia');
    $preview->tap('Choose from library')->assertSee('cannot open that picker')->assertNativeNotCalled('Camera.PickMedia');
    $unknown = $this->root.'/private.jpg';
    file_put_contents($unknown, $this->jpeg);
    foreach ([$unknown, jumpPhotoFile('invalid jpeg')] as $path) {
        $id = jumpPhotoPicker($preview);
        $preview->emitNative(PhotoTaken::class, ['id' => $id, 'path' => $path])
            ->assertSee('Choose a JPEG')->assertDontSee('Upload photo')->call('uploadProfilePhoto');
    }
    expect(file_exists($unknown))->toBeTrue()->and(glob($this->root.'/jump-review-*'))->toBeEmpty();
    Http::assertSentCount(3);
});

test('an unconfirmed upload stays blocked without a duplicate request', function () {
    $preview = visitJumpProfile(upload: Http::response([], 504))->tap('My avatar');
    $id = jumpPhotoPicker($preview);
    $preview->emitNative(PhotoTaken::class, ['id' => $id, 'path' => jumpPhotoFile($this->jpeg)])
        ->tap('Upload photo')->assertElement('activity_indicator')->wait()->assertSee('Couldn’t confirm the upload')->assertDontSee('Upload photo')
        ->call('uploadProfilePhoto')->call('sendAction')->call('chooseProfilePhoto', 'camera')
        ->assertNativeCalledTimes('Camera.GetPhoto', 1);
    Http::assertSentCount(4);
});

test('a late picker result cannot attach to a changed profile or a revoked preview', function (string $change) {
    $next = jumpProfileFrame();
    $next['actions'][0]['revision'] = hash('sha256', 'updated');
    $live = Http::sequence()->push(jumpProfileFrame());
    $change === 'edit' ? $live->push($next) : $live->pushStatus(410);
    $preview = visitJumpProfile($live)->tap('My avatar');
    $id = jumpPhotoPicker($preview);
    $preview->firePoll('refreshPreview')
        ->emitNative(PhotoTaken::class, ['id' => $id, 'path' => jumpPhotoFile($this->jpeg)])
        ->call('uploadProfilePhoto')->assertDontSee('Upload photo');
    expect(glob($this->root.'/jump-review-*'))->toBeEmpty();
    Http::assertSentCount(5);
})->with(['edit', 'revoke']);

test('the live server cannot supply a device path or arbitrary bytes as a profile photo', function (string $invalid) {
    $frame = jumpProfileFrame($this->jpeg);
    if ($invalid === 'device path') {
        $frame['screen']['nodes'][0]['children'][1]['attrs']['src'] = $this->root.'/private.jpg';
    } else {
        $frame['portrait'] = base64_encode('invalid image');
    }
    visitJumpProfile(Http::response($frame))->assertSee('Live data unavailable')
        ->assertDontSee('My avatar')->assertMissingElement('image');
    expect(glob($this->root.'/jump-profile-*'))->toBeEmpty();
    Http::assertSentCount(3);
})->with(['device path', 'malformed jpeg']);

test('a photo message needs a separate review and the client announces support on both requests', function () {
    $frame = jumpProfileFrame();
    $frame['actions'][0]['photo_message'] = true;
    $frame['actions'][0]['label'] = 'Send photo to match';
    $preview = visitJumpProfile(Http::response($frame))->tap('My avatar');
    $id = jumpPhotoPicker($preview, 'library');
    $path = jumpPhotoFile($this->jpeg, 'library');
    $preview->emitNative(MediaSelected::class, ['id' => $id, 'success' => true, 'files' => [['path' => $path]]]);
    $preview->assertSee('current match')->assertDontSee('change the profile photo');
    Http::assertSentCount(3);
    $preview->tap('Send photo')->wait()->emitNative(ShakeDetected::class)->assertSee('Saved');
    foreach (['live', 'photo'] as $endpoint) {
        Http::assertSent(fn (Request $request) => $request->url() === PHOTO_PREVIEW_API.'/'.$endpoint && $request->hasHeader('X-Jump-Photo-Messages', '1'));
    }
});

test('sample photo controls open a device picker without upload and discard the review', function (string $source) {
    Http::fake([
        PHOTO_PREVIEW_API.'/claim' => Http::response(['token' => str_repeat('c', 64), 'expires_at' => now()->addMinutes(20)->toIso8601String()]),
        PHOTO_PREVIEW_API.'/relay' => Http::response(['version' => 1, 'name' => 'Demo', 'home' => '/s1', 'live' => false,
            'screens' => [['path' => '/s1', 'name' => 'Profile', 'nodes' => [['type' => 'text', 'local_photo' => true, 'attrs' => ['text' => 'Photo']]]]]]),
    ]);
    app()->instance('jump.pending-supernative', str_repeat('x', 64));
    $preview = Native::visit('/supernative')->tap('Preview photo picker')->assertSee('stays on your phone');
    $id = jumpPhotoPicker($preview, $source);
    $path = jumpPhotoFile($this->jpeg, $source);
    if ($source === 'camera') {
        $preview->emitNative(PhotoTaken::class, ['id' => $id, 'path' => $path]);
    } else {
        $preview->emitNative(MediaSelected::class, ['id' => $id, 'success' => true, 'files' => [['path' => $path]]]);
    }
    $preview->assertDontSee('Upload photo')->call('uploadProfilePhoto');
    $copy = $preview->instance()->render()->getData()['photoPath'];
    expect(is_file($copy))->toBeTrue();
    $preview->tap('Close photo preview');
    expect(is_file($copy))->toBeFalse();
    Http::assertSentCount(2);
})->with(['camera', 'library']);
