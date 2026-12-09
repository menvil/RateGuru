<?php

use App\Enums\StudioDiscussionGenerationMode;
use App\Enums\StudioImageAnalysisStatus;
use App\Filament\Resources\StudioPlans\Pages\CreateStudioPlan;
use App\Filament\Resources\StudioPlans\Pages\EditStudioPlan;
use App\Jobs\Studio\AnalyzeStudioPlanImageJob;
use App\Jobs\Studio\GenerateStudioDiscussionJob;
use App\Livewire\Admin\StudioPlanDiscussionEditor;
use App\Livewire\Admin\StudioPlanTextSuggestionsCard;
use App\Models\MediaAsset;
use App\Models\StudioDiscussionNode;
use App\Models\StudioPlan;
use App\Models\StudioPlanDiscussionGeneration;
use App\Models\StudioPlanImageAnalysis;
use App\Models\StudioPlanTextGeneration;
use App\Models\User;
use App\Support\StudioAi\StudioDiscussionContext;
use App\Support\StudioAi\StudioRandom;
use Database\Factories\StudioPlanImageAnalysisFactory;
use Database\Factories\StudioPlanTextGenerationFactory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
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

it('puts the first option in a draft with no title, saves it, and asks for the thread without asking again', function () {
    [$plan, $attempt] = postWrittenPlan();

    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $attempt)
        ->assertHasNoErrors()
        ->assertSet('postTitle', StudioPlanTextGenerationFactory::titles()[0])
        ->assertSet('lockVersion', 2)
        ->assertDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT, threadAskedConfirmed($plan->id));

    expect($plan->fresh())->title->toBe(StudioPlanTextGenerationFactory::titles()[0])->lock_version->toBe(2)
        ->and($page->get('saved')['title'])->toBe(StudioPlanTextGenerationFactory::titles()[0]);
});

it('keeps a title typed or chosen, never writing over it', function () {
    [$plan, $attempt] = postWrittenPlan(['title' => 'Saved title']);

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->set('postTitle', 'Typed, not saved')
        ->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $attempt)
        ->assertSet('postTitle', 'Typed, not saved')
        ->assertDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT, threadAskedConfirmed($plan->id));

    expect($plan->fresh()->title)->toBe('Typed, not saved');
});

it('asks for the thread at once for a post saved as it is, saving nothing', function () {
    [$plan, $attempt] = postWrittenPlan(['title' => 'Saved title']);

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $attempt)
        ->assertNotDispatched('rg-admin-toast')
        ->assertDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT, threadAskedConfirmed($plan->id));

    expect($plan->fresh()->lock_version)->toBe(1);
});

it('replaces no comment unasked: media kept on the page leaves a discussion with comments to the Discussion step', function () {
    [$plan, $attempt] = postWrittenPlan(['title' => 'Saved title']);
    StudioDiscussionNode::factory()->create(['studio_plan_id' => $plan->id]);

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $attempt)
        ->assertNotDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT)
        ->assertDispatched('rg-admin-toast', message: 'The post is written. Its discussion has comments, so no thread was written: write it again on the Discussion step.', tone: 'info');

    // Generate post asked first, and was answered, for this attempt and these comments: the thread replaces them.
    session()->put(StudioPlanTextSuggestionsCard::REPLACES_SESSION.'.'.$plan->id, ['attempt' => $attempt, 'discussion' => StudioPlanDiscussionEditor::discussionFingerprint($plan->id)]);

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $attempt)
        ->assertDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT, threadAskedConfirmed($plan->id));

    expect(session(StudioPlanTextSuggestionsCard::REPLACES_SESSION.'.'.$plan->id))->toBeNull();
});

it('takes no answer about comments for a discussion changed since the question', function () {
    [$plan, $attempt] = postWrittenPlan(['title' => 'Saved title']);
    StudioDiscussionNode::factory()->create(['studio_plan_id' => $plan->id]);
    session()->put(StudioPlanTextSuggestionsCard::REPLACES_SESSION.'.'.$plan->id, ['attempt' => $attempt, 'discussion' => StudioPlanDiscussionEditor::discussionFingerprint($plan->id)]);

    // A comment saved while the post was written: the answer was not about it.
    StudioDiscussionNode::factory()->create(['studio_plan_id' => $plan->id]);

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $attempt)
        ->assertNotDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT)
        ->assertDispatched('rg-admin-toast', message: 'The post is written. Its discussion has comments, so no thread was written: write it again on the Discussion step.', tone: 'info');
});

