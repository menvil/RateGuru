<?php

use App\Actions\Comments\DeleteCommentAction;
use App\Actions\Comments\HideCommentAction;
use App\Actions\Moderation\HidePostAction;
use App\Actions\Votes\VoteCommentAction;
use App\Data\Studio\StudioDiscussionVotesSettings;
use App\Data\Studio\StudioDiscussionVoteTargetSettings;
use App\Enums\StudioActionStatus;
use App\Enums\StudioActionType;
use App\Enums\StudioPlanApprovalProblem;
use App\Enums\StudioPlanApprovalRejection;
use App\Enums\StudioPlanPublicationMode;
use App\Enums\VoteType;
use App\Exceptions\Studio\CannotApproveStudioPlanException;
use App\Models\Comment;
use App\Models\StudioAction;
use App\Models\StudioPlan;
use App\Models\StudioPlanVote;
use App\Models\User;
use App\Support\Studio\BuildStudioDiscussionVotesData;
use App\Support\Studio\StudioPlanApprovalPreflight;
use App\Support\Studio\StudioPlanSchedule;
use App\Support\Studio\StudioVoteValidationRules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

/**
 * A boost's votes on the comments already under its post, a member's or a
 * Persona's, as a Draft holds them: each keyed `posted:{comment}`, one per
 * Persona and comment, never by the comment's own writer, never before the
 * comment once the start is a date, nor by a Persona that voted on it on the
 * site already; kept through the comment being hidden or deleted until the
 * votes are to be cast; never by a Persona another approved or running
 * boost of the post is still to vote on that same target with; and approved
 * into vote actions that depend on none of the plan's, the comment named in
 * their payload.
 */
beforeEach(function () {
    Http::preventStrayRequests();
    $this->admin = User::factory()->admin()->create();
    $this->post = memberPublishedPost('2026-12-01 00:00:00');
    $this->writer = User::factory()->persona()->create();
    // A member's comment at a quarter past, a Persona's reply to it at half past.
    $this->member = postedComment($this->post, '2026-12-01 00:15:00');
    $this->reply = postedComment($this->post, '2026-12-01 00:30:00', $this->writer, $this->member, 'Agreed.');
    $this->voter = User::factory()->persona()->create();
    $this->other = User::factory()->persona()->create();
    // Starting at ten past: the member's comment comes five minutes after the start, the reply twenty.
    $this->boost = studioBoostOf($this->post, ['publication_mode' => StudioPlanPublicationMode::AtDate, 'publish_at' => CarbonImmutable::parse('2026-12-01 00:10:00')]);
    $this->preflight = app(StudioPlanApprovalPreflight::class);
});

afterEach(function () {
    Carbon::setTestNow();
});

/** A vote on a comment already under the boost's post, as an editor hands it in. */
function postedVote(Comment $comment, User $persona, array $fields = []): array
{
    return ['type' => 'vote_comment', 'personaUserId' => $persona->id, 'voteType' => 'up', 'commentId' => $comment->id, 'offsetSeconds' => 3_600, ...$fields];
}

it('saves a boost\'s vote on a comment already under its post, keyed by that comment, and changes it in place', function () {
    $saved = saveStudioVotes($this->admin, $this->boost, [
        studioVote(['key' => 'on-member', ...postedVote($this->member, $this->voter)]),
        studioVote(['key' => 'on-reply', ...postedVote($this->reply, $this->voter, ['voteType' => 'down'])]),
    ]);
    $vote = StudioPlanVote::query()->findOrFail($saved->ids['on-member']);

    expect($vote)
        ->type->toBe(StudioActionType::VoteComment)
        ->comment_id->toBe($this->member->id)
        ->discussion_node_id->toBeNull()
        ->target_key->toBe("posted:{$this->member->id}")
        ->and($vote->comment->is($this->member))->toBeTrue()
        ->and(StudioPlanVote::query()->findOrFail($saved->ids['on-reply'])->target_key)->toBe("posted:{$this->reply->id}");

    saveStudioVotes($this->admin, $this->boost, [
        studioVote(['id' => $vote->id, ...postedVote($this->member, $this->voter, ['voteType' => 'down', 'offsetSeconds' => 7_200])]),
    ]);

    expect(StudioPlanVote::query()->where('studio_plan_id', $this->boost->id)->sole())
        ->id->toBe($vote->id)
        ->vote_type->toBe(VoteType::Down)
        ->offset_seconds->toBe(7_200);
});

