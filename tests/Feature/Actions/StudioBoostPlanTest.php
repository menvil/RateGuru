<?php

use App\Actions\Comments\DeleteCommentAction;
use App\Actions\Comments\HideCommentAction;
use App\Actions\Moderation\HidePostAction;
use App\Actions\Studio\OpenStudioBoostAction;
use App\Actions\Studio\RemoveStudioPlanImageAction;
use App\Actions\Studio\UpdateStudioPlanAction;
use App\Data\Studio\StudioPlanData;
use App\Enums\StudioActionStatus;
use App\Enums\StudioActionType;
use App\Enums\StudioImageAnalysisStatus;
use App\Enums\StudioPlanApprovalProblem;
use App\Enums\StudioPlanApprovalRejection;
use App\Enums\StudioPlanApprovalWarning;
use App\Enums\StudioPlanKind;
use App\Enums\StudioPlanPublicationMode;
use App\Enums\StudioPlanStatus;
use App\Enums\VoteType;
use App\Exceptions\Studio\CannotApproveStudioPlanException;
use App\Exceptions\Studio\CannotManageStudioPlanException;
use App\Exceptions\Studio\CannotOpenStudioBoostException;
use App\Jobs\Studio\AnalyzeStudioPlanImageJob;
use App\Models\Comment;
use App\Models\Post;
use App\Models\PostVote;
use App\Models\RatingVote;
use App\Models\StudioAction;
use App\Models\StudioPlan;
use App\Models\StudioPlanImageAnalysis;
use App\Models\User;
use App\Support\Studio\StudioPlanApprovalPreflight;
use App\Support\Studio\StudioVoteValidationRules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

/**
 * Comments for a published post (a boost) as a Draft: opened from the post,
 * once for it whoever opens it; holding no post of its own; its comments
 * answering the post or a comment already under it, never before that
 * comment nor before the post; its votes on the post and for its rating
 * questions by no Persona that already cast them on the site, nor by the
 * post's author, timed from its start; and approved into comment and vote
 * actions that depend on none of the post's.
 */
beforeEach(function () {
    Http::preventStrayRequests();
    $this->admin = User::factory()->admin()->create();
    $this->post = memberPublishedPost('2026-12-01 00:00:00', ['language' => 'de']);
    $this->first = postedComment($this->post, '2026-12-01 00:15:00');
    $this->persona = User::factory()->persona()->create();
});

afterEach(function () {
    Carbon::setTestNow();
});

/** A boost's discussion saved: a comment on the post, and a reply to the comment posted at 00:15, these many seconds after the start. */
function savedBoostDiscussion($test, StudioPlan $boost, int $replyAt = 600): void
{
    saveStudioDiscussion($test->admin, $boost, [
        discussionNode(['key' => 'a', 'personaUserId' => $test->persona->id, 'body' => 'Gorgeous evening light.', 'offsetSeconds' => 120]),
        discussionNode(['key' => 'b', 'replyToCommentId' => $test->first->id, 'personaUserId' => $test->persona->id, 'body' => 'So calm, agreed.', 'offsetSeconds' => $replyAt]),
    ]);
}

it('opens a Draft of comments for a published post, in its language, starting when approved, its media analysed', function () {
    Queue::fake();
    configureStudioImageAnalysis();
    Carbon::setTestNow('2026-12-02 10:00:00');

    $boost = app(OpenStudioBoostAction::class)->handle($this->admin, $this->post->id);

    expect($boost)
        ->kind->toBe(StudioPlanKind::Boost)
        ->status->toBe(StudioPlanStatus::Draft)
        ->target_post_id->toBe($this->post->id)
        ->created_by_user_id->toBe($this->admin->id)
        ->author_user_id->toBeNull()
        ->image_asset_id->toBeNull()
        ->title->toBeNull()
        ->publication_mode->toBe(StudioPlanPublicationMode::Now)
        ->language->toBe('de')
        ->lock_version->toBe(1)
        ->and($boost->analysedImageAssetId())->toBe($this->post->image_asset_id)
        ->and(StudioPlanImageAnalysis::query()->where('studio_plan_id', $boost->id)->sole())
        ->source_image_asset_id->toBe($this->post->image_asset_id)
        ->status->toBe(StudioImageAnalysisStatus::Queued);

    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 1);
});

