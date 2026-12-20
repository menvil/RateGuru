<?php

namespace App\Actions\Rating;

use App\Exceptions\Rating\InvalidRatingScaleException;
use App\Models\RatingGroup;
use App\Models\RatingScale;
use App\Models\User;
use App\Services\Rating\RatingGroupMutationLock;
use App\Support\Geo\Countries;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Switches a regional scale on or off (docs/rating/configurable-voting.md,
 * "Regional scales"). Off, nobody sees its buttons: its countries see the
 * question's own answers, or another scale they are added to, and its votes
 * are still read by the stretches its options had. On again, it takes its
 * countries back — refused while another scale switched on has one of them,
 * or once the question's own answers no longer match its stretches.
 */
final class SwitchRatingScaleAction
{
    public function __construct(private readonly RatingGroupMutationLock $mutationLock) {}

    public function handle(User $admin, RatingScale $scale, bool $on): RatingScale
    {
        if (! $admin->can('update', $scale->group)) {
            throw new AuthorizationException('User is not allowed to change rating groups.');
        }

        return $this->mutationLock->run($scale->rating_group_id, function (RatingGroup $group) use ($scale, $on): RatingScale {
            $locked = RatingScale::query()->where('rating_group_id', $group->id)->lockForUpdate()->find($scale->getKey());

            if ($locked === null) {
                throw new InvalidRatingScaleException('This scale is gone: it was deleted since the page was opened.');
            }

            if ($locked->is_active === $on) {
                return $locked;
            }

            if ($on) {
                $this->ensureMaySwitchOn($group, $locked);
            }

            $locked->update(['is_active' => $on]);

            return $locked;
        });
    }

    private function ensureMaySwitchOn(RatingGroup $group, RatingScale $scale): void
    {
        $taken = [];

        foreach ($group->scales()->active()->whereKeyNot($scale->id)->get() as $other) {
            foreach ($scale->countries ?? [] as $code) {
                if ($other->hasCountry($code)) {
                    $taken[] = Countries::name($code)." (in {$other->name})";
                }
            }
        }

        if ($taken !== []) {
            throw new InvalidRatingScaleException('Its countries see another scale now: '.implode(', ', $taken).'. Take them out of it first.');
        }

        $options = $scale->currentOptions();
        $length = $group->options()->active()->whereNull('archived_at')->count();
        $end = 0.0;

        foreach ($options as $option) {
            if (abs((float) $option->range_from - $end) > 1e-9) {
                $end = -1.0;

                break;
            }

            $end = (float) $option->range_to;
        }

        if ($options->count() < RatingGroup::FEWEST_OPTIONS || abs($end - $length) > 1e-9) {
            throw new InvalidRatingScaleException('The question’s own options changed since this scale was turned off, and its options no longer lie over them. Add a new scale instead.');
        }
    }
}
