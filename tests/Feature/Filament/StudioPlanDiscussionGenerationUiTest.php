<?php

use App\Enums\StudioDiscussionGenerationError;
use App\Enums\StudioDiscussionGenerationMode;
use App\Enums\StudioDiscussionGenerationStatus;
use App\Enums\StudioPlanStatus;
use App\Enums\StudioThreadMood;
use App\Filament\Resources\StudioPlans\Pages\EditStudioPlan;
use App\Jobs\Studio\GenerateStudioDiscussionJob;
use App\Livewire\Admin\StudioPlanDiscussionEditor;
use App\Models\Comment;
use App\Models\Post;
use App\Models\StudioAction;
use App\Models\StudioDiscussionNode;
use App\Models\StudioPlanDiscussionGeneration;
use App\Models\StudioPlanImageAnalysis;
use App\Models\User;
use App\Support\StudioAi\StudioDiscussionContext;
use App\Support\StudioAi\StudioRandom;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

/**
 * Writing the discussion with AI from the Discussion step, as the prototype's
 * works: Generate tree by the settings — how many comments, and the mood
 * pinned or drawn; the Personas are picked by the code as the tree is
 * generated — asked first when it would
 * replace comments, never while the post is unsaved or another generation is
 * on its way; read again while it is, and the tree it wrote taken in the
 * moment it is ready. Regenerate writes one comment again in place, with
 * Undo. Nothing is published.
 */
beforeEach(function () {
    Queue::fake();
    Http::preventStrayRequests();
    configureStudioDiscussionGeneration();
    app()->instance(StudioRandom::class, StudioRandom::seeded(9));
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
    $this->plan = discussionReadyStudioPlan(['created_by_user_id' => $this->admin->id]);
    [$this->anna, $this->boris, $this->clara] = [studioPersonaWithProfile([], ['display_name' => 'Anna']), studioPersonaWithProfile([], ['display_name' => 'Boris']), studioPersonaWithProfile([], ['display_name' => 'Clara'])];
});

afterEach(function () {
    Carbon::setTestNow();
});

/** The texts the model writes for a whole tree of three comments, one a slot. */
const WHOLE_TREE_TEXTS = ['Somebody owns this harbour now', 'The seagulls might disagree', 'That mist does all the work'];