it('never lets a Persona vote on its own comment already under the post, nor twice on one', function () {
    $own = studioRefusal(fn () => saveStudioVotes($this->admin, $this->boost, [studioVote(postedVote($this->reply, $this->writer))]));
    $twice = studioRefusal(fn () => saveStudioVotes($this->admin, $this->boost, [
        studioVote(postedVote($this->member, $this->voter)),
        studioVote(postedVote($this->member, $this->voter, ['voteType' => 'down', 'offsetSeconds' => 4_000])),
    ]));

    expect($own)->toBeInstanceOf(ValidationException::class)
        ->and($own->errors())->toBe(['votes.0.personaUserId' => ['A persona cannot vote on its own comment. Choose another one.']])
        ->and($twice->errors())->toBe(['votes.1.personaUserId' => ['This persona already votes on this comment. Keep one of its votes.']])
        ->and(StudioPlanVote::query()->exists())->toBeFalse();

    // One vote of each Persona on each comment: another comment, or another Persona, is another vote.
    saveStudioVotes($this->admin, $this->boost, [
        studioVote(postedVote($this->member, $this->voter)),
        studioVote(postedVote($this->reply, $this->voter)),
        studioVote(postedVote($this->member, $this->other)),
    ]);
    expect(StudioPlanVote::query()->count())->toBe(3);
});

it('never puts a vote before the comment it is on once the start is a date, and never times one from an approval to come', function () {
    // The member's comment comes 300 seconds after the start.
    $early = studioRefusal(fn () => saveStudioVotes($this->admin, $this->boost, [studioVote(postedVote($this->member, $this->voter, ['offsetSeconds' => 299]))]));

    expect($early->errors())->toBe(['votes.0.offsetSeconds' => ['A vote cannot come before the comment it is on. Choose a later moment, or a later start.']]);

    saveStudioVotes($this->admin, $this->boost, [studioVote(postedVote($this->member, $this->voter, ['offsetSeconds' => 300]))]);
    expect($this->preflight->problems($this->boost->fresh()))->toBe([]);

    // A later start leaves the comment before the start: then every moment after it is after the comment.
    moveStudioPost($this->admin, $this->boost, StudioPlanPublicationMode::AtDate, '2026-12-01 00:20:00');
    expect($this->preflight->problems($this->boost->fresh()))->toBe([]);

    // Published on approval, the start is the approval: later than any comment there is.
    moveStudioPost($this->admin, $this->boost, StudioPlanPublicationMode::Now, null);
    StudioPlanVote::query()->update(['offset_seconds' => 0]);
    expect($this->preflight->problems($this->boost->fresh()))->toBe([]);

    // A start moved earlier puts the vote before the comment again: refused before it may be cast.
    moveStudioPost($this->admin, $this->boost, StudioPlanPublicationMode::AtDate, '2026-12-01 00:05:00');
    expect($this->preflight->problems($this->boost->fresh()))->toBe([StudioPlanApprovalProblem::VoteTimingInvalid]);
});

it('names one comment a vote is on: of the plan\'s own or already under the post, never both, and only for a vote on a comment', function () {
    $node = saveStudioDiscussion($this->admin, $this->boost, [
        discussionNode(['key' => 'c1', 'personaUserId' => $this->writer->id, 'body' => 'Lovely.', 'offsetSeconds' => 600]),
    ])->ids['c1'];

    $both = studioRefusal(fn () => saveStudioVotes($this->admin, $this->boost, [studioVote(postedVote($this->member, $this->voter, ['discussionNodeId' => $node]))]));
    $onPost = studioRefusal(fn () => saveStudioVotes($this->admin, $this->boost, [studioVote(['type' => 'vote_post', 'personaUserId' => $this->voter->id, 'voteType' => 'up', 'commentId' => $this->member->id, 'offsetSeconds' => 60])]));

    expect($both->errors())->toBe(['votes.0.commentId' => ['A vote is on a comment of this plan or on one already under the post, not both.']])
        ->and($onPost->errors())->toBe(['votes.0.commentId' => ['Only a vote on a comment names a comment.']]);
});

it('takes no vote on a comment the post does not show, another post\'s, or for a plan that writes its own post', function () {
    $elsewhere = postedComment(memberPublishedPost(), '2026-12-01 00:20:00');
    $hidden = postedComment($this->post, '2026-12-01 00:20:00');
    app(HideCommentAction::class)->handle(User::factory()->admin()->create(), $hidden, 'spam');
    $publication = StudioPlan::factory()->create();

    foreach ([$elsewhere, $hidden] as $comment) {
        expect(studioRefusal(fn () => saveStudioVotes($this->admin, $this->boost, [studioVote(postedVote($comment, $this->voter))]))->errors())
            ->toBe(['votes.0.commentId' => ['The comment it votes on is no longer shown under the post. Take the vote away.']]);
    }

    expect(studioRefusal(fn () => saveStudioVotes($this->admin, $publication, [studioVote(postedVote($this->member, $this->voter))]))->errors())
        ->toBe(['votes.0.commentId' => ['Only comments for a published post vote on a comment already under it.']]);
});

