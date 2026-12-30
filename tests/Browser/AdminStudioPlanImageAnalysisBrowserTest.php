<?php

use App\Models\StudioPlan;
use App\Models\StudioPlanImageAnalysis;
use App\Models\User;
use App\Support\Import\ImportHttpTransport;
use App\Support\Import\ImportTransportResponse;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;

/**
 * The publication editor's Post step, its media, in a real browser: a link pasted is
 * imported on its own once typing pauses — no Save — the photo is shown
 * with a cross that takes it off in place of the sources, its analysis
 * is asked for at once, and the card alone reads itself again until the
 * worker's result is there and then stops — folded under the media to one
 * line that says so, and opened on request; nothing typed is saved for it, and
 * the Discussion step's Generate tree comes on once it is complete. On a new
 * publication the first photo makes the Draft, and the editor goes on with
 * it.
 *
 * Files from the computer are left out: the browser test server hands the
 * application no uploaded files (see AdminStudioPlansBrowserTest). The link
 * goes through the import pipeline with only the network under it scripted,
 * and the job runs in the test, as a worker would, with OpenAI faked.
 */
beforeEach(function () {
    Storage::fake('public');
    Queue::fake();
    Http::preventStrayRequests();
    configureStudioImageAnalysis();
    bindFakeHostResolver(['images.rateguru.test' => ['93.184.216.34']]);
    app()->instance(ImportHttpTransport::class, new ScriptedImportHttpTransport([
        new ImportTransportResponse(200, ['content-type' => 'image/jpeg'], jpegMarkerBytes(640, 480)),
    ]));
    actingAs(User::factory()->admin()->create());
});

/** Pastes a link into the Post step's link field — beside the drop zone, no source to switch to — as a person would. */
function pasteImageLink(mixed $page, string $url): void
{
    waitForScript($page, "!! document.getElementById('rg-admin-studio-image-url')");
    $page->script('(() => { const field = document.getElementById("rg-admin-studio-image-url"); field.value = '.json_encode($url).'; field.dispatchEvent(new Event("input", { bubbles: true })) })()');
}

