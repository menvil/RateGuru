<?php

use App\Actions\Studio\ApplyStudioDiscussionGenerationAction;
use App\Actions\Studio\EndOutdatedStudioThreadsAction;
use App\Actions\Studio\KeepStudioDiscussionAction;
use App\Actions\Studio\UpdateStudioPlanAction;
use App\Data\Studio\StudioPlanData;
use App\Enums\MediaStatus;
use App\Enums\MediaType;
use App\Enums\StudioDiscussionGenerationError;
use App\Enums\StudioDiscussionGenerationStatus;
use App\Enums\StudioImageAnalysisError;
use App\Enums\StudioImageAnalysisStatus;
use App\Enums\StudioPlanPublicationMode;
use App\Exceptions\Studio\CannotApplyStudioDiscussionGenerationException;
use App\Filament\Resources\StudioPlans\Pages\CreateStudioPlan;
use App\Filament\Resources\StudioPlans\Pages\EditStudioPlan;
use App\Filament\Support\AdminTimeZone;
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
use App\Models\StudioPlanVote;
use App\Models\User;
use App\Queries\Studio\StudioPlanThreadQuery;
use App\Support\StudioAi\StudioLanguage;
use App\Support\StudioAi\StudioRandom;
use Carbon\CarbonImmutable;
use Database\Factories\StudioPlanTextGenerationFactory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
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
    $card->dispatch(StudioPlanTextSuggestionsCard::LANGUAGE_EVENT, planId: $card->get('planId'), language: $language);
}

/**
 * The post written again in a language, as the card asks for it: a new
 * attempt of the same analysis, its options in that language, kept on the
 * server as the post written again (rewriteKey()) for the page the
 * language was chosen on. The attempt.
 */
function writtenAgainIn(StudioPlan $plan, string $language, Testable $page): string
{
    $attempt = (string) Str::uuid();
    StudioPlanImageAnalysis::query()->where('studio_plan_id', $plan->id)->update(['attempt_id' => $attempt]);
    StudioPlanTextGeneration::factory()->forPlan($plan)->completed(StudioPlanTextGenerationFactory::titles($language.': '))->create(['attempt_id' => $attempt, 'language' => $language]);
    Cache::put(StudioPlanTextSuggestionsCard::rewriteKey($plan->id, $page->get('pageKey'), $attempt), $language);

    return $attempt;
}

/** The language the server keeps that this page asked for that attempt in, to write the post again; none otherwise. */
function rewriteWord(StudioPlan $plan, Testable $page, string $attempt): ?string
{
    return Cache::get(StudioPlanTextSuggestionsCard::rewriteKey($plan->id, $page->get('pageKey'), $attempt));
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
    $card = suggestionsCard($plan, on: $page)->assertSee($this->first.': '.StudioPlanTextGenerationFactory::titles()[0]);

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
        ->and(rewriteWord($plan, $page, $again->attempt_id))->toBe($this->third);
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
    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id]);
    $card = suggestionsCard($plan, afterMedia: true, on: $page);

    chooseLanguage($page, $card, $this->second);
    $this->travel(3)->seconds();
    $card->call('check')->assertSet('awaiting', $waiting->attempt_id);

    // Sent once chosen: it reads the language from the plan, never from when it was asked for.
    runStudioImageAnalysisJob($waiting);
    $card->call('check')->assertDispatched(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $waiting->attempt_id);

    // It goes on as the request it is — media kept here, replacing no comment unasked: the word to replace an
    // unchanged discussion is only for a request the post written again asked for itself.
    expect(StudioPlanTextGeneration::query()->sole()->language)->toBe($this->second)
        ->and(rewriteWord($plan, $page, $waiting->attempt_id))->toBeNull();
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 1);
});

it('settles a thread ended in the language before as no failure when it is read again, and says one ended otherwise', function () {
    [studioPersonaWithProfile(), studioPersonaWithProfile(), studioPersonaWithProfile()];
    [$plan] = postWrittenPlan(['title' => 'A quiet harbour at dawn', 'created_by_user_id' => $this->admin->id]);
    $discussion = discussionEditor($plan)->set('totalCount', 3)->call('generateTree', 0);
    $before = StudioPlanDiscussionGeneration::query()->sole();
    $discussion->assertSet('awaiting', $before->id)->assertSet('failure', null);

    // Ended as the language chosen settles: read again, it is settled — said as no failure.
    $plan->forceFill(['language' => $this->second])->save();
    app(EndOutdatedStudioThreadsAction::class)->handle($this->admin, $plan);

    $discussion->call('check')
        ->assertSet('awaiting', null)
        ->assertSet('failure', null)
        ->assertDontSee('The tree wasn’t generated');

    expect($before->fresh())->status->toBe(StudioDiscussionGenerationStatus::Failed)->error_code->toBe(StudioDiscussionGenerationError::StaleContext);

    // In the post's language, out of date for another reason: said as ever.
    $other = discussionEditor($plan)->set('totalCount', 3)->call('generateTree', 0);
    StudioPlanDiscussionGeneration::query()->latest('id')->firstOrFail()->forceFill([
        'status' => StudioDiscussionGenerationStatus::Failed,
        'error_code' => StudioDiscussionGenerationError::StaleContext,
        'finished_at' => now(),
    ])->save();

    $other->call('check')->assertSet('failure', StudioDiscussionGenerationError::StaleContext->message())->assertSee('The tree wasn’t generated');
});

