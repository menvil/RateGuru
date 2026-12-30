<?php

use App\Actions\Studio\UpdateStudioPlanAction;
use App\Data\Studio\StudioPlanData;
use App\Enums\MediaStatus;
use App\Enums\MediaType;
use App\Enums\StudioDiscussionGenerationError;
use App\Enums\StudioImageAnalysisError;
use App\Enums\StudioImageAnalysisStatus;
use App\Enums\StudioPlanStatus;
use App\Filament\Resources\StudioPlans\Pages\CreateStudioPlan;
use App\Filament\Resources\StudioPlans\Pages\EditStudioPlan;
use App\Filament\Resources\StudioPlans\StudioPlanResource;
use App\Jobs\Studio\AnalyzeStudioPlanImageJob;
use App\Livewire\Admin\StudioPlanDiscussionEditor;
use App\Livewire\Admin\StudioPlanImageAnalysisCard;
use App\Livewire\Admin\StudioPlanTextSuggestionsCard;
use App\Models\MediaAsset;
use App\Models\StudioDiscussionNode;
use App\Models\StudioPlan;
use App\Models\StudioPlanDiscussionGeneration;
use App\Models\StudioPlanImageAnalysis;
use App\Models\StudioPlanTextGeneration;
use App\Models\User;
use App\Support\StudioAi\StudioLanguage;
use App\Support\StudioAi\StudioPostBriefs;
use App\Support\StudioAi\StudioRandom;
use Database\Factories\StudioPlanImageAnalysisFactory;
use Database\Factories\StudioPlanTextGenerationFactory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/**
 * Generate post and the post's title and description options on the
 * editor's Post step: what the cards say in each state of the post's request
 * — the one request that writes its analysis and the options together — and
 * of its thread; Generate post, which waits for the request and then says so
 * to the plan's editor, asking first when the thread would replace comments;
 * Write again of the options alone; the newest batch alone in view, No
 * description first among its descriptions; the polling only while something
 * is on its way; and choosing a title or a description, which puts it in the
 * draft as typing would, saving nothing, never from a batch written for
 * another photo or analysis.
 */
beforeEach(function () {
    Storage::fake('public');
    Queue::fake();
    Http::preventStrayRequests();
    configureStudioImageAnalysis();
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
});

afterEach(function () {
    Carbon::setTestNow();
});

/** A Draft whose post was written from its photo — in the project's default language: the analysis and a batch of options with it. */
function writtenStudioPlan(array $attributes = []): array
{
    $plan = studioPlanWithFinishedAnalysis($attributes);
    $batch = StudioPlanTextGeneration::factory()->forPlan($plan)->completed(null, array_slice(StudioPlanTextGenerationFactory::descriptions(), 0, 3))->create(['language' => config('locales.default')]);

    return [$plan, $batch];
}

it('draws the card on the Post step, about the media the editor shows', function () {
    $plan = studioPlanWithFinishedAnalysis();

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->assertSeeLivewire(StudioPlanTextSuggestionsCard::class)
        ->assertSee('Generate post')
        ->assertSee('Post text');
});

it('asks for media first on a new publication or a draft without one', function () {
    Livewire::test(StudioPlanTextSuggestionsCard::class)
        ->assertSee('Add a photo or video above first: the post is written from it.')
        ->assertDontSeeHtml('data-testid="studio-generate-post"');

    suggestionsCard(StudioPlan::factory()->create())->assertSee('Add a photo or video above first');
});

it('offers Generate post for media never written for, reading itself again only while the request is on its way', function (Closure $arrange, string $see, bool $polls) {
    $plan = StudioPlan::factory()->withImage()->create();
    $arrange($plan);

    $card = suggestionsCard($plan)->assertSee($see);

    $polls ? $card->assertSeeHtml('wire:poll.3s="check"') : $card->assertDontSeeHtml('wire:poll');
})->with([
    'never asked' => [fn () => null, 'Generate post', false],
    'on its way' => [fn (StudioPlan $plan) => StudioPlanImageAnalysis::factory()->forPlan($plan)->running()->create(), 'Writing the post’s texts…', true],
    'failed' => [fn (StudioPlan $plan) => StudioPlanImageAnalysis::factory()->forPlan($plan)->failed()->create(), 'Try again', false],
]);

it('says a request that never finished did not, and lets another be asked for', function () {
    Carbon::setTestNow('2026-10-20 12:00:00');
    $plan = StudioPlan::factory()->withImage()->create();
    StudioPlanImageAnalysis::factory()->forPlan($plan)->running()->create();

    Carbon::setTestNow('2026-10-20 12:10:00');

    suggestionsCard($plan)
        ->assertSee('The texts did not arrive. Try again.')
        ->assertSee('The post’s request did not finish. Try again.')
        ->assertSee('Try again')
        ->assertDontSeeHtml('wire:poll');
});

it('says post generation is not configured, and offers nothing to send', function () {
    configureStudioImageAnalysis(['api_key' => null]);

    suggestionsCard(studioPlanWithFinishedAnalysis())
        ->assertSee('Post generation is not configured. The post can still be written by hand.')
        ->assertDontSeeHtml('data-testid="studio-generate-post"');
});

