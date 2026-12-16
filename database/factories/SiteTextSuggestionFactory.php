<?php

namespace Database\Factories;

use App\Enums\SiteTextSuggestionKind;
use App\Enums\SiteTextSuggestionStatus;
use App\Models\SiteTextSuggestion;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SiteTextSuggestion>
 */
class SiteTextSuggestionFactory extends Factory
{
    /**
     * A translator's suggestion for Bulgarian's "Hot", waiting.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'locale' => 'bg',
            'key' => 'ui.nav.hot',
            'kind' => SiteTextSuggestionKind::Translation,
            'current' => 'Популярни',
            'english' => 'Hot',
            'proposed' => 'Актуални',
            'why' => null,
            'status' => SiteTextSuggestionStatus::Open,
            'author_id' => User::factory()->translator(),
        ];
    }
}
