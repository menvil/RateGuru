<?php

use App\Actions\Comments\DeleteCommentAction;
use App\Actions\Comments\HideCommentAction;
use App\Actions\Moderation\HidePostAction;
use App\Enums\StudioActionStatus;
use App\Enums\StudioActionType;
use App\Enums\StudioPlanPublicationMode;
use App\Enums\StudioPlanStatus;
use App\Models\Comment;
use App\Models\CommentVote;
use App\Models\StudioAction;
use App\Models\StudioPlan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * Running comments for a published post: each comment a real one of its
 * Persona under that post, a reply under the comment it answers — one of the
 * boost's own, or one already there — dated as the plan said: a past moment
 * written as a past date, a future one waiting for it. A comment answered
 * that is gone cancels that reply alone; the post gone cancels everything
 * still waiting.
 */
beforeEach(function () {
    // The database queue, not a fake: a job dispatched after the commit is
    // queued only once the run commits, and never when it is rolled back.
    config(['queue.default' => 'database']);
    Http::preventStrayRequests();
    switchStudioExecution(true);
    $this->admin = User::factory()->admin()->create();
    $this->post = memberPublishedPost('2026-12-01 00:00:00');
    $this->posted = postedComment($this->post, '2026-12-01 00:15:00');
    $this->commenter = User::factory()->persona()->create();
    $this->replier = User::factory()->persona()->create();
    $this->voter = User::factory()->persona()->create();
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * A boost of the post starting then, approved now: comment `c1` at two
 * minutes, its reply `c2` at five, a reply `p1` to the comment already there
 * at ten, and an up vote on `p1` at twelve.
 *
 * @return array{plan: StudioPlan, actions: array<string, StudioAction>}
 */
function approvedBoost($test, string $start): array
{
    $plan = studioBoostOf($test->post, ['publication_mode' => StudioPlanPublicationMode::AtDate, 'publish_at' => CarbonImmutable::parse($start)]);
    $saved = saveStudioDiscussion($test->admin, $plan, [
        discussionNode(['key' => 'c1', 'personaUserId' => $test->commenter->id, 'body' => 'Gorgeous evening light.', 'offsetSeconds' => 120]),
        discussionNode(['key' => 'c2', 'parentKey' => 'c1', 'personaUserId' => $test->replier->id, 'body' => 'Agreed, lovely.', 'offsetSeconds' => 300]),
        discussionNode(['key' => 'p1', 'replyToCommentId' => $test->posted->id, 'personaUserId' => $test->replier->id, 'body' => 'So calm indeed.', 'offsetSeconds' => 600]),
    ]);
    saveStudioVotes($test->admin, $plan, [
        studioVote(['key' => 'up', 'type' => 'vote_comment', 'personaUserId' => $test->voter->id, 'voteType' => 'up', 'discussionNodeId' => $saved->ids['p1'], 'offsetSeconds' => 720]),
    ]);
    approveStudioPlan($test->admin, $plan);

    $actions = [];
    $keys = array_flip($saved->ids);

    foreach (StudioAction::query()->where('studio_plan_id', $plan->id)->orderBy('id')->get() as $action) {
        $actions[$action->type === StudioActionType::VoteComment ? 'vote' : $keys[$action->payload['discussion_node_id']]] = $action;
    }

    return ['plan' => $plan, 'actions' => $actions];
}

/** Every round of the dispatcher and its jobs until nothing more is sent. */
function runBoostRounds(): void
{
    foreach (range(1, 10) as $round) {
        if (runStudioRound() === 0) {
            return;
        }
    }
}

/** The comment an action wrote. */
function boostComment(StudioAction $action): Comment
{
    return Comment::withTrashed()->findOrFail($action->fresh()->result_id);
}

it('writes a past start\'s comments at once, dated as planned, under the post and the comments they answer', function () {
    Carbon::setTestNow('2026-12-02 10:00:00');
    ['plan' => $plan, 'actions' => $actions] = approvedBoost($this, '2026-12-01 00:10:00');
    $postUpdated = $this->post->fresh()->updated_at->toDateTimeString();

    runBoostRounds();

    $c1 = boostComment($actions['c1']);
    $c2 = boostComment($actions['c2']);
    $p1 = boostComment($actions['p1']);

    expect(array_map(fn (StudioAction $action): StudioActionStatus => $action->fresh()->status, $actions))->each->toBe(StudioActionStatus::Done)
        ->and($plan->fresh()->status)->toBe(StudioPlanStatus::Completed)
        ->and($c1)->post_id->toBe($this->post->id)->parent_id->toBeNull()->user_id->toBe($this->commenter->id)
        ->and($c1->created_at->toDateTimeString())->toBe('2026-12-01 00:12:00')
        ->and($c2)->post_id->toBe($this->post->id)->parent_id->toBe($c1->id)
        ->and($c2->created_at->toDateTimeString())->toBe('2026-12-01 00:15:00')
        // The comment already there, posted at 00:15, answered at 00:20.
        ->and($p1)->post_id->toBe($this->post->id)->parent_id->toBe($this->posted->id)->user_id->toBe($this->replier->id)
        ->and($p1->created_at->toDateTimeString())->toBe('2026-12-01 00:20:00')
        ->and(CommentVote::query()->where('comment_id', $p1->id)->where('user_id', $this->voter->id)->exists())->toBeTrue()
        // The comment already there is never moved or rewritten.
        ->and($this->posted->fresh()->created_at->toDateTimeString())->toBe('2026-12-01 00:15:00')
        ->and($this->post->fresh()->updated_at->toDateTimeString())->toBe($postUpdated);
});

it('waits for a future start, each comment for its own moment', function () {
    Carbon::setTestNow('2026-12-02 10:00:00');
    ['plan' => $plan, 'actions' => $actions] = approvedBoost($this, '2026-12-03 00:00:00');

    runBoostRounds();
    expect(Comment::query()->where('post_id', $this->post->id)->count())->toBe(1)
        ->and($actions['c1']->fresh()->run_after->toDateTimeString())->toBe('2026-12-03 00:02:00');

    Carbon::setTestNow('2026-12-03 00:06:00');
    runBoostRounds();
    expect(array_map(fn (StudioAction $action): StudioActionStatus => $action->fresh()->status, $actions))
        ->toBe(['c1' => StudioActionStatus::Done, 'c2' => StudioActionStatus::Done, 'p1' => StudioActionStatus::Pending, 'vote' => StudioActionStatus::Pending])
        ->and($plan->fresh()->status)->toBe(StudioPlanStatus::Running);

    Carbon::setTestNow('2026-12-03 00:13:00');
    runBoostRounds();
    expect($plan->fresh()->status)->toBe(StudioPlanStatus::Completed)
        ->and(boostComment($actions['p1'])->created_at->toDateTimeString())->toBe('2026-12-03 00:10:00');
});

it('cancels a reply, and its votes, once the comment already there it answers is deleted or hidden, the rest going on', function (Closure $remove) {
    Carbon::setTestNow('2026-12-02 10:00:00');
    ['plan' => $plan, 'actions' => $actions] = approvedBoost($this, '2026-12-01 00:10:00');
    $remove($this);

    runBoostRounds();

    expect($actions['p1']->fresh())->status->toBe(StudioActionStatus::Cancelled)->failure_code->toBe('reply_target_unavailable')
        ->and($actions['vote']->fresh())->status->toBe(StudioActionStatus::Cancelled)->failure_code->toBe('parent_cancelled')
        ->and($actions['c1']->fresh()->status)->toBe(StudioActionStatus::Done)
        ->and($actions['c2']->fresh()->status)->toBe(StudioActionStatus::Done)
        ->and($plan->fresh()->status)->toBe(StudioPlanStatus::Completed)
        ->and(Comment::query()->where('parent_id', $this->posted->id)->exists())->toBeFalse();
})->with([
    'deleted by its author' => [fn ($test) => app(DeleteCommentAction::class)->handle(User::query()->findOrFail($test->posted->user_id), $test->posted)],
    'hidden by a moderator' => [fn ($test) => app(HideCommentAction::class)->handle(User::factory()->admin()->create(), $test->posted, 'spam')],
]);

it('cancels everything still waiting once the post is hidden, rejected or deleted before it runs, writing nothing', function (Closure $remove) {
    Carbon::setTestNow('2026-12-02 10:00:00');
    ['plan' => $plan, 'actions' => $actions] = approvedBoost($this, '2026-12-01 00:10:00');
    $remove($this);

    runBoostRounds();

    expect(array_map(fn (StudioAction $action): StudioActionStatus => $action->fresh()->status, $actions))->each->toBe(StudioActionStatus::Cancelled)
        ->and(collect($actions)->map(fn (StudioAction $action): ?string => $action->fresh()->failure_code)->unique()->values()->all())->each->toBeIn(['post_unavailable', 'parent_cancelled'])
        ->and($plan->fresh()->status)->toBe(StudioPlanStatus::Cancelled)
        ->and(Comment::query()->where('post_id', $this->post->id)->count())->toBe(1);
})->with([
    'hidden' => [fn ($test) => app(HidePostAction::class)->handle(User::factory()->admin()->create(), $test->post, 'spam')],
    'deleted by its author' => [fn ($test) => $test->post->forceFill(['status' => 'deleted', 'deleted_from_status' => 'published', 'deleted_at' => now()])->save()],
]);

it('cancels a future boost whose post was hidden as soon as the dispatcher runs, nothing of it ever sent', function () {
    Carbon::setTestNow('2026-12-02 10:00:00');
    ['plan' => $plan, 'actions' => $actions] = approvedBoost($this, '2026-12-05 00:00:00');
    app(HidePostAction::class)->handle(User::factory()->admin()->create(), $this->post, 'spam');

    $round = dispatchDueStudioActions();

    expect($round['sent'])->toBe(0)
        ->and(collect($actions)->map(fn (StudioAction $action): array => [$action->fresh()->status, $action->fresh()->failure_code])->unique()->values()->all())
        ->toBe([[StudioActionStatus::Cancelled, 'post_unavailable']])
        ->and($plan->fresh()->status)->toBe(StudioPlanStatus::Cancelled);
});

it('keeps a boost whose post is still published as it is when the dispatcher runs', function () {
    Carbon::setTestNow('2026-12-02 10:00:00');
    ['plan' => $plan, 'actions' => $actions] = approvedBoost($this, '2026-12-05 00:00:00');

    dispatchDueStudioActions();

    expect(collect($actions)->map(fn (StudioAction $action): StudioActionStatus => $action->fresh()->status)->unique()->values()->all())->toBe([StudioActionStatus::Pending])
        ->and($plan->fresh()->status)->toBe(StudioPlanStatus::Approved);
});

it('defers a comment its Persona\'s commenting limit holds back, keeping its date', function () {
    config(['rate_limits.comment.max_attempts' => 1, 'rate_limits.comment.decay_seconds' => 60]);
    Carbon::setTestNow('2026-12-02 10:00:00');
    ['actions' => $actions] = approvedBoost($this, '2026-12-01 00:10:00');

    // The replier writes c2 and p1, due at once: the second waits for the limit.
    runStudioRound();
    runStudioRound();
    runStudioRound();
    $waiting = collect([$actions['c2'], $actions['p1']])->map->fresh()->firstWhere('status', StudioActionStatus::Pending);

    expect($waiting)->not->toBeNull()
        ->and($waiting->failure_code)->toBe('rate_limited')
        ->and($waiting->run_after->greaterThan(now()))->toBeTrue();

    Carbon::setTestNow($waiting->run_after->addSecond());
    runBoostRounds();

    expect($waiting->fresh()->status)->toBe(StudioActionStatus::Done)
        ->and(boostComment($waiting)->created_at->toDateTimeString())->toBe($waiting->occurs_at->toDateTimeString());
});

it('settles a boost cancelled when nothing of it was written, and completed once anything was', function () {
    Carbon::setTestNow('2026-12-02 10:00:00');
    ['plan' => $plan, 'actions' => $actions] = approvedBoost($this, '2026-12-01 00:10:00');
    runStudioRound();

    expect($actions['c1']->fresh()->status)->toBe(StudioActionStatus::Done);

    app(HidePostAction::class)->handle(User::factory()->admin()->create(), $this->post->fresh(), 'spam');
    runBoostRounds();

    expect($plan->fresh()->status)->toBe(StudioPlanStatus::Completed)
        ->and(Comment::query()->whereKey(boostComment($actions['c1'])->id)->exists())->toBeTrue();
});
