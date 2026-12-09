<?php

use App\Actions\Studio\EndOutdatedStudioDiscussionGenerationsAction;
use App\Actions\Studio\UpdateStudioPlanAction;
use App\Data\Studio\StudioPlanData;
use App\Enums\StudioDiscussionGenerationError;
use App\Enums\StudioDiscussionGenerationStatus;
use App\Enums\StudioImageAnalysisStatus;
use App\Filament\Resources\StudioPlans\Pages\CreateStudioPlan;
use App\Filament\Resources\StudioPlans\Pages\EditStudioPlan;
use App\Jobs\Studio\AnalyzeStudioPlanImageJob;
use App\Livewire\Admin\StudioPlanDiscussionEditor;
use App\Livewire\Admin\StudioPlanTextSuggestionsCard;
use App\Models\StudioDiscussionNode;
use App\Models\StudioPlan;
use App\Models\StudioPlanDiscussionGeneration;
use App\Models\StudioPlanImageAnalysis;
use App\Models\StudioPlanTextGeneration;
use App\Models\StudioPlanVote;
use App\Models\User;
use App\Queries\Studio\StudioPlanThreadQuery;
use App\Support\StudioAi\StudioLanguage;
use App\Support\StudioAi\StudioRandom;
use Database\Factories\StudioPlanTextGenerationFactory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * The post's language chosen on the Post step: saved on the plan at once,
 * alone, the page's version in step and a conflict said as every conflict;
 * and the post written again in it once it has stayed chosen — one chain, in
 * the last language chosen, however many were gone through. What was on its
 * way in the language before finishes, but never goes on: a post's request
 * written in it asks for no thread, a thread in it never lands. Only what is
 * written in the post's language is shown; a final title or description the
 * administrator gave, and a thread changed by hand, are never written over.
 */
beforeEach(function () {
    Storage::fake('public');
    Queue::fake();
    Http::preventStrayRequests();
    configureStudioDiscussionGeneration();
    app()->instance(StudioRandom::class, StudioRandom::seeded(9));
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
    // Read from config/locales.php: the project's default, and two others the site is installed with.
    $this->first = config('locales.default');
    [$this->second, $this->third] = array_values(array_diff(supportedLocales(), [$this->first]));
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * The language chosen on the plan's editor, and the post's card told, as the
 * browser carries the editor's word to it.
 */
function chooseLanguage(Testable $page, Testable $card, string $language): void
{
    $page->set('postLanguage', $language);
    $card->dispatch(StudioPlanTextSuggestionsCard::LANGUAGE_EVENT, planId: $card->get('planId'));
}

/**
 * The post written again in a language, as the card asks for it: a new
 * attempt of the same analysis, its options in that language, kept on the
 * server as the post written again (REWRITE_SESSION). The attempt.
 */
function writtenAgainIn(StudioPlan $plan, string $language): string
{
    $attempt = (string) Str::uuid();
    StudioPlanImageAnalysis::query()->where('studio_plan_id', $plan->id)->update(['attempt_id' => $attempt]);
    StudioPlanTextGeneration::factory()->forPlan($plan)->completed(StudioPlanTextGenerationFactory::titles($language.': '))->create(['attempt_id' => $attempt, 'language' => $language]);
    session()->put(StudioPlanTextSuggestionsCard::REWRITE_SESSION.'.'.$plan->id, $attempt);

    return $attempt;
}

/**
 * Two comments taken in as the plan's whole thread, written in this
 * language, as they were taken in: their discussion kept with the tree.
 */
function threadTakenIn(StudioPlan $plan, string $language): StudioPlanDiscussionGeneration
{
    $nodes = StudioDiscussionNode::factory()->count(2)->create(['studio_plan_id' => $plan->id, 'persona_user_id' => studioPersonaWithProfile()->id]);

    return StudioPlanDiscussionGeneration::factory()->completed()->create([
        'studio_plan_id' => $plan->id,
        'applied_at' => now(),
        'parameters' => ['language' => $language, 'taken_in_discussion' => StudioDiscussionNode::fingerprintOf($nodes)],
    ]);
}

it('saves a language chosen at once and alone, the page\'s version in step, what is typed staying unsaved', function () {
    $plan = studioPlanWithStoredPhoto(['title' => 'Saved title']);

    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->set('postTitle', 'Typed, not saved')
        ->set('postLanguage', $this->second)
        ->assertHasNoErrors()
        ->assertSet('lockVersion', 2)
        ->assertSet('stale', false)
        ->assertSet('postTitle', 'Typed, not saved')
        // The page's other editors take the version; the post's card writes the post again in the language once it has settled.
        ->assertDispatched(StudioPlanDiscussionEditor::VERSION_EVENT, planId: $plan->id, previous: 1, current: 2, source: 'editor')
        ->assertDispatched(StudioPlanTextSuggestionsCard::LANGUAGE_EVENT, planId: $plan->id);

    expect($plan->fresh())->language->toBe($this->second)->title->toBe('Saved title')->lock_version->toBe(2)
        ->and($page->get('saved'))->toMatchArray(['language' => $this->second, 'title' => 'Saved title']);

    // The next Save draft is no conflict: it saves what is typed.
    $page->call('save')->assertHasNoErrors()->assertDispatched('rg-admin-toast', message: 'Draft saved', tone: 'success');

    expect($plan->fresh())->title->toBe('Typed, not saved')->lock_version->toBe(3);
});

it('says a language chosen on an editor drawn before somebody else\'s save is not saved, as every conflict', function () {
    $plan = studioPlanWithStoredPhoto();
    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id]);
    app(UpdateStudioPlanAction::class)->handle(User::factory()->admin()->create(), $plan, new StudioPlanData(title: 'Theirs'), 1);

    $page->set('postLanguage', $this->second)
        ->assertSet('stale', true)
        ->assertSet('lockVersion', 1)
        ->assertDispatched('rg-admin-toast', message: 'Someone saved this draft after you opened it, so the language wasn’t saved.', tone: 'error')
        ->assertNotDispatched(StudioPlanTextSuggestionsCard::LANGUAGE_EVENT);

    expect($plan->fresh())->language->toBe($this->first)->title->toBe('Theirs')->lock_version->toBe(2);
});

