<?php

use App\Actions\Moderation\ErasePostAction;
use App\Enums\MediaStatus;
use App\Enums\MediaVisibility;
use App\Enums\ModerationActionType;
use App\Enums\PostStatus;
use App\Exceptions\Moderation\CannotEraseException;
use App\Models\Comment;
use App\Models\GameRoundOption;
use App\Models\MediaAsset;
use App\Models\MediaErasure;
use App\Models\MediaVariant;
use App\Models\ModerationLog;
use App\Models\Post;
use App\Models\PostVote;
use App\Models\Report;
use App\Models\User;
use App\Queries\Posts\ErasurePlanQuery;
use App\Services\Media\Exceptions\ErasedImageException;
use App\Services\Media\Exceptions\ErasedVideoException;
use App\Services\Media\MediaLifecycleService;
use App\Services\Media\MediaLocation;
use App\Services\Media\MediaStorage;
use App\Services\Media\MediaStoreRequest;
use App\Services\Media\MediaVariantWriter;
use App\Support\Media\ImageUploadStorer;
use App\Support\Media\VideoUploadStorer;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;

/*
 * Erasing a post for good, with its files and every copy of them, at once and whatever holds other removals back
 * (docs/architecture/moderation-content-lifecycle.md, "Erasing everywhere").
 */

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');
    $this->admin = User::factory()->admin()->create();
});

/** A published post with a stored picture and one variant of it. */
function postWithPicture(string $bytes = 'a private photo', array $asset = []): Post
{
    $picture = createReadyPostAsset(path: 'media/post-images/'.fake()->uuid().'.jpg', masterBytes: $bytes);
    $picture->forceFill(['checksum_sha256' => hash('sha256', $bytes), 'original_filename' => 'me-at-home.jpg', 'metadata' => ['origin' => 'https://example.test'], ...$asset])->save();
    $variant = MediaVariant::factory()->create(['media_asset_id' => $picture->id, 'disk' => 'public', 'path' => str_replace('.jpg', '/640.webp', $picture->path)]);
    Storage::disk('public')->put($variant->path, 'smaller');

    return Post::factory()->published()->create(['image_asset_id' => $picture->id]);
}

function erase(User $admin, Post $post, string $reason = 'Asked by the person shown'): bool
{
    return app(ErasePostAction::class)->handle($admin, (int) $post->id, $reason, app(ErasurePlanQuery::class)->forPost($post)->signature());
}

it('erases the post, its files and all it gathered at once, and keeps who, when, why and a fingerprint', function () {
    $post = postWithPicture();
    $asset = $post->imageAsset;
    $files = [$asset->path, $asset->variants->sole()->path];
    Comment::factory()->create(['post_id' => $post->id]);
    PostVote::factory()->create(['post_id' => $post->id]);
    // What holds every other purge back.
    reportOn($post);
    $post->update(['needs_review' => true]);

    expect(erase($this->admin, $post))->toBeTrue();

    expect(Post::withTrashed()->find($post->id))->toBeNull()
        ->and(Comment::withTrashed()->count() + PostVote::query()->count() + Report::query()->count())->toBe(0);
    foreach ($files as $file) {
        Storage::disk('public')->assertMissing($file);
    }

    expect(ModerationLog::query()->sole())
        ->action->toBe(ModerationActionType::ErasePost)
        ->moderator_id->toBe($this->admin->id)
        ->target_id->toBe($post->id)
        ->reason->toBe('Asked by the person shown')
        ->metadata->toBe(['post_ids' => [$post->id], 'media_asset_ids' => [$asset->id], 'avatars_removed_of' => []]);

    $erasure = MediaErasure::query()->sole();
    expect($erasure->checksum_sha256)->toBe(hash('sha256', 'a private photo'))
        ->and($erasure->finished_at)->not->toBeNull()
        ->and($erasure->moderation_log_id)->toBe(ModerationLog::query()->sole()->id);

    // The row a game may still name says nothing of what it was.
    expect(MediaAsset::withTrashed()->find($asset->id))
        ->trashed()->toBeTrue()
        ->visibility->toBe(MediaVisibility::Private)
        ->original_filename->toBeNull()
        ->metadata->toHaveKeys(['files_removed_at'])->not->toHaveKey('origin')
        ->variants->toHaveCount(0);
});

