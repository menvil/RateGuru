<?php

use App\Enums\StudioImageAnalysisError;
use App\Enums\StudioImageAnalysisStatus;
use App\Enums\StudioPlanStatus;
use App\Filament\Resources\StudioPlans\Pages\CreateStudioPlan;
use App\Filament\Resources\StudioPlans\Pages\EditStudioPlan;
use App\Filament\Resources\StudioPlans\StudioPlanResource;
use App\Jobs\Studio\AnalyzeStudioPlanImageJob;
use App\Livewire\Admin\StudioPlanTextSuggestionsCard;
use App\Models\MediaAsset;
use App\Models\StudioPlan;
use App\Models\StudioPlanImageAnalysis;
use App\Models\StudioPlanTextGeneration;
use App\Models\User;
use Database\Factories\StudioPlanImageAnalysisFactory;
use Database\Factories\StudioPlanTextGenerationFactory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * The post's title and description options on the editor's Post step: what
 * the cards say in each state of the photo's request — the one request that
 * writes its analysis and the options together — Generate, the newest batch
 * alone in view, the polling only while the request is on its way, and
 * choosing a title or a description, which puts it in the draft as typing
 * would, saving nothing, never from a batch written for another photo or
 * analysis.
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

/** The card as the editor of this plan draws it. */
function suggestionsCard(StudioPlan $plan, ?int $shownImageId = null): Testable
{
    return Livewire::test(StudioPlanTextSuggestionsCard::class, ['planId' => $plan->id, 'imageAssetId' => $shownImageId ?? $plan->image_asset_id]);
}

/** A Draft whose post was written from its photo: the analysis and a batch of options with it. */
function writtenStudioPlan(array $attributes = []): array
{
    $plan = studioPlanWithFinishedAnalysis($attributes);
    $batch = StudioPlanTextGeneration::factory()->forPlan($plan)->completed(null, array_slice(StudioPlanTextGenerationFactory::descriptions(), 0, 3))->create();

    return [$plan, $batch];
}

it('draws the card on the Post step, about the photo the editor shows', function () {
    $plan = studioPlanWithFinishedAnalysis();

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->call('goToStep', 'post')
        ->assertSeeLivewire(StudioPlanTextSuggestionsCard::class)
        ->assertSee('Final texts');
});

it('asks for a photo first on a new publication or a draft without one', function () {
    Livewire::test(StudioPlanTextSuggestionsCard::class)
        ->assertSee('Add a photo on the Image step first')
        ->assertDontSee('Generate suggestions');

    suggestionsCard(StudioPlan::factory()->create())->assertSee('Add a photo on the Image step first');
});

it('offers Generate for a photo never written for, reading itself again only while the request is on its way', function (Closure $arrange, string $see, bool $polls) {
    $plan = StudioPlan::factory()->withImage()->create();
    $arrange($plan);

    $card = suggestionsCard($plan)->assertSee($see);

    $polls ? $card->assertSeeHtml('wire:poll.3s.visible') : $card->assertDontSeeHtml('wire:poll');
})->with([
    'never asked' => [fn () => null, 'Generate suggestions', false],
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
        ->assertSee('Try again')
        ->assertDontSeeHtml('wire:poll');
});

it('says texts are not configured, and offers nothing to send', function () {
    configureStudioImageAnalysis(['api_key' => null]);

    suggestionsCard(studioPlanWithFinishedAnalysis())
        ->assertSee('Text suggestions are not configured.')
        ->assertDontSee('Generate suggestions');
});

it('offers no tone and no author\'s voice: the post is written from its photo alone', function () {
    $author = studioPersonaWithProfile([], ['display_name' => 'Deadpan Dora']);

    suggestionsCard(studioPlanWithFinishedAnalysis(['author_user_id' => $author->id]))
        ->assertDontSee('Tone of new variants')
        ->assertDontSee('Author’s voice')
        ->assertDontSee('Deadpan Dora')
        ->assertSee('Generate suggestions');
});