it('asks nothing on opening, and polls for nothing', function () {
    discussionEditor($this->plan)
        ->assertSee('Discussion settings')
        ->assertSee('Generate from the settings above')
        ->assertSee('Generate tree')
        ->assertDontSeeHtml('wire:poll');

    expect(StudioPlanDiscussionGeneration::query()->exists())->toBeFalse();
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

it('keeps the settings within bounds: up to forty comments, fifteen at first, the mood drawn unless one is pinned', function () {
    discussionEditor($this->plan)
        ->assertSet('totalCount', 15)
        ->assertSet('mood', '')
        ->assertSee('15 comments · random mood · a persona each')
        ->assertSee('Some of them come as replies, as real threads have them.')
        ->set('totalCount', 99)->assertSet('totalCount', 40)
        // One comment answers nothing: no word of replies.
        ->set('totalCount', 1)->assertDontSee('Some of them come as replies')
        ->set('totalCount', 0)->assertSee('No discussion · the post publishes without automated comments')
        ->set('mood', 'shouty')->assertSet('mood', '');
});

it('offers the moods, Random first, and says who writes', function () {
    discussionEditor($this->plan)
        ->assertSeeInOrder(['Mood', 'Random', 'Admiring', 'Horny', 'Playful', 'Mixed'])
        ->assertSee('Drawn at random for each tree.')
        ->assertSee('Picked when the tree is generated: 3 active, those whose own language is the post’s first, then those who write it besides.')
        ->assertDontSee('Tone')
        ->assertDontSee('Top-level comments')
        ->set('mood', 'horny')
        ->assertSee('Every tree leans this way until you pick another.');
});

it('asks for the count and the mood set, the personas picked by the code only as the tree is generated', function () {
    $editor = discussionEditor($this->plan)->set('totalCount', 3)->set('mood', StudioThreadMood::Horny->value)
        ->assertSee('3 comments · Horny · a persona each');

    expect(StudioPlanDiscussionGeneration::query()->exists())->toBeFalse();

    $editor->call('generateTree', 0)->assertSet('awaiting', fn ($id) => $id !== null)->assertSeeHtml('wire:poll.3s="check"');

    $generation = StudioPlanDiscussionGeneration::query()->sole();

    expect($generation)->mode->toBe(StudioDiscussionGenerationMode::FullDiscussion)
        ->and($generation->persona_user_ids)->toEqualCanonicalizing([$this->anna->id, $this->boris->id, $this->clara->id])
        ->and($generation->parameters)->toMatchArray(['comments_asked' => 3, 'comment_count' => 3, 'mood' => 'horny', 'mood_asked' => 'horny']);
    Queue::assertPushed(GenerateStudioDiscussionJob::class, 1);
    $editor->assertSee('Generating the discussion', escape: false)->assertSee('Picked for the current tree, by the post’s language. Generate again to reshuffle.');
});

it('keeps the settings as last set for the plan, so the editor opened anew by a new publication\'s save generates with them, not the defaults', function () {
    discussionEditor($this->plan)->set('totalCount', 1)->set('mood', 'playful')
        ->assertSee('1 comment · Playful · a persona each');

    // The save Generate tree asked for on a new publication's page opens the plan's editor, which says to generate.
    discussionEditor($this->plan)
        ->assertSet('totalCount', 1)->assertSet('mood', 'playful')
        ->dispatch(StudioPlanDiscussionEditor::GENERATE_EVENT, planId: $this->plan->id)
        ->assertSet('awaiting', fn ($id) => $id !== null);

    expect(StudioPlanDiscussionGeneration::query()->sole())
        ->parameters->toMatchArray(['comments_asked' => 1, 'mood_asked' => 'playful'])
        ->persona_user_ids->toHaveCount(1);

    // Another plan keeps its own.
    discussionEditor(discussionReadyStudioPlan(['created_by_user_id' => $this->admin->id]))->assertSet('totalCount', 15)->assertSet('mood', '');

    // A mood kept that is no mood is not taken.
    session()->put(StudioPlanDiscussionEditor::SETTINGS_SESSION.'.'.$this->plan->id.'.mood', 'shouty');
    StudioPlanDiscussionGeneration::query()->delete();
    discussionEditor($this->plan)->assertSet('mood', '');
});

it('opens with the count and the mood the last whole tree was asked with, when none are kept', function () {
    discussionEditor($this->plan)->set('totalCount', 2)->set('mood', 'admiring')->call('generateTree', 0);
    session()->forget(StudioPlanDiscussionEditor::SETTINGS_SESSION);

    discussionEditor($this->plan)->assertSet('totalCount', 2)->assertSet('mood', 'admiring');

    // A mood drawn is drawn again.
    StudioPlanDiscussionGeneration::query()->delete();
    discussionEditor($this->plan)->set('mood', '')->call('generateTree', 0);
    session()->forget(StudioPlanDiscussionEditor::SETTINGS_SESSION);

    discussionEditor($this->plan)->assertSet('mood', '');
});

it('says so when there is no active persona to write the comments', function () {
    User::query()->whereKey([$this->anna->id, $this->boris->id, $this->clara->id])->update(['role' => 'user']);

    discussionEditor($this->plan)->call('generateTree', 0)
        ->assertDispatched('rg-admin-toast', message: StudioDiscussionGenerationError::NoPersonas->message());

    expect(StudioPlanDiscussionGeneration::query()->exists())->toBeFalse();
});

it('generates nothing while the post has unsaved changes, or a generation is on its way', function () {
    discussionEditor($this->plan)->call('generateTree', 2)
        ->assertDispatched('rg-admin-toast', message: 'Save the post first: the discussion is written from the saved title and description.');
    expect(StudioPlanDiscussionGeneration::query()->exists())->toBeFalse();

    $editor = discussionEditor($this->plan)->call('generateTree', 0);
    $editor->call('generateTree', 0)->assertDispatched('rg-admin-toast', message: 'A generation is already on its way. Wait for it before asking for another.');

    expect(StudioPlanDiscussionGeneration::query()->count())->toBe(1);
    Queue::assertPushed(GenerateStudioDiscussionJob::class, 1);
});

it('saves the post first when Generate tree is clicked with it changed, and generates once it is saved', function () {
    discussionEditor($this->plan)
        ->assertSeeHtml("x-on:click=\"\$store.adminEditor?.changes > 0 ? \$dispatch('save-studio-plan', { then: 'generate' }) : \$wire.generateTree(0)\"")
        ->assertSee('The post’s changes are saved first: the discussion is written from the saved title and description.');

    // The plan's editor saves the post, then says to generate.
    Livewire::test(EditStudioPlan::class, ['record' => $this->plan->id])->set('postTitle', 'A harbour, renamed')
        ->dispatch('save-studio-plan', then: 'generate')
        ->assertDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT, planId: $this->plan->id)
        ->assertDispatched('rg-admin-toast', message: 'Draft saved', tone: 'success');

    expect($this->plan->fresh()->title)->toBe('A harbour, renamed');

    // Found saved already, it says so at once; a save refused says nothing of generating; the top bar's Save draft never does.
    Livewire::test(EditStudioPlan::class, ['record' => $this->plan->id])->dispatch('save-studio-plan', then: 'generate')
        ->assertDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT, planId: $this->plan->id)
        ->assertNotDispatched('rg-admin-toast', message: 'Nothing to save');
    Livewire::test(EditStudioPlan::class, ['record' => $this->plan->id])->set('postTitle', 'ab')
        ->dispatch('save-studio-plan', then: 'generate')->assertHasErrors()->assertNotDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT);
    Livewire::test(EditStudioPlan::class, ['record' => $this->plan->id])->set('postTitle', 'Saved by the top bar')
        ->dispatch('save-studio-plan')->assertNotDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT);

    $editor = discussionEditor($this->plan->fresh());
    $editor->dispatch(StudioPlanDiscussionEditor::GENERATE_EVENT, planId: $this->plan->id + 1);

    expect(StudioPlanDiscussionGeneration::query()->exists())->toBeFalse();

    $editor->dispatch(StudioPlanDiscussionEditor::GENERATE_EVENT, planId: $this->plan->id)->assertSet('awaiting', fn ($id) => $id !== null);

    Queue::assertPushed(GenerateStudioDiscussionJob::class, 1);
});

it('generates nothing from a version somebody else saved after the editor was drawn, and shows that version', function () {
    $page = Livewire::test(EditStudioPlan::class, ['record' => $this->plan->id]);

    // Saved elsewhere meanwhile; this editor has nothing of its own to save.
    $this->plan->forceFill(['title' => 'Renamed elsewhere', 'lock_version' => $this->plan->lock_version + 1])->save();

    $page->dispatch('save-studio-plan', then: 'generate')
        ->assertNotDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT)
        ->assertDispatched(StudioPlanDiscussionEditor::RELOAD_EVENT, planId: $this->plan->id)
        ->assertDispatched('rg-admin-toast', message: 'This draft was saved elsewhere meanwhile. It now shows that version; nothing was generated.')
        ->assertSet('postTitle', 'Renamed elsewhere');
});

