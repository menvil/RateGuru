<?php

use App\Enums\PersonaActivity;
use App\Enums\PersonaEmojiFrequency;
use App\Enums\StudioSampleKind;
use App\Enums\StudioThreadMood;
use App\Enums\UserStatus;
use App\Models\StudioPlanDiscussionGeneration;
use App\Models\StudioSample;
use App\Models\User;
use App\Queries\Personas\PersonasQuery;
use App\Queries\Studio\StudioSamplesQuery;
use App\Support\Studio\StudioBoostThread;
use App\Support\StudioAi\StudioBuiltInProfiles;
use App\Support\StudioAi\StudioImageDescription;
use App\Support\StudioAi\StudioPersonaPicker;
use App\Support\StudioAi\StudioRandom;
use App\Support\StudioAi\StudioThreadPlanner;
use App\Support\StudioAi\StudioThreadSlot;
use Carbon\CarbonImmutable;
use Database\Factories\StudioPlanImageAnalysisFactory;
use Illuminate\Support\Arr;

/**
 * The code decides a thread before a word of it is written: each slot the
 * profile of a real comment of the library — never its text — drawn as the
 * mood weights them, at most one rating; replies under earlier comments;
 * every one in the post's language; hooks on what a visitor notices about
 * her; a Persona for each that writes its language while any is left, none
 * twice; and when each comes.
 */
function planner(int $seed = 1): StudioThreadPlanner
{
    return new StudioThreadPlanner(app(StudioSamplesQuery::class), app(PersonasQuery::class), StudioRandom::seeded($seed));
}

function analysedPhoto(array $notes = []): StudioImageDescription
{
    return StudioImageDescription::from(StudioPlanImageAnalysisFactory::description(['viewer_notes' => StudioPlanImageAnalysisFactory::viewerNotes($notes)]));
}

/** @return list<StudioThreadSlot> */
function plannedSlots(int $count = 6, ?StudioThreadMood $mood = StudioThreadMood::Mixed, string $language = 'en', array $leftOut = [], int $seed = 1, int $latest = 2_592_000, ?StudioImageDescription $analysis = null): array
{
    return planner($seed)->whole($language, $analysis ?? analysedPhoto(), $count, $mood, $leftOut, $latest)['slots'];
}

beforeEach(function () {
    $this->personas = collect(range(1, 12))->map(fn () => studioPersonaWithProfile())->all();
});

it('builds each slot on the profile of a real comment of the post\'s language — never its text — at about its length', function () {
    keptStudioSamples([
        ...array_map(fn (string $word): array => ['text' => "Her {$word} smile could stop traffic", 'intents' => ['compliment'], 'abouts' => ['smile'], 'forms' => ['sentence'], 'tones' => ['tender']], ['warm', 'wide', 'shy', 'sly']),
        ['text' => 'Говорит по-русски', 'language' => 'ru', 'intents' => ['joke'], 'abouts' => ['title'], 'forms' => ['fragment'], 'tones' => ['funny']],
    ]);

    $slots = plannedSlots(4);

    expect($slots)->toHaveCount(4);

    foreach ($slots as $slot) {
        expect($slot->intents)->toBe(['compliment'])
            ->and($slot->abouts)->toBe(['smile'])
            ->and($slot->forms)->toBe(['sentence'])
            ->and($slot->tones)->toBe(['tender'])
            ->and($slot->language)->toBe('en')
            // Six words, a fifth fewer to a quarter more.
            ->and($slot->length)->toBeGreaterThanOrEqual(5)->toBeLessThanOrEqual(8)
            // Its words reach the model only as another slot's example.
            ->and(json_encode(Arr::except($slot->toPrompt(), 'examples_like_this')))->not->toContain('traffic');
    }
});

it('draws from comments of any language when the post\'s has too few, and from the built-in profiles when the library has none', function () {
    keptStudioSamples([['text' => 'Какая красота', 'language' => 'ru', 'intents' => ['exaggeration']]]);

    expect(collect(plannedSlots(3))->pluck('intents')->unique()->all())->toBe([['exaggeration']]);

    StudioSample::query()->delete();
    $builtIn = collect(StudioBuiltInProfiles::COMMENTS)->pluck('intent')->merge(collect(StudioBuiltInProfiles::REPLIES)->pluck('intent'));

    foreach (plannedSlots(8) as $slot) {
        expect($builtIn)->toContain($slot->intents)
            ->and($slot->examples)->toBe([]);
    }
});

