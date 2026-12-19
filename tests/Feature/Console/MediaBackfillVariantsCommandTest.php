<?php

use App\Console\Commands\MediaBackfillVariantsCommand;
use App\Enums\MediaVariantName;
use App\Enums\MediaVisibility;
use App\Models\MediaAsset;
use App\Models\MediaVariant;
use App\Services\Media\GeneratedMediaVariant;
use App\Services\Media\ImageVariantProcessor;
use App\Services\Media\MediaVariantSpecification;
use App\Services\Media\MediaVariantSpecificationRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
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
        ->expectsOutputToContain('Made the missing variants of 2 assets, 0 failed, 0 passed')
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
        ->expectsOutputToContain('Made the missing variants of 1 assets, 0 failed, 1 passed')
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

it('passes a picture a moderator withdrew to the private disk', function () {
    Storage::fake('local');
    $processor = bindRecordingImageVariantProcessor();
    [$withdrawn, $public] = earlierPictures(2);
    $withdrawn->forceFill(['disk' => 'local', 'path' => 'media/withdrawn/'.$withdrawn->path, 'visibility' => MediaVisibility::Private])->save();

    $this->artisan('media:backfill-variants --niceness=0')
        ->expectsOutputToContain('Made the missing variants of 1 assets, 0 failed, 1 passed')
        ->assertExitCode(0);

    expect(withFeed960())->toBe([$public->id])
        ->and($processor->invoked)->toBe(['post_feed_960']);
    expect(Storage::disk('local')->allFiles())->toBe([]);
});

it('reads each picture again before its turn, passing one withdrawn after the page was read', function () {
    Storage::fake('local');
    [$first, $second] = earlierPictures(2);
    // While the first picture's variants are made, a moderator withdraws the second.
    $this->app->instance(ImageVariantProcessor::class, new class($second) implements ImageVariantProcessor
    {
        /** @var list<string> */
        public array $invoked = [];

        public function __construct(private MediaAsset $second) {}

        public function generate(string $masterBytes, string $mimeType, MediaVariantSpecification $specification): GeneratedMediaVariant
        {
            $this->invoked[] = $specification->name->value;
            $this->second->forceFill(['disk' => 'local', 'path' => 'media/withdrawn/'.$this->second->getOriginal('path'), 'visibility' => MediaVisibility::Private])->save();

            return (new RecordingImageVariantProcessor)->generate($masterBytes, $mimeType, $specification);
        }
    });

    $this->artisan('media:backfill-variants --niceness=0')->assertExitCode(0);

    expect(withFeed960())->toBe([$first->id])
        ->and($second->variants()->count())->toBe(4)
        ->and(app(ImageVariantProcessor::class)->invoked)->toBe(['post_feed_960']);
});

it('saves its place before each picture\'s variants are made, so one that kills the process is passed next time', function () {
    [$first, $second] = earlierPictures(2);
    $key = MediaBackfillVariantsCommand::cursorKey(app(MediaVariantSpecificationRegistry::class));
    // What the walk has saved at the moment each picture's variant is encoded.
    $this->app->instance(ImageVariantProcessor::class, new class($key) implements ImageVariantProcessor
    {
        /** @var list<int> */
        public array $savedWhileEncoding = [];

        public function __construct(private string $key) {}

        public function generate(string $masterBytes, string $mimeType, MediaVariantSpecification $specification): GeneratedMediaVariant
        {
            $this->savedWhileEncoding[] = (int) Cache::get($this->key, 0);

            return (new RecordingImageVariantProcessor)->generate($masterBytes, $mimeType, $specification);
        }
    });

    $this->artisan('media:backfill-variants --niceness=0')->assertExitCode(0);

    expect(app(ImageVariantProcessor::class)->savedWhileEncoding)->toBe([$first->id, $second->id])
        ->and((int) Cache::get($key))->toBe($second->id);
});

it('walks again from the first picture when asked', function () {
    $processor = bindRecordingImageVariantProcessor();
    [$picture] = earlierPictures(1);
    $this->artisan('media:backfill-variants --niceness=0')->assertExitCode(0);
    // Its 960 lost, say, to a rollback that deleted the rows.
    MediaVariant::query()->where('name', MediaVariantName::PostFeed960)->delete();
    $processor->invoked = [];

    $this->artisan('media:backfill-variants --niceness=0')->assertExitCode(0);
    expect($processor->invoked)->toBe([]);

    $this->artisan('media:backfill-variants --niceness=0 --from-start')->assertExitCode(0);
    expect($processor->invoked)->toBe(['post_feed_960'])
        ->and(withFeed960())->toBe([$picture->id]);
});

it('starts staging\'s runs five minutes after production\'s, both off the minute the other ten-minute commands take', function () {
    expect(MediaBackfillVariantsCommand::cron('production'))->toBe('3-59/10 * * * *')
        ->and(MediaBackfillVariantsCommand::cron('staging'))->toBe('8-59/10 * * * *');
});

it('is scheduled every ten minutes, in the background, never overlapping itself', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains($event->command ?? '', 'media:backfill-variants'))
        ->values();

    expect($events)->toHaveCount(1)
        ->and($events[0]->expression)->toBe(MediaBackfillVariantsCommand::cron('testing'))
        ->and($events[0]->withoutOverlapping)->toBeTrue()
        ->and($events[0]->expiresAt)->toBe(30)
        ->and($events[0]->runInBackground)->toBeTrue();
});
