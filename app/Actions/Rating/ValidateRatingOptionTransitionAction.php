<?php

namespace App\Actions\Rating;

use App\Exceptions\Rating\InvalidRatingGroupConfigurationException;
use App\Models\RatingGroup;

final class ValidateRatingOptionTransitionAction
{
    /**
     * Refuses a change to the question's own answers other than their words while it has a regional scale,
     * switched on or off: they are the line its scales' options lie over, and one added, removed, switched or
     * moved would move every scale's stretches and the votes read by them (docs/rating/configurable-voting.md,
     * "Regional scales"). Run under the question's lock.
     */
    public function ensureOwnAnswersMayChange(RatingGroup $group): void
    {
        if ($group->scales()->exists()) {
            throw new InvalidRatingGroupConfigurationException(
                "Rating group [{$group->key}] has regional scales: its own options can only be renamed.",
            );
        }
    }

    public function handle(RatingGroup $group, bool $currentlyActive, bool $willBeActive): void
    {
        if ($currentlyActive === $willBeActive) {
            return;
        }

        $active = $group->options()->active()->count();

        $allowed = $willBeActive ? $group->hasRoomForActiveOption($active) : $group->canSpareActiveOption($active);

        if (! $allowed) {
            throw new InvalidRatingGroupConfigurationException(
                "Rating group [{$group->key}] must keep between "
                .RatingGroup::FEWEST_OPTIONS.' and '.RatingGroup::MOST_OPTIONS.' active options.',
            );
        }
    }
}
