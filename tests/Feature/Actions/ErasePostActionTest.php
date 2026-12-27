<?php

use App\Actions\Follows\NotifyFollowersAboutNewPostAction;
use App\Actions\Moderation\ErasePostAction;
use App\Enums\MediaStatus;
use App\Enums\MediaVariantName;
use App\Enums\MediaVisibility;
use App\Enums\ModerationActionType;
use App\Enums\PostStatus;
use App\Exceptions\Moderation\CannotEraseException;
use App\Models\Comment;
use App\Models\Follow;
use App\Models\GameRoundOption;
use App\Models\MediaAsset;
use App\Models\MediaErasure;
use App\Models\MediaErasureFingerprint;
use App\Models\MediaVariant;
use App\Models\ModerationLog;
use App\Models\Post;
use App\Models\PostVote;
use App\Models\Report;
use App\Models\StudioPlan;
use App\Models\StudioPlanDiscussionGeneration;
use App\Models\StudioPlanImageAnalysis;
use App\Models\StudioPlanTextGeneration;
use App\Models\User;
use App\Notifications\FollowedAuthorPostedNotification;
use App\Queries\Posts\ErasurePlanQuery;
use App\Services\Media\Exceptions\ErasedImageException;
use App\Services\Media\Exceptions\ErasedVideoException;
use App\Services\Media\MediaAuditService;
use App\Services\Media\MediaEraser;
use App\Services\Media\MediaLifecycleService;
use App\Services\Media\MediaLocation;
use App\Services\Media\MediaStorage;
use App\Services\Media\MediaStoreRequest;
use App\Services\Media\MediaVariantWriter;
use App\Support\Media\ImageUploadStorer;
use App\Support\Media\VideoUploadStorer;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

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
    $variant = MediaVariant::factory()->create(['media_asset_id' => $picture->id, 'disk' => 'public', 'path' => str_replace('.jpg', '/640.webp', $picture->path), 'checksum_sha256' => hash('sha256', 'smaller '.$bytes)]);
    // Each picture's own size: two pictures never share one.
    Storage::disk('public')->put($variant->path, 'smaller '.$bytes);

    return Post::factory()->published()->create(['image_asset_id' => $picture->id]);
}

function erase(User $admin, Post $post, string $reason = 'Asked by the person shown'): bool
{
    return app(ErasePostAction::class)->handle($admin, (int) $post->id, $reason, app(ErasePostAction::class)->plan($post)->signature());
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
    // Its own and its size's.
    expect($erasure->fingerprints->pluck('sha256')->all())->toEqualCanonicalizing([hash('sha256', 'a private photo'), hash('sha256', 'smaller a private photo')])
        ->and($erasure->finished_at)->not->toBeNull()
        ->and($erasure->moderation_log_id)->toBe(ModerationLog::query()->sole()->id);

    // The row a game may still name says nothing of what it was.
    expect(MediaAsset::withTrashed()->find($asset->id))
        ->trashed()->toBeTrue()
        ->visibility->toBe(MediaVisibility::Private)
        ->original_filename->toBeNull()
        ->owner_user_id->toBeNull()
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
    MediaErasure::query()->create(['media_asset_id' => 999, 'files' => [], 'requested_at' => now(), 'finished_at' => now()])
        ->fingerprints()->create(['sha256' => hash_file('sha256', $clip->getRealPath())]);
    expect(fn () => app(VideoUploadStorer::class)->store($clip, 1))->toThrow(ErasedVideoException::class);
});