it('saves the language at once on a new publication too, once its first media made its Draft', function () {
    $page = Livewire::test(CreateStudioPlan::class)->upload('photo', [UploadedFile::fake()->image('harbour.jpg', 64, 64)]);
    $plan = StudioPlan::query()->sole();

    $page->set('postLanguage', $this->second)
        ->assertNoRedirect()
        ->assertSet('lockVersion', $plan->lock_version + 1)
        ->assertDispatched(StudioPlanTextSuggestionsCard::LANGUAGE_EVENT, planId: $plan->id);

    expect($plan->fresh()->language)->toBe($this->second)
        ->and($page->get('saved')['language'])->toBe($this->second);
});

it('leaves comments for a published post as they are: their language waits for Save draft', function () {
    $boost = studioBoostOf(memberPublishedPost('2026-12-01 00:00:00'));

    Livewire::test(EditStudioPlan::class, ['record' => $boost->id])
        ->set('postLanguage', $this->second)
        ->assertSet('lockVersion', 1)
        ->assertNotDispatched(StudioPlanTextSuggestionsCard::LANGUAGE_EVENT);

    expect($boost->fresh())->language->toBe($this->first)->lock_version->toBe(1);
});

it('writes the post again once the language has stayed chosen: one chain, in the last one gone through', function () {
    answerInPlanLanguage();
    $plan = studioPlanWithStoredPhoto();
    runStudioImageAnalysisJob(requestStudioImageAnalysis($this->admin, $plan));
    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id]);
    $card = suggestionsCard($plan)->assertSee($this->first.': '.StudioPlanTextGenerationFactory::titles()[0]);

    // Through the list, a second apart: each saved, each starting the wait again, nothing sent.
    chooseLanguage($page, $card, $this->second);
    $card->assertSee('Writing in '.StudioLanguage::name($this->second).'…')->assertSeeHtml('data-testid="studio-language-settles"');
    $this->travel(1)->seconds();
    $card->call('check');
    chooseLanguage($page, $card, $this->third);
    $this->travel(2)->seconds();
    $card->call('check');

    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 1);
    expect($plan->fresh()->language)->toBe($this->third);

    // Settled: the post's request in the last one, waited for, then its thread.
    $this->travel(1)->seconds();
    $card->call('check')->assertNotDispatched(StudioPlanTextSuggestionsCard::WRITTEN_EVENT);
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 2);
    $again = StudioPlanImageAnalysis::query()->sole();
    $card->assertSet('awaiting', $again->attempt_id)->assertSet('settlesAt', null);

    // Asked again meanwhile, from a poll or the page: never a second.
    $card->call('check');
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 2);

    runStudioImageAnalysisJob($again);
    $card->call('check')->assertDispatched(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $again->attempt_id)
        ->assertSee($this->third.': '.StudioPlanTextGenerationFactory::titles()[0])
        ->assertDontSee($this->first.': '.StudioPlanTextGenerationFactory::titles()[0]);

    expect(StudioPlanTextGeneration::query()->where('attempt_id', $again->attempt_id)->value('language'))->toBe($this->third)
        ->and(StudioPlanTextGeneration::query()->where('language', $this->second)->exists())->toBeFalse()
        ->and(session(StudioPlanTextSuggestionsCard::REWRITE_SESSION.'.'.$plan->id))->toBe($again->attempt_id);
});