it('asks before a new tree replaces a discussion with comments, and asks for nothing until confirmed', function () {
    savedStudioBranchFixture($this->admin, $this->plan, $this->anna, $this->boris);

    $editor = discussionEditor($this->plan)->assertSee('Regenerate tree')->assertSee('The tree has comments. You’ll be asked before it’s replaced.')
        ->call('generateTree', 0)
        ->assertSet('confirmingGenerate', true)
        ->assertSee('Replace the discussion?')
        ->assertSee('4 current comments are replaced');

    expect(StudioPlanDiscussionGeneration::query()->exists())->toBeFalse();

    $editor->call('closeConfirmation')->assertSet('confirmingGenerate', false);
    expect(StudioPlanDiscussionGeneration::query()->exists())->toBeFalse();

    $editor->call('generateTree', 0)->call('confirmGenerate', 0)->assertSet('confirmingGenerate', false);
    expect(StudioPlanDiscussionGeneration::query()->count())->toBe(1);
});

it('takes the tree in the moment it is ready, never before', function () {
    Http::fake(['api.openai.com/*' => studioThreadResponder(WHOLE_TREE_TEXTS)]);
    $editor = discussionEditor($this->plan)->set('totalCount', 3)->call('generateTree', 0);
    $generation = StudioPlanDiscussionGeneration::query()->sole();

    $editor->call('check')->assertSet('awaiting', $generation->id);
    expect(StudioDiscussionNode::query()->exists())->toBeFalse();

    runStudioDiscussionJob($generation);
    $editor->call('check')
        ->assertSet('awaiting', null)
        ->assertSet('lockVersion', 2)
        ->assertDispatched(StudioPlanDiscussionEditor::VERSION_EVENT, planId: $this->plan->id, previous: 1, current: 2, source: 'discussion')
        ->assertDontSeeHtml('wire:poll')
        ->assertSee('Somebody owns this harbour now')->assertSee('The seagulls might disagree')->assertSee('That mist does all the work')
        ->assertSee('Anna')->assertSee('Boris')->assertSee('Clara');

    expect(StudioDiscussionNode::query()->count())->toBe(3)
        ->and($generation->fresh()->applied_at)->not->toBeNull();
});

it('replaces a discussion with comments once confirmed, ids new', function () {
    $saved = savedStudioBranchFixture($this->admin, $this->plan, $this->anna, $this->boris);
    Http::fake(['api.openai.com/*' => studioThreadResponder(WHOLE_TREE_TEXTS)]);
    $editor = discussionEditor($this->plan)->set('totalCount', 3)->call('generateTree', 0)->call('confirmGenerate', 0);

    runStudioDiscussionJob(StudioPlanDiscussionGeneration::query()->sole());
    $editor->call('check')->assertSet('lockVersion', 3);

    expect(StudioDiscussionNode::query()->pluck('body')->all())->toContain('Somebody owns this harbour now')->not->toContain('Lovely light.')
        ->and(StudioDiscussionNode::query()->whereKey(array_values($saved->ids))->exists())->toBeFalse();
});

it('leaves nothing to undo once a new tree is taken in, so an earlier Undo cannot put the old discussion back over it', function () {
    $saved = savedStudioBranchFixture($this->admin, $this->plan, $this->anna, $this->boris);
    Http::fake(['api.openai.com/*' => studioThreadResponder(WHOLE_TREE_TEXTS)]);
    $editor = discussionEditor($this->plan)->call('askDelete', $saved->ids['b'])->call('confirmDelete');
    $token = $editor->get('undo')['token'];

    $editor->set('totalCount', 3)->call('generateTree', 0)->call('confirmGenerate', 0);
    runStudioDiscussionJob(StudioPlanDiscussionGeneration::query()->sole());
    $editor->call('check')->assertSet('undo', null)
        ->dispatch('undo-studio-discussion', token: $token);

    expect(StudioDiscussionNode::query()->pluck('body')->all())->toContain('Somebody owns this harbour now')->not->toContain('Lovely light.');
});

it('says why a tree was not taken in, keeping the discussion as it is', function (Closure $settle, string $message) {
    savedStudioBranchFixture($this->admin, $this->plan, $this->anna, $this->boris);
    Carbon::setTestNow('2026-10-20 10:00:00');
    $editor = discussionEditor($this->plan)->call('generateTree', 0)->call('confirmGenerate', 0);
    $generation = StudioPlanDiscussionGeneration::query()->sole();

    $settle($generation, $this);
    $editor->call('check')
        ->assertSet('awaiting', null)
        ->assertSee('The tree wasn’t generated:')
        ->assertSee($message)
        ->assertSee('Try again');

    expect(StudioDiscussionNode::query()->count())->toBe(4)
        ->and($generation->fresh()->applied_at)->toBeNull();
})->with([
    'failed' => [fn ($generation) => $generation->forceFill(['status' => StudioDiscussionGenerationStatus::Failed, 'error_code' => StudioDiscussionGenerationError::RateLimited, 'finished_at' => now()])->save(), StudioDiscussionGenerationError::RateLimited->message()],
    'lost' => [fn () => Carbon::setTestNow('2026-10-20 10:10:00'), 'The generation did not finish. Try again.'],
    'written from a post that changed since' => [function ($generation, $test) {
        Http::fake(['api.openai.com/*' => studioThreadResponder()]);
        runStudioDiscussionJob($generation);
        $test->plan->forceFill(['title' => 'Another title'])->save();
    }, StudioDiscussionGenerationError::StaleContext->message()],
]);

it('takes in nothing another page of the plan took in already', function () {
    Http::fake(['api.openai.com/*' => studioThreadResponder(WHOLE_TREE_TEXTS)]);
    $editor = discussionEditor($this->plan)->set('totalCount', 3)->call('generateTree', 0);
    $generation = StudioPlanDiscussionGeneration::query()->sole();
    runStudioDiscussionJob($generation);
    applyStudioDiscussion($this->admin, $this->plan, $generation->fresh());

    $editor->call('check')->assertSet('awaiting', null)->assertSet('lockVersion', 2)->assertSet('conflict', false)
        // The page's other editors are told the version it took.
        ->assertDispatched(StudioPlanDiscussionEditor::RELOAD_EVENT, planId: $this->plan->id, current: 2, source: 'discussion');

    expect(StudioDiscussionNode::query()->count())->toBe(3);
});

