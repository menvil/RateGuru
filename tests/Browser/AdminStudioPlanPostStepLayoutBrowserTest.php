<?php

use App\Enums\StudioPlanStatus;
use App\Models\StudioPlanImageAnalysis;
use App\Models\StudioPlanTextGeneration;
use App\Models\Tag;
use App\Models\User;
use Database\Factories\StudioPlanTextGenerationFactory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;

/**
 * The Post step's Media & texts tab in a real browser, at a desktop's width,
 * a wide desktop's, a tablet's and a phone's: in the order a post is made —
 * the language beside the author, then the media with what the model sees
 * folded under it on the left and Post text on the right, the screen halved
 * on a desktop and one over the other below it, the media first; in Post text
 * Generate post in its header and the titles over Final title beside the
 * descriptions over Final description where its half or the card is wide
 * enough, each final field level with the other, one pair over the other
 * where it is not — everything one over the other on a phone, nothing wider
 * than the screen and every control a finger can tap. What the options
 * card draws stays in the places the page keeps for it, and the analysis
 * stays open, through the redraws of either; a closed plan's analysis opens
 * though the step's controls are all disabled.
 */
beforeEach(function () {
    Storage::fake('public');
    Queue::fake();
    Http::preventStrayRequests();
    configureStudioImageAnalysis();
    actingAs(User::factory()->admin()->create());
    studioPersonaWithProfile();

    // A chosen tag, its Remove among the controls a phone must be able to tap.
    $this->plan = studioPlanWithStoredPhoto(['title' => 'A harbour', 'tag_ids' => [Tag::factory()->create(['name' => 'Harbour'])->id]]);
    StudioPlanImageAnalysis::factory()->forPlan($this->plan)->completed()->create();
    StudioPlanTextGeneration::factory()->forPlan($this->plan)->completed(null, array_slice(StudioPlanTextGenerationFactory::descriptions(), 0, 3))->create(['language' => $this->plan->language]);
});

/** Where the parts of the Post step are, and what is folded, at the size the page is. */
function studioPostStepLayout(mixed $page): array
{
    return $page->script(<<<'JS'
        (() => {
            const box = (selector) => document.querySelector(selector).getBoundingClientRect()
            const top = (selector) => Math.round(box(selector).top)
            const level = (a, b) => Math.abs(top(a) - top(b)) <= 1
            const rising = (selectors) => selectors.every((selector, index) => index === 0 || top(selectors[index - 1]) < top(selector))
            const details = document.getElementById('rg-admin-studio-analysis-details')

            return {
                order: rising(['[data-testid="studio-post-meta"]', '.rg-admin-studio__media', '#rg-admin-studio-category-trigger'])
                    && rising(['[data-testid="studio-post-meta"]', '[data-testid="studio-post-text"]', '#rg-admin-studio-category-trigger'])
                    && rising(['.rg-admin-studio__media', '.rg-admin-studio__analysis']),
                // The screen halved: the media on the left, the post's text on the right, their tops level.
                mediaBesideText: level('.rg-admin-studio__media', '[data-testid="studio-post-text"]')
                    && box('.rg-admin-studio__media').right <= box('[data-testid="studio-post-text"]').left,
                mediaOverText: box('.rg-admin-studio__media').bottom <= box('[data-testid="studio-post-text"]').top,
                languageBesideAuthor: level('#rg-admin-studio-language-trigger', '.rg-admin-studio__author-trigger'),
                analysisFolded: ! details.checkVisibility() && ! document.querySelector('[data-testid="studio-analysis-fold"]').open,
                generateInHeader: box('[data-testid="studio-generate-post"]').bottom <= box('#rg-admin-studio-post-progress').top,
                titlesThenTheirField: rising(['[data-suggestion-list="titles"]', '#rg-admin-studio-title']),
                descriptionsThenTheirField: rising(['[data-suggestion-list="descriptions"]', '#rg-admin-studio-description']),
                titlesBesideDescriptions: level('[data-suggestion-list="titles"]', '[data-suggestion-list="descriptions"]'),
                finalFieldsLevel: level('#rg-admin-studio-title', '#rg-admin-studio-description'),
                titlesOverDescriptions: rising(['[data-suggestion-list="titles"]', '#rg-admin-studio-title', '[data-suggestion-list="descriptions"]', '#rg-admin-studio-description', '#rg-admin-studio-source-url']),
                overflow: document.documentElement.scrollWidth > window.innerWidth,
            }
        })()
    JS);
}

