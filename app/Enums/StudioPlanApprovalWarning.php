<?php

namespace App\Enums;

/**
 * Something about a plan an administrator should know before approving it,
 * which never stands in the way of the approval
 * (StudioPlanApprovalPreflight::warnings()): a stable code and what it says.
 */
enum StudioPlanApprovalWarning: string
{
    case PostHasOpenPlan = 'post_has_open_plan';
    case PersonaAlreadyCommented = 'persona_already_commented';

    public function message(): string
    {
        return match ($this) {
            self::PostHasOpenPlan => 'Another plan still writes on this post: its comments come beside these.',
            self::PersonaAlreadyCommented => 'A persona of these comments already commented on the post, or is to in another plan: it would comment there again.',
        };
    }
}
