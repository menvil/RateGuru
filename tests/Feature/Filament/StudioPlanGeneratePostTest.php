<?php

use App\Enums\StudioDiscussionGenerationMode;
use App\Enums\StudioImageAnalysisStatus;
use App\Filament\Resources\StudioPlans\Pages\CreateStudioPlan;
use App\Filament\Resources\StudioPlans\Pages\EditStudioPlan;
use App\Jobs\Studio\AnalyzeStudioPlanImageJob;
use App\Jobs\Studio\GenerateStudioDiscussionJob;
use App\Livewire\Admin\StudioPlanDiscussionEditor;
use App\Livewire\Admin\StudioPlanTextSuggestionsCard;
use App\Models\StudioDiscussionNode;
use App\Models\StudioPlan;
use App\Models\StudioPlanDiscussionGeneration;
use App\Models\StudioPlanImageAnalysis;
use App\Models\StudioPlanTextGeneration;
use App\Models\User;
use App\Support\StudioAi\StudioDiscussionContext;
use App\Support\StudioAi\StudioRandom;
use Database\Factories\StudioPlanTextGenerationFactory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/**
 * Generate post on the editor's Post step, the page's half of it: once the
 * post's request — Generate post's, or that of media just kept on the page —
 * has written the title options, the thread is asked for, written for the
 * title typed or chosen, or else for the first option, put in the draft as
 * choosing it would and saved with it; a discussion with comments is
 * replaced only when Generate post asked first. A title changed afterwards
 * offers Write the thread again, never writing it by itself. The Discussion
 * step's editor asks for the thread without asking again, hidden as it is,
 * and takes it in there.
 */
beforeEach(function () {
    Storage::fake('public');
    Queue::fake();
    Http::preventStrayRequests();
    configureStudioDiscussionGeneration();
    app()->instance(StudioRandom::class, StudioRandom::seeded(9));
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
});

/** A Draft whose post's request has written its options: the plan, and the attempt that wrote them. */
function postWrittenPlan(array $attributes = []): array
{
    $plan = studioPlanWithFinishedAnalysis($attributes);
    $attempt = StudioPlanImageAnalysis::query()->where('studio_plan_id', $plan->id)->value('attempt_id');
    StudioPlanTextGeneration::factory()->forPlan($plan)->completed()->create(['attempt_id' => $attempt, 'language' => $plan->language]);

    return [$plan, $attempt];
}

it('puts the first option in a draft with no title, saves it, and asks for the thread without asking again', function () {
    [$plan, $attempt] = postWrittenPlan();

    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $attempt, replaces: false)
        ->assertHasNoErrors()
        ->assertSet('postTitle', StudioPlanTextGenerationFactory::titles()[0])
        ->assertSet('lockVersion', 2)
        ->assertDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT, planId: $plan->id, confirmed: true);

    expect($plan->fresh())->title->toBe(StudioPlanTextGenerationFactory::titles()[0])->lock_version->toBe(2)
        ->and($page->get('saved')['title'])->toBe(StudioPlanTextGenerationFactory::titles()[0]);
});

it('keeps a title typed or chosen, never writing over it', function () {
    [$plan, $attempt] = postWrittenPlan(['title' => 'Saved title']);

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->set('postTitle', 'Typed, not saved')
        ->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $attempt, replaces: false)
        ->assertSet('postTitle', 'Typed, not saved')
        ->assertDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT, planId: $plan->id, confirmed: true);

    expect($plan->fresh()->title)->toBe('Typed, not saved');
});

it('asks for the thread at once for a post saved as it is, saving nothing', function () {
    [$plan, $attempt] = postWrittenPlan(['title' => 'Saved title']);

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $attempt, replaces: false)
        ->assertNotDispatched('rg-admin-toast')
        ->assertDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT, planId: $plan->id, confirmed: true);

    expect($plan->fresh()->lock_version)->toBe(1);
});

it('replaces no comment unasked: media kept on the page leaves a discussion with comments to the Discussion step', function () {
    [$plan, $attempt] = postWrittenPlan(['title' => 'Saved title']);
    StudioDiscussionNode::factory()->create(['studio_plan_id' => $plan->id]);

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $attempt, replaces: false)
        ->assertNotDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT)
        ->assertDispatched('rg-admin-toast', message: 'The post is written. Its discussion has comments, so no thread was written: write it again on the Discussion step.', tone: 'info');

    // Generate post asked first: the thread replaces them.
    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $attempt, replaces: true)
        ->assertDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT, planId: $plan->id, confirmed: true);
});

it('goes on for its own plan and its post\'s own attempt only', function () {
    [$plan, $attempt] = postWrittenPlan();

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id + 1, attemptId: $attempt, replaces: false)
        ->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: 'not-an-attempt', replaces: false)
        ->assertSet('postTitle', '')
        ->assertNotDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT);

    expect($plan->fresh()->lock_version)->toBe(1);
});