it('asks for no thread from a post written in the language the post had, writing it again in the one chosen, then its thread', function () {
    answerInPlanLanguage();
    [studioPersonaWithProfile(), studioPersonaWithProfile(), studioPersonaWithProfile()];
    $plan = studioPlanWithStoredPhoto(['created_by_user_id' => $this->admin->id]);
    $first = requestStudioImageAnalysis($this->admin, $plan);
    $card = suggestionsCard($plan, afterMedia: true)->assertSet('awaiting', $first->attempt_id);
    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id]);

    // Written in the language the post had, and found written only once another was chosen.
    runStudioImageAnalysisJob($first);
    chooseLanguage($page, $card, $this->second);
    $card->call('check')->assertNotDispatched(StudioPlanTextSuggestionsCard::WRITTEN_EVENT);

    $this->travel(3)->seconds();
    $card->call('check')->assertNotDispatched(StudioPlanTextSuggestionsCard::WRITTEN_EVENT);
    $again = StudioPlanImageAnalysis::query()->sole();
    expect($again->attempt_id)->not->toBe($first->attempt_id);
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 2);

    runStudioImageAnalysisJob($again);
    $card->call('check')->assertDispatched(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $again->attempt_id);

    // The first option in the post's language goes in, and the thread is asked for in it.
    $page->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $again->attempt_id)
        ->assertSet('postTitle', $this->second.': '.StudioPlanTextGenerationFactory::titles()[0])
        ->assertDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT, threadAskedConfirmed($plan->id));

    $discussion = discussionEditor($plan->fresh())->set('totalCount', 3)
        ->dispatch(StudioPlanDiscussionEditor::GENERATE_EVENT, planId: $plan->id, confirmed: StudioPlanDiscussionEditor::confirmationFor($plan->id));
    $thread = StudioPlanDiscussionGeneration::query()->sole();
    runStudioDiscussionJob($thread);
    $discussion->call('check');

    expect($thread->fresh())->applied_at->not->toBeNull()->and($thread->parameters['language'])->toBe($this->second);
});

it('never goes on from a post written in a language the post no longer has, a language chosen elsewhere', function () {
    [$plan, $attempt] = postWrittenPlan();
    StudioPlanImageAnalysis::query()->update(['status' => StudioImageAnalysisStatus::Running->value, 'started_at' => now()]);
    $card = suggestionsCard($plan, afterMedia: true)->assertSet('awaiting', $attempt);

    $plan->forceFill(['language' => $this->second])->save();
    StudioPlanImageAnalysis::query()->update(['status' => StudioImageAnalysisStatus::Completed->value]);

    $card->call('check')->assertSet('awaiting', null)->assertNotDispatched(StudioPlanTextSuggestionsCard::WRITTEN_EVENT);
    Queue::assertNothingPushed();
});

