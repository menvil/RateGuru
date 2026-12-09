<?php

namespace App\Actions\Studio;

use App\Enums\StudioPlanStatus;
use App\Exceptions\Studio\CannotManageStudioPlanException;
use App\Exceptions\Studio\CannotRequestStudioImageAnalysisException;
use App\Models\MediaAsset;
use App\Models\StudioPlan;
use App\Models\User;
use Throwable;

/**
 * A video or GIF a Content Studio draft holds has become Ready: its analysis
 * is asked for now, as a photo's is the moment it is stored. The analysis
 * shows frames taken from the processed master — the poster's feed-sized
 * picture when they cannot be taken (StudioAnalysisImageReader::media()) —
 * and only processing makes either, so it could not be asked for any sooner.
 *
 * Asked as the administrator who gave the draft the video — its owner — of
 * every draft that still holds it. Safe to run again: a second request for
 * the same media finds the attempt that stands and starts none
 * (RequestStudioImageAnalysisAction). Never throws: the media is Ready
 * whatever happens here, and the analysis card offers to analyse it.
 */
final class AnalyseReadyStudioMediaAction
{
    public function __construct(
        private readonly RequestStudioImageAnalysisAction $requestAnalysis,
    ) {}

    public function handle(MediaAsset $asset): void
    {
        try {
            $owner = $asset->owner_user_id !== null ? User::query()->find($asset->owner_user_id) : null;

            if ($owner === null) {
                return;
            }

            $plans = StudioPlan::query()
                ->where('image_asset_id', $asset->id)
                ->where('status', StudioPlanStatus::Draft)
                ->get();

            foreach ($plans as $plan) {
                try {
                    $this->requestAnalysis->handle($owner, $plan, (int) $asset->id);
                } catch (CannotManageStudioPlanException|CannotRequestStudioImageAnalysisException) {
                    // Not configured, the owner may no longer manage plans, or
                    // the draft moved on meanwhile: nothing to ask for.
                }
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
