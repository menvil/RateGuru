<?php

use App\Enums\MediaStatus;
use App\Enums\MediaType;
use App\Enums\UserRole;
use App\Filament\Pages\MediaDiagnosticsPage;
use App\Jobs\GenerateMediaVariantsJob;
use App\Jobs\ImportVideoAssetJob;
use App\Jobs\RunMediaAuditJob;
use App\Livewire\Admin\FailedUploads;
use App\Livewire\Admin\MediaProcessing;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\StudioPlan;
use App\Models\User;
use App\Services\Media\MediaStorage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

/**
 * Media diagnostics' two blocks about uploads on their way: Processing, read
 * again on its own, and the videos and photos that failed.
 */
beforeEach(function () {
    Carbon::setTestNow('2026-12-30 12:00:00');
    Queue::fake();
    $this->actingAs(User::factory()->admin()->create());
});

/** @return list<string> a tile's value, badge and note, by its label, of the group asked for */
function processingTile(string $group, string $label): array
{
    $tiles = collect(Livewire::test(MediaProcessing::class)->viewData('groups'))->firstWhere('key', $group)['tiles'];
    $tile = collect($tiles)->firstWhere('label', $label);

    return [$tile['value'], $tile['badge']['label'] ?? '', $tile['note']];
}

it('shows both blocks on the page, and to nobody but an administrator', function (Closure $viewer, bool $sees) {
    $this->actingAs($viewer());

    foreach ([MediaProcessing::class, FailedUploads::class] as $block) {
        $sees ? Livewire::test($block)->assertOk() : Livewire::test($block)->assertForbidden();
    }

    if ($sees) {
        Livewire::test(MediaDiagnosticsPage::class)->assertSeeLivewire(MediaProcessing::class)->assertSeeLivewire(FailedUploads::class);
    }
})->with([
    'administrator' => [fn () => User::factory()->admin()->create(), true],
    'moderator' => [fn () => User::factory()->moderator()->create(), false],
    'member' => [fn () => User::factory()->create(), false],
]);

it('asks again on every request whether the viewer still may', function () {
    [, $asset] = draftVideoPost(User::factory()->create(), MediaStatus::Failed);
    $list = Livewire::test(FailedUploads::class);
    $block = Livewire::test(MediaProcessing::class);
    auth()->user()->forceFill(['role' => UserRole::Moderator])->save();

    $list->call('retry', $asset->id)->assertForbidden();
    $block->call('$refresh')->assertForbidden();
    expect($asset->refresh()->status)->toBe(MediaStatus::Failed);
});

it('says calmly that nothing waits or failed', function () {
    expect(processingTile('videos', 'In progress'))->toBe(['0', '', 'Nothing waits'])
        ->and(processingTile('videos', 'Stuck'))->toBe(['0', '', 'None waits longer than 3h'])
        ->and(processingTile('photos', 'Stuck'))->toBe(['0', '', 'None waits longer than 15m'])
        ->and(processingTile('videos', 'Ready in 24 h'))->toBe(['0', '', 'None yet'])
        ->and(processingTile('videos', 'Failed in 24 h'))->toBe(['0', '', 'None'])
        ->and(processingTile('videos', 'Usual time'))->toBe(['—', '', 'From upload to ready']);

    Livewire::test(MediaProcessing::class)->assertDontSeeHtml('href="#rg-admin-media-failed"');
    Livewire::test(FailedUploads::class)->assertSee('Nothing failed in the last 30 days.')->assertDontSee('Retry');
});