it('takes a request still waiting when the language is chosen as written in it, asking for no other', function () {
    answerInPlanLanguage();
    $plan = studioPlanWithStoredPhoto();
    $waiting = requestStudioImageAnalysis($this->admin, $plan);
    $card = suggestionsCard($plan, afterMedia: true);
    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id]);

    chooseLanguage($page, $card, $this->second);
    $this->travel(3)->seconds();
    $card->call('check')->assertSet('awaiting', $waiting->attempt_id);

    // Sent once chosen: it reads the language from the plan, never from when it was asked for.
    runStudioImageAnalysisJob($waiting);
    $card->call('check')->assertDispatched(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $waiting->attempt_id);

    expect(StudioPlanTextGeneration::query()->sole()->language)->toBe($this->second)
        ->and(session(StudioPlanTextSuggestionsCard::REWRITE_SESSION.'.'.$plan->id))->toBe($waiting->attempt_id);
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 1);
});

it('ends a thread on its way in the language before once the language settles, saying no failure, and writes the one in the post\'s', function () {
    [studioPersonaWithProfile(), studioPersonaWithProfile(), studioPersonaWithProfile()];
    [$plan] = postWrittenPlan(['title' => 'A quiet harbour at dawn', 'created_by_user_id' => $this->admin->id]);
    $discussion = discussionEditor($plan)->set('totalCount', 3)->call('generateTree', 0);
    $before = StudioPlanDiscussionGeneration::query()->sole();
    $discussion->assertSet('awaiting', $before->id);

    // Chosen as the page saves it: the language alone, the version the discussion's editor follows.
    $plan->forceFill(['language' => $this->second])->save();
    app(EndOutdatedStudioDiscussionGenerationsAction::class)->handle($this->admin, $plan);

    // The thread asked for in the post's language: the one waited for is settled first, said as no failure.
    $discussion->dispatch(StudioPlanDiscussionEditor::GENERATE_EVENT, planId: $plan->id, confirmed: StudioPlanDiscussionEditor::confirmFor($plan->id))
        ->assertSet('failure', null)
        ->assertDontSee('The tree wasn’t generated');

    $after = StudioPlanDiscussionGeneration::query()->latest('id')->first();

    expect($before->fresh())->status->toBe(StudioDiscussionGenerationStatus::Failed)->error_code->toBe(StudioDiscussionGenerationError::StaleContext)
        ->and($after->id)->not->toBe($before->id)
        ->and($after->parameters['language'])->toBe($this->second);
    $discussion->assertSet('awaiting', $after->id);
});

it('ends threads on their way in the language before as soon as the language chosen settles', function () {
    [studioPersonaWithProfile(), studioPersonaWithProfile(), studioPersonaWithProfile()];
    [$plan] = postWrittenPlan(['title' => 'A quiet harbour at dawn']);
    $before = requestStudioDiscussion($this->admin, $plan, ['commentCount' => 3]);
    $card = suggestionsCard($plan);
    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id]);

    chooseLanguage($page, $card, $this->second);
    expect($before->fresh()->status)->toBe(StudioDiscussionGenerationStatus::Queued);

    $this->travel(3)->seconds();
    $card->call('check');

    expect($before->fresh())->status->toBe(StudioDiscussionGenerationStatus::Failed)->error_code->toBe(StudioDiscussionGenerationError::StaleContext);
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 1);
});

it('shows only what is written in the post\'s language, saying it is writing in the one chosen', function () {
    [$plan] = postWrittenPlan();
    $first = StudioPlanTextGenerationFactory::titles()[0];
    suggestionsCard($plan)->assertSee($first)->assertDontSee('Writing in');

    $plan->forceFill(['language' => $this->second])->save();

    suggestionsCard($plan)
        ->assertDontSee($first)
        ->assertSee('Written in '.StudioLanguage::name($this->first))
        ->dispatch(StudioPlanTextSuggestionsCard::LANGUAGE_EVENT, planId: $plan->id)
        ->assertDontSee($first)
        ->assertSee('Writing in '.StudioLanguage::name($this->second).'…')
        ->assertSee('Writing the post again in '.StudioLanguage::name($this->second).', its language now')
        ->assertSeeHtml('wire:poll.3s="check"')
        // Generate post waits for the chain on its way.
        ->assertSeeHtml('x-bind:disabled="true"');
});

it('asks for nothing when the language is chosen back before it settled: the options of that language are shown as they were', function () {
    [$plan] = postWrittenPlan();
    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id]);
    $card = suggestionsCard($plan);

    chooseLanguage($page, $card, $this->second);
    $this->travel(1)->seconds();
    chooseLanguage($page, $card, $this->first);
    $this->travel(3)->seconds();

    $card->call('check')
        ->assertNotDispatched(StudioPlanTextSuggestionsCard::WRITTEN_EVENT)
        ->assertSet('awaiting', null)
        ->assertSee(StudioPlanTextGenerationFactory::titles()[0]);

    Queue::assertNothingPushed();
});