it('asks for the thread in the post\'s language at once, the one in the language before settled first though it was never read again', function () {
    [studioPersonaWithProfile(), studioPersonaWithProfile(), studioPersonaWithProfile()];
    [$plan] = postWrittenPlan(['title' => 'A quiet harbour at dawn', 'created_by_user_id' => $this->admin->id]);
    $discussion = discussionEditor($plan)->set('totalCount', 3)->call('generateTree', 0);
    $before = StudioPlanDiscussionGeneration::query()->sole();

    $plan->forceFill(['language' => $this->second])->save();
    app(EndOutdatedStudioThreadsAction::class)->handle($this->admin, $plan);

    // Still waited for here, no poll since: Generate post's thread is not refused as one already on its way.
    $discussion->assertSet('awaiting', $before->id)
        ->dispatch(StudioPlanDiscussionEditor::GENERATE_EVENT, planId: $plan->id, confirmed: StudioPlanDiscussionEditor::confirmFor($plan->id))
        ->assertNotDispatched('rg-admin-toast', message: 'A generation is already on its way. Wait for it before asking for another.', tone: 'error');

    $after = StudioPlanDiscussionGeneration::query()->latest('id')->first();

    expect($after->id)->not->toBe($before->id)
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

    // A page drawn again before a language chosen settled — or a language saved elsewhere: nothing is written by
    // itself, and the lists say what language the options were written in, with Write in the post's language.
    suggestionsCard($plan)
        ->assertDontSee($first)
        ->assertSee('Written in '.StudioLanguage::name($this->first))
        ->assertSee('Write in '.StudioLanguage::name($this->second))
        ->assertDontSeeHtml('wire:poll')
        ->dispatch(StudioPlanTextSuggestionsCard::LANGUAGE_EVENT, planId: $plan->id, language: $this->second)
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

    $again = writtenAgainIn($plan, $this->second, $page);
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

    $again = writtenAgainIn($plan, $this->second, $page);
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

    $again = writtenAgainIn($plan, $this->second, $page);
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
    $again = writtenAgainIn($plan, $this->second, $page);

    $page->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $again)
        ->assertNotDispatched('rg-admin-toast', fn (string $event, array $params): bool => str_contains($params['message'], 'discussion'))
        ->assertDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT, threadAskedConfirmed($plan->id));

    // Only for the post written again: any other request with comments replaces nothing unasked.
    [$other] = postWrittenPlan();
    threadTakenIn($other, $this->first);
    $other->forceFill(['language' => $this->second])->save();
    $otherPage = Livewire::test(EditStudioPlan::class, ['record' => $other->id]);
    $attempt = writtenAgainIn($other, $this->second, $otherPage);
    Cache::forget(StudioPlanTextSuggestionsCard::rewriteKey($other->id, $otherPage->get('pageKey'), $attempt));

    $otherPage->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $other->id, attemptId: $attempt)
        ->assertNotDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT)
        ->assertDispatched('rg-admin-toast', message: 'The post is written. Its discussion has comments, so no thread was written: write it again on the Discussion step.', tone: 'info');
});

it('leaves the post written again\'s word to the page the language was chosen on: another tab of the plan never takes it', function () {
    [$plan] = postWrittenPlan();
    threadTakenIn($plan, $this->first);
    $chosenOn = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->set('postLanguage', $this->second);
    $again = writtenAgainIn($plan, $this->second, $chosenOn);

    // Another tab of the same plan, told of the same attempt: no word of its own, nothing replaced unasked.
    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $again)
        ->assertNotDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT);

    expect(rewriteWord($plan, $chosenOn, $again))->toBe($this->second);

    // The page it was chosen on takes it, for that attempt alone.
    expect(StudioPlanTextSuggestionsCard::rewritingFor($plan->id, 'another-attempt', $chosenOn->get('pageKey')))->toBeFalse();

    $chosenOn->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $again)
        ->assertDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT, threadAskedConfirmed($plan->id));

    expect(rewriteWord($plan, $chosenOn, $again))->toBeNull();
});

it('never replaces a thread changed since it was taken in, offering to write it in the post\'s language, which asks first', function (Closure $change) {
    [$plan] = postWrittenPlan();
    $tree = threadTakenIn($plan, $this->first);
    $change($plan, $tree);
    $now = StudioLanguage::name($this->second);

    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->set('postLanguage', $this->second);
    $again = writtenAgainIn($plan, $this->second, $page);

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

it('never takes its own language save for somebody else\'s, when a request sent from the page as it was takes the place of the one that saved it', function () {
    $plan = studioPlanWithStoredPhoto();
    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id]);
    $before = $page->snapshot;

    // The first request saves the language; the browser drops what it answered, for a later request that
    // takes its place — sent from the page as it was, at the version before, with the language chosen next.
    $page->set('postLanguage', $this->second);
    expect($plan->fresh()->lock_version)->toBe(2);
    $page->snapshot = $before;

    $page->set('postLanguage', $this->third)
        ->assertSet('stale', false)
        ->assertSet('lockVersion', 3)
        ->assertNotDispatched('rg-admin-toast', fn (string $event, array $params): bool => str_contains($params['message'], 'Someone saved'))
        // The page's other editors are told the whole move, from the version they still hold; the card again.
        ->assertDispatched(StudioPlanDiscussionEditor::VERSION_EVENT, planId: $plan->id, previous: 1, current: 2, source: 'editor')
        ->assertDispatched(StudioPlanDiscussionEditor::VERSION_EVENT, planId: $plan->id, previous: 2, current: 3, source: 'editor')
        ->assertDispatched(StudioPlanTextSuggestionsCard::LANGUAGE_EVENT, planId: $plan->id);

    expect($plan->fresh())->language->toBe($this->third)->lock_version->toBe(3);

    // Save draft after it is no conflict.
    $page->set('postTitle', 'Typed after')->call('save')->assertHasNoErrors()->assertDispatched('rg-admin-toast', message: 'Draft saved', tone: 'success');
    expect($plan->fresh())->title->toBe('Typed after')->language->toBe($this->third);
});

