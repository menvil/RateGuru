<?php

use App\Data\Studio\StudioDiscussionData;
use App\Enums\StudioDiscussionGenerationMode;
use App\Models\StudioPlan;
use App\Models\StudioPlanDiscussionGeneration;
use App\Models\User;
use App\Queries\Studio\StudioFlaggedCommentsQuery;

/**
 * The comments of a plan's discussion whose text the generation's checks
 * still turned down: found from what was taken in — the whole tree's flagged
 * slots by their Persona and text, a comment written again since by its id —
 * and no longer once their text changed.
 */
beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
    $this->plan = discussionReadyStudioPlan(['created_by_user_id' => $this->admin->id]);
    [$this->anna, $this->boris] = [studioPersonaWithProfile(), studioPersonaWithProfile()];
    $this->saved = saveStudioDiscussion($this->admin, $this->plan, [
        discussionNode(['key' => 'a', 'personaUserId' => $this->anna->id, 'body' => 'Lovely light', 'offsetSeconds' => 60]),
        discussionNode(['key' => 'b', 'personaUserId' => $this->boris->id, 'body' => 'Lovely harbour', 'sortOrder' => 1, 'offsetSeconds' => 120]),
    ]);
});

/** A whole tree taken in, its proposal these two comments, these slots flagged. */
function flaggedTree(StudioPlan $plan, User $anna, User $boris, array $flagged): StudioPlanDiscussionGeneration
{
    return StudioPlanDiscussionGeneration::factory()->completed([
        'nodes' => [
            ['key' => 'c1', 'parent_key' => null, 'persona_user_id' => $anna->id, 'body' => 'Lovely light', 'sort_order' => 0, 'offset_seconds' => 60],
            ['key' => 'c2', 'parent_key' => null, 'persona_user_id' => $boris->id, 'body' => 'Lovely harbour', 'sort_order' => 1, 'offset_seconds' => 120],
        ],
        'flagged' => $flagged,
    ])->create(['studio_plan_id' => $plan->id, 'applied_at' => now()]);
}

/** A comment written again, taken in, flagged or not. */
function flaggedComment(StudioPlan $plan, int $nodeId, string $body, bool $flagged): StudioPlanDiscussionGeneration
{
    return StudioPlanDiscussionGeneration::factory()->completed(['bodies' => [['node_id' => $nodeId, 'body' => $body]], 'flagged' => $flagged ? ['c1'] : []])->create([
        'studio_plan_id' => $plan->id,
        'mode' => StudioDiscussionGenerationMode::RegenerateComment,
        'target_node_id' => $nodeId,
        'parameters' => ['target_node_id' => $nodeId],
        'applied_at' => now(),
    ]);
}

it('finds nothing in a discussion no generation flagged', function () {
    expect(app(StudioFlaggedCommentsQuery::class)->for($this->plan))->toBe([]);

    flaggedTree($this->plan, $this->anna, $this->boris, []);

    expect(app(StudioFlaggedCommentsQuery::class)->for($this->plan))->toBe([]);
});

it('finds the comments of the whole tree\'s flagged slots, by their Persona and text', function () {
    flaggedTree($this->plan, $this->anna, $this->boris, ['c2']);

    expect(app(StudioFlaggedCommentsQuery::class)->for($this->plan))->toBe([$this->saved->ids['b']]);
});

it('no longer finds a flagged comment edited by hand', function () {
    flaggedTree($this->plan, $this->anna, $this->boris, ['c2']);
    rewordStudioComment($this->admin, $this->plan, $this->saved->ids['b'], 'A harbour I would sail from');

    expect(app(StudioFlaggedCommentsQuery::class)->for($this->plan))->toBe([]);
});

it('follows a comment written again: flagged by its own generation, or no longer', function () {
    flaggedTree($this->plan, $this->anna, $this->boris, ['c2']);
    $a = $this->saved->ids['a'];
    $b = $this->saved->ids['b'];

    rewordStudioComment($this->admin, $this->plan, $a, 'Lovely glow');
    flaggedComment($this->plan, $a, 'Lovely glow', true);

    expect(app(StudioFlaggedCommentsQuery::class)->for($this->plan))->toBe([$a, $b]);

    rewordStudioComment($this->admin, $this->plan, $b, 'The water is glass');
    flaggedComment($this->plan, $b, 'The water is glass', false);

    expect(app(StudioFlaggedCommentsQuery::class)->for($this->plan))->toBe([$a]);
});

it('reads no other plan\'s generations', function () {
    $other = discussionReadyStudioPlan(['created_by_user_id' => $this->admin->id]);
    flaggedTree($other, $this->anna, $this->boris, ['c1', 'c2']);

    expect(app(StudioFlaggedCommentsQuery::class)->for($this->plan))->toBe([]);
});

it('finds a whole tree\'s flagged slots by the comment each became, never another comment of the same text', function () {
    $tree = flaggedTree($this->plan, $this->anna, $this->boris, ['c2']);
    $tree->forceFill(['parameters' => [...$tree->parameters, 'node_ids' => ['c1' => $this->saved->ids['a'], 'c2' => $this->saved->ids['b']]]])->save();

    // Boris says the flagged text again, by hand, in a comment of his own.
    $copy = saveStudioDiscussion($this->admin, $this->plan, [
        ...StudioDiscussionData::of($this->plan->fresh())->nodes,
        discussionNode(['key' => 'copy', 'personaUserId' => $this->boris->id, 'body' => 'Lovely harbour', 'sortOrder' => 2, 'offsetSeconds' => 300]),
    ]);

    expect(app(StudioFlaggedCommentsQuery::class)->for($this->plan))->toBe([$this->saved->ids['b']])
        ->and($copy->ids)->toHaveKey('copy');
});

it('no longer finds a comment written again and passing, even when it came back with the text that was flagged', function () {
    flaggedTree($this->plan, $this->anna, $this->boris, ['c2']);
    flaggedComment($this->plan, $this->saved->ids['b'], 'Lovely harbour', false);

    expect(app(StudioFlaggedCommentsQuery::class)->for($this->plan))->toBe([]);
});