it('puts the new first option in place of an empty title or one Generate post put in', function () {
    [$plan, $attempt] = postWrittenPlan();
    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $attempt)
        ->assertSet('postTitle', StudioPlanTextGenerationFactory::titles()[0]);

    // Put in by Generate post: not the administrator's, so not said to be in the language before.
    $page->set('postLanguage', $this->second)->assertSet('ownTexts', [])->assertDontSeeHtml('data-testid="studio-own-title"');

    $again = writtenAgainIn($plan, $this->second);
    $page->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $again)
        ->assertSet('postTitle', $this->second.': '.StudioPlanTextGenerationFactory::titles()[0])
        ->assertDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT, threadAskedConfirmed($plan->id));
});

it('keeps a title typed or chosen in the language before, saying so under it, and writes no thread for it', function () {
    [$plan] = postWrittenPlan(['title' => 'Typed in the first language']);
    $before = StudioLanguage::name($this->first);
    $now = StudioLanguage::name($this->second);

    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->set('postLanguage', $this->second)
        ->assertSet('ownTexts', ['title' => ['text' => 'Typed in the first language', 'language' => $this->first]])
        ->assertSeeHtml('data-testid="studio-own-title"')
        ->assertSee("Your title was given in {$before}, and the post is in {$now} now.");

    $again = writtenAgainIn($plan, $this->second);
    $page->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $again)
        ->assertSet('postTitle', 'Typed in the first language')
        ->assertNotDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT)
        ->assertDispatched('rg-admin-toast', message: "The post is written in {$now}. Its title is still the one you gave in {$before}, so no thread was written: choose or type a title in {$now} first.", tone: 'info');

    // Through another language it stays the first one's; back in that one, nothing is said.
    $page->set('postLanguage', $this->third)->assertSet('ownTexts.title.language', $this->first)
        ->set('postLanguage', $this->first)->assertSet('ownTexts', []);
});

it('keeps a description chosen in the language before, saying so, while the thread is written for the new title', function () {
    [$plan] = postWrittenPlan();
    $description = StudioPlanTextGenerationFactory::descriptions()[0];

    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->dispatch('use-studio-suggestion', field: 'description', text: $description)
        ->set('postLanguage', $this->second)
        ->assertSet('ownTexts', ['description' => ['text' => $description, 'language' => $this->first]])
        ->assertSeeHtml('data-testid="studio-own-description"');

    $again = writtenAgainIn($plan, $this->second);
    $page->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $again)
        ->assertSet('postDescription', $description)
        ->assertSet('postTitle', $this->second.': '.StudioPlanTextGenerationFactory::titles()[0])
        ->assertDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT, threadAskedConfirmed($plan->id));
});

it('says an option saved as the title in a language the post no longer has when the draft is opened again', function () {
    [$plan] = postWrittenPlan(['language' => $this->second]);
    $english = StudioPlanTextGenerationFactory::titles('Before: ');
    StudioPlanTextGeneration::factory()->forPlan($plan)->completed($english)->create(['language' => $this->first]);
    $plan->forceFill(['title' => $english[2]])->save();

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->assertSet('ownTexts', ['title' => ['text' => $english[2], 'language' => $this->first]])
        ->assertSeeHtml('data-testid="studio-own-title"');
});

it('replaces unasked a thread nobody changed since it was taken in, with the post written again in the language chosen', function () {
    [$plan] = postWrittenPlan();
    threadTakenIn($plan, $this->first);

    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->set('postLanguage', $this->second);
    $again = writtenAgainIn($plan, $this->second);

    $page->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $again)
        ->assertNotDispatched('rg-admin-toast', fn (string $event, array $params): bool => str_contains($params['message'], 'discussion'))
        ->assertDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT, threadAskedConfirmed($plan->id));

    // Only for the post written again: any other request with comments replaces nothing unasked.
    [$other] = postWrittenPlan();
    threadTakenIn($other, $this->first);
    $other->forceFill(['language' => $this->second])->save();
    $attempt = writtenAgainIn($other, $this->second);
    session()->forget(StudioPlanTextSuggestionsCard::REWRITE_SESSION.'.'.$other->id);

    Livewire::test(EditStudioPlan::class, ['record' => $other->id])
        ->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $other->id, attemptId: $attempt)
        ->assertNotDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT)
        ->assertDispatched('rg-admin-toast', message: 'The post is written. Its discussion has comments, so no thread was written: write it again on the Discussion step.', tone: 'info');
});

