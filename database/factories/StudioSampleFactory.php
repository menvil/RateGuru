<?php

namespace Database\Factories;

use App\Enums\StudioSampleKind;
use App\Enums\StudioSampleStatus;
use App\Models\StudioSample;
use App\Models\StudioSampleImport;
use App\Support\StudioAi\StudioSampleText;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StudioSample>
 */
class StudioSampleFactory extends Factory
{
    protected $model = StudioSample::class;

    /**
     * A kept English comment in the library, of a saved import, its hash,
     * words and emoji worked out from its text as the library does.
     */
    public function definition(): array
    {
        $text = $this->faker->unique()->sentence(6);

        return [
            'studio_sample_import_id' => StudioSampleImport::factory()->saved(),
            'kind' => StudioSampleKind::Comment,
            'text' => $text,
            'text_hash' => StudioSampleText::hash($text),
            'language' => 'en',
            'intents' => ['compliment'],
            'abouts' => ['smile'],
            'forms' => ['sentence'],
            'tones' => ['tender'],
            'word_count' => StudioSampleText::wordCount($text),
            'has_emoji' => StudioSampleText::hasEmoji($text),
            'reply_to_sample_id' => null,
            'status' => StudioSampleStatus::Kept,
            'excluded_at' => null,
            'random_key' => StudioSample::newRandomKey(),
        ];
    }

    /** With this text, its hash, words and emoji worked out from it. */
    public function text(string $text): static
    {
        return $this->state(fn (): array => [
            'text' => $text,
            'text_hash' => StudioSampleText::hash($text),
            'word_count' => StudioSampleText::wordCount($text),
            'has_emoji' => StudioSampleText::hasEmoji($text),
        ]);
    }

    public function kind(StudioSampleKind $kind): static
    {
        return $this->state(fn (): array => ['kind' => $kind]);
    }

    /** Waiting, with its import, for the administrator's review. */
    public function pending(?StudioSampleImport $import = null): static
    {
        return $this->state(fn (): array => [
            'status' => StudioSampleStatus::Pending,
            'studio_sample_import_id' => $import->id ?? StudioSampleImport::factory()->review(),
        ]);
    }

    public function excluded(): static
    {
        return $this->state(fn (): array => ['excluded_at' => now()]);
    }
}
