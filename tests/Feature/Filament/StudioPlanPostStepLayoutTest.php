<?php

use App\Filament\Resources\StudioPlans\Pages\CreateStudioPlan;
use App\Filament\Resources\StudioPlans\Pages\EditStudioPlan;
use App\Models\StudioPlan;
use App\Models\StudioPlanTextGeneration;
use App\Models\User;
use App\Support\Locale\LocaleManager;
use Database\Factories\StudioPlanTextGenerationFactory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/**
 * The Post step's Media & texts tab laid out top to bottom in the order a
 * post is made: the Post card — the language beside the author, and a hint
 * naming the language the personas are drawn by — then the media with what
 * the model sees of it folded under it to one line, then Post text: Generate
 * post in its header, how far it has got under it, and the title options
 * over Final title beside the description options over Final description;
 * last the category, tags and the author's answers.
 *
 * Generate post and the options are a component of their own drawn in the
 * places the page keeps for them; the final fields stay the page's, so the
 * option lists and the fields they fill are in one order on the page —
 * each list followed by its own field — whatever draws them.
 */
beforeEach(function () {
    Storage::fake('public');
    Queue::fake();
    Http::preventStrayRequests();
    configureStudioImageAnalysis();
    $this->actingAs(User::factory()->admin()->create());
});

/** A draft whose post was written from its photo: a completed analysis and a batch of options. */
function laidOutStudioPlan(): StudioPlan
{
    $plan = studioPlanWithFinishedAnalysis(['title' => 'Saved title']);
    StudioPlanTextGeneration::factory()->forPlan($plan)->completed(null, array_slice(StudioPlanTextGenerationFactory::descriptions(), 0, 3))->create(['language' => $plan->language]);

    return $plan;
}

it('puts the language and the author first, then the media with its analysis folded under it, then the post text, the category last', function () {
    $plan = laidOutStudioPlan();
    $language = app(LocaleManager::class)->label($plan->language);

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->assertDontSee('Final texts')
        ->assertSeeHtmlInOrder([
            // The Post card: the language beside the author, one hint naming the language under both.
            'data-testid="studio-post-meta"',
            'id="rg-admin-studio-language-trigger"',
            'id="rg-admin-studio-author-label"',
            'Pick at random',
            'data-testid="studio-language-hint"',
            "The post is written in {$language}, and its author, commenters and voters are drawn from the personas whose own language it is, then from those who write it besides",
            // The media, and what the model sees of it at the card's foot.
            'class="rg-admin-studio__media"',
            'Photo or video for the publication',
            'What the model sees',
            // Post text: Generate post in the header, how far it has got under it, then each list over its own field.
            'data-testid="studio-post-text"',
            'id="rg-admin-studio-post-text-title"',
            'id="rg-admin-studio-post-generate"',
            'id="rg-admin-studio-post-progress"',
            'id="rg-admin-studio-title-options"',
            'id="rg-admin-studio-title"',
            'id="rg-admin-studio-description-options"',
            'id="rg-admin-studio-description"',
            'id="rg-admin-studio-source-url"',
            // Generate post and the options, drawn into the places kept for them above.
            'x-teleport="#rg-admin-studio-post-generate"',
            'Category and tags',
            'The author’s answers',
        ]);
});

it('keeps the places Generate post and the options are drawn in through the page\'s own redraws, never drawing into them itself', function () {
    $plan = laidOutStudioPlan();
    // Each place empty as the page draws it, and left alone by the browser's morph of the page (wire:ignore).
    $places = function (string $html): void {
        foreach (['post-generate', 'post-progress', 'title-options', 'description-options'] as $place) {
            expect($html)->toMatch('/<div id="rg-admin-studio-'.$place.'"[^>]*\bwire:ignore><\/div>/');
        }
    };

    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id]);
    $places($page->html());

    // A field set, then Save draft: the page draws itself again each time, the places as they were.
    $page->set('postTitle', 'A harbour at dawn');
    $places($page->html());

    $page->call('save')->assertHasNoErrors();
    $places($page->html());

    expect($plan->fresh()->title)->toBe('A harbour at dawn');
});