it('leans each thread to its mood', function () {
    keptStudioSamples([
        ...array_map(fn (int $i): array => ['text' => "Compliment number {$i} here", 'intents' => ['compliment']], range(1, 10)),
        ...array_map(fn (int $i): array => ['text' => "Joke number {$i} here", 'intents' => ['joke']], range(1, 10)),
    ]);
    $share = function (StudioThreadMood $mood): float {
        $intents = collect(range(1, 100))->flatMap(fn (int $seed) => collect(plannedSlots(6, $mood, seed: $seed))->pluck('intents')->flatten());

        return $intents->filter(fn (string $intent): bool => $intent === 'compliment')->count() / $intents->count();
    };
    [$admiring, $playful] = [$share(StudioThreadMood::Admiring), $share(StudioThreadMood::Playful)];

    // Drawn twice as often, six of twenty without putting back: about three in five, against two in five.
    expect($admiring)->toBeGreaterThan(0.5)
        ->and($playful)->toBeLessThan(0.5)
        ->and($admiring - $playful)->toBeGreaterThan(0.1);
});

it('gives a thread one rating at most', function () {
    keptStudioSamples([
        ...array_map(fn (int $i): array => ['text' => "Easy {$i} out of ten", 'intents' => ['rating']], range(1, 8)),
        ['text' => 'Pretty in pink', 'intents' => ['compliment']],
        ['text' => 'Pretty in blue', 'intents' => ['compliment']],
    ]);

    foreach (range(1, 10) as $seed) {
        expect(collect(plannedSlots(6, seed: $seed))->filter(fn (StudioThreadSlot $slot): bool => in_array('rating', $slot->intents, true)))->toHaveCount(1);
    }
});

it('makes a reply of a sample that was one: under an earlier comment on the post, in its language, with a move', function () {
    keptStudioSamples([
        ['text' => 'Gorgeous eyes on her', 'intents' => ['compliment'], 'abouts' => ['eyes']],
        ...array_map(fn (int $i): array => ['text' => "Agreed with you {$i}", 'kind' => StudioSampleKind::Reply, 'intents' => ['reply_to_other'], 'abouts' => ['other_commenter']], range(1, 6)),
    ]);

    $replies = 0;

    foreach (range(1, 8) as $seed) {
        $slots = collect(plannedSlots(6, seed: $seed))->keyBy('key');

        foreach ($slots as $slot) {
            if (! $slot->isReply()) {
                continue;
            }

            $parent = $slots[$slot->replyTo];
            $replies++;

            expect($parent->isReply())->toBeFalse()
                ->and((int) substr($parent->key, 1))->toBeLessThan((int) substr($slot->key, 1))
                ->and($slot->language)->toBe($parent->language)
                ->and(StudioThreadSlot::MOVES)->toContain($slot->move)
                ->and($slot->toPrompt())->toMatchArray(['reply_to' => $parent->key, 'how' => $slot->move]);
        }

        // The first comment has nothing before it to answer.
        expect($slots['c1']->isReply())->toBeFalse();
    }

    expect($replies)->toBeGreaterThan(0);
});

it('hooks each slot about her on a thing a visitor notices first, each once before any repeats, and one about the setting on a thing around her', function () {
    keptStudioSamples([
        ['text' => 'That necklace though', 'intents' => ['compliment'], 'abouts' => ['clothing_lingerie']],
        ['text' => 'Love the view there', 'intents' => ['observation'], 'abouts' => ['setting']],
    ]);
    $slots = plannedSlots(10, analysis: analysedPhoto(['about_her' => ['her smile', 'the necklace', 'her hair'], 'in_scene' => ['a sea view']]));

    $her = collect($slots)->filter(fn (StudioThreadSlot $slot): bool => $slot->abouts === ['clothing_lingerie'])->pluck('hook')->values();
    $scene = collect($slots)->filter(fn (StudioThreadSlot $slot): bool => $slot->abouts === ['setting'])->pluck('hook')->unique()->values();

    expect($her->take(3)->sort()->values()->all())->toBe(['her hair', 'her smile', 'the necklace'])
        ->and($scene->all())->toBe(['a sea view'])
        // An analysis written before viewer notes gives no hook.
        ->and(collect(plannedSlots(4, analysis: StudioImageDescription::from(StudioPlanImageAnalysisFactory::description())))->pluck('hook')->filter()->all())->toBe([]);
});