it('waits for the whole tree another tab asked for when a comment is asked to be written again: one job, one request, no Undo of a comment', function () {
    savedStudioBranchFixture($this->admin, $this->plan, $this->anna, $this->boris);
    Http::fake(['api.openai.com/*' => studioThreadResponder(WHOLE_TREE_TEXTS)]);
    $tabB = discussionEditor($this->plan);
    discussionEditor($this->plan)->set('totalCount', 3)->call('generateTree', 0)->call('confirmGenerate', 0);
    $whole = StudioPlanDiscussionGeneration::query()->sole();

    $tabB->call('regenerate', StudioDiscussionNode::query()->where('body', 'Lovely light.')->value('id'), 0)
        ->assertSet('awaiting', $whole->id)->assertSet('rewriting', null)
        ->assertSeeHtml('data-generation="tree"')->assertDontSee('Rewriting…')
        ->assertDispatched('rg-admin-toast', message: 'A generation asked for earlier is still on its way, so nothing new was asked for: a new discussion tree is taken in once it’s ready.', tone: 'info');

    runStudioDiscussionJob($whole);
    $tabB->call('check')->assertSet('awaiting', null)->assertSet('undo', null)
        ->assertNotDispatched('rg-admin-toast', message: 'New text for C1 · same author and time');

    expect(StudioPlanDiscussionGeneration::query()->count())->toBe(1)
        ->and($whole->fresh()->applied_at)->not->toBeNull()
        ->and(StudioDiscussionNode::query()->pluck('body')->all())->toContain('Somebody owns this harbour now')->not->toContain('Lovely light.');
    Queue::assertPushed(GenerateStudioDiscussionJob::class, 1);
    Http::assertSentCount(1);
});

it('waits for the comment another tab asked to write again when a whole tree is asked for, replacing nothing else', function () {
    $saved = savedStudioBranchFixture($this->admin, $this->plan, $this->anna, $this->boris);
    $before = storedStudioDiscussionNodes($this->plan);
    Http::fake(['api.openai.com/*' => Http::response(studioThreadBody(['c1' => 'Written again']))]);
    $tabB = discussionEditor($this->plan);
    discussionEditor($this->plan)->call('regenerate', $saved->ids['a'], 0);
    $part = StudioPlanDiscussionGeneration::query()->sole();

    $tabB->set('totalCount', 3)->call('generateTree', 0)->call('confirmGenerate', 0)
        ->assertSet('awaiting', $part->id)->assertSet('rewriting', $saved->ids['a'])
        ->assertSeeHtml('data-generation="comment"')->assertSee('Rewriting…')
        ->assertDispatched('rg-admin-toast', message: 'A generation asked for earlier is still on its way, so nothing new was asked for: the new text for C1 is taken in once it’s ready.', tone: 'info');

    runStudioDiscussionJob($part);
    $tabB->call('check')->assertDispatched('rg-admin-toast', message: 'New text for C1 · same author and time', tone: 'success');

    expect($tabB->get('undo')['rows'])->toHaveCount(1)
        ->and($tabB->get('undo')['rows'][0])->toMatchArray(['id' => $saved->ids['a'], 'body' => 'Lovely light.'])
        ->and(storedStudioDiscussionNodes($this->plan))->toBe(array_replace($before, [$saved->ids['a'] => [null, $this->anna->id, 'Written again', 0, 60]]))
        ->and(StudioPlanDiscussionGeneration::query()->count())->toBe(1);
    Queue::assertPushed(GenerateStudioDiscussionJob::class, 1);
    Http::assertSentCount(1);
});

it('waits for the comment another administrator asked to write again, never the one asked for here', function () {
    $saved = savedStudioBranchFixture($this->admin, $this->plan, $this->anna, $this->boris);
    Http::fake(['api.openai.com/*' => Http::response(studioThreadBody(['c1' => 'Written again']))]);
    $mine = discussionEditor($this->plan);
    $this->actingAs(User::factory()->admin()->create());
    discussionEditor($this->plan)->call('regenerate', $saved->ids['a'], 0);
    $theirs = StudioPlanDiscussionGeneration::query()->sole();
    $this->actingAs($this->admin);

    $mine->call('regenerate', $saved->ids['b'], 0)
        ->assertSet('awaiting', $theirs->id)->assertSet('rewriting', $saved->ids['a'])
        ->assertDispatched('rg-admin-toast', message: 'A generation asked for earlier is still on its way, so nothing new was asked for: the new text for C1 is taken in once it’s ready.', tone: 'info');

    runStudioDiscussionJob($theirs);
    $mine->call('check')->assertDispatched('rg-admin-toast', message: 'New text for C1 · same author and time', tone: 'success');

    expect(StudioDiscussionNode::query()->findOrFail($saved->ids['a'])->body)->toBe('Written again')
        ->and(StudioDiscussionNode::query()->findOrFail($saved->ids['b'])->body)->toBe('Where is this?')
        ->and(StudioPlanDiscussionGeneration::query()->count())->toBe(1);
    Queue::assertPushed(GenerateStudioDiscussionJob::class, 1);
    Http::assertSentCount(1);
});

