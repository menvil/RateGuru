<?php

namespace App\Queries\Media;

use App\Enums\ClassificationStatus;
use App\Enums\ContentRating;
use App\Enums\ContentRatingSource;
use App\Enums\MediaStatus;
use App\Models\MediaAsset;
use App\Models\MediaClassification;
use App\Services\Media\Classification\MediaClassifierRegistry;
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
 * - `checking`: a configured classifier is still to answer about it;
 * - `failed`: every one has answered and one failed, leaving it unrated;
 * - `undecided`: every one answered and none decides (shadow ones only);
 * - `unconfigured`: no classifier is configured on this server, so nothing
 *   rates it but a person.
 *
 * None for media that could not be processed: there is nothing to rate.
 */
final class MediaRatingStatusQuery
{
    public function __construct(private readonly MediaClassifierRegistry $registry) {}

    /** @return 'moderator'|'automatic'|'waiting'|'checking'|'failed'|'undecided'|'unconfigured'|null */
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

        $answers = $asset->classifications()
            ->whereIn('status', [ClassificationStatus::Succeeded->value, ClassificationStatus::Failed->value])
            ->orderByDesc('id')
            ->get(['id', 'classifier', 'model_version', 'status']);
        $failed = false;

        foreach ($configured as $entry) {
            $answer = $answers->first(fn (MediaClassification $classification): bool => $classification->classifier === $entry['classifier']->name()
                && $classification->model_version === $entry['classifier']->modelVersion());

            if ($answer === null) {
                return 'checking';
            }

            $failed = $failed || $answer->status === ClassificationStatus::Failed;
        }

        return $failed ? 'failed' : 'undecided';
    }
}