it('offers no tone and no author\'s voice: the post is written from its media alone, in the post\'s language', function () {
    $author = studioPersonaWithProfile([], ['display_name' => 'Deadpan Dora']);

    suggestionsCard(studioPlanWithFinishedAnalysis(['author_user_id' => $author->id, 'language' => 'ru']))
        ->assertDontSee('Tone of new variants')
        ->assertDontSee('Author’s voice')
        ->assertDontSee('Deadpan Dora')
        ->assertSee('Generate post')
        ->assertSee('the post from its media in Russian, the post’s language');
});

it('writes the options again on Write again — the analysis with them, no thread — polling while it runs, waiting as the first did, the draft untouched', function () {
    [$plan, $batch] = writtenStudioPlan(['title' => 'Saved title']);
    $attempt = $plan->imageAnalysis()->first()->attempt_id;

    $card = suggestionsCard($plan)
        ->assertSee('Write again')
        ->call('generate')
        ->assertNotDispatched('rg-admin-toast')
        ->assertSet('awaiting', null)
        ->assertSee('Waiting for the post’s texts…')
        ->assertDontSee('Beach zoomies, level expert')
        ->assertDontSee('Write again')
        ->assertSeeHtml('wire:poll.3s="check"')
        // Kept in reserve, out of reach: what lands may replace them.
        ->call('useTitle', $batch->id, 0)
        ->assertNotDispatched('use-studio-suggestion')
        ->assertDispatched('rg-admin-toast', message: 'A new post is being written from the media: choose an option once it is written.', tone: 'error');

    $analysis = $plan->imageAnalysis()->first();

    expect($analysis->status)->toBe(StudioImageAnalysisStatus::Queued)
        ->and($analysis->attempt_id)->not->toBe($attempt);
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 1);
    Http::assertNothingSent();

    $analysis->forceFill(['status' => StudioImageAnalysisStatus::Running, 'started_at' => now()])->save();
    $card->call('$refresh')->assertSee('Writing the post’s texts…')->assertDontSee('Beach zoomies, level expert');

    // The options alone: once they are written, nothing goes on to the thread.
    $analysis->forceFill(['status' => StudioImageAnalysisStatus::Completed, 'finished_at' => now()])->save();
    $card->call('check')->assertNotDispatched(StudioPlanTextSuggestionsCard::WRITTEN_EVENT);

    expect($plan->fresh()->only(['title', 'lock_version']))->toBe(['title' => 'Saved title', 'lock_version' => 1]);
});

it('writes the post on Generate post, then says so to the editor once the request has written the options', function () {
    $plan = studioPlanWithStoredPhoto();

    $card = suggestionsCard($plan)
        ->assertSee('Generate post')
        ->call('generatePost')
        ->assertSet('confirmingPost', false)
        ->assertSee('Writing the post from its media: the analysis, the titles and the descriptions.')
        ->assertSeeHtml('wire:poll.3s="check"');

    $analysis = StudioPlanImageAnalysis::query()->sole();
    $card->assertSet('awaiting', $analysis->attempt_id);

    expect(session(StudioPlanTextSuggestionsCard::REPLACES_SESSION.'.'.$plan->id))->toBeNull();
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 1);

    // Still on its way: nothing is said yet.
    $card->call('check')->assertNotDispatched(StudioPlanTextSuggestionsCard::WRITTEN_EVENT)->assertSet('awaiting', $analysis->attempt_id);

    Http::fake(['api.openai.com/*' => Http::response(studioImageDescriptionBody())]);
    runStudioImageAnalysisJob($analysis);

    $card->call('check')
        ->assertDispatched(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $analysis->attempt_id)
        ->assertSet('awaiting', null)
        ->assertSee('10 titles and 3 descriptions in English, with the analysis above.')
        ->assertSee('Generate post again')
        ->assertDontSeeHtml('wire:poll');
});

it('waits for a request already on its way rather than paying for another', function () {
    $plan = StudioPlan::factory()->withImage()->create();
    $running = StudioPlanImageAnalysis::factory()->forPlan($plan)->running()->create();

    suggestionsCard($plan)->call('generatePost')->assertSet('awaiting', $running->attempt_id);

    Queue::assertNothingPushed();
});

it('goes on to nothing when the request it waits for fails, or the media changes', function (Closure $meanwhile) {
    $plan = studioPlanWithStoredPhoto();
    $card = suggestionsCard($plan)->call('generatePost');

    $meanwhile($plan);

    $card->call('check')->assertSet('awaiting', null)->assertNotDispatched(StudioPlanTextSuggestionsCard::WRITTEN_EVENT);
})->with([
    'failed' => [fn () => StudioPlanImageAnalysis::query()->update(['status' => StudioImageAnalysisStatus::Failed->value, 'error_code' => StudioImageAnalysisError::RateLimited->value])],
    'a new photo' => [fn (StudioPlan $plan) => $plan->forceFill(['image_asset_id' => MediaAsset::factory()->postImage()->create()->id])->save()],
    'deleted' => [fn (StudioPlan $plan) => StudioPlan::query()->whereKey($plan->id)->delete()],
]);

