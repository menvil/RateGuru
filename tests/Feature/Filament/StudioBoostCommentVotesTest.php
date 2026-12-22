<?php

use App\Actions\Comments\HideCommentAction;
use App\Actions\Votes\VoteCommentAction;
use App\Enums\StudioActionStatus;
use App\Enums\StudioActionType;
use App\Enums\StudioPlanPublicationMode;
use App\Enums\VoteType;
use App\Filament\Resources\StudioPlans\StudioActionPlan;
use App\Livewire\Admin\StudioPlanDiscussionEditor;
use App\Livewire\Admin\StudioPlanDiscussionVotesEditor;
use App\Models\Comment;
use App\Models\StudioAction;
use App\Models\StudioPlanVote;
use App\Models\User;
use App\Support\Studio\StudioBoostThread;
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
 * more of them on the comments that already score higher, never more on one
 * than the voters chosen can cast. A comment hidden while the editor is open
 * stops no other comment's votes from being saved; one merely past the
 * latest the screens draw keeps its votes. Once the boost ran, a
 * comment it wrote is drawn once, as its own, leaving no gap in the names of
 * the others, nor a thread said to be cut.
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

it('keeps saving the votes on the other comments once a comment already there is hidden while the editor is open', function () {
    $editor = discussionVotesEditor($this->boost)->assertSet('targets.p'.$this->reply->id.'.up', 0);
    app(HideCommentAction::class)->handle(User::factory()->admin()->create(), $this->reply->fresh(), 'spam');

    $editor->call('setVotes', 'p'.$this->member->id, 'up', 2)
        ->assertHasNoErrors()
        ->assertSet('targets', fn (array $targets): bool => ! isset($targets['p'.$this->reply->id]))
        ->assertSet('unsaved', false)
        ->assertSet('status', fn (string $status): bool => str_contains($status, '+2 / −0 on comments already posted'));

    expect(StudioPlanVote::query()->where('studio_plan_id', $this->boost->id)->pluck('comment_id')->all())->toBe([$this->member->id, $this->member->id]);
});

it('opens and prepares votes on a comment written under the post while the editor is open, the others keeping what was set', function () {
    $editor = discussionVotesEditor($this->boost)->call('setVotes', 'p'.$this->member->id, 'up', 2)->assertHasNoErrors();
    $later = postedComment($this->post, '2026-12-01 00:40:00', User::factory()->create(), body: 'Nice.');
    $key = 'p'.$later->id;

    // Drawn on the next request with no votes yet, and no change to save.
    $editor->call('$refresh')
        ->assertSet("targets.{$key}", ['up' => 0, 'down' => 0, 'priority' => 'normal', 'first' => 300, 'spread' => 21_600, 'moments' => []])
        ->assertSet('targets.p'.$this->member->id.'.up', 2)
        ->assertSet('unsaved', false)
        ->call('select', $key)->assertSet('selected', $key)
        ->call('setVotes', $key, 'down', 1)
        ->assertHasNoErrors()
        ->assertSet("targets.{$key}.down", 1);

    expect(StudioPlanVote::query()->where('studio_plan_id', $this->boost->id)->orderBy('comment_id')->pluck('comment_id')->all())
        ->toBe([$this->member->id, $this->member->id, $later->id]);
});

