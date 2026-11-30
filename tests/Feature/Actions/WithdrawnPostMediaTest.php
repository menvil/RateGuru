<?php

use App\Actions\Moderation\FinalizePostRemovalAction;
use App\Actions\Moderation\HidePostAction;
use App\Actions\Moderation\RejectPostAction;
use App\Actions\Moderation\RestorePostAction;
use App\Enums\MediaVariantName;
use App\Enums\MediaVisibility;
use App\Enums\PostStatus;
use App\Enums\StudioPlanStatus;
use App\Models\MediaAsset;
use App\Models\MediaVariant;
use App\Models\Post;
use App\Models\StudioPlan;
use App\Models\User;
use App\Services\Media\MediaLifecycleService;
use App\Services\Media\MediaLocation;
use App\Services\Media\MediaStorage;
use App\Services\Media\MediaStoreRequest;
use App\Services\Media\NormalizedImage;
use App\Services\Media\StoredMedia;
use App\Support\Media\PostImagePresenter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/*
 * Once a moderator takes a post out of view — hides it, rejects it, or
 * finalises its removal — its picture leaves the public disk: its address
 * stops answering at once, the files and rows moved to the private disk and
 * kept until the post is purged — unless something else still shows the
 * picture. Restoring a hidden post puts the picture back where it was.
 * Moderators still see a withdrawn picture, at an address only they reach.
 */

beforeEach(function () {
    Storage::fake('public');
    Storage::fake((string) config('media.disks.private'));
    $this->admin = User::factory()->admin()->create();
});

/** A post — hidden, unless another state is named — whose picture and one variant are on the public disk. */
function postWithPublicFiles(string $state = 'hidden'): Post
{
    $post = Post::factory()->{$state}()->withImage('media/post-images/2026/11/pic.jpg')->create();
    $asset = MediaAsset::query()->findOrFail($post->image_asset_id);
    MediaVariant::factory()->create(['media_asset_id' => $asset->id, 'name' => MediaVariantName::cases()[0], 'disk' => 'public', 'path' => 'media/post-images/2026/11/pic-feed.jpg']);
    Storage::disk('public')->put('media/post-images/2026/11/pic.jpg', 'master');
    Storage::disk('public')->put('media/post-images/2026/11/pic-feed.jpg', 'variant');

    return $post;
}

it('takes a finalised post’s picture and its variants off the public disk, moving the rows with them', function () {
    $post = postWithPublicFiles();
    $private = (string) config('media.disks.private');

    app(FinalizePostRemovalAction::class)->handle($this->admin, $post, 'Copyright claim.');

    $asset = MediaAsset::query()->with('variants')->findOrFail($post->image_asset_id);

    expect(Storage::disk('public')->exists('media/post-images/2026/11/pic.jpg'))->toBeFalse()
        ->and(Storage::disk('public')->exists('media/post-images/2026/11/pic-feed.jpg'))->toBeFalse()
        ->and([$asset->disk, $asset->path, $asset->visibility])->toBe([$private, MediaLifecycleService::WITHDRAWN_DIRECTORY.'/media/post-images/2026/11/pic.jpg', MediaVisibility::Private])
        ->and(Storage::disk($private)->get($asset->path))->toBe('master')
        ->and([$asset->variants[0]->disk, $asset->variants[0]->path])->toBe([$private, MediaLifecycleService::WITHDRAWN_DIRECTORY.'/media/post-images/2026/11/pic-feed.jpg'])
        ->and(Storage::disk($private)->get($asset->variants[0]->path))->toBe('variant')
        // Kept, not deleted: the post's purge releases it, and media:purge deletes it after the grace period.
        ->and($asset->trashed())->toBeFalse();
});

it('leaves a picture another post still shows where it is', function () {
    $post = postWithPublicFiles();
    Post::factory()->published()->create(['image_asset_id' => $post->image_asset_id]);

    app(FinalizePostRemovalAction::class)->handle($this->admin, $post, 'Spam.');

    expect(MediaAsset::query()->findOrFail($post->image_asset_id)->disk)->toBe('public')
        ->and(Storage::disk('public')->exists('media/post-images/2026/11/pic.jpg'))->toBeTrue();
});