it('carries two real comments that do the same thing, never the slot\'s own', function () {
    keptStudioSamples([
        ['text' => 'First compliment here', 'intents' => ['compliment']],
        ['text' => 'Second compliment here', 'intents' => ['compliment']],
        ['text' => 'Third compliment here', 'intents' => ['compliment']],
        ['text' => 'A joke here', 'intents' => ['joke']],
    ]);

    foreach (plannedSlots(6) as $slot) {
        expect($slot->examples)->toHaveCount(in_array('joke', $slot->intents, true) ? 0 : 2)
            ->and($slot->examples)->not->toContain('A joke here');
    }
});

it('gives every comment a Persona of its own that writes its language — its own language first — never the post\'s author', function () {
    $author = $this->personas[0];
    $russian = studioPersonaWithProfile(['languages' => ['ru']]);
    $alsoRussian = studioPersonaWithProfile(['languages' => [config('locales.default'), 'ru']]);

    $slots = plannedSlots(6, language: 'ru', leftOut: [$author->id]);
    $personas = collect($slots)->pluck('personaUserId');

    expect($personas->unique())->toHaveCount(6)
        ->and($personas)->not->toContain($author->id)
        // Russian is the first one's own language, the second's another: the first comes first.
        ->and($personas->first())->toBe($russian->id)
        ->and($personas->get(1))->toBe($alsoRussian->id)
        ->and($slots[0]->language)->toBe('ru');
});

it('gives fewer comments than asked for when fewer active Personas are left, never a deleted or limited one', function () {
    User::query()->whereKey(collect($this->personas)->slice(2)->pluck('id'))->update(['status' => UserStatus::Limited]);
    $this->personas[1]->forceFill(['status' => UserStatus::Deleted])->save();

    $slots = plannedSlots(6);

    expect(collect($slots)->pluck('personaUserId')->all())->toBe([$this->personas[0]->id]);
});

it('picks a Persona who turns up often three times as often as one who seldom does', function () {
    $regular = $this->personas[0];
    $regular->personaProfile->forceFill(['activity' => PersonaActivity::Regular])->save();

    $first = collect(range(1, 300))->map(fn (int $seed) => plannedSlots(1, seed: $seed)[0]->personaUserId);
    $share = $first->filter(fn (int $id): bool => $id === $regular->id)->count() / $first->count();

    // Three of fourteen weights: about a fifth, where one of twelve would be a twelfth.
    expect($share)->toBeGreaterThan(0.14)->toBeLessThan(0.30);
});

it('writes every comment and every reply in the post\'s language, whatever else its Persona writes', function () {
    keptStudioSamples([
        ['text' => 'Gorgeous eyes on her', 'intents' => ['compliment']],
        ...array_map(fn (int $i): array => ['text' => "Agreed with you {$i}", 'kind' => StudioSampleKind::Reply, 'intents' => ['reply_to_other']], range(1, 6)),
    ]);
    User::query()->whereKey(collect($this->personas)->pluck('id'))->update(['status' => UserStatus::Limited]);
    // The post's language, the project's default and one more, each Persona writing all three.
    [$post, $more] = array_values(array_diff(supportedLocales(), [config('locales.default')]));
    collect(range(1, 12))->each(fn () => studioPersonaWithProfile(['languages' => [$post, config('locales.default'), $more]]));

    $slots = collect(range(1, 40))->flatMap(fn (int $seed) => plannedSlots(6, language: $post, seed: $seed));

    expect($slots->pluck('language')->unique()->all())->toBe([$post])
        ->and($slots->filter->isReply())->not->toBeEmpty();
});