it('imports a pasted link without Save, analyses the photo, and polls until the worker\'s description is there', function () {
    $plan = StudioPlan::factory()->create(['title' => 'A harbour']);
    $page = visitAdminEditor("/admin/studio-plans/{$plan->id}/edit");

    // Configured: the line says the analysis waits for a photo, not that it is off.
    waitForScript($page, "document.querySelector('[data-analysis]')?.dataset.analysis", 'no_image');
    expect($page->script(studioAnalysisLine()))->toBe('The analysis starts as soon as a photo is added.');

    pasteImageLink($page, 'https://images.rateguru.test/harbour.jpg');

    // Imported once typing paused: the photo is the plan's, and its analysis waits for a worker — said on the folded line.
    waitForScript($page, "document.querySelector('[data-analysis]')?.dataset.analysis", 'queued', 10.0);
    waitForScript($page, studioAnalysisLine(), 'Waiting for analysis…');

    $plan->refresh();

    expect($plan->image_asset_id)->not->toBeNull()
        ->and($page->script("document.querySelector('.rg-admin-studio__photo-name')?.textContent.trim()"))->toBe('harbour.jpg')
        // A moderator rates the photo beside its name; a cross over its corner takes it off.
        ->and($page->script("[...document.querySelectorAll('.rg-admin-studio__photo-meta button')].map((button) => button.getAttribute('aria-label') ?? button.textContent.trim())"))->toBe(['Mark SFW', 'Mark NSFW'])
        ->and($page->script("document.querySelector('[data-testid=\"studio-plan-media-remove\"]')?.getAttribute('aria-label')"))->toBe('Remove from draft')
        // The sources give way to the photo.
        ->and($page->script("document.querySelector('.rg-admin-studio__chooser') === null"))->toBeTrue()
        ->and($page->script("document.querySelector('[data-analysis]').hasAttribute('wire:poll.3s')"))->toBeTrue()
        // The photo is not Save: nothing is unsaved, and the texts are as they were.
        ->and(adminEditorTopBar($page))->toBe(['unsaved' => false, 'discard' => false, 'save' => false])
        ->and($plan->only(['title', 'lock_version']))->toBe(['title' => 'A harbour', 'lock_version' => 2]);

    // A worker takes the job meanwhile, with the line under the photo out of sight: it reads itself again all the same.
    $page->script('window.scrollTo(0, 0)');
    expect($page->script("document.querySelector('[data-analysis]').getBoundingClientRect().top > window.innerHeight"))->toBeTrue();

    Http::fake(['api.openai.com/*' => Http::response(studioImageDescriptionBody(['summary' => 'Boats rest in a quiet harbour at dawn.']))]);
    runStudioImageAnalysisJob(StudioPlanImageAnalysis::query()->sole());

    waitForScript($page, "document.querySelector('[data-analysis]')?.dataset.analysis", 'completed', 10.0);

    // Done: the line counts what it found, and the description waits, folded, until it is opened.
    $details = "document.getElementById('rg-admin-studio-analysis-details')";
    $fold = "document.querySelector('[data-testid=\"studio-analysis-fold\"]')";

    expect($page->script(studioAnalysisLine()))->toBe('3 subjects · 1 action · 2 details')
        ->and($page->script("[! {$details}.checkVisibility(), {$fold}.open]"))->toBe([true, false])
        ->and($page->script("document.querySelector('.rg-admin-studio__analysis-sections').textContent"))->toContain('Boats rest in a quiet harbour at dawn.')
        ->and($page->script("document.querySelector('[data-analysis]').hasAttribute('wire:poll.3s')"))->toBeFalse()
        ->and($page->script("[...document.querySelectorAll('.rg-admin-studio__analysis .rg-admin-button')].map((button) => button.textContent.trim())"))->toBe(['Re-run analysis'])
        ->and($page->script("document.querySelector('.rg-admin-studio__analysis .rg-admin-badge')?.textContent.trim()"))->toBe('Done');

    // Opened, everything it has is there — the description and Re-run analysis — and folded again the same way.
    $page->click('[data-testid="studio-analysis-fold"] > summary');
    waitForScript($page, "{$details}.checkVisibility() && {$fold}.open");

    expect($page->script("[...{$details}.querySelectorAll('.rg-admin-button')].filter((button) => button.checkVisibility()).map((button) => button.textContent.trim())"))->toBe(['Re-run analysis'])
        ->and($page->script("{$details}.querySelector('.rg-admin-studio__analysis-sections').checkVisibility()"))->toBeTrue();

    $page->click('[data-testid="studio-analysis-fold"] > summary');
    waitForScript($page, "! {$details}.checkVisibility() && ! {$fold}.open");

    // The cross takes the photo off the draft, and the sources are back for another.
    $page->click('[data-testid="studio-plan-media-remove"]');
    waitForScript($page, "document.querySelector('.rg-admin-studio__chooser')?.offsetParent !== null && document.querySelector('.rg-admin-studio__chooser') !== null", true, 10.0);

    expect($plan->fresh()->image_asset_id)->toBeNull();
});

