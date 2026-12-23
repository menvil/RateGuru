<?php

use App\Actions\Posts\DeletePostAction;
use App\Actions\Posts\RestoreDeletedPostAction;
use App\Enums\MediaVisibility;
use App\Enums\PostStatus;
use App\Jobs\ReconcilePostPictureJob;
use App\Models\MediaAsset;
use App\Models\MediaVariant;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Services\Media\MediaLifecycleService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/*
 * A picture leaves the site with the post its author deletes: its address
 * stops answering at once, it comes back with the post, and its files go with
 * the post once nobody can bring it back.
 */

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');
});

/** A published post whose picture and one size of it are on the public disk. */
function postWithPictureToDelete(PostStatus $status = PostStatus::Published): Post
{
    $asset = createReadyPostAsset(path: 'media/post-images/2026/12/pic.jpg', masterBytes: 'master');
    $variant = MediaVariant::factory()->create(['media_asset_id' => $asset->id, 'disk' => 'public', 'path' => 'media/post-images/2026/12/pic/640.webp']);
    Storage::disk('public')->put($variant->path, 'smaller');

    return Post::factory()->create(['image_asset_id' => $asset->id, 'status' => $status, 'published_at' => $status === PostStatus::Published ? now() : null]);
}

it('closes the picture’s address as its author deletes the post, and opens it again with the post', function (PostStatus $status) {
    $post = postWithPictureToDelete($status);
    $before = Storage::disk('public')->allFiles();

    app(DeletePostAction::class)->handle($post->user, $post);

    expect(Storage::disk('public')->allFiles())->toBe([])
        ->and($post->imageAsset->fresh()->only('disk', 'visibility'))->toBe(['disk' => 'local', 'visibility' => MediaVisibility::Private]);

    app(RestoreDeletedPostAction::class)->handle($post->user, $post);

    expect(Storage::disk('public')->allFiles())->toBe($before)
        ->and(Storage::disk('local')->allFiles())->toBe([])
        ->and($post->fresh()->status)->toBe($status);
})->with([PostStatus::Published, PostStatus::Pending]);

it('leaves the picture where it is while another post shows it', function () {
    $post = postWithPictureToDelete();
    Post::factory()->published()->create(['image_asset_id' => $post->image_asset_id]);
    $before = Storage::disk('public')->allFiles();

    app(DeletePostAction::class)->handle($post->user, $post);

    expect(Storage::disk('public')->allFiles())->toBe($before);
});

it('leaves a picture that did not move to the daily sweep, either way', function () {
    $post = postWithPictureToDelete(PostStatus::Pending);
    $before = Storage::disk('public')->allFiles();
    Queue::fake([ReconcilePostPictureJob::class]);

    app(DeletePostAction::class)->handle($post->user, $post);
    Queue::assertPushed(ReconcilePostPictureJob::class, 1);
    $this->artisan('media:withdraw-removed')->assertSuccessful();
    expect(Storage::disk('public')->allFiles())->toBe([]);

    app(RestoreDeletedPostAction::class)->handle($post->user, $post);
    $this->artisan('media:withdraw-removed')->assertSuccessful();
    expect(Storage::disk('public')->allFiles())->toBe($before);
});

it('keeps the files for as long as the post can come back, 21 days, and deletes them with it', function () {
    $post = postWithPictureToDelete();
    $asset = $post->imageAsset;
    app(DeletePostAction::class)->handle($post->user, $post);

    $this->travel(20)->days();
    $this->artisan('posts:purge')->assertSuccessful();
    expect(Storage::disk('local')->allFiles())->toHaveCount(2)
        ->and($post->fresh()->isAuthorRestorable())->toBeTrue();

    $this->travel(1)->days();
    $this->artisan('posts:purge')->assertSuccessful();
    expect(Post::withTrashed()->find($post->id))->toBeNull()
        ->and(MediaAsset::withTrashed()->find($asset->id))->toBeNull()
        ->and([...Storage::disk('public')->allFiles(), ...Storage::disk('local')->allFiles()])->toBe([]);
});

it('shows a moderator the picture of a deleted post at an address only they reach', function () {
    $post = postWithPictureToDelete();
    app(DeletePostAction::class)->handle($post->user, $post);

    expect($post->imageAsset->fresh()->path)->toStartWith(MediaLifecycleService::WITHDRAWN_DIRECTORY.'/');
});

it('says the new term on the English privacy page where it is as shipped, once, and keeps its translations', function () {
    $migration = require database_path('migrations/2026_12_23_110000_say_how_soon_deleted_posts_are_removed_on_the_privacy_page.php');
    $migration->up();
    ProjectSettings::factory()->create(['static_pages' => ['privacy' => [
        'en' => ['title' => 'Privacy', 'content' => "Before.\n- **Posts and comments you delete:** removed after 30 days.\nAfter."],
        'de' => ['title' => 'Datenschutz', 'content' => 'Übersetzt.'],
    ]]]);

    $migration->up();
    $migration->up();

    $pages = ProjectSettings::query()->sole()->static_pages;
    expect($pages['privacy']['en']['content'])->toBe("Before.\n- **Posts and comments you delete:** gone from the site at once, removed for good after 21 days. A comment others replied to is kept, unseen, for as long as the replies are, and what was reported until the report is closed.\nAfter.")
        ->and($pages['privacy']['de']['content'])->toBe('Übersetzt.')
        ->and(config('static-pages.defaults.privacy.en.content'))->toContain('removed for good after '.config('posts.author_delete_retention_days').' days');
});

it('leaves the line of a privacy page the project rewrote, and says in the log what it is to say', function () {
    Log::spy();
    $rewritten = 'We remove deleted posts after a month.';
    ProjectSettings::factory()->create(['static_pages' => ['privacy' => ['en' => ['title' => 'Privacy', 'content' => $rewritten]]]]);

    (require database_path('migrations/2026_12_23_110000_say_how_soon_deleted_posts_are_removed_on_the_privacy_page.php'))->up();

    expect(ProjectSettings::query()->sole()->static_pages['privacy']['en']['content'])->toBe($rewritten);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $said): bool => str_contains($said, 'It is 21 days now'));
});
