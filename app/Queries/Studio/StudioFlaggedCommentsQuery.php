<?php

namespace App\Queries\Studio;

use App\Enums\StudioDiscussionGenerationMode;
use App\Models\StudioDiscussionNode;
use App\Models\StudioPlan;
use App\Models\StudioPlanDiscussionGeneration;
use App\Support\StudioAi\StudioDiscussionProposal;

/**
 * The comments of a plan's discussion whose text the generation's checks
 * still turned down after asking again (docs/architecture/studio-plans.md,
 * "Discussion generation") — a phrase the site already has, an opening the
 * thread already has, a second rating — for the editor to mark, so an
 * administrator looks at them before the plan is approved.
 *
 * Read from what was taken in, never kept apart: the slots the whole tree
 * taken in last flagged (`result.flagged`), found in the discussion by their
 * Persona and text — a proposal never has one Persona say the same text
 * twice — and each comment written again since, by its id, flagged or not
 * by its own generation. A comment whose text changed since — edited by
 * hand, or written again and passing — is no longer marked.
 */
final class StudioFlaggedCommentsQuery
{
    /** @return list<int> the flagged comments' ids, ascending */
    public function for(StudioPlan $plan): array
    {
        $tree = StudioPlanDiscussionGeneration::lastTreeTakenIn((int) $plan->id);
        $byPersona = [];
        $byNode = [];

        if ($tree !== null) {
            $proposal = StudioDiscussionProposal::fromStored($tree->mode, $tree->result);

            foreach ($proposal->nodes ?? [] as $node) {
                if (in_array($node['key'], $proposal->flagged ?? [], true)) {
                    $byPersona[self::said($node['persona_user_id'], $node['body'])] = true;
                }
            }
        }

        // Each comment written again since, in the order they were taken in: the last one of a comment counts.
        $again = StudioPlanDiscussionGeneration::query()
            ->where('studio_plan_id', $plan->id)
            ->whereIn('mode', [StudioDiscussionGenerationMode::RegenerateComment, StudioDiscussionGenerationMode::RegenerateReply])
            ->whereNotNull('applied_at')
            ->when($tree !== null, fn ($query) => $query->where('id', '>', $tree->id))
            ->orderBy('applied_at')
            ->orderBy('id')
            ->get();

        foreach ($again as $generation) {
            $proposal = StudioDiscussionProposal::fromStored($generation->mode, $generation->result);

            foreach ($proposal->bodies ?? [] as $nodeId => $body) {
                unset($byNode[$nodeId]);

                if ($proposal->flagged !== []) {
                    $byNode[$nodeId] = $body;
                }
            }
        }

        if ($byPersona === [] && $byNode === []) {
            return [];
        }

        return StudioDiscussionNode::query()
            ->where('studio_plan_id', $plan->id)
            ->orderBy('id')
            ->get(['id', 'persona_user_id', 'body'])
            ->filter(fn (StudioDiscussionNode $node): bool => array_key_exists($node->id, $byNode)
                ? $byNode[$node->id] === $node->body
                : isset($byPersona[self::said((int) $node->persona_user_id, (string) $node->body)]))
            ->map(fn (StudioDiscussionNode $node): int => (int) $node->id)
            ->values()
            ->all();
    }

    private static function said(int $personaUserId, string $body): string
    {
        return $personaUserId.'|'.$body;
    }
}