it('takes in a proposal finished while nobody was there, once, when the editor opens again — never asking anew', function (Closure $ask, Closure $taken) {
    $saved = savedStudioBranchFixture($this->admin, $this->plan, $this->anna, $this->boris);
    $ask($this, $saved);
    $generation = StudioPlanDiscussionGeneration::query()->sole();
    runStudioDiscussionJob($generation);

    expect($this->plan->fresh()->lock_version)->toBe(2);

    $reopened = discussionEditor($this->plan)->assertSet('awaiting', null)->assertSet('lockVersion', 3)
        ->assertDispatched(StudioPlanDiscussionEditor::VERSION_EVENT, planId: $this->plan->id, previous: 2, current: 3, source: 'discussion');
    $taken($this, $saved, $reopened);

    expect($generation->fresh()->applied_at)->not->toBeNull()
        ->and($this->plan->fresh()->lock_version)->toBe(3);
    $after = storedStudioDiscussionNodes($this->plan);

    // Opened once more, or asked again: nothing more is taken in, nothing new asked for.
    discussionEditor($this->plan)->assertSet('awaiting', null)->assertNotDispatched(StudioPlanDiscussionEditor::VERSION_EVENT);

    expect(storedStudioDiscussionNodes($this->plan))->toBe($after)
        ->and($this->plan->fresh()->lock_version)->toBe(3)
        ->and(StudioPlanDiscussionGeneration::query()->count())->toBe(1);
    Queue::assertPushed(GenerateStudioDiscussionJob::class, 1);
    Http::assertSentCount(1);
})->with([
    'a whole tree' => [function ($test) {
        Http::fake(['api.openai.com/*' => studioThreadResponder(WHOLE_TREE_TEXTS)]);
        discussionEditor($test->plan)->set('totalCount', 3)->call('generateTree', 0)->call('confirmGenerate', 0);
    }, function ($test, $saved, $reopened) {
        $reopened->assertSet('undo', null);
        expect(StudioDiscussionNode::query()->pluck('body')->all())->toContain('Somebody owns this harbour now')->not->toContain('Lovely light.');
    }],
    'a comment written again' => [function ($test, $saved) {
        Http::fake(['api.openai.com/*' => Http::response(studioThreadBody(['c1' => 'Written again']))]);
        discussionEditor($test->plan)->call('regenerate', $saved->ids['b'], 0);
    }, function ($test, $saved, $reopened) {
        $reopened->assertDispatched('rg-admin-toast', message: 'New text for C4 · same author and time', tone: 'success')
            ->assertSet('undo', fn ($undo) => $undo['rows'][0]['id'] === $saved->ids['b']);
        expect(StudioDiscussionNode::query()->findOrFail($saved->ids['b'])->body)->toBe('Written again')
            ->and(StudioDiscussionNode::query()->count())->toBe(4);
    }],
]);

it('takes in a finished proposal it did not ask for when Generate is asked again, rather than paying for another', function () {
    Http::fake(['api.openai.com/*' => studioThreadResponder(WHOLE_TREE_TEXTS)]);
    // Open before the tree was asked for elsewhere, so it waits for nothing.
    $tabB = discussionEditor($this->plan);
    discussionEditor($this->plan)->set('totalCount', 3)->call('generateTree', 0);
    $generation = StudioPlanDiscussionGeneration::query()->sole();
    runStudioDiscussionJob($generation);

    $tabB->set('totalCount', 5)->call('generateTree', 0)
        ->assertDispatched('rg-admin-toast', message: 'A generation asked for earlier has finished, so nothing new was asked for: a new discussion tree is taken in now.', tone: 'info')
        ->assertSet('awaiting', null);

    expect($generation->fresh()->applied_at)->not->toBeNull()
        ->and(StudioDiscussionNode::query()->count())->toBe(3)
        ->and(StudioPlanDiscussionGeneration::query()->count())->toBe(1);
    Queue::assertPushed(GenerateStudioDiscussionJob::class, 1);
    Http::assertSentCount(1);
});

it('takes in nothing the plan can no longer take when the editor opens again, writes over nobody, and lets a new one be asked for', function (Closure $since) {
    savedStudioBranchFixture($this->admin, $this->plan, $this->anna, $this->boris);
    Http::fake(['api.openai.com/*' => studioThreadResponder(WHOLE_TREE_TEXTS)]);
    discussionEditor($this->plan)->set('totalCount', 3)->call('generateTree', 0)->call('confirmGenerate', 0);
    $generation = StudioPlanDiscussionGeneration::query()->sole();
    runStudioDiscussionJob($generation);
    $since($this);
    $nodes = storedStudioDiscussionNodes($this->plan);
    $plan = $this->plan->fresh()->only(['lock_version', 'status', 'title']);

    $reopened = discussionEditor($this->plan)->assertSet('awaiting', null)->assertNotDispatched(StudioPlanDiscussionEditor::VERSION_EVENT);

    expect(storedStudioDiscussionNodes($this->plan))->toBe($nodes)
        ->and($this->plan->fresh()->only(['lock_version', 'status', 'title']))->toBe($plan)
        ->and(StudioPlanDiscussionGeneration::query()->whereNotNull('applied_at')->count())->toBe($generation->fresh()->applied_at !== null ? 1 : 0);

    if (! $this->plan->fresh()->isDraft()) {
        $reopened->assertSee('This plan is no longer a draft');

        return;
    }

    // What stays as history stands in the way of nothing.
    $reopened->call('generateTree', 0)->call('confirmGenerate', 0);

    expect(StudioPlanDiscussionGeneration::query()->count())->toBe(2)
        ->and(StudioPlanDiscussionGeneration::query()->latest('id')->first()->status)->toBe(StudioDiscussionGenerationStatus::Queued);
    Queue::assertPushed(GenerateStudioDiscussionJob::class, 2);
})->with([
    'another administrator\'s discussion since' => [fn ($test) => rewordStudioComment(User::factory()->admin()->create(), $test->plan, StudioDiscussionNode::query()->where('body', 'Lovely light.')->value('id'), 'Theirs.')],
    'the post retitled since' => [fn ($test) => $test->plan->forceFill(['title' => 'Mist on the harbour'])->save()],
    'taken in by another administrator' => [fn ($test) => applyStudioDiscussion(User::factory()->admin()->create(), $test->plan, StudioPlanDiscussionGeneration::query()->sole())],
    'approved since' => [fn ($test) => $test->plan->forceFill(['status' => StudioPlanStatus::Approved])->save()],
]);