it('finalises the removal and leaves the picture as it was when its files cannot be moved', function () {
    $post = postWithPublicFiles();
    MediaAsset::saving(fn (MediaAsset $asset) => $asset->isDirty('disk') ? throw new RuntimeException('The database went away.') : null);

    app(FinalizePostRemovalAction::class)->handle($this->admin, $post, 'Spam.');

    expect($post->fresh()->moderation_removed_at)->not->toBeNull()
        ->and(MediaAsset::query()->findOrFail($post->image_asset_id)->disk)->toBe('public');
});

it('puts back nothing it copied when the rows cannot follow, and moves nothing', function () {
    $post = postWithPublicFiles();
    $private = (string) config('media.disks.private');
    $asset = MediaAsset::query()->findOrFail($post->image_asset_id);
    $post->forceFill(['moderation_removed_at' => now()])->save();
    MediaVariant::saving(fn () => throw new RuntimeException('The database went away.'));

    expect(fn () => app(MediaLifecycleService::class)->withdraw($asset))->toThrow(RuntimeException::class);

    expect(MediaAsset::query()->findOrFail($asset->id)->disk)->toBe('public')
        ->and(Storage::disk('public')->exists('media/post-images/2026/11/pic.jpg'))->toBeTrue()
        ->and(Storage::disk($private)->allFiles(MediaLifecycleService::WITHDRAWN_DIRECTORY))->toBe([]);
});

it('takes a Content Studio post’s picture off the public disk once its plan is done with, never while a plan still shows it', function (StudioPlanStatus $status, string $disk) {
    $post = postWithPublicFiles();
    StudioPlan::factory()->create(['status' => $status, 'image_asset_id' => $post->image_asset_id]);

    app(FinalizePostRemovalAction::class)->handle($this->admin, $post, 'Copyright claim.');

    expect(MediaAsset::query()->findOrFail($post->image_asset_id)->disk)->toBe($disk === 'private' ? (string) config('media.disks.private') : 'public');
})->with([
    'completed: its post made' => [StudioPlanStatus::Completed, 'private'],
    'cancelled' => [StudioPlanStatus::Cancelled, 'private'],
    'a draft still showing it' => [StudioPlanStatus::Draft, 'public'],
]);

it('leaves a public copy it could not delete to the daily sweep, which deletes it', function () {
    $post = postWithPublicFiles();
    $real = app(MediaStorage::class);
    // The public disk refuses the first deletion of the master, as a storage outage would.
    app()->instance(MediaStorage::class, new class($real) implements MediaStorage
    {
        public bool $refused = false;

        public function __construct(private readonly MediaStorage $real) {}

        public function storeNormalized(NormalizedImage $image, MediaStoreRequest $request, ?string $originalFilename): StoredMedia
        {
            return $this->real->storeNormalized($image, $request, $originalFilename);
        }

        public function putContents(MediaLocation $location, string $contents, MediaVisibility $visibility): void
        {
            $this->real->putContents($location, $contents, $visibility);
        }

        public function putFile(MediaLocation $location, string $localPath, MediaVisibility $visibility): void
        {
            $this->real->putFile($location, $localPath, $visibility);
        }

        public function copyToFile(MediaLocation $location, string $localPath): void
        {
            $this->real->copyToFile($location, $localPath);
        }

        public function exists(MediaLocation $location): bool
        {
            return $this->real->exists($location);
        }

        public function size(MediaLocation $location): int
        {
            return $this->real->size($location);
        }

        public function readStream(MediaLocation $location)
        {
            return $this->real->readStream($location);
        }

        public function delete(MediaLocation $location): void
        {
            $this->real->delete($location);
        }

        public function deleteIfExists(MediaLocation $location): void
        {
            if (! $this->refused && $location->disk === 'public' && $location->path === 'media/post-images/2026/11/pic.jpg') {
                $this->refused = true;

                throw new RuntimeException('The public disk is unreachable.');
            }

            $this->real->deleteIfExists($location);
        }

        public function allFiles(string $disk, string $directory): array
        {
            return $this->real->allFiles($disk, $directory);
        }

        public function lastModified(MediaLocation $location): int
        {
            return $this->real->lastModified($location);
        }
    });

    app(FinalizePostRemovalAction::class)->handle($this->admin, $post, 'Copyright claim.');

    // The rows already name the private copies; the master's public copy is still there.
    expect(MediaAsset::query()->findOrFail($post->image_asset_id)->disk)->toBe((string) config('media.disks.private'))
        ->and(Storage::disk('public')->exists('media/post-images/2026/11/pic.jpg'))->toBeTrue()
        ->and(Storage::disk('public')->exists('media/post-images/2026/11/pic-feed.jpg'))->toBeFalse();

    $this->artisan('media:withdraw-removed')->expectsOutputToContain('Moved 0 picture(s)')->assertSuccessful();

    expect(Storage::disk('public')->exists('media/post-images/2026/11/pic.jpg'))->toBeFalse();
});