it('waits in its place for a newer request of the same media, its answer about comments staying the first one\'s', function () {
    $plan = studioPlanWithStoredPhoto();
    StudioDiscussionNode::factory()->create(['studio_plan_id' => $plan->id]);
    $card = suggestionsCard($plan)->call('generatePost')->call('confirmPost');
    $first = StudioPlanImageAnalysis::query()->sole()->attempt_id;
    StudioPlanImageAnalysis::query()->update(['attempt_id' => 'b8c0b3a2-5f3c-4f7e-9d2f-0a9f8c7e6d5b', 'status' => StudioImageAnalysisStatus::Completed->value]);

    $card->call('check')->assertDispatched(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: 'b8c0b3a2-5f3c-4f7e-9d2f-0a9f8c7e6d5b');

    // The newer one — perhaps the options alone, from another tab — replaces no comment on it.
    expect(session(StudioPlanTextSuggestionsCard::REPLACES_SESSION.'.'.$plan->id))->toMatchArray(['attempt' => $first])
        ->and(StudioPlanTextSuggestionsCard::replacingConfirmed($plan->id, 'b8c0b3a2-5f3c-4f7e-9d2f-0a9f8c7e6d5b', StudioPlanDiscussionEditor::discussionFingerprint($plan->id)))->toBeFalse();
});

it('joins a request of the options alone on its way, Generate post on, paying for nothing more', function () {
    $plan = StudioPlan::factory()->withImage()->create();
    $running = StudioPlanImageAnalysis::factory()->forPlan($plan)->running()->create();

    suggestionsCard($plan)
        ->assertSeeHtml('x-bind:disabled="false"')
        ->call('generatePost')
        ->assertSet('awaiting', $running->attempt_id)
        // Now waiting for it itself: on until the thread is asked for.
        ->assertSeeHtml('x-bind:disabled="true"');

    Queue::assertNothingPushed();
});

it('keeps Write again and Try again when only the thread\'s request is not configured, Generate post off', function () {
    config(['content_studio.discussion_generation.model' => '']);
    [$plan] = writtenStudioPlan();

    suggestionsCard($plan)
        ->assertSee('Thread generation is not configured, so Generate post is off. Write again writes the titles and descriptions alone.')
        ->assertDontSeeHtml('data-testid="studio-generate-post"')
        ->assertSee('Write again')
        ->call('generatePost')
        ->assertDispatched('rg-admin-toast', message: 'Thread generation is not configured, so Generate post is off. Write again writes the titles and descriptions alone.', tone: 'error')
        ->call('generate');

    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 1);
});

it('asks first when the thread would replace comments, and goes on only once asked', function () {
    [$plan] = writtenStudioPlan();
    StudioDiscussionNode::factory()->count(2)->create(['studio_plan_id' => $plan->id]);

    $card = suggestionsCard($plan)
        ->call('generatePost')
        ->assertSet('confirmingPost', true)
        ->assertSee('Write the post again?')
        ->assertSee('2 current comments are replaced')
        ->assertSee('Two requests to OpenAI, or three when the thread is asked again for comments the checks turned down — each a paid request');

    Queue::assertNothingPushed();

    $card->call('closeConfirmation')->assertSet('confirmingPost', false)->call('confirmPost');
    Queue::assertNothingPushed();

    $card->call('generatePost')->call('confirmPost')->assertSet('confirmingPost', false);
    $attempt = StudioPlanImageAnalysis::query()->sole()->attempt_id;

    // Kept on the server, for that attempt and the comments the question showed: never said by the browser.
    expect(session(StudioPlanTextSuggestionsCard::REPLACES_SESSION.'.'.$plan->id))->toBe(['attempt' => $attempt, 'discussion' => StudioPlanDiscussionEditor::discussionFingerprint($plan->id)]);
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 1);

    StudioPlanImageAnalysis::query()->update(['status' => StudioImageAnalysisStatus::Completed->value]);
    $card->call('check')->assertDispatched(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $attempt);

    $discussion = StudioPlanDiscussionEditor::discussionFingerprint($plan->id);

    // Another attempt's completion leaves it be; its own takes it, once.
    expect(StudioPlanTextSuggestionsCard::replacingConfirmed($plan->id, 'b8c0b3a2-5f3c-4f7e-9d2f-0a9f8c7e6d5b', $discussion))->toBeFalse()
        ->and(StudioPlanTextSuggestionsCard::replacingConfirmed($plan->id, $attempt, $discussion))->toBeTrue()
        ->and(StudioPlanTextSuggestionsCard::replacingConfirmed($plan->id, $attempt, $discussion))->toBeFalse();
});

it('goes on to the thread for media just kept on the page, once its own request has written', function () {
    $plan = studioPlanWithStoredPhoto();
    $analysis = requestStudioImageAnalysis($this->admin, $plan);

    $card = suggestionsCard($plan, afterMedia: true)->assertSet('awaiting', $analysis->attempt_id)->assertSeeHtml('wire:poll.3s="check"');

    // Media the page found already there goes on to nothing.
    suggestionsCard($plan)->assertSet('awaiting', null);

    StudioPlanImageAnalysis::query()->update(['status' => StudioImageAnalysisStatus::Completed->value]);
    $card->call('check')->assertDispatched(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $analysis->attempt_id);
});

