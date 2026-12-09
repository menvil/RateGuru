<?php

use App\Actions\Studio\CreateStudioPlanAction;
use App\Actions\Studio\UpdateStudioPlanAction;
use App\Data\Studio\StudioPlanData;
use App\Enums\UserStatus;
use App\Filament\Resources\StudioPlans\Pages\EditStudioPlan;
use App\Models\ProjectSettings;
use App\Models\StudioDiscussionNode;
use App\Models\StudioPlan;
use App\Models\StudioPlanImageAnalysis;
use App\Models\StudioPlanTextGeneration;
use App\Models\StudioPlanVote;
use App\Models\User;
use App\Support\Locale\LocaleManager;
use App\Support\StudioAi\StudioLanguage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/**
 * The post's language on the Post step: chosen from the languages the site
 * offers, the project's default first; saved with the draft through the
 * plan's actions, one the site is installed with and no other; the
 * project's default for a draft that names none; kept with the options a
 * request writes, so the editor can say once the post is given another; and
 * the post's author kept one who writes it.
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

    // Another chosen — saved at once in its place: the plan's own as the page was drawn stays to be chosen back.
    $languages = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->set('postLanguage', $first)->viewData('languages');

    expect(array_column($languages, 'value'))->toContain($withheld)
        ->and($plan->fresh()->language)->toBe($first);
});

it('saves a language chosen at once, alone, so it is no change left to save', function () {
    [$language] = array_values(array_diff(supportedLocales(), [config('locales.default')]));
    $plan = StudioPlan::factory()->create();

    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->set('postLanguage', $language);

    expect($plan->fresh())->language->toBe($language)->lock_version->toBe(2)
        ->and($page->get('saved')['language'])->toBe($language)
        ->and($page->get('lockVersion'))->toBe(2)
        ->and($page->html())->toContain('language: $wire.postLanguage');

    $page->call('save')->assertHasNoErrors()->assertSet('postLanguage', $language)->assertDispatched('rg-admin-toast', message: 'Nothing to save');

    expect($plan->fresh()->lock_version)->toBe(2);
});

it('gives the post an author who writes the language chosen, saying who, and keeps one who writes it, or any when nobody does', function () {
    [$post, $nobody] = array_values(array_diff(supportedLocales(), [config('locales.default')]));
    $author = studioPersonaWithProfile(['languages' => [config('locales.default')]], ['username' => 'writes_default']);
    $plan = StudioPlan::factory()->authoredBy($author)->create();
    $writer = studioPersonaWithProfile(['languages' => [config('locales.default'), $post]], ['username' => 'writes_both']);
    // Writing it but restricted, or writing another: never drawn.
    studioPersonaWithProfile(['languages' => [$post]], ['username' => 'limited_writer', 'status' => UserStatus::Limited]);
    studioPersonaWithProfile(['languages' => [$nobody]], ['username' => 'banned_writer', 'status' => UserStatus::Banned]);

    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->set('postLanguage', $post)
        ->assertSet('authorUserId', (string) $writer->id)
        ->assertDispatched('rg-admin-toast', message: 'Author changed to @writes_both, who writes '.StudioLanguage::name($post).'.', tone: 'info')
        // Sent as a request of its own once chosen, never as a live field another live field's request could take the place of.
        ->assertSeeHtml('wire:model="postLanguage"')
        ->assertSeeHtml('x-on:choose="$wire.chooseLanguage($event.detail.value)"')
        ->assertDontSeeHtml('wire:model.live="postLanguage"');

    // A change like any other: the plan keeps its author until Save draft.
    expect($plan->fresh()->author_user_id)->toBe($author->id);

    // Back to the default, which the new author writes too: it stays.
    $page->set('postLanguage', config('locales.default'))->assertSet('authorUserId', (string) $writer->id)->assertNotDispatched('rg-admin-toast');

    // A language no active persona writes: the author stays, and nothing is said.
    $page->set('postLanguage', $nobody)->assertSet('authorUserId', (string) $writer->id)->assertNotDispatched('rg-admin-toast');

    // An author chosen and not saved yet gives way as the saved one does; no author stays none.
    $page->call('chooseAuthor', $author->id)->set('postLanguage', $post)->assertSet('authorUserId', (string) $writer->id)
        ->call('clearAuthor')->set('postLanguage', config('locales.default'))->set('postLanguage', $post)->assertSet('authorUserId', '');

    $page->set('authorUserId', (string) $writer->id)->call('save')->assertHasNoErrors();
    expect($plan->fresh())->author_user_id->toBe($writer->id)->language->toBe($post);
});

it('brings the plan\'s saved author back when the post goes back to a language it writes, never a stranger drawn afresh', function () {
    $post = collect(supportedLocales())->first(fn (string $code): bool => $code !== config('locales.default'));
    $author = studioPersonaWithProfile(['languages' => [config('locales.default')]], ['username' => 'saved_author']);
    $plan = StudioPlan::factory()->authoredBy($author)->create();
    // Others who write the default language, any of whom a fresh draw could take.
    collect(range(1, 4))->each(fn () => studioPersonaWithProfile(['languages' => [config('locales.default')]]));
    $writer = studioPersonaWithProfile(['languages' => [$post]]);

    foreach (range(1, 3) as $ignored) {
        Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
            ->set('postLanguage', $post)->assertSet('authorUserId', (string) $writer->id)
            ->set('postLanguage', config('locales.default'))->assertSet('authorUserId', (string) $author->id)
            ->assertDispatched('rg-admin-toast', message: 'Author changed to @saved_author, who writes '.StudioLanguage::name(config('locales.default')).'.', tone: 'info');
    }
});

it('draws a new author who writes the language from those with no vote saved on the post, while one is free', function () {
    $post = collect(supportedLocales())->first(fn (string $code): bool => $code !== config('locales.default'));
    $plan = StudioPlan::factory()->authoredBy(studioPersonaWithProfile(['languages' => [config('locales.default')]]))->create();
    $voters = collect(range(1, 3))->map(fn () => studioPersonaWithProfile(['languages' => [$post]]))->all();
    $free = studioPersonaWithProfile(['languages' => [$post]]);

    foreach ($voters as $voter) {
        StudioPlanVote::factory()->create(['studio_plan_id' => $plan->id, 'persona_user_id' => $voter->id]);
    }

    // A vote on a comment is no vote on the post: its Persona may be drawn.
    $commentVoter = studioPersonaWithProfile(['languages' => [$post]]);
    $node = StudioDiscussionNode::factory()->for($plan, 'plan')->create(['persona_user_id' => $voters[0]->id]);
    StudioPlanVote::factory()->onComment($node)->create(['persona_user_id' => $commentVoter->id]);

    $drawn = collect(range(1, 12))->map(fn (): string => Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->set('postLanguage', $post)->get('authorUserId'));

    expect(array_diff($drawn->unique()->all(), [(string) $free->id, (string) $commentVoter->id]))->toBe([]);

    // Every writer of it votes on the post: one of them all the same.
    $free->forceFill(['status' => UserStatus::Limited])->save();
    $commentVoter->forceFill(['status' => UserStatus::Limited])->save();

    expect(collect($voters)->pluck('id')->map(fn (int $id): string => (string) $id)->all())
        ->toContain(Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->set('postLanguage', $post)->get('authorUserId'));
});

it('draws a new author whose own language it is before one who writes it besides — even one with a vote on the post — and only then the others', function () {
    [$post, $other] = array_values(array_diff(supportedLocales(), [config('locales.default')]));
    $plan = StudioPlan::factory()->authoredBy(studioPersonaWithProfile(['languages' => [config('locales.default')]]))->create();
    $nativeVoter = studioPersonaWithProfile(['languages' => [$post, $other]]);
    StudioPlanVote::factory()->create(['studio_plan_id' => $plan->id, 'persona_user_id' => $nativeVoter->id]);
    $besides = collect(range(1, 4))->map(fn () => studioPersonaWithProfile(['languages' => [$other, $post]])->id)->all();
    $drawn = fn (): int => (int) Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->set('postLanguage', $post)->get('authorUserId');

    // The only one whose own language it is votes on the post: drawn all the same, before anyone who writes it besides.
    foreach (range(1, 4) as $ignored) {
        expect($drawn())->toBe($nativeVoter->id);
    }

    // One of its own with no vote: drawn before the one who has one.
    $nativeFree = studioPersonaWithProfile(['languages' => [$post]]);

    foreach (range(1, 4) as $ignored) {
        expect($drawn())->toBe($nativeFree->id);
    }

    // None of its own left: one who writes it besides.
    $nativeFree->forceFill(['status' => UserStatus::Limited])->save();
    $nativeVoter->forceFill(['status' => UserStatus::Limited])->save();

    expect($besides)->toContain($drawn());
});

it('gives the post a new author when its language is only a second one of the author drawn or saved, keeping one chosen by hand that writes it', function () {
    $english = config('locales.default');
    $russian = collect(supportedLocales())->first(fn (string $code): bool => $code !== $english);
    // Saved with a Russian post: one whose own language is Russian, who also writes English.
    $dima = studioPersonaWithProfile(['languages' => [$russian, $english]], ['username' => 'dim_iz_kalugi']);
    $plan = StudioPlan::factory()->authoredBy($dima)->create(['language' => $russian]);
    $anna = studioPersonaWithProfile(['languages' => [$english]], ['username' => 'anna_english']);
    $boris = studioPersonaWithProfile(['languages' => [$russian]], ['username' => 'boris_russian']);

    // The saved author, never chosen by hand here: an English post takes one whose own language it is.
    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->set('postLanguage', $english)->assertSet('authorUserId', (string) $anna->id)
        ->assertDispatched('rg-admin-toast', message: 'Author changed to @anna_english, who writes '.StudioLanguage::name($english).'.', tone: 'info')
        // Back to Russian: the saved author, whose own language it is, comes back.
        ->set('postLanguage', $russian)->assertSet('authorUserId', (string) $dima->id);

    // Chosen by hand on the page and writing English besides: kept, and nothing said.
    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->call('chooseAuthor', $boris->id)->call('chooseAuthor', $dima->id)->assertSet('authorChosenByHand', true)
        ->set('postLanguage', $english)->assertSet('authorUserId', (string) $dima->id)->assertNotDispatched('rg-admin-toast');

    // Chosen by hand but writing no English: replaced all the same, and no longer one chosen by hand.
    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->call('chooseAuthor', $boris->id)
        ->set('postLanguage', $english)->assertSet('authorUserId', (string) $anna->id)->assertSet('authorChosenByHand', false);

    // Drawn at random, it is no choice by hand either.
    $anna->forceFill(['status' => UserStatus::Limited])->save();
    $page = Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->call('pickRandomAuthor')->assertSet('authorUserId', (string) $boris->id)
        ->assertSet('authorChosenByHand', false);
    $anna->forceFill(['status' => UserStatus::Active])->save();
    $page->set('postLanguage', $english)->assertSet('authorUserId', (string) $anna->id);

    // Nobody left whose own language English is: an author who writes it besides stays, never swapped for another who does.
    $anna->forceFill(['status' => UserStatus::Limited])->save();
    studioPersonaWithProfile(['languages' => [$russian, $english]]);

    foreach (range(1, 3) as $ignored) {
        Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
            ->set('postLanguage', $english)->assertSet('authorUserId', (string) $dima->id)->assertNotDispatched('rg-admin-toast');
    }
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