it('asks again when a comment is saved between Write the thread again\'s question and its answer', function () {
    [$plan] = postWrittenPlan(['title' => 'Saved title']);
    StudioDiscussionNode::factory()->create(['studio_plan_id' => $plan->id]);

    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->call('writeThreadAgain')->assertSet('confirmingThread', true);
    StudioDiscussionNode::factory()->create(['studio_plan_id' => $plan->id]);

    $page->call('confirmThread')
        ->assertNotDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT)
        ->assertDispatched('rg-admin-toast', message: 'The discussion changed meanwhile, so nothing was asked for: look at it again before its comments are replaced.', tone: 'info')
        ->assertSet('confirmingThread', true)
        ->assertSee('2 current comments are replaced');
});

it('asks before replacing a comment saved after the page gave its word, and between its word and the request', function () {
    [studioPersonaWithProfile(), studioPersonaWithProfile(), studioPersonaWithProfile()];
    $plan = discussionReadyStudioPlan(['created_by_user_id' => $this->admin->id]);

    // Given for an empty discussion; a comment saved before the editor asks.
    $token = StudioPlanDiscussionEditor::confirmFor($plan->id);
    StudioDiscussionNode::factory()->create(['studio_plan_id' => $plan->id, 'persona_user_id' => studioPersonaWithProfile()->id]);

    discussionEditor($plan)->set('totalCount', 3)
        ->dispatch(StudioPlanDiscussionEditor::GENERATE_EVENT, planId: $plan->id, confirmed: $token)
        ->assertSet('confirmingGenerate', true);

    expect(StudioPlanDiscussionGeneration::query()->exists())->toBeFalse();
});

it('takes the media and the language saved for it as one move, so the page\'s other editors stay with it', function () {
    [$language] = array_values(array_diff(supportedLocales(), [config('locales.default')]));

    // Chosen on a new publication before its first media made its Draft: saved with that media.
    Livewire::test(CreateStudioPlan::class)
        ->set('postLanguage', $language)
        ->upload('photo', [UploadedFile::fake()->image('harbour.jpg', 64, 64)])
        ->assertDispatched(StudioPlanDiscussionEditor::VERSION_EVENT, fn (string $event, array $params): bool => $params['previous'] === 1 && $params['current'] === 3 && $params['writes'] === 2)
        ->assertNotDispatched(StudioPlanDiscussionEditor::VERSION_EVENT, fn (string $event, array $params): bool => $params['previous'] === 1 && $params['current'] === 2);

    expect(StudioPlan::query()->sole())->language->toBe($language)->lock_version->toBe(3);

    // The page's other editors, drawn at the version the two writes started from.
    $plan = StudioPlan::factory()->create();
    $discussion = discussionEditor($plan);
    $votes = postVotesEditor($plan);
    $plan->forceFill(['lock_version' => 3])->save();

    $discussion->dispatch(StudioPlanDiscussionEditor::VERSION_EVENT, planId: $plan->id, previous: 1, current: 3, source: 'editor', writes: 2)
        ->assertSet('lockVersion', 3)->assertSet('conflict', false);

    $votes->dispatch(StudioPlanDiscussionEditor::VERSION_EVENT, planId: $plan->id, previous: 1, current: 3, source: 'editor', writes: 2)
        ->assertSet('lockVersion', 3)->assertSet('conflict', false);

    // On a plan's editor the language is saved the moment it is chosen, and the media after it: a move each.
    $edited = StudioPlan::factory()->create();

    Livewire::test(EditStudioPlan::class, ['record' => $edited->id])
        ->set('postLanguage', $language)
        ->assertDispatched(StudioPlanDiscussionEditor::VERSION_EVENT, planId: $edited->id, previous: 1, current: 2, source: 'editor')
        ->upload('photo', [UploadedFile::fake()->image('harbour.jpg', 64, 64)])
        ->assertDispatched(StudioPlanDiscussionEditor::VERSION_EVENT, planId: $edited->id, previous: 2, current: 3, source: 'editor', writes: 1);

    // Said as one write, a jump of two is somebody else's; and never more than two.
    expect(StudioPlanDiscussionEditor::isOneMove(1, 3))->toBeFalse()
        ->and(StudioPlanDiscussionEditor::isOneMove(1, 3, 2))->toBeTrue()
        ->and(StudioPlanDiscussionEditor::isOneMove(1, 4, 3))->toBeFalse();
});

it('goes on for its own plan and its post\'s own attempt only', function () {
    [$plan, $attempt] = postWrittenPlan();

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id + 1, attemptId: $attempt)
        ->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: 'not-an-attempt')
        ->assertSet('postTitle', '')
        ->assertNotDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT);

    expect($plan->fresh()->lock_version)->toBe(1);
});

