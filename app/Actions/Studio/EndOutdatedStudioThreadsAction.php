<?php

namespace App\Actions\Studio;

use App\Actions\Studio\Concerns\LocksStudioPlanDraft;
use App\Enums\StudioDiscussionGenerationError;
use App\Enums\StudioDiscussionGenerationStatus;
use App\Exceptions\Studio\CannotManageStudioPlanException;
use App\Models\StudioPlan;
use App\Models\StudioPlanDiscussionGeneration;
use App\Models\StudioPlanImageAnalysis;
use App\Models\User;
use App\Support\Observability\DomainLogger;
use App\Support\StudioAi\StudioPostTextContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Ends the plan's threads still being written — its discussion generations
 * on their way — that were asked for in another language, for other media,
 * or from another analysis of its media, than the plan has now
 * (docs/architecture/studio-plans.md, "The editor"): all are in what a
 * generation keeps of its context, so none of them could ever be taken in —
 * CompleteStudioDiscussionGenerationAction would end it as stale_context once
 * it is written. Ended so now, it stands in the way of no thread written for
 * the post as it is: one still waiting is never sent at all (its job finds
 * nothing to claim), and one already running keeps nothing of its answer.
 *
 * Asked for when the post is written again in a language just chosen, before
 * its thread is. In one transaction, in the project's locking order: the
 * administrator's `users` row, the plan — still a Draft; its version is
 * neither asked nor changed, since nothing of it is written — its photo
 * analysis, then the generations on their way. A generation asked for in the
 * post's language, for its media and from the analysis it has, is left to go
 * on.
 */
final class EndOutdatedStudioThreadsAction
{
    use LocksStudioPlanDraft;

    public function __construct(private readonly DomainLogger $logger) {}

    /**
     * @return int how many generations were ended
     *
     * @throws CannotManageStudioPlanException when the administrator may not, or the plan is gone or past its Draft
     */
    public function handle(User $admin, StudioPlan $plan): int
    {
        if (! $admin->can('manage-studio-plans')) {
            throw CannotManageStudioPlanException::becauseUserIsNotAllowed();
        }

        $now = CarbonImmutable::now();

        /** @var list<StudioPlanDiscussionGeneration> $ended */
        $ended = DB::transaction(function () use ($admin, $plan, $now): array {
            $this->lockAdministratorAndAuthor($admin);

            $locked = StudioPlan::query()->whereKey($plan->getKey())->lockForUpdate()->first();

            if ($locked === null) {
                throw CannotManageStudioPlanException::becausePlanIsGone();
            }

            if (! $locked->isDraft()) {
                throw CannotManageStudioPlanException::becausePlanIsNotDraft();
            }

            $analysis = StudioPlanImageAnalysis::query()->where('studio_plan_id', $locked->id)->lockForUpdate()->first();
            $photo = StudioPostTextContext::of($locked->analysedImageAssetId(), $analysis);
            $ended = [];

            $onTheirWay = StudioPlanDiscussionGeneration::query()
                ->where('studio_plan_id', $locked->id)
                ->whereIn('status', [StudioDiscussionGenerationStatus::Queued->value, StudioDiscussionGenerationStatus::Running->value])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($onTheirWay as $generation) {
                $language = $generation->parameters['language'] ?? null;
                $outdated = (is_string($language) && $language !== $locked->language)
                    || $photo === null
                    || $generation->source_image_asset_id !== $photo->imageAssetId
                    || ! hash_equals($generation->source_analysis_hash, $photo->analysisHash);

                if (! $outdated) {
                    continue;
                }

                $generation->forceFill([
                    'status' => StudioDiscussionGenerationStatus::Failed,
                    'error_code' => StudioDiscussionGenerationError::StaleContext,
                    'finished_at' => $now,
                ])->save();

                $ended[] = $generation;
            }

            return $ended;
        });

        foreach ($ended as $generation) {
            $this->logger->warning('studio.discussion_generation.failed', [
                'studio_plan_id' => $generation->studio_plan_id,
                'generation_id' => $generation->id,
                'attempt_id' => $generation->attempt_id,
                'mode' => $generation->mode->value,
                'target_node_id' => $generation->targetNodeId(),
                'status' => StudioDiscussionGenerationStatus::Failed->value,
                'error_code' => StudioDiscussionGenerationError::StaleContext->value,
                'reason' => 'outdated',
            ]);
        }

        return count($ended);
    }
}
