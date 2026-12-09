<?php

use App\Actions\Studio\ExcludeStudioSampleAction;
use App\Actions\Studio\RestoreStudioSampleAction;
use App\Enums\StudioSampleKind;
use App\Models\StudioSample;
use App\Models\StudioSampleImport;
use App\Models\User;
use App\Queries\Studio\StudioSamplesQuery;
use App\Support\StudioAi\StudioSampleLabels;
use App\Support\StudioAi\StudioSampleLibraryCache;
use Illuminate\Support\Facades\DB;

/**
 * The sample library as the generation and its page read it: samples picked
 * at random by kind, language and intent from the kept ones not removed —
 * each as likely as any other, never by ORDER BY RANDOM() — what the library
 * holds per language and per kind, the page's statistics kept until the
 * library changes, and the page's list, searched, narrowed and paged by a
 * unique order.
 */
function sampleLibraryQuery(): StudioSamplesQuery
{
    return app(StudioSamplesQuery::class);
}

/** @param  list<StudioSample>  $samples @return list<int> */
function pickedSampleIds(array $samples): array
{
    return array_map(fn (StudioSample $sample): int => $sample->id, $samples);
}

it('picks only kept samples still in the library, of the kind asked for — a comment’s request taking replies', function () {
    $comment = StudioSample::factory()->kind(StudioSampleKind::Comment)->create();
    $reply = StudioSample::factory()->kind(StudioSampleKind::Reply)->create();
    $title = StudioSample::factory()->kind(StudioSampleKind::Title)->create();
    StudioSample::factory()->kind(StudioSampleKind::Comment)->excluded()->create();
    StudioSample::factory()->kind(StudioSampleKind::Comment)->pending()->create();

    expect(pickedSampleIds(sampleLibraryQuery()->pick(StudioSampleKind::Comment, null, [], 10)))->toEqualCanonicalizing([$comment->id, $reply->id])
        ->and(pickedSampleIds(sampleLibraryQuery()->pick(StudioSampleKind::Reply, null, [], 10)))->toBe([$reply->id])
        ->and(pickedSampleIds(sampleLibraryQuery()->pick(StudioSampleKind::Title, null, [], 10)))->toBe([$title->id])
        ->and(sampleLibraryQuery()->pick(StudioSampleKind::Description, null, [], 10))->toBe([]);
});

it('narrows a pick by language and by any of the intents asked for', function () {
    $english = StudioSample::factory()->create(['language' => 'en', 'intents' => ['joke', 'compliment']]);
    $german = StudioSample::factory()->create(['language' => 'de', 'intents' => ['question']]);
    $other = StudioSample::factory()->create(['language' => 'en', 'intents' => ['horny']]);

    expect(pickedSampleIds(sampleLibraryQuery()->pick(StudioSampleKind::Comment, 'de', [], 10)))->toBe([$german->id])
        ->and(pickedSampleIds(sampleLibraryQuery()->pick(StudioSampleKind::Comment, null, ['joke'], 10)))->toBe([$english->id])
        ->and(pickedSampleIds(sampleLibraryQuery()->pick(StudioSampleKind::Comment, null, ['question', 'joke'], 10)))->toEqualCanonicalizing([$english->id, $german->id])
        ->and(pickedSampleIds(sampleLibraryQuery()->pick(StudioSampleKind::Comment, 'en', ['horny', 'question'], 10)))->toBe([$other->id])
        // An intent that is no label matches nothing, rather than everything.
        ->and(sampleLibraryQuery()->pick(StudioSampleKind::Comment, null, ['made_up'], 10))->toBe([])
        ->and(sampleLibraryQuery()->pick(StudioSampleKind::Comment, null, [], 0))->toBe([]);
});

