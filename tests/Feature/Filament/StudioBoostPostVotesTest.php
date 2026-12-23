<?php

use App\Actions\Rating\VoteRatingOptionAction;
use App\Actions\Votes\VotePostAction;
use App\Enums\StudioActionType;
use App\Enums\VoteType;
use App\Filament\Resources\StudioPlans\Pages\EditStudioPlan;
use App\Livewire\Admin\StudioPlanPostVotesEditor;
use App\Livewire\Voting\RatingVoting;
use App\Models\PostRatingTotal;
use App\Models\RatingVote;
use App\Models\StudioPlanVote;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

/**
 * A boost's Post step: on its Post tab the post it targets as it is now — its
 * media, up and down votes and the answers to its rating questions, as the
 * site shows them, and nowhere else on the page — and on its Votes tab the
 * post votes editor on that post, before its Discussion: the post's author
 * never a voter, nor a Persona already at the post on the site, drawn or
 * chosen; a vote that slips in all the same sent back to that tab by the
 * Publication step.
 */
beforeEach(function () {
    Http::preventStrayRequests();
    $this->admin = User::factory()->admin()->create();
    $this->author = User::factory()->persona()->create(['name' => 'Author Ada']);
    $this->post = memberPublishedPost('2026-12-01 00:00:00', ['user_id' => $this->author->id]);
    [$this->group, $this->answers] = votableRatingQuestion();
    // Personas already at the post: one voted on it, one answered its question.
    $this->voted = User::factory()->persona()->create(['name' => 'Voted Vera']);
    $this->answered = User::factory()->persona()->create(['name' => 'Answered Anna']);
    $this->fresh = User::factory()->persona()->count(3)->create()->sortBy('id')->values()->all();
    app(VotePostAction::class)->handle($this->voted, $this->post->fresh(), VoteType::Up);
    app(VoteRatingOptionAction::class)->handle($this->answered, $this->post->fresh(), $this->answers[1]);
    $this->boost = studioBoostOf($this->post);
    $this->actingAs($this->admin);
});

it('shows the post\'s votes and the answers to each of its questions on the Post step\'s Post tab, as the site shows them', function () {
    // The counters and the stored totals are what the site shows, not the votes counted.
    PostRatingTotal::query()->updateOrCreate(['post_id' => $this->post->id, 'rating_group_id' => $this->group->id, 'rating_option_id' => $this->answers[0]->id], ['votes' => 4]);
    $this->post->forceFill(['upvotes_count' => 7, 'downvotes_count' => 1])->save();

    $target = Livewire::test(EditStudioPlan::class, ['record' => $this->boost->id])->viewData('target');

    expect($target)->toMatchArray(['up' => 7, 'down' => 1])
        ->and(collect($target['ratings'])->firstWhere('label', $this->group->translatedLabel()))->toBe([
            'label' => $this->group->translatedLabel(),
            'total' => 5,
            'options' => [
                ['label' => $this->answers[0]->translatedLabel(), 'count' => 4],
                ['label' => $this->answers[1]->translatedLabel(), 'count' => 1],
            ],
        ]);

    $page = Livewire::test(EditStudioPlan::class, ['record' => $this->boost->id])
        // Not on the post's card over the other steps: the figures are the Post tab's alone.
        ->assertDontSee('▲ 7 ▼ 1')
        ->call('editPart', 'votes')->call('showPostTab', 'texts');

    $page->assertSee('The post as it is now')
        ->assertSee('Step 1 of 3 · Post · Post')
        ->assertSee($this->answers[0]->translatedLabel().' 4 · '.$this->answers[1]->translatedLabel().' 1');

    // Once on the tab, not twice.
    expect(substr_count($page->html(), '▲ 7 ▼ 1'))->toBe(1);
});