it('saves a new publication\'s draft with the first option and asks for the thread in the editor it opens', function () {
    $page = Livewire::test(CreateStudioPlan::class)->upload('photo', [UploadedFile::fake()->image('harbour.jpg', 64, 64)]);
    $plan = StudioPlan::query()->sole();
    $analysis = StudioPlanImageAnalysis::query()->sole();
    StudioPlanTextGeneration::factory()->forPlan($plan)->completed()->create(['attempt_id' => $analysis->attempt_id]);

    // Kept on the page: the card about it goes on to the thread.
    expect($page->get('keptMediaId'))->toBe($plan->image_asset_id)
        ->and($page->viewData('afterMedia'))->toBeTrue();

    $page->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $analysis->attempt_id, replaces: false)
        ->assertRedirect(EditStudioPlan::getUrl(['record' => $plan->id]));

    expect($plan->fresh()->title)->toBe(StudioPlanTextGenerationFactory::titles()[0])
        ->and(session(CreateStudioPlan::RESUME))->toMatchArray(['plan' => $plan->id, 'thread' => true, 'generate' => false]);

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->assertDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT, planId: $plan->id, confirmed: true);
});

it('saves a language chosen and not saved yet, then goes on with Generate post', function () {
    [$plan] = postWrittenPlan(['title' => 'Saved title']);

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->set('postLanguage', 'ru')
        ->dispatch('save-studio-plan', then: 'post')
        ->assertHasNoErrors()
        ->assertDispatched(StudioPlanTextSuggestionsCard::POST_EVENT, planId: $plan->id)
        ->assertNotDispatched('rg-admin-toast', message: 'Nothing to save');

    expect($plan->fresh()->language)->toBe('ru');
});

it('offers Write the thread again once the post\'s texts or language changed since its thread, never writing it by itself', function () {
    [$plan] = postWrittenPlan(['title' => 'Saved title']);
    StudioDiscussionNode::factory()->count(2)->create(['studio_plan_id' => $plan->id]);
    $tree = StudioPlanDiscussionGeneration::factory()->completed()->create([
        'studio_plan_id' => $plan->id,
        'applied_at' => now(),
        'parameters' => ['language' => 'en', 'source_text_fingerprint' => StudioDiscussionContext::textFingerprint('Saved title', null)],
    ]);

    $html = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->html();

    // As saved, the thread is the post's: offered only as the texts typed change, in the browser.
    expect($html)->toContain('data-testid="studio-thread-stale"')
        ->toMatch('/x-cloak[^>]*data-testid="studio-thread-stale"/')
        ->toContain("String(\$wire.postTitle ?? '').trim() !== (\$wire.saved?.title ?? '')");

    $plan->forceFill(['title' => 'Another title'])->save();
    expect(Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->html())->not->toMatch('/x-cloak[^>]*data-testid="studio-thread-stale"/');

    $tree->forceFill(['parameters' => ['language' => 'en', 'source_text_fingerprint' => StudioDiscussionContext::textFingerprint('Another title', null)]])->save();
    $plan->forceFill(['language' => 'ru'])->save();
    expect(Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->html())->not->toMatch('/x-cloak[^>]*data-testid="studio-thread-stale"/');

    expect(StudioPlanDiscussionGeneration::query()->count())->toBe(1);
    Queue::assertNothingPushed();
});

it('asks before Write the thread again replaces comments, and saves what is typed first', function () {
    [$plan] = postWrittenPlan(['title' => 'Saved title']);
    StudioDiscussionNode::factory()->count(2)->create(['studio_plan_id' => $plan->id]);

    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->set('postTitle', 'A new title')
        ->call('writeThreadAgain')
        ->assertSet('confirmingThread', true)
        ->assertSee('Write the thread again?')
        ->assertSee('2 current comments are replaced')
        ->assertNotDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT);

    $page->call('closeThreadConfirmation')->assertSet('confirmingThread', false)->call('confirmThread')
        ->assertNotDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT);

    $page->call('writeThreadAgain')->call('confirmThread')
        ->assertSet('confirmingThread', false)
        ->assertDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT, planId: $plan->id, confirmed: true);

    expect($plan->fresh()->title)->toBe('A new title');
});

it('writes the thread at once, unasked, for a discussion with no comment', function () {
    [$plan] = postWrittenPlan(['title' => 'Saved title']);

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->call('writeThreadAgain')
        ->assertSet('confirmingThread', false)
        ->assertDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT, planId: $plan->id, confirmed: true);
});

