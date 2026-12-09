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
 * (StudioDiscussionContext::scope()). For a boost, besides, the comments
 * already under the post its slots answer, and whether the adult register
 * was confirmed for this one request.
 */
final readonly class StudioDiscussionPrompt
{
    /**
     * What a generation asks, from the context the plan has now: its slots as
     * they were decided, every one given to a Persona the context has, in a
     * language that Persona writes; the
     * comment it writes again, as the discussion holds it; and the latest
     * moment the plan's date leaves. None when the discussion no longer holds
     * that comment, or what the generation keeps is no thread.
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
            $persona = $context->persona($slot->personaUserId);

            // A slot is in a language its Persona writes, whenever it says any.
            if ($persona === null || ($persona->languages !== [] && ! $persona->writes($slot->language))) {
                return null;
            }

            // A reply to a comment already under the post answers one the
            // post still shows, on the post itself: gone, hidden or a reply
            // now, the thread was written for what is no longer there.
            if ($slot->replyTo !== null && str_starts_with($slot->replyTo, StudioBoostThread::ALIAS)) {
                $comment = $context->thread?->named($slot->replyTo);

                if ($comment === null || ! $comment['repliable']) {
                    return null;
                }

                $posted[$slot->replyTo] = $comment['id'];
            }
        }

        return new self(
            mode: $generation->mode,
            context: $context,
            slots: $slots,
            latestOffsetSeconds: StudioDiscussionValidationRules::latestOffsetFor($plan->publication_mode, $plan->publish_at),
            scope: $scope,
            posted: $posted,
            adultsConfirmed: $generation->adultsConfirmed(),
        );
    }

    /**
     * @param  list<StudioThreadSlot>  $slots
     * @param  list<int>  $scope  the comment written again, by id
     * @param  array<string, int>  $posted  the comments already under a boost's post its slots answer, by name
     * @param  bool|null  $adultsConfirmed  the adult register as confirmed for this request alone; none for the project's own setting
     */
    public function __construct(
        public StudioDiscussionGenerationMode $mode,
        public StudioDiscussionContext $context,
        public array $slots,
        public int $latestOffsetSeconds = 0,
        public array $scope = [],
        public array $posted = [],
        public ?bool $adultsConfirmed = null,
    ) {}
}
