<?php

namespace App\Queries\Media;

use App\Enums\ClassificationStatus;
use App\Enums\ContentRating;
use App\Enums\ContentRatingSource;
use App\Enums\MediaStatus;
use App\Models\MediaAsset;
use App\Models\MediaClassification;
use App\Services\Media\Classification\ContentRatingDecider;
use App\Services\Media\Classification\MediaClassifierRegistry;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Whether a post's media is rated SFW or NSFW, and by whom — or why it is not
 * yet (docs/architecture/content-rating.md): read from the asset's rating and
 * where it came from, and from the answers the classifiers configured on this
 * server gave about it (MediaClassification), each at its model version.
 * Nothing is asked of a classifier here, and nothing is queued.
 *
 * - `moderator`: a moderator rated it, a word no classifier changes;
 * - `automatic`: the classifiers rated it;
 * - `waiting`: a video or GIF still processed, checked once it is ready;
 * - `checking`: a configured classifier is still to answer about it, or all
 *   have and the rating they decide is about to be set — only while a check
 *   queued when the media became ready could still be running
 *   (CHECK_MINUTES);
 * - `stalled`: no check is running any more, and it was never rated — none
 *   was queued, it was lost, or it answered at a model version the server no
 *   longer runs;
 * - `failed`: every one has answered and one failed, leaving it unrated;
 * - `undecided`: every one answered and none decides (shadow ones only);
 * - `unconfigured`: no classifier is configured on this server, so nothing
 *   rates it but a person.
 *
 * None for media that could not be processed: there is nothing to rate.
 */
final class MediaRatingStatusQuery
{
    /**
     * How long after the media became ready a check of it may still be on
     * its way: ClassifyMediaAssetJob's delivery window (960 s) and its own
     * timeout (900 s), with a margin.
     */
    public const CHECK_MINUTES = 35;

    public function __construct(
        private readonly MediaClassifierRegistry $registry,
        private readonly ContentRatingDecider $decider,
    ) {}

    /** @return 'moderator'|'automatic'|'waiting'|'checking'|'stalled'|'failed'|'undecided'|'unconfigured'|null */
    public function of(MediaAsset $asset): ?string
    {
        if ($asset->content_rating !== ContentRating::Unknown) {
            return $asset->content_rating_source === ContentRatingSource::Moderator ? 'moderator' : 'automatic';
        }

        if ($asset->status === MediaStatus::Failed) {
            return null;
        }

        if (! $this->registry->any()) {
            return 'unconfigured';
        }

        if ($asset->status !== MediaStatus::Ready) {
            return 'waiting';
        }

        try {
            $configured = $this->registry->configured();
        } catch (InvalidArgumentException $exception) {
            // A configuration the classification job cannot run with either: nothing will rate it.
            report($exception);

            return 'failed';
        }

        // Ready since: whatever was queued for it then has had all the time a run could take.
        $running = $asset->updated_at !== null && CarbonImmutable::instance($asset->updated_at)->greaterThan(CarbonImmutable::now()->subMinutes(self::CHECK_MINUTES));
        $answers = $asset->classifications()
            ->whereIn('status', [ClassificationStatus::Succeeded->value, ClassificationStatus::Failed->value])
            ->orderByDesc('id')
            ->get(['id', 'classifier', 'model_version', 'status']);
        $failed = false;

        foreach ($configured as $entry) {
            $answer = $answers->first(fn (MediaClassification $classification): bool => $classification->classifier === $entry['classifier']->name()
                && $classification->model_version === $entry['classifier']->modelVersion());

            if ($answer === null) {
                return $running ? 'checking' : 'stalled';
            }

            $failed = $failed || $answer->status === ClassificationStatus::Failed;
        }

        // Every one answered: a rating they decide is set by the same run a moment later.
        if ($this->decider->decide($asset, $this->registry->active())[0] !== null) {
            return $running ? 'checking' : 'stalled';
        }

        return $failed ? 'failed' : 'undecided';
    }
}
