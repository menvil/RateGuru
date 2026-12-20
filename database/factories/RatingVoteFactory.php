<?php

namespace Database\Factories;

use App\Actions\Rating\RefreshPostRatingTotalsAction;
use App\Models\Post;
use App\Models\RatingOption;
use App\Models\RatingVote;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RatingVote>
 */
class RatingVoteFactory extends Factory
{
    public function definition(): array
    {
        return [
            'post_id' => Post::factory()->published(),
            'user_id' => User::factory(),
            'rating_option_id' => RatingOption::factory(),
            'rating_group_id' => fn (array $attributes): int => RatingOption::query()
                ->findOrFail($attributes['rating_option_id'])
                ->rating_group_id,
        ];
    }

    /**
     * The stored totals the cards read (post_rating_totals), written again from the votes as every write of an
     * answer writes them: a vote made here counts on its post as one given on the site does.
     */
    public function configure(): static
    {
        return $this->afterCreating(fn (RatingVote $vote) => app(RefreshPostRatingTotalsAction::class)
            ->forPostAndGroup((int) $vote->post_id, (int) $vote->rating_group_id));
    }
}