it('keeps a comment already there apart from one of the plan\'s own by its key, through selecting it and setting its votes and timing', function () {
    $node = saveStudioDiscussion($this->admin, $this->boost, [
        discussionNode(['key' => 'c1', 'personaUserId' => $this->voters[0]->id, 'body' => 'Gorgeous evening light.', 'offsetSeconds' => 3_600]),
    ])->ids['c1'];
    $key = 'p'.$this->member->id;

    $editor = discussionVotesEditor($this->boost)
        // The comment's bare id names no comment already there: only its key does. The bare id is the plan's own
        // comment of that id, when there is one, as fresh tables can number both from one.
        ->call('select', $this->member->id)->assertSet('selected', $this->member->id === $node ? $node : null)
        ->call('select', $key)->assertSet('selected', $key)
        ->call('stepVotes', $key, 'up', 1)
        ->call('setVotes', $key, 'down', 1)
        ->call('setTiming', 'spread', 86_400, $key)
        ->assertHasNoErrors()
        ->assertSet("targets.{$key}", fn (array $target): bool => [$target['up'], $target['down'], $target['spread']] === [1, 1, 86_400])
        ->assertSet("targets.{$node}", fn (array $target): bool => [$target['up'], $target['down'], $target['spread']] === [0, 0, 21_600])
        ->assertSet('targets.p'.$this->reply->id.'.spread', 21_600);
    $vote = StudioPlanVote::query()->where('comment_id', $this->member->id)->where('vote_type', 'up')->sole();

    $editor->call('setMoment', $key, $vote->persona_user_id, 7_200)->assertHasNoErrors();

    expect($vote->fresh()->offset_seconds)->toBe(7_200)
        ->and(StudioPlanVote::query()->where('studio_plan_id', $this->boost->id)->whereNotNull('discussion_node_id')->exists())->toBeFalse();
});

it('takes the votes prepared on a comment hidden while the editor is open away with it, says so, and saves the rest', function () {
    $editor = discussionVotesEditor($this->boost)->call('setVotes', 'p'.$this->reply->id, 'up', 2)->assertHasNoErrors();
    expect(StudioPlanVote::query()->where('comment_id', $this->reply->id)->count())->toBe(2);
    app(HideCommentAction::class)->handle(User::factory()->admin()->create(), $this->reply->fresh(), 'spam');

    $editor->call('setVotes', 'p'.$this->member->id, 'down', 1)
        ->assertHasNoErrors()
        ->assertDispatched('rg-admin-toast', message: 'A comment already under the post is no longer shown there: its 2 prepared votes are taken away.', tone: 'warning')
        ->assertSet('unsaved', false);

    expect(StudioPlanVote::query()->where('studio_plan_id', $this->boost->id)->pluck('comment_id')->all())->toBe([$this->member->id]);
});

it('spreads votes over the comments already there no further than the voters chosen by hand can cast', function () {
    $quiet = postedComment($this->post, '2026-12-01 00:40:00', User::factory()->create(), body: 'Nice.');
    $chosen = [$this->voters[0]->id, $this->voters[1]->id];

    $editor = discussionVotesEditor($this->boost)
        ->set('voterMode', 'manual')->call('clearVoters')
        ->call('toggleVoter', $chosen[0])->call('toggleVoter', $chosen[1])
        ->set('postedVotes', 20)->set('postedUpPercent', 100)
        ->call('spreadOnPosted')
        ->assertHasNoErrors()
        // Two voters on each of the three comments: six votes fit, never twenty.
        ->assertDispatched('rg-admin-toast', message: 'Only 6 of the 20 votes fit: no comment takes more votes than personas can vote on it.', tone: 'warning');
    $targets = $editor->get('targets');

    expect(array_map(fn (Comment $comment): int => $targets['p'.$comment->id]['up'], [$this->member, $this->reply, $quiet]))->toBe([2, 2, 2])
        ->and($editor->get('summary'))->each->toHaveKey('problem', null)
        ->and(StudioPlanVote::query()->where('studio_plan_id', $this->boost->id)->pluck('persona_user_id')->unique()->sort()->values()->all())->toBe($chosen);
});