it('writes the post from its photo again on Generate — the analysis with it — polling while it runs, the options before still usable, the draft untouched', function () {
    [$plan, $batch] = writtenStudioPlan(['title' => 'Saved title']);
    $attempt = $plan->imageAnalysis()->first()->attempt_id;

    $card = suggestionsCard($plan)
        ->assertSee('Write again')
        ->call('generate')
        ->assertNotDispatched('rg-admin-toast')
        ->assertSee('Set 1 · new options on their way')
        ->assertSee('Beach zoomies, level expert')
        ->assertSeeHtml('wire:poll.3s.visible')
        ->call('useTitle', $batch->id, 0)
        ->assertDispatched('use-studio-suggestion', field: 'title', text: 'Beach zoomies, level expert');

    $analysis = $plan->imageAnalysis()->first();

    expect($analysis->status)->toBe(StudioImageAnalysisStatus::Queued)
        ->and($analysis->attempt_id)->not->toBe($attempt);
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 1);
    Http::assertNothingSent();

    $analysis->forceFill(['status' => StudioImageAnalysisStatus::Running, 'started_at' => now()])->save();
    $card->call('$refresh')->assertSee('Set 1 · new options on their way');

    expect($plan->fresh()->only(['title', 'lock_version']))->toBe(['title' => 'Saved title', 'lock_version' => 1]);
});

