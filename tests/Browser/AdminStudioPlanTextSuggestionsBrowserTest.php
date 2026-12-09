<?php

use App\Jobs\Studio\AnalyzeStudioPlanImageJob;
use App\Models\StudioPlan;
use App\Models\StudioPlanImageAnalysis;
use App\Models\User;
use Database\Factories\StudioPlanTextGenerationFactory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;

/**
 * The post's title and description options on the publication editor's
 * Post step, in a real browser: Generate asks for the photo's one request —
 * its analysis and the options together — the card alone reads itself again
 * until the worker's texts are there and then stops, and choosing a title
 * or a description puts it in the final field as typing would: unsaved,
 * counted as unsaved changes, editable, and kept only by Save draft.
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

/** Chooses the option at this place in this list. */
function useSuggestion(mixed $page, string $kind, int $index): void
{
    $page->script("document.querySelectorAll('[data-suggestion-list=\"{$kind}\"] .rg-admin-studio__suggestion')[{$index}].click()");
}

/** The Context card's Generate button. */
function suggestionsGenerateButton(): string
{
    return "[...document.querySelectorAll('.rg-admin-studio__context .rg-admin-button')].find((button) => /Generate|Write again|Try again/.test(button.textContent))";
}

it('writes the post from its photo on Generate, polls until it is written, and puts the texts used in the draft, unsaved', function () {
    $plan = studioPlanWithStoredPhoto(['title' => 'A harbour', 'description' => null]);
    $page = visitAdminEditor("/admin/studio-plans/{$plan->id}/edit");

    $page->click('.rg-admin-studio__footer .rg-admin-button--primary');
    waitForScript($page, "document.querySelector('.rg-admin-studio__position').textContent.trim()", 'Step 2 of 4 · Post · Titles & texts');
    waitForScript($page, "document.querySelector('[data-suggestions]')?.dataset.suggestions", 'none');

    expect($page->script("document.querySelectorAll('.rg-admin-studio__texts .rg-admin-studio__tone').length"))->toBe(0)
        ->and($page->script("document.querySelector('[data-suggestions]').hasAttribute('wire:poll.3s.visible')"))->toBeFalse();

    $page->script(suggestionsGenerateButton().'.click()');
    waitForScript($page, "document.querySelector('[data-suggestions]')?.dataset.suggestions", 'queued');

    expect($page->script("document.querySelector('[data-suggestions]').hasAttribute('wire:poll.3s.visible')"))->toBeTrue()
        ->and($page->script(suggestionsGenerateButton().'.disabled'))->toBeTrue()
        ->and($page->script("document.querySelectorAll('[data-suggestion-list] .rg-admin-studio__suggestion-waiting').length"))->toBe(2)
        ->and(adminEditorTopBar($page))->toBe(['unsaved' => false, 'discard' => false, 'save' => false]);

    // A worker takes the job meanwhile.
    Http::fake(['api.openai.com/*' => Http::response(studioImageDescriptionBody())]);
    runStudioImageAnalysisJob(StudioPlanImageAnalysis::query()->sole());

    waitForScript($page, "document.querySelector('[data-suggestions]')?.dataset.suggestions", 'completed', 10.0);

    expect($page->script(suggestionTexts('titles')))->toBe(StudioPlanTextGenerationFactory::titles())
        ->and($page->script(suggestionTexts('descriptions')))->toBe(array_slice(StudioPlanTextGenerationFactory::descriptions(), 0, 3))
        ->and($page->script("document.querySelector('[data-suggestions]').hasAttribute('wire:poll.3s.visible')"))->toBeFalse()
        ->and($page->script(suggestionsGenerateButton().'.textContent.trim()'))->toBe('Write again');

    // A title chosen: in the field, marked in use, one unsaved change, nothing saved.
    useSuggestion($page, 'titles', 2);
    waitForScript($page, "document.getElementById('rg-admin-studio-title').value", 'Nobody told him it was cloudy');
    waitForScript($page, "document.querySelector('.rg-admin-topbar__unsaved').textContent.trim()", '1 unsaved change');

    expect($page->script("document.querySelectorAll('[data-suggestion-list=\"titles\"] .rg-admin-studio__suggestion--used').length"))->toBe(1)
        ->and($plan->fresh()->title)->toBe('A harbour');

    // A description chosen, then edited by hand like any field.
    useSuggestion($page, 'descriptions', 2);
    waitForScript($page, "document.getElementById('rg-admin-studio-description').value", 'The red collar is the only thing keeping up with him.');
    waitForScript($page, "document.querySelector('.rg-admin-topbar__unsaved').textContent.trim()", '2 unsaved changes');
    $page->script("(() => { const field = document.getElementById('rg-admin-studio-description'); field.value += ' Edited.'; field.dispatchEvent(new Event('input', { bubbles: true })) })()");

    expect($plan->fresh()->description)->toBeNull();

    $page->click('.rg-admin-topbar__editor .rg-admin-button--primary');
    waitForScript($page, "document.querySelector('.rg-admin-toast .rg-admin-toast__text')?.textContent.trim()", 'Draft saved');
    waitForScript($page, "getComputedStyle(document.querySelector('.rg-admin-topbar__unsaved')).display === 'none'");

    expect($plan->fresh()->only(['title', 'description']))->toBe(['title' => 'Nobody told him it was cloudy', 'description' => 'The red collar is the only thing keeping up with him. Edited.'])
        ->and(adminEditorTopBar($page))->toBe(['unsaved' => false, 'discard' => false, 'save' => false]);
    // Save draft asked for no new request.
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 1);
});

it('asks for a photo first on a draft without one, offering nothing to send', function () {
    $plan = StudioPlan::factory()->create();
    $page = visitAdminEditor("/admin/studio-plans/{$plan->id}/edit");

    $page->click('.rg-admin-studio__footer .rg-admin-button--primary');
    waitForScript($page, "document.querySelector('[data-suggestions]')?.dataset.suggestions", 'no_image');

    expect($page->script("document.querySelector('[data-suggestions]').textContent"))->toContain('Add a photo on the Image step first')
        ->and($page->script(suggestionsGenerateButton()))->toBeNull();
});