it('draws Generate post in the Post text header and each list of options over its own final field', function () {
    $plan = laidOutStudioPlan();
    $titles = StudioPlanTextGenerationFactory::titles();
    $descriptions = array_slice(StudioPlanTextGenerationFactory::descriptions(), 0, 3);

    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->assertSeeHtmlInOrder([
            '<template x-teleport="#rg-admin-studio-post-generate">',
            'data-testid="studio-generate-post"',
            '<template x-teleport="#rg-admin-studio-post-progress">',
            'data-post-part="post"',
            'data-post-part="thread"',
            'id="rg-admin-studio-post-note"',
            '<template x-teleport="#rg-admin-studio-title-options">',
            'data-suggestion-list="titles"',
            'id="rg-admin-studio-suggestions-titles"',
            'Write again',
            ...array_map(e(...), $titles),
            '<template x-teleport="#rg-admin-studio-description-options">',
            'data-suggestion-list="descriptions"',
            'id="rg-admin-studio-suggestions-descriptions"',
            'No description',
            ...array_map(e(...), $descriptions),
        ]);

    // Each list is a group of its own, named by its heading, and busy while a post is written — not now.
    foreach (['titles', 'descriptions'] as $kind) {
        expect(preg_match('/<section\s+class="rg-admin-studio__suggestion-group"\s+aria-labelledby="rg-admin-studio-suggestions-'.$kind.'"\s+aria-busy="false"\s+data-suggestion-list="'.$kind.'"\s*>/', $page->html()))->toBe(1);
    }
});

it('puts the media and the post\'s text side by side in one pair, the media first, the Post card over them and the category under them', function () {
    Livewire::test(EditStudioPlan::class, ['record' => laidOutStudioPlan()->id])
        ->assertSeeHtmlInOrder([
            'data-testid="studio-post-meta"',
            'data-testid="studio-post-pair"',
            'class="rg-admin-studio__media"',
            'data-testid="studio-post-text"',
            'id="rg-admin-studio-category-trigger"',
        ]);
});

it('folds what the model sees to one line saying how far it has got, opened on request', function () {
    Livewire::test(EditStudioPlan::class, ['record' => laidOutStudioPlan()->id])
        ->assertSeeHtmlInOrder([
            // A native fold, not open to begin with: its line the summary — the title, the badge and what the analysis found.
            '<details class="rg-admin-studio__analysis-fold" wire:ignore.self data-testid="studio-analysis-fold">',
            '<summary class="rg-admin-studio__analysis-line">',
            'What the model sees',
            'Done',
            'data-testid="studio-analysis-state"',
            '3 subjects · 1 action · 2 details',
            '</summary>',
            // The rest, shown once it is opened.
            'id="rg-admin-studio-analysis-details"',
            'Technical context for the text generators. Not shown to visitors.',
            'Scene summary',
            'Re-run analysis',
            '</details>',
        ]);
});

it('names the post\'s language in the hint as it is chosen', function () {
    $plan = StudioPlan::factory()->create();
    $other = collect(supportedLocales())->first(fn (string $code): bool => $code !== $plan->language);

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->set('postLanguage', $other)
        ->assertSee('The post is written in '.app(LocaleManager::class)->label($other).', and its author');
});

it('lays a new publication out the same way, nothing to write from yet', function () {
    Livewire::test(CreateStudioPlan::class)
        ->assertSeeHtmlInOrder([
            'data-testid="studio-post-meta"',
            'id="rg-admin-studio-language-trigger"',
            'id="rg-admin-studio-author-label"',
            'class="rg-admin-studio__media"',
            'The analysis starts as soon as a photo is added.',
            'id="rg-admin-studio-analysis-details"',
            'data-testid="studio-post-text"',
            'id="rg-admin-studio-title-options"',
            'id="rg-admin-studio-title"',
            'id="rg-admin-studio-description-options"',
            'id="rg-admin-studio-description"',
            'Add a photo or video above first: the post is written from it.',
        ]);
});
