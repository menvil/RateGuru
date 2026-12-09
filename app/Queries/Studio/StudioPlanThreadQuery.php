<?php

namespace App\Queries\Studio;

use App\Actions\Studio\ApplyStudioDiscussionGenerationAction;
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
 * is on its way, ready to be taken in, out of date, or why the last one
 * wrote nothing; how many comments the discussion has; and whether the
 * thread taken in was written for other texts, or in another language, than
 * the post has now.
 */
final class StudioPlanThreadQuery
{
    public function __construct(private readonly ApplyStudioDiscussionGenerationAction $apply) {}

    /**
     * Where the plan's newest whole thread is: on its way; written and about
     * to be taken in; out of date — written for the post, photo or Personas
     * as they were before a save, a re-run analysis or a change of a
     * Persona, so the plan can no longer take it in and the paid thread
     * would be lost unseen; failed for another reason; or taken in, or none
     * asked for.
     *
     * @return array{phase: 'writing'|'ready'|'stale'|'failed'|'written'|'none', comments: int, error: string|null}
     */
    public function progress(StudioPlan $plan, CarbonImmutable $now): array
    {
        $last = StudioPlanDiscussionGeneration::query()
            ->where('studio_plan_id', $plan->id)
            ->where('mode', StudioDiscussionGenerationMode::FullDiscussion)
            ->latest('id')
            ->first();
        $comments = $plan->discussionNodes()->count();
        $state = fn (string $phase, ?string $error = null): array => ['phase' => $phase, 'comments' => $comments, 'error' => $error];

        if ($last === null || $last->applied_at !== null) {
            return $state($comments > 0 ? 'written' : 'none');
        }

        if ($last->isUnderway($now)) {
            return $state('writing');
        }

        if ($last->status === StudioDiscussionGenerationStatus::Completed) {
            return $state($this->apply->fits($plan, $last) ? 'ready' : 'stale');
        }

        $error = $last->error_code ?? StudioDiscussionGenerationError::UnexpectedFailure;

        return $error === StudioDiscussionGenerationError::StaleContext ? $state('stale') : $state('failed', $error->message());
    }

    /**
     * The thread a Draft's discussion was taken in as: whether there is one,
     * how many comments the discussion has, whether the whole tree taken in
     * last was written for other texts than the plan holds now, and the
     * language it stands for — the one it was kept for, or else the one it
     * was written in.
     *
     * @return array{has: bool, comments: int, staleTexts: bool, writtenIn: string|null}
     */
    public function takenIn(?StudioPlan $plan): array
    {
        $comments = $plan !== null && $plan->isDraft() ? $plan->discussionNodes()->count() : 0;
        $tree = $plan !== null && $comments > 0 ? StudioPlanDiscussionGeneration::lastTreeTakenIn((int) $plan->id) : null;
        // Kept as is for a language since: the thread stands for that one (KeepStudioDiscussionAction).
        $language = $tree?->parameters['kept_language'] ?? $tree?->parameters['language'] ?? null;

        return [
            'has' => $tree !== null,
            'comments' => $comments,
            'staleTexts' => $tree?->writtenForOtherTexts(StudioDiscussionContext::textFingerprint($plan?->title, $plan?->description)) ?? false,
            'writtenIn' => is_string($language) && $language !== '' ? $language : null,
        ];
    }
}
