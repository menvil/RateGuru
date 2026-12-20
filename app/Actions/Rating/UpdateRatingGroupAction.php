<?php

namespace App\Actions\Rating;

use App\Exceptions\Rating\InvalidRatingGroupConfigurationException;
use App\Models\RatingGroup;
use App\Models\User;
use App\Services\Rating\RatingGroupMutationLock;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;

final class UpdateRatingGroupAction
{
    /** What a saved group's editor may change. The key is fixed once the group exists. */
    private const FIELDS = ['label', 'description', 'is_active', 'sort_order', 'same_in_every_language'];

    public function __construct(private readonly RatingGroupMutationLock $mutationLock) {}

    /**
     * A group's English text, its place on the post page, whether voters see
     * it, and whether its own options read the same in every language. Its
     * translations are Translation Center's and are never touched here.
     *
     * Under the group's lock, so the options counted are the options it has:
     * an active group keeps from RatingGroup::FEWEST_OPTIONS to MOST_OPTIONS
     * active options, as the option actions keep it, and switching on a
     * group outside that is refused.
     *
     * @param  array<string, mixed>  $data
     */
    public function handle(User $admin, RatingGroup $group, array $data): RatingGroup
    {
        if (! $admin->can('update', $group)) {
            throw new AuthorizationException('User is not allowed to update rating groups.');
        }

        return $this->mutationLock->run($group->getKey(), function (RatingGroup $locked) use ($data): RatingGroup {
            $locked->fill(Arr::only($data, self::FIELDS));

            if ($locked->is_active) {
                $active = $locked->options()->active()->count();

                if (! $locked->holdsActiveOptions($active)) {
                    throw new InvalidRatingGroupConfigurationException(
                        "Rating group [{$locked->key}] has {$active} active options; "
                        .'an active group needs between '.RatingGroup::FEWEST_OPTIONS.' and '.RatingGroup::MOST_OPTIONS.'.',
                    );
                }
            }

            $locked->save();

            return $locked;
        });
    }
}