it('names the comments already there with no gap once the boost ran, in the tree, the votes editor and the Action plan, nor says the thread is cut', function () {
    Carbon::setTestNow('2026-12-02 10:00:00');
    $node = saveStudioDiscussion($this->admin, $this->boost, [
        discussionNode(['key' => 'c1', 'personaUserId' => $this->voters[0]->id, 'body' => 'Gorgeous evening light.', 'offsetSeconds' => 3_600]),
    ])->ids['c1'];
    approveStudioPlan($this->admin, $this->boost);
    $written = postedComment($this->post, '2026-12-01 01:10:00', $this->voters[0], body: 'Gorgeous evening light.');
    $answer = postedComment($this->post, '2026-12-01 02:00:00', User::factory()->create(), $written, 'Thanks!');
    $later = postedComment($this->post, '2026-12-01 03:00:00', User::factory()->create(), body: 'Wow.');
    StudioAction::query()->where('studio_plan_id', $this->boost->id)->where('type', StudioActionType::CreateComment)->sole()
        ->forceFill(['status' => StudioActionStatus::Done, 'result_type' => $written->getMorphClass(), 'result_id' => $written->id])->save();
    $names = [$this->member->id => 'E1', $this->reply->id => 'E2', $answer->id => 'E3', $later->id => 'E4'];

    $editor = Livewire::test(StudioPlanDiscussionEditor::class, ['planId' => $this->boost->id]);
    $rows = collect($editor->viewData('rows'));
    $own = $rows->firstWhere('id', $node)['label'];

    expect($rows->where('posted', true)->pluck('label', 'commentId')->all())->toBe($names)
        // The member's answer to the comment the boost wrote is under that comment, named as the plan's own.
        ->and($rows->firstWhere('commentId', $answer->id)['replyTo'])->toBe($own)
        ->and($editor->viewData('boost'))->toMatchArray(['posted' => 4, 'shows' => 4]);
    $editor->assertDontSeeHtml('data-testid="studio-discussion-posted-cut"');

    $anchors = array_filter(discussionVotesEditor($this->boost->fresh())->viewData('timing'), fn (array $row): bool => $row['posted'] && $row['kind'] !== 'vote');

    expect(array_values(array_map(fn (array $row): string => $row['action'], $anchors)))->toBe(['Existing comment E1', 'Existing reply E2', 'Existing reply E3', 'Existing comment E4'])
        ->and(StudioActionPlan::postedLabels($this->boost->fresh()))->toBe($names)
        // What a generation is sent keeps every comment's own name.
        ->and(array_values(StudioBoostThread::shownFor($this->post, $this->boost->fresh())->aliases()))->toBe(['posted_1', 'posted_2', 'posted_3', 'posted_4', 'posted_5']);
});

it('keeps the totals asked of the comments to come when the votes on a comment already there change, and shares them out once the tree is written', function () {
    $key = 'p'.$this->member->id;

    $editor = discussionVotesEditor($this->boost)
        ->set('totalUp', 4)->set('totalDown', 1)
        ->call('setVotes', $key, 'up', 2)
        ->call('stepVotes', $key, 'down', 1)
        ->assertHasNoErrors()
        ->assertSet("targets.{$key}.up", 2)->assertSet("targets.{$key}.down", 1)
        // Counted apart: the totals are still what is asked of the comments to come.
        ->assertSet('totalUp', 4)->assertSet('totalDown', 1)
        ->assertSet('unsaved', false);

    expect(session(StudioPlanDiscussionVotesEditor::ASKED_SESSION.'.'.$this->boost->id))->toMatchArray(['up' => 4, 'down' => 1])
        ->and(StudioPlanVote::query()->where('comment_id', $this->member->id)->count())->toBe(3);

    // Opened again, they are asked still; the tree written, they are shared out over it, the posted comment's votes kept.
    $editor = discussionVotesEditor($this->boost->fresh())->assertSet('totalUp', 4)->assertSet('totalDown', 1);
    $version = $this->boost->fresh()->lock_version;
    $node = saveStudioDiscussion($this->admin, $this->boost->fresh(), [
        discussionNode(['key' => 'c1', 'personaUserId' => $this->voters[0]->id, 'body' => 'Gorgeous evening light.', 'offsetSeconds' => 3_600]),
    ])->ids['c1'];

    $editor->dispatch(StudioPlanDiscussionEditor::VERSION_EVENT, planId: $this->boost->id, previous: $version, current: $version + 1, source: 'discussion')
        ->assertSet("targets.{$node}.up", 4)->assertSet("targets.{$node}.down", 1)
        ->dispatch(StudioPlanDiscussionVotesEditor::SAVE_EVENT)->assertHasNoErrors()->assertSet('unsaved', false);

    expect(StudioPlanVote::query()->where('discussion_node_id', $node)->count())->toBe(5)
        ->and(StudioPlanVote::query()->where('comment_id', $this->member->id)->count())->toBe(3);
});