it('opens the one Draft a post has again, whoever asks, asking nothing new of the analysis', function () {
    Queue::fake();
    configureStudioImageAnalysis();
    $first = app(OpenStudioBoostAction::class)->handle($this->admin, $this->post->id);

    $again = app(OpenStudioBoostAction::class)->handle(User::factory()->admin()->create(), $this->post->id);

    expect($again->id)->toBe($first->id)
        ->and(StudioPlan::query()->count())->toBe(1);
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 1);
});

it('opens another once the last one is approved', function () {
    $approved = StudioPlan::factory()->boosting($this->post)->create(['status' => StudioPlanStatus::Approved]);

    expect(app(OpenStudioBoostAction::class)->handle($this->admin, $this->post->id)->id)->not->toBe($approved->id);
});

it('prepares nothing for a post that takes no comments, nor for anyone who may not manage plans', function (Closure $post, ?Closure $user, string $refusal) {
    $user = $user !== null ? $user() : $this->admin;

    expect(fn () => app(OpenStudioBoostAction::class)->handle($user, $post($this)->id))->toThrow($refusal);
    expect(StudioPlan::query()->exists())->toBeFalse();
})->with([
    'pending' => [fn () => Post::factory()->pending()->create(), null, CannotOpenStudioBoostException::class],
    'hidden' => [fn () => Post::factory()->hidden()->create(), null, CannotOpenStudioBoostException::class],
    'deleted by its author' => [fn () => Post::factory()->authorDeleted()->create(), null, CannotOpenStudioBoostException::class],
    'a moderator' => [fn ($test) => $test->post, fn () => User::factory()->moderator()->create(), CannotManageStudioPlanException::class],
]);

it('saves replies to a comment already under the post beside its own comments', function () {
    $boost = studioBoostOf($this->post);

    savedBoostDiscussion($this, $boost);

    expect(storedStudioDiscussionNodes($boost))->toHaveCount(2)
        ->and($boost->discussionNodes()->get()->pluck('reply_to_comment_id', 'body')->all())
        ->toBe(['Gorgeous evening light.' => null, 'So calm, agreed.' => $this->first->id]);
});

it('refuses a reply to a comment the post no longer shows, a reply, another post\'s, or one named with a parent of its own too', function (Closure $target, string $field) {
    $boost = studioBoostOf($this->post);
    $own = saveStudioDiscussion($this->admin, $boost, [discussionNode(['key' => 'a', 'personaUserId' => $this->persona->id, 'body' => 'Hi there.', 'offsetSeconds' => 60])]);

    $refusal = studioRefusal(fn () => saveStudioDiscussion($this->admin, $boost, [
        discussionNode(['id' => $own->ids['a'], 'personaUserId' => $this->persona->id, 'body' => 'Hi there.', 'offsetSeconds' => 60]),
        discussionNode(['key' => 'b', 'personaUserId' => $this->persona->id, 'body' => 'So calm.', 'offsetSeconds' => 900, ...$target($this, $own->ids['a'])]),
    ]));

    expect($refusal)->toBeInstanceOf(ValidationException::class)
        ->and(array_keys($refusal->errors()))->toBe(["nodes.1.{$field}"]);
})->with([
    'hidden' => [function ($test) {
        app(HideCommentAction::class)->handle(User::factory()->admin()->create(), $test->first, 'spam');

        return ['replyToCommentId' => $test->first->id];
    }, 'replyToCommentId'],
    'deleted by its author' => [function ($test) {
        app(DeleteCommentAction::class)->handle(User::query()->findOrFail($test->first->user_id), $test->first);

        return ['replyToCommentId' => $test->first->id];
    }, 'replyToCommentId'],
    'a reply' => [fn ($test) => ['replyToCommentId' => postedComment($test->post, '2026-12-01 00:20:00', answering: $test->first)->id], 'replyToCommentId'],
    'another post\'s' => [fn ($test) => ['replyToCommentId' => postedComment(memberPublishedPost(), '2026-12-01 00:20:00')->id], 'replyToCommentId'],
    'with a parent too' => [fn ($test, int $own) => ['replyToCommentId' => $test->first->id, 'parentId' => $own], 'replyToCommentId'],
]);

