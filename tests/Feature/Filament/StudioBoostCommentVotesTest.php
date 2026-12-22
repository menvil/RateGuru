<?php

use App\Actions\Votes\VoteCommentAction;
use App\Enums\StudioActionStatus;
use App\Enums\StudioActionType;
use App\Enums\StudioPlanPublicationMode;
use App\Enums\VoteType;
use App\Filament\Resources\StudioPlans\StudioActionPlan;
use App\Livewire\Admin\StudioPlanDiscussionEditor;
use App\Models\Comment;
use App\Models\StudioAction;
use App\Models\StudioPlanVote;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

/**
 * A boost's Discussion step and the comments already under its post: each
 * drawn with its up and down votes as the site counts them now and the votes
 * the plan prepares on it; the Comment votes editor prepares up and down
 * votes on it as on a comment of the plan's own — in its breakdown, on the
 * Timing and Voters tabs — never by its writer nor by a Persona that voted on
 * it on the site, and Spread over the posted comments sets them all at once,
 * more of them on the comments that already score higher. Once the boost
 * ran, a comment it wrote is drawn once, as its own.
 */
beforeEach(function () {
    Http::preventStrayRequests();
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
    $this->post = memberPublishedPost('2026-12-01 00:00:00');
    $this->writer = User::factory()->persona()->create(['name' => 'Writer Wendy']);
    // A member's comment that already scores well, and a Persona's reply under it.
    $this->member = postedComment($this->post, '2026-12-01 00:15:00', User::factory()->create(['name' => 'Member Max']), body: 'Such calm water here.');
    $this->member->forceFill(['upvotes_count' => 5, 'downvotes_count' => 1])->save();
    $this->reply = postedComment($this->post, '2026-12-01 00:30:00', $this->writer, $this->member, 'Agreed, so calm.');
    $this->voters = User::factory()->persona()->count(8)->create()->sortBy('id')->values()->all();
    $this->boost = studioBoostOf($this->post, ['publication_mode' => StudioPlanPublicationMode::AtDate, 'publish_at' => CarbonImmutable::parse('2026-12-01 00:10:00')]);
});

afterEach(function () {
    Carbon::setTestNow();
});

it('draws each comment already under the post with its votes on the site now and the votes the plan prepares on it', function () {
    saveStudioVotes($this->admin, $this->boost, [
        studioVote(['type' => 'vote_comment', 'personaUserId' => $this->voters[0]->id, 'voteType' => 'up', 'commentId' => $this->member->id, 'offsetSeconds' => 900]),
        studioVote(['type' => 'vote_comment', 'personaUserId' => $this->voters[1]->id, 'voteType' => 'down', 'commentId' => $this->member->id, 'offsetSeconds' => 960]),
        studioVote(['type' => 'vote_comment', 'personaUserId' => $this->voters[1]->id, 'voteType' => 'up', 'commentId' => $this->reply->id, 'offsetSeconds' => 1_500]),
    ]);

    $editor = Livewire::test(StudioPlanDiscussionEditor::class, ['planId' => $this->boost->id]);
    $rows = collect($editor->viewData('rows'))->filter(fn (array $row): bool => $row['posted'] ?? false)->keyBy('commentId');

    expect($rows[$this->member->id])->toMatchArray(['id' => 'p'.$this->member->id, 'live' => [5, 1], 'up' => 1, 'down' => 1])
        ->and($rows[$this->reply->id])->toMatchArray(['id' => 'p'.$this->reply->id, 'live' => [0, 0], 'up' => 1, 'down' => 0]);

    $editor->assertSee('▲ 5 ▼ 1')
        ->assertSeeHtml('data-live="E1"')
        // See breakdown opens a comment already there by its key.
        ->assertSeeHtml('{ node: \'p'.$this->member->id.'\' }');
});