it('never replaces a thread changed since it was taken in, offering to write it in the post\'s language, which asks first', function (Closure $change) {
    [$plan] = postWrittenPlan();
    $tree = threadTakenIn($plan, $this->first);
    $change($plan, $tree);
    $now = StudioLanguage::name($this->second);

    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->set('postLanguage', $this->second);
    $again = writtenAgainIn($plan, $this->second);

    $page->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $again)
        ->assertNotDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT)
        ->assertDispatched('rg-admin-toast', message: "The post is written in {$now}. Its discussion was changed since its thread was written, so it wasn’t replaced: Write the thread in {$now} replaces it once you confirm.", tone: 'info')
        // The title nobody gave still takes the new first option, unsaved.
        ->assertSet('postTitle', $this->second.': '.StudioPlanTextGenerationFactory::titles()[0])
        ->assertSeeHtml('data-testid="studio-write-thread"')
        ->assertSee("Write the thread in {$now}")
        ->assertSeeHtml('x-bind:disabled="Boolean($store.rgStudioPost?.busy)"')
        ->call('writeThreadAgain')
        ->assertSet('confirmingThread', true)
        ->assertNotDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT);
})->with([
    'a comment edited by hand' => [fn (StudioPlan $plan) => StudioDiscussionNode::query()->where('studio_plan_id', $plan->id)->limit(1)->update(['body' => 'Changed by hand.'])],
    'a comment added' => [fn (StudioPlan $plan) => StudioDiscussionNode::factory()->create(['studio_plan_id' => $plan->id, 'persona_user_id' => studioPersonaWithProfile()->id])],
    'votes made on its comments' => [fn (StudioPlan $plan) => StudioPlanVote::factory()->onComment(StudioDiscussionNode::query()->where('studio_plan_id', $plan->id)->firstOrFail())->create(['persona_user_id' => studioPersonaWithProfile()->id])],
    'taken in before its discussion was kept with it' => [fn (StudioPlan $plan, StudioPlanDiscussionGeneration $tree) => $tree->forceFill(['parameters' => ['language' => config('locales.default')]])->save()],
]);

it('keeps the discussion as it was taken in, so a change by hand since is known', function () {
    Http::fake(['api.openai.com/*' => studioThreadResponder()]);
    [studioPersonaWithProfile(), studioPersonaWithProfile(), studioPersonaWithProfile()];
    $plan = discussionReadyStudioPlan(['created_by_user_id' => $this->admin->id]);
    $generation = requestStudioDiscussion($this->admin, $plan, ['commentCount' => 3]);
    runStudioDiscussionJob($generation);
    applyStudioDiscussion($this->admin, $plan, $generation->fresh());

    expect($generation->fresh()->parameters['taken_in_discussion'])->toBe(StudioPlanDiscussionEditor::discussionFingerprint($plan->id))
        ->and(app(StudioPlanThreadQuery::class)->untouched($plan))->toBeTrue();

    rewordStudioComment($this->admin, $plan, (int) StudioDiscussionNode::query()->where('studio_plan_id', $plan->id)->value('id'), 'Changed by hand.');

    expect(app(StudioPlanThreadQuery::class)->untouched($plan))->toBeFalse();
});

it('waits with Write the thread again while the post\'s request is on its way: the thread is written from what it writes', function () {
    [$plan] = postWrittenPlan(['title' => 'Saved title']);
    StudioDiscussionNode::factory()->count(2)->create(['studio_plan_id' => $plan->id]);
    StudioPlanImageAnalysis::query()->update(['status' => StudioImageAnalysisStatus::Queued->value, 'requested_at' => now()]);

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->call('writeThreadAgain')
        ->assertSet('confirmingThread', false)
        ->assertNotDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT)
        ->assertDispatched('rg-admin-toast', message: 'The post is being written from its media. Its thread is written once it is.', tone: 'info');
});