it('takes the language the combobox\'s call carries, even when an answer meanwhile took the field back in the browser', function () {
    $plan = studioPlanWithStoredPhoto();
    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id]);

    // As the combobox sends it: the field and the call together, taken once.
    $page->update([['method' => 'chooseLanguage', 'params' => [$this->second], 'path' => '']], ['postLanguage' => $this->second])
        ->assertSet('postLanguage', $this->second)
        ->assertSet('lockVersion', 2)
        ->assertDispatched(StudioPlanTextSuggestionsCard::LANGUAGE_EVENT, planId: $plan->id);

    // An answer to an earlier request put the field back in the browser: the call alone carries the choice.
    $page->call('chooseLanguage', $this->third)
        ->assertSet('postLanguage', $this->third)
        ->assertSet('lockVersion', 3)
        ->assertSet('stale', false);

    // The language it has already, or none at all: nothing.
    $page->call('chooseLanguage', $this->third)->call('chooseLanguage', null)->assertSet('lockVersion', 3);

    expect($plan->fresh())->language->toBe($this->third)->lock_version->toBe(3);
});

it('goes on from every one of its own language saves whose answers were dropped, however many in a row, the page\'s other editors with it', function () {
    [studioPersonaWithProfile(), studioPersonaWithProfile(), studioPersonaWithProfile()];
    $plan = discussionReadyStudioPlan(['created_by_user_id' => $this->admin->id]);
    $editors = [discussionEditor($plan), postVotesEditor($plan), discussionVotesEditor($plan)];
    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id]);
    $before = $page->snapshot;
    $fourth = collect(supportedLocales())->first(fn (string $code): bool => ! in_array($code, [$this->first, $this->second, $this->third], true));

    // Two saves in a row, each answer dropped for a request sent from the page as it was.
    $page->set('postLanguage', $this->second);
    $page->snapshot = $before;
    $page->set('postLanguage', $this->third);
    $page->snapshot = $before;

    $page->set('postLanguage', $fourth)
        ->assertSet('stale', false)
        ->assertSet('lockVersion', 4)
        ->assertNotDispatched('rg-admin-toast', fn (string $event, array $params): bool => str_contains($params['message'], 'Someone saved'));

    expect($plan->fresh())->language->toBe($fourth)->lock_version->toBe(4);

    // Each of the three saves said as a move of its own, from the version the other editors still hold: they follow.
    $moves = array_values(array_filter($page->effects['dispatches'] ?? [], fn (array $dispatch): bool => $dispatch['name'] === StudioPlanDiscussionEditor::VERSION_EVENT));
    expect(array_map(fn (array $move): array => [$move['params']['previous'], $move['params']['current']], $moves))->toBe([[1, 2], [2, 3], [3, 4]]);

    foreach ($editors as $editor) {
        foreach ($moves as $move) {
            $editor->dispatch(StudioPlanDiscussionEditor::VERSION_EVENT, ...$move['params']);
        }

        $editor->assertSet('lockVersion', 4)->assertSet('conflict', false);
    }
});

it('says another\'s save of the very language the page sends again as a conflict, as any other save of theirs', function () {
    $plan = studioPlanWithStoredPhoto();
    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id]);
    app(UpdateStudioPlanAction::class)->handle(User::factory()->admin()->create(), $plan->fresh(), new StudioPlanData(language: $this->second), 1);

    $page->call('chooseLanguage', $this->second)
        ->assertSet('stale', true)
        ->assertSet('lockVersion', 1)
        ->assertDispatched('rg-admin-toast', message: 'Someone saved this draft after you opened it, so the language wasn’t saved.', tone: 'error')
        ->assertNotDispatched(StudioPlanTextSuggestionsCard::LANGUAGE_EVENT);

    expect($plan->fresh()->lock_version)->toBe(2);
});

it('saves the author, the date and the language the page holds with the texts before the thread, so the post\'s own author never comments', function () {
    $saved = studioPersonaWithProfile(['languages' => [$this->first]]);
    [$plan] = postWrittenPlan(['author_user_id' => $saved->id, 'created_by_user_id' => $this->admin->id]);
    // Those who write the language chosen: one is drawn as the author, the others write the comments.
    collect(range(1, 5))->each(fn () => studioPersonaWithProfile(['languages' => [$this->second]]));
    // The date typed is the editor's wall clock, in the zone the browser said.
    AdminTimeZone::remember('Asia/Tokyo');

    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->set('publicationMode', 'at_date')
        ->set('publishAt', '2031-12-24T18:30')
        ->set('postLanguage', $this->second);
    $author = (int) $page->get('authorUserId');
    expect($author)->not->toBe($saved->id)
        ->and($plan->fresh()->author_user_id)->toBe($saved->id);

    $again = writtenAgainIn($plan, $this->second, $page);
    $page->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $again)
        ->assertDispatched('rg-admin-toast', message: 'The title, description, author and date were saved, as the thread is written for them. Anything else not saved yet is still to save.', tone: 'info')
        ->assertDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT, threadAskedConfirmed($plan->id));

    expect($plan->fresh())->author_user_id->toBe($author)
        ->publication_mode->toBe(StudioPlanPublicationMode::AtDate)
        ->language->toBe($this->second)
        ->and($plan->fresh()->publish_at->utc()->toIso8601String())->toBe('2031-12-24T09:30:00+00:00');

    discussionEditor($plan->fresh())->set('totalCount', 3)
        ->dispatch(StudioPlanDiscussionEditor::GENERATE_EVENT, planId: $plan->id, confirmed: StudioPlanDiscussionEditor::confirmationFor($plan->id));

    expect(StudioPlanDiscussionGeneration::query()->sole()->persona_user_ids)->not->toContain($author)->not->toBeEmpty();
});

it('holds the final fields only while a post is written, never while a video is still processed', function () {
    $plan = StudioPlan::factory()->withImage()->create();
    MediaAsset::query()->whereKey($plan->image_asset_id)->update(['media_type' => MediaType::Video->value, 'status' => MediaStatus::Processing->value]);

    // Kept on the page: the card waits for its poster's request, which nothing has asked for yet.
    suggestionsCard($plan, afterMedia: true)
        ->assertSet('awaiting', '')
        ->assertSeeHtml('.writing = false')
        ->assertDontSeeHtml('rg-admin-studio__suggestion-waiting')
        ->assertSeeHtml('wire:poll.3s="check"');

    // Its request on its way: held.
    MediaAsset::query()->whereKey($plan->image_asset_id)->update(['status' => MediaStatus::Ready->value]);
    StudioPlanImageAnalysis::factory()->forPlan($plan)->running()->create();

    suggestionsCard($plan->fresh(), afterMedia: true)->assertSeeHtml('.writing = true');
});

