<?php

namespace App\Support\StudioAi;

use App\Enums\StudioDiscussionGenerationMode;
use App\Models\StudioPlan;
use App\Models\StudioPlanDiscussionGeneration;
use App\Support\Studio\StudioBoostThread;
use App\Support\Studio\StudioDiscussionValidationRules;

/**
 * Everything one thread generation asks, as the code decided it when it was
 * asked for: the mode, the context it is written from, its slots — each with
 * its Persona and its time (StudioThreadPlanner) — the latest moment a
 * comment may come, and, for a comment written again, that comment
 * (StudioDiscussionContext::scope()), and whether everyone shown is a
 * verified adult. For a boost, besides, the comments already under the post
 * its slots answer.
 */
final readonly class StudioDiscussionPrompt
{
    /**
     * What a generation asks, from the context the plan has now: its slots as
     * they were decided, every one given to a Persona the context has and
     * in the post's language — a reply to a comment already under a boost's
     * post in that comment's instead, when it was decided so — whatever
     * languages its Persona writes; the comment it writes again, as the
     * discussion holds it; and the latest moment the plan's date leaves. None
     * when the discussion no longer holds that comment, or what the
     * generation keeps is no thread.
     *
     * Everyone shown is a verified adult as the generation kept the
     * administrator's answer about a member's post; with none kept, only
     * while the plan is about Content Studio's own media — a plan that
     * targets a member's post now is never written as verified without an
     * answer.
     */
    public static function for(StudioPlanDiscussionGeneration $generation, StudioDiscussionContext $context, StudioPlan $plan): ?self
    {
        $scope = $generation->mode->isTargeted() ? $context->scope($generation->mode, $generation->targetNodeId()) : [];
        $slots = StudioThreadSlot::listFrom($generation->parameters['slots'] ?? null);

        if ($scope === null || $slots === null || $slots === [] || ($generation->mode->isTargeted() && count($slots) !== 1)) {
            return null;
        }

        $posted = [];

        foreach ($slots as $slot) {
            $answersPosted = $slot->replyTo !== null && str_starts_with($slot->replyTo, StudioBoostThread::ALIAS);
            $comment = $answersPosted ? $context->thread?->named((string) $slot->replyTo) : null;

            // A reply to a comment already under the post answers one the
            // post still shows, on the post itself: gone, hidden or a reply
            // now, the thread was written for what is no longer there.
            if ($answersPosted && ($comment === null || ! $comment['repliable'])) {
                return null;
            }

            if ($comment !== null) {
                $posted[(string) $slot->replyTo] = $comment['id'];
            }

            // Every comment is in the post's language — a reply to a comment already there may be in that one's —
            // never in another its Persona happens to write.
            if ($context->persona($slot->personaUserId) === null || ! in_array($slot->language, [$context->language, $comment['language'] ?? null], true)) {
                return null;
            }
        }

        return new self(
            mode: $generation->mode,
            context: $context,
            slots: $slots,
            adultsConfirmed: $generation->adultsConfirmed() ?? ! $plan->targetsMemberPost(),
            latestOffsetSeconds: StudioDiscussionValidationRules::latestOffsetFor($plan->publication_mode, $plan->publish_at),
            scope: $scope,
            posted: $posted,
        );
    }

    /**
     * @param  list<StudioThreadSlot>  $slots
     * @param  bool  $adultsConfirmed  whether everyone shown is a verified adult: always for Content Studio's own media; for a member's post, the administrator's answer for this request
     * @param  list<int>  $scope  the comment written again, by id
     * @param  array<string, int>  $posted  the comments already under a boost's post its slots answer, by name
     */
    public function __construct(
        public StudioDiscussionGenerationMode $mode,
        public StudioDiscussionContext $context,
        public array $slots,
        public bool $adultsConfirmed,
        public int $latestOffsetSeconds = 0,
        public array $scope = [],
        public array $posted = [],
    ) {}
}