it('takes every copy of the picture with it: other posts, deleted ones and avatars', function () {
    $post = postWithPicture('one photo');
    $again = postWithPicture('one photo');
    // Stored as another file, uploaded as the same one.
    $reencoded = postWithPicture('stored differently', ['source_sha256' => hash('sha256', 'one photo')]);
    $deleted = postWithPicture('one photo');
    $deleted->update(['status' => PostStatus::Deleted, 'deleted_from_status' => PostStatus::Published]);
    $deleted->delete();
    $face = createReadyPostAsset(path: 'media/avatars/face.jpg', masterBytes: 'one photo');
    $face->update(['checksum_sha256' => hash('sha256', 'one photo')]);
    $member = User::factory()->create(['avatar_asset_id' => $face->id]);
    $other = postWithPicture('another photo');

    expect(erase($this->admin, $post))->toBeTrue()
        ->and(Post::withTrashed()->pluck('id')->all())->toBe([$other->id])
        ->and($member->fresh()->avatar_asset_id)->toBeNull()
        ->and(MediaErasure::query()->count())->toBe(5)
        ->and(Storage::disk('public')->allFiles())->toEqualCanonicalizing([$other->imageAsset->path, $other->imageAsset->variants->sole()->path]);
});

it('erases a post in any state: hidden, its picture off the public disk, and one with no picture', function () {
    $hidden = postWithPicture();
    $hidden->update(['status' => PostStatus::Hidden]);
    app(MediaLifecycleService::class)->withdraw($hidden->imageAsset);
    $asset = $hidden->imageAsset->fresh('variants');
    // A public copy a failed move left behind.
    $left = substr($asset->path, strlen(MediaLifecycleService::WITHDRAWN_DIRECTORY.'/'));
    Storage::disk('public')->put($left, 'a private photo');

    expect(erase($this->admin, $hidden))->toBeTrue()
        ->and([...Storage::disk('local')->allFiles(), ...Storage::disk('public')->allFiles()])->toBe([]);

    $plain = Post::factory()->published()->create(['image_asset_id' => null]);
    expect(erase($this->admin, $plain))->toBeTrue()->and(Post::withTrashed()->count())->toBe(0);
});

it('leaves a game that shows an uploaded picture its row, and the picture missing', function () {
    $post = postWithPicture('in a game');
    $uploaded = createReadyPostAsset(path: 'media/post-images/game.jpg', masterBytes: 'in a game');
    $uploaded->update(['checksum_sha256' => hash('sha256', 'in a game')]);
    $option = GameRoundOption::factory()->upload()->create(['asset_id' => $uploaded->id]);

    erase($this->admin, $post);

    expect($option->fresh()->asset_id)->toBe($uploaded->id)
        ->and($option->fresh()->asset->trashed())->toBeTrue();
    Storage::disk('public')->assertMissing('media/post-images/game.jpg');
});

it('refuses the same file uploaded again, as it was uploaded and as the site gave it out', function () {
    $bytes = jpegMarkerBytes(1200, 800);
    $upload = fn (string $contents) => app(ImageUploadStorer::class)->store(UploadedFile::fake()->createWithContent('photo.jpg', $contents), MediaStoreRequest::forPostImage(1));
    $stored = $upload($bytes);
    $asset = createReadyPostAsset(path: $stored->path, masterBytes: Storage::disk('public')->get($stored->path));
    $asset->update(['checksum_sha256' => $stored->checksumSha256, 'source_sha256' => $stored->sourceSha256]);
    $served = Storage::disk('public')->get($stored->path);

    erase($this->admin, Post::factory()->published()->create(['image_asset_id' => $asset->id]));

    expect(fn () => $upload($bytes))->toThrow(ErasedImageException::class)
        ->and(fn () => $upload($served))->toThrow(ErasedImageException::class)
        ->and(Storage::disk('public')->allFiles())->toBe([])
        ->and($upload(solidCornerBlockJpeg(1200, 800, 0, 0, 100, 100)))->not->toBeNull();

    bindRecordingMediaToolRunner([acceptableFfprobeResult(), acceptableFfprobeResult()]);
    $clip = fakeVideoUpload();
    MediaErasure::query()->create(['media_asset_id' => 999, 'source_sha256' => hash_file('sha256', $clip->getRealPath()), 'files' => [], 'requested_at' => now(), 'finished_at' => now()]);
    expect(fn () => app(VideoUploadStorer::class)->store($clip, 1))->toThrow(ErasedVideoException::class);
});