it('takes its own language save again when a live search sent from the page as it was sends the language once more', function () {
    $plan = studioPlanWithStoredPhoto();
    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id]);
    $before = $page->snapshot;

    $page->set('postLanguage', $this->second);
    $page->snapshot = $before;

    // The author search typed right after: the same language sent again, from the version before.
    $page->update([], ['postLanguage' => $this->second, 'authorSearch' => 'an'])
        ->assertSet('stale', false)
        ->assertSet('lockVersion', 2)
        ->assertDispatched(StudioPlanDiscussionEditor::VERSION_EVENT, planId: $plan->id, previous: 1, current: 2, source: 'editor')
        ->assertDispatched(StudioPlanTextSuggestionsCard::LANGUAGE_EVENT, planId: $plan->id);

    expect($plan->fresh())->language->toBe($this->second)->lock_version->toBe(2);
});

it('still says another tab\'s save as a conflict, and never moves forward over it', function () {
    $plan = studioPlanWithStoredPhoto();
    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id]);

    // Another tab of the same administrator saves the language.
    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->set('postLanguage', $this->second);

    // Choosing another one here is refused, said as every conflict is.
    $page->set('postLanguage', $this->third)
        ->assertSet('stale', true)
        ->assertDispatched('rg-admin-toast', message: 'Someone saved this draft after you opened it, so the language wasn’t saved.', tone: 'error');

    expect($plan->fresh())->language->toBe($this->second)->lock_version->toBe(2);

    // Choosing the very language another tab saved writes nothing, and takes nothing of its version.
    $other = Livewire::test(EditStudioPlan::class, ['record' => $plan->id]);
    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->set('postLanguage', $this->third);

    $other->set('postLanguage', $this->third)->assertSet('lockVersion', 2)->assertNotDispatched(StudioPlanTextSuggestionsCard::LANGUAGE_EVENT);
    expect($plan->fresh()->lock_version)->toBe(3);
});

it('respects Keep as is pressed while the post is written again: the discussion stays', function () {
    [$plan] = postWrittenPlan();
    threadTakenIn($plan, $this->first);
    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->set('postLanguage', $this->second);

    // Pressed on the Discussion step meanwhile.
    app(KeepStudioDiscussionAction::class)->handle($this->admin, $plan->fresh(), $plan->fresh()->lock_version);
    $again = writtenAgainIn($plan, $this->second, $page);

    $page->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $again)
        ->assertNotDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT)
        ->assertDispatched('rg-admin-toast', message: 'The post is written in '.StudioLanguage::name($this->second).'. Its discussion stays as it is.', tone: 'info');
});

it('writes no thread again when the one taken in is in the post\'s language already', function () {
    [$plan] = postWrittenPlan(['language' => $this->second]);
    threadTakenIn($plan, $this->second);
    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id]);
    $again = writtenAgainIn($plan, $this->second, $page);

    $page->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $again)
        ->assertNotDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT)
        ->assertDispatched('rg-admin-toast', message: 'The post is written in '.StudioLanguage::name($this->second).'. Its discussion stays as it is.', tone: 'info');
});

it('takes no request of the options alone for the post written again when the language came back before it settled, and asks for no thread', function () {
    answerInPlanLanguage();
    $plan = studioPlanWithStoredPhoto();
    runStudioImageAnalysisJob(requestStudioImageAnalysis($this->admin, $plan));
    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id]);
    $card = suggestionsCard($plan, on: $page);

    // Write again: the options alone, on its way.
    $card->call('generate')->assertSet('awaiting', null);
    $writeAgain = StudioPlanImageAnalysis::query()->sole();
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 2);

    chooseLanguage($page, $card, $this->second);
    $this->travel(1)->seconds();
    chooseLanguage($page, $card, $this->first);
    $this->travel(3)->seconds();

    // Waited out, never taken for the post written again.
    $card->call('check')->assertSet('awaiting', null)->assertSet('rewriteLanguage', $this->first);
    runStudioImageAnalysisJob($writeAgain);
    $card->call('check')->assertNotDispatched(StudioPlanTextSuggestionsCard::WRITTEN_EVENT)->assertSet('rewriteLanguage', null);

    expect(rewriteWord($plan, $page, $writeAgain->attempt_id))->toBeNull()
        ->and($plan->fresh()->language)->toBe($this->first);
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 2);
    Queue::assertNotPushed(GenerateStudioDiscussionJob::class);
});

