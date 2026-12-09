<?php

use App\Actions\Studio\CreateStudioPlanAction;
use App\Actions\Studio\UpdateStudioPlanAction;
use App\Data\Studio\StudioPlanData;
use App\Filament\Resources\StudioPlans\Pages\EditStudioPlan;
use App\Models\ProjectSettings;
use App\Models\StudioPlan;
use App\Models\StudioPlanImageAnalysis;
use App\Models\StudioPlanTextGeneration;
use App\Models\User;
use App\Support\Locale\LocaleManager;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/**
 * The post's language on the Post step: chosen from the languages the site
 * offers, the project's default first; saved with the draft through the
 * plan's actions, one the site is installed with and no other; the
 * project's default for a draft that names none; and kept with the options
 * a request writes, so the editor can say once the post is given another.
 */
beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
});

it('offers the languages the site offers, its default first, and keeps a plan\'s own the site no longer offers, marked', function () {
    $locales = app(LocaleManager::class);
    // Read from config/locales.php: two the site offers, and one it does not.
    [$first, $second, $withheld] = array_values(array_diff(supportedLocales(), [$locales->default()]));
    ProjectSettings::factory()->create(['enabled_locales' => [$second, $first]]);
    $plan = StudioPlan::factory()->create();

    $languages = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->assertSee('Language')->viewData('languages');

    // The default first, then in config order.
    expect(array_column($languages, 'value'))->toBe([$locales->default(), $first, $second])
        ->and($languages[1])->toMatchArray(['label' => $locales->label($first), 'leading' => $locales->flag($first)])
        ->and(array_column($languages, 'meta'))->toBe([]);

    $plan->forceFill(['language' => $withheld])->save();
    $languages = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->assertSet('postLanguage', $withheld)->viewData('languages');

    expect(array_column($languages, 'value'))->toBe([$locales->default(), $first, $second, $withheld])
        ->and(end($languages))->toMatchArray(['label' => $locales->label($withheld), 'meta' => 'not offered to visitors']);

    // Another chosen and not saved: the plan's own stays to be chosen back.
    $languages = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->set('postLanguage', $first)->viewData('languages');

    expect(array_column($languages, 'value'))->toContain($withheld);
});

it('counts a language chosen and not saved as a change, and saves it with the draft', function () {
    $plan = StudioPlan::factory()->create();

    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->set('postLanguage', 'de');

    expect($page->get('saved')['language'])->toBe('en')
        ->and($page->html())->toContain('language: $wire.postLanguage');

    $page->call('save')->assertHasNoErrors()->assertSet('postLanguage', 'de');

    expect($plan->fresh()->language)->toBe('de');
});

it('refuses a language the site is not installed with, by its field, on the Post step', function () {
    $plan = StudioPlan::factory()->create(['language' => 'ru']);

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->call('goToStep', 'publication')
        ->set('postLanguage', 'klingon')
        ->call('save')
        ->assertHasErrors(['language' => 'Choose the post’s language from the list.'])
        ->assertSet('step', 'post')
        ->assertSee('Choose the post’s language from the list.');

    expect($plan->fresh()->language)->toBe('ru');
});

it('takes the project\'s default for a draft that names no language, and keeps one given through the actions', function () {
    $plan = app(CreateStudioPlanAction::class)->handle($this->admin, new StudioPlanData(title: 'A harbour'));

    expect($plan->fresh()->language)->toBe('en');

    app(UpdateStudioPlanAction::class)->handle($this->admin, $plan, new StudioPlanData(title: 'A harbour', language: 'ru'), 1);
    expect($plan->fresh()->language)->toBe('ru');

    app(UpdateStudioPlanAction::class)->handle($this->admin, $plan, new StudioPlanData(title: 'A harbour', language: '  '), 2);
    expect($plan->fresh()->language)->toBe('en');

    expect(fn () => app(UpdateStudioPlanAction::class)->handle($this->admin, $plan, new StudioPlanData(language: 'xx'), 3))
        ->toThrow(ValidationException::class);
    expect($plan->fresh())->language->toBe('en')->lock_version->toBe(3);
});

it('keeps the language the post\'s request wrote its options in', function () {
    Storage::fake('public');
    Queue::fake();
    configureStudioImageAnalysis();
    Http::fake(['api.openai.com/*' => Http::response(studioImageDescriptionBody())]);
    $plan = studioPlanWithStoredPhoto(['language' => 'ru']);

    runStudioImageAnalysisJob(requestStudioImageAnalysis($this->admin, $plan));

    $batch = StudioPlanTextGeneration::query()->sole();

    expect($batch->language)->toBe('ru')
        ->and($batch->writtenInOtherLanguage('ru'))->toBeFalse()
        ->and($batch->writtenInOtherLanguage('en'))->toBeTrue()
        ->and(StudioPlanImageAnalysis::query()->sole()->status->value)->toBe('completed');

    // A batch written before the language was kept with it says nothing.
    expect((new StudioPlanTextGeneration)->writtenInOtherLanguage('en'))->toBeFalse();
});
