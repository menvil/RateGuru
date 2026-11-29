<?php

use App\Actions\Moderation\FinalizePostRemovalAction;
use App\Enums\MediaVariantName;
use App\Enums\MediaVisibility;
use App\Enums\StudioPlanStatus;
use App\Models\MediaAsset;
use App\Models\MediaVariant;
use App\Models\Post;
use App\Models\StudioPlan;
use App\Models\User;
use App\Services\Media\MediaLifecycleService;
use Illuminate\Support\Facades\Storage;

/*
 * Once a moderator finalises a post's removal, its picture leaves the public
 * disk: its address stops answering at once, the files and rows moved to the
 * private disk and kept until the post is purged — unless something else
 * still shows the picture.
 */

beforeEach(function () {
    Storage::fake('public');
    Storage::fake((string) config('media.disks.private'));
    $this->admin = User::factory()->admin()->create();
});

/** A hidden post whose picture and one variant are on the public disk. */
function hiddenPostWithFiles(): Post
{
    $post = Post::factory()->hidden()->withImage('media/post-images/2026/11/pic.jpg')->create();
    $asset = MediaAsset::query()->findOrFail($post->image_asset_id);
    MediaVariant::factory()->create(['media_asset_id' => $asset->id, 'name' => MediaVariantName::cases()[0], 'disk' => 'public', 'path' => 'media/post-images/2026/11/pic-feed.jpg']);
    Storage::disk('public')->put('media/post-images/2026/11/pic.jpg', 'master');
    Storage::disk('public')->put('media/post-images/2026/11/pic-feed.jpg', 'variant');

    return $post;
}

it('takes a finalised post’s picture and its variants off the public disk, moving the rows with them', function () {
    $post = hiddenPostWithFiles();
    $private = (string) config('media.disks.private');

    app(FinalizePostRemovalAction::class)->handle($this->admin, $post, 'Copyright claim.');

    $asset = MediaAsset::query()->with('variants')->findOrFail($post->image_asset_id);

    expect(Storage::disk('public')->exists('media/post-images/2026/11/pic.jpg'))->toBeFalse()
        ->and(Storage::disk('public')->exists('media/post-images/2026/11/pic-feed.jpg'))->toBeFalse()
        ->and([$asset->disk, $asset->path, $asset->visibility])->toBe([$private, MediaLifecycleService::WITHDRAWN_DIRECTORY.'/media/post-images/2026/11/pic.jpg', MediaVisibility::Private])
        ->and(Storage::disk($private)->get($asset->path))->toBe('master')
        ->and([$asset->variants[0]->disk, $asset->variants[0]->path])->toBe([$private, MediaLifecycleService::WITHDRAWN_DIRECTORY.'/media/post-images/2026/11/pic-feed.jpg'])
        ->and(Storage::disk($private)->get($asset->variants[0]->path))->toBe('variant')
        // Kept, not deleted: the post's purge deletes it.
        ->and($asset->trashed())->toBeFalse();
});

it('leaves a picture another post still shows where it is', function () {
    $post = hiddenPostWithFiles();
    Post::factory()->published()->create(['image_asset_id' => $post->image_asset_id]);

    app(FinalizePostRemovalAction::class)->handle($this->admin, $post, 'Spam.');

    expect(MediaAsset::query()->findOrFail($post->image_asset_id)->disk)->toBe('public')
        ->and(Storage::disk('public')->exists('media/post-images/2026/11/pic.jpg'))->toBeTrue();
});

it('finalises the removal and leaves the picture as it was when its files cannot be moved', function () {
    $post = hiddenPostWithFiles();
    MediaAsset::saving(fn (MediaAsset $asset) => $asset->isDirty('disk') ? throw new RuntimeException('The database went away.') : null);

    app(FinalizePostRemovalAction::class)->handle($this->admin, $post, 'Spam.');

    expect($post->fresh()->moderation_removed_at)->not->toBeNull()
        ->and(MediaAsset::query()->findOrFail($post->image_asset_id)->disk)->toBe('public');
});

it('puts back nothing it copied when the rows cannot follow, and moves nothing', function () {
    $post = hiddenPostWithFiles();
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
    $post = hiddenPostWithFiles();
    StudioPlan::factory()->create(['status' => $status, 'image_asset_id' => $post->image_asset_id]);

    app(FinalizePostRemovalAction::class)->handle($this->admin, $post, 'Copyright claim.');

    expect(MediaAsset::query()->findOrFail($post->image_asset_id)->disk)->toBe($disk === 'private' ? (string) config('media.disks.private') : 'public');
})->with([
    'completed: its post made' => [StudioPlanStatus::Completed, 'private'],
    'cancelled' => [StudioPlanStatus::Cancelled, 'private'],
    'a draft still showing it' => [StudioPlanStatus::Draft, 'public'],
]);

it('takes off every day the pictures of finalised posts still on the public disk, and leaves the rest', function () {
    $finalised = hiddenPostWithFiles();
    $finalised->forceFill(['moderation_removed_at' => now()])->save();
    $hidden = Post::factory()->hidden()->withImage()->create();

    $this->artisan('media:withdraw-removed')->expectsOutputToContain('Moved 1 picture(s)')->assertSuccessful();

    expect(MediaAsset::query()->findOrFail($finalised->image_asset_id)->disk)->toBe((string) config('media.disks.private'))
        ->and(MediaAsset::query()->findOrFail($hidden->image_asset_id)->disk)->toBe('public');
});