it('prepares up and down votes on a comment already there in its breakdown, never by its writer nor by a Persona that voted on it on the site', function () {
    // One Persona voted on the reply on the site already; the reply is the writer's own.
    app(VoteCommentAction::class)->handle($this->voters[0], $this->reply->fresh(), VoteType::Up);
    $key = 'p'.$this->reply->id;

    $editor = discussionVotesEditor($this->boost)
        ->assertSet("targets.{$key}.up", 0)
        ->call('select', $key)->assertSet('selected', $key)
        ->assertSee('Comment votes · E2 · already posted')
        ->call('setVotes', $key, 'up', 5)
        ->call('stepVotes', $key, 'down', 1)
        ->assertHasNoErrors()
        ->assertSet("targets.{$key}.up", 5)->assertSet("targets.{$key}.down", 1)
        // The plan's own comments' totals are theirs: the posted comments' votes count apart.
        ->assertSet('totalUp', 0)
        ->assertSet("summary.{$key}", fn (array $entry): bool => $entry['up'] === 5 && $entry['down'] === 1 && $entry['problem'] === null);

    $votes = StudioPlanVote::query()->where('studio_plan_id', $this->boost->id)->get();

    expect($votes)->toHaveCount(6)
        ->and($votes->pluck('comment_id')->unique()->all())->toBe([$this->reply->id])
        ->and($votes->pluck('persona_user_id')->all())->not->toContain($this->writer->id)
        ->and($votes->pluck('persona_user_id')->all())->not->toContain($this->voters[0]->id)
        // From its own moment, twenty minutes after the start: never before it.
        ->and($votes->min('offset_seconds'))->toBeGreaterThanOrEqual(1_200)
        ->and($editor->get('status'))->toContain('+5 / −1 on comments already posted');

    // A priority is no setting of a comment already there: it takes no share of the totals.
    $editor->call('setPriority', $key, 'high')->assertSet("targets.{$key}.priority", 'normal');
});

it('sets the moment of a vote on a comment already there on the Timing tab, never before that comment, and lists it on the Voters tab', function () {
    $key = 'p'.$this->member->id;
    $editor = discussionVotesEditor($this->boost)->call('setVotes', $key, 'up', 1)->assertHasNoErrors();
    $vote = StudioPlanVote::query()->where('comment_id', $this->member->id)->sole();
    $timing = collect($editor->viewData('timing'));

    expect($timing->firstWhere('key', 'node-'.$key))->toMatchArray(['posted' => true, 'action' => 'Existing comment E1', 'seconds' => 300, 'dependency' => 'Already posted', 'votes' => [1, 0]])
        ->and($timing->firstWhere('key', 'vote-'.$key.'-'.$vote->persona_user_id))->toMatchArray(['kind' => 'vote', 'node' => $key, 'parent' => 'E1', 'vote' => 'up'])
        ->and(collect($editor->viewData('voterTable')['rows'])->firstWhere('persona.id', $vote->persona_user_id)['up'])->toBe(['E1']);

    // Before the comment: refused, the vote where it was.
    $editor->call('setMoment', $key, $vote->persona_user_id, 299);
    expect($vote->fresh()->offset_seconds)->toBe($vote->offset_seconds);

    $editor->call('setMoment', $key, $vote->persona_user_id, 7_200)->assertHasNoErrors();
    expect($vote->fresh()->offset_seconds)->toBe(7_200)
        ->and(StudioPlanVote::query()->whereKey($vote->id)->exists())->toBeTrue();

    // Fixed at its own moment: the Timing tab offers no field to move the comment itself.
    $editor->assertDontSeeHtml("{ id: {$key}, seconds }");
});