it('waits for a video kept on the page to be processed and its poster written for', function () {
    $plan = StudioPlan::factory()->withImage()->create();
    MediaAsset::query()->whereKey($plan->image_asset_id)->update(['media_type' => MediaType::Video->value, 'status' => MediaStatus::Processing->value]);

    $card = suggestionsCard($plan, afterMedia: true)
        ->assertSet('awaiting', '')
        ->assertSee('The video is being processed. The post can be written once it is ready.')
        ->assertSeeHtml('wire:poll.3s="check"');

    $card->call('check')->assertSet('awaiting', '');

    MediaAsset::query()->whereKey($plan->image_asset_id)->update(['status' => MediaStatus::Ready->value, 'updated_at' => now()]);
    $card->call('check')->assertSet('awaiting', '')->assertSee('The video is ready. Its post is written from it in a moment.');

    $analysis = StudioPlanImageAnalysis::factory()->forPlan($plan)->completed()->create();
    $card->call('check')->assertDispatched(StudioPlanTextSuggestionsCard::WRITTEN_EVENT, planId: $plan->id, attemptId: $analysis->attempt_id);
});

it('says where the thread is: on its way, written, or why not', function () {
    [$plan] = writtenStudioPlan();

    suggestionsCard($plan)->assertSee('Written once the post is, for its first title unless you type or choose another');

    $generation = StudioPlanDiscussionGeneration::factory()->running()->create(['studio_plan_id' => $plan->id]);
    suggestionsCard($plan)
        ->assertSee('Writing the thread for the post as it is saved. It replaces the discussion once it is ready')
        ->assertSeeHtml('wire:poll.3s="check"')
        ->assertSeeHtml('data-testid="studio-generate-post"')
        ->assertSeeHtml('x-bind:disabled="true"');

    // Lost on its way: said as a thread that did not finish — nothing written, to ask for again.
    Carbon::setTestNow(now()->addMinutes(10));
    suggestionsCard($plan)
        ->assertSee('The thread wasn’t written: it did not finish, so no thread was written. It can be asked for again.')
        ->assertDontSee(StudioDiscussionGenerationError::UnexpectedFailure->message())
        ->assertDontSeeHtml('wire:poll');
    Carbon::setTestNow();

    $generation->forceFill(['status' => 'failed', 'error_code' => StudioDiscussionGenerationError::NoPersonas->value])->save();
    suggestionsCard($plan)->assertSee('The thread wasn’t written: '.StudioDiscussionGenerationError::NoPersonas->message())->assertDontSeeHtml('wire:poll');

    StudioDiscussionNode::factory()->count(3)->create(['studio_plan_id' => $plan->id]);
    $generation->forceFill(['applied_at' => now()])->save();
    suggestionsCard($plan)->assertSee('3 comments on the Discussion step.');
});

it('says a thread written for the post as it was before a save is out of date, with Write the thread again, never hiding the paid thread', function (bool $savedBeforeItRan) {
    app()->instance(StudioRandom::class, StudioRandom::seeded(9));
    [studioPersonaWithProfile(), studioPersonaWithProfile(), studioPersonaWithProfile()];
    $plan = discussionReadyStudioPlan(['created_by_user_id' => $this->admin->id]);
    Http::fake(['api.openai.com/*' => studioThreadResponder()]);
    $generation = requestStudioDiscussion($this->admin, $plan, ['commentCount' => 3]);
    $save = fn () => app(UpdateStudioPlanAction::class)->handle($this->admin, $plan, new StudioPlanData(title: 'Another title for the harbour'), StudioPlan::query()->findOrFail($plan->id)->lock_version);

    if ($savedBeforeItRan) {
        $save();
        runStudioDiscussionJob($generation);
    } else {
        runStudioDiscussionJob($generation);

        // Written, and the plan could take it in: it is about to be.
        suggestionsCard($plan)->assertSee('The thread is written. It is taken in on the Discussion step.')->assertDontSeeHtml('wire:poll');

        $save();
    }

    suggestionsCard($plan->fresh())
        ->assertSee('The last thread was written for the post as it was before a change — a save, a new analysis or a persona — so it wasn’t taken in.')
        ->assertSeeHtml('data-testid="studio-thread-out-of-date"')
        ->assertSeeHtml('x-on:click="$wire.$parent.writeThreadAgain()"')
        ->assertDontSee('Written once the post is');
})->with([
    'saved while it was written' => [true],
    'saved once it was written, before it was taken in' => [false],
]);

it('draws itself again when a thread is asked for on the page', function () {
    [$plan] = writtenStudioPlan();
    $card = suggestionsCard($plan);
    StudioPlanDiscussionGeneration::factory()->create(['studio_plan_id' => $plan->id]);

    $card->dispatch(StudioPlanDiscussionEditor::ASKED_EVENT, planId: $plan->id)->assertSee('Writing the thread for the post as it is saved.');
});

it('shows the titles and descriptions the request wrote with the analysis, No description first, polling no more', function () {
    $plan = studioPlanWithStoredPhoto();
    $card = suggestionsCard($plan)->call('generate');
    Http::fake(['api.openai.com/*' => Http::response(studioImageDescriptionBody())]);
    runStudioImageAnalysisJob(StudioPlanImageAnalysis::query()->sole());

    $card->call('$refresh')
        ->assertSee('Generate post')
        ->assertSee('10 Titles')
        ->assertSee('3 Descriptions')
        ->assertSee('Set 1 · English')
        ->assertSeeInOrder(StudioPlanTextGenerationFactory::titles())
        ->assertSeeInOrder(['No description', ...array_slice(StudioPlanTextGenerationFactory::descriptions(), 0, 3)])
        ->assertSee('Write again')
        ->assertDontSeeHtml('wire:poll');

    expect(substr_count($card->html(), 'Use this title'))->toBe(10)
        ->and(substr_count($card->html(), 'Use this description'))->toBe(3)
        ->and(StudioPlanTextGeneration::query()->sole()->language)->toBe('en');
});