it('takes in the thread written to replace an unchanged discussion only while it stays so: votes made or Keep as is meanwhile keep it', function (Closure $meanwhile) {
    Http::fake(['api.openai.com/*' => studioThreadResponder()]);
    [studioPersonaWithProfile(), studioPersonaWithProfile(), studioPersonaWithProfile()];
    $plan = discussionReadyStudioPlan(['created_by_user_id' => $this->admin->id]);
    $first = requestStudioDiscussion($this->admin, $plan, ['commentCount' => 3]);
    runStudioDiscussionJob($first);
    applyStudioDiscussion($this->admin, $plan, $first->fresh());
    $plan->forceFill(['language' => $this->second])->save();

    // Asked by the post written again, for a discussion nobody changed: on that word alone.
    $discussion = discussionEditor($plan->fresh())->set('totalCount', 3)
        ->dispatch(StudioPlanDiscussionEditor::GENERATE_EVENT, planId: $plan->id, confirmed: StudioPlanDiscussionEditor::confirmFor($plan->id, whileUntouched: true));
    $again = StudioPlanDiscussionGeneration::query()->latest('id')->firstOrFail();
    expect($again->parameters['while_untouched'])->toBeTrue();
    runStudioDiscussionJob($again);
    $kept = StudioDiscussionNode::query()->where('studio_plan_id', $plan->id)->orderBy('id')->pluck('body')->all();

    $meanwhile($this, $plan->fresh());
    // Read again when the thread is ready: it is not taken in, and the step says why.
    $discussion->call('check')
        ->assertSet('awaiting', null)
        ->assertSet('failure', StudioDiscussionGenerationError::ChangedByHand->message());

    expect($again->fresh()->applied_at)->toBeNull()
        ->and(StudioDiscussionNode::query()->where('studio_plan_id', $plan->id)->orderBy('id')->pluck('body')->all())->toBe($kept)
        ->and(app(StudioPlanThreadQuery::class)->progress($plan->fresh(), CarbonImmutable::now())['phase'])->toBe('kept');

    suggestionsCard($plan->fresh())->assertSeeHtml('data-testid="studio-thread-kept"');
})->with([
    'votes made on its comments' => [fn ($test, StudioPlan $plan) => StudioPlanVote::factory()->onComment(StudioDiscussionNode::query()->where('studio_plan_id', $plan->id)->firstOrFail())->create(['persona_user_id' => studioPersonaWithProfile()->id])],
    'kept as is' => [fn ($test, StudioPlan $plan) => app(KeepStudioDiscussionAction::class)->handle($test->admin, $plan, $plan->lock_version)],
]);

it('refuses to take in a thread asked to replace an unchanged discussion once it is changed, keeping it as it is', function () {
    Http::fake(['api.openai.com/*' => studioThreadResponder()]);
    [studioPersonaWithProfile(), studioPersonaWithProfile(), studioPersonaWithProfile()];
    $plan = discussionReadyStudioPlan(['created_by_user_id' => $this->admin->id]);
    $first = requestStudioDiscussion($this->admin, $plan, ['commentCount' => 3]);
    runStudioDiscussionJob($first);
    applyStudioDiscussion($this->admin, $plan, $first->fresh());
    $plan->forceFill(['language' => $this->second])->save();
    $again = requestStudioDiscussion($this->admin, $plan, ['commentCount' => 3, 'whileUntouched' => true]);
    runStudioDiscussionJob($again);
    StudioPlanVote::factory()->onComment(StudioDiscussionNode::query()->where('studio_plan_id', $plan->id)->firstOrFail())->create(['persona_user_id' => studioPersonaWithProfile()->id]);

    expect(app(ApplyStudioDiscussionGenerationAction::class)->fits($plan->fresh(), $again->fresh()))->toBeFalse()
        ->and(fn () => applyStudioDiscussion($this->admin, $plan, $again->fresh()))
        ->toThrow(fn (CannotApplyStudioDiscussionGenerationException $exception) => expect($exception->error)->toBe(StudioDiscussionGenerationError::ChangedByHand));
});

it('takes in the thread written to replace an unchanged discussion while it stays so', function () {
    Http::fake(['api.openai.com/*' => studioThreadResponder()]);
    [studioPersonaWithProfile(), studioPersonaWithProfile(), studioPersonaWithProfile()];
    $plan = discussionReadyStudioPlan(['created_by_user_id' => $this->admin->id]);
    $first = requestStudioDiscussion($this->admin, $plan, ['commentCount' => 3]);
    runStudioDiscussionJob($first);
    applyStudioDiscussion($this->admin, $plan, $first->fresh());
    $plan->forceFill(['language' => $this->second])->save();

    $discussion = discussionEditor($plan->fresh())->set('totalCount', 3)
        ->dispatch(StudioPlanDiscussionEditor::GENERATE_EVENT, planId: $plan->id, confirmed: StudioPlanDiscussionEditor::confirmFor($plan->id, whileUntouched: true));
    $again = StudioPlanDiscussionGeneration::query()->latest('id')->firstOrFail();
    runStudioDiscussionJob($again);
    $discussion->call('check')->assertSet('failure', null);

    expect($again->fresh()->applied_at)->not->toBeNull();
});

it('saves only the title and description before the thread is asked for, saying so, the rest staying unsaved', function () {
    [$plan, $attempt] = postWrittenPlan();

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->set('sourceUrl', 'https://example.com/typed-meanwhile')
        ->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $attempt)
        ->assertDispatched('rg-admin-toast', message: 'The title, description, author and date were saved, as the thread is written for them. Anything else not saved yet is still to save.', tone: 'info')
        ->assertDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT, threadAskedConfirmed($plan->id))
        ->assertSet('sourceUrl', 'https://example.com/typed-meanwhile')
        ->assertSet('lockVersion', 2)
        ->assertSet('stale', false);

    expect($plan->fresh())->title->toBe(StudioPlanTextGenerationFactory::titles()[0])->source_url->toBeNull()->lock_version->toBe(2);
});

it('says the thread taken in is in another language once the one on its way in it was ended, never that a thread is out of date', function () {
    [studioPersonaWithProfile(), studioPersonaWithProfile(), studioPersonaWithProfile()];
    [$plan] = postWrittenPlan(['title' => 'A quiet harbour at dawn']);
    threadTakenIn($plan, $this->first);
    StudioPlanDiscussionGeneration::factory()->create(['studio_plan_id' => $plan->id]);
    $plan->forceFill(['language' => $this->second])->save();
    app(EndOutdatedStudioThreadsAction::class)->handle($this->admin, $plan);

    suggestionsCard($plan->fresh())
        ->assertSeeHtml('data-testid="studio-thread-other-language"')
        ->assertDontSeeHtml('data-testid="studio-thread-out-of-date"');
});

