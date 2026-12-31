<?php

namespace App\Jobs;

use App\Actions\Media\SetMediaContentRatingAction;
use App\Enums\ClassificationMode;
use App\Enums\ClassificationStatus;
use App\Enums\ContentRatingSource;
use App\Enums\MediaKind;
use App\Enums\MediaStatus;
use App\Models\MediaAsset;
use App\Services\Media\Classification\ClassificationFrameSampler;
use App\Services\Media\Classification\ContentRatingDecider;
use App\Services\Media\Classification\MediaClassificationFailedException;
use App\Services\Media\Classification\MediaClassificationRecorder;
use App\Services\Media\Classification\MediaClassifierRegistry;
use App\Services\Media\Classification\MediaContentClassifier;
use App\Support\Media\MediaQueue;
use App\Support\Media\WorkerTemporaryDirectory;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Shows one post's media to every configured classifier and records each
 * answer (docs/architecture/content-rating.md). It runs on the media queue:
 * a video's frames are ffmpeg runs, and a cloud classifier may take a while
 * over thirty of them.
 *
 * One queued at a time per asset (ShouldBeUniqueUntilProcessing), one
 * running at a time per asset (its run lock), and a classifier that already
 * answered for it at its model version — or failed — is not asked again: an
 * upload, a redelivered video job and media:classify meeting on one asset ask
 * each classifier once, and a paid one is never paid twice. What a
 * classifier fails at is recorded, not retried, on the job's own retry
 * neither; so is media nothing can be taken from. media:classify
 * --retry-failed asks again by clearing those failures, so whichever job
 * runs next for the asset asks. What fails the job is the host — ffmpeg
 * missing, the database — retried once.
 */