it('spreads many votes over the comments already there at once, so many of them up, more of them on the comments that already score higher', function () {
    $quiet = postedComment($this->post, '2026-12-01 00:40:00', User::factory()->create(), body: 'Nice.');
    $this->member->forceFill(['upvotes_count' => 40, 'downvotes_count' => 0])->save();
    User::factory()->persona()->count(16)->create();

    $editor = discussionVotesEditor($this->boost)
        ->set('postedVotes', 20)->set('postedUpPercent', 75)->set('postedSpread', 86_400)
        ->call('spreadOnPosted')
        ->assertHasNoErrors();
    $targets = $editor->get('targets');
    $on = fn (Comment $comment): int => $targets['p'.$comment->id]['up'] + $targets['p'.$comment->id]['down'];

    expect($on($this->member) + $on($this->reply) + $on($quiet))->toBe(20)
        ->and(array_sum(array_map(fn (Comment $comment): int => $targets['p'.$comment->id]['up'], [$this->member, $this->reply, $quiet])))->toBe(15)
        // Weighted toward the comment that already scores higher: never evenly.
        ->and($on($this->member))->toBeGreaterThan($on($this->reply) + $on($quiet))
        ->and($targets['p'.$this->member->id]['spread'])->toBe(86_400)
        ->and(StudioPlanVote::query()->whereNotNull('comment_id')->count())->toBe(20)
        ->and(StudioPlanVote::query()->whereNotNull('comment_id')->max('offset_seconds'))->toBeLessThanOrEqual(1_800 + 300 + 86_400);

    // Only the comments already there: the plan's own keep theirs.
    expect(StudioPlanVote::query()->whereNotNull('discussion_node_id')->exists())->toBeFalse();
});

it('names a vote on a comment already there in the Action plan by that comment', function () {
    saveStudioVotes($this->admin, $this->boost, [
        studioVote(['type' => 'vote_comment', 'personaUserId' => $this->voters[0]->id, 'voteType' => 'down', 'commentId' => $this->member->id, 'offsetSeconds' => 900]),
    ]);

    $row = collect(app(StudioActionPlan::class)->preview($this->boost->fresh(), 'discussion', 1)['rows'])->firstWhere('icon', 'thumbs-down');

    expect($row)->toMatchArray(['action' => 'Downvote E1', 'after' => 'After E1']);
});

it('draws a comment the boost wrote once it ran once, as its own, with its votes on the site now — and a member\'s reply to it under it', function () {
    Carbon::setTestNow('2026-12-02 10:00:00');
    $node = saveStudioDiscussion($this->admin, $this->boost, [
        discussionNode(['key' => 'c1', 'personaUserId' => $this->voters[0]->id, 'body' => 'Gorgeous evening light.', 'offsetSeconds' => 3_600]),
    ])->ids['c1'];
    approveStudioPlan($this->admin, $this->boost);

    // As the executor leaves it: the comment written, its action done with it.
    $written = postedComment($this->post, '2026-12-01 01:10:00', $this->voters[0], body: 'Gorgeous evening light.');
    $written->forceFill(['upvotes_count' => 3])->save();
    $answer = postedComment($this->post, '2026-12-01 02:00:00', User::factory()->create(), $written, 'Thanks!');
    StudioAction::query()->where('studio_plan_id', $this->boost->id)->where('type', StudioActionType::CreateComment)->sole()
        ->forceFill(['status' => StudioActionStatus::Done, 'result_type' => $written->getMorphClass(), 'result_id' => $written->id])->save();

    $rows = collect(Livewire::test(StudioPlanDiscussionEditor::class, ['planId' => $this->boost->id])->viewData('rows'));

    expect($rows->where('posted', true)->pluck('commentId')->all())->not->toContain($written->id)
        ->and($rows->where('posted', false)->pluck('id')->all())->toBe([$node])
        ->and($rows->firstWhere('id', $node)['live'])->toBe([3, 0])
        // The member's answer comes right under the comment the boost wrote.
        ->and($rows->search(fn (array $row): bool => ($row['commentId'] ?? null) === $answer->id))->toBe($rows->search(fn (array $row): bool => $row['id'] === $node) + 1)
        ->and(Livewire::test(StudioPlanDiscussionEditor::class, ['planId' => $this->boost->id])->viewData('boost')['posted'])->toBe(3);

    // Nor is it a comment already there to prepare votes on.
    expect(discussionVotesEditor($this->boost->fresh())->get('targets'))->not->toHaveKey('p'.$written->id);
});
