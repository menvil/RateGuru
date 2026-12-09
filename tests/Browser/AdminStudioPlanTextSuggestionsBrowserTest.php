<?php

use App\Jobs\Studio\AnalyzeStudioPlanImageJob;
use App\Jobs\Studio\GenerateStudioDiscussionJob;
use App\Models\StudioPlan;
use App\Models\StudioPlanImageAnalysis;
use App\Models\User;
use Database\Factories\StudioPlanTextGenerationFactory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;

/**
 * Generate post and the post's title and description options on the
 * publication editor's Post step, in a real browser: Generate post asks for
 * the media's one request — its analysis and the options together — the card
 * alone reads itself again until the worker's texts are there, and then has
 * the thread asked for, written for the saved title; choosing a title or a
 * description — No description first, in use while there is none — puts it
 * in the final field as typing would: unsaved, counted as unsaved changes,
 * editable, and kept only by Save draft.
 *
 * The job runs in the test, as a worker would, with OpenAI faked.
 */
beforeEach(function () {
    Storage::fake('public');
    Queue::fake();
    Http::preventStrayRequests();
    configureStudioImageAnalysis();
    actingAs(User::factory()->admin()->create());
});

/** The texts of the options in this list, in order, without what a screen reader hears before each. */
function suggestionTexts(string $kind): string
{
    return "[...document.querySelectorAll('[data-suggestion-list=\"{$kind}\"] .rg-admin-studio__suggestion-text')].map((text) => text.lastChild.textContent.trim())";
}

/** The Generate post button. */
function suggestionsGenerateButton(): string
{
    return "document.querySelector('[data-testid=\"studio-generate-post\"]')";
}

it('writes the post from its media on Generate post, polls until it is written, asks for the thread, and puts the texts used in the draft, unsaved', function () {
    [studioPersonaWithProfile(), studioPersonaWithProfile(), studioPersonaWithProfile()];
    $plan = studioPlanWithStoredPhoto(['title' => 'A harbour', 'description' => null]);
    $page = visitAdminEditor("/admin/studio-plans/{$plan->id}/edit");

    waitForScript($page, "document.querySelector('.rg-admin-studio__position').textContent.trim()", 'Step 1 of 3 · Post · Media & texts');
    waitForScript($page, "document.querySelector('[data-suggestions]')?.dataset.suggestions", 'none');

    expect($page->script("document.querySelectorAll('.rg-admin-studio__post-text .rg-admin-studio__tone').length"))->toBe(0)
        ->and($page->script("document.querySelector('[data-suggestions]').hasAttribute('wire:poll.3s')"))->toBeFalse()
        ->and($page->script(suggestionsGenerateButton().'.textContent.trim()'))->toBe('Generate post');

    $page->script(suggestionsGenerateButton().'.click()');
    waitForScript($page, "document.querySelector('[data-suggestions]')?.dataset.suggestions", 'queued');

    expect($page->script("document.querySelector('[data-suggestions]').hasAttribute('wire:poll.3s')"))->toBeTrue()
        ->and($page->script(suggestionsGenerateButton().'.disabled'))->toBeTrue()
        ->and($page->script("document.querySelectorAll('[data-suggestion-list] .rg-admin-studio__suggestion-waiting').length"))->toBe(2)
        ->and(adminEditorTopBar($page))->toBe(['unsaved' => false, 'discard' => false, 'save' => false]);

    // A worker takes the job meanwhile.
    Http::fake(['api.openai.com/*' => Http::response(studioImageDescriptionBody())]);
    runStudioImageAnalysisJob(StudioPlanImageAnalysis::query()->sole());

    waitForScript($page, "document.querySelector('[data-suggestions]')?.dataset.suggestions", 'completed', 10.0);

    // Written: the thread is asked for, for the saved title, and nothing of the draft changed for it.
    waitForScript($page, "document.querySelector('[data-suggestions]')?.dataset.thread", 'writing', 10.0);
    Queue::assertPushed(GenerateStudioDiscussionJob::class, 1);

    expect($page->script(suggestionTexts('titles')))->toBe(StudioPlanTextGenerationFactory::titles())
        ->and($page->script(suggestionTexts('descriptions')))->toBe(['No description', ...array_slice(StudioPlanTextGenerationFactory::descriptions(), 0, 3)])
        ->and($page->script("document.querySelectorAll('[data-suggestion-list=\"descriptions\"] .rg-admin-studio__suggestion--used').length"))->toBe(1)
        ->and($page->script(suggestionsGenerateButton().'.textContent.trim()'))->toBe('Generate post again')
        ->and($plan->fresh()->title)->toBe('A harbour');

    // A title chosen: in the field, marked in use, one unsaved change, nothing saved.
    useSuggestion($page, 'titles', 2);
    waitForScript($page, "document.getElementById('rg-admin-studio-title').value", 'Nobody told him it was cloudy');
    waitForScript($page, "document.querySelector('.rg-admin-topbar__unsaved').textContent.trim()", '1 unsaved change');

    expect($page->script("document.querySelectorAll('[data-suggestion-list=\"titles\"] .rg-admin-studio__suggestion--used').length"))->toBe(1)
        ->and($plan->fresh()->title)->toBe('A harbour');

    // A description chosen, then edited by hand like any field.
    useSuggestion($page, 'descriptions', 3);
    waitForScript($page, "document.getElementById('rg-admin-studio-description').value", 'The red collar is the only thing keeping up with him.');
    waitForScript($page, "document.querySelector('.rg-admin-topbar__unsaved').textContent.trim()", '2 unsaved changes');
    $page->script("(() => { const field = document.getElementById('rg-admin-studio-description'); field.value += ' Edited.'; field.dispatchEvent(new Event('input', { bubbles: true })) })()");

    expect($plan->fresh()->description)->toBeNull();

    $page->click('.rg-admin-topbar__editor .rg-admin-button--primary');
    waitForScript($page, "[...document.querySelectorAll('.rg-admin-toast .rg-admin-toast__text')].some((toast) => toast.textContent.trim() === 'Draft saved')");
    waitForScript($page, "getComputedStyle(document.querySelector('.rg-admin-topbar__unsaved')).display === 'none'");

    expect($plan->fresh()->only(['title', 'description']))->toBe(['title' => 'Nobody told him it was cloudy', 'description' => 'The red collar is the only thing keeping up with him. Edited.'])
        ->and(adminEditorTopBar($page))->toBe(['unsaved' => false, 'discard' => false, 'save' => false]);
    // Save draft asked for no new request.
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 1);
});

