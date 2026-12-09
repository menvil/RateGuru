<?php

use App\Enums\StudioSampleKind;
use App\Models\Post;
use App\Models\StudioPlan;
use App\Queries\Studio\StudioSamplesQuery;
use App\Queries\Studio\StudioSiteMemoryQuery;
use App\Support\StudioAi\StudioAnalysisImageReader;
use App\Support\StudioAi\StudioBuiltInProfiles;
use App\Support\StudioAi\StudioPostBrief;
use App\Support\StudioAi\StudioPostBriefs;
use App\Support\StudioAi\StudioRandom;
use App\Support\StudioAi\StudioSiteMemory;
use App\Support\StudioAi\StudioSlotProfile;
use App\Support\StudioAi\StudioTitleSlot;
use Illuminate\Support\Facades\Storage;

/**
 * The post's request is decided in code: ten title slots, each the profile
 * of a real title of the library in the post's language — of any language
 * when it has too few, the built-in profiles when it has none — a slot about
 * her hooked on a detail the model noticed; three description lengths; real
 * titles; and what the site already says. What comes back is made into
 * options: typed as each slot's sample was, and a title the site already has
 * a phrase of left out.
 */
beforeEach(function () {
    Storage::fake('public');
    $this->plan = studioPlanWithStoredPhoto();
});

function briefOf(StudioPlan $plan, int $seed = 1): StudioPostBrief
{
    $briefs = new StudioPostBriefs(app(StudioSamplesQuery::class), app(StudioSiteMemoryQuery::class), StudioRandom::seeded($seed));

    return $briefs->for($plan->fresh(), app(StudioAnalysisImageReader::class)->media((int) $plan->image_asset_id));
}

function keptTitles(int $count, array $fields = [], string $word = 'title'): array
{
    return keptStudioSamples(array_map(fn (int $i): array => ['text' => "A {$word} number {$i} here", 'kind' => StudioSampleKind::Title, ...$fields], range(1, $count)));
}

it('makes ten title slots of the library\'s titles in the post\'s language, each at about its sample\'s length', function () {
    keptTitles(10, ['intents' => ['observation'], 'abouts' => ['nothing_specific'], 'forms' => ['fragment'], 'tones' => ['dry']]);
    keptTitles(3, ['language' => 'ru', 'intents' => ['joke']], 'заголовок');

    $brief = briefOf($this->plan);

    expect($brief->titleKeys())->toBe(['t1', 't2', 't3', 't4', 't5', 't6', 't7', 't8', 't9', 't10'])
        ->and(collect($brief->titleSlots)->pluck('profile.intents')->unique()->values()->all())->toBe([['observation']]);

    foreach ($brief->data()['title_slots'] as $slot) {
        expect($slot)->toMatchArray(['intent' => ['observation'], 'about' => ['nothing_specific'], 'form' => ['fragment'], 'tone' => ['dry']])
            ->and($slot)->not->toHaveKey('hook')
            ->and((int) filter_var($slot['length'], FILTER_SANITIZE_NUMBER_INT))->toBeGreaterThanOrEqual(4)->toBeLessThanOrEqual(7);
    }
});

it('takes titles of any language when the post\'s has too few, and the built-in profiles when the library has none', function () {
    $this->plan->forceFill(['language' => 'de'])->save();
    keptTitles(4, ['intents' => ['joke']]);

    $brief = briefOf($this->plan);
    $intents = collect($brief->titleSlots)->pluck('profile.intents');

    $fromLibrary = collect($brief->titleSlots)->filter(fn (StudioTitleSlot $slot): bool => $slot->profile->text !== null);

    expect($fromLibrary)->toHaveCount(4)
        ->and($fromLibrary->every(fn (StudioTitleSlot $slot): bool => $slot->profile->intents === ['joke']))->toBeTrue()
        ->and($brief->titleSlots)->toHaveCount(10)
        ->and($intents->every(fn (array $intents): bool => $intents === ['joke'] || in_array($intents, array_column(StudioBuiltInProfiles::TITLES, 'intent'), true)))->toBeTrue()
        ->and(briefOf($this->plan)->realTitles)->toHaveCount(4);
});

it('hooks a slot about her on a detail the model noticed itself, a different one for each', function () {
    keptTitles(10, ['abouts' => ['smile']]);

    foreach (briefOf($this->plan)->data()['title_slots'] as $slot) {
        expect($slot['hook'])->toBe(StudioTitleSlot::HOOK);
    }
});