it('halves the Post step on a desktop, the media left of the post\'s text, the titles over the descriptions in its half', function () {
    $page = visitAdminEditor("/admin/studio-plans/{$this->plan->id}/edit", 1440);
    waitForScript($page, "document.querySelectorAll('[data-suggestion-list] .rg-admin-studio__suggestion').length > 0");

    expect(studioPostStepLayout($page))->toBe([
        'order' => true,
        'mediaBesideText' => true,
        'mediaOverText' => false,
        'languageBesideAuthor' => true,
        'analysisFolded' => true,
        'generateInHeader' => true,
        'titlesThenTheirField' => true,
        'descriptionsThenTheirField' => true,
        'titlesBesideDescriptions' => false,
        'finalFieldsLevel' => false,
        'titlesOverDescriptions' => true,
        'overflow' => false,
    ]);
});

it('puts the titles beside the descriptions in the post\'s half on a wide desktop, and stacks the media over the post\'s text on a tablet', function (int $width, bool $halved) {
    $page = visitAdminEditor("/admin/studio-plans/{$this->plan->id}/edit", $width);
    waitForScript($page, "document.querySelectorAll('[data-suggestion-list] .rg-admin-studio__suggestion').length > 0");

    expect(studioPostStepLayout($page))->toBe([
        'order' => true,
        'mediaBesideText' => $halved,
        'mediaOverText' => ! $halved,
        'languageBesideAuthor' => true,
        'analysisFolded' => true,
        'generateInHeader' => true,
        'titlesThenTheirField' => true,
        'descriptionsThenTheirField' => true,
        'titlesBesideDescriptions' => true,
        'finalFieldsLevel' => true,
        'titlesOverDescriptions' => false,
        'overflow' => false,
    ]);
})->with([
    'a wide desktop' => [1920, true],
    'a tablet' => [1024, false],
]);

it('stacks the Post step on a phone, the titles and their field over the descriptions and theirs, every control a finger\'s tap', function () {
    $page = visitAdminEditor("/admin/studio-plans/{$this->plan->id}/edit", 375, 812);
    waitForScript($page, "document.querySelectorAll('[data-suggestion-list] .rg-admin-studio__suggestion').length > 0");

    expect(studioPostStepLayout($page))->toBe([
        'order' => true,
        'mediaBesideText' => false,
        'mediaOverText' => true,
        'languageBesideAuthor' => false,
        'analysisFolded' => true,
        'generateInHeader' => true,
        'titlesThenTheirField' => true,
        'descriptionsThenTheirField' => true,
        'titlesBesideDescriptions' => false,
        'finalFieldsLevel' => false,
        'titlesOverDescriptions' => true,
        'overflow' => false,
    ]);

    // Opened by keyboard as by a tap: the fold's summary.
    $page->script("document.querySelector('[data-testid=\"studio-analysis-fold\"] > summary').focus()");
    $page->keys(':focus', 'Enter');
    waitForScript($page, "document.getElementById('rg-admin-studio-analysis-details').checkVisibility() && document.querySelector('[data-testid=\"studio-analysis-fold\"]').open");

    expect($page->script('document.documentElement.scrollWidth > window.innerWidth'))->toBeFalse()
        // A field is tapped by its frame, which focuses it wherever it is touched.
        ->and($page->script(<<<'JS'
            [...document.querySelectorAll('.rg-admin-studio__post-texts :is(button, summary, textarea, input:not([type="file"]))')]
                .filter((control) => control.checkVisibility() && (control.closest('.rg-admin-input, .rg-admin-search') ?? control).getBoundingClientRect().height < 40)
                .map((control) => (control.getAttribute('aria-label') ?? control.textContent.trim().replace(/\s+/g, ' ')) || control.id)
        JS))->toBe([])
        // Among them a chosen tag's Remove, a whole tap wide and high.
        ->and($page->script("(({ width, height }) => [width >= 40, height >= 40])(document.querySelector('[aria-label=\"Remove tag Harbour\"]').getBoundingClientRect())"))->toBe([true, true]);
});