it('reads an answer given in a regional scale into the question\'s own options, as the post\'s page does for a visitor', function () {
    $group = ratingQuestionWithOwnOptions(10);
    $europe = evenRegionalScale($group, ['A', 'B', 'C', 'D', 'E', 'F'], ['DE']);
    RatingVote::factory()->for($this->post)->for($group, 'group')->for($europe->currentOptions()->firstWhere('label', 'E'), 'option')->create();
    RatingVote::factory()->count(2)->for($this->post)->for($group, 'group')->for($group->options()->ordered()->get()[2], 'option')->create();

    auth()->logout();
    $site = Livewire::test(RatingVoting::class, ['post' => $this->post->fresh(), 'groupKey' => $group->key])->viewData('distribution');
    $this->actingAs($this->admin);

    $card = collect(Livewire::test(EditStudioPlan::class, ['record' => $this->boost->id])->viewData('target')['ratings'])->firstWhere('label', $group->translatedLabel());
    $labels = $group->options()->ordered()->get()->pluck('label', 'id');

    expect($card['options'])->toBe(collect($site)->map(fn (array $row, int $id): array => ['label' => (string) $labels[$id], 'count' => $row['count']])->values()->all())
        ->and($card['total'])->toBeGreaterThan(2);
});

it('gives a boost a Post step before its Discussion, the post as it is on one tab and the post votes editor of its post on the other', function () {
    $page = Livewire::test(EditStudioPlan::class, ['record' => $this->boost->id])->assertSet('step', 'discussion');

    // Back from the Discussion goes to the post's votes, as a publication's does.
    $page->call('previousStep')->assertSet('step', 'post')->assertSet('postTab', 'votes')
        ->assertSee('Step 1 of 3 · Post · Votes')
        ->assertSeeHtml('class="rg-admin-studio__votes-step" >')
        ->assertSeeHtml('wire:name="admin.studio-plan-post-votes-editor"')
        ->assertDontSee('The post as it is now')
        // Leaving the tab with a change not saved asks first, as a publication's Votes tab does.
        ->assertSeeHtml('($wire.step === &#039;post&#039; &amp;&amp; $store.rgPostVotes?.unsaved &amp;&amp; ($wire.postTab === &#039;votes&#039;) ? $dispatch(&#039;studio-post-votes-leave&#039;, { step: &#039;next&#039; }) : $wire.nextStep())')
        ->assertSeeHtml('($wire.step === &#039;post&#039; &amp;&amp; $store.rgPostVotes?.unsaved &amp;&amp; (true) ? $dispatch(&#039;studio-post-votes-leave&#039;, { step: &#039;publication&#039; }) : $wire.goToStep(&#039;publication&#039;))')
        // Back goes to the Post tab, and nowhere from there.
        ->call('previousStep')->assertSet('step', 'post')->assertSet('postTab', 'texts')
        ->assertSee('The post as it is now')
        ->assertDontSeeHtml('class="rg-admin-studio__votes-step" >')
        ->call('previousStep')->assertSet('step', 'post')->assertSet('postTab', 'texts')
        // Continue goes through the Votes tab to the Discussion.
        ->call('nextStep')->assertSet('step', 'post')->assertSet('postTab', 'votes')
        ->call('nextStep')->assertSet('step', 'discussion')
        ->call('editPart', 'votes')->assertSet('step', 'post')->assertSet('postTab', 'votes');
});

it('leaves the post\'s author, and every Persona already at the post on the site, out of a random draw', function () {
    $editor = postVotesEditor($this->boost)
        ->assertSet('authorId', $this->author->id)
        ->assertSet('boost', true)
        ->assertSee('Author Ada')->assertSee('Can’t vote on own post')
        ->assertSee('of 3 personas who can vote');

    $editor->set('postOn', true)->set('up', 2)->set('down', 1)
        ->call('setRatingTotal', $this->group->id, 3)
        ->assertHasNoErrors();

    $voters = StudioPlanVote::query()->where('studio_plan_id', $this->boost->id)->pluck('persona_user_id')->unique()->sort()->values()->all();

    expect($voters)->toBe(array_map(fn (User $persona): int => $persona->id, $this->fresh))
        ->and(StudioPlanVote::query()->where('studio_plan_id', $this->boost->id)->where('type', StudioActionType::VotePost)->count())->toBe(3)
        ->and(StudioPlanVote::query()->where('studio_plan_id', $this->boost->id)->where('type', StudioActionType::VoteRating)->count())->toBe(3);

    // A fourth vote needs a Persona there is none of: refused, nothing saved.
    $editor->set('up', 3)->assertHasErrors('post');
    expect(StudioPlanVote::query()->where('studio_plan_id', $this->boost->id)->where('type', StudioActionType::VotePost)->count())->toBe(3);
});