it('saves a new publication\'s draft with the first option in place, and asks for the thread there, leaving the page where it is', function () {
    $page = Livewire::test(CreateStudioPlan::class)->upload('photo', [UploadedFile::fake()->image('harbour.jpg', 64, 64)]);
    $plan = StudioPlan::query()->sole();
    $analysis = StudioPlanImageAnalysis::query()->sole();
    // Its request wrote the analysis and the options.
    $analysis->forceFill(['status' => StudioImageAnalysisStatus::Completed, 'result' => StudioPlanImageAnalysisFactory::description()])->save();
    StudioPlanTextGeneration::factory()->forPlan($plan)->completed()->create(['attempt_id' => $analysis->attempt_id]);

    // Kept on the page: the card about it goes on to the thread.
    expect($page->get('keptMediaId'))->toBe($plan->image_asset_id)
        ->and($page->viewData('afterMedia'))->toBeTrue();

    $page->set('sourceUrl', 'https://example.com/typed-meanwhile')
        ->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $analysis->attempt_id)
        ->assertNoRedirect()
        ->assertHasNoErrors()
        ->assertDispatched('rg-admin-toast', message: 'The title, description, author and date were saved, as the thread is written for them. Anything else not saved yet is still to save.', tone: 'info')
        ->assertDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT, threadAskedConfirmed($plan->id))
        ->assertSet('lockVersion', $plan->fresh()->lock_version)
        ->assertSet('sourceUrl', 'https://example.com/typed-meanwhile');

    // Nothing waits for a page that may never open: nothing is left for one to go on with. The texts the thread
    // is written for are saved, alone: the source typed meanwhile is still to save.
    expect($plan->fresh())->title->toBe(StudioPlanTextGenerationFactory::titles()[0])->source_url->toBeNull()
        ->and(session(CreateStudioPlan::RESUME))->toBeNull()
        ->and($page->get('saved'))->toMatchArray(['title' => StudioPlanTextGenerationFactory::titles()[0], 'sourceUrl' => '']);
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
        ->assertDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT, threadAskedConfirmed($plan->id));

    expect($plan->fresh()->title)->toBe('A new title');
});

it('writes the thread at once, unasked, for a discussion with no comment', function () {
    [$plan] = postWrittenPlan(['title' => 'Saved title']);

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->call('writeThreadAgain')
        ->assertSet('confirmingThread', false)
        ->assertDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT, threadAskedConfirmed($plan->id));
});

it('has the discussion\'s editor ask for the thread Generate post asked for without asking again, and say it is on its way', function () {
    [studioPersonaWithProfile(), studioPersonaWithProfile(), studioPersonaWithProfile()];
    $plan = discussionReadyStudioPlan(['created_by_user_id' => $this->admin->id]);
    StudioDiscussionNode::factory()->create(['studio_plan_id' => $plan->id, 'persona_user_id' => studioPersonaWithProfile()->id]);

    discussionEditor($plan)->set('totalCount', 3)
        ->dispatch(StudioPlanDiscussionEditor::GENERATE_EVENT, planId: $plan->id, confirmed: StudioPlanDiscussionEditor::confirmFor($plan->id))
        ->assertSet('confirmingGenerate', false)
        ->assertSet('awaiting', fn ($id) => $id !== null)
        ->assertDispatched(StudioPlanDiscussionEditor::ASKED_EVENT, planId: $plan->id);

    expect(StudioPlanDiscussionGeneration::query()->sole())->mode->toBe(StudioDiscussionGenerationMode::FullDiscussion);
    Queue::assertPushed(GenerateStudioDiscussionJob::class, 1);

    // Not confirmed — Generate tree's own save — it asks as Generate tree does.
    $other = discussionReadyStudioPlan(['created_by_user_id' => $this->admin->id]);
    StudioDiscussionNode::factory()->create(['studio_plan_id' => $other->id, 'persona_user_id' => studioPersonaWithProfile()->id]);
    discussionEditor($other)->dispatch(StudioPlanDiscussionEditor::GENERATE_EVENT, planId: $other->id)->assertSet('confirmingGenerate', true);

    // Nor does the browser's word skip the question — and a word it makes up never takes the page's own.
    $kept = StudioPlanDiscussionEditor::confirmFor($other->id);
    discussionEditor($other)->dispatch(StudioPlanDiscussionEditor::GENERATE_EVENT, planId: $other->id, confirmed: true)->assertSet('confirmingGenerate', true);
    discussionEditor($other)->dispatch(StudioPlanDiscussionEditor::GENERATE_EVENT, planId: $other->id, confirmed: 'forged')->assertSet('confirmingGenerate', true);

    expect(StudioPlanDiscussionEditor::confirmationFor($other->id))->toBe($kept);

    // The page's own, for a discussion with a comment the word was given with: taken, once.
    discussionEditor($other)->set('totalCount', 3)->dispatch(StudioPlanDiscussionEditor::GENERATE_EVENT, planId: $other->id, confirmed: $kept)->assertSet('confirmingGenerate', false);
    discussionEditor($other)->dispatch(StudioPlanDiscussionEditor::GENERATE_EVENT, planId: $other->id, confirmed: $kept);

    expect(StudioPlanDiscussionEditor::confirmationFor($other->id))->toBeNull()
        ->and(StudioPlanDiscussionGeneration::query()->where('studio_plan_id', $other->id)->count())->toBe(1);

    expect(StudioPlanDiscussionGeneration::query()->count())->toBe(2);
});