it('asks for a photo first on a draft without one, offering nothing to send', function () {
    $plan = StudioPlan::factory()->create();
    $page = visitAdminEditor("/admin/studio-plans/{$plan->id}/edit");

    waitForScript($page, "document.querySelector('[data-suggestions]')?.dataset.suggestions", 'no_image');

    // Said under the Post text card's header, where Generate post would be.
    expect($page->script("document.getElementById('rg-admin-studio-post-progress').textContent"))->toContain('Add a photo or video above first')
        ->and($page->script(suggestionsGenerateButton()))->toBeNull();
});

it('joins a request of the options alone already on its way when Generate post is clicked, paying for no second one', function () {
    $plan = studioPlanWithStoredPhoto(['title' => 'A harbour']);
    StudioPlanImageAnalysis::factory()->forPlan($plan)->running()->create();
    $page = visitAdminEditor("/admin/studio-plans/{$plan->id}/edit");

    waitForScript($page, "document.querySelector('[data-suggestions]')?.dataset.suggestions", 'running');

    // On its way, but not this card's own: Generate post stays on, to join it.
    expect($page->script(suggestionsGenerateButton().'.disabled'))->toBeFalse();

    $page->script(suggestionsGenerateButton().'.click()');

    // Now waiting for it to ask for the thread: off, and no second request was sent.
    waitForScript($page, suggestionsGenerateButton().'.disabled', true, 10.0);
    Queue::assertNothingPushed();
});