it('says what goes on, what is stuck and why things failed', function () {
    $video = fn (MediaStatus $status, int $minutesAgo, array $metadata = []) => MediaAsset::factory()->create([
        'media_type' => MediaType::Video, 'status' => $status, 'metadata' => $metadata, 'created_at' => now()->subMinutes($minutesAgo), 'updated_at' => now(),
    ]);
    $video(MediaStatus::Processing, 12);
    $video(MediaStatus::Processing, 14, ['processing_started_at' => '2026-12-30T11:50:00Z']);
    $video(MediaStatus::Processing, 200);
    $video(MediaStatus::Ready, 10, ['processed_at' => '2026-12-30T11:52:10Z']);
    $video(MediaStatus::Failed, 10, ['refused_at' => '2026-12-30T11:52:10Z']);
    MediaAsset::factory()->postImage()->create(['created_at' => now()->subMinutes(2)]);

    expect(processingTile('videos', 'In progress'))->toBe(['2', '', '1 being made · 1 waiting, the oldest 12 min'])
        ->and(processingTile('videos', 'Stuck'))->toBe(['1', 'Warning', 'The oldest waits 3 h 20 min'])
        ->and(processingTile('videos', 'Ready in 24 h'))->toBe(['1', '', 'The last one Today 11:52'])
        // Its author's to replace, not a fault here: no badge.
        ->and(processingTile('videos', 'Failed in 24 h'))->toBe(['1', '', '1 against the upload rules'])
        ->and(processingTile('videos', 'Usual time')[0])->toBe('2m 10s')
        ->and(processingTile('photos', 'In progress'))->toBe(['1', '', 'Waiting or being made, the oldest 2 min']);

    $video(MediaStatus::Failed, 10, ['import' => ['url' => 'https://videos.example/a.mp4']]);
    $video(MediaStatus::Failed, 10);
    expect(processingTile('videos', 'Failed in 24 h'))->toBe(['3', 'Failed', '1 not taken from a link · 1 not processed · 1 against the upload rules']);
});

it('has the list read again when the failures it counts change, and not before', function () {
    $block = Livewire::test(MediaProcessing::class)->assertNotDispatched('media-failures-changed');
    $block->call('$refresh')->assertNotDispatched('media-failures-changed');

    $first = MediaAsset::factory()->create(['media_type' => MediaType::Video, 'status' => MediaStatus::Failed]);
    $block->call('$refresh')->assertDispatched('media-failures-changed');
    $block->call('$refresh')->assertNotDispatched('media-failures-changed');

    // As many as before, and another one.
    Carbon::setTestNow(now()->addMinute());
    $first->delete();
    MediaAsset::factory()->create(['media_type' => MediaType::Video, 'status' => MediaStatus::Failed]);
    $block->call('$refresh')->assertDispatched('media-failures-changed');
});

it('lists what failed with what it is for, where it came from, and Retry only where it is of use', function () {
    $author = User::factory()->create(['username' => 'maria']);
    [$post, $linked] = draftVideoPost($author, MediaStatus::Failed, attributes: ['title' => 'Evening light']);
    $linked->forceFill(['processing_error' => 'The video could not be downloaded.', 'metadata' => ['import' => ['url' => 'https://www.tiktok.com/@a/video/1'], 'origin' => ['link' => 'https://www.tiktok.com/@a/video/1']]])->save();
    $refused = MediaAsset::factory()->create(['media_type' => MediaType::Animation, 'status' => MediaStatus::Failed, 'processing_error' => 'Too large.', 'metadata' => ['refused_at' => '2026-12-30T11:00:00Z'], 'owner_user_id' => $author->id]);
    $plan = StudioPlan::factory()->create(['image_asset_id' => $refused->id, 'title' => 'Morning']);
    insertFailedJobRow(RunMediaAuditJob::class, serialize(new RunMediaAuditJob), 'RuntimeException: the audit stopped');

    Livewire::test(FailedUploads::class)
        ->assertSeeInOrder(['Video', "#{$linked->id}"])
        ->assertSee("Draft post #{$post->id} “Evening light” by @maria")
        ->assertSeeHtml('href="https://www.tiktok.com/@a/video/1"')
        ->assertSee('tiktok.com')
        ->assertSee('The video could not be downloaded.')
        ->assertSeeHtml('wire:click="retry('.$linked->id.')" wire:loading.attr="disabled" wire:target="retryAll,retry"')
        ->assertSee("Content Studio plan #{$plan->id} “Morning”")
        ->assertSee('it needs another file')
        ->assertDontSeeHtml('wire:click="retry('.$refused->id.')"')
        ->assertSee('Media audit')
        ->assertSee('RuntimeException: the audit stopped')
        // One to try again: its own button is enough.
        ->assertDontSee('Retry all');
});

