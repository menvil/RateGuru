<?php

namespace App\Queries\Studio;

use App\Enums\StudioDiscussionGenerationError;
use App\Enums\StudioDiscussionGenerationMode;
use App\Enums\StudioDiscussionGenerationStatus;
use App\Models\StudioPlan;
use App\Models\StudioPlanDiscussionGeneration;
use App\Support\StudioAi\StudioDiscussionContext;
use Carbon\CarbonImmutable;

/**
 * What the editor's Post step says of a plan's thread, read here so the
 * step's components never reach the generations themselves
 * (docs/architecture/studio-plans.md, "The editor"): whether a whole thread
 * is on its way, or why the last one wrote nothing; how many comments the
 * discussion has; and whether the thread taken in was written for other
 * texts, or in another language, than the post has now.
 */
final class StudioPlanThreadQuery
{
    /**
     * Where the plan's thread is: a whole one on its way, the last one
     * failed — but for one its plan moved on from, which is no failure to
     * show — written, or none yet.
     *
     * @return array{phase: 'writing'|'failed'|'written'|'none', comments: int, error: string|null}
     */
    public function progress(StudioPlan $plan, CarbonImmutable $now): array
    {
        $last = StudioPlanDiscussionGeneration::query()
            ->where('studio_plan_id', $plan->id)
            ->where('mode', StudioDiscussionGenerationMode::FullDiscussion)
            ->latest('id')
            ->first();
        $comments = $plan->discussionNodes()->count();
        $error = $last !== null && $last->applied_at === null && $last->status === StudioDiscussionGenerationStatus::Failed
            ? ($last->error_code ?? StudioDiscussionGenerationError::UnexpectedFailure)
            : null;

        return match (true) {
            $last !== null && $last->isUnderway($now) => ['phase' => 'writing', 'comments' => $comments, 'error' => null],
            $error !== null && $error !== StudioDiscussionGenerationError::StaleContext => ['phase' => 'failed', 'comments' => $comments, 'error' => $error->message()],
            default => ['phase' => $comments > 0 ? 'written' : 'none', 'comments' => $comments, 'error' => null],
        };
    }

    /**
     * The thread a Draft's discussion was taken in as: whether there is one,
     * how many comments the discussion has, whether the whole tree taken in
     * last was written for other texts than the plan holds now, and the
     * language it was written in.
     *
     * @return array{has: bool, comments: int, staleTexts: bool, writtenIn: string|null}
     */
    public function takenIn(?StudioPlan $plan): array
    {
        $comments = $plan !== null && $plan->isDraft() ? $plan->discussionNodes()->count() : 0;
        $tree = $plan !== null && $comments > 0 ? StudioPlanDiscussionGeneration::lastTreeTakenIn((int) $plan->id) : null;
        $language = $tree?->parameters['language'] ?? null;

        return [
            'has' => $tree !== null,
            'comments' => $comments,
            'staleTexts' => $tree?->writtenForOtherTexts(StudioDiscussionContext::textFingerprint($plan?->title, $plan?->description)) ?? false,
            'writtenIn' => is_string($language) && $language !== '' ? $language : null,
        ];
    }
}