it('keeps the votes prepared on a comment already there once newer comments push it past the latest the screens draw, and takes them only once it is hidden', function () {
    $key = 'p'.$this->member->id;
    $editor = discussionVotesEditor($this->boost)->call('setVotes', $key, 'up', 2)->assertHasNoErrors();
    // A runaway thread: as many newer comments as the screens draw, the member's comment and its reply older than all.
    runawayThread($this->post);

    // Still shown on the post: kept on the next request, drawn with its branch, and opened again as saved.
    $editor->call('$refresh')
        ->assertNotDispatched('rg-admin-toast')
        ->assertSet("targets.{$key}.up", 2)
        ->assertSet('targets', fn (array $targets): bool => isset($targets['p'.$this->reply->id]));

    expect(StudioBoostThread::shownFor($this->post, $this->boost->fresh())->comment($this->member->id))->not->toBeNull()
        ->and(StudioBoostThread::shownFor($this->post, $this->boost->fresh())->comment($this->reply->id)['parent_id'] ?? null)->toBe($this->member->id);

    discussionVotesEditor($this->boost->fresh())
        ->assertSet("targets.{$key}.up", 2)
        ->call('setVotes', 'p'.$this->reply->id, 'down', 1)
        ->assertHasNoErrors();

    expect(StudioPlanVote::query()->where('comment_id', $this->member->id)->count())->toBe(2)
        ->and(StudioPlanVote::query()->where('comment_id', $this->reply->id)->count())->toBe(1);

    // Hidden, it is gone from the post: its votes go with it, said so.
    app(HideCommentAction::class)->handle(User::factory()->admin()->create(), $this->member->fresh(), 'spam');

    $editor = discussionVotesEditor($this->boost->fresh());
    $editor->call('setVotes', 'p'.$this->reply->id, 'down', 2)
        ->assertHasNoErrors()
        ->assertSet('targets', fn (array $targets): bool => ! isset($targets[$key]));

    expect(StudioPlanVote::query()->where('comment_id', $this->member->id)->exists())->toBeFalse()
        ->and(StudioPlanVote::query()->where('comment_id', $this->reply->id)->count())->toBe(2);
});

it('keeps votes not saved yet on a comment already there that newer comments push past the latest the screens draw', function () {
    $key = 'p'.$this->member->id;
    // Chosen by hand, nobody yet: the votes asked can't be made, so nothing is saved.
    $editor = discussionVotesEditor($this->boost)
        ->set('voterMode', 'manual')->call('clearVoters')
        ->call('setVotes', $key, 'up', 2)
        ->assertSet("targets.{$key}.up", 2)
        ->assertSet('unsaved', true);

    expect(StudioPlanVote::query()->where('comment_id', $this->member->id)->exists())->toBeFalse();

    runawayThread($this->post);

    // No longer drawn, still shown on the post: the votes asked of it stay, and are saved once voters are chosen.
    $editor->call('$refresh')
        ->assertNotDispatched('rg-admin-toast')
        ->assertSet("targets.{$key}.up", 2)
        ->call('toggleVoter', $this->voters[0]->id)->call('toggleVoter', $this->voters[1]->id)
        ->assertHasNoErrors();

    expect(StudioPlanVote::query()->where('comment_id', $this->member->id)->pluck('persona_user_id')->sort()->values()->all())
        ->toBe([$this->voters[0]->id, $this->voters[1]->id]);

    discussionVotesEditor($this->boost->fresh())->assertSet("targets.{$key}.up", 2);
});