it('shows the titles and descriptions the request wrote with the analysis, polling no more', function () {
    $plan = studioPlanWithStoredPhoto();
    $card = suggestionsCard($plan)->call('generate');
    Http::fake(['api.openai.com/*' => Http::response(studioImageDescriptionBody())]);
    runStudioImageAnalysisJob(StudioPlanImageAnalysis::query()->sole());

    $card->call('$refresh')
        ->assertSee('Context')
        ->assertSee('A brown dog runs across a sandy beach towards the sea.')
        ->assertSee('10 Titles')
        ->assertSee('3 Descriptions')
        ->assertSee('Set 1')
        ->assertSeeInOrder(StudioPlanTextGenerationFactory::titles())
        ->assertSeeInOrder(array_slice(StudioPlanTextGenerationFactory::descriptions(), 0, 3))
        ->assertSee('Write again')
        ->assertDontSeeHtml('wire:poll');

    expect(substr_count($card->html(), 'Use this title'))->toBe(10)
        ->and(substr_count($card->html(), 'Use this description'))->toBe(3);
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
        ->assertSee('New options weren’t written: OpenAI is limiting requests right now. Try again in a few minutes. The options below are still the photo’s.')
        ->assertSee('Try again')
        ->assertSee('Beach zoomies, level expert')
        ->assertDontSeeHtml('wire:poll')
        ->call('useTitle', $batch->id, 0)
        ->assertDispatched('use-studio-suggestion', field: 'title', text: 'Beach zoomies, level expert');

    $card->call('generate')->assertSee('Set 1 · new options on their way');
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

it('says when a request wrote no description at all: most posts have none', function () {
    $plan = studioPlanWithFinishedAnalysis();
    StudioPlanTextGeneration::factory()->forPlan($plan)->completed(null, [])->create();

    suggestionsCard($plan)->assertSee('No descriptions this time: most posts have none.');
});

it('puts a used title in the draft, unsaved, and leaves the description as it is', function () {
    [$plan, $batch] = writtenStudioPlan(['title' => 'Saved title', 'description' => 'Saved description']);

    suggestionsCard($plan)
        ->call('useTitle', $batch->id, 2)
        ->assertDispatched('use-studio-suggestion', field: 'title', text: 'Nobody told him it was cloudy');

    $editor = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->call('goToStep', 'post')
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

    expect($html)->toContain('rg-admin-studio__step');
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

it('offers nothing to send for a plan past its Draft, showing its batches', function () {
    [$plan] = writtenStudioPlan();
    $plan->forceFill(['status' => StudioPlanStatus::Approved])->save();

    suggestionsCard($plan)
        ->assertSee('Beach zoomies, level expert')
        ->assertDontSee('Use this title')
        ->assertDontSee('Write again');
});

it('sends nothing for a draft deleted or a photo changed after the card was drawn', function (Closure $change, string $message) {
    $plan = studioPlanWithFinishedAnalysis();
    $card = suggestionsCard($plan);
    $change($plan);

    $card->call('generate')->assertDispatched('rg-admin-toast', message: $message, tone: 'error');
    Queue::assertNothingPushed();
})->with([
    'deleted' => [fn (StudioPlan $plan) => StudioPlan::query()->whereKey($plan->id)->delete(), 'This draft was deleted, so nothing was sent.'],
    'closed' => [fn (StudioPlan $plan) => $plan->forceFill(['status' => StudioPlanStatus::Approved])->save(), 'This plan is no longer a draft, so nothing was sent.'],
    'a new photo' => [fn (StudioPlan $plan) => $plan->forceFill(['image_asset_id' => MediaAsset::factory()->postImage()->create()->id])->save(), 'The photo was changed meanwhile, so nothing was sent. Reload the draft to write texts for the photo it has now.'],
]);

it('draws the card on a new publication too, with nothing to write from yet', function () {
    Livewire::test(CreateStudioPlan::class)
        ->call('goToStep', 'post')
        ->assertSeeLivewire(StudioPlanTextSuggestionsCard::class)
        ->assertSee('Final texts');
});

it('is for administrators who may manage plans only — drawn, polled or clicked', function () {
    $plan = studioPlanWithFinishedAnalysis();

    Livewire::actingAs(User::factory()->moderator()->create())
        ->test(StudioPlanTextSuggestionsCard::class, ['planId' => $plan->id, 'imageAssetId' => $plan->image_asset_id])
        ->assertForbidden();

    $this->actingAs($this->admin);
    $card = suggestionsCard($plan);
    $this->admin->forceFill(['role' => 'user'])->save();

    $card->call('generate')->assertForbidden();
    Queue::assertNothingPushed();
});

it('keeps which plan and which photo it is about out of the browser\'s reach', function () {
    suggestionsCard(studioPlanWithFinishedAnalysis())->set('imageAssetId', 999);
})->throws(CannotUpdateLockedPropertyException::class);

it('asks once the editor has saved the draft for it, and only for its own plan', function () {
    $plan = studioPlanWithFinishedAnalysis();
    $card = suggestionsCard($plan);

    $card->dispatch(StudioPlanTextSuggestionsCard::GENERATE_EVENT, planId: $plan->id + 1);

    Queue::assertNothingPushed();

    $card->dispatch(StudioPlanTextSuggestionsCard::GENERATE_EVENT, planId: $plan->id)
        ->assertSee('Waiting for the post’s texts…');

    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 1);
});

it('opens the editor a save on the new publication’s page makes, and asks there when Generate suggestions asked for the save — once', function () {
    $page = Livewire::test(CreateStudioPlan::class)
        ->upload('photo', [UploadedFile::fake()->image('a.jpg', 50, 50)])
        ->call('goToStep', 'post')
        ->dispatch('save-studio-plan', then: 'suggest');
    $plan = StudioPlan::query()->sole();

    $page->assertRedirect(EditStudioPlan::getUrl(['record' => $plan->id]));
    expect(session(CreateStudioPlan::RESUME))->toMatchArray(['plan' => $plan->id, 'step' => 'post', 'generate' => false, 'suggest' => true]);

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->assertSet('step', 'post')
        ->assertDispatched(StudioPlanTextSuggestionsCard::GENERATE_EVENT, planId: $plan->id);

    session()->forget(CreateStudioPlan::RESUME);
    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->assertNotDispatched(StudioPlanTextSuggestionsCard::GENERATE_EVENT);
});