it('takes in nothing it waited for once the plan is changed by somebody else or past its draft, keeping what they saved', function (Closure $since, string $said) {
    $saved = savedStudioBranchFixture($this->admin, $this->plan, $this->anna, $this->boris);
    Http::fake(['api.openai.com/*' => Http::response(studioThreadBody(['c1' => 'Written again']))]);
    $editor = discussionEditor($this->plan)->call('regenerate', $saved->ids['a'], 0);
    runStudioDiscussionJob(StudioPlanDiscussionGeneration::query()->sole());
    $since($this, $saved);
    $nodes = storedStudioDiscussionNodes($this->plan);

    $editor->call('check')->assertSet('awaiting', null)->assertDispatched('rg-admin-toast', message: $said);

    expect(storedStudioDiscussionNodes($this->plan))->toBe($nodes)
        ->and(StudioPlanDiscussionGeneration::query()->sole()->applied_at)->toBeNull();
})->with([
    'another administrator\'s discussion' => [fn ($test, $saved) => rewordStudioComment(User::factory()->admin()->create(), $test->plan, $saved->ids['b'], 'Theirs.'), 'Someone changed this draft after you opened it, so nothing was saved. Reload to see their version.'],
    'approved' => [fn ($test) => $test->plan->forceFill(['status' => StudioPlanStatus::Approved])->save(), 'This plan is no longer a draft, so nothing was saved.'],
]);

it('replaces a discussion only once Generate asked and was answered: Confirm alone does nothing', function () {
    savedStudioBranchFixture($this->admin, $this->plan, $this->anna, $this->boris);
    $before = storedStudioDiscussionNodes($this->plan);

    $editor = discussionEditor($this->plan)->set('totalCount', 0)->call('confirmGenerate', 0)->assertSet('confirmingGenerate', false);
    $editor->set('totalCount', 3)->call('generateTree', 0)->call('closeConfirmation')->call('confirmGenerate', 0);

    expect(storedStudioDiscussionNodes($this->plan))->toBe($before)
        ->and(StudioPlanDiscussionGeneration::query()->exists())->toBeFalse();
    Queue::assertNothingPushed();
});

it('writes one comment or reply again in place, same persona, parent and time, with Undo', function (string $target, string $mode) {
    $saved = savedStudioBranchFixture($this->admin, $this->plan, $this->anna, $this->boris);
    $before = storedStudioDiscussionNodes($this->plan);
    Http::fake(['api.openai.com/*' => Http::response(studioThreadBody(['c1' => 'Written again']))]);

    $editor = discussionEditor($this->plan)->call('regenerate', $saved->ids[$target], 0)
        ->assertSet('rewriting', $saved->ids[$target])
        ->assertSee('Rewriting…');

    $generation = StudioPlanDiscussionGeneration::query()->sole();
    expect($generation)->mode->value->toBe($mode)
        ->and($generation->targetNodeId())->toBe($saved->ids[$target]);

    runStudioDiscussionJob($generation);
    $label = $target === 'a' ? 'C1' : 'C2';
    $editor->call('check')
        ->assertSet('rewriting', null)
        ->assertDispatched('rg-admin-toast', message: "New text for {$label} · same author and time", tone: 'success');

    $after = storedStudioDiscussionNodes($this->plan);
    expect($after[$saved->ids[$target]])->toBe([...array_slice($before[$saved->ids[$target]], 0, 2), 'Written again', ...array_slice($before[$saved->ids[$target]], 3)]);

    foreach ($before as $id => $row) {
        if ($id !== $saved->ids[$target]) {
            expect($after[$id])->toBe($row);
        }
    }

    $editor->dispatch('undo-studio-discussion', token: $editor->get('undo')['token']);
    expect(storedStudioDiscussionNodes($this->plan))->toBe($before);
})->with([
    'a comment' => ['a', 'regenerate_comment'],
    'a reply' => ['a1', 'regenerate_reply'],
]);

it('says why a comment was not written again, keeping it', function () {
    $saved = savedStudioBranchFixture($this->admin, $this->plan, $this->anna, $this->boris);
    $editor = discussionEditor($this->plan)->call('regenerate', $saved->ids['b'], 0);
    StudioPlanDiscussionGeneration::query()->sole()->forceFill(['status' => StudioDiscussionGenerationStatus::Failed, 'error_code' => StudioDiscussionGenerationError::ProviderTimeout, 'finished_at' => now()])->save();

    $editor->call('check')->assertDispatched('rg-admin-toast', message: 'The comment wasn’t written again: '.StudioDiscussionGenerationError::ProviderTimeout->message());

    expect(StudioDiscussionNode::query()->findOrFail($saved->ids['b'])->body)->toBe('Where is this?');
});

