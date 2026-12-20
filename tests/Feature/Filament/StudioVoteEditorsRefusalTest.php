<?php

use App\Actions\Studio\DeleteStudioPlanDraftAction;
use App\Enums\StudioPlanStatus;
use App\Enums\UserRole;
use App\Exceptions\Studio\CannotManageStudioPlanException;
use App\Models\StudioDiscussionNode;
use App\Models\StudioPlan;
use App\Models\User;
use App\Support\Studio\StudioPlanRefusal;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;

/**
 * The two vote editors — the post's and the comments' — refuse a save for the
 * same reasons in the same way: the same code logged, the same words said,
 * the same state left behind. One table of reasons, run against both.
 */
beforeEach(function () {
    Queue::fake();
    Http::preventStrayRequests();
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
    $this->author = User::factory()->persona()->create();
    [$writer] = User::factory()->persona()->count(4)->create()->all();
    $this->plan = StudioPlan::factory()->authoredBy($this->author)->create(['created_by_user_id' => $this->admin->id]);
    $this->comment = StudioDiscussionNode::factory()->for($this->plan, 'plan')->create(['persona_user_id' => $writer->id, 'offset_seconds' => 300]);
});

dataset('vote editors', [
    'the post votes' => [
        fn (StudioPlan $plan): Testable => postVotesEditor($plan)->set('voterCount', 3)->set('postOn', true),
        fn (Testable $editor, StudioDiscussionNode $comment): Testable => $editor->set('up', 1),
    ],
    'the comment votes' => [
        fn (StudioPlan $plan): Testable => discussionVotesEditor($plan)->set('voterCount', 3),
        fn (Testable $editor, StudioDiscussionNode $comment): Testable => $editor->call('setVotes', $comment->id, 'up', 1),
    ],
]);

it('refuses a save in both the same way', function (Closure $open, Closure $change, Closure $meanwhile, ?string $code, ?string $state, string $message) {
    $editor = $open($this->plan)->assertHasNoErrors();
    $meanwhile($this->plan, $this->admin);
    Log::spy();

    $change($editor, $this->comment)->assertDispatched('rg-admin-toast', message: $message, tone: 'error');

    foreach (['gone', 'closed', 'conflict'] as $flag) {
        $editor->assertSet($flag, $flag === $state);
    }

    $rejected = fn (string $message, array $context): bool => $message === 'studio.votes.rejected';

    if ($code === null) {
        Log::shouldNotHaveReceived('warning', $rejected);
    } else {
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $rejected($message, $context)
            && $context['studio_plan_id'] === $this->plan->id && $context['code'] === $code);
    }
})->with('vote editors')->with([
    // Demoted on the row the save locks, after the request began: only the save itself can tell.
    'an administrator who may no longer manage plans' => [
        fn (StudioPlan $plan, User $admin) => User::query()->whereKey($admin->id)->update(['role' => UserRole::Moderator]),
        'access_denied', null, 'You can’t manage publication plans any more, so nothing was saved.',
    ],
    'a plan approved meanwhile' => [
        fn (StudioPlan $plan) => StudioPlan::query()->whereKey($plan->id)->update(['status' => StudioPlanStatus::Approved]),
        'not_draft', 'closed', 'This plan is no longer a draft, so its votes can’t be changed here.',
    ],
    'a draft somebody else saved meanwhile' => [
        fn (StudioPlan $plan) => StudioPlan::query()->whereKey($plan->id)->increment('lock_version'),
        'stale_version', 'conflict', 'Someone changed this draft meanwhile, so nothing was saved. Reload to see their changes.',
    ],
    // Found gone by the editor before anything is sent to the save, so nothing is logged.
    'a draft deleted meanwhile' => [
        fn (StudioPlan $plan, User $admin) => app(DeleteStudioPlanDraftAction::class)->handle($admin, $plan->fresh(), $plan->fresh()->lock_version),
        null, 'gone', 'This draft was deleted, so its votes can’t be changed any more.',
    ],
]);

it('logs and says every reason a plan refuses a write as one table has it', function (CannotManageStudioPlanException $refusal, string $code, string $message) {
    expect(StudioPlanRefusal::code($refusal))->toBe($code)
        ->and(StudioPlanRefusal::votesMessage($refusal))->toBe($message);
})->with([
    'not allowed' => [CannotManageStudioPlanException::becauseUserIsNotAllowed(), 'access_denied', 'You can’t manage publication plans any more, so nothing was saved.'],
    'gone' => [CannotManageStudioPlanException::becausePlanIsGone(), 'plan_gone', 'This draft was deleted, so its votes can’t be changed any more.'],
    'not a draft' => [CannotManageStudioPlanException::becausePlanIsNotDraft(), 'not_draft', 'This plan is no longer a draft, so its votes can’t be changed here.'],
    'stale' => [CannotManageStudioPlanException::becausePlanChanged(), 'stale_version', 'Someone changed this draft meanwhile, so nothing was saved. Reload to see their changes.'],
    // Neither save of the votes or the discussion meets these two; named all the same.
    'author unavailable' => [CannotManageStudioPlanException::becauseAuthorIsUnavailable(), 'unavailable', 'You can’t manage publication plans any more, so nothing was saved.'],
    'no post of its own' => [CannotManageStudioPlanException::becauseKindHoldsNoPost(), 'unavailable', 'You can’t manage publication plans any more, so nothing was saved.'],
]);