it('refuses a reply to a comment already there on a publication', function () {
    $plan = approvableStudioPlan();

    $refusal = studioRefusal(fn () => saveStudioDiscussion($this->admin, $plan, [
        discussionNode(['key' => 'b', 'replyToCommentId' => $this->first->id, 'personaUserId' => $this->persona->id, 'body' => 'So calm.', 'offsetSeconds' => 60]),
    ]));

    expect(array_keys($refusal->errors()))->toBe(['nodes.0.replyToCommentId']);
});

it('refuses, once the start is a date, a reply before the comment it answers', function () {
    $boost = studioBoostOf($this->post, ['publication_mode' => StudioPlanPublicationMode::AtDate, 'publish_at' => CarbonImmutable::parse('2026-12-01 00:10:00')]);

    // 00:10 and four minutes is before the comment posted at 00:15.
    $refusal = studioRefusal(fn () => savedBoostDiscussion($this, $boost, replyAt: 240));
    expect(array_keys($refusal->errors()))->toBe(['nodes.1.offsetSeconds']);

    // At 00:16 it answers it.
    savedBoostDiscussion($this, $boost, replyAt: 360);
    expect($boost->discussionNodes()->count())->toBe(2);
});

it('saves a boost\'s start and language only, never earlier than the post nor one that puts a reply before its comment', function () {
    $boost = studioBoostOf($this->post);
    savedBoostDiscussion($this, $boost, replyAt: 60);
    $update = fn (StudioPlanData $data) => app(UpdateStudioPlanAction::class)->handle($this->admin, $boost, $data, $boost->fresh()->lock_version);
    $at = fn (string $start, array $more = []): StudioPlanData => new StudioPlanData(...['publicationMode' => StudioPlanPublicationMode::AtDate, 'publishAt' => CarbonImmutable::parse($start), 'language' => 'de', ...$more]);

    expect(array_keys(studioRefusal(fn () => $update($at('2026-11-30 23:00:00')))->errors()))->toBe(['publishAt'])
        // 00:10 and a minute: before the comment posted at 00:15 its reply answers.
        ->and(array_keys(studioRefusal(fn () => $update($at('2026-12-01 00:10:00')))->errors()))->toBe(['publishAt'])
        ->and(array_keys(studioRefusal(fn () => $update($at('2026-12-01 01:00:00', ['title' => 'A post of its own'])))->errors()))->toBe(['title']);

    $update($at('2026-12-01 01:00:00', ['language' => 'en']));

    expect($boost->fresh())
        ->publish_at->toDateTimeString()->toBe('2026-12-01 01:00:00')
        ->language->toBe('en')
        ->title->toBeNull();
});

it('takes no photo of its own', function () {
    $boost = studioBoostOf($this->post);

    expect(fn () => app(RemoveStudioPlanImageAction::class)->handle($this->admin, $boost, $boost->lock_version))
        ->toThrow(fn (CannotManageStudioPlanException $refusal) => expect($refusal->isWithoutPost())->toBeTrue());
});

it('finds a boost ready once its post takes comments, it writes at least one, and each reply answers what the post still shows, no earlier than it', function () {
    $boost = studioBoostOf($this->post, ['publication_mode' => StudioPlanPublicationMode::AtDate, 'publish_at' => CarbonImmutable::parse('2026-12-01 00:10:00')]);
    $preflight = app(StudioPlanApprovalPreflight::class);

    expect($preflight->problems($boost))->toBe([StudioPlanApprovalProblem::BoostEmpty]);

    savedBoostDiscussion($this, $boost, replyAt: 600);
    expect($preflight->problems($boost->fresh()))->toBe([]);

    // The start moved before the post, and the reply before its comment, behind the editor's back.
    $boost->forceFill(['publish_at' => CarbonImmutable::parse('2026-11-30 23:59:00')])->save();
    expect($preflight->problems($boost->fresh()))->toBe([StudioPlanApprovalProblem::StartBeforePost, StudioPlanApprovalProblem::DiscussionReplyTooEarly]);

    $boost->forceFill(['publish_at' => CarbonImmutable::parse('2026-12-01 00:10:00')])->save();
    app(HideCommentAction::class)->handle(User::factory()->admin()->create(), $this->first, 'spam');
    expect($preflight->problems($boost->fresh()))->toBe([StudioPlanApprovalProblem::DiscussionReplyTargetUnavailable]);

    app(HidePostAction::class)->handle(User::factory()->admin()->create(), $this->post, 'spam');
    expect($preflight->problems($boost->fresh()))->toContain(StudioPlanApprovalProblem::TargetPostUnavailable)
        ->and(StudioPlanApprovalProblem::TargetPostUnavailable->rejection())->toBe(StudioPlanApprovalRejection::TargetUnavailable);

    // Purged: its comments first, the prepared reply to one gone with it, then the post.
    Comment::withTrashed()->where('post_id', $this->post->id)->forceDelete();
    $this->post->forceDelete();
    expect($preflight->problems($boost->fresh()))->toContain(StudioPlanApprovalProblem::TargetPostMissing)
        ->and($boost->fresh()->target_post_id)->toBeNull()
        ->and($boost->discussionNodes()->count())->toBe(1);
});