it('waits as the first post did while Generate post writes it again — placeholders, the analysis line, the final fields held — and gives the options back when it fails, new ones when it lands', function () {
    [studioPersonaWithProfile(), studioPersonaWithProfile(), studioPersonaWithProfile()];
    $plan = studioPlanWithStoredPhoto(['title' => 'A harbour', 'description' => null]);
    Http::fake(['api.openai.com/*' => Http::response(studioImageDescriptionBody())]);
    runStudioImageAnalysisJob(requestStudioImageAnalysis(auth()->user(), $plan));
    $page = visitAdminEditor("/admin/studio-plans/{$plan->id}/edit");
    $shown = <<<'JS'
        (() => ({
            options: document.querySelectorAll('[data-suggestion-list] .rg-admin-studio__suggestion--choosable').length,
            placeholders: document.querySelectorAll('[data-suggestion-list] .rg-admin-studio__suggestion-waiting').length,
            busy: document.querySelector('[data-suggestion-list="titles"]').getAttribute('aria-busy'),
            analysis: document.querySelector('[data-testid="studio-analysis-state"]').innerText.trim(),
            titleReadOnly: document.getElementById('rg-admin-studio-title').readOnly,
            descriptionReadOnly: document.getElementById('rg-admin-studio-description').readOnly,
            dimmed: document.querySelector('[data-testid="studio-final-title"]').classList.contains('rg-admin-studio__final--writing'),
        }))()
    JS;
    $meta = "document.querySelector('[data-suggestion-list=\"titles\"] .rg-admin-studio__suggestion-meta').textContent.trim()";

    waitForScript($page, "document.querySelector('[data-suggestions]')?.dataset.suggestions", 'completed');
    ['options' => $options, 'analysis' => $done] = $page->script($shown);
    expect($page->script($shown))->toMatchArray(['options' => $options, 'placeholders' => 0, 'busy' => 'false', 'titleReadOnly' => false, 'descriptionReadOnly' => false, 'dimmed' => false])
        ->and($options)->toBeGreaterThan(1)
        ->and($done)->not->toBe('Waiting for analysis…');

    // Generate post again: as the first time — the lists over placeholders, the analysis waiting, the final fields held.
    $page->script(suggestionsGenerateButton().'.click()');
    waitForScript($page, "document.querySelector('[data-suggestions]')?.dataset.suggestions", 'queued');
    waitForScript($page, "document.querySelector('[data-testid=\"studio-analysis-state\"]').innerText.trim()", 'Waiting for analysis…');

    expect($page->script($shown))->toBe(['options' => 0, 'placeholders' => 2, 'busy' => 'true', 'analysis' => 'Waiting for analysis…', 'titleReadOnly' => true, 'descriptionReadOnly' => true, 'dimmed' => true])
        ->and($page->script($meta))->toBe('Waiting for the post’s texts…');

    // It fails: the options before come back, usable, with why.
    StudioPlanImageAnalysis::query()->update(['status' => 'failed', 'error_code' => 'rate_limited', 'finished_at' => now()]);
    waitForScript($page, "document.querySelector('[data-suggestions]')?.dataset.suggestions", 'failed', 10.0);
    waitForScript($page, "document.getElementById('rg-admin-studio-title').readOnly", false, 10.0);

    expect($page->script($shown))->toMatchArray(['options' => $options, 'placeholders' => 0, 'busy' => 'false', 'titleReadOnly' => false, 'descriptionReadOnly' => false, 'dimmed' => false])
        ->and($page->script($meta))->toEndWith('new options weren’t written')
        ->and($page->script("document.querySelector('[data-testid=\"studio-post-progress\"]').textContent"))->toContain('New options weren’t written');

    // Asked again, it lands: the new options take the place of the ones before.
    $page->script(suggestionsGenerateButton().'.click()');
    waitForScript($page, "document.querySelector('[data-suggestions]')?.dataset.suggestions", 'queued');
    expect($page->script($shown))->toMatchArray(['options' => 0, 'placeholders' => 2, 'titleReadOnly' => true]);

    runStudioImageAnalysisJob(StudioPlanImageAnalysis::query()->sole());
    waitForScript($page, "document.querySelector('[data-suggestions]')?.dataset.suggestions", 'completed', 10.0);
    waitForScript($page, "document.getElementById('rg-admin-studio-title').readOnly", false, 10.0);
    waitForScript($page, "document.querySelector('[data-testid=\"studio-analysis-state\"]').innerText.trim()", $done, 10.0);

    expect($page->script($shown))->toMatchArray(['options' => $options, 'placeholders' => 0, 'busy' => 'false', 'dimmed' => false])
        ->and($page->script($meta))->toStartWith('Set 2');
});