it('finishes later what could not be deleted at once, and writes no variant of it meanwhile', function () {
    Exceptions::fake();
    $post = postWithPicture();
    $asset = $post->imageAsset;
    $real = app(MediaStorage::class);
    $storage = Mockery::mock(MediaStorage::class);
    $storage->shouldReceive('deleteIfExists')->atLeast()->once()->andThrow(new RuntimeException('no such disk'));
    $storage->shouldReceive('allFiles')->andReturn([]);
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

it('stops at so many erasures a day, posts without a picture among them, and never at a picture with many copies', function () {
    foreach (range(1, ErasePostAction::DAILY_LIMIT) as $number) {
        ModerationLog::query()->create(['moderator_id' => $this->admin->id, 'action' => ModerationActionType::ErasePost, 'target_type' => Post::class, 'target_id' => $number, 'reason' => 'why', 'metadata' => []]);
    }

    $post = Post::factory()->published()->create(['image_asset_id' => null]);
    expect(fn () => erase($this->admin, $post))->toThrow(CannotEraseException::class, 'No more than 50 erasures');

    $this->travel(25)->hours();
    foreach (range(1, ErasePostAction::DAILY_LIMIT + 1) as $number) {
        $copy = postWithPicture('one photo');
    }
    expect(erase($this->admin, $copy))->toBeTrue()->and(MediaErasure::query()->count())->toBe(ErasePostAction::DAILY_LIMIT + 1);
});

it('refuses a picture saved from the page, and finds the posts made of one', function () {
    $post = postWithPicture('the original');
    $size = 'smaller the original';
    // Someone saved the size the page shows and posted it.
    $again = postWithPicture('encoded once more', ['source_sha256' => hash('sha256', $size)]);
    // And a copy of that copy, which shares nothing with the first.
    $third = postWithPicture('encoded once more', ['source_sha256' => hash('sha256', 'another upload')]);

    expect(app(ErasePostAction::class)->plan($post)->postIds)->toBe([$post->id, $again->id, $third->id])
        ->and(app(ErasePostAction::class)->plan($third)->postIds)->toBe([$post->id, $again->id, $third->id]);

    erase($this->admin, $post);

    expect(MediaErasureFingerprint::isErased([hash('sha256', $size)]))->toBeTrue()
        ->and(MediaErasureFingerprint::isErased([hash('sha256', 'another upload')]))->toBeTrue()
        ->and(MediaErasureFingerprint::isErased([hash('sha256', 'something else'), null]))->toBeFalse()
        ->and(MediaErasureFingerprint::isErased([null]))->toBeFalse();
});

it('reads the fingerprints of a picture stored before they were recorded, so its copies are found and it is refused', function () {
    $post = postWithPicture('an old photo', ['checksum_sha256' => null]);
    $post->imageAsset->variants()->update(['checksum_sha256' => null]);
    $copy = postWithPicture('an old photo');

    expect(app(ErasePostAction::class)->plan($post)->postIds)->toBe([$post->id, $copy->id]);
    erase($this->admin, $post);
    expect(MediaErasureFingerprint::isErased([hash('sha256', 'an old photo')]))->toBeTrue()
        ->and(MediaErasureFingerprint::isErased([hash('sha256', 'smaller an old photo')]))->toBeTrue();
});

it('reads a copy’s sizes too where they were not recorded, and follows them to the next copy', function () {
    $post = postWithPicture('a photo');
    $copy = postWithPicture('encoded once more', ['source_sha256' => hash('sha256', 'a photo')]);
    $copy->imageAsset->variants()->update(['checksum_sha256' => null]);
    $third = postWithPicture('yet another', ['source_sha256' => hash('sha256', 'smaller encoded once more')]);

    expect(app(ErasePostAction::class)->plan($post)->postIds)->toBe([$post->id, $copy->id, $third->id]);
    erase($this->admin, $post);
    expect(MediaErasureFingerprint::isErased([hash('sha256', 'smaller encoded once more')]))->toBeTrue();
});

it('forgets the post where its words are kept outside it: notifications and Content Studio', function () {
    $post = postWithPicture();
    $post->update(['title' => 'Jane Doe, 12 Oak Street']);
    $follower = User::factory()->create();
    $follower->notify(new FollowedAuthorPostedNotification($post, $post->user));
    $follower->notify(new FollowedAuthorPostedNotification($other = postWithPicture('another'), $other->user));
    $plan = StudioPlan::factory()->create(['title' => 'Jane Doe, 12 Oak Street', 'description' => 'At home']);
    $plan->forceFill(['image_asset_id' => $post->image_asset_id])->save();
    StudioPlanImageAnalysis::factory()->create(['studio_plan_id' => $plan->id]);

    erase($this->admin, $post);

    expect($follower->notifications()->get()->pluck('data.post_id')->all())->toBe([$other->id])
        ->and($plan->fresh())->title->toBeNull()->description->toBeNull()
        ->and(StudioPlanImageAnalysis::query()->count())->toBe(0);
});

it('forgets what Content Studio wrote of the photo for a plan that has another by now', function () {
    $post = postWithPicture();
    [$plan, $other] = StudioPlan::factory()->count(2)->create(['title' => 'Another photo’s']);
    $of = fn (int $assetId): array => ['studio_plan_id' => $plan->id, 'source_image_asset_id' => $assetId];
    $kept = StudioPlanImageAnalysis::factory()->create(['studio_plan_id' => $other->id, 'source_image_asset_id' => postWithPicture('another')->image_asset_id]);
    StudioPlanImageAnalysis::factory()->create($of((int) $post->image_asset_id));
    StudioPlanTextGeneration::factory()->create($of((int) $post->image_asset_id));
    StudioPlanDiscussionGeneration::factory()->create($of((int) $post->image_asset_id));

    erase($this->admin, $post);

    expect(StudioPlanImageAnalysis::query()->pluck('id')->all())->toBe([$kept->id])
        ->and(StudioPlanTextGeneration::query()->count())->toBe(0)
        ->and(StudioPlanDiscussionGeneration::query()->count())->toBe(0)
        ->and($plan->fresh()->title)->toBe('Another photo’s');
});

it('takes back a notice that was still being sent as the post went', function () {
    $post = postWithPicture();
    $post->update(['title' => 'Jane Doe, 12 Oak Street']);
    $loaded = $post->fresh();
    $author = $post->user;
    $follower = User::factory()->create();
    erase($this->admin, $post);
    $follower->notify(new FollowedAuthorPostedNotification($loaded, $author));

    $this->artisan('media:finish-erasures')->assertSuccessful();
    expect($follower->notifications()->count())->toBe(0);

    // And a sending that begins after it tells nobody.
    Follow::factory()->create(['follower_id' => $follower->id, 'author_id' => $author->id]);
    app(NotifyFollowersAboutNewPostAction::class)->handle($loaded);
    expect($follower->notifications()->count())->toBe(0);
});

it('refuses a size that was written while the picture was being erased, too', function () {
    $post = postWithPicture();
    $asset = $post->imageAsset;
    $eraser = app(MediaEraser::class);
    $erasure = DB::transaction(fn () => $eraser->record($asset->fresh(), null));
    $late = MediaVariant::factory()->named(MediaVariantName::OpenGraph)->create(['media_asset_id' => $asset->id, 'disk' => 'public', 'path' => 'media/post-images/late.jpg', 'checksum_sha256' => hash('sha256', 'late')]);
    Storage::disk('public')->put($late->path, 'late');

    expect($eraser->finish($erasure))->toBeTrue()
        ->and(MediaErasureFingerprint::isErased([hash('sha256', 'late')]))->toBeTrue();
});

it('plans nothing while a file of it is being moved, and asks again for a use that joined it since', function () {
    $post = postWithPicture();
    $held = MediaLifecycleService::assetFilesLock((int) $post->image_asset_id);
    $held->get();
    expect(fn () => app(ErasePostAction::class)->plan($post))->toThrow(CannotEraseException::class, 'being processed right now');
    $held->release();

    $confirmed = app(ErasePostAction::class)->plan($post)->signature();
    StudioPlan::factory()->create()->forceFill(['image_asset_id' => $post->image_asset_id])->save();
    expect(fn () => app(ErasePostAction::class)->handle($this->admin, (int) $post->id, 'A complaint', $confirmed))->toThrow(CannotEraseException::class, 'has changed since you opened it')
        ->and($post->fresh())->not->toBeNull();
});

it('deletes what a variant job or a moderator’s hiding wrote after the files were counted', function () {
    $post = postWithPicture();
    $asset = $post->imageAsset;
    $eraser = app(MediaEraser::class);
    $erasure = DB::transaction(fn () => $eraser->record($asset->fresh(), null));

    // Under way when it was erased: one more size, and the picture moved to the private disk.
    $late = MediaVariant::factory()->named(MediaVariantName::OpenGraph)->create(['media_asset_id' => $asset->id, 'disk' => 'public', 'path' => 'media/post-images/late.jpg']);
    Storage::disk('public')->put($late->path, 'late');
    $withdrawn = MediaLifecycleService::WITHDRAWN_DIRECTORY.'/'.$asset->path;
    Storage::disk('public')->move($asset->path, 'moved') && Storage::disk('public')->delete('moved');
    Storage::disk('local')->put($withdrawn, 'a private photo');
    MediaAsset::withTrashed()->whereKey($asset->id)->update(['disk' => 'local', 'path' => $withdrawn]);

    expect($eraser->finish($erasure))->toBeTrue()
        ->and([...Storage::disk('public')->allFiles(), ...Storage::disk('local')->allFiles()])->toBe([])
        ->and(MediaVariant::query()->count())->toBe(0);
});

it('erases a size replaced before and not deleted then, which no row names any more', function () {
    $post = postWithPicture();
    $left = Str::beforeLast($post->imageAsset->path, '.').'/post_feed_640-0a0a0a0a0a0a.webp';
    Storage::disk('public')->put($left, 'the size before it');
    Storage::disk('local')->put(MediaLifecycleService::WITHDRAWN_DIRECTORY.'/'.$left, 'hidden once');

    expect(erase($this->admin, $post))->toBeTrue()
        ->and([...Storage::disk('public')->allFiles(), ...Storage::disk('local')->allFiles()])->toBe([]);
});

it('leaves nothing for the audit to find', function () {
    $uploaded = postWithPicture('in a game')->imageAsset;
    GameRoundOption::factory()->upload()->create(['asset_id' => $uploaded->id]);
    $post = Post::query()->where('image_asset_id', $uploaded->id)->sole();

    erase($this->admin, $post);

    $this->artisan('media:audit')
        ->expectsOutputToContain('Variants with a missing physical file: 0')
        ->assertExitCode(0);
    expect(app(MediaAuditService::class)->run()->releasedButReferenced)->toBe(0);

    // The game lets go of it: its row is purged like any other's, and the audit counts it so.
    GameRoundOption::query()->delete();
    $this->travel(1)->years();
    expect(app(MediaAuditService::class)->run()->purgeableAssets)->toBe(1);
});
