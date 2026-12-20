<?php

namespace App\Support\Rating;

use App\Models\Post;
use App\Models\RatingGroup;
use App\Models\RatingOption;

class RatingVoteDistribution
{
    /**
     * @return array<int, array{
     *     option: RatingOption,
     *     count: int,
     *     percent: float,
     *     label: string
     * }>
     */
    public function forPostAndGroup(Post $post, RatingGroup $group): array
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
            $option->id => (int) $option->getAttribute('vote_count'),
        ]);

        $total = (int) $counts->sum();

        return $options
            ->mapWithKeys(function ($option) use ($counts, $total): array {
                $count = (int) ($counts[$option->id] ?? 0);

                return [
                    $option->id => [
                        'option' => $option,
                        'count' => $count,
                        'percent' => $percent = $total > 0
                            ? round(($count / $total) * 100, 1)
                            : 0.0,
                        'label' => $this->label($count, $percent),
                    ],
                ];
            })
            ->all();
    }

    public function label(int $count, float $percent): string
    {
        return $count.' '.($count === 1 ? 'vote' : 'votes').' · '.number_format($percent, 0).'%';
    }
}
