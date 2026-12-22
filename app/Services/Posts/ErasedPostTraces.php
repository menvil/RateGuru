<?php

namespace App\Services\Posts;

use App\Models\StudioPlan;
use App\Models\StudioPlanImageAnalysis;
use App\Models\StudioPlanTextGeneration;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\DatabaseNotification;

/**
 * What is said of a post outside its own graph, which outlives an ordinary
 * purge and must not outlive an erasure: the notifications that quote its
 * title, and Content Studio's texts for it and its reading of the photo. The
 * plan itself stays — what was done and when is the Studio's own record.
 *
 * Runs before the posts go: a plan that comments on a post is found by it.
 */
final readonly class ErasedPostTraces
{
    /**
     * @param  list<int>  $postIds
     * @param  list<int>  $assetIds
     */
    public function forget(array $postIds, array $assetIds): void
    {
        DatabaseNotification::query()->whereIn('data->post_id', $postIds)->delete();

        $plans = StudioPlan::query()
            ->where(fn (Builder $about) => $about->whereIn('image_asset_id', $assetIds)->orWhereIn('target_post_id', $postIds))
            ->pluck('id');

        if ($plans->isEmpty()) {
            return;
        }

        StudioPlanImageAnalysis::query()->whereIn('studio_plan_id', $plans)->delete();
        StudioPlanTextGeneration::query()->whereIn('studio_plan_id', $plans)->delete();
        StudioPlan::query()->whereKey($plans)->update(['title' => null, 'description' => null, 'source_url' => null]);
    }
}