it('wraps a boost\'s long post title and author inside the post\'s card on a phone, a short value kept on one line', function () {
    $author = User::factory()->create(['name' => str_repeat('Bartholomew ', 6).'Featherstonehaugh', 'username' => 'bartholomew_featherstonehaugh']);
    $boost = studioBoostOf(memberPublishedPost(attributes: ['title' => str_repeat('Harbour', 17), 'user_id' => $author->id]));
    $page = visitAdminEditor("/admin/studio-plans/{$boost->id}/edit", 375, 812);
    // A boost opens on its Discussion: its Post step's first tab is the post as it is now.
    $page->script("document.querySelectorAll('.rg-admin-studio__step')[0].click()");
    waitForScript($page, "!! document.querySelector('[data-testid=\"studio-boost-post\"] .rg-admin-detail-row__value')?.checkVisibility()");

    expect($page->script(<<<'JS'
        (() => {
            const values = [...document.querySelectorAll('[data-testid="studio-boost-post"] .rg-admin-detail-row__value')]
            const lines = (value) => Math.round(value.getBoundingClientRect().height / parseFloat(getComputedStyle(value).lineHeight))

            return {
                titleLines: lines(values[0]) > 1,
                authorLines: lines(values[1]) > 1,
                votesOnOneLine: lines(values[3]) === 1 && getComputedStyle(values[3]).whiteSpace === 'nowrap',
                overflow: document.documentElement.scrollWidth > window.innerWidth,
            }
        })()
    JS))->toBe(['titleLines' => true, 'authorLines' => true, 'votesOnOneLine' => true, 'overflow' => false]);
});

it('keeps Generate post and the options in their places, and the analysis open, through the redraws of the page and of the options', function () {
    $page = visitAdminEditor("/admin/studio-plans/{$this->plan->id}/edit", 1440);
    waitForScript($page, "document.querySelectorAll('[data-suggestion-list] .rg-admin-studio__suggestion').length > 0");

    // Where each part is drawn: inside the place the page keeps for it.
    $placed = <<<'JS'
        (() => ({
            generate: !! document.querySelector('#rg-admin-studio-post-generate [data-testid="studio-generate-post"]'),
            progress: !! document.querySelector('#rg-admin-studio-post-progress [data-post-part="post"]'),
            titles: document.querySelectorAll('#rg-admin-studio-title-options [data-suggestion-list="titles"] .rg-admin-studio__suggestion').length,
            descriptions: document.querySelectorAll('#rg-admin-studio-description-options [data-suggestion-list="descriptions"] .rg-admin-studio__suggestion').length,
            open: document.querySelector('[data-testid="studio-analysis-fold"]').open,
        }))()
    JS;
    $drawn = ['generate' => true, 'progress' => true, 'titles' => 10, 'descriptions' => 4, 'open' => true];

    $page->click('[data-testid="studio-analysis-fold"] > summary');
    waitForScript($page, "document.querySelector('[data-testid=\"studio-analysis-fold\"]').open");

    // The options draw themselves again, and the page with them: a title chosen lands in the page's field.
    useSuggestion($page, 'titles', 1);
    waitForScript($page, "document.getElementById('rg-admin-studio-title').value", 'Sand, sea and one very fast dog');
    expect($page->script($placed))->toBe($drawn);

    // The page draws itself again on Save draft; the options and the open analysis are left where they were.
    $page->click('.rg-admin-topbar__editor .rg-admin-button--primary');
    waitForScript($page, "[...document.querySelectorAll('.rg-admin-toast .rg-admin-toast__text')].some((toast) => toast.textContent.trim() === 'Draft saved')");

    expect($page->script($placed))->toBe($drawn)
        ->and($this->plan->fresh()->title)->toBe('Sand, sea and one very fast dog');
});

it('opens a closed plan\'s analysis, its description and what the photo is, with every control of the step disabled', function () {
    $this->plan->forceFill(['status' => StudioPlanStatus::Approved])->save();
    $page = visitAdminEditor("/admin/studio-plans/{$this->plan->id}/edit", 1440);
    $fold = "document.querySelector('[data-testid=\"studio-analysis-fold\"]')";

    // A closed plan opens on its Publication step: back to the post.
    waitForScript($page, "document.querySelector('.rg-admin-studio__position').textContent.trim()", 'Step 3 of 3 · Publication');
    $page->script("[...document.querySelectorAll('.rg-admin-studio__step')][0].click()");
    waitForScript($page, "document.querySelector('.rg-admin-studio__position').textContent.trim()", 'Step 1 of 3 · Post · Media & texts');

    expect($page->script("document.querySelector('.rg-admin-studio__step-body').disabled"))->toBeTrue()
        ->and($page->script("{$fold}.open"))->toBeFalse();

    $page->click('[data-testid="studio-analysis-fold"] > summary');
    waitForScript($page, "{$fold}.open && document.getElementById('rg-admin-studio-analysis-details').checkVisibility()");

    expect($page->script("document.querySelector('.rg-admin-studio__analysis-sections').checkVisibility()"))->toBeTrue()
        ->and($page->script("[...document.querySelectorAll('.rg-admin-studio__analysis-photo .rg-admin-detail-row__label')].filter((label) => label.checkVisibility()).map((label) => label.textContent.trim())"))->toContain('File');
});