it('never shows an address that is no web page as a link', function () {
    MediaAsset::factory()->create(['media_type' => MediaType::Video, 'status' => MediaStatus::Failed, 'metadata' => ['origin' => ['link' => 'javascript:alert(1)//example.com']]]);

    Livewire::test(FailedUploads::class)->assertSee('Video')->assertDontSee('javascript:');
});

it('tries one again, and says so to the block that counts them', function () {
    [, $asset] = draftVideoPost(User::factory()->create(), MediaStatus::Failed);
    $asset->forceFill(['metadata' => ['import' => ['url' => 'https://videos.example/a.mp4']]])->save();

    $list = Livewire::test(FailedUploads::class)
        ->call('retry', $asset->id)
        ->assertDispatched('media-upload-retried')
        ->assertDispatched('rg-admin-toast', message: "Upload #{$asset->id} is being tried again", tone: 'success')
        ->assertDontSee("#{$asset->id}");
    Queue::assertPushed(ImportVideoAssetJob::class, 1);

    // A second press, from a page drawn before.
    $list->call('retry', $asset->id)->assertDispatched('rg-admin-toast', message: 'This upload isn’t failed any more: it was tried again already, or removed.', tone: 'error');
    Queue::assertPushed(ImportVideoAssetJob::class, 1);
});

it('tries every one again that can be, and says how many could not', function () {
    foreach (range(1, 2) as $i) {
        [, $asset] = draftVideoPost(User::factory()->create(), MediaStatus::Failed);
        $asset->forceFill(['metadata' => ['import' => ['url' => "https://videos.example/{$i}.mp4"]]])->save();
    }
    $picture = MediaAsset::factory()->postImage()->create();
    insertFailedJobRow(GenerateMediaVariantsJob::class, serialize(new GenerateMediaVariantsJob($picture->id)));
    // Its file is gone though nothing recorded it; and one nothing waits for is not even tried.
    draftVideoPost(User::factory()->create(), MediaStatus::Failed);
    MediaAsset::factory()->create(['media_type' => MediaType::Video, 'status' => MediaStatus::Failed]);

    Livewire::test(FailedUploads::class)
        ->assertSee('Retry all')
        ->call('retryAll')
        ->assertDispatched('rg-admin-toast', message: '3 uploads are being tried again · 1 could not be', tone: 'info');

    Queue::assertPushed(ImportVideoAssetJob::class, 2);
    Queue::assertPushed(GenerateMediaVariantsJob::class, 1);
});

it('shows ten at a time, and asks no file whether it is there', function () {
    app()->instance(MediaStorage::class, Mockery::mock(MediaStorage::class));

    foreach (range(1, 23) as $i) {
        MediaAsset::factory()->create(['media_type' => MediaType::Video, 'status' => MediaStatus::Failed, 'updated_at' => now()->subMinutes($i), 'processing_error' => "Reason {$i}."]);
    }

    Livewire::test(FailedUploads::class)
        ->assertSee('Reason 10.')->assertDontSee('Reason 11.')->assertSee('Show 10 more of 13')
        ->call('showMore')->assertSee('Reason 20.')->assertSee('Show 3 more of 3')
        ->call('showMore')->assertSee('Reason 23.')->assertDontSee('more of');
});

it('names a picture\'s failure by what the picture is', function () {
    $avatar = MediaAsset::factory()->avatar()->create();
    $picture = Post::factory()->create(['image_asset_id' => MediaAsset::factory()->postImage()->create()->id, 'title' => 'On the roof']);

    foreach ([$avatar->id, (int) $picture->image_asset_id] as $id) {
        insertFailedJobRow(GenerateMediaVariantsJob::class, serialize(new GenerateMediaVariantsJob($id)));
    }

    Livewire::test(FailedUploads::class)->assertSee('Avatar')->assertSee('Photo')->assertSee("Post #{$picture->id} “On the roof”")->assertSee('RuntimeException: boom');
});