it('leaves out, before it draws, every sample only a photo of verified adults may be written on — both ways of drawing', function () {
    $needsAdults = [
        StudioSample::factory()->create(['intents' => ['horny']]),
        StudioSample::factory()->create(['intents' => ['compliment', 'proposal']]),
        StudioSample::factory()->create(['intents' => ['compliment'], 'abouts' => ['smile', 'butt']]),
    ];
    $neutral = StudioSample::factory()->count(3)->create(['intents' => ['compliment'], 'abouts' => ['smile']])->pluck('id')->all();
    $everyId = [...pickedSampleIds($needsAdults), ...$neutral];

    expect(pickedSampleIds(sampleLibraryQuery()->pick(StudioSampleKind::Comment, null, [], 10, neutralOnly: true)))->toEqualCanonicalizing($neutral)
        // Asked for one, a neutral sample is always the one drawn, however many others there are.
        ->and(pickedSampleIds(sampleLibraryQuery()->pick(StudioSampleKind::Comment, null, [], 1, neutralOnly: true)))->each->toBeIn($neutral)
        ->and(pickedSampleIds(sampleLibraryQuery()->pick(StudioSampleKind::Comment, null, [], 10)))->toEqualCanonicalizing($everyId);

    // Past the whole set too, drawn one a time from random points along the key.
    $query = new StudioSamplesQuery(pickWholeSet: 2);

    for ($draw = 0; $draw < 30; $draw++) {
        expect(pickedSampleIds($query->pick(StudioSampleKind::Comment, null, [], 2, neutralOnly: true)))->not->toBeEmpty()->each->toBeIn($neutral);
    }
});

it('draws every matching sample as likely as any other, however its random key falls', function () {
    // Keys bunched at one end: a walk from a random point would start at the first nineteen times in twenty.
    $samples = collect([0.01, 0.02, 0.03, 0.04, 0.05])->map(fn (float $key): StudioSample => StudioSample::factory()->create(['random_key' => $key]));
    StudioSample::factory()->kind(StudioSampleKind::Title)->create();
    $drawn = array_fill_keys($samples->pluck('id')->all(), 0);

    DB::enableQueryLog();

    for ($draw = 0; $draw < 500; $draw++) {
        $picked = sampleLibraryQuery()->pick(StudioSampleKind::Comment, null, [], 1);
        $drawn[$picked[0]->id]++;
    }

    // 100 expected each; 60 and 140 are more than four standard deviations away.
    foreach ($drawn as $id => $times) {
        expect($times)->toBeGreaterThan(60, "sample {$id} was drawn {$times} times")->toBeLessThan(140);
    }

    foreach (DB::getQueryLog() as $logged) {
        expect(strtolower($logged['query']))->not->toContain('random(')->not->toContain('rand(');
    }
});

it('picks different samples, as many as asked for or as there are, in no fixed groups', function () {
    $ids = StudioSample::factory()->count(6)->create()->pluck('id')->all();
    $groups = [];

    for ($draw = 0; $draw < 100; $draw++) {
        $picked = pickedSampleIds(sampleLibraryQuery()->pick(StudioSampleKind::Comment, null, [], 3));

        expect($picked)->toHaveCount(3)
            ->and(array_unique($picked))->toHaveCount(3)
            ->and(array_diff($picked, $ids))->toBe([]);

        sort($picked);
        $groups[implode(',', $picked)] = true;
    }

    expect(pickedSampleIds(sampleLibraryQuery()->pick(StudioSampleKind::Comment, null, [], 10)))->toEqualCanonicalizing($ids)
        // Twenty threes can be drawn from six; a walk along the key gives only six.
        ->and(count($groups))->toBeGreaterThan(6);
});

it('picks one sample a time from random points once more samples match than it reads the ids of', function () {
    $ids = StudioSample::factory()->count(8)->create()->pluck('id')->all();
    StudioSample::factory()->kind(StudioSampleKind::Title)->create();
    $query = new StudioSamplesQuery(pickWholeSet: 3);
    $first = [];

    for ($draw = 0; $draw < 100; $draw++) {
        $picked = pickedSampleIds($query->pick(StudioSampleKind::Comment, null, [], 3));

        expect(count($picked))->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual(3)
            ->and(array_unique($picked))->toHaveCount(count($picked))
            ->and(array_diff($picked, $ids))->toBe([]);

        $first[$picked[0]] = true;
    }

    expect(count($first))->toBeGreaterThan(1);
});

it('gives every sample written a random key in [0, 1)', function () {
    foreach (range(1, 200) as $draw) {
        expect(StudioSample::newRandomKey())->toBeGreaterThanOrEqual(0.0)->toBeLessThan(1.0);
    }
});