it('keeps the page\'s other editors with the page through language saves heard of only once the plan has gone past them', function () {
    [studioPersonaWithProfile(), studioPersonaWithProfile(), studioPersonaWithProfile()];
    $plan = discussionReadyStudioPlan(['created_by_user_id' => $this->admin->id]);
    $discussion = discussionEditor($plan);
    $votes = postVotesEditor($plan);
    $commentVotes = discussionVotesEditor($plan);

    // Two quick choices: both saved before the first move reaches the other editors.
    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->call('chooseLanguage', $this->second)
        ->call('chooseLanguage', $this->third);
    expect($plan->fresh()->lock_version)->toBe(3);

    foreach ([$discussion, $votes, $commentVotes] as $editor) {
        $editor->dispatch(StudioPlanDiscussionEditor::VERSION_EVENT, planId: $plan->id, previous: 1, current: 2, source: 'editor', language: true)
            ->assertSet('lockVersion', 2)->assertSet('conflict', false)
            ->dispatch(StudioPlanDiscussionEditor::VERSION_EVENT, planId: $plan->id, previous: 2, current: 3, source: 'editor', language: true)
            ->assertSet('lockVersion', 3)->assertSet('conflict', false);
    }

    // The thread the post written again asks for is asked, from the version the page holds.
    $discussion->set('totalCount', 3)
        ->dispatch(StudioPlanDiscussionEditor::GENERATE_EVENT, planId: $plan->id, confirmed: StudioPlanDiscussionEditor::confirmFor($plan->id));

    expect(StudioPlanDiscussionGeneration::query()->sole()->parameters['language'])->toBe($this->third);
    $page->assertSet('lockVersion', 3);
});

it('asks for the thread in the post\'s language while a proposal written in the language before waits to be read: it could never be taken in', function () {
    Http::fake(['api.openai.com/*' => studioThreadResponder()]);
    [studioPersonaWithProfile(), studioPersonaWithProfile(), studioPersonaWithProfile()];
    [$plan] = postWrittenPlan(['title' => 'A quiet harbour at dawn', 'created_by_user_id' => $this->admin->id]);
    $discussion = discussionEditor($plan)->set('totalCount', 3)->call('generateTree', 0);
    $before = StudioPlanDiscussionGeneration::query()->sole();
    // Written in the language the post had, never read here since; the language chosen after.
    runStudioDiscussionJob($before);
    $plan->forceFill(['language' => $this->second])->save();

    $discussion->assertSet('awaiting', $before->id)
        ->dispatch(StudioPlanDiscussionEditor::GENERATE_EVENT, planId: $plan->id, confirmed: StudioPlanDiscussionEditor::confirmFor($plan->id))
        ->assertNotDispatched('rg-admin-toast', message: 'A generation is already on its way. Wait for it before asking for another.', tone: 'error')
        ->assertSet('failure', null);

    $after = StudioPlanDiscussionGeneration::query()->latest('id')->first();

    expect($after->id)->not->toBe($before->id)
        ->and($after->parameters['language'])->toBe($this->second)
        ->and($before->fresh()->applied_at)->toBeNull();
    $discussion->assertSet('awaiting', $after->id);
});

it('writes nothing again in a language a later save replaced before it settled, waiting for that one to settle in its turn', function () {
    answerInPlanLanguage();
    $plan = studioPlanWithStoredPhoto();
    runStudioImageAnalysisJob(requestStudioImageAnalysis($this->admin, $plan));
    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id]);
    $card = suggestionsCard($plan);

    chooseLanguage($page, $card, $this->second);
    // Saved meanwhile without a word reaching this card — another tab's choice, or a word the browser dropped.
    StudioPlan::query()->whereKey($plan->id)->update(['language' => $this->third]);
    $this->travel(3)->seconds();

    // Nothing ended or asked for in the language that did not stay: the one the plan has now waits its turn.
    $card->call('check')
        ->assertSet('settlesIn', $this->third)
        ->assertSet('rewriteLanguage', null)
        ->assertSet('awaiting', null)
        ->assertNotDispatched(StudioPlanTextSuggestionsCard::WRITTEN_EVENT);
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 1);

    // Settled in its turn: written again in it.
    $this->travel(3)->seconds();
    $card->call('check')->assertSet('settlesAt', null);
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 2);
    runStudioImageAnalysisJob(StudioPlanImageAnalysis::query()->sole());

    expect(StudioPlanTextGeneration::query()->latest('id')->value('language'))->toBe($this->third);
});

it('goes on from the post written again\'s own attempt alone: a retry of the options that took its place asks for no thread', function () {
    answerInPlanLanguage();
    [studioPersonaWithProfile(), studioPersonaWithProfile(), studioPersonaWithProfile()];
    $plan = studioPlanWithStoredPhoto();
    runStudioImageAnalysisJob(requestStudioImageAnalysis($this->admin, $plan));
    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id]);
    $card = suggestionsCard($plan, on: $page);

    chooseLanguage($page, $card, $this->second);
    $this->travel(3)->seconds();
    $card->call('check');
    $rewrite = StudioPlanImageAnalysis::query()->sole();
    $card->assertSet('rewriteAttempt', $rewrite->attempt_id)->assertSet('awaiting', $rewrite->attempt_id);

    // It fails; before this card reads it again, Try again — the options alone — takes its place.
    $rewrite->forceFill(['status' => StudioImageAnalysisStatus::Failed, 'error_code' => StudioImageAnalysisError::RateLimited, 'finished_at' => now()])->save();
    $retry = requestStudioImageAnalysis($this->admin, $plan->fresh(), replacing: $rewrite->attempt_id);

    $card->call('check')->assertSet('awaiting', null)->assertSet('rewriteAttempt', null);
    expect(rewriteWord($plan, $page, $rewrite->attempt_id))->toBeNull()->and(rewriteWord($plan, $page, $retry->attempt_id))->toBeNull();

    runStudioImageAnalysisJob($retry);
    $card->call('check')->assertNotDispatched(StudioPlanTextSuggestionsCard::WRITTEN_EVENT);
    Queue::assertNotPushed(GenerateStudioDiscussionJob::class);
});

