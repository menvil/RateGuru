<?php

namespace App\Support\Studio;

use App\Exceptions\Studio\CannotManageStudioPlanException;

/**
 * What a write to a publication plan that was refused
 * (CannotManageStudioPlanException) is logged as and said as, reason by
 * reason, so every place that meets the same reason names it the same way:
 * the code the saves of the votes and of the discussion log their rejection
 * with (SaveStudioVotesAction, SaveStudioDiscussionTreeAction), and what the
 * two vote editors tell the administrator (StudioPlanPostVotesEditor,
 * StudioPlanDiscussionVotesEditor).
 *
 * Pure: it reads nothing and changes nothing. Who may write is the
 * StudioPlanPolicy's to say, and what a refusal changes in an editor — gone,
 * closed or in conflict — stays the editor's own.
 */
final class StudioPlanRefusal
{
    /** The code a save's rejection is logged with. */
    public static function code(CannotManageStudioPlanException $refusal): string
    {
        return match (true) {
            $refusal->isNotAllowed() => 'access_denied',
            $refusal->isGone() => 'plan_gone',
            $refusal->isNotDraft() => 'not_draft',
            $refusal->isStale() => 'stale_version',
            default => 'unavailable',
        };
    }

    /** What a vote editor says when its votes were not saved. */
    public static function votesMessage(CannotManageStudioPlanException $refusal): string
    {
        return match (true) {
            $refusal->isGone() => 'This draft was deleted, so its votes can’t be changed any more.',
            $refusal->isNotDraft() => 'This plan is no longer a draft, so its votes can’t be changed here.',
            $refusal->isStale() => 'Someone changed this draft meanwhile, so nothing was saved. Reload to see their changes.',
            default => 'You can’t manage publication plans any more, so nothing was saved.',
        };
    }
}