it('lists a Persona already at the post as one that can\'t be chosen, and never takes it', function () {
    $editor = postVotesEditor($this->boost)->set('voterMode', 'manual')->call('clearVoters')
        ->set('voterSearch', 'Voted Vera')
        ->assertSee('Already voted on this post or answered its questions, or scheduled to by another plan')
        ->call('toggleVoter', $this->voted->id)
        ->call('toggleVoter', $this->answered->id)
        ->call('toggleVoter', $this->author->id)
        ->assertSet('voterIds', []);

    $editor->set('voterSearch', '')->call('selectShown');

    expect($editor->get('voterIds'))->toEqualCanonicalizing(array_map(fn (User $persona): int => $persona->id, $this->fresh));
});

it('gives no vote to a Persona chosen before it voted on the post, and says so of one saved for it', function () {
    saveStudioVotes($this->admin, $this->boost, [studioVote(['type' => 'vote_post', 'personaUserId' => $this->fresh[0]->id, 'voteType' => 'up', 'offsetSeconds' => 300])]);
    app(VotePostAction::class)->handle($this->fresh[0], $this->post->fresh(), VoteType::Down);

    $editor = postVotesEditor($this->boost)->set('tab', 'timing')->assertSee('This persona already voted on the post on the site. Choose another one.');
    $problems = Livewire::test(EditStudioPlan::class, ['record' => $this->boost->id])->call('goToStep', 'publication')->viewData('publication')['problems'];

    expect(collect($problems)->firstWhere('code', 'vote_already_cast'))->toMatchArray(['part' => 'votes', 'where' => 'Post · Votes']);

    // Drawn again, the vote goes to a Persona new to the post.
    $editor->call('redraw')->assertHasNoErrors();

    expect(StudioPlanVote::query()->where('studio_plan_id', $this->boost->id)->sole()->persona_user_id)->toBeIn([$this->fresh[1]->id, $this->fresh[2]->id]);
});

it('counts a boost\'s votes from its start', function () {
    postVotesEditor($this->boost)->set('postOn', true)->set('up', 1)
        ->assertSee('after the start and the rest are spread over')
        ->set('tab', 'timing')
        ->assertSee('Counted from the plan’s start, which is never before the post was published.')
        ->assertSee('1 vote · relative to the plan’s start ·')
        ->assertDontSee('relative to publication');
});

it('leaves a Persona another approved boost of the post is still to vote on it with out of a random draw', function () {
    Carbon::setTestNow('2026-12-02 10:00:00');
    approvedBoostOf($this->admin, $this->post, [['type' => 'vote_post', 'personaUserId' => $this->fresh[0]->id, 'voteType' => 'up', 'offsetSeconds' => 600]]);

    postVotesEditor($this->boost)
        ->assertSee('of 2 personas who can vote')
        ->set('postOn', true)->set('up', 2)
        ->assertHasNoErrors();

    expect(StudioPlanVote::query()->where('studio_plan_id', $this->boost->id)->pluck('persona_user_id')->sort()->values()->all())
        ->toBe([$this->fresh[1]->id, $this->fresh[2]->id]);

    Carbon::setTestNow();
});

it('says of a Persona another approved boost of the post is still to vote on it with that it is scheduled to, never only that it voted', function () {
    Carbon::setTestNow('2026-12-02 10:00:00');
    $scheduled = $this->fresh[0];
    approvedBoostOf($this->admin, $this->post, [['type' => 'vote_post', 'personaUserId' => $scheduled->id, 'voteType' => 'up', 'offsetSeconds' => 600]]);
    // Chosen by hand before that boost was approved: kept on the list, given no vote.
    session()->put(StudioPlanPostVotesEditor::VOTERS_SESSION.'.'.$this->boost->id, ['mode' => 'manual', 'ids' => [$scheduled->id], 'count' => 1]);

    postVotesEditor($this->boost)
        ->assertSet('voterMode', 'manual')
        ->assertSet('voterIds', [$scheduled->id])
        ->assertSee('Voted or scheduled')
        ->assertSee('A deleted or restricted persona, the post’s author, or one that already voted on the post or answered its questions on the site, or is scheduled to by another plan, gets no new votes.')
        ->set('voterSearch', $scheduled->name)
        ->assertSee('Already voted on this post or answered its questions, or scheduled to by another plan');

    Carbon::setTestNow();
});