it('goes on from the post written again though the browser dropped the answer that asked for it, however often, paying once', function (bool $writtenMeanwhile, bool $hasThread) {
    answerInPlanLanguage();
    [studioPersonaWithProfile(), studioPersonaWithProfile(), studioPersonaWithProfile()];
    $plan = studioPlanWithStoredPhoto(['created_by_user_id' => $this->admin->id]);
    runStudioImageAnalysisJob(requestStudioImageAnalysis($this->admin, $plan));
    $thread = $hasThread ? threadTakenIn($plan, $this->first) : null;
    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id]);
    $card = suggestionsCard($plan, on: $page);
    chooseLanguage($page, $card, $this->second);
    $this->travel(3)->seconds();

    // Its poll asks for the post, and the browser drops what it answered for the call that finds the language
    // settled, sent from the page as it was.
    $before = $card->snapshot;
    $card->call('check');
    $again = StudioPlanImageAnalysis::query()->sole();
    $card->snapshot = $before;

    if (! $writtenMeanwhile) {
        $card->call('check')->assertNotDispatched(StudioPlanTextSuggestionsCard::WRITTEN_EVENT);
        $card->snapshot = $before;
    }

    runStudioImageAnalysisJob($again);
    $written = ['planId' => $plan->id, 'attemptId' => $again->attempt_id];
    $card->call('check')->assertDispatched(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, ...$written);
    $card->snapshot = $before;
    $card->call('check')->assertDispatched(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, ...$written);

    // As if every answer had come: the first option goes in and the thread is asked for, in place of one nobody changed.
    $page->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, ...$written)
        ->assertSet('postTitle', $this->second.': '.StudioPlanTextGenerationFactory::titles()[0])
        ->assertDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT, threadAskedConfirmed($plan->id));
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 2);

    // The page has gone on from it: another language and back again is no reason to say it once more.
    $thread?->forceFill(['parameters' => ['language' => $this->second]])->save();
    chooseLanguage($page, $card, $this->third);
    $this->travel(1)->seconds();
    chooseLanguage($page, $card, $this->second);
    $this->travel(3)->seconds();
    $card->call('check')->assertNotDispatched(StudioPlanTextSuggestionsCard::WRITTEN_EVENT);
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 2);
})->with(['read again while it is on its way' => false, 'written before it is read again' => true])
    ->with(['no thread yet' => false, 'a thread in the language before' => true]);

it('asks for nothing more by itself once the post written again failed, the answer that asked for it dropped', function (bool $afterGeneratePost, array $failure) {
    answerInPlanLanguage();
    $plan = studioPlanWithStoredPhoto();
    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id]);
    $card = suggestionsCard($plan, on: $page);
    $afterGeneratePost ? $card->call('generatePost') : requestStudioImageAnalysis($this->admin, $plan);
    $first = StudioPlanImageAnalysis::query()->sole();
    runStudioImageAnalysisJob($first);
    chooseLanguage($page, $card, $this->second);
    $this->travel(3)->seconds();
    $before = $card->assertSet('awaiting', $afterGeneratePost ? $first->attempt_id : null)->snapshot;
    $card->call('check');
    $card->snapshot = $before;

    // Known for the page's own again, and then lost: what says so is dropped once too.
    $before = $card->call('check')->snapshot;
    StudioPlanImageAnalysis::query()->sole()->forceFill($failure)->save();
    $card->call('check');
    $card->snapshot = $before;
    $card->call('check')->call('check')->assertNotDispatched(StudioPlanTextSuggestionsCard::WRITTEN_EVENT)
        ->assertSet('awaiting', null)->assertSet('rewriteAttempt', null)->assertDontSeeHtml('data-suggestions="queued"');

    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 2);

    // Chosen again, it is asked for again: a failure stands in no later choice's way.
    chooseLanguage($page, $card, $this->first);
    chooseLanguage($page, $card, $this->second);
    $this->travel(3)->seconds();
    $card->call('check');
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 3);
})->with(['nothing waited for' => false, 'Generate post\'s waited for' => true])->with([
    'refused' => [['status' => StudioImageAnalysisStatus::Failed, 'error_code' => StudioImageAnalysisError::RateLimited]],
    'never finished' => [['requested_at' => '2020-01-01 00:00:00']],
]);

it('goes on from the post written again on a tab that slept for as long as its session lasts', function () {
    answerInPlanLanguage();
    [studioPersonaWithProfile(), studioPersonaWithProfile(), studioPersonaWithProfile()];
    $plan = studioPlanWithStoredPhoto(['created_by_user_id' => $this->admin->id]);
    runStudioImageAnalysisJob(requestStudioImageAnalysis($this->admin, $plan));
    threadTakenIn($plan, $this->first);
    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id]);
    $card = suggestionsCard($plan, on: $page);
    chooseLanguage($page, $card, $this->second);
    $this->travel(3)->seconds();
    $card->call('check');
    $again = StudioPlanImageAnalysis::query()->sole();
    runStudioImageAnalysisJob($again);

    $this->travel(config('session.lifetime') - 1)->minutes();

    $written = ['planId' => $plan->id, 'attemptId' => $again->attempt_id];
    $card->call('check')->assertDispatched(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, ...$written);
    $page->dispatch(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, ...$written)
        ->assertSet('postTitle', $this->second.': '.StudioPlanTextGenerationFactory::titles()[0])
        ->assertDispatched(StudioPlanDiscussionEditor::GENERATE_EVENT, threadAskedConfirmed($plan->id));
});

it('leaves the post written again to Generate post pressed while it is on its way, the answer that asked for it dropped', function () {
    answerInPlanLanguage();
    $plan = studioPlanWithStoredPhoto();
    runStudioImageAnalysisJob(requestStudioImageAnalysis($this->admin, $plan));
    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id]);
    $card = suggestionsCard($plan, on: $page);
    chooseLanguage($page, $card, $this->second);
    $this->travel(3)->seconds();
    $before = $card->snapshot;
    $card->call('check');
    $again = StudioPlanImageAnalysis::query()->sole();
    $card->snapshot = $before;

    // The one on its way is joined, and goes on as Generate post's: no word to replace a discussion unasked.
    $card->call('generatePost')->assertSet('awaiting', $again->attempt_id);
    expect(rewriteWord($plan, $page, $again->attempt_id))->toBeNull();

    runStudioImageAnalysisJob($again);
    $card->call('check')->assertDispatched(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $again->attempt_id);
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 2);
});