it('lets the Discussion step generate once the photo\'s analysis is complete, with nothing saved for it', function () {
    configureStudioDiscussionGeneration();
    $plan = StudioPlan::factory()->create(['title' => 'A harbour']);
    $page = visitAdminEditor("/admin/studio-plans/{$plan->id}/edit");
    $generate = "(() => { const strip = document.querySelector('.rg-admin-studio__discussion .rg-admin-studio__generate'); return (strip.querySelector('button').disabled ? 'off' : 'on') + ' · ' + strip.querySelector('.rg-admin-studio__generate-hint > span').textContent.trim() })()";

    pasteImageLink($page, 'https://images.rateguru.test/harbour.jpg');
    waitForScript($page, "document.querySelector('[data-analysis]')?.dataset.analysis", 'queued', 10.0);

    // The Discussion step, drawn with the page, waits for the analysis.
    expect($page->script($generate))->toBe('off · The discussion can be written once the photo’s analysis is complete.');

    // On the Post step, where the media is, a worker finishes the analysis.
    waitForScript($page, "document.querySelector('.rg-admin-studio__position').textContent.trim()", 'Step 1 of 3 · Post · Media & texts');
    Http::fake(['api.openai.com/*' => Http::response(studioImageDescriptionBody(['summary' => 'Boats rest in a quiet harbour at dawn.']))]);
    runStudioImageAnalysisJob(StudioPlanImageAnalysis::query()->sole());

    // On the Discussion step, Generate tree is there without a save.
    $page->script("[...document.querySelectorAll('.rg-admin-studio__step')][1].click()");
    waitForScript($page, "document.querySelector('.rg-admin-studio__position').textContent.trim()", 'Step 2 of 3 · Discussion');
    waitForScript($page, $generate, 'on · One request to OpenAI — a paid call.');

    expect(adminEditorTopBar($page))->toBe(['unsaved' => false, 'discard' => false, 'save' => false]);
});

it('makes the draft for the first photo on a new publication, and goes on with it with what was typed', function () {
    $page = visitAdminEditor('/admin/studio-plans/create');

    // A title typed first, on the Post step, beside where the photo goes.
    waitForScript($page, "document.querySelector('.rg-admin-studio__position').textContent.trim()", 'Step 1 of 3 · Post · Media & texts');
    $page->script("(() => { const field = document.getElementById('rg-admin-studio-title'); field.value = 'Harbour at dawn'; field.dispatchEvent(new Event('input', { bubbles: true })) })()");

    pasteImageLink($page, 'https://images.rateguru.test/harbour.jpg');
    waitForScript($page, "document.querySelector('[data-analysis]')?.dataset.analysis", 'queued', 10.0);

    $plan = StudioPlan::query()->sole();

    // One empty Draft holds the photo; the title is still only typed.
    expect($plan->title)->toBeNull()
        ->and($plan->image_asset_id)->not->toBeNull()
        ->and($page->script("document.querySelector('.rg-admin-topbar__editor .rg-admin-button--primary').textContent.trim()"))->toBe('Save draft')
        ->and($page->script("document.querySelector('.rg-admin-topbar__unsaved').textContent.trim()"))->toBe('1 unsaved change');

    $page->click('.rg-admin-topbar__editor .rg-admin-button--primary');

    waitForScript($page, 'location.pathname', "/admin/studio-plans/{$plan->id}/edit");
    waitForScript($page, "document.querySelector('.rg-admin-toast .rg-admin-toast__text')?.textContent.trim()", 'Harbour at dawn saved');

    expect(StudioPlan::query()->sole())->id->toBe($plan->id)->title->toBe('Harbour at dawn')->image_asset_id->toBe($plan->image_asset_id);
});

it('sends a link with a port on to be imported, rather than call it incomplete', function () {
    $plan = StudioPlan::factory()->create(['title' => 'A harbour']);
    $page = visitAdminEditor("/admin/studio-plans/{$plan->id}/edit");
    waitForScript($page, "document.querySelector('[data-analysis]')?.dataset.analysis", 'no_image');

    pasteImageLink($page, 'https://images.rateguru.test:8443/harbour.jpg');

    // The server has it: imported, or refused by its own rules — not held back in the browser.
    waitForScript($page, "document.querySelector('[data-analysis]')?.dataset.analysis === 'queued' || !! document.querySelector('#rg-admin-studio-image-url[aria-invalid=\"true\"]')", true, 10.0);

    expect($page->script("[...document.querySelectorAll('.rg-admin-hint')].some((hint) => hint.textContent.includes('Paste the full link') && hint.offsetParent !== null)"))->toBeFalse();
});

it('imports a link over plain http by a server\'s bare address, however short its last number', function () {
    $plan = StudioPlan::factory()->create(['title' => 'A harbour']);
    $page = visitAdminEditor("/admin/studio-plans/{$plan->id}/edit");
    waitForScript($page, "document.querySelector('[data-analysis]')?.dataset.analysis", 'no_image');

    pasteImageLink($page, 'http://93.184.216.4/p/harbour.jpg');
    waitForScript($page, "document.querySelector('[data-analysis]')?.dataset.analysis", 'queued', 10.0);

    expect($plan->fresh()->imageAsset->takenFrom())->toBe('http://93.184.216.4/p/harbour.jpg');
});