it('spreads the comments over minutes to hours, each reply after the comment it answers, none past the latest moment', function () {
    keptStudioSamples([
        ['text' => 'Gorgeous eyes on her', 'intents' => ['compliment']],
        ['text' => 'Agreed with you there', 'kind' => StudioSampleKind::Reply, 'intents' => ['reply_to_other']],
    ]);

    foreach (range(1, 6) as $seed) {
        $slots = collect(plannedSlots(12, seed: $seed))->keyBy('key');
        $roots = $slots->reject->isReply()->pluck('offsetSeconds')->values();

        expect($roots->first())->toBeGreaterThanOrEqual(90)->toBeLessThanOrEqual(600)
            ->and($roots->all())->toBe($roots->sort()->values()->all());

        foreach ($slots->filter->isReply() as $reply) {
            expect($reply->offsetSeconds)->toBeGreaterThan($slots[$reply->replyTo]->offsetSeconds);
        }
    }

    expect(collect(plannedSlots(12, latest: 900))->pluck('offsetSeconds')->max())->toBeLessThanOrEqual(900);
});

it('writes a comment again on the slot the thread taken in gave its Persona, answering what it answers now, in the post\'s language', function () {
    $plan = discussionReadyStudioPlan();
    $persona = $this->personas[3];
    $persona->personaProfile->forceFill(['languages' => [...$persona->personaProfile->languageCodes(), 'de']])->save();
    // Decided in another language its Persona writes, as a thread once was now and then.
    $kept = new StudioThreadSlot('c4', 'c1', 'tease', 'de', ['joke'], ['title'], ['sentence'], ['funny'], 7, null, ['An example'], $persona->id, 900);
    StudioPlanDiscussionGeneration::factory()->completed()->create([
        'studio_plan_id' => $plan->id,
        'parameters' => ['slots' => [$kept->toArray()]],
        'applied_at' => now(),
    ]);

    $again = planner()->again($plan->id, 'en', analysedPhoto(), $persona->id, 'existing_2', 1200, adults: true);

    expect($again->toArray())->toMatchArray([
        'key' => 'c1', 'reply_to' => 'existing_2', 'move' => 'tease', 'language' => 'en', 'intents' => ['joke'],
        'length' => 7, 'examples' => ['An example'], 'persona_user_id' => $persona->id, 'offset_seconds' => 1200,
    ]);

    // A Persona the thread did not give a comment at that level: a new slot of the library's replies.
    keptStudioSamples([['text' => 'Agreed with you there', 'kind' => StudioSampleKind::Reply, 'intents' => ['reply_to_other']]]);
    $fresh = planner()->again($plan->id, 'en', analysedPhoto(), $this->personas[5]->id, 'existing_2', 300, adults: true);

    expect($fresh->intents)->toBe(['reply_to_other'])
        ->and($fresh->replyTo)->toBe('existing_2')
        ->and($fresh->language)->toBe('en')
        ->and($fresh->personaUserId)->toBe($this->personas[5]->id);
});

it('writes a comment again in the post\'s language, whatever its slot was decided in and its Persona writes, a reply to a comment already under the post in that one\'s', function () {
    $plan = discussionReadyStudioPlan();
    [$replier, $answered, $commenter] = [$this->personas[3], $this->personas[1], $this->personas[4]];
    // It writes German, and Russian besides; the commenter writes no German.
    $replier->personaProfile->forceFill(['languages' => [...$replier->personaProfile->languageCodes(), 'de']])->save();
    $replier->personaProfile->forceFill(['languages' => [...$replier->personaProfile->languageCodes(), 'ru']])->save();
    StudioPlanDiscussionGeneration::factory()->completed()->create([
        'studio_plan_id' => $plan->id,
        'parameters' => ['slots' => [
            (new StudioThreadSlot('c1', null, null, 'ru', ['compliment'], ['smile'], ['sentence'], ['tender'], 5, null, [], $answered->id, 300))->toArray(),
            (new StudioThreadSlot('c2', 'c1', 'tease', 'de', ['joke'], ['title'], ['sentence'], ['funny'], 7, null, [], $replier->id, 900))->toArray(),
            (new StudioThreadSlot('c3', null, null, 'de', ['joke'], ['title'], ['sentence'], ['funny'], 6, null, [], $commenter->id, 600))->toArray(),
        ]],
        'applied_at' => now(),
    ]);

    // A reply to the thread's own Russian comment, and the German comment, are in the post's language now.
    expect(planner()->again($plan->id, 'en', analysedPhoto(), $replier->id, 'c1', 1200, adults: true)->language)->toBe('en')
        ->and(planner()->again($plan->id, 'en', analysedPhoto(), $commenter->id, null, 600, adults: true)->language)->toBe('en')
        // A boost's reply to a comment already under its post answers in that comment's language, when the site knows it.
        ->and(planner()->again($plan->id, 'en', analysedPhoto(), $replier->id, 'posted_1', 1200, adults: true, answeredLanguage: 'ru')->language)->toBe('ru')
        ->and(planner()->again($plan->id, 'en', analysedPhoto(), $commenter->id, 'posted_1', 1200, adults: true, answeredLanguage: 'ru')->language)->toBe('ru')
        ->and(planner()->again($plan->id, 'en', analysedPhoto(), $replier->id, 'posted_1', 1200, adults: true, answeredLanguage: 'xx')->language)->toBe('en');
});

