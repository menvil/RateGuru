<?php

use App\Enums\MediaStatus;
use App\Enums\MediaType;
use App\Enums\MediaVariantName;
use App\Jobs\GenerateMediaVariantsJob;
use App\Jobs\RunMediaAuditJob;
use App\Models\MediaAsset;
use App\Models\MediaVariant;
use App\Queries\Media\MediaProcessingQuery;
use App\Services\Media\MediaLifecycleService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * How making uploads ready goes, asked of the uploads themselves: a video by
 * its status and the marks its run leaves, a picture by whether it has the
 * copies pages show.
 */
beforeEach(function () {
    Carbon::setTestNow('2026-12-30 12:00:00');
    config(['uploads.videos.processing_window_minutes' => 180]);
});

/** @param  array<string, mixed>  $metadata */
function videoUpload(MediaStatus $status, int $minutesAgo, array $metadata = [], array $attributes = []): MediaAsset
{
    return MediaAsset::factory()->create([
        'media_type' => MediaType::Video, 'status' => $status, 'metadata' => $metadata,
        'created_at' => now()->subMinutes($minutesAgo), 'updated_at' => now(), ...$attributes,
    ]);
}

function secondsAgo(int $seconds): string
{
    return now()->subSeconds($seconds)->toIso8601ZuluString();
}

it('says of no uploads at all that nothing waits, failed or was ever ready', function () {
    foreach ([app(MediaProcessingQuery::class)->videos(), app(MediaProcessingQuery::class)->photos()] as $figures) {
        expect([$figures->inProgress(), $figures->stuck, $figures->done, $figures->failed()])->toBe([0, 0, 0, 0])
            ->and([$figures->waitingSince, $figures->stuckSince, $figures->lastDoneAt, $figures->usualSeconds])->toBe([null, null, null, null]);
    }
});

it('counts videos and GIFs that wait, are being made and are stuck, each once', function () {
    videoUpload(MediaStatus::Processing, 5);
    videoUpload(MediaStatus::Processing, 40, attributes: ['media_type' => MediaType::Animation]);
    videoUpload(MediaStatus::Processing, 60, ['processing_started_at' => secondsAgo(30)]);
    videoUpload(MediaStatus::Processing, 180);
    videoUpload(MediaStatus::Processing, 600, ['processing_started_at' => secondsAgo(30_000)]);
    // A picture is no video, and one settled or removed waits for nothing.
    videoUpload(MediaStatus::Processing, 5, attributes: ['media_type' => MediaType::Image]);
    videoUpload(MediaStatus::Ready, 5);
    videoUpload(MediaStatus::Processing, 5)->delete();

    $videos = app(MediaProcessingQuery::class)->videos();

    expect([$videos->waiting, $videos->working, $videos->stuck, $videos->inProgress()])->toBe([2, 1, 2, 3])
        ->and($videos->waitingSince?->toDateTimeString())->toBe('2026-12-30 11:20:00')
        ->and($videos->stuckSince?->toDateTimeString())->toBe('2026-12-30 02:00:00')
        ->and($videos->stuckAfterMinutes)->toBe(180);
});

it('counts the wait of a video tried again from then, here and where the stuck ones are failed', function () {
    $again = videoUpload(MediaStatus::Processing, 5_000, ['retried_at' => secondsAgo(600)]);
    $lost = videoUpload(MediaStatus::Processing, 5_000, ['retried_at' => secondsAgo(4 * 3600)]);

    $videos = app(MediaProcessingQuery::class)->videos();

    expect([$videos->waiting, $videos->stuck])->toBe([1, 1])
        ->and($videos->waitingSince?->toDateTimeString())->toBe('2026-12-30 11:50:00')
        ->and(MediaAsset::query()->videosProcessingSince(now()->subMinutes(180))->pluck('id')->all())->toBe([$lost->id])
        ->and(MediaAsset::query()->videosProcessingSince(now()->subMinutes(10))->pluck('id')->all())->toBe([$again->id, $lost->id]);
});

it('counts the videos made ready in the last day, says when the last one was, and how long one usually takes', function () {
    videoUpload(MediaStatus::Ready, 10, ['processed_at' => secondsAgo(540)]);
    videoUpload(MediaStatus::Ready, 20, ['processed_at' => secondsAgo(1080)]);
    // Slow once: the median, not the mean. And one tried again took from then.
    videoUpload(MediaStatus::Ready, 23 * 60, ['processed_at' => secondsAgo(60)]);
    videoUpload(MediaStatus::Ready, 9_000, ['retried_at' => secondsAgo(200_090), 'processed_at' => secondsAgo(200_000)]);
    // Stored as it came before processing was timed.
    videoUpload(MediaStatus::Ready, 5);

    $videos = app(MediaProcessingQuery::class)->videos();

    expect($videos->done)->toBe(3)
        ->and($videos->lastDoneAt?->toDateTimeString())->toBe('2026-12-30 11:59:00')
        ->and($videos->usualSeconds)->toBe(105);
});

