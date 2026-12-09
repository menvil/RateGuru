<?php

namespace App\Support\StudioAi;

use App\Enums\StudioDiscussionGenerationMode;
use App\Models\StudioPlan;
use App\Models\StudioPlanDiscussionGeneration;
use App\Support\Studio\StudioDiscussionValidationRules;

/**
 * Everything one thread generation asks, as the code decided it when it was
 * asked for: the mode, the context it is written from, its slots — each with
 * its Persona and its time (StudioThreadPlanner) — the latest moment a
 * comment may come, and, for a comment written again, that comment
 * (StudioDiscussionContext::scope()).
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

        foreach ($slots as $slot) {
            $persona = $context->persona($slot->personaUserId);

            // A slot is in a language its Persona writes, whenever it says any.
            if ($persona === null || ($persona->languages !== [] && ! $persona->writes($slot->language))) {
                return null;
            }
        }

        return new self(
            mode: $generation->mode,
            context: $context,
            slots: $slots,
            latestOffsetSeconds: StudioDiscussionValidationRules::latestOffsetFor($plan->publication_mode, $plan->publish_at),
            scope: $scope,
        );
    }

    /**
     * @param  list<StudioThreadSlot>  $slots
     * @param  list<int>  $scope  the comment written again, by id
     */
    public function __construct(
        public StudioDiscussionGenerationMode $mode,
        public StudioDiscussionContext $context,
        public array $slots,
        public int $latestOffsetSeconds = 0,
        public array $scope = [],
    ) {}
}
