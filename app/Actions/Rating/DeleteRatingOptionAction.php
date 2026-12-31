<?php

namespace App\Actions\Rating;

use App\Exceptions\Rating\CannotDeleteVotedRatingOptionException;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Models\User;
use App\Services\Rating\RatingGroupMutationLock;
use Illuminate\Auth\Access\AuthorizationException;

final class DeleteRatingOptionAction
{
    public function __construct(
        private readonly RatingGroupMutationLock $mutationLock,
        private readonly ValidateRatingOptionTransitionAction $validateTransition,
    ) {}

    public function handle(User $admin, RatingOption $option): void
    {
        if (! $admin->can('delete', $option)) {
            throw new AuthorizationException('User is not allowed to delete rating options.');
        }

        $this->mutationLock->run($option->rating_group_id, function (RatingGroup $group) use ($option): void {
            $locked = $group->options()->lockForUpdate()->whereKey($option->getKey())->first();

            if ($locked === null) {
                return;
            }

            $this->validateTransition->ensureOwnAnswersMayChange($group);

            if ($locked->isInUse()) {
                throw new CannotDeleteVotedRatingOptionException(
                    'Rating options with votes or author answers cannot be deleted. Archive the option instead.',
                );
            }

            if ($locked->is_active) {
                $this->validateTransition->handle($group, true, false);
            }

            $locked->delete();
        });
    }
}