it('draws the library as it is for Content Studio\'s own media with no setting at all, and keeps every slot of a member\'s post neutral unless it was checked', function (?bool $adults, bool $drawnAsItIs) {
    keptStudioSamples([
        ...array_map(fn (int $i): array => ['text' => "Horny comment {$i} here", 'intents' => ['horny'], 'abouts' => ['nothing_specific']], range(1, 4)),
        ...array_map(fn (int $i): array => ['text' => "Proposal comment {$i} here", 'intents' => ['proposal'], 'abouts' => ['smile']], range(1, 4)),
        ...array_map(fn (int $i): array => ['text' => "Body comment {$i} here", 'intents' => ['compliment'], 'abouts' => ['butt']], range(1, 4)),
        ...array_map(fn (int $i): array => ['text' => "Plain comment {$i} here", 'intents' => ['compliment'], 'abouts' => ['smile']], range(1, 4)),
    ]);
    $posted = StudioBoostThread::of(memberPublishedPost());

    // A Studio plan's whole thread asks nothing; a member's post's carries the administrator's answer.
    $slots = collect(range(1, 5))->flatMap(fn (int $seed): array => $adults === null
        ? plannedSlots(10, StudioThreadMood::Horny, seed: $seed)
        : planner($seed)->boost('en', analysedPhoto(), 10, StudioThreadMood::Horny, [], $posted, CarbonImmutable::now(), 2_592_000, $adults)['slots']);
    $needsAdults = fn (StudioThreadSlot $slot): bool => array_intersect($slot->intents, ['horny', 'proposal']) !== [] || array_intersect($slot->abouts, ['breasts', 'butt', 'legs', 'figure']) !== [];

    expect($slots)->toHaveCount(50);

    if ($drawnAsItIs) {
        expect($slots->contains($needsAdults))->toBeTrue();

        return;
    }

    expect($slots->contains($needsAdults))->toBeFalse()
        // No text of such a sample reaches the model as an example either.
        ->and($slots->flatMap(fn (StudioThreadSlot $slot): array => $slot->examples)->every(fn (string $text): bool => str_starts_with($text, 'Plain')))->toBeTrue();
})->with([
    'Content Studio\'s own media' => [null, true],
    'a member\'s post, checked' => [true, true],
    'a member\'s post, not checked' => [false, false],
]);

it('writes a comment again on a new slot, not one decided for verified adults, for a request that has not confirmed them', function () {
    $plan = discussionReadyStudioPlan();
    $persona = $this->personas[3];
    keptStudioSamples([['text' => 'Plain comment here', 'intents' => ['compliment'], 'abouts' => ['smile']]]);
    StudioPlanDiscussionGeneration::factory()->completed()->create([
        'studio_plan_id' => $plan->id,
        'parameters' => ['slots' => [(new StudioThreadSlot('c1', null, null, 'en', ['horny'], ['breasts'], ['sentence'], ['crude'], 6, null, ['A horny example'], $persona->id, 600))->toArray()]],
        'applied_at' => now(),
    ]);

    // Content Studio's own media, or a member's post checked, keep the slot.
    expect(planner()->again($plan->id, 'en', analysedPhoto(), $persona->id, null, 600, adults: true)->intents)->toBe(['horny']);

    $again = planner()->again($plan->id, 'en', analysedPhoto(), $persona->id, null, 600, adults: false);

    expect($again->intents)->toBe(['compliment'])
        ->and($again->abouts)->toBe(['smile'])
        ->and($again->examples)->not->toContain('A horny example');
});