it('has the discussion\'s editor ask for the thread Generate post asked for without asking again, and say it is on its way', function () {
    [studioPersonaWithProfile(), studioPersonaWithProfile(), studioPersonaWithProfile()];
    $plan = discussionReadyStudioPlan(['created_by_user_id' => $this->admin->id]);
    StudioDiscussionNode::factory()->create(['studio_plan_id' => $plan->id, 'persona_user_id' => studioPersonaWithProfile()->id]);

    discussionEditor($plan)->set('totalCount', 3)
        ->dispatch(StudioPlanDiscussionEditor::GENERATE_EVENT, planId: $plan->id, confirmed: true)
        ->assertSet('confirmingGenerate', false)
        ->assertSet('awaiting', fn ($id) => $id !== null)
        ->assertDispatched(StudioPlanDiscussionEditor::ASKED_EVENT, planId: $plan->id);

    expect(StudioPlanDiscussionGeneration::query()->sole())->mode->toBe(StudioDiscussionGenerationMode::FullDiscussion);
    Queue::assertPushed(GenerateStudioDiscussionJob::class, 1);

    // Not confirmed — Generate tree's own save — it asks as Generate tree does.
    $other = discussionReadyStudioPlan(['created_by_user_id' => $this->admin->id]);
    StudioDiscussionNode::factory()->create(['studio_plan_id' => $other->id, 'persona_user_id' => studioPersonaWithProfile()->id]);
    discussionEditor($other)->dispatch(StudioPlanDiscussionEditor::GENERATE_EVENT, planId: $other->id)->assertSet('confirmingGenerate', true);
});

it('writes no thread, and empties nothing, when no comments are planned', function () {
    studioPersonaWithProfile();
    $plan = discussionReadyStudioPlan(['created_by_user_id' => $this->admin->id]);
    StudioDiscussionNode::factory()->create(['studio_plan_id' => $plan->id, 'persona_user_id' => studioPersonaWithProfile()->id]);

    discussionEditor($plan)->set('totalCount', 0)
        ->dispatch(StudioPlanDiscussionEditor::GENERATE_EVENT, planId: $plan->id, confirmed: true)
        ->assertDispatched('rg-admin-toast', message: 'No comments are planned on the Discussion step, so no thread was written.', tone: 'info');

    expect(StudioDiscussionNode::query()->where('studio_plan_id', $plan->id)->count())->toBe(1)
        ->and(StudioPlanDiscussionGeneration::query()->exists())->toBeFalse();
});

it('writes the whole post from a photo kept on the page: its options, the first title, and the thread taken in', function () {
    [studioPersonaWithProfile(), studioPersonaWithProfile(), studioPersonaWithProfile()];
    $plan = StudioPlan::factory()->create(['created_by_user_id' => $this->admin->id]);
    session()->put(StudioPlanDiscussionEditor::SETTINGS_SESSION.'.'.$plan->id, ['total' => 3, 'mood' => '']);

    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->upload('photo', [UploadedFile::fake()->image('harbour.jpg', 64, 64)])
        ->assertHasNoErrors();
    $analysis = StudioPlanImageAnalysis::query()->sole();
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 1);

    $card = Livewire::test(StudioPlanTextSuggestionsCard::class, ['planId' => $plan->id, 'imageAssetId' => $page->viewData('analysisImageId'), 'afterMedia' => $page->viewData('afterMedia')])
        ->assertSet('awaiting', $analysis->attempt_id);

    // The post's request first, then the thread's.
    $thread = studioThreadResponder();
    Http::fake(['api.openai.com/*' => fn ($request) => isset(studioRequestData($request)['title_slots'])
        ? Http::response(studioImageDescriptionBody())
        : $thread($request)]);
    runStudioImageAnalysisJob($analysis);

    $card->call('check')->assertDispatched(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $analysis->attempt_id, replaces: false);

    $page->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $analysis->attempt_id, replaces: false)
        ->assertDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT, planId: $plan->id, confirmed: true);

    expect($plan->fresh()->title)->toBe(StudioPlanTextGenerationFactory::titles()[0]);

    $discussion = discussionEditor($plan->fresh())
        ->dispatch(StudioPlanDiscussionEditor::GENERATE_EVENT, planId: $plan->id, confirmed: true)
        ->assertSet('awaiting', fn ($id) => $id !== null);
    $generation = StudioPlanDiscussionGeneration::query()->sole();
    runStudioDiscussionJob($generation);
    $discussion->call('check');

    expect(StudioDiscussionNode::query()->where('studio_plan_id', $plan->id)->count())->toBe(3)
        ->and($generation->fresh()->applied_at)->not->toBeNull();
});

it('goes on to nothing for media found on the plan when the page opens', function () {
    $plan = studioPlanWithFinishedAnalysis();

    expect(Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->viewData('afterMedia'))->toBeFalse();
});

it('forgets the media kept here once it is removed', function () {
    $plan = StudioPlan::factory()->create();

    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->upload('photo', [UploadedFile::fake()->image('harbour.jpg', 64, 64)])
        ->assertSet('keptMediaId', fn ($id) => $id !== null)
        ->call('removePhoto')
        ->assertSet('keptMediaId', null);

    expect(StudioPlanImageAnalysis::query()->sole()->status)->toBe(StudioImageAnalysisStatus::Queued);
    $page->assertHasNoErrors();
});
