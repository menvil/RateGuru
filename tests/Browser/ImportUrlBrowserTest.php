<?php

use App\Models\User;
use App\Support\Import\ImportHttpTransport;
use App\Support\Import\ImportTransportResponse;
use App\Support\Settings\ProjectSettingsManager;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    app(ProjectSettingsManager::class)->flush();
    actingAs(User::factory()->create());
});

it('shows the drop zone and the link field together, with no tabs', function () {
    visit(route('feed'))
        ->click('[data-testid="open-upload-button"]')
        ->assertVisible('[data-testid="upload-image-dropzone"]')
        ->assertVisible('[data-testid="upload-image-url-input"]')
        ->assertMissing('[data-testid="image-tab-url"]');
});

it('shows a chosen file\'s preview alone, with Remove, which brings the choice of a file or a link back', function () {
    $page = visit(route('feed'))->click('[data-testid="open-upload-button"]');

    // A picture chosen from the device, as the form keeps it in the browser.
    // Only the browser's side: the test server takes no uploaded files.
    $page->script(<<<'JS'
        (() => {
            const files = new DataTransfer();
            files.items.add(new File(['dish'], 'dish.png', { type: 'image/png' }));
            document.querySelector('#image').files = files.files;
            const form = Alpine.$data(document.querySelector('[data-testid="upload-form"]'));
            form.fileName = 'dish.png';
            form.previewUrl = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';
        })()
    JS);
    waitForScript($page, "!! document.querySelector('[data-testid=\"upload-media-preview\"] img')?.checkVisibility()");

    // Its preview alone: neither the drop zone nor the link field is offered beside it.
    expect($page->script("[document.querySelector('[data-testid=\"upload-image-dropzone\"]').checkVisibility(), document.querySelector('[data-testid=\"upload-image-url-input\"]').checkVisibility(), document.querySelector('[data-testid=\"upload-media-remove\"]').checkVisibility()]"))
        ->toBe([false, false, true]);

    $page->click('[data-testid="upload-media-remove"]');

    waitForScript($page, "document.querySelector('[data-testid=\"upload-image-dropzone\"]').checkVisibility() && document.querySelector('[data-testid=\"upload-image-url-input\"]').checkVisibility() && ! document.querySelector('[data-testid=\"upload-media-preview\"]').checkVisibility() && document.querySelector('#image').files.length === 0");
});

it('keeps a typed link\'s field below its preview, the drop zone gone, and its Remove brings the choice back', function () {
    // A video file's link: read without a request, and previewed with no picture for the browser to fetch.
    bindFakeHostResolver(['videos.rateguru.test' => ['93.184.216.40']]);
    $page = visit(route('feed'))
        ->click('[data-testid="open-upload-button"]')
        ->type('[data-testid="upload-image-url-input"]', 'https://videos.rateguru.test/clip.mp4');

    // Read as it is pasted: its preview, with Remove, above the field that can take another link.
    waitForScript($page, "!! document.querySelector('[data-testid=\"upload-link-remove\"]')?.checkVisibility()", true, 10.0);
    expect($page->script("[document.querySelector('[data-testid=\"upload-image-dropzone\"]').checkVisibility(), document.querySelector('[data-testid=\"upload-image-url-input\"]').checkVisibility()]"))
        ->toBe([false, true]);

    $page->click('[data-testid="upload-link-remove"]');

    waitForScript($page, "document.querySelector('[data-testid=\"upload-image-dropzone\"]').checkVisibility() && document.querySelector('[data-testid=\"upload-image-url-input\"]').value === '' && ! document.querySelector('[data-testid=\"upload-link-preview\"]')?.checkVisibility()");
});

it('offers a cross in the link field when the link could not be read, which brings the choice back', function () {
    // A host that is nowhere: the link is refused at once, and there is no preview to remove.
    bindFakeHostResolver([]);
    $page = visit(route('feed'))
        ->click('[data-testid="open-upload-button"]')
        ->type('[data-testid="upload-image-url-input"]', 'https://nowhere.rateguru.test/clip.mp4');

    waitForScript($page, "document.querySelector('[data-testid=\"field-error-image-url\"]').textContent.trim() !== ''", true, 10.0);
    expect($page->script("[document.querySelector('[data-testid=\"upload-link-clear\"]').checkVisibility(), document.querySelector('[data-testid=\"upload-image-dropzone\"]').checkVisibility()]"))
        ->toBe([true, false]);

    $page->click('[data-testid="upload-link-clear"]');

    waitForScript($page, "document.querySelector('[data-testid=\"upload-image-dropzone\"]').checkVisibility() && document.querySelector('[data-testid=\"upload-image-url-input\"]').value === '' && document.querySelector('[data-testid=\"field-error-image-url\"]').textContent.trim() === ''");
});

it('holds Create post back while the chosen file is still uploading', function () {
    $page = visit(route('feed'))->click('[data-testid="open-upload-button"]');
    $disabled = "document.querySelector('[data-testid=\"upload-submit\"]').disabled";

    // Ready once the form has settled: any request of the form's, the one opening it too, holds the button back while it runs.
    waitForScript($page, $disabled, false);

    // On its way, as the form keeps an upload's progress.
    $page->script("Alpine.\$data(document.querySelector('[data-testid=\"upload-form\"]')).uploadProgress = 40");
    waitForScript($page, $disabled, true);

    $page->script("Alpine.\$data(document.querySelector('[data-testid=\"upload-form\"]')).uploadProgress = null");
    waitForScript($page, $disabled, false);

    // A clip whose length is still being read, before its upload starts, holds it back too.
    $page->script("Alpine.\$data(document.querySelector('[data-testid=\"upload-form\"]')).sending = true");
    waitForScript($page, $disabled, true);
});

it('lets a typed link go when a file is chosen', function () {
    $page = visit(route('feed'))
        ->click('[data-testid="open-upload-button"]')
        ->type('[data-testid="upload-image-url-input"]', 'https://images.rateguru.test/dish.jpg');

    // A file chosen after the link, through the input's own change event: the
    // link lets go as the file is picked, before anything is uploaded.
    $page->script(<<<'JS'
        (() => {
            const files = new DataTransfer();
            files.items.add(new File(['dish'], 'dish.png', { type: 'image/png' }));
            const input = document.querySelector('#image');
            input.files = files.files;
            input.dispatchEvent(new Event('change', { bubbles: true }));
        })()
    JS);

    waitForScript($page, "document.querySelector('[data-testid=\"upload-image-url-input\"]').value === ''");
});

it('sends a source link a typed link hides, and shows it with what is wrong', function () {
    bindFakeHostResolver(['images.rateguru.test' => ['93.184.216.34']]);
    app()->instance(ImportHttpTransport::class, new ScriptedImportHttpTransport([
        new ImportTransportResponse(200, ['content-type' => 'image/jpeg'], jpegMarkerBytes(640, 480)),
    ]));

    $page = visit(route('feed'))
        ->click('[data-testid="open-upload-button"]')
        ->type('#title', 'A dish with a wrong source')
        ->type('#source_url', 'not a link')
        ->type('[data-testid="upload-image-url-input"]', 'https://images.rateguru.test/dish.jpg')
        ->click('[data-testid="upload-form"] button[type="submit"]');

    waitForScript($page, "document.querySelector('#source_url').checkVisibility()");
    $page->assertSeeIn('[data-testid="field-error-source-url"]', __('validation.url', ['attribute' => 'source url']));
});