it('gives a comment written again its text back, and writes nothing over another administrator\'s change made since', function () {
    $saved = savedStudioBranchFixture($this->admin, $this->plan, $this->anna, $this->boris);
    Http::fake(['api.openai.com/*' => Http::response(studioThreadBody(['c1' => 'Written again']))]);
    $editor = discussionEditor($this->plan)->call('regenerate', $saved->ids['a'], 0);
    runStudioDiscussionJob(StudioPlanDiscussionGeneration::query()->sole());
    $editor->call('check');

    expect($editor->get('undo')['rows'])->toHaveCount(1)
        ->and($editor->get('undo')['rows'][0])->toMatchArray(['id' => $saved->ids['a'], 'body' => 'Lovely light.']);

    rewordStudioComment(User::factory()->admin()->create(), $this->plan, $saved->ids['b'], 'Theirs.');
    $theirs = storedStudioDiscussionNodes($this->plan);

    $editor->dispatch('undo-studio-discussion', token: $editor->get('undo')['token'])->assertSet('conflict', true);

    expect(storedStudioDiscussionNodes($this->plan))->toBe($theirs)
        ->and(StudioDiscussionNode::query()->findOrFail($saved->ids['a'])->body)->toBe('Written again');
});

it('says a tree taken in was written for an earlier title or description, until it is kept as is or generated again', function () {
    Http::fake(['api.openai.com/*' => studioThreadResponder(WHOLE_TREE_TEXTS)]);
    $editor = discussionEditor($this->plan)->set('totalCount', 3)->call('generateTree', 0);
    $generation = StudioPlanDiscussionGeneration::query()->sole();

    expect($generation->parameters['source_text_fingerprint'])->toBe(StudioDiscussionContext::textFingerprint('A quiet harbour at dawn', $this->plan->description));

    runStudioDiscussionJob($generation);
    $editor->call('check')->assertDontSee('generated for an earlier title');

    // The texts as they are stored: spaces around them change nothing.
    $this->plan->forceFill(['title' => '  A quiet harbour at dawn '])->save();
    discussionEditor($this->plan)->assertDontSee('generated for an earlier title');

    $this->plan->forceFill(['description' => 'Mist over the water.'])->save();
    $editor = discussionEditor($this->plan)
        ->assertSee('The discussion was generated for an earlier title or description. It isn’t regenerated automatically.')
        ->assertSee('Keep as is');

    $editor->call('keepDiscussion')->assertHasNoErrors()->assertDontSee('generated for an earlier title');
    discussionEditor($this->plan)->assertDontSee('generated for an earlier title');

    expect($this->plan->fresh()->lock_version)->toBe(2)
        ->and(StudioDiscussionNode::query()->count())->toBe(3);

    // Changed again, it is said again; Regenerate asks before replacing the tree.
    $this->plan->forceFill(['title' => 'Mist on the harbour'])->save();
    discussionEditor($this->plan)->assertSee('generated for an earlier title')
        ->call('generateTree', 0)->assertSet('confirmingGenerate', true)->assertSee('Replace the discussion?');
});

it('says nothing of the texts for an empty discussion, one written by hand, or a tree asked for before they were kept with it', function () {
    Http::fake(['api.openai.com/*' => studioThreadResponder(WHOLE_TREE_TEXTS)]);
    commentFromDialog(discussionEditor($this->plan), $this->anna, 'By hand.')->assertHasNoErrors();
    $this->plan->forceFill(['title' => 'Mist on the harbour'])->save();
    discussionEditor($this->plan)->assertDontSee('generated for an earlier title');

    $editor = discussionEditor($this->plan)->set('totalCount', 3)->call('generateTree', 0)->call('confirmGenerate', 0);
    $generation = StudioPlanDiscussionGeneration::query()->sole();
    runStudioDiscussionJob($generation);
    $editor->call('check');
    $generation->refresh()->forceFill(['parameters' => Arr::except($generation->parameters, 'source_text_fingerprint')])->save();
    $this->plan->forceFill(['title' => 'Another title'])->save();

    discussionEditor($this->plan)->assertDontSee('generated for an earlier title');

    $generation->forceFill(['parameters' => [...$generation->parameters, 'source_text_fingerprint' => 'earlier']])->save();
    discussionEditor($this->plan)->assertSee('generated for an earlier title')
        ->set('totalCount', 0)->call('generateTree', 0)->call('confirmGenerate', 0)
        ->assertDontSee('generated for an earlier title');
});

it('waits for a generation found on its way when the step opens', function () {
    $saved = savedStudioBranchFixture($this->admin, $this->plan, $this->anna, $this->boris);
    $generation = requestStudioDiscussion($this->admin, $this->plan, ['mode' => StudioDiscussionGenerationMode::RegenerateComment, 'targetNodeId' => $saved->ids['a']]);

    discussionEditor($this->plan)
        ->assertSet('awaiting', $generation->id)
        ->assertSet('rewriting', $saved->ids['a'])
        ->assertSeeHtml('wire:poll.3s="check"');
});

it('offers no generation without a saved title, a finished analysis or a configured integration, and works by hand', function () {
    config(['content_studio.image_analysis.enabled' => false]);

    discussionEditor($this->plan)
        ->assertSee('Discussion generation is not configured. Comments can still be written by hand.')
        ->call('generateTree', 0)
        ->assertDispatched('rg-admin-toast', message: StudioDiscussionGenerationError::NotConfigured->message());

    commentFromDialog(discussionEditor($this->plan), $this->anna, 'By hand.')->assertHasNoErrors();

    expect(StudioPlanDiscussionGeneration::query()->exists())->toBeFalse()
        ->and(StudioDiscussionNode::query()->sole()->body)->toBe('By hand.');

    config(['content_studio.image_analysis.enabled' => true]);
    $this->plan->forceFill(['title' => null])->save();
    discussionEditor($this->plan)->assertSee('Save the post’s final title first: the discussion is written from it.');
});

it('stops waiting for a photo analysis whose worker died, and says to run it again', function () {
    $this->plan->imageAnalysis()->delete();
    StudioPlanImageAnalysis::factory()->forPlan($this->plan)->running()->create(['requested_at' => now()->subDay(), 'started_at' => now()->subDay()]);

    discussionEditor($this->plan->fresh())
        ->assertSee('The photo analysis did not finish. Run it again on the Post step; the discussion is written from it.')
        ->assertDontSeeHtml('wire:poll');
});