it('approves a boost into its comments\' actions alone: a comment on the post and a reply to the comment already there depend on none', function () {
    Carbon::setTestNow('2026-12-02 10:00:00');
    $boost = studioBoostOf($this->post, ['publication_mode' => StudioPlanPublicationMode::AtDate, 'publish_at' => CarbonImmutable::parse('2026-12-01 00:10:00')]);
    savedBoostDiscussion($this, $boost, replyAt: 600);

    approveStudioPlan($this->admin, $boost);
    $actions = StudioAction::query()->where('studio_plan_id', $boost->id)->orderBy('id')->get();

    expect($boost->fresh()->status)->toBe(StudioPlanStatus::Approved)
        ->and($actions->pluck('type')->all())->toBe([StudioActionType::CreateComment, StudioActionType::CreateReply])
        ->and($actions->pluck('parent_action_id')->all())->toBe([null, null])
        ->and($actions->pluck('status')->unique()->all())->toBe([StudioActionStatus::Pending])
        ->and($actions[1]->payload)->toMatchArray(['body' => 'So calm, agreed.', 'reply_to_comment_id' => $this->first->id])
        // Dated from the start, run from the approval: both moments are past.
        ->and($actions[0]->occurs_at->toDateTimeString())->toBe('2026-12-01 00:12:00')
        ->and($actions[1]->occurs_at->toDateTimeString())->toBe('2026-12-01 00:20:00')
        ->and($actions->pluck('run_after')->map->toDateTimeString()->unique()->all())->toBe(['2026-12-02 10:00:00']);
});

it('refuses to approve a boost whose post is no longer published, writing nothing', function () {
    $boost = studioBoostOf($this->post);
    savedBoostDiscussion($this, $boost);
    app(HidePostAction::class)->handle(User::factory()->admin()->create(), $this->post, 'spam');

    expect(fn () => approveStudioPlan($this->admin, $boost))
        ->toThrow(fn (CannotApproveStudioPlanException $refusal) => expect($refusal->rejection)->toBe(StudioPlanApprovalRejection::TargetUnavailable));
    expect(StudioAction::query()->exists())->toBeFalse();
});

it('warns, never refusing, when another plan still writes on the post or a persona of these comments already commented there', function () {
    $boost = studioBoostOf($this->post);
    savedBoostDiscussion($this, $boost);
    $preflight = app(StudioPlanApprovalPreflight::class);

    expect($preflight->warnings($boost))->toBe([]);

    postedComment($this->post, '2026-12-01 00:30:00', $this->persona);
    StudioPlan::factory()->boosting($this->post)->create(['status' => StudioPlanStatus::Approved]);

    expect($preflight->warnings($boost->fresh()))->toBe([StudioPlanApprovalWarning::PostHasOpenPlan, StudioPlanApprovalWarning::PersonaAlreadyCommented])
        ->and($preflight->problems($boost->fresh()))->toBe([]);
});

it('finds a boost with votes alone ready, its votes on the post and for a rating question held as a publication\'s', function () {
    Carbon::setTestNow('2026-12-02 10:00:00');
    [, $options] = votableRatingQuestion();
    $boost = studioBoostOf($this->post);
    $preflight = app(StudioPlanApprovalPreflight::class);

    saveStudioVotes($this->admin, $boost, [
        studioVote(['type' => 'vote_post', 'personaUserId' => $this->persona->id, 'voteType' => 'up', 'offsetSeconds' => 60]),
        studioVote(['type' => 'vote_rating', 'personaUserId' => $this->persona->id, 'ratingOptionId' => $options[0]->id, 'offsetSeconds' => 120]),
    ]);

    expect($preflight->problems($boost->fresh()))->toBe([]);

    // Held to the same checks: a restricted voter is still refused.
    $this->persona->forceFill(['status' => 'limited'])->save();
    expect($preflight->problems($boost->fresh()))->toBe([StudioPlanApprovalProblem::VotePersonaRestricted]);
});