final class ClassifyMediaAssetJob implements RunsOnMediaQueue, ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    /** @var list<int> */
    public array $backoff = [60];

    /** Inside the media connection's retry window (960 s) with a margin. */
    public int $timeout = 900;

    public bool $failOnTimeout = true;

    /** How long after it becomes available the media connection could still deliver the job. */
    private const int DELIVERY_WINDOW_SECONDS = 960;

    /**
     * How often a run asks who is still to answer before it lets the asset
     * go; anyone left then is asked by a job of its own.
     */
    public const int PASSES = 3;

    /** A run its timeout killed left its frames; cleared once past every run's time. */
    private const int STALE_AFTER_SECONDS = 7200;

    /** @param  int  $delaySeconds  how long after its dispatch it becomes available (media:classify spreads them out) */
    public function __construct(
        public readonly int $mediaAssetId,
        public readonly int $delaySeconds = 0,
    ) {
        $this->onConnection(MediaQueue::connection());
    }

    public function uniqueId(): string
    {
        return (string) $this->mediaAssetId;
    }

    /**
     * Held through its delay too, and as long as the media connection could
     * then deliver it — until the job starts. It keeps a second one from
     * being queued meanwhile; it cannot outlast a queue that makes the job
     * wait longer, and need not: the run lock never lets two run at once for
     * one asset, and a job that runs after another finds every answer there
     * and asks no one.
     */
    public function uniqueFor(): int
    {
        return max(0, $this->delaySeconds) + self::DELIVERY_WINDOW_SECONDS;
    }

    /** The lock one run for the asset holds, whatever job it is. */
    public static function runLockKey(int $mediaAssetId): string
    {
        return 'media-classification-run:'.$mediaAssetId;
    }

    public function handle(
        MediaClassifierRegistry $registry,
        ClassificationFrameSampler $sampler,
        MediaClassificationRecorder $recorder,
        ContentRatingDecider $decider,
        SetMediaContentRatingAction $setRating,
    ): void {
        $lock = Cache::lock(self::runLockKey($this->mediaAssetId), $this->timeout + 60);

        // Another run for this asset: this one waits for it, then asks only
        // who is still to answer. Past the wait it leaves the asset to that
        // run, which looks again for who is still to answer before it ends.
        try {
            $lock->block(max(0, (int) config('media.classification.run_wait_seconds')));
        } catch (LockTimeoutException) {
            Log::info('ClassifyMediaAssetJob: another run for the asset outlasted the wait; left to it.', ['media_asset_id' => $this->mediaAssetId]);

            return;
        }

        try {
            $this->classify($registry, $sampler, $recorder, $decider);
            $this->rate($registry, $decider, $setRating);
        } finally {
            $lock->release();
        }

        // Looked at once the asset is let go, so no failure cleared while
        // this run held it slips between: one cleared before now is found
        // here, and a job of its own asks it; one cleared after finds the
        // asset free for the job --retry-failed queued with it.
        $asset = $this->classifiable();

        if ($asset !== null && self::unanswered($registry->configured(), $decider, $asset) !== []) {
            self::dispatch($this->mediaAssetId);
        }
    }

    /**
     * The rating the active classifiers' answers decide, set on the asset and
     * its posts — on every run, so an asset whose answers were all in before
     * (media:classify --unrated) is rated too. Nothing is set while they
     * decide nothing, and a moderator's rating is never changed.
     */
    private function rate(MediaClassifierRegistry $registry, ContentRatingDecider $decider, SetMediaContentRatingAction $setRating): void
    {
        $active = $registry->active();
        $asset = $this->classifiable();

        if ($active === [] || $asset === null || $asset->content_rating_source === ContentRatingSource::Moderator) {
            return;
        }

        [$rating, $scores] = $decider->decide($asset, $active);

        if ($rating !== null && ($rating !== $asset->content_rating || $scores != $asset->content_scores)) {
            $setRating->handle($asset, $rating, ContentRatingSource::Auto, $scores);
        }
    }

    /** The asset, while it is a post's media ready to be classified. */
    private function classifiable(): ?MediaAsset
    {
        $asset = MediaAsset::query()->find($this->mediaAssetId);

        return $asset !== null && $asset->status === MediaStatus::Ready && $asset->kind === MediaKind::PostImage ? $asset : null;
    }

    private function classify(MediaClassifierRegistry $registry, ClassificationFrameSampler $sampler, MediaClassificationRecorder $recorder, ContentRatingDecider $decider): void
    {
        // Gone, not ready yet, or not a post's: nothing to classify.
        $asset = $this->classifiable();

        if ($asset === null) {
            return;
        }

        // Read once for the run: each entry's place in it is what a cascading
        // classifier is judged by — the classifiers are made anew on every
        // read of the configuration.
        $configured = $registry->configured();
        $pending = self::unanswered($configured, $decider, $asset);

        if ($pending === []) {
            return;
        }

        $directory = self::workDirectory();

        try {
            try {
                $input = $sampler->sample($asset, $directory);
            } catch (MediaClassificationFailedException $nothingToShow) {
                $input = $nothingToShow;
            }

            // Asked until no one is left: a classifier whose failure
            // --retry-failed cleared while this run went on is asked before
            // it ends, from the same frames, so a retry that found the asset
            // held — and left it to this run — is never lost.
            for ($pass = 0; $pending !== [] && $pass < self::PASSES; $pass++) {
                foreach ($pending as $position => $entry) {
                    // Those before it may have made the asset NSFW since.
                    if (self::cascadedPast($configured, $decider, $asset, $position)) {
                        continue;
                    }

                    // The same file would give nothing again: said once, for
                    // each classifier that was to see it.
                    $input instanceof MediaClassificationFailedException
                        ? $recorder->unaskable($asset, $entry['classifier'], $entry['mode'], $input)
                        : $recorder->record($asset, $entry['classifier'], $input, $entry['mode']);
                }

                $pending = self::unanswered($configured, $decider, $asset);
            }
        } finally {
            File::deleteDirectory($directory);
        }

    }

    /**
     * The configured classifiers that have not answered for the asset at
     * their model version, and are still to be asked. A failure is an answer
     * too, until --retry-failed clears it; a cascading classifier the ones
     * before it made needless is not to be asked.
     *
     * @param  list<array{classifier: MediaContentClassifier, mode: ClassificationMode, cascade: bool}>  $configured
     * @return array<int, array{classifier: MediaContentClassifier, mode: ClassificationMode, cascade: bool}> keyed by their place in $configured
     */
    private static function unanswered(array $configured, ContentRatingDecider $decider, MediaAsset $asset): array
    {
        return array_filter($configured, fn (array $entry, int $position): bool => ! $asset->classifications()
            ->where('classifier', $entry['classifier']->name())
            ->where('model_version', $entry['classifier']->modelVersion())
            ->whereIn('status', [ClassificationStatus::Succeeded, ClassificationStatus::Failed])
            ->exists() && ! self::cascadedPast($configured, $decider, $asset, $position), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Whether the entry at $position cascades and the active classifiers
     * before it already made the asset NSFW: it then has nothing to add, and
     * is not asked — a cloud classifier after a local one sees only what the
     * local one did not find NSFW.
     *
     * @param  list<array{classifier: MediaContentClassifier, mode: ClassificationMode, cascade: bool}>  $configured
     */
    private static function cascadedPast(array $configured, ContentRatingDecider $decider, MediaAsset $asset, int $position): bool
    {
        $entry = $configured[$position];

        if (! $entry['cascade'] || $entry['mode'] !== ClassificationMode::Active) {
            return false;
        }

        return $decider->nsfwBy($asset, array_filter(
            array_slice($configured, 0, $position),
            fn (array $before): bool => $before['mode'] === ClassificationMode::Active,
        ));
    }

    /**
     * This run's own directory, inside this worker's (one per user, so two
     * targets on one host never share it): its frames are pictures of an
     * author's media, readable by this worker alone, and gone when the run
     * ends — or, if a timeout killed it first, when a later run clears it.
     */
    private static function workDirectory(): string
    {
        $directory = WorkerTemporaryDirectory::prepare('classification', self::STALE_AFTER_SECONDS).'/'.bin2hex(random_bytes(8));

        if (! mkdir($directory, 0o700)) {
            throw new RuntimeException('The classification work directory could not be made.');
        }

        return $directory;
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('ClassifyMediaAssetJob: classification failed.', [
            'media_asset_id' => $this->mediaAssetId,
            'exception_class' => $exception === null ? null : $exception::class,
        ]);
    }
}