it('puts the batch a new request writes in place of the one before, which stays stored', function () {
    $plan = studioPlanWithStoredPhoto();
    Http::fakeSequence('api.openai.com/*')
        ->push(studioImageDescriptionBody())
        ->push(studioImageDescriptionBody(['summary' => 'The same dog, read again.'], [], StudioPlanTextGenerationFactory::titles('Again: ')));
    suggestionsCard($plan)->call('generate');
    runStudioImageAnalysisJob(StudioPlanImageAnalysis::query()->sole());

    suggestionsCard($plan)->call('generate');
    runStudioImageAnalysisJob(StudioPlanImageAnalysis::query()->sole());

    suggestionsCard($plan)
        ->assertSee('Set 1')
        ->assertSeeHtml('>Again: Beach zoomies, level expert</span>')
        ->assertDontSeeHtml('>Beach zoomies, level expert</span>');

    expect(StudioPlanTextGeneration::query()->where('status', 'completed')->count())->toBe(2);
});

it('says why a request failed above the options before, which stay usable, and offers Try again', function () {
    [$plan, $batch] = writtenStudioPlan();
    StudioPlanImageAnalysis::query()->update(['status' => StudioImageAnalysisStatus::Failed->value, 'error_code' => StudioImageAnalysisError::RateLimited->value]);

    $card = suggestionsCard($plan)
        ->assertSee('New options weren’t written: OpenAI is limiting requests right now. Try again in a few minutes. The options below are still the media’s.')
        ->assertSee('Try again')
        ->assertSee('Beach zoomies, level expert')
        ->assertDontSeeHtml('wire:poll')
        ->call('useTitle', $batch->id, 0)
        ->assertDispatched('use-studio-suggestion', field: 'title', text: 'Beach zoomies, level expert');

    // Try again waits as the first request did.
    $card->call('generate')->assertSee('Waiting for the post’s texts…')->assertDontSee('Beach zoomies, level expert');
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 1);
});

it('says why the first request failed in place of the lists, and offers Try again', function () {
    $plan = StudioPlan::factory()->withImage()->create();
    StudioPlanImageAnalysis::factory()->forPlan($plan)->failed(StudioImageAnalysisError::RateLimited)->create();

    suggestionsCard($plan)
        ->assertSee('Generation failed')
        ->assertSee('OpenAI is limiting requests right now. Try again in a few minutes.')
        ->assertSee('The final title and description are unchanged.')
        ->assertSee('Try again')
        ->assertDontSeeHtml('wire:poll')
        ->call('generate')
        ->assertSee('Waiting for the post’s texts…');
});

it('waits over as many placeholders as the request writes titles and descriptions', function () {
    config(['content_studio.post_generation.title_options' => 4, 'content_studio.post_generation.description_options' => 2]);
    $plan = StudioPlan::factory()->withImage()->create();
    StudioPlanImageAnalysis::factory()->forPlan($plan)->running()->create();

    $html = suggestionsCard($plan)->assertSee('Writing the post’s texts…')->html();
    $placeholders = fn (string $kind): int => preg_match('~data-suggestion-list="'.$kind.'".*?</section>~s', $html, $section) === 1 ? substr_count($section[0], 'rg-admin-skeleton--box') : -1;

    expect($placeholders('titles'))->toBe(4)
        ->and($placeholders('descriptions'))->toBe(2);
});

it('offers No description alone when a request wrote none: most posts have none', function () {
    $plan = studioPlanWithFinishedAnalysis();
    StudioPlanTextGeneration::factory()->forPlan($plan)->completed(null, [])->create();

    suggestionsCard($plan)
        ->assertSee('No descriptions this time: most posts have none.')
        ->assertSee('No description')
        ->assertSee('0 Descriptions');
});

it('marks No description in use while the draft has none, and empties the draft\'s description when chosen', function () {
    [$plan, $batch] = writtenStudioPlan(['title' => 'A title', 'description' => 'Saved description']);

    suggestionsCard($plan)
        ->assertSeeHtml('data-testid="studio-no-description"')
        ->assertSeeHtml('wire:click="useNoDescription('.$batch->id.')"')
        ->assertSeeHtml('String($wire.$parent?.postDescription ?? \'\').trim() === \'\'')
        ->call('useNoDescription', $batch->id)
        ->assertDispatched('use-studio-suggestion', field: 'description', text: '');

    // Chosen from no batch, or one written for an earlier analysis: it empties nothing.
    suggestionsCard($plan)->call('useNoDescription')->assertNotDispatched('use-studio-suggestion');
    $card = suggestionsCard($plan);
    StudioPlanImageAnalysis::query()->update(['result' => json_encode(StudioPlanImageAnalysisFactory::description(['summary' => 'Another reading of it.']))]);
    $card->call('useNoDescription', $batch->id)
        ->assertNotDispatched('use-studio-suggestion')
        ->assertDispatched('rg-admin-toast', message: 'These options were written for an earlier photo or analysis, so nothing was used.', tone: 'error');

    $editor = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->dispatch('use-studio-suggestion', field: 'description', text: '')
        ->assertSet('postDescription', '');

    // Unsaved, and the description may stay empty when it is saved.
    expect($plan->fresh()->description)->toBe('Saved description');

    $editor->call('save')->assertHasNoErrors();

    expect($plan->fresh()->description)->toBeNull();
});