it('asks for no thread unasked from a save the browser says is the thread\'s', function () {
    [$plan] = postWrittenPlan(['title' => 'Saved title']);

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->set('postTitle', 'Another title')
        ->dispatch('save-studio-plan', then: 'thread')
        ->assertDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT, fn (string $event, array $params): bool => $params['planId'] === $plan->id && $params['confirmed'] === false);
});

it('writes no thread, and empties nothing, when no comments are planned', function () {
    studioPersonaWithProfile();
    $plan = discussionReadyStudioPlan(['created_by_user_id' => $this->admin->id]);
    StudioDiscussionNode::factory()->create(['studio_plan_id' => $plan->id, 'persona_user_id' => studioPersonaWithProfile()->id]);

    discussionEditor($plan)->set('totalCount', 0)
        ->dispatch(StudioPlanDiscussionEditor::GENERATE_EVENT, planId: $plan->id, confirmed: StudioPlanDiscussionEditor::confirmFor($plan->id))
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

    $card->call('check')->assertDispatched(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $analysis->attempt_id);

    $page->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $analysis->attempt_id)
        ->assertDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT, threadAskedConfirmed($plan->id));

    expect($plan->fresh()->title)->toBe(StudioPlanTextGenerationFactory::titles()[0]);

    $discussion = discussionEditor($plan->fresh())
        ->dispatch(StudioPlanDiscussionEditor::GENERATE_EVENT, planId: $plan->id, confirmed: StudioPlanDiscussionEditor::confirmationFor($plan->id))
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

it('saves the language chosen on the page before the post of media kept is written, the rest as typed', function () {
    $plan = StudioPlan::factory()->create(['title' => 'Saved title']);

    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->set('postTitle', 'Typed, not saved')
        ->set('postLanguage', 'de')
        ->upload('photo', [UploadedFile::fake()->image('harbour.jpg', 64, 64)])
        ->assertHasNoErrors();

    // The language the moment it was chosen, then the photo: two versions, and the post's request after both.
    expect($plan->fresh())->language->toBe('de')->title->toBe('Saved title')->lock_version->toBe(3)
        ->and($page->get('saved'))->toMatchArray(['language' => 'de', 'title' => 'Saved title'])
        ->and($page->get('lockVersion'))->toBe(3)
        ->and($page->get('stale'))->toBeFalse();
    $page->assertSet('postTitle', 'Typed, not saved');
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 1);
});

it('saves the language on a new publication\'s first photo too', function () {
    $page = Livewire::test(CreateStudioPlan::class)
        ->set('postLanguage', 'de')
        ->upload('photo', [UploadedFile::fake()->image('harbour.jpg', 64, 64)])
        ->assertHasNoErrors()
        ->assertNoRedirect();

    expect(StudioPlan::query()->sole()->language)->toBe('de')
        ->and($page->get('saved')['language'])->toBe('de');
});

it('writes no thread for options written in another language than the post\'s now', function () {
    [$plan, $attempt] = postWrittenPlan();

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->set('postLanguage', 'de')
        ->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $attempt)
        ->assertSet('postTitle', '')
        ->assertNotDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT)
        ->assertDispatched('rg-admin-toast', message: 'The post was written in English, and its language is German now, so no thread was written: the post is written again in German.', tone: 'info');

    // The language alone was saved, the moment it was chosen.
    expect($plan->fresh())->lock_version->toBe(2)->language->toBe('de');

    // One whose save was refused — somebody else saved meanwhile — is the administrator's to write in.
    [$refused, $written] = postWrittenPlan();
    $page = Livewire::test(EditStudioPlan::class, ['record' => $refused->id]);
    $refused->forceFill(['lock_version' => 2])->save();

    $page->set('postLanguage', 'de')
        ->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $refused->id, attemptId: $written)
        ->assertNotDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT)
        ->assertDispatched('rg-admin-toast', message: 'The post was written in English, and its language is German now, so no thread was written: Generate post again to write it in German.', tone: 'info');
});