it('counts the library’s samples per language, the most first', function () {
    StudioSample::factory()->count(2)->create(['language' => 'de']);
    StudioSample::factory()->count(3)->create(['language' => 'en']);
    StudioSample::factory()->create(['language' => 'ru']);
    StudioSample::factory()->excluded()->create(['language' => 'ru']);
    StudioSample::factory()->pending()->create(['language' => 'fr']);

    expect(sampleLibraryQuery()->languages())->toBe(['en' => 3, 'de' => 2, 'ru' => 1]);
});

it('works out a kind’s shares of each label, its words and its emoji, that kind alone', function () {
    StudioSample::factory()->text('one')->create(['intents' => ['joke'], 'abouts' => ['smile'], 'forms' => ['one_word'], 'tones' => ['funny']]);
    StudioSample::factory()->text('two words 😍')->create(['intents' => ['joke', 'compliment'], 'abouts' => [], 'forms' => ['fragment'], 'tones' => ['funny']]);
    StudioSample::factory()->text('three more words')->create(['intents' => ['compliment'], 'abouts' => ['smile'], 'forms' => ['sentence'], 'tones' => []]);
    StudioSample::factory()->text('this one has four five')->create(['intents' => [], 'abouts' => ['eyes'], 'forms' => ['sentence'], 'tones' => ['dry']]);
    StudioSample::factory()->kind(StudioSampleKind::Reply)->text('a reply is apart')->create();
    StudioSample::factory()->text('in German')->create(['language' => 'de']);

    $stats = sampleLibraryQuery()->stats(StudioSampleKind::Comment, 'en');

    expect($stats['total'])->toBe(4)
        ->and($stats['median_words'])->toBe(3)
        ->and($stats['p90_words'])->toBe(5)
        ->and($stats['emoji_share'])->toBe(0.25)
        ->and($stats['shares']['intent']['joke'])->toBe(0.5)
        ->and($stats['shares']['intent']['compliment'])->toBe(0.5)
        ->and($stats['shares']['intent']['horny'])->toBe(0.0)
        ->and(array_keys($stats['shares']['intent']))->toBe(StudioSampleLabels::INTENTS)
        ->and($stats['shares']['about']['smile'])->toBe(0.5)
        ->and($stats['shares']['form']['sentence'])->toBe(0.5)
        ->and($stats['shares']['tone']['funny'])->toBe(0.5)
        ->and(sampleLibraryQuery()->stats(StudioSampleKind::Comment, null)['total'])->toBe(5)
        ->and(sampleLibraryQuery()->stats(StudioSampleKind::Comment, 'en', ['joke'])['total'])->toBe(2)
        ->and(sampleLibraryQuery()->stats(StudioSampleKind::Reply, null)['total'])->toBe(1);
});

it('says a kind with no samples has none, with no words to tell', function () {
    $stats = sampleLibraryQuery()->stats(StudioSampleKind::Description, null);

    expect($stats['total'])->toBe(0)
        ->and($stats['median_words'])->toBeNull()
        ->and($stats['p90_words'])->toBeNull()
        ->and($stats['emoji_share'])->toBe(0.0)
        ->and($stats['shares']['tone']['dry'])->toBe(0.0)
        ->and(sampleLibraryQuery()->stats(StudioSampleKind::Comment, null, ['made_up'])['total'])->toBe(0);
});

it('keeps the page’s statistics for the same filters until the library changes', function () {
    $sample = StudioSample::factory()->create();
    $admin = User::factory()->admin()->create();

    expect(sampleLibraryQuery()->cachedStatsByKind(null)['comment']['total'])->toBe(1);

    // Written behind the library's back: the figure kept for these filters stands.
    StudioSample::factory()->create();
    expect(sampleLibraryQuery()->cachedStatsByKind(null)['comment']['total'])->toBe(1)
        ->and(sampleLibraryQuery()->cachedStatsByKind('en')['comment']['total'])->toBe(2);

    // A change through the library is read at once.
    app(ExcludeStudioSampleAction::class)->handle($admin, $sample->id);
    expect(sampleLibraryQuery()->cachedStatsByKind(null)['comment']['total'])->toBe(1);

    app(RestoreStudioSampleAction::class)->handle($admin, $sample->id);
    expect(sampleLibraryQuery()->cachedStatsByKind(null)['comment']['total'])->toBe(2);

    // And none is kept for longer than a minute.
    StudioSample::factory()->create();
    $this->travel(StudioSampleLibraryCache::SECONDS + 1)->seconds();
    expect(sampleLibraryQuery()->cachedStatsByKind(null)['comment']['total'])->toBe(3);
});

