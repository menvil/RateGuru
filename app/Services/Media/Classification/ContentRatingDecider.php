<?php

namespace App\Services\Media\Classification;

use App\Enums\ClassificationMode;
use App\Enums\ClassificationStatus;
use App\Enums\ContentRating;
use App\Models\MediaAsset;
use App\Models\MediaClassification;

/**
 * Decides an asset's rating from its active classifiers' answers, by the
 * thresholds in media.classification.nsfw_thresholds (a classifier's name,
 * then a category and the score from which it makes a picture NSFW):
 *
 *   - NSFW as soon as one answer meets one of its classifier's thresholds;
 *   - SFW once every active classifier has answered and none met one;
 *   - no decision while one has not answered yet, or failed, and none met
 *     one: the rating stays as it is.
 *
 * An answer is the classifier's latest at its model version, whatever mode it
 * was given in: one recorded in shadow mode says the same as an active one.
 */
final class ContentRatingDecider
{
    /**
     * @param  list<array{classifier: MediaContentClassifier, mode: ClassificationMode, cascade: bool}>  $active
     * @return array{0: ContentRating|null, 1: array<string, float>} the decision, and the deciding answers' highest score per category
     */
    public function decide(MediaAsset $asset, array $active): array
    {
        $scores = [];
        $answeredAll = $active !== [];

        foreach ($active as $entry) {
            $answer = self::answer($asset, $entry['classifier']);

            if ($answer === null || $answer->status !== ClassificationStatus::Succeeded) {
                $answeredAll = false;

                continue;
            }

            foreach ((array) $answer->scores as $category => $score) {
                $scores[$category] = max($scores[$category] ?? 0.0, (float) $score);
            }

            if (self::meetsThreshold($entry['classifier'], (array) $answer->scores)) {
                return [ContentRating::Nsfw, $scores];
            }
        }

        return [$answeredAll ? ContentRating::Sfw : null, $scores];
    }

    /**
     * Whether the classifiers before $index in $active already make the asset
     * NSFW: a cascading classifier after them is then not asked.
     *
     * @param  list<array{classifier: MediaContentClassifier, mode: ClassificationMode, cascade: bool}>  $active
     */
    public function nsfwBefore(MediaAsset $asset, array $active, int $index): bool
    {
        foreach (array_slice($active, 0, $index) as $entry) {
            $answer = self::answer($asset, $entry['classifier']);

            if ($answer?->status === ClassificationStatus::Succeeded && self::meetsThreshold($entry['classifier'], (array) $answer->scores)) {
                return true;
            }
        }

        return false;
    }

    private static function answer(MediaAsset $asset, MediaContentClassifier $classifier): ?MediaClassification
    {
        return $asset->classifications()
            ->where('classifier', $classifier->name())
            ->where('model_version', $classifier->modelVersion())
            ->whereIn('status', [ClassificationStatus::Succeeded, ClassificationStatus::Failed])
            ->latest('id')
            ->first();
    }

    /** @param  array<string, mixed>  $scores */
    private static function meetsThreshold(MediaContentClassifier $classifier, array $scores): bool
    {
        foreach ((array) config("media.classification.nsfw_thresholds.{$classifier->name()}", []) as $category => $threshold) {
            if (is_numeric($threshold) && is_numeric($scores[$category] ?? null) && (float) $scores[$category] >= (float) $threshold) {
                return true;
            }
        }

        return false;
    }
}