it('empties the discussion when none is planned, with no request at all', function () {
    savedStudioBranchFixture($this->admin, $this->plan, $this->anna, $this->boris);

    discussionEditor($this->plan)->set('totalCount', 0)
        ->assertSee('Nothing is generated: the tree is emptied.')
        ->call('generateTree', 0)->call('confirmGenerate', 0)
        ->assertSee('No discussion planned');

    expect(StudioDiscussionNode::query()->exists())->toBeFalse()
        ->and(StudioPlanDiscussionGeneration::query()->exists())->toBeFalse();
    Http::assertNothingSent();
});

it('publishes nothing: no post, comment, action or vote', function () {
    Http::fake(['api.openai.com/*' => studioThreadResponder(WHOLE_TREE_TEXTS)]);
    $editor = discussionEditor($this->plan)->set('totalCount', 3)->call('generateTree', 0);
    runStudioDiscussionJob(StudioPlanDiscussionGeneration::query()->sole());
    $editor->call('check');

    expect(StudioDiscussionNode::query()->count())->toBe(3)
        ->and(Post::query()->exists())->toBeFalse()
        ->and(Comment::query()->exists())->toBeFalse()
        ->and(StudioAction::query()->exists())->toBeFalse()
        ->and(DB::table('post_votes')->exists())->toBeFalse()
        ->and(DB::table('comment_votes')->exists())->toBeFalse();
});

it('marks a comment whose text the checks still turned down, until it is written again or edited', function () {
    // The second comment opens as the first does, in both answers: kept, and flagged.
    Http::fake(['api.openai.com/*' => studioThreadResponder(['Lovely light on the water', 'Lovely harbour, honestly', 'That mist does all the work'])]);
    $editor = discussionEditor($this->plan)->set('totalCount', 3)->call('generateTree', 0);
    runStudioDiscussionJob(StudioPlanDiscussionGeneration::query()->sole());
    $editor->call('check');

    $generation = StudioPlanDiscussionGeneration::query()->sole();
    $flagged = collect($generation->result['nodes'])->whereIn('key', $generation->result['flagged']);

    // Taken in, each slot kept with the comment it became.
    expect($flagged)->not->toBeEmpty()
        ->and(array_keys($generation->parameters['node_ids']))->toEqualCanonicalizing(array_column($generation->result['nodes'], 'key'))
        ->and(StudioDiscussionNode::query()->whereKey($generation->parameters['node_ids'])->count())->toBe(3);

    $editor->assertSee('Needs a look')->assertSee('to look at')->assertSeeHtml('data-flagged=');
    $node = StudioDiscussionNode::query()->where('body', $flagged->first()['body'])->where('persona_user_id', $flagged->first()['persona_user_id'])->sole();

    rewordStudioComment($this->admin, $this->plan, $node->id, 'A harbour I would sail from');

    discussionEditor($this->plan)->assertDontSee('Needs a look');
});

it('says a tree taken in was written in another language than the post\'s now, until it is kept as is', function () {
    Http::fake(['api.openai.com/*' => studioThreadResponder(WHOLE_TREE_TEXTS)]);
    $editor = discussionEditor($this->plan)->set('totalCount', 3)->call('generateTree', 0)->assertSee('Comments are written in the post’s language, English, each by a persona who writes it while any is left');
    runStudioDiscussionJob(StudioPlanDiscussionGeneration::query()->sole());
    $editor->call('check')->assertDontSee('generated in English');

    // Nobody changed it since it was taken in, and nothing writes it again yet: the administrator's to write again.
    $this->plan->forceFill(['language' => 'ru'])->save();
    discussionEditor($this->plan)
        ->assertSee('The discussion was generated in English, and the post is in Russian now. Nobody changed it since: Regenerate writes it in Russian in its place.')
        ->assertDontSee('takes its place once it is ready')
        ->assertSee('Regenerate')
        ->assertSeeHtml('data-testid="studio-discussion-stale"');

    // The post written again in the post's language on its way: its thread takes the discussion's place.
    StudioPlanImageAnalysis::query()->where('studio_plan_id', $this->plan->id)->update(['status' => 'running', 'started_at' => now()]);
    discussionEditor($this->plan)
        ->assertSee('The discussion was generated in English, and the post is in Russian now. Nobody changed it since, so the thread the Post step writes in Russian takes its place once it is ready.');

    // Its post's request unconfigured: nothing promised.
    config(['content_studio.image_analysis.enabled' => false]);
    discussionEditor($this->plan)->assertDontSee('takes its place once it is ready')->assertSee('Regenerate writes it in Russian in its place.');
    configureStudioDiscussionGeneration();
    StudioPlanImageAnalysis::query()->where('studio_plan_id', $this->plan->id)->update(['status' => 'completed', 'started_at' => null]);

    // Changed by hand since: it stays, and says so.
    rewordStudioComment($this->admin, $this->plan, (int) StudioDiscussionNode::query()->orderBy('id')->value('id'), 'Changed by hand.');
    $editor = discussionEditor($this->plan->fresh())
        ->assertSee('The discussion was generated in English, and the post is in Russian now. It isn’t regenerated automatically, so nothing changed by hand is lost.')
        ->assertSee('Keep as is');

    $editor->call('keepDiscussion')->assertHasNoErrors()->assertDontSee('generated in English');

    expect(StudioPlanDiscussionGeneration::query()->sole()->parameters['kept_language'])->toBe('ru');
    discussionEditor($this->plan)->assertDontSee('generated in English');

    // Changed again, and its texts with it: both are said.
    $this->plan->forceFill(['language' => 'de', 'title' => 'Mist on the harbour'])->save();
    discussionEditor($this->plan)->assertSee('The discussion was generated in English for an earlier title or description, and the post is in German now.');
});