it('finishes later what could not be deleted at once, and writes no variant of it meanwhile', function () {
    Exceptions::fake();
    $post = postWithPicture();
    $asset = $post->imageAsset;
    $real = app(MediaStorage::class);
    $storage = Mockery::mock(MediaStorage::class);
    $storage->shouldReceive('deleteIfExists')->once()->andThrow(new RuntimeException('no such disk'));
    app()->instance(MediaStorage::class, $storage);

    expect(erase($this->admin, $post))->toBeFalse()
        ->and(MediaErasure::query()->sole()->finished_at)->toBeNull()
        ->and(Post::withTrashed()->find($post->id))->toBeNull();

    app()->instance(MediaStorage::class, $real);
    app()->forgetInstance(MediaVariantWriter::class);
    expect(fn () => app(MediaVariantWriter::class)->write($asset, jpegMarkerBytes(960, 640), variantSpec()))->toThrow(ModelNotFoundException::class);

    $this->artisan('media:finish-erasures')->expectsOutputToContain('Finished 1 erasures; 0 still have files')->assertSuccessful();
    expect($real->exists(new MediaLocation('public', $asset->path)))->toBeFalse()
        ->and(MediaErasure::query()->sole()->finished_at)->not->toBeNull();
    $this->artisan('media:finish-erasures')->expectsOutputToContain('Finished 0 erasures')->assertSuccessful();
});

it('erases nothing without a right, a reason, the plan that was confirmed, or files at rest', function (Closure $given, string $refusal) {
    $post = postWithPicture();
    $signature = app(ErasurePlanQuery::class)->forPost($post)->signature();
    [$who, $reason, $signature] = $given($this->admin, $post, $signature);

    expect(fn () => app(ErasePostAction::class)->handle($who, (int) $post->id, $reason, $signature))->toThrow(CannotEraseException::class, $refusal)
        ->and($post->fresh())->not->toBeNull()
        ->and(MediaErasure::query()->count() + ModerationLog::query()->count())->toBe(0);
    Storage::disk('public')->assertExists($post->imageAsset->path);
})->with([
    'a moderator' => [fn ($admin, $post, $signature) => [User::factory()->moderator()->create(), 'why', $signature], 'Only an administrator'],
    'no reason' => [fn ($admin, $post, $signature) => [$admin, " \u{200B} ", $signature], 'requires an internal reason'],
    'another post shows it since' => [function ($admin, $post, $signature) {
        postWithPicture();

        return [$admin, 'why', $signature];
    }, 'has changed since'],
    'a video being made' => [function ($admin, $post, $signature) {
        $post->imageAsset->update(['status' => MediaStatus::Processing]);

        return [$admin, 'why', $signature];
    }, 'being processed right now'],
]);

it('stops at so many files a day, whoever asks', function () {
    foreach (range(1, ErasePostAction::DAILY_LIMIT) as $number) {
        MediaErasure::query()->create(['media_asset_id' => 1_000 + $number, 'files' => [], 'requested_at' => now()->subHours(2)]);
    }

    $post = postWithPicture();
    expect(fn () => erase($this->admin, $post))->toThrow(CannotEraseException::class, 'No more than 50');

    $this->travel(23)->hours();
    expect(erase($this->admin, $post))->toBeTrue();
});