it('takes off every day the pictures of posts out of view still on the public disk, and leaves the rest', function () {
    $finalised = postWithPublicFiles();
    $finalised->forceFill(['moderation_removed_at' => now()])->save();
    $hidden = Post::factory()->hidden()->withImage()->create();
    $rejected = Post::factory()->rejected()->withImage()->create();
    $published = Post::factory()->published()->withImage()->create();
    $pending = Post::factory()->pending()->withImage()->create();

    $this->artisan('media:withdraw-removed')->expectsOutputToContain('Moved 3 picture(s) off the public disk and 0 back onto it')->assertSuccessful();

    $private = (string) config('media.disks.private');
    expect(MediaAsset::query()->findOrFail($finalised->image_asset_id)->disk)->toBe($private)
        ->and(MediaAsset::query()->findOrFail($hidden->image_asset_id)->disk)->toBe($private)
        ->and(MediaAsset::query()->findOrFail($rejected->image_asset_id)->disk)->toBe($private)
        ->and(MediaAsset::query()->findOrFail($published->image_asset_id)->disk)->toBe('public')
        ->and(MediaAsset::query()->findOrFail($pending->image_asset_id)->disk)->toBe('public');
});

it('puts back every day the picture of a restored post that stayed off the public disk', function () {
    $post = postWithPublicFiles();
    $asset = MediaAsset::query()->findOrFail($post->image_asset_id);
    app(MediaLifecycleService::class)->withdraw($asset);
    // Restored while its picture could not move back.
    $post->forceFill(['status' => PostStatus::Published])->save();

    $this->artisan('media:withdraw-removed')->expectsOutputToContain('Moved 0 picture(s) off the public disk and 1 back onto it')->assertSuccessful();

    expect(MediaAsset::query()->findOrFail($asset->id)->disk)->toBe('public')
        ->and(Storage::disk('public')->get('media/post-images/2026/11/pic.jpg'))->toBe('master');
});

it('takes the picture off the public disk when a moderator hides the post, variants and all', function () {
    $post = postWithPublicFiles('published');
    $private = (string) config('media.disks.private');

    app(HidePostAction::class)->handle($this->admin, $post, 'Reported.');

    $asset = MediaAsset::query()->with('variants')->findOrFail($post->image_asset_id);

    expect($post->fresh()->status)->toBe(PostStatus::Hidden)
        ->and(Storage::disk('public')->exists('media/post-images/2026/11/pic.jpg'))->toBeFalse()
        ->and(Storage::disk('public')->exists('media/post-images/2026/11/pic-feed.jpg'))->toBeFalse()
        ->and([$asset->disk, $asset->visibility])->toBe([$private, MediaVisibility::Private])
        ->and(Storage::disk($private)->get($asset->path))->toBe('master')
        ->and(Storage::disk($private)->get($asset->variants[0]->path))->toBe('variant');
});

it('puts the picture back where it was when a moderator restores the hidden post', function () {
    $post = postWithPublicFiles('published');
    app(HidePostAction::class)->handle($this->admin, $post, 'Reported.');

    app(RestorePostAction::class)->handle($this->admin, $post->fresh(), 'Reviewed.');

    $asset = MediaAsset::query()->with('variants')->findOrFail($post->image_asset_id);
    $private = (string) config('media.disks.private');

    expect($post->fresh()->status)->toBe(PostStatus::Published)
        ->and([$asset->disk, $asset->path, $asset->visibility])->toBe(['public', 'media/post-images/2026/11/pic.jpg', MediaVisibility::Public])
        ->and([$asset->variants[0]->disk, $asset->variants[0]->path])->toBe(['public', 'media/post-images/2026/11/pic-feed.jpg'])
        ->and(Storage::disk('public')->get('media/post-images/2026/11/pic.jpg'))->toBe('master')
        ->and(Storage::disk('public')->get('media/post-images/2026/11/pic-feed.jpg'))->toBe('variant')
        ->and(Storage::disk($private)->allFiles(MediaLifecycleService::WITHDRAWN_DIRECTORY))->toBe([]);
});