it('takes the library as it is for Content Studio\'s own media with no setting at all, and keeps every title slot and real title of a member\'s post neutral', function (bool $member) {
    keptTitles(6, ['intents' => ['horny'], 'abouts' => ['nothing_specific']], 'horny');
    keptTitles(4, ['intents' => ['observation'], 'abouts' => ['breasts']], 'body');
    keptTitles(4, ['intents' => ['proposal'], 'abouts' => ['smile']], 'proposal');
    keptTitles(6, ['intents' => ['observation'], 'abouts' => ['smile']], 'plain');
    $plan = $member ? studioBoostOf(memberPublishedPost()) : $this->plan;
    // The Studio plan's stored photo stands in for what is shown: the brief is decided by whose post it is.
    $media = app(StudioAnalysisImageReader::class)->media((int) $this->plan->image_asset_id);

    $briefs = collect(range(1, 5))->map(fn (int $seed): StudioPostBrief => (new StudioPostBriefs(app(StudioSamplesQuery::class), app(StudioSiteMemoryQuery::class), StudioRandom::seeded($seed)))->for($plan->fresh(), $media));
    $slots = $briefs->flatMap(fn (StudioPostBrief $brief): array => $brief->titleSlots);
    $real = $briefs->flatMap(fn (StudioPostBrief $brief): array => $brief->realTitles);

    expect($slots)->toHaveCount(50)
        ->and($briefs->every(fn (StudioPostBrief $brief): bool => $brief->profile->adultsConfirmed === ! $member))->toBeTrue();

    if (! $member) {
        expect($slots->contains(fn (StudioTitleSlot $slot): bool => $slot->profile->needsVerifiedAdults()))->toBeTrue()
            ->and($real->contains(fn (string $title): bool => str_contains($title, 'horny')))->toBeTrue();

        return;
    }

    expect($slots->contains(fn (StudioTitleSlot $slot): bool => $slot->profile->needsVerifiedAdults()))->toBeFalse()
        // Those it stood in for are neutral built-in profiles, their texts nowhere.
        ->and($slots->filter(fn (StudioTitleSlot $slot): bool => $slot->profile->text === null))->not->toBeEmpty()
        ->and($slots->pluck('profile.text')->filter()->every(fn (string $text): bool => str_contains($text, 'plain')))->toBeTrue()
        ->and($real->every(fn (string $title): bool => str_contains($title, 'plain')))->toBeTrue()
        ->and($real)->not->toBeEmpty();
})->with(['Content Studio\'s own media' => [false], 'a member\'s post' => [true]]);

it('makes no title of an empty text: its sample\'s emoticon is never one alone', function () {
    $slot = new StudioTitleSlot('t1', new StudioSlotProfile(StudioSampleKind::Title, ['observation'], ['nothing_specific'], ['fragment'], ['dry'], 4, 'just look at her ;)'), 4);
    $brief = briefOf($this->plan);
    $brief = new StudioPostBrief($brief->media, $brief->profile, 'en', [$slot], [], [], new StudioSiteMemory);

    expect($slot->surface('   '))->toBe('')
        ->and($slot->surface('.'))->toBe('')
        ->and($slot->surface('Look at her.'))->toBe('look at her ;)')
        ->and($brief->options(['t1' => '  '], [])['titles'])->toBe([])
        ->and($brief->options(['t1' => 'Look at her'], [])['titles'])->toBe(['look at her ;)']);
});

it('draws three description lengths, and says what the site already has', function () {
    Post::factory()->published()->create(['title' => 'The usual suspects again']);

    $data = briefOf($this->plan)->data();

    expect($data['description_slots'])->toHaveCount(3)
        ->and(array_column($data['description_slots'], 'slot'))->toBe(['d1', 'd2', 'd3'])
        ->and(collect($data['description_slots'])->pluck('length')->every(fn (string $length): bool => in_array((int) filter_var($length, FILTER_SANITIZE_NUMBER_INT), StudioPostBriefs::DESCRIPTION_LENGTHS, true)))->toBeTrue()
        ->and($data['recently_used_titles'])->toBe(['The usual suspects again'])
        ->and($data['real_titles'])->toBe([]);
});

it('makes options of what came back: typed as their samples, a title the site or the batch already has a phrase of left out', function () {
    keptStudioSamples([['text' => 'just look at her :3', 'kind' => StudioSampleKind::Title]]);
    $brief = briefOf($this->plan);
    $brief = new StudioPostBrief($brief->media, $brief->profile, 'en', array_slice($brief->titleSlots, 0, 4), $brief->descriptionSlots, [], new StudioSiteMemory(['Okay I am blushing now']));
    $first = $brief->titleSlots[0]->profile->text === 'just look at her :3' ? 'look at that smile :3' : 'Look at that smile';

    $options = $brief->options(
        ['t1' => 'Look at that smile.', 't2' => 'Okay I am blushing hard', 't3' => 'look at that smile again', 't4' => 'ab'],
        ['d1' => ' Found her on a Sunday ', 'd2' => 'Found her on a Sunday', 'd3' => ''],
    );

    expect($options['titles'])->toBe([$first])
        ->and($options['descriptions'])->toBe(['Found her on a Sunday']);
});

it('keeps the titles that repeat the site rather than none at all', function () {
    $brief = briefOf($this->plan);
    $brief = new StudioPostBrief($brief->media, $brief->profile, 'en', array_slice($brief->titleSlots, 0, 2), [], [], new StudioSiteMemory(['Okay I am blushing now', 'The usual suspects again']));

    expect($brief->options(['t1' => 'Okay I am blushing', 't2' => 'The usual suspects'], [])['titles'])->toBe(['Okay I am blushing', 'The usual suspects']);
});