it('shows no option written in another language than the post\'s, saying what they were written in, and uses none', function () {
    [$language] = array_values(array_diff(supportedLocales(), [config('locales.default')]));
    [$plan, $batch] = writtenStudioPlan(['language' => $language]);
    $written = StudioLanguage::name(config('locales.default'));
    $now = StudioLanguage::name($language);

    suggestionsCard($plan)
        ->assertDontSee('Beach zoomies, level expert')
        ->assertSee("Written in {$written}")
        ->assertSeeHtml('data-testid="studio-options-elsewhere"')
        ->assertSee("The titles were written in {$written}, and the post is in {$now} now.")
        ->assertSee("Write in {$now}")
        ->call('useTitle', $batch->id, 0)
        ->assertNotDispatched('use-studio-suggestion')
        ->assertDispatched('rg-admin-toast', message: "These options were written in {$written}, and the post is in {$now} now, so nothing was used.", tone: 'error');

    // In the post's language: shown as ever.
    suggestionsCard(writtenStudioPlan()[0])->assertSee('Beach zoomies, level expert')->assertDontSeeHtml('data-testid="studio-options-elsewhere"');
});

it('saves a language chosen and not saved yet before it writes anything', function () {
    [$plan] = writtenStudioPlan();

    expect(suggestionsCard($plan)->html())
        ->toContain('($wire.$parent?.postLanguage || &#039;en&#039;) !== &#039;en&#039; ? $dispatch(\'save-studio-plan\', { then: \'post\' }) : $wire.generatePost()')
        ->toContain('($wire.$parent?.postLanguage || &#039;en&#039;) !== &#039;en&#039; ? $dispatch(\'save-studio-plan\', { then: \'suggest\' }) : $wire.generate()');
});

it('puts a used title in the draft, unsaved, and leaves the description as it is', function () {
    [$plan, $batch] = writtenStudioPlan(['title' => 'Saved title', 'description' => 'Saved description']);

    suggestionsCard($plan)
        ->call('useTitle', $batch->id, 2)
        ->assertDispatched('use-studio-suggestion', field: 'title', text: 'Nobody told him it was cloudy');

    $editor = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->dispatch('use-studio-suggestion', field: 'title', text: 'Nobody told him it was cloudy')
        ->assertSet('postTitle', 'Nobody told him it was cloudy')
        ->assertSet('postDescription', 'Saved description');

    // Unsaved: what the browser compares it with is still the saved title.
    expect($editor->get('saved')['title'])->toBe('Saved title')
        ->and($plan->fresh()->only(['title', 'lock_version']))->toBe(['title' => 'Saved title', 'lock_version' => 1]);
    Queue::assertNothingPushed();
});

it('puts a used description in the draft, unsaved, editable, saved only with Save draft', function () {
    [$plan, $batch] = writtenStudioPlan(['title' => 'A title of mine']);

    suggestionsCard($plan)
        ->call('useDescription', $batch->id, 2)
        ->assertDispatched('use-studio-suggestion', field: 'description', text: 'The red collar is the only thing keeping up with him.');

    $editor = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->dispatch('use-studio-suggestion', field: 'description', text: 'The red collar is the only thing keeping up with him.')
        ->call('goToStep', 'publication')
        ->call('goToStep', 'post')
        ->assertSet('postDescription', 'The red collar is the only thing keeping up with him.')
        ->set('postDescription', 'The red collar, edited.');

    expect($plan->fresh()->description)->toBeNull();

    $editor->call('save')->assertHasNoErrors();

    expect($plan->fresh()->description)->toBe('The red collar, edited.');
    Queue::assertNothingPushed();
});

it('uses nothing from a batch written for another photo or another analysis, and shows it no more', function (Closure $change) {
    [$plan, $batch] = writtenStudioPlan();
    $card = suggestionsCard($plan);
    $change($plan);

    $card->call('useTitle', $batch->id, 0)
        ->assertNotDispatched('use-studio-suggestion')
        ->assertDispatched('rg-admin-toast', message: 'These options were written for an earlier photo or analysis, so nothing was used.', tone: 'error');

    suggestionsCard($plan->fresh())->assertDontSee('Beach zoomies, level expert');
})->with([
    'a new photo' => [function (StudioPlan $plan) {
        $plan->forceFill(['image_asset_id' => MediaAsset::factory()->postImage()->create()->id])->save();
        StudioPlanImageAnalysis::query()->update(['source_image_asset_id' => $plan->image_asset_id]);
    }],
    'the analysis written again, differently' => [fn () => StudioPlanImageAnalysis::query()->update(['result' => json_encode(StudioPlanImageAnalysisFactory::description(['summary' => 'Another reading of it.']))])],
]);

it('shows the batches kept for the photo again when the draft is opened again, asking nothing of OpenAI', function () {
    [$plan] = writtenStudioPlan();
    Http::fake();

    $html = $this->get(StudioPlanResource::getUrl('edit', ['record' => $plan]))->assertOk()->getContent();
    suggestionsCard($plan)->assertSee('Beach zoomies, level expert')->assertSee('Write again');

    expect($html)->toContain('rg-admin-studio__step')->toContain('Beach zoomies, level expert');
    Http::assertNothingSent();
    Queue::assertNothingPushed();
});