it('carries a thread on with the built-in profiles once nothing is left to draw but a second rating', function () {
    keptStudioSamples(array_map(fn (int $i): array => ['text' => "Easy {$i} out of ten", 'intents' => ['rating']], range(1, 3)));

    $slots = plannedSlots(5);

    expect($slots)->toHaveCount(5)
        ->and(collect($slots)->filter(fn (StudioThreadSlot $slot): bool => in_array('rating', $slot->intents, true)))->toHaveCount(1);
});

it('keeps a slot as a generation keeps it, and reads back nothing that is not one', function () {
    $slot = new StudioThreadSlot('c2', 'c1', 'ask', 'ru', ['question'], ['setting'], ['question'], ['naive'], 5, 'a sea view', ['Где это?'], 7, 300, false);

    expect(StudioThreadSlot::fromArray($slot->toArray()))->toEqual($slot)
        ->and(StudioThreadSlot::listFrom([$slot->toArray(), ['key' => 'c3']]))->toBeNull()
        ->and(StudioThreadSlot::listFrom('slots'))->toBeNull();
});

it('gives a Persona that types no emoji a word or two where the sample was emoji alone', function () {
    keptStudioSamples([['text' => '🔥🔥🔥', 'intents' => ['emoji_only', 'compliment'], 'abouts' => ['nothing_specific'], 'forms' => ['emoji']]]);
    collect($this->personas)->slice(1)->each(fn ($persona) => $persona->personaProfile->forceFill(['emoji_frequency' => PersonaEmojiFrequency::Frequent])->save());

    $slots = collect(plannedSlots(12))->keyBy('personaUserId');
    $plain = $slots[$this->personas[0]->id];

    expect($plain->emojiOnly)->toBeFalse()
        ->and($plain->intents)->toBe(['compliment'])
        ->and($plain->forms)->toBe(['one_word'])
        ->and($plain->length)->toBeLessThanOrEqual(2)
        ->and($slots->except($this->personas[0]->id)->every->emojiOnly)->toBeTrue();
});

it('makes a reply drawn before there is a comment to answer a comment on the post, its labels of answering dropped', function () {
    keptStudioSamples([['text' => 'Agreed with you there', 'kind' => StudioSampleKind::Reply, 'intents' => ['reply_to_other', 'compliment'], 'abouts' => ['other_commenter', 'smile']]]);

    $first = plannedSlots(3)[0];

    expect($first->isReply())->toBeFalse()
        ->and($first->intents)->toBe(['compliment'])
        ->and($first->abouts)->toBe(['smile']);
});

it('gives a comment to a Persona whose own language it is, then to one who writes it besides, then to anyone — a boost\'s reply through the post language\'s tiers before anyone', function () {
    [$post, $answered, $other] = array_values(array_diff(supportedLocales(), [$this->personas[0]->personaProfile->languageCodes()[0]]));
    $tier = fn (array $languages, int $count): array => collect(range(1, $count))->map(fn (): int => studioPersonaWithProfile(['languages' => $languages])->id)->all();
    [$postOwn, $postBesides] = [$tier([$post, $other], 2), $tier([$other, $post], 2)];
    [$answeredOwn, $answeredBesides] = [$tier([$answered], 1), $tier([$other, $answered], 1)];
    $anyone = collect($this->personas)->pluck('id')->all();
    $picked = fn (int $seed, string $language, array $taken, ?string $postLanguage = null): ?int => (new StudioPersonaPicker(app(PersonasQuery::class), StudioRandom::seeded($seed)))->pick($language, $taken, $postLanguage)?->userId;

    foreach (range(1, 6) as $seed) {
        expect($postOwn)->toContain($picked($seed, $post, []))
            ->and($postBesides)->toContain($picked($seed, $post, $postOwn))
            ->and($picked($seed, $post, [...$postOwn, ...$postBesides]))->not->toBeIn([...$postOwn, ...$postBesides])
            // A boost's reply in the answered comment's language: its tiers, then the post's, then anyone.
            ->and($picked($seed, $answered, [], $post))->toBe($answeredOwn[0])
            ->and($picked($seed, $answered, $answeredOwn, $post))->toBe($answeredBesides[0])
            ->and($postOwn)->toContain($picked($seed, $answered, [...$answeredOwn, ...$answeredBesides], $post))
            ->and($postBesides)->toContain($picked($seed, $answered, [...$answeredOwn, ...$answeredBesides, ...$postOwn], $post))
            ->and($anyone)->toContain($picked($seed, $answered, [...$answeredOwn, ...$answeredBesides, ...$postOwn, ...$postBesides], $post));
    }
});