it('tries a link that failed again when it is pasted again', function () {
    $plan = StudioPlan::factory()->create(['title' => 'A harbour']);
    $page = visitAdminEditor("/admin/studio-plans/{$plan->id}/edit");
    waitForScript($page, "document.querySelector('[data-analysis]')?.dataset.analysis", 'no_image');
    $refused = "!! document.querySelector('#rg-admin-studio-image-url[aria-invalid=\"true\"]')";

    // A host nothing resolves: refused by the server.
    pasteImageLink($page, 'https://nowhere.invalid/harbour.jpg');
    waitForScript($page, $refused, true, 10.0);

    // Cleared and given again: sent again, not answered from what the browser remembers.
    pasteImageLink($page, '');
    pasteImageLink($page, 'https://nowhere.invalid/harbour.jpg');

    // Tried again, and refused again.
    waitForScript($page, $refused, true, 10.0);
});

it('lets the photo go when the server never answers the start of its upload', function () {
    $plan = StudioPlan::factory()->create(['title' => 'A harbour']);
    $page = visitAdminEditor("/admin/studio-plans/{$plan->id}/edit");
    waitForScript($page, "document.querySelector('[data-analysis]')?.dataset.analysis", 'no_image');
    $photo = "Alpine.\$data(document.querySelector('.rg-admin-studio__media'))";

    // A dropped connection: the request asking for the upload's address fails.
    gateLivewireRequests($page);
    $page->script('window.livewireGate.fail = true');
    $page->script("{$photo}.send(new File([new Uint8Array([255, 216, 255])], 'harbour.jpg', { type: 'image/jpeg' }))");

    waitForScript($page, "{$photo}.phase", '');

    expect($page->script("{$photo}.busy"))->toBeFalse();

    // The next photo is not left waiting behind the one that never started: its start is asked for.
    $page->script(<<<'JS'
        (() => {
            const fetch = window.fetch
            window.startsAsked = 0
            window.fetch = function (input, init, ...rest) {
                if (String(init?.body ?? '').includes('_startUpload')) {
                    window.startsAsked++
                }

                return fetch.call(this, input, init, ...rest)
            }
        })()
    JS);
    $page->script('window.livewireGate.fail = false');
    $page->script("{$photo}.send(new File([new Uint8Array([255, 216, 255])], 'harbour.jpg', { type: 'image/jpeg' }))");

    waitForScript($page, 'window.startsAsked', 1);
});

it('sends the same link again once the request importing it failed', function () {
    $plan = StudioPlan::factory()->create(['title' => 'A harbour']);
    $page = visitAdminEditor("/admin/studio-plans/{$plan->id}/edit");
    waitForScript($page, "document.querySelector('[data-analysis]')?.dataset.analysis", 'no_image');

    // The first import request never reaches the server: the connection drops.
    $page->script(<<<'JS'
        (() => {
            const fetch = window.fetch
            window.importRequestsFailed = 0
            window.fetch = function (input, init, ...rest) {
                if (window.importRequestsFailed === 0 && String(init?.body ?? '').includes('importImage')) {
                    window.importRequestsFailed++
                    return Promise.reject(new TypeError('Failed to fetch'))
                }
                return fetch.call(this, input, init, ...rest)
            }
        })()
    JS);

    pasteImageLink($page, 'https://images.rateguru.test/harbour.jpg');
    waitForScript($page, 'window.importRequestsFailed', 1);
    waitForScript($page, "document.querySelector('[data-analysis]')?.dataset.analysis", 'no_image');

    // The same address once more: sent, and imported this time.
    pasteImageLink($page, 'https://images.rateguru.test/harbour.jpg');

    waitForScript($page, "document.querySelector('[data-analysis]')?.dataset.analysis", 'queued', 10.0);
});
