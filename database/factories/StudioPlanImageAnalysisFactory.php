<?php

namespace Database\Factories;

use App\Enums\StudioImageAnalysisError;
use App\Enums\StudioImageAnalysisStatus;
use App\Models\StudioPlan;
use App\Models\StudioPlanImageAnalysis;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use LogicException;

/**
 * @extends Factory<StudioPlanImageAnalysis>
 */
class StudioPlanImageAnalysisFactory extends Factory
{
    protected $model = StudioPlanImageAnalysis::class;

    /** A queued attempt for the photo of a plan made with one. */
    public function definition(): array
    {
        return [
            'studio_plan_id' => StudioPlan::factory()->withImage(),
            'source_image_asset_id' => fn (array $attributes): int => (int) (StudioPlan::query()->whereKey($attributes['studio_plan_id'])->value('image_asset_id')
                ?? throw new LogicException('A plan without a photo has nothing to analyse: make it withImage().')),
            'status' => StudioImageAnalysisStatus::Queued,
            'attempt_id' => (string) Str::uuid(),
            'requested_at' => now(),
        ];
    }

    /** About this plan's photo as it is now. */
    public function forPlan(StudioPlan $plan): static
    {
        return $this->state(fn (): array => [
            'studio_plan_id' => $plan->id,
            // A boost's media is the post's it comments on.
            'source_image_asset_id' => $plan->analysedImageAssetId()
                ?? throw new LogicException('A plan without a photo has nothing to analyse: make it withImage().'),
        ]);
    }

    public function running(): static
    {
        return $this->state(fn (): array => [
            'status' => StudioImageAnalysisStatus::Running,
            'started_at' => now(),
        ]);
    }

    /** Completed, with a valid description and the call that gave it. */
    public function completed(?array $result = null): static
    {
        return $this->state(fn (): array => [
            'status' => StudioImageAnalysisStatus::Completed,
            'started_at' => now(),
            'finished_at' => now(),
            'result' => $result ?? self::description(),
            'model' => 'gpt-4.1-mini-2025-04-14',
            'request_id' => 'resp_'.Str::random(12),
            'input_tokens' => 900,
            'output_tokens' => 140,
            'total_tokens' => 1040,
            'latency_ms' => 3200,
        ]);
    }

    public function failed(StudioImageAnalysisError $error = StudioImageAnalysisError::ProviderUnavailable): static
    {
        return $this->state(fn (): array => [
            'status' => StudioImageAnalysisStatus::Failed,
            'started_at' => now(),
            'error_code' => $error,
        ]);
    }

    /**
     * What a visitor notices, as the post's request writes it into a
     * description — the factory's, with these fields replaced.
     *
     * @param  array<string, mixed>  $overrides
     * @return array{presentation: string, body: string, face: string, hair_and_style: string, pose_and_mood: string, about_her: list<string>, in_scene: list<string>}
     */
    public static function viewerNotes(array $overrides = []): array
    {
        /** @var array{presentation: string, body: string, face: string, hair_and_style: string, pose_and_mood: string, about_her: list<string>, in_scene: list<string>} */
        return array_replace([
            'presentation' => 'presents as a woman',
            'body' => 'slim, tanned, a small tattoo on the hip',
            'face' => 'smiling, looking straight at the camera',
            'hair_and_style' => 'long dark hair, red lipstick, a silver necklace',
            'pose_and_mood' => 'leaning on a railing, relaxed and playful',
            'about_her' => ['her smile', 'the silver necklace', 'her long dark hair', 'the tattoo on her hip'],
            'in_scene' => ['a sea view behind her', 'a white railing'],
        ], $overrides);
    }

    /**
     * A description as the analysis row keeps one: without what a visitor
     * notices, as an analysis written before the post and its photo were one
     * request is — or with it, given as `viewer_notes`.
     *
     * @return array<string, string|list<string>>
     */
    public static function description(array $overrides = []): array
    {
        return array_replace([
            'summary' => 'A brown dog runs across a sandy beach towards the sea.',
            'subjects' => ['brown dog', 'sea', 'sandy beach'],
            'actions' => ['the dog is running'],
            'setting' => 'An open beach on an overcast day.',
            'composition' => 'Wide shot at ground level, the dog in the left third, soft light.',
            'notable_details' => ['a red collar', 'footprints in the sand'],
            'visible_text' => [],
            'uncertainties' => ['the breed of the dog'],
        ], $overrides);
    }
}