it('refuses a boost\'s vote by a Persona that already voted on its post, or answered that question, on the site — and only for that target', function () {
    [$group, $options] = votableRatingQuestion();
    [$other, $otherOptions] = votableRatingQuestion();
    $answered = User::factory()->persona()->create();
    $boost = studioBoostOf($this->post);
    $preflight = app(StudioPlanApprovalPreflight::class);
    saveStudioVotes($this->admin, $boost, [
        studioVote(['type' => 'vote_post', 'personaUserId' => $this->persona->id, 'voteType' => 'up', 'offsetSeconds' => 60]),
        studioVote(['type' => 'vote_rating', 'personaUserId' => $answered->id, 'ratingOptionId' => $options[0]->id, 'offsetSeconds' => 120]),
    ]);

    // An answer to another question, or a vote by somebody who is no Persona, stands in the way of nothing.
    RatingVote::factory()->for($answered)->for($this->post)->for($other, 'group')->for($otherOptions[0], 'option')->create();
    PostVote::factory()->create(['post_id' => $this->post->id, 'user_id' => User::factory()->create()->id, 'type' => VoteType::Up]);
    expect($preflight->problems($boost->fresh()))->toBe([]);

    PostVote::factory()->create(['post_id' => $this->post->id, 'user_id' => $this->persona->id, 'type' => VoteType::Up]);
    expect($preflight->problems($boost->fresh()))->toBe([StudioPlanApprovalProblem::VoteAlreadyCast])
        ->and(StudioPlanApprovalProblem::VoteAlreadyCast->rejection())->toBe(StudioPlanApprovalRejection::InvalidVotes)
        ->and(app(StudioVoteValidationRules::class)->readinessErrors($boost->fresh()))->toBe(['votes.0.personaUserId' => 'This persona already voted on the post on the site. Choose another one.']);

    PostVote::query()->where('user_id', $this->persona->id)->delete();
    RatingVote::factory()->for($answered)->for($this->post)->for($group, 'group')->for($options[1], 'option')->create();
    expect($preflight->problems($boost->fresh()))->toBe([StudioPlanApprovalProblem::VoteAlreadyCast])
        ->and(fn () => approveStudioPlan($this->admin, $boost))
        ->toThrow(fn (CannotApproveStudioPlanException $refusal) => expect($refusal->rejection)->toBe(StudioPlanApprovalRejection::InvalidVotes));
    expect(StudioAction::query()->exists())->toBeFalse();
});

it('never lets the author of a boost\'s post vote on it, a Persona whose post it is', function () {
    $author = User::factory()->persona()->create();
    $post = memberPublishedPost('2026-12-01 00:00:00', ['user_id' => $author->id]);
    $boost = studioBoostOf($post);

    expect($boost->postAuthorId())->toBe($author->id)
        ->and(fn () => saveStudioVotes($this->admin, $boost, [studioVote(['type' => 'vote_post', 'personaUserId' => $author->id, 'voteType' => 'up', 'offsetSeconds' => 60])]))
        ->toThrow(fn (ValidationException $refusal) => expect($refusal->errors())->toBe(['votes.0.personaUserId' => ['The post’s own author cannot vote on it. Choose another persona.']]));
});