it('says when the last video was ready even when none was in the last day', function () {
    videoUpload(MediaStatus::Ready, 9_000, ['processed_at' => secondsAgo(300_000)]);
    videoUpload(MediaStatus::Ready, 9_000, ['processed_at' => secondsAgo(200_000)]);

    $videos = app(MediaProcessingQuery::class)->videos();

    expect($videos->done)->toBe(0)
        ->and($videos->lastDoneAt?->toDateTimeString())->toBe('2026-12-28 04:26:40');
});

it('tells the videos that failed in the last day apart by what to do about them', function () {
    $link = ['url' => 'https://videos.example/clip.mp4'];
    videoUpload(MediaStatus::Failed, 50, ['import' => $link]);
    videoUpload(MediaStatus::Failed, 50, ['import' => $link]);
    videoUpload(MediaStatus::Failed, 50, ['import' => [...$link, 'downloaded_at' => secondsAgo(60)]]);
    videoUpload(MediaStatus::Failed, 50);
    videoUpload(MediaStatus::Failed, 50, ['import' => $link, 'refused_at' => secondsAgo(60)]);
    videoUpload(MediaStatus::Failed, 9_000, attributes: ['updated_at' => now()->subHours(25)]);

    $videos = app(MediaProcessingQuery::class)->videos();

    expect([$videos->failedDownloads, $videos->failedProcessing, $videos->refused, $videos->failed()])->toBe([2, 2, 1, 5])
        ->and($videos->lastFailedAt?->toDateTimeString())->toBe('2026-12-30 12:00:00');
});

it('counts the pictures still without a copy, and stuck past every attempt at making them', function () {
    $picture = fn (int $minutesAgo) => MediaAsset::factory()->postImage()->create(['created_at' => now()->subMinutes($minutesAgo)]);
    $picture(1);
    $picture(3);
    $picture(20);
    // Has its copies; came long ago, before anyone counted; failed, and so counted as that.
    MediaVariant::factory()->create(['media_asset_id' => $picture(3)->id, 'created_at' => now()->subMinutes(2)]);
    $picture(60 * 24 * 8);
    $failed = $picture(30);
    insertFailedJobRow(GenerateMediaVariantsJob::class, serialize(new GenerateMediaVariantsJob($failed->id)), failedAt: now()->subMinutes(15)->toDateTimeString());

    $photos = app(MediaProcessingQuery::class)->photos();

    expect([$photos->waiting, $photos->working, $photos->stuck, $photos->failedProcessing])->toBe([2, null, 1, 1])
        ->and($photos->waitingSince?->toDateTimeString())->toBe('2026-12-30 11:57:00')
        ->and($photos->stuckSince?->toDateTimeString())->toBe('2026-12-30 11:40:00');
});

it('counts the wait of a picture tried again from then, however old it is', function () {
    MediaAsset::factory()->postImage()->create(['created_at' => now()->subDays(3), 'metadata' => ['retried_at' => secondsAgo(120)]]);

    $photos = app(MediaProcessingQuery::class)->photos();

    expect([$photos->waiting, $photos->stuck])->toBe([1, 0])
        ->and($photos->waitingSince?->toDateTimeString())->toBe('2026-12-30 11:58:00');
});

it('takes how long a picture took from the copies made in one go, not from those of a kind added later', function () {
    $picture = MediaAsset::factory()->postImage()->create(['created_at' => now()->subDays(3)]);
    MediaVariant::factory()->create(['media_asset_id' => $picture->id, 'created_at' => now()->subDays(3)->addSeconds(5)]);
    MediaVariant::factory()->named(MediaVariantName::PostFeed960)->create(['media_asset_id' => $picture->id, 'created_at' => now()]);

    $photos = app(MediaProcessingQuery::class)->photos();

    expect($photos->usualSeconds)->toBe(5)
        ->and($photos->lastDoneAt?->toDateTimeString())->toBe('2026-12-27 12:00:05')
        ->and($photos->done)->toBe(0);

    // Made long after it came, and only then: that is how long it took, to the last of them.
    MediaVariant::query()->delete();
    MediaVariant::factory()->create(['media_asset_id' => $picture->id, 'created_at' => $picture->created_at->addHour()]);
    MediaVariant::factory()->named(MediaVariantName::PostFeed960)->create(['media_asset_id' => $picture->id, 'created_at' => $picture->created_at->addHour()->addSeconds(5)]);
    expect(app(MediaProcessingQuery::class)->photos()->usualSeconds)->toBe(3605);
});