it('draws every text escaped', function () {
    $plan = studioPlanWithFinishedAnalysis();
    StudioPlanTextGeneration::factory()->forPlan($plan)->completed([...array_slice(StudioPlanTextGenerationFactory::titles(), 0, 9), '<script>alert(1)</script>'])->create();

    suggestionsCard($plan)
        ->assertSeeHtml('&lt;script&gt;alert(1)&lt;/script&gt;')
        ->assertDontSeeHtml('<script>alert(1)</script>');
});

it('says a plan closed since is no longer a draft, never asking first whether to replace its comments', function () {
    [$plan] = writtenStudioPlan();
    StudioDiscussionNode::factory()->count(2)->create(['studio_plan_id' => $plan->id]);
    $card = suggestionsCard($plan);
    $plan->forceFill(['status' => StudioPlanStatus::Approved])->save();

    $card->call('generatePost')
        ->assertSet('confirmingPost', false)
        ->assertDispatched('rg-admin-toast', message: 'This plan is no longer a draft, so nothing was sent.', tone: 'error');

    Queue::assertNothingPushed();
});

it('offers nothing to send for a plan past its Draft, showing its batches', function () {
    [$plan] = writtenStudioPlan();
    $plan->forceFill(['status' => StudioPlanStatus::Approved])->save();

    suggestionsCard($plan)
        ->assertSee('Beach zoomies, level expert')
        ->assertDontSee('Use this title')
        ->assertDontSee('Write again')
        ->assertDontSeeHtml('data-testid="studio-generate-post"');
});

it('sends nothing for a draft deleted or a photo changed after the card was drawn', function (string $method, Closure $change, string $message) {
    $plan = studioPlanWithFinishedAnalysis();
    $card = suggestionsCard($plan);
    $change($plan);

    $card->call($method)->assertDispatched('rg-admin-toast', message: $message, tone: 'error')->assertSet('awaiting', null);
    Queue::assertNothingPushed();
})->with(['Write again' => 'generate', 'Generate post' => 'generatePost'])->with([
    'deleted' => [fn (StudioPlan $plan) => StudioPlan::query()->whereKey($plan->id)->delete(), 'This draft was deleted, so nothing was sent.'],
    'closed' => [fn (StudioPlan $plan) => $plan->forceFill(['status' => StudioPlanStatus::Approved])->save(), 'This plan is no longer a draft, so nothing was sent.'],
    'a new photo' => [fn (StudioPlan $plan) => $plan->forceFill(['image_asset_id' => MediaAsset::factory()->postImage()->create()->id])->save(), 'The photo was changed meanwhile, so nothing was sent. Reload the draft to write the post for the media it has now.'],
]);

it('draws the card on a new publication too, with nothing to write from yet', function () {
    Livewire::test(CreateStudioPlan::class)
        ->assertSeeLivewire(StudioPlanTextSuggestionsCard::class)
        ->assertSee('Post text');
});

it('is for administrators who may manage plans only — drawn, polled or clicked', function () {
    $plan = studioPlanWithFinishedAnalysis();

    Livewire::actingAs(User::factory()->moderator()->create())
        ->test(StudioPlanTextSuggestionsCard::class, ['planId' => $plan->id, 'imageAssetId' => $plan->image_asset_id])
        ->assertForbidden();

    $this->actingAs($this->admin);
    $card = suggestionsCard($plan);
    $this->admin->forceFill(['role' => 'user'])->save();

    $card->call('generatePost')->assertForbidden();
    Queue::assertNothingPushed();
});

it('keeps which plan, which media and what it waits for out of the browser\'s reach', function (string $property, mixed $value) {
    suggestionsCard(studioPlanWithFinishedAnalysis())->set($property, $value);
})->with([
    'the media' => ['imageAssetId', 999],
    'the request waited for' => ['awaiting', 'forged'],
    'a question answered unasked' => ['confirmingPost', true],
])->throws(CannotUpdateLockedPropertyException::class);

it('asks once the editor has saved the draft for it, and only for its own plan', function (string $event, string $then) {
    $plan = studioPlanWithFinishedAnalysis();
    $card = suggestionsCard($plan);

    $card->dispatch($event, planId: $plan->id + 1);

    Queue::assertNothingPushed();

    $card->dispatch($event, planId: $plan->id)->assertSee('Waiting for the post’s texts…');

    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 1);
    $card->assertSet('awaiting', $then === 'post' ? StudioPlanImageAnalysis::query()->sole()->attempt_id : null);
})->with([
    'Write again' => [StudioPlanTextSuggestionsCard::GENERATE_EVENT, 'suggest'],
    'Generate post' => [StudioPlanTextSuggestionsCard::POST_EVENT, 'post'],
]);