it('goes on from the post written again in the last language, the answer that asked for it dropped while the one before was waited for', function () {
    answerInPlanLanguage();
    $plan = studioPlanWithStoredPhoto();
    runStudioImageAnalysisJob(requestStudioImageAnalysis($this->admin, $plan));
    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id]);
    $card = suggestionsCard($plan, on: $page);
    chooseLanguage($page, $card, $this->second);
    $this->travel(3)->seconds();
    $card->call('check');
    $inSecond = StudioPlanImageAnalysis::query()->sole();
    runStudioImageAnalysisJob($inSecond);

    // Written in the second just before the third is chosen: the page still waits for it when it asks for the next.
    chooseLanguage($page, $card, $this->third);
    $this->travel(3)->seconds();
    $before = $card->assertSet('rewriteAttempt', $inSecond->attempt_id)->snapshot;
    $card->call('check');
    $inThird = StudioPlanImageAnalysis::query()->sole();
    expect($inThird->attempt_id)->not->toBe($inSecond->attempt_id);
    $card->snapshot = $before;

    $card->call('check')->assertSet('awaiting', $inThird->attempt_id);
    runStudioImageAnalysisJob($inThird);
    $card->call('check')->assertDispatched(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $inThird->attempt_id);
    expect(rewriteWord($plan, $page, $inThird->attempt_id))->toBe($this->third);
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 3);
});

it('writes the post again in the language chosen last, though the answer that asked for one before was dropped', function (bool $chosenBack) {
    answerInPlanLanguage();
    $plan = studioPlanWithStoredPhoto();
    runStudioImageAnalysisJob(requestStudioImageAnalysis($this->admin, $plan));
    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id]);
    $card = suggestionsCard($plan, on: $page);
    chooseLanguage($page, $card, $this->second);
    $this->travel(3)->seconds();
    $before = $card->snapshot;
    $card->call('check');
    $card->snapshot = $before;

    // Sent in the language the post has by then.
    if ($chosenBack) {
        chooseLanguage($page, $card, $this->third);
        runStudioImageAnalysisJob(StudioPlanImageAnalysis::query()->sole());
        chooseLanguage($page, $card, $this->second);
    } else {
        runStudioImageAnalysisJob(StudioPlanImageAnalysis::query()->sole());
        chooseLanguage($page, $card, $this->third);
    }

    $this->travel(3)->seconds();
    $card->call('check')->assertNotDispatched(StudioPlanTextSuggestionsCard::WRITTEN_EVENT);
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 3);

    $last = StudioPlanImageAnalysis::query()->sole();
    runStudioImageAnalysisJob($last);
    $card->call('check')->assertDispatched(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $last->attempt_id);
    expect(StudioPlanTextGeneration::query()->where('attempt_id', $last->attempt_id)->value('language'))->toBe($chosenBack ? $this->second : $this->third);
})->with(['another one' => false, 'back to it, another written in meanwhile' => true]);

it('writes nothing again when options in the post\'s language are there, however newer those in another', function () {
    [$plan] = postWrittenPlan();
    // Written later in another language, on a way through it: the newest, but not the post's.
    StudioPlanTextGeneration::factory()->forPlan($plan)->completed(StudioPlanTextGenerationFactory::titles($this->second.': '))->create(['language' => $this->second]);
    $card = suggestionsCard($plan)->assertSee(StudioPlanTextGenerationFactory::titles()[0])->assertDontSee($this->second.': ');

    $card->dispatch(StudioPlanTextSuggestionsCard::LANGUAGE_EVENT, planId: $plan->id, language: $this->first);
    $this->travel(3)->seconds();
    $card->call('check')->assertSet('awaiting', null)->assertSee(StudioPlanTextGenerationFactory::titles()[0]);

    Queue::assertNothingPushed();
});

it('takes options that kept no language for the project default\'s alone: once the post has another, they are written again', function () {
    [$plan] = postWrittenPlan();
    StudioPlanTextGeneration::query()->update(['language' => null]);
    $batch = StudioPlanTextGeneration::query()->sole();
    $title = StudioPlanTextGenerationFactory::titles()[0];

    // Written before batches kept their language, for a post still in the default: its own.
    suggestionsCard($plan)->assertSee($title);

    $plan->forceFill(['language' => $this->second])->save();
    $card = suggestionsCard($plan->fresh())
        ->assertDontSee($title)
        ->assertSee('Written in '.StudioLanguage::name($this->first))
        ->call('useTitle', $batch->id, 0)
        ->assertNotDispatched('use-studio-suggestion');

    $card->dispatch(StudioPlanTextSuggestionsCard::LANGUAGE_EVENT, planId: $plan->id, language: $this->second);
    $this->travel(3)->seconds();
    $card->call('check');

    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 1);
});

it('leaves the final fields editable while a language just chosen settles, holding them once its request is on its way', function () {
    answerInPlanLanguage();
    $plan = studioPlanWithStoredPhoto();
    runStudioImageAnalysisJob(requestStudioImageAnalysis($this->admin, $plan));
    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id]);
    $card = suggestionsCard($plan);

    chooseLanguage($page, $card, $this->second);
    $card->assertSee('Writing in '.StudioLanguage::name($this->second).'…')->assertSeeHtml('.writing = false');

    $this->travel(3)->seconds();
    $card->call('check')->assertSeeHtml('.writing = true');
});

it('keeps a title given with non-breaking spaces at its ends as the browser compares it with the field', function () {
    [$plan] = postWrittenPlan(['title' => 'Typed in the first language']);

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->set('postTitle', "\u{00A0}Typed in the first language\u{2028}")
        ->set('postLanguage', $this->second)
        ->assertSet('ownTexts', ['title' => ['text' => 'Typed in the first language', 'language' => $this->first]]);
});
