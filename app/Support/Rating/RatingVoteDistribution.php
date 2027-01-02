<?php

namespace App\Support\Rating;

use App\Models\Post;
use App\Models\PostRatingTotal;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use Illuminate\Database\Eloquent\Collection;

class RatingVoteDistribution
{
    /**
     * @param  Collection<int, RatingOption>|null  $view
     * @return array<int, array{
     *     option: RatingOption,
     *     count: int,
     *     percent: float,
     *     label: string
     * }>  by option, in the order of the options read in: the question's own, archived ones too, unless $view names
     *      the buttons the viewer sees (ViewerRatingScales::buttonsOf())
     */
    public function forPostAndGroup(Post $post, RatingGroup $group, ?Collection $view = null): array
    {
        // Each option's answers on the post as stored (post_rating_totals), never its votes counted: one read of the
        // options with their row each beside them (docs/rating/configurable-voting.md, "Stored totals").
        $options = $group->options()
            ->ordered()
            ->withSum(['totals as vote_count' => fn ($query) => $query
                ->where('post_id', $post->id)
                ->where('rating_group_id', $group->id)], 'votes')
            ->get();

        $counts = $options->mapWithKeys(fn (RatingOption $option): array => [
            (int) $option->id => (int) $option->getAttribute('vote_count'),
        ])->all();

        // Answers given in a regional scale, read in the question's own by how they overlap
        // (docs/rating/configurable-voting.md, "Regional scales"): a read of their totals only where it has one.
        $scaled = $group->hasScales();

        if ($scaled) {
            $counts += PostRatingTotal::query()
                ->where('post_id', $post->id)
                ->where('rating_group_id', $group->id)
                ->whereIn('rating_option_id', RatingOption::query()->select('id')->where('rating_group_id', $group->id)->whereNotNull('rating_scale_id'))
                ->pluck('votes', 'rating_option_id')
                ->mapWithKeys(fn (mixed $votes, mixed $optionId): array => [(int) $optionId => (int) $votes])
                ->all();
        }

        $line = $scaled ? RatingScaleLine::forGroup($group, $options) : RatingScaleLine::of($options);
        $shown = $view ?? $options;
        $results = $line->results($counts, array_values(array_map(intval(...), $shown->modelKeys())));

        return $shown
            ->mapWithKeys(fn (RatingOption $option): array => [
                $option->id => [
                    'option' => $option,
                    'count' => $results[$option->id]['count'],
                    'percent' => $percent = $results[$option->id]['percent'],
                    'label' => $this->label($results[$option->id]['count'], $percent),
                ],
            ])
            ->all();
    }

    public function label(int $count, float $percent): string
    {
        return $count.' '.($count === 1 ? 'vote' : 'votes').' · '.number_format($percent, 0).'%';
    }
}