it('keeps a Draft\'s vote on a comment hidden or deleted since, refusing it only once the votes are to be cast', function (Closure $remove) {
    $saved = saveStudioVotes($this->admin, $this->boost, [studioVote(['key' => 'v', ...postedVote($this->member, $this->voter)])]);
    $remove($this);

    // Saved again as it is, with another vote besides: kept.
    saveStudioVotes($this->admin, $this->boost, [
        studioVote(['id' => $saved->ids['v'], ...postedVote($this->member, $this->voter)]),
        studioVote(postedVote($this->reply, $this->voter)),
    ]);

    expect(StudioPlanVote::query()->whereKey($saved->ids['v'])->exists())->toBeTrue()
        ->and($this->preflight->problems($this->boost->fresh()))->toBe([StudioPlanApprovalProblem::VoteCommentMissing])
        ->and(app(StudioVoteValidationRules::class)->readinessByVote($this->boost->fresh()))
        ->toBe([$saved->ids['v'] => 'The comment it votes on is no longer shown under the post. Take the vote away.'])
        ->and(fn () => approveStudioPlan($this->admin, $this->boost))
        ->toThrow(fn (CannotApproveStudioPlanException $refusal) => expect($refusal->rejection)->toBe(StudioPlanApprovalRejection::InvalidVotes));

    // A new vote on it is refused at once.
    expect(studioRefusal(fn () => saveStudioVotes($this->admin, $this->boost, [studioVote(postedVote($this->member, $this->other))]))->errors())
        ->toHaveKey('votes.0.commentId');
})->with([
    'hidden by a moderator' => [fn ($test) => app(HideCommentAction::class)->handle(User::factory()->admin()->create(), $test->member, 'spam')],
    'deleted by its author' => [fn ($test) => app(DeleteCommentAction::class)->handle(User::query()->findOrFail($test->member->user_id), $test->member)],
]);

it('refuses to cast a vote on a comment by a Persona that already voted on that comment on the site — and only on that one', function () {
    saveStudioVotes($this->admin, $this->boost, [
        studioVote(postedVote($this->member, $this->voter)),
        studioVote(postedVote($this->reply, $this->other)),
    ]);

    // A vote on another comment, or by somebody who is no Persona, stands in the way of nothing.
    app(VoteCommentAction::class)->handle($this->voter, $this->reply->fresh(), VoteType::Up);
    app(VoteCommentAction::class)->handle(User::factory()->create(), $this->member->fresh(), VoteType::Down);
    expect($this->preflight->problems($this->boost->fresh()))->toBe([]);

    app(VoteCommentAction::class)->handle($this->voter, $this->member->fresh(), VoteType::Down);

    expect($this->preflight->problems($this->boost->fresh()))->toBe([StudioPlanApprovalProblem::VoteAlreadyCast])
        ->and(app(StudioVoteValidationRules::class)->readinessErrors($this->boost->fresh()))
        ->toBe(['votes.0.personaUserId' => 'This persona already voted on this comment on the site. Choose another one.'])
        ->and(fn () => approveStudioPlan($this->admin, $this->boost))
        ->toThrow(fn (CannotApproveStudioPlanException $refusal) => expect($refusal->rejection)->toBe(StudioPlanApprovalRejection::InvalidVotes));
    expect(StudioAction::query()->exists())->toBeFalse();
});

it('finds a boost with votes on comments already there alone ready, and approves them into actions that depend on none of its own', function () {
    Carbon::setTestNow('2026-12-02 10:00:00');
    saveStudioVotes($this->admin, $this->boost, [
        studioVote(postedVote($this->member, $this->voter, ['offsetSeconds' => 900])),
        studioVote(postedVote($this->reply, $this->voter, ['voteType' => 'down', 'offsetSeconds' => 1_800])),
    ]);
    $planned = app(StudioPlanSchedule::class)->of($this->boost->fresh(), CarbonImmutable::now());

    expect($this->preflight->problems($this->boost->fresh()))->toBe([])
        ->and(array_map(fn ($item): ?string => $item->parentKey, $planned))->toBe([null, null]);

    approveStudioPlan($this->admin, $this->boost);
    $actions = StudioAction::query()->where('studio_plan_id', $this->boost->id)->orderBy('id')->get();
    $votes = StudioPlanVote::query()->where('studio_plan_id', $this->boost->id)->orderBy('offset_seconds')->pluck('id')->all();

    expect($actions)->toHaveCount(2)
        ->and($actions->pluck('type')->all())->toBe([StudioActionType::VoteComment, StudioActionType::VoteComment])
        ->and($actions->pluck('parent_action_id')->all())->toBe([null, null])
        ->and($actions->pluck('actor_user_id')->all())->toBe([$this->voter->id, $this->voter->id])
        ->and($actions[0]->payload)->toBe(['vote_type' => 'up', 'comment_id' => $this->member->id, 'studio_plan_vote_id' => $votes[0]])
        ->and($actions[1]->payload)->toBe(['vote_type' => 'down', 'comment_id' => $this->reply->id, 'studio_plan_vote_id' => $votes[1]])
        // Timed from the start, as the boost's comments are.
        ->and($actions[0]->occurs_at->toDateTimeString())->toBe('2026-12-01 00:25:00')
        ->and($actions[1]->occurs_at->toDateTimeString())->toBe('2026-12-01 00:40:00');
});