it('gives a boost\'s reply in another language to its writers, then to the post language\'s before anyone else', function () {
    // The twelve Personas write the post's language; one writes the answered comment's, one only a third.
    $post = $this->personas[0]->personaProfile->languageCodes()[0];
    [$answered, $third] = array_values(array_diff(supportedLocales(), [$post]));
    $answeredWriter = studioPersonaWithProfile(['languages' => [$answered]]);
    $stranger = studioPersonaWithProfile(['languages' => [$third]]);
    $postWriters = collect($this->personas)->pluck('id')->all();
    $picked = fn (int $seed, array $taken): ?int => (new StudioPersonaPicker(app(PersonasQuery::class), StudioRandom::seeded($seed)))->pick($answered, $taken, $post)?->userId;

    foreach (range(1, 8) as $seed) {
        expect($picked($seed, []))->toBe($answeredWriter->id)
            // Nobody free who writes the answered comment's language: a writer of the post's, never the stranger.
            ->and($postWriters)->toContain($picked($seed, [$answeredWriter->id]));
    }

    // Every writer of either taken: anyone left.
    expect($picked(1, [$answeredWriter->id, ...$postWriters]))->toBe($stranger->id)
        // A comment in the post's language has no other language to fall back on first.
        ->and((new StudioPersonaPicker(app(PersonasQuery::class), StudioRandom::seeded(1)))->pick($post, $postWriters, $post)?->userId)->toBeIn([$answeredWriter->id, $stranger->id]);
});

it('gives the post language\'s writers its comments first, and once none is left has the others write in the post\'s language all the same', function () {
    keptStudioSamples([
        ['text' => 'Gorgeous eyes on her', 'intents' => ['compliment']],
        ...array_map(fn (int $i): array => ['text' => "Agreed with you {$i}", 'kind' => StudioSampleKind::Reply, 'intents' => ['reply_to_other']], range(1, 6)),
    ]);
    // One Persona left that writes the post's language, and five that write only another.
    User::query()->whereKey(collect($this->personas)->slice(1)->pluck('id'))->update(['status' => UserStatus::Limited]);
    $post = $this->personas[0]->personaProfile->languageCodes()[0];
    $own = collect(supportedLocales())->first(fn (string $code): bool => $code !== $post);
    $others = collect(range(1, 5))->map(fn () => studioPersonaWithProfile(['languages' => [$own]])->id);

    foreach (range(1, 6) as $seed) {
        $slots = plannedSlots(6, language: $post, seed: $seed);

        expect($slots)->toHaveCount(6)
            ->and($slots[0]->personaUserId)->toBe($this->personas[0]->id)
            ->and($others->all())->toEqualCanonicalizing(collect($slots)->slice(1)->pluck('personaUserId')->all())
            ->and(collect($slots)->pluck('language')->unique()->all())->toBe([$post]);
    }
});

