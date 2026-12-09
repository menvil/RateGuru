<?php

use App\Models\StudioPlanImageAnalysis;
use App\Models\StudioPlanTextGeneration;
use App\Models\User;
use Database\Factories\StudioPlanTextGenerationFactory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;

/**
 * The Post step's Media & texts tab in a real browser, at a desktop's width
 * and a phone's: top to bottom in the order a post is made — the language
 * beside the author, the media with what the model sees folded under it,
 * then Post text with Generate post in its header and the titles over Final
 * title beside the descriptions over Final description, each final field
 * level with the other — everything one over the other on a phone, nothing
 * wider than the screen and every control a finger can tap.
 */
beforeEach(function () {
    Storage::fake('public');
    Queue::fake();
    Http::preventStrayRequests();
    configureStudioImageAnalysis();
    actingAs(User::factory()->admin()->create());
    studioPersonaWithProfile();

    $this->plan = studioPlanWithStoredPhoto(['title' => 'A harbour']);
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
                order: rising([
                    '[data-testid="studio-post-meta"]',
                    '.rg-admin-studio__media',
                    '.rg-admin-studio__analysis',
                    '[data-testid="studio-post-text"]',
                    '#rg-admin-studio-category-trigger',
                ]),
                languageBesideAuthor: level('#rg-admin-studio-language-trigger', '.rg-admin-studio__author-trigger'),
                analysisFolded: details.offsetParent === null && document.querySelector('[data-testid="studio-analysis-toggle"]').getAttribute('aria-expanded') === 'false',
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

it('lays the Post step out top to bottom on a desktop, the language beside the author and the titles beside the descriptions', function () {
    $page = visitAdminEditor("/admin/studio-plans/{$this->plan->id}/edit", 1440);
    waitForScript($page, "document.querySelectorAll('[data-suggestion-list] .rg-admin-studio__suggestion').length > 0");

    expect(studioPostStepLayout($page))->toBe([
        'order' => true,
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
});

it('stacks the Post step on a phone, the titles and their field over the descriptions and theirs, every control a finger\'s tap', function () {
    $page = visitAdminEditor("/admin/studio-plans/{$this->plan->id}/edit", 375, 812);
    waitForScript($page, "document.querySelectorAll('[data-suggestion-list] .rg-admin-studio__suggestion').length > 0");

    expect(studioPostStepLayout($page))->toBe([
        'order' => true,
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

    // Opened by keyboard as by a tap: it is a button that says whether it is open.
    $page->script("document.querySelector('[data-testid=\"studio-analysis-toggle\"]').focus()");
    $page->keys(':focus', 'Enter');
    waitForScript($page, "document.getElementById('rg-admin-studio-analysis-details').offsetParent !== null && document.querySelector('[data-testid=\"studio-analysis-toggle\"]').getAttribute('aria-expanded') === 'true'");

    expect($page->script('document.documentElement.scrollWidth > window.innerWidth'))->toBeFalse()
        // A field is tapped by its frame, which focuses it wherever it is touched.
        ->and($page->script(<<<'JS'
            [...document.querySelectorAll('.rg-admin-studio__post-texts button, .rg-admin-studio__post-texts input:not([type="file"]), .rg-admin-studio__post-texts textarea')]
                .filter((control) => control.offsetParent !== null && (control.closest('.rg-admin-input, .rg-admin-search') ?? control).getBoundingClientRect().height < 40)
                .map((control) => (control.getAttribute('aria-label') ?? control.textContent.trim().replace(/\s+/g, ' ')) || control.id)
        JS))->toBe([]);
});
