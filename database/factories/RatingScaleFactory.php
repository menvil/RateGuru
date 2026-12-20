<?php

namespace Database\Factories;

use App\Models\RatingGroup;
use App\Models\RatingScale;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<RatingScale>
 */
class RatingScaleFactory extends Factory
{
    public function definition(): array
    {
        return [
            'rating_group_id' => RatingGroup::factory(),
            'key' => 'scale_'.Str::lower((string) Str::ulid()),
            'name' => fake()->unique()->words(2, true),
            'countries' => ['DE'],
            'same_in_every_language' => false,
            'is_active' => true,
            'sort_order' => 10,
        ];
    }
}