it('lets a Persona that wrote a comment already on a boost\'s post answer in its own branch, once somebody else replied there, never on the post again', function () {
    keptStudioSamples([
        ...array_map(fn (int $i): array => ['text' => "Lovely light {$i}", 'intents' => ['compliment'], 'abouts' => ['smile']], range(1, 4)),
        ...array_map(fn (int $i): array => ['text' => "Agreed with you {$i}", 'kind' => StudioSampleKind::Reply, 'intents' => ['reply_to_other'], 'abouts' => ['other_commenter']], range(1, 8)),
    ]);
    $post = memberPublishedPost('2026-12-01 00:00:00');
    [$writer, $replier] = [$this->personas[0], $this->personas[1]];
    $root = postedComment($post, '2026-12-01 00:15:00', $writer, body: 'Such calm water here.');
    $reply = postedComment($post, '2026-12-01 00:20:00', $replier, $root, 'It really is.');
    $posted = StudioBoostThread::of($post);
    $start = CarbonImmutable::parse('2026-12-01 00:10:00');
    // The one who answered is a writer of a reply, not of a comment on the post: it has no branch of its own.
    $ownBranch = $posted->personasAnsweringInOwnBranch();

    expect($ownBranch)->toBe([$writer->id]);

    $answers = 0;

    foreach (range(1, 12) as $seed) {
        $slots = planner($seed)->boost('en', analysedPhoto(), 6, StudioThreadMood::Mixed, [(int) $post->user_id, $writer->id, $replier->id], $posted, $start, 2_592_000, true, $ownBranch)['slots'];
        $own = array_values(array_filter($slots, fn (StudioThreadSlot $slot): bool => $slot->personaUserId === $writer->id));

        expect(count($own))->toBeLessThanOrEqual(1)
            ->and(collect($slots)->pluck('personaUserId'))->not->toContain($replier->id);

        foreach ($own as $slot) {
            $answers++;

            // A reply under its own comment, after the reply it answers.
            expect($slot->replyTo)->toBe('posted_1')
                ->and($start->addSeconds($slot->offsetSeconds)->greaterThan(CarbonImmutable::instance($reply->created_at)))->toBeTrue();
        }
    }

    expect($answers)->toBeGreaterThan(0);

    // Given no branch of its own to answer in, it writes nothing.
    foreach (range(1, 12) as $seed) {
        $slots = planner($seed)->boost('en', analysedPhoto(), 6, StudioThreadMood::Mixed, [(int) $post->user_id, $writer->id, $replier->id], $posted, $start, 2_592_000, true)['slots'];

        expect(collect($slots)->pluck('personaUserId'))->not->toContain($writer->id);
    }
});

it('has a Persona answer in its own branch only after a reply of somebody else\'s there, the thread\'s own when none was there yet', function () {
    keptStudioSamples(array_map(fn (int $i): array => ['text' => "Agreed with you {$i}", 'kind' => StudioSampleKind::Reply, 'intents' => ['reply_to_other'], 'abouts' => ['other_commenter']], range(1, 8)));
    $post = memberPublishedPost('2026-12-01 00:00:00');
    $writer = $this->personas[0];
    postedComment($post, '2026-12-01 00:15:00', $writer, body: 'Such calm water here.');
    $posted = StudioBoostThread::of($post);
    $answers = 0;

    foreach (range(1, 16) as $seed) {
        $slots = planner($seed)->boost('en', analysedPhoto(), 6, StudioThreadMood::Mixed, [(int) $post->user_id, $writer->id], $posted, CarbonImmutable::parse('2026-12-01 00:10:00'), 2_592_000, true, [$writer->id])['slots'];

        foreach ($slots as $index => $slot) {
            if ($slot->personaUserId !== $writer->id) {
                continue;
            }

            $answers++;
            $before = array_values(array_filter(array_slice($slots, 0, $index), fn (StudioThreadSlot $other): bool => $other->replyTo === 'posted_1'));

            // Somebody else answered its comment first, in the thread's order and in time.
            expect($slot->replyTo)->toBe('posted_1')
                ->and($before)->not->toBeEmpty()
                ->and($slot->offsetSeconds)->toBeGreaterThan(max(array_map(fn (StudioThreadSlot $other): int => $other->offsetSeconds, $before)));
        }
    }

    expect($answers)->toBeGreaterThan(0);
});

it('finds a Persona asked for by its id among however many there are, with its profile, never in the few a comment falls back on', function () {
    // More active Personas than the fallback reads at random: every one of them is found all the same.
    $many = [...collect($this->personas)->pluck('id')->all(), ...User::factory()->persona()->count(200)->create()->pluck('id')->all()];
    $limited = User::factory()->persona()->create(['status' => UserStatus::Limited]);
    $picker = new StudioPersonaPicker(app(PersonasQuery::class), StudioRandom::seeded(1));

    expect(array_map(fn (int $id): ?int => $picker->active($id)?->userId, $many))->toBe($many)
        ->and($picker->active($this->personas[0]->id)?->languages)->toBe($this->personas[0]->personaProfile->languageCodes())
        // Limited, or no Persona at all: none.
        ->and($picker->active($limited->id))->toBeNull()
        ->and($picker->active(User::factory()->create()->id))->toBeNull();
});