it('opens the editor a save on the new publication’s page makes, and goes on there with what asked for the save — once', function (string $then, string $event) {
    $page = Livewire::test(CreateStudioPlan::class)
        ->upload('photo', [UploadedFile::fake()->image('a.jpg', 50, 50)])
        ->dispatch('save-studio-plan', then: $then);
    $plan = StudioPlan::query()->sole();

    $page->assertRedirect(EditStudioPlan::getUrl(['record' => $plan->id]));
    expect(session(CreateStudioPlan::RESUME))->toMatchArray(['plan' => $plan->id, 'step' => 'post', 'generate' => false, $then => true]);

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->assertSet('step', 'post')
        ->assertDispatched($event, planId: $plan->id);

    session()->forget(CreateStudioPlan::RESUME);
    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->assertNotDispatched($event);
})->with([
    'Write again' => ['suggest', StudioPlanTextSuggestionsCard::GENERATE_EVENT],
    'Generate post' => ['post', StudioPlanTextSuggestionsCard::POST_EVENT],
]);

it('replaces the options with the first post\'s placeholders while Generate post writes it again, holding the final fields, and gives them back when it lands or fails', function (string $ending) {
    [$plan] = writtenStudioPlan();
    $options = fn (string $html): int => preg_match_all('/wire:click="use(?:Title|Description|NoDescription)\(/', $html);
    $placeholders = fn (string $html): int => substr_count($html, 'rg-admin-skeleton--box');

    $card = suggestionsCard($plan)
        ->assertSeeHtml('aria-busy="false"')
        ->assertSeeHtml('.writing = false');

    // Ten titles, No description and three descriptions.
    expect($options($card->html()))->toBe(14)
        ->and($placeholders($card->html()))->toBe(0);

    // Generate post again: both lists wait as they did for the first post, the page told to hold its final fields.
    $card->call('generatePost')
        ->assertSee('Waiting for the post’s texts…')
        ->assertSee('Writing the post from its media: the analysis, the titles and the descriptions.')
        ->assertDontSee('Beach zoomies, level expert')
        ->assertSeeHtml('aria-busy="true"')
        ->assertSeeHtml('.writing = true')
        ->assertDontSeeHtml('aria-busy="false"');

    expect($options($card->html()))->toBe(0)
        ->and($placeholders($card->html()))->toBe(StudioPostBriefs::titleOptions() + StudioPostBriefs::descriptionOptions());

    // Landed, or failed: everything is the administrator's again — after a failure, the options before with the error.
    StudioPlanImageAnalysis::query()->update($ending === 'lands'
        ? ['status' => StudioImageAnalysisStatus::Completed->value, 'finished_at' => now()]
        : ['status' => StudioImageAnalysisStatus::Failed->value, 'error_code' => StudioImageAnalysisError::RateLimited->value]);

    $card->call('check')
        ->assertSeeHtml('aria-busy="false"')
        ->assertSeeHtml('.writing = false')
        ->assertSee('Beach zoomies, level expert');

    expect($options($card->html()))->toBe(14)
        ->and($placeholders($card->html()))->toBe(0);

    if ($ending === 'fails') {
        $card->assertSee(StudioImageAnalysisError::RateLimited->message())->assertSee('new options weren’t written');
    }
})->with(['lands', 'fails']);

it('has the media\'s analysis line drawn again as a post\'s request starts and ends: a failure before gives way to waiting', function () {
    [$plan] = writtenStudioPlan();
    StudioPlanImageAnalysis::query()->update(['status' => StudioImageAnalysisStatus::Failed->value, 'error_code' => StudioImageAnalysisError::RateLimited->value]);

    // Read again the moment Post text's card says a request starts or ends: what it says is the server's.
    $card = Livewire::test(StudioPlanImageAnalysisCard::class, ['planId' => $plan->id, 'imageAssetId' => $plan->image_asset_id])
        ->assertSeeHtml('$store.rgStudioPost?.writing')
        ->assertSeeHtml('$wire.$refresh()')
        ->assertSee(StudioImageAnalysisError::RateLimited->message())
        ->assertSee('Try again');

    // Generate post again: the failure before and its Try again give way to waiting, as for a re-run.
    StudioPlanImageAnalysis::query()->update(['status' => StudioImageAnalysisStatus::Queued->value, 'error_code' => null, 'attempt_id' => (string) Str::uuid()]);

    $card->call('$refresh')
        ->assertSee('Waiting for analysis…')
        ->assertDontSee(StudioImageAnalysisError::RateLimited->message())
        ->assertDontSee('Try again')
        ->assertSeeHtml('rg-admin-studio__analysis-waiting');

    // It fails again with nothing on its way: the failure is said once more.
    StudioPlanImageAnalysis::query()->update(['status' => StudioImageAnalysisStatus::Failed->value, 'error_code' => StudioImageAnalysisError::RateLimited->value]);

    $card->call('$refresh')->assertSee(StudioImageAnalysisError::RateLimited->message())->assertSee('Try again');
});

it('dims the final title and description and makes them read-only while the card says a post is written', function () {
    [$plan] = writtenStudioPlan();

    $html = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->html();

    expect(substr_count($html, 'x-bind:readonly="Boolean($store.rgStudioPost?.writing)"'))->toBe(2)
        ->and(substr_count($html, "x-bind:class=\"{ 'rg-admin-studio__final--writing': Boolean(\$store.rgStudioPost?.writing) }\""))->toBe(2)
        // The store they read, made by the editor's script.
        ->and((string) file_get_contents(resource_path('js/admin/studio-plan.js')))->toContain("Alpine.store('rgStudioPost', { busy: false, writing: false });");
});