it('refuses a vote by a Persona another approved boost of the post is still to cast on that same target — and only on that one', function () {
    Carbon::setTestNow('2026-12-02 10:00:00');
    $rival = approvedBoostOf($this->admin, $this->post, [
        postedVote($this->member, $this->voter),
        ['type' => 'vote_post', 'personaUserId' => $this->voter->id, 'voteType' => 'up', 'offsetSeconds' => 600],
    ]);
    saveStudioVotes($this->admin, $this->boost, [
        studioVote(postedVote($this->reply, $this->voter)),
        studioVote(postedVote($this->member, $this->other)),
    ]);

    // The same Persona on another comment, and another Persona on the same one, stand in the way of nothing.
    expect($this->preflight->problems($this->boost->fresh()))->toBe([]);

    saveStudioVotes($this->admin, $this->boost, [
        studioVote(postedVote($this->member, $this->voter)),
        studioVote(['type' => 'vote_post', 'personaUserId' => $this->voter->id, 'voteType' => 'down', 'offsetSeconds' => 600]),
    ]);

    expect($this->preflight->problems($this->boost->fresh()))->toBe([StudioPlanApprovalProblem::VoteAlreadyScheduled])
        ->and(array_values(app(StudioVoteValidationRules::class)->readinessErrors($this->boost->fresh())))->toEqualCanonicalizing([
            'Another approved or running plan of this post already has this persona vote on the post. Choose another one.',
            'Another approved or running plan of this post already has this persona vote on this comment. Choose another one.',
        ])
        ->and(fn () => approveStudioPlan($this->admin, $this->boost))
        ->toThrow(fn (CannotApproveStudioPlanException $refusal) => expect($refusal->rejection)->toBe(StudioPlanApprovalRejection::InvalidVotes));

    // Once the other boost's votes are no longer to be cast, nothing stands in the way.
    StudioAction::query()->where('studio_plan_id', $rival->id)->update(['status' => StudioActionStatus::Cancelled]);

    expect($this->preflight->problems($this->boost->fresh()))->toBe([]);
});

it('makes no vote on a comment already under the post once the comment or the post itself is no longer shown, as the editor takes it', function (Closure $remove) {
    $build = fn () => app(BuildStudioDiscussionVotesData::class)->handle($this->boost->fresh(), new StudioDiscussionVotesSettings(
        voterCount: 2,
        posted: [$this->member->id => new StudioDiscussionVoteTargetSettings(0, 1, commentId: $this->member->id)],
    ));

    expect($build()->votes->votes)->toHaveCount(1);

    $remove($this);

    expect($build)->toThrow(fn (ValidationException $refusal) => expect($refusal->errors())->toBe(["targets.p{$this->member->id}" => ['This comment is no longer shown under the post. Reload the plan.']]));
})->with([
    'the comment hidden' => [fn ($test) => app(HideCommentAction::class)->handle(User::factory()->admin()->create(), $test->member, 'spam')],
    'the post hidden' => [fn ($test) => app(HidePostAction::class)->handle(User::factory()->admin()->create(), $test->post, 'spam')],
]);

it('leaves a Persona another approved boost of the post is still to vote on a comment with out of the voters drawn for that comment', function () {
    Carbon::setTestNow('2026-12-02 10:00:00');
    approvedBoostOf($this->admin, $this->post, [postedVote($this->member, $this->voter)]);
    $build = fn (int $up) => app(BuildStudioDiscussionVotesData::class)->handle($this->boost->fresh(), new StudioDiscussionVotesSettings(
        voterCount: 3,
        posted: [$this->member->id => new StudioDiscussionVoteTargetSettings(0, $up, commentId: $this->member->id)],
    ));

    expect(array_map(fn ($vote): int => $vote->personaUserId, $build(2)->votes->votes))->toEqualCanonicalizing([$this->writer->id, $this->other->id])
        ->and(fn () => $build(3))->toThrow(ValidationException::class);
});