it('replaces a title an earlier Generate post put in with the new first option, never one typed or chosen', function () {
    [$plan, $attempt] = postWrittenPlan();
    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $attempt)
        ->assertSet('postTitle', StudioPlanTextGenerationFactory::titles()[0]);

    // Written again: a new batch of the photo, whose analysis is the plan's.
    $again = (string) Str::uuid();
    StudioPlanImageAnalysis::query()->where('studio_plan_id', $plan->id)->update(['attempt_id' => $again]);
    StudioPlanTextGeneration::factory()->forPlan($plan)->completed(StudioPlanTextGenerationFactory::titles('Again: '))->create(['attempt_id' => $again, 'language' => 'en']);

    // The title it put in, as it put it: the new first option takes its place.
    $page->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $again)
        ->assertSet('postTitle', 'Again: '.StudioPlanTextGenerationFactory::titles()[0]);

    // Typed over, or chosen — even the first option itself: it stays.
    $page->set('postTitle', 'Typed by hand')
        ->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $again)
        ->assertSet('postTitle', 'Typed by hand');

    $page->dispatch('use-studio-suggestion', field: 'title', text: 'Again: '.StudioPlanTextGenerationFactory::titles()[0])
        ->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $again)
        ->assertSet('postTitle', 'Again: '.StudioPlanTextGenerationFactory::titles()[0]);

    expect(session(EditStudioPlan::FILLED_TITLE_SESSION.'.'.$plan->id))->toBeNull();
});

it('writes nothing into the draft for a request of media, or of an analysis, the plan no longer has', function (Closure $since) {
    [$plan, $attempt] = postWrittenPlan();
    $since($plan);

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $attempt)
        ->assertSet('postTitle', '')
        ->assertNotDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT);

    expect($plan->fresh()->lock_version)->toBe(1);
})->with([
    'a new photo' => [fn (StudioPlan $plan) => $plan->forceFill(['image_asset_id' => MediaAsset::factory()->postImage()->create()->id])->save()],
    'the analysis written again, differently' => [fn () => StudioPlanImageAnalysis::query()->update(['result' => json_encode(StudioPlanImageAnalysisFactory::description(['summary' => 'Another reading of it.']))])],
]);

it('writes no thread for a title chosen from options written in another language', function () {
    [$plan, $attempt] = postWrittenPlan(['language' => 'de']);
    $english = StudioPlanTextGenerationFactory::titles('In English: ');
    StudioPlanTextGeneration::factory()->forPlan($plan)->completed($english)->create(['language' => 'en']);
    $plan->forceFill(['title' => $english[3]])->save();

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $attempt)
        ->assertSet('postTitle', $english[3])
        ->assertNotDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT)
        ->assertDispatched('rg-admin-toast', message: 'The post is written. Its title is an option written in another language, so no thread was written: choose a title in German, then Write the thread again.', tone: 'info');
});

it('says nothing of the thread\'s language once it was kept as is for the post\'s', function () {
    // Read from config/locales.php: the language the thread was written in, and the one the post is given since.
    $written = config('locales.default');
    [$kept] = array_values(array_diff(supportedLocales(), [$written]));
    [$plan] = postWrittenPlan(['title' => 'Saved title', 'language' => $kept]);
    StudioDiscussionNode::factory()->count(2)->create(['studio_plan_id' => $plan->id]);
    $tree = StudioPlanDiscussionGeneration::factory()->completed()->create([
        'studio_plan_id' => $plan->id,
        'applied_at' => now(),
        'parameters' => ['language' => $written, 'source_text_fingerprint' => StudioDiscussionContext::textFingerprint('Saved title', null)],
    ]);

    expect(Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->html())->not->toMatch('/x-cloak[^>]*data-testid="studio-thread-stale"/');

    $tree->forceFill(['parameters' => [...$tree->parameters, 'kept_language' => $kept]])->save();

    expect(Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->viewData('thread'))->toMatchArray(['has' => true, 'languages' => [$written, $kept]])
        ->and(Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->html())->toMatch('/x-cloak[^>]*data-testid="studio-thread-stale"/');

    // Back in the language it was written in: nothing to say either, as the Discussion step says nothing.
    $plan->forceFill(['language' => $written])->save();

    expect(Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->html())->toMatch('/x-cloak[^>]*data-testid="studio-thread-stale"/')
        ->and($tree->fresh()->writtenInOtherLanguage($written))->toBeFalse();
});
