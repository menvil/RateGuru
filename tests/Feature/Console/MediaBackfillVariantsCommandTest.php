<?php

use App\Enums\MediaVariantName;
use App\Models\MediaAsset;
use App\Models\MediaVariant;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('public');
});

/**
 * Pictures uploaded a day ago with the variants uploads had before the 960,
 * in id order. A test run of the command keeps its CPU priority
 * (--niceness=0): lowered, it would stay lowered for the rest of the run.
 *
 * @return list<MediaAsset>
 */
function earlierPictures(int $count): array
{
    $assets = [];

    foreach (range(1, $count) as $n) {
        $asset = postAssetWithEarlierVariants("posts/2026/08/earlier-{$n}.jpg");
        $asset->forceFill(['created_at' => now()->subDay()])->save();
        $assets[] = $asset;
    }

    return $assets;
}

/** @return list<int> the ids of the assets that have the 960 */
function withFeed960(): array
{
    return MediaVariant::query()->where('name', MediaVariantName::PostFeed960)->orderBy('media_asset_id')->pluck('media_asset_id')->all();
}

it('gives at most --assets pictures their missing variants a run, and goes on from there on the next', function () {
    $processor = bindRecordingImageVariantProcessor();
    [$first, $second, $third] = earlierPictures(3);

    $this->artisan('media:backfill-variants --assets=2 --niceness=0')
        ->expectsOutputToContain('Made the missing variants of 2 assets, 0 failed, 0 already complete')
        ->assertExitCode(0);

    expect(withFeed960())->toBe([$first->id, $second->id])
        ->and($processor->invoked)->toBe(['post_feed_960', 'post_feed_960']);

    $this->artisan('media:backfill-variants --assets=2 --niceness=0')->assertExitCode(0);

    expect(withFeed960())->toBe([$first->id, $second->id, $third->id]);

    // The walk is done: a run reads past every asset and makes nothing.
    $processor->invoked = [];
    $this->artisan('media:backfill-variants --assets=2 --niceness=0')
        ->expectsOutputToContain('Made the missing variants of 0 assets')
        ->assertExitCode(0);
    expect($processor->invoked)->toBe([]);
});

it('passes a picture that misses nothing without counting it among the batch', function () {
    bindRecordingImageVariantProcessor();
    [$complete, $earlier] = earlierPictures(2);
    $this->artisan('media:generate-variants --asset='.$complete->id)->assertExitCode(0);

    $this->artisan('media:backfill-variants --assets=1 --niceness=0')
        ->expectsOutputToContain('Made the missing variants of 1 assets, 0 failed, 1 already complete')
        ->assertExitCode(0);

    expect(withFeed960())->toBe([$complete->id, $earlier->id]);
});

it('leaves a picture uploaded within the hour to its upload job', function () {
    $processor = bindRecordingImageVariantProcessor();
    $recent = postAssetWithEarlierVariants('posts/2026/08/recent.jpg');

    $this->artisan('media:backfill-variants --niceness=0')->assertExitCode(0);

    expect($processor->invoked)->toBe([])
        ->and($recent->variants()->count())->toBe(4);
});

it('logs a picture whose variants cannot be made and walks past it, never meeting it again', function () {
    $processor = bindRecordingImageVariantProcessor();
    [$broken, $next] = earlierPictures(2);
    Storage::disk('public')->delete($broken->path);
    Log::spy();

    $this->artisan('media:backfill-variants --niceness=0')
        ->expectsOutputToContain('Made the missing variants of 1 assets, 1 failed')
        ->assertExitCode(0);

    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => $message === 'media:backfill-variants: variant generation failed.'
        && $context['media_asset_id'] === $broken->id);
    expect(withFeed960())->toBe([$next->id]);

    Storage::disk('public')->put($broken->path, 'master-bytes');
    $processor->invoked = [];
    $this->artisan('media:backfill-variants --niceness=0')->assertExitCode(0);

    expect($processor->invoked)->toBe([]);
});

it('starts its walk again once GD can write AVIF, for the AVIF copies', function () {
    $processor = bindRecordingImageVariantProcessor();
    [$picture] = earlierPictures(1);
    $this->artisan('media:backfill-variants --niceness=0')->assertExitCode(0);
    expect($processor->invoked)->toBe(['post_feed_960']);

    withAvifCopies();
    $processor->invoked = [];
    $this->artisan('media:backfill-variants --niceness=0')->assertExitCode(0);

    expect($processor->invoked)->toBe(['post_feed_640_avif', 'post_feed_960_avif', 'post_feed_1280_avif', 'post_detail_1920_avif'])
        ->and($picture->variants()->count())->toBe(9);
});

it('never makes an AVIF copy where GD cannot write AVIF', function () {
    $processor = bindRecordingImageVariantProcessor();
    earlierPictures(1);

    $this->artisan('media:backfill-variants --niceness=0')->assertExitCode(0);

    expect($processor->invoked)->toBe(['post_feed_960'])
        ->and(MediaVariant::query()->where('mime_type', 'image/avif')->exists())->toBeFalse();
});

it('is scheduled every ten minutes, in the background, never overlapping itself', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains($event->command ?? '', 'media:backfill-variants'))
        ->values();

    expect($events)->toHaveCount(1)
        ->and($events[0]->expression)->toBe('*/10 * * * *')
        ->and($events[0]->withoutOverlapping)->toBeTrue()
        ->and($events[0]->expiresAt)->toBe(30)
        ->and($events[0]->runInBackground)->toBeTrue();
});
