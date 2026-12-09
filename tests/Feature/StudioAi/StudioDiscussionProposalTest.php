<?php

use App\Enums\StudioDiscussionGenerationError;
use App\Enums\StudioDiscussionGenerationMode;
use App\Enums\UserStatus;
use App\Models\StudioPlanImageAnalysis;
use App\Models\User;
use App\Support\Studio\StudioDiscussionValidationRules;
use App\Support\StudioAi\StudioDiscussionContext;
use App\Support\StudioAi\StudioDiscussionPrompt;
use App\Support\StudioAi\StudioDiscussionProposal;
use App\Support\StudioAi\StudioThreadSlot;

/**
 * A thread's texts are a proposal only when every slot has one: the comments,
 * their Personas, places and times are the slots', never the model's; and the
 * discussion they make passes the one set of rules. Anything else is refused
 * whole — nothing trimmed into shape, and no id ever taken from an answer.
 */
beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
    $this->plan = discussionReadyStudioPlan(['created_by_user_id' => $this->admin->id]);
    [$this->anna, $this->boris, $this->clara] = [studioPersonaWithProfile(), studioPersonaWithProfile(), studioPersonaWithProfile()];
});

/** A slot of a test thread: a compliment in English, by this Persona, at this time. */
function proposalSlot(string $key, int $persona, int $offset, ?string $replyTo = null): StudioThreadSlot
{
    return new StudioThreadSlot($key, $replyTo, $replyTo !== null ? 'tease' : null, 'en', ['compliment'], ['smile'], ['sentence'], ['tender'], 4, null, [], $persona, $offset);
}

/** The request a whole thread of two comments and a reply by Anna, Boris and Clara makes. */
function wholeThreadPrompt($test, int $latest = StudioDiscussionValidationRules::LATEST_OFFSET_SECONDS): StudioDiscussionPrompt
{
    $context = StudioDiscussionContext::of($test->plan, StudioPlanImageAnalysis::query()->where('studio_plan_id', $test->plan->id)->first(), [$test->anna->id, $test->boris->id, $test->clara->id]);

    return new StudioDiscussionPrompt(StudioDiscussionGenerationMode::FullDiscussion, $context, [
        proposalSlot('c1', $test->anna->id, 60),
        proposalSlot('c2', $test->boris->id, 120, 'c1'),
        proposalSlot('c3', $test->clara->id, 90),
    ], adultsConfirmed: true, latestOffsetSeconds: $latest);
}

/** What these texts make for that request: a proposal, or the error code. */
function proposalOf(StudioDiscussionPrompt $prompt, array $texts, array $flagged = []): StudioDiscussionProposal|string
{
    $made = StudioDiscussionProposal::from($prompt, $texts, app(StudioDiscussionValidationRules::class), $flagged);

    return $made instanceof StudioDiscussionGenerationError ? $made->value : $made;
}

it('makes a whole thread of the slots: their Personas, parents and times, places in the slots\' order', function () {
    $proposal = proposalOf(wholeThreadPrompt($this), ['c1' => ' One. ', 'c2' => 'Two.', 'c3' => 'Three.'], ['c2']);

    expect($proposal)->toBeInstanceOf(StudioDiscussionProposal::class)
        ->and($proposal->count())->toBe(3)
        ->and($proposal->toArray())->toBe(['nodes' => [
            ['key' => 'c1', 'parent_key' => null, 'persona_user_id' => $this->anna->id, 'body' => 'One.', 'sort_order' => 0, 'offset_seconds' => 60],
            ['key' => 'c2', 'parent_key' => 'c1', 'persona_user_id' => $this->boris->id, 'body' => 'Two.', 'sort_order' => 0, 'offset_seconds' => 120],
            ['key' => 'c3', 'parent_key' => null, 'persona_user_id' => $this->clara->id, 'body' => 'Three.', 'sort_order' => 1, 'offset_seconds' => 90],
        ], 'flagged' => ['c2']])
        // As kept, and read back.
        ->and(StudioDiscussionProposal::fromStored(StudioDiscussionGenerationMode::FullDiscussion, $proposal->toArray())?->toArray())->toBe($proposal->toArray());
});

