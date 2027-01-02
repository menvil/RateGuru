<?php

namespace App\Actions\Rating;

use App\Exceptions\Rating\InvalidRatingScaleException;
use App\Models\RatingGroup;
use App\Models\RatingScale;
use App\Models\User;
use App\Services\Rating\RatingGroupMutationLock;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Deletes a regional scale nobody answered in, its options with it. One with
 * a vote or an author's answer, for any option it has had, is turned off
 * instead (SwitchRatingScaleAction): the answers keep the option pressed.
 */
final class DeleteRatingScaleAction
{
    public function __construct(private readonly RatingGroupMutationLock $mutationLock) {}

    public function handle(User $admin, RatingScale $scale): void
    {
        if (! $admin->can('update', $scale->group)) {
            throw new AuthorizationException('User is not allowed to change rating groups.');
        }

        $this->mutationLock->run($scale->rating_group_id, function (RatingGroup $group) use ($scale): void {
            $locked = RatingScale::query()->where('rating_group_id', $group->id)->lockForUpdate()->whereKey($scale->getKey())->first();

            if ($locked === null) {
                return;
            }

            if ($locked->isInUse()) {
                throw new InvalidRatingScaleException('Someone answered in this scale, so it cannot be deleted. Turn it off instead: its answers keep counting.');
            }

            $locked->delete();
        });
    }
}