it('times a boost\'s votes from its start, never before its post, and writes them depending on no action', function () {
    Carbon::setTestNow('2026-12-02 10:00:00');
    [, $options] = votableRatingQuestion();
    $boost = studioBoostOf($this->post, ['publication_mode' => StudioPlanPublicationMode::AtDate, 'publish_at' => CarbonImmutable::parse('2026-12-01 06:00:00')]);
    saveStudioVotes($this->admin, $boost, [
        studioVote(['type' => 'vote_post', 'personaUserId' => $this->persona->id, 'voteType' => 'down', 'offsetSeconds' => 300]),
        studioVote(['type' => 'vote_rating', 'personaUserId' => $this->persona->id, 'ratingOptionId' => $options[1]->id, 'offsetSeconds' => 420]),
    ]);

    // A start before the post would put its votes before it: refused, by the start.
    $boost->forceFill(['publish_at' => CarbonImmutable::parse('2026-11-30 23:00:00')])->save();
    expect(app(StudioPlanApprovalPreflight::class)->problems($boost->fresh()))->toBe([StudioPlanApprovalProblem::StartBeforePost]);
    $boost->forceFill(['publish_at' => CarbonImmutable::parse('2026-12-01 06:00:00')])->save();

    approveStudioPlan($this->admin, $boost->fresh());
    $actions = StudioAction::query()->where('studio_plan_id', $boost->id)->orderBy('id')->get();

    expect($actions->pluck('type')->all())->toBe([StudioActionType::VotePost, StudioActionType::VoteRating])
        ->and($actions->pluck('parent_action_id')->all())->toBe([null, null])
        ->and($actions->map(fn (StudioAction $action): string => $action->occurs_at->toDateTimeString())->all())->toBe(['2026-12-01 06:05:00', '2026-12-01 06:07:00'])
        ->and($actions[0]->payload)->toMatchArray(['vote_type' => 'down'])
        ->and($actions[1]->payload)->toMatchArray(['rating_group_id' => $options[1]->rating_group_id, 'rating_option_id' => $options[1]->id]);
});

it('times a boost started on approval from the approval itself', function () {
    Carbon::setTestNow('2026-12-02 10:00:00');
    $boost = studioBoostOf($this->post);
    saveStudioVotes($this->admin, $boost, [studioVote(['type' => 'vote_post', 'personaUserId' => $this->persona->id, 'voteType' => 'up', 'offsetSeconds' => 900])]);

    approveStudioPlan($this->admin, $boost);

    expect(StudioAction::query()->where('studio_plan_id', $boost->id)->sole())
        ->occurs_at->toDateTimeString()->toBe('2026-12-02 10:15:00')
        ->run_after->toDateTimeString()->toBe('2026-12-02 10:15:00');
});

it('warns of no Persona answering in the branch of the comment on the post it wrote itself, but of one that comments there again or is to in another plan', function () {
    $own = postedComment($this->post, '2026-12-01 00:30:00', $this->persona);
    $boost = studioBoostOf($this->post);
    saveStudioDiscussion($this->admin, $boost, [
        discussionNode(['key' => 'a', 'replyToCommentId' => $own->id, 'personaUserId' => $this->persona->id, 'body' => 'Thank you!', 'offsetSeconds' => 3600]),
    ]);
    $preflight = app(StudioPlanApprovalPreflight::class);

    expect($preflight->warnings($boost->fresh()))->toBe([]);

    // Its reply under somebody else's comment is a comment there again.
    saveStudioDiscussion($this->admin, $boost->fresh(), [
        discussionNode(['key' => 'a', 'replyToCommentId' => $this->first->id, 'personaUserId' => $this->persona->id, 'body' => 'So calm, agreed.', 'offsetSeconds' => 3600]),
    ]);

    expect($preflight->warnings($boost->fresh()))->toBe([StudioPlanApprovalWarning::PersonaAlreadyCommented]);

    // In its own branch again, while another plan of the post still has it write there.
    saveStudioDiscussion($this->admin, $boost->fresh(), [
        discussionNode(['key' => 'a', 'replyToCommentId' => $own->id, 'personaUserId' => $this->persona->id, 'body' => 'Thank you!', 'offsetSeconds' => 3600]),
    ]);
    $other = StudioPlan::factory()->boosting($this->post)->create(['status' => StudioPlanStatus::Approved]);
    StudioAction::factory()->create([
        'studio_plan_id' => $other->id,
        'type' => StudioActionType::CreateComment,
        'actor_user_id' => $this->persona->id,
        'status' => StudioActionStatus::Pending,
        'payload' => ['discussion_node_id' => 1, 'body' => 'Later.'],
    ]);

    expect($preflight->warnings($boost->fresh()))->toBe([StudioPlanApprovalWarning::PostHasOpenPlan, StudioPlanApprovalWarning::PersonaAlreadyCommented]);
});