it('refuses a whole thread a slot of which has no text', function (array $texts) {
    expect(proposalOf(wholeThreadPrompt($this), $texts))->toBe('invalid_provider_response');
})->with([
    'a slot missing' => [['c1' => 'One.', 'c3' => 'Three.']],
    'an empty text' => [['c1' => 'One.', 'c2' => '  ', 'c3' => 'Three.']],
    'a control character' => [['c1' => "One\x07.", 'c2' => 'Two.', 'c3' => 'Three.']],
]);

it('refuses a comment past the latest moment the post\'s date leaves', function () {
    expect(proposalOf(wholeThreadPrompt($this, latest: 100), ['c1' => 'One.', 'c2' => 'Two.', 'c3' => 'Three.']))->toBe('invalid_provider_response');
});

it('refuses a comment longer than a comment may be', function () {
    expect(proposalOf(wholeThreadPrompt($this), ['c1' => str_repeat('a', StudioDiscussionValidationRules::BODY_LIMIT + 1), 'c2' => 'Two.', 'c3' => 'Three.']))
        ->toBe('invalid_provider_response');
});

it('refuses a whole thread by a Persona deleted since it was asked for', function () {
    $prompt = wholeThreadPrompt($this);
    $this->boris->forceFill(['status' => UserStatus::Deleted])->save();

    expect(proposalOf($prompt, ['c1' => 'One.', 'c2' => 'Two.', 'c3' => 'Three.']))->toBe('invalid_persona');
});

it('writes one comment again as the new text of exactly that comment', function (StudioDiscussionGenerationMode $mode, string $target) {
    $saved = savedStudioBranchFixture($this->admin, $this->plan, $this->anna, $this->boris);
    $id = $saved->ids[$target];
    $context = StudioDiscussionContext::of($this->plan, StudioPlanImageAnalysis::query()->where('studio_plan_id', $this->plan->id)->first(), [$this->anna->id, $this->boris->id]);
    $prompt = new StudioDiscussionPrompt($mode, $context, [proposalSlot('c1', $this->anna->id, 60)], adultsConfirmed: true, latestOffsetSeconds: StudioDiscussionValidationRules::LATEST_OFFSET_SECONDS, scope: [$id]);

    $proposal = proposalOf($prompt, ['c1' => 'Written again.']);

    expect($proposal)->toBeInstanceOf(StudioDiscussionProposal::class)
        ->and($proposal->toArray())->toBe(['bodies' => [['node_id' => $id, 'body' => 'Written again.']], 'flagged' => []])
        ->and(proposalOf($prompt, ['c2' => 'Wrong slot.']))->toBe('invalid_provider_response')
        ->and(proposalOf($prompt, []))->toBe('invalid_provider_response');
})->with([
    'a comment on the post' => [StudioDiscussionGenerationMode::RegenerateComment, 'a'],
    'a reply' => [StudioDiscussionGenerationMode::RegenerateReply, 'a2'],
]);

it('refuses a comment written again that says what its Persona already says in the thread', function () {
    $saved = savedStudioBranchFixture($this->admin, $this->plan, $this->anna, $this->boris);
    $context = StudioDiscussionContext::of($this->plan, StudioPlanImageAnalysis::query()->where('studio_plan_id', $this->plan->id)->first(), [$this->anna->id]);
    $prompt = new StudioDiscussionPrompt(StudioDiscussionGenerationMode::RegenerateComment, $context, [proposalSlot('c1', $this->anna->id, 60)], adultsConfirmed: true, latestOffsetSeconds: StudioDiscussionValidationRules::LATEST_OFFSET_SECONDS, scope: [$saved->ids['a']]);

    // Anna already says “Thank you.” in her reply a2.
    expect(proposalOf($prompt, ['c1' => 'thank you.']))->toBe('invalid_provider_response')
        // Boris saying what Anna says is how threads read.
        ->and(proposalOf($prompt, ['c1' => 'Agreed.']))->toBeInstanceOf(StudioDiscussionProposal::class);
});

it('reads no proposal out of what is not one', function (mixed $stored) {
    expect(StudioDiscussionProposal::fromStored(StudioDiscussionGenerationMode::FullDiscussion, $stored))->toBeNull();
})->with([
    'nothing' => [null],
    'a list' => [['a', 'b']],
    'nodes missing a field' => [['nodes' => [['key' => 'c1', 'parent_key' => null, 'persona_user_id' => 1, 'body' => 'Hi', 'sort_order' => 0]]]],
]);
