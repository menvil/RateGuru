<?php

namespace Database\Factories;

use App\Models\SiteTextBatch;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SiteTextBatch>
 */
class SiteTextBatchFactory extends Factory
{
    /**
     * An empty batch an administrator made.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'created_by' => User::factory()->admin(),
        ];
    }
}