it('takes the picture off the public disk when a moderator rejects the post', function () {
    $post = postWithPublicFiles('pending');

    app(RejectPostAction::class)->handle($this->admin, $post, 'Not allowed here.');

    expect(MediaAsset::query()->findOrFail($post->image_asset_id)->disk)->toBe((string) config('media.disks.private'))
        ->and(Storage::disk('public')->exists('media/post-images/2026/11/pic.jpg'))->toBeFalse();
});

it('moves nothing when the hiding is rolled back with the transaction around it', function () {
    $post = postWithPublicFiles('published');

    try {
        DB::transaction(function () use ($post): void {
            app(HidePostAction::class)->handle($this->admin, $post, 'Reported.');

            throw new RuntimeException('The surrounding work failed.');
        });
    } catch (RuntimeException) {
    }

    expect($post->fresh()->status)->toBe(PostStatus::Published)
        ->and(MediaAsset::query()->findOrFail($post->image_asset_id)->disk)->toBe('public')
        ->and(Storage::disk('public')->exists('media/post-images/2026/11/pic.jpg'))->toBeTrue();
});

it('hides the post and leaves the picture to the daily sweep when its files cannot be moved', function () {
    $post = postWithPublicFiles('published');
    MediaAsset::saving(fn (MediaAsset $asset) => $asset->isDirty('disk') ? throw new RuntimeException('The database went away.') : null);

    app(HidePostAction::class)->handle($this->admin, $post, 'Reported.');

    expect($post->fresh()->status)->toBe(PostStatus::Hidden)
        ->and(MediaAsset::query()->findOrFail($post->image_asset_id)->disk)->toBe('public');
});

it('shows moderators a withdrawn picture at an address only they reach, and nobody else', function () {
    $post = postWithPublicFiles('published');
    app(HidePostAction::class)->handle($this->admin, $post, 'Reported.');
    $asset = MediaAsset::query()->findOrFail($post->image_asset_id);
    $url = route('moderation.withdrawn-media', ['path' => $asset->path]);

    $this->actingAs(User::factory()->moderator()->create())->get($url)
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertStreamedContent('master');

    $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
    auth()->logout();
    $this->get($url)->assertRedirect(route('login'));
});

it('serves moderators nothing but a withdrawn file a media row names', function (string $path) {
    Storage::disk((string) config('media.disks.private'))->put('media/withdrawn/stray.jpg', 'stray');
    Storage::disk((string) config('media.disks.private'))->put('media/originals/video.mp4', 'original');

    $this->actingAs($this->admin)->get('/moderation/withdrawn-media/'.$path)->assertNotFound();
})->with([
    'a file no row names' => ['media/withdrawn/stray.jpg'],
    'a private file outside the withdrawn directory' => ['media/originals/video.mp4'],
    'a path climbing out' => ['media/withdrawn/../originals/video.mp4'],
]);

it('gives moderation pages the moderators\' address for a withdrawn picture, and the public one otherwise', function () {
    $hidden = postWithPublicFiles('published');
    app(HidePostAction::class)->handle($this->admin, $hidden, 'Reported.');
    $hidden = $hidden->fresh()->load('imageAsset.variants');
    $published = Post::factory()->published()->withImage('media/post-images/2026/11/live.jpg')->create()->load('imageAsset.variants');
    $presenter = app(PostImagePresenter::class);

    expect($presenter->url($hidden))->toBeNull()
        ->and($presenter->forModeration()->url($hidden))->toBe(route('moderation.withdrawn-media', ['path' => $hidden->imageAsset->path]))
        ->and($presenter->forModeration()->url($published))->toBe($presenter->url($published))
        ->and($presenter->forModeration()->url($published))->toContain('/storage/media/post-images/2026/11/live.jpg');
});