it('says when the last picture was ready, also one that came before the ones timed', function () {
    $older = MediaAsset::factory()->postImage()->create(['created_at' => now()->subDays(3)]);

    foreach (range(1, MediaProcessingQuery::TIMED) as $i) {
        $picture = MediaAsset::factory()->postImage()->create(['created_at' => now()->subDays(2)]);
        MediaVariant::factory()->create(['media_asset_id' => $picture->id, 'created_at' => now()->subDays(2)->addSeconds(4)]);
    }
    expect(app(MediaProcessingQuery::class)->photos()->lastDoneAt?->toDateTimeString())->toBe('2026-12-28 12:00:04');

    MediaVariant::factory()->create(['media_asset_id' => $older->id, 'created_at' => now()->subMinute()]);
    expect(app(MediaProcessingQuery::class)->photos())->done->toBe(1)->lastDoneAt->toDateTimeString()->toBe('2026-12-30 11:59:00');
});

it('counts a picture tried again however long ago it came, until it is ready', function () {
    $picture = MediaAsset::factory()->postImage()->create(['created_at' => now()->subDays(20), 'metadata' => ['retried_at' => secondsAgo(60)]]);
    expect(app(MediaProcessingQuery::class)->photos())->waiting->toBe(1)->stuck->toBe(0);

    Carbon::setTestNow(now()->addMinutes(20));
    expect(app(MediaProcessingQuery::class)->photos())->waiting->toBe(0)->stuck->toBe(1);

    MediaVariant::factory()->create(['media_asset_id' => $picture->id, 'created_at' => '2026-12-30 11:59:07']);
    expect(app(MediaProcessingQuery::class)->photos())->stuck->toBe(0)->done->toBe(1)->usualSeconds->toBe(7);
});

it('takes the usual time from the last ones made ready, not from the last to come', function () {
    // Those that came last took 10 seconds; the ones before them, ready since, 1000.
    foreach (range(1, 26) as $i) {
        videoUpload(MediaStatus::Ready, 60, ['processed_at' => now()->subMinutes(60)->addSeconds(1000)->toIso8601ZuluString()]);
        $older = MediaAsset::factory()->postImage()->create(['created_at' => now()->subMinutes(60)]);
        MediaVariant::factory()->create(['media_asset_id' => $older->id, 'created_at' => now()->subMinutes(60)->addSeconds(1000)]);
    }
    foreach (range(1, MediaProcessingQuery::TIMED) as $i) {
        videoUpload(MediaStatus::Ready, 50, ['processed_at' => now()->subMinutes(50)->addSeconds(10)->toIso8601ZuluString()]);
        $newer = MediaAsset::factory()->postImage()->create(['created_at' => now()->subMinutes(50)]);
        MediaVariant::factory()->create(['media_asset_id' => $newer->id, 'created_at' => now()->subMinutes(50)->addSeconds(10)]);
    }

    expect(app(MediaProcessingQuery::class)->videos()->usualSeconds)->toBe(1000)
        ->and(app(MediaProcessingQuery::class)->photos()->usualSeconds)->toBe(1000);
});

it('says when the last picture was ready by its first copy, and after a week without one too', function () {
    $picture = MediaAsset::factory()->postImage()->create(['created_at' => now()->subHours(20)]);
    MediaVariant::factory()->create(['media_asset_id' => $picture->id, 'created_at' => now()->subHours(20)]);
    MediaVariant::factory()->named(MediaVariantName::PostFeed960)->create(['media_asset_id' => $picture->id, 'created_at' => now()]);
    expect(app(MediaProcessingQuery::class)->photos()->lastDoneAt?->toDateTimeString())->toBe('2026-12-29 16:00:00');

    Carbon::setTestNow(now()->addDays(10));
    expect(app(MediaProcessingQuery::class)->photos())->done->toBe(0)->usualSeconds->toBeNull()->lastDoneAt->toDateTimeString()->toBe('2026-12-29 16:00:00');
});

it('counts no failed video its author has deleted since, which moves its row\'s time', function () {
    videoUpload(MediaStatus::Failed, 9_000, attributes: ['path' => MediaLifecycleService::WITHDRAWN_DIRECTORY.'/media/post-videos/a.mp4']);

    expect(app(MediaProcessingQuery::class)->videos()->failed())->toBe(0);
});

