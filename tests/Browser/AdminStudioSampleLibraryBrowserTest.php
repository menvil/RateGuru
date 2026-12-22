<?php

use App\Models\StudioSample;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;

/**
 * Content Studio's sample library in a real browser: text pasted into Add
 * samples, read by the model — faked — into an import, reviewed in its drawer
 * and saved or discarded from the confirmation over it, the page scrolling
 * again once both have gone.
 *
 * The text is pasted, not uploaded: the browser test server hands the
 * application no uploaded files. The import's job runs at once, on the
 * queue the tests run.
 */
beforeEach(function () {
    Storage::fake('local');
    Http::preventStrayRequests();
    configureStudioImageAnalysis();
    actingAs(User::factory()->admin()->create());

    // Enough of a library for the page to be taller than the window.
    StudioSample::factory()->count(30)->create();
});

/** Clicks the button of the page under $within that shows this text, as a person would. */
function sampleLibraryClick(mixed $page, string $within, string $label): void
{
    $page->script('(() => { const button = [...document.querySelectorAll('.json_encode("{$within} button").')].find((button) => button.textContent.trim() === '.json_encode($label).'); button.scrollIntoView({ block: "center" }); button.click() })()');
}

/** Pastes two comments into Add samples and reads them, then opens the import's review once the model has read it. */
function sampleLibraryReviewPasted(mixed $page): void
{
    Http::fake(['api.openai.com/*' => Http::response(studioSamplesBody([answeredSample('so true'), answeredSample('lovely light')]))]);

    sampleLibraryClick($page, '.rg-admin-topbar', 'Add samples');
    waitForScript($page, "!! document.activeElement?.closest('#rg-admin-studio-samples-add')");
    expect($page->script(adminPageScrollLocked()))->toBeTrue();

    $page->type('#rg-admin-studio-samples-pasted', "so true\nlovely light");
    sampleLibraryClick($page, '#rg-admin-studio-samples-add', 'Read');

    // Read, and the drawer closed by the answer: the import waits for review.
    waitForScript($page, "!! document.querySelector('[data-testid^=\"studio-sample-import-\"] [wire\\\\:click^=\"review(\"]') && ! document.getElementById('rg-admin-studio-samples-add')");
    assertAdminPageScrolls($page);

    $page->script("document.querySelector('[data-testid^=\"studio-sample-import-\"] [wire\\\\:click^=\"review(\"]').click()");
    waitForScript($page, "!! document.activeElement?.closest('#rg-admin-studio-samples-review')");
    expect($page->script(adminPageScrollLocked()))->toBeTrue();
}

it('scrolls the page again once samples read from pasted text were saved or discarded from their review', function (string $decision, string $confirm, string $toast) {
    $page = visitAdminEditor('/admin/studio-samples');
    assertAdminPageScrolls($page);
    sampleLibraryReviewPasted($page);

    sampleLibraryClick($page, '#rg-admin-studio-samples-review .rg-admin-drawer__footer', $decision);
    waitForScript($page, "!! document.activeElement?.closest('.rg-admin-dialog')");
    expect($page->script(adminPageScrollLocked()))->toBeTrue();

    // The confirmation over the drawer: both go with the one answer to it.
    sampleLibraryClick($page, '.rg-admin-dialog', $confirm);
    waitForScript($page, "[...document.querySelectorAll('.rg-admin-toast-stack .rg-admin-toast__text')].some((toast) => toast.textContent.trim() === ".json_encode($toast).')');
    waitForScript($page, "document.querySelectorAll('.rg-admin-dialog-layer, .rg-admin-drawer-layer').length === 0");

    assertAdminPageScrolls($page);
    // Heard again, too: neither trap left the page behind hidden from assistive technology.
    expect($page->script("['.rg-admin-topbar', '.rg-admin-samples'].every((part) => document.querySelector(part).closest('[aria-hidden=\"true\"]') === null)"))->toBeTrue();
})->with([
    'saved' => ['Save to library (2)', 'Save to library', '2 samples added to the library'],
    'discarded' => ['Discard', 'Discard import', 'Import discarded. Nothing of it was added to the library.'],
]);

it('keeps the page still under the review when the confirmation over it is dismissed, and scrolls once the review is cancelled', function () {
    $page = visitAdminEditor('/admin/studio-samples');
    sampleLibraryReviewPasted($page);

    sampleLibraryClick($page, '#rg-admin-studio-samples-review .rg-admin-drawer__footer', 'Save to library (2)');
    waitForScript($page, "!! document.activeElement?.closest('.rg-admin-dialog')");

    sampleLibraryClick($page, '.rg-admin-dialog', 'Keep reviewing');
    waitForScript($page, "! document.querySelector('.rg-admin-dialog-layer') && !! document.activeElement?.closest('#rg-admin-studio-samples-review')");
    expect($page->script(adminPageScrollLocked()))->toBeTrue();

    sampleLibraryClick($page, '#rg-admin-studio-samples-review .rg-admin-drawer__footer', 'Cancel');
    waitForScript($page, "document.querySelectorAll('.rg-admin-dialog-layer, .rg-admin-drawer-layer').length === 0");

    assertAdminPageScrolls($page);
});