it('counts the library, its languages and the imports waiting for review', function () {
    StudioSample::factory()->count(2)->create(['language' => 'en']);
    StudioSample::factory()->create(['language' => 'de']);
    StudioSample::factory()->excluded()->create(['language' => 'ru']);
    StudioSampleImport::factory()->review()->count(2)->create();

    expect(sampleLibraryQuery()->headerStats())->toBe(['samples' => 3, 'languages' => 2, 'waiting' => 2]);
});

it('lists the library newest first, 25 a page, every sample once across pages', function () {
    $ids = StudioSample::factory()->count(30)->create()->pluck('id')->sortDesc()->values()->all();

    $first = sampleLibraryQuery()->paginate('', null, null, null, false, 1);
    $second = sampleLibraryQuery()->paginate('', null, null, null, false, 2);

    expect($first->total())->toBe(30)
        ->and($first->perPage())->toBe(25)
        ->and([...collect($first->items())->pluck('id')->all(), ...collect($second->items())->pluck('id')->all()])->toBe($ids);
});

it('searches the text literally and narrows by kind, language, intent and removal', function () {
    $percent = StudioSample::factory()->text('100% agree')->create();
    $plain = StudioSample::factory()->text('1000 agree')->create();
    $title = StudioSample::factory()->kind(StudioSampleKind::Title)->text('Sunset')->create(['language' => 'de', 'intents' => ['rating']]);
    $removed = StudioSample::factory()->text('gone one')->excluded()->create();
    StudioSample::factory()->pending()->text('pending one')->create();

    $ids = fn (string $search = '', ?StudioSampleKind $kind = null, ?string $language = null, ?string $intent = null, bool $removed = false): array => collect(sampleLibraryQuery()->paginate($search, $kind, $language, $intent, $removed, 1)->items())->pluck('id')->all();

    expect($ids('0% AG'))->toBe([$percent->id])
        ->and($ids('agree'))->toBe([$plain->id, $percent->id])
        ->and($ids('', StudioSampleKind::Title))->toBe([$title->id])
        ->and($ids('', null, 'de'))->toBe([$title->id])
        ->and($ids('', null, null, 'rating'))->toBe([$title->id])
        ->and($ids('', null, null, null, true))->toBe([$removed->id])
        ->and($ids('one'))->toBe([]);
});

it('lists every open import newest first, then the few decided last', function () {
    $saved = StudioSampleImport::factory()->saved()->count(7)->create();
    $review = StudioSampleImport::factory()->review()->create();
    $failed = StudioSampleImport::factory()->failed()->create();
    $queued = StudioSampleImport::factory()->create();

    $listed = sampleLibraryQuery()->imports()->pluck('id')->all();

    expect(array_slice($listed, 0, 3))->toBe([$queued->id, $failed->id, $review->id])
        ->and(array_slice($listed, 3))->toHaveCount(StudioSamplesQuery::RECENTLY_DECIDED)
        ->and(array_diff(array_slice($listed, 3), $saved->pluck('id')->all()))->toBe([]);
});

it('tells which of an import’s samples the library already keeps, a removed one included', function () {
    StudioSample::factory()->text('Known text')->create();
    StudioSample::factory()->text('once removed')->excluded()->create();
    $import = StudioSampleImport::factory()->review()->create();
    $known = StudioSample::factory()->pending($import)->text('known   TEXT')->create();
    $removed = StudioSample::factory()->pending($import)->text('Once removed')->create();
    $new = StudioSample::factory()->pending($import)->text('brand new')->create();

    $review = sampleLibraryQuery()->review($import->id);

    expect($review['samples']->pluck('id')->all())->toBe([$known->id, $removed->id, $new->id])
        ->and($review['inLibrary'])->toBe([$known->id => true, $removed->id => true]);
});