it('waits for no copy of a picture none is ever made of', function () {
    // Too small for the smallest an avatar has, a format copies are not made in, and a video.
    MediaAsset::factory()->avatar()->dimensions(100, 100)->create();
    MediaAsset::factory()->postImage()->create(['mime_type' => 'image/gif']);
    videoUpload(MediaStatus::Ready, 5);
    expect(app(MediaProcessingQuery::class)->photos()->waiting)->toBe(0);

    MediaAsset::factory()->avatar()->dimensions(128, 128)->create();
    // Small, and still given one: a post's picture is only ever shrunk to fit.
    MediaAsset::factory()->postImage()->dimensions(100, 100)->create();
    expect(app(MediaProcessingQuery::class)->photos()->waiting)->toBe(2);
});

it('counts the pictures that got their copies in the last day, and how long they usually take', function () {
    foreach ([[60 * 30, 8], [20, 6], [10, 4]] as [$minutesAgo, $seconds]) {
        $picture = MediaAsset::factory()->postImage()->create(['created_at' => now()->subMinutes($minutesAgo)]);

        foreach ([MediaVariantName::PostFeed640, MediaVariantName::PostFeed960] as $i => $name) {
            MediaVariant::factory()->named($name)->create(['media_asset_id' => $picture->id, 'created_at' => $picture->created_at->addSeconds($seconds - 1 + $i)]);
        }
    }
    // A video's poster is no picture of its own.
    videoAssetWithPosterVariants([], MediaVariantName::PostFeed640);

    $photos = app(MediaProcessingQuery::class)->photos();

    expect($photos->done)->toBe(2)
        ->and($photos->usualSeconds)->toBe(6)
        ->and($photos->lastDoneAt?->toDateTimeString())->toBe('2026-12-30 11:50:03');

    // Waited out a stopped worker, and ready only now; and one given another copy long after its first.
    $late = MediaAsset::factory()->postImage()->create(['created_at' => now()->subDays(3)]);
    MediaVariant::factory()->create(['media_asset_id' => $late->id, 'created_at' => now()->subMinute()]);
    $old = MediaAsset::factory()->postImage()->create(['created_at' => now()->subDays(3)]);
    MediaVariant::factory()->create(['media_asset_id' => $old->id, 'created_at' => now()->subDays(3)]);
    MediaVariant::factory()->named(MediaVariantName::PostFeed960)->create(['media_asset_id' => $old->id, 'created_at' => now()->subMinute()]);

    expect(app(MediaProcessingQuery::class)->photos()->done)->toBe(3);
});

it('counts a picture whose copies failed once however often they did, and none that is gone', function () {
    $picture = MediaAsset::factory()->postImage()->create(['created_at' => now()->subDays(3)]);
    $gone = MediaAsset::factory()->postImage()->create();
    $gone->delete();

    foreach ([$picture->id, $picture->id, $gone->id, 999_999] as $id) {
        insertFailedJobRow(GenerateMediaVariantsJob::class, serialize(new GenerateMediaVariantsJob($id)));
    }
    insertFailedJobRow(RunMediaAuditJob::class, serialize(new RunMediaAuditJob));
    insertFailedJobRow(GenerateMediaVariantsJob::class, null);

    expect(app(MediaProcessingQuery::class)->photos())->failedProcessing->toBe(1)->lastFailedAt->toDateTimeString()->toBe('2026-12-30 12:00:00');

    Carbon::setTestNow(now()->addHours(25));
    expect(app(MediaProcessingQuery::class)->photos())->failedProcessing->toBe(0)->lastFailedAt->toBeNull();
});

it('asks as much however many uploads there are', function () {
    $asked = 0;
    DB::listen(function () use (&$asked): void {
        $asked++;
    });
    $count = function () use (&$asked): int {
        $asked = 0;
        app(MediaProcessingQuery::class)->videos();
        app(MediaProcessingQuery::class)->photos();

        return $asked;
    };
    $upload = function (int $minutesAgo): void {
        videoUpload(MediaStatus::Processing, $minutesAgo);
        videoUpload(MediaStatus::Failed, $minutesAgo);
        videoUpload(MediaStatus::Ready, $minutesAgo, ['processed_at' => secondsAgo(1)]);
        MediaVariant::factory()->create();
        MediaAsset::factory()->postImage()->create();
        insertFailedJobRow(GenerateMediaVariantsJob::class, serialize(new GenerateMediaVariantsJob(MediaAsset::factory()->postImage()->create()->id)));
    };
    $upload(1);
    $few = $count();

    foreach (range(2, 6) as $minutesAgo) {
        $upload($minutesAgo);
    }

    expect($count())->toBe($few);
});
