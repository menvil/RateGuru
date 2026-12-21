<?php

use App\Actions\Translations\BatchSiteTextSuggestionsAction;
use App\Actions\Translations\DecideSiteTextSuggestionAction;
use App\Enums\SiteTextSuggestionKind;
use App\Enums\SiteTextSuggestionStatus;
use App\Models\SiteTextBatch;
use App\Models\SiteTextSuggestion;
use App\Models\User;
use App\Support\Translations\SiteTextBatchFile;

/**
 * Batches of accepted changes to the site's own text: made from what is
 * accepted and not in a batch yet, taken apart again one change at a time,
 * and handed over as a file made from the batch on every download. An
 * accepted change in a batch is taken out before it is taken back.
 */
function acceptedSuggestion(array $attributes = []): SiteTextSuggestion
{
    return SiteTextSuggestion::factory()->create([
        'status' => SiteTextSuggestionStatus::Accepted,
        'current' => trans('ui.nav.hot', [], 'bg'),
        'accepted' => 'Актуални',
        'decided_by' => User::factory()->admin(),
        'decided_at' => now(),
        ...$attributes,
    ]);
}

it('puts every accepted change not in a batch yet in a new batch, or those of one language', function () {
    $admin = User::factory()->admin()->create();
    $bg = acceptedSuggestion();
    $uk = acceptedSuggestion(['locale' => 'uk']);
    $waiting = SiteTextSuggestion::factory()->create();

    $first = app(BatchSiteTextSuggestionsAction::class)->create($admin, 'uk');
    $second = app(BatchSiteTextSuggestionsAction::class)->create($admin);

    expect($uk->fresh()->batch_id)->toBe($first->id)
        ->and($bg->fresh()->batch_id)->toBe($second->id)
        ->and($waiting->fresh()->batch_id)->toBeNull()
        ->and($first->created_by)->toBe($admin->id)
        // Nothing left to put in one.
        ->and(siteTextRefusal(fn () => app(BatchSiteTextSuggestionsAction::class)->create($admin)))->toBe('nothing_to_batch')
        ->and(SiteTextBatch::query()->count())->toBe(2);
});

it('takes a change out of its batch, the batch gone once nothing is left in it', function () {
    $admin = User::factory()->admin()->create();
    $one = acceptedSuggestion();
    $two = acceptedSuggestion(['locale' => 'uk']);
    $batch = app(BatchSiteTextSuggestionsAction::class)->create($admin);

    app(BatchSiteTextSuggestionsAction::class)->takeOut($admin, $one->id);

    expect($one->fresh()->batch_id)->toBeNull()
        ->and($one->fresh()->status)->toBe(SiteTextSuggestionStatus::Accepted)
        ->and($batch->fresh())->not->toBeNull()
        ->and(siteTextRefusal(fn () => app(BatchSiteTextSuggestionsAction::class)->takeOut($admin, $one->id)))->toBe('not_batched');

    app(BatchSiteTextSuggestionsAction::class)->takeOut($admin, (string) $two->id);

    expect($batch->fresh())->toBeNull()
        ->and(siteTextRefusal(fn () => app(BatchSiteTextSuggestionsAction::class)->takeOut($admin, 'nope')))->toBe('unknown_suggestion');
});

it('leaves batches to administrators', function () {
    $suggestion = acceptedSuggestion();

    foreach ([User::factory()->translator()->create(), User::factory()->moderator()->create()] as $user) {
        expect(siteTextRefusal(fn () => app(BatchSiteTextSuggestionsAction::class)->create($user)))->toBe('not_allowed')
            ->and(siteTextRefusal(fn () => app(BatchSiteTextSuggestionsAction::class)->takeOut($user, $suggestion->id)))->toBe('not_allowed');
    }

    expect(SiteTextBatch::query()->count())->toBe(0);
});

it('takes back no change in a batch, nor closes it by accepting another for its line, until it is taken out', function () {
    $admin = User::factory()->admin()->create();
    $accepted = acceptedSuggestion();
    $other = SiteTextSuggestion::factory()->create(['current' => trans('ui.nav.hot', [], 'bg'), 'english' => trans('ui.nav.hot', [], 'en'), 'proposed' => 'Горещи']);
    app(BatchSiteTextSuggestionsAction::class)->create($admin);
    $decide = app(DecideSiteTextSuggestionAction::class);

    expect(siteTextRefusal(fn () => $decide->reopen($admin, $accepted->id)))->toBe('batched')
        ->and(siteTextRefusal(fn () => $decide->accept($admin, $other->id)))->toBe('batched')
        ->and($accepted->fresh()->status)->toBe(SiteTextSuggestionStatus::Accepted)
        ->and($other->fresh()->status)->toBe(SiteTextSuggestionStatus::Open);

    app(BatchSiteTextSuggestionsAction::class)->takeOut($admin, $accepted->id);

    expect($decide->accept($admin, $other->id)->status)->toBe(SiteTextSuggestionStatus::Accepted)
        ->and($accepted->fresh()->status)->toBe(SiteTextSuggestionStatus::Superseded);
});

it('hands a batch over as a file of its changes — which line of which file, what it read and what it is to read — naming nobody', function () {
    $admin = User::factory()->admin()->create(['name' => 'Ada Admin']);
    $translator = User::factory()->translator()->create(['name' => 'Tom Translator']);
    acceptedSuggestion(['locale' => 'uk', 'key' => 'ui.voting.votes_count', 'current' => ':count голос|:count голоси|:count голосів', 'accepted' => ':count голос|:count голоси|:count голосів!', 'author_id' => $translator->id, 'why' => 'An exclamation.']);
    acceptedSuggestion(['author_id' => $translator->id, 'decided_by' => $admin->id]);
    acceptedSuggestion(['locale' => 'en', 'kind' => SiteTextSuggestionKind::English, 'current' => 'Hot', 'english' => null, 'accepted' => 'Trending']);
    acceptedSuggestion(['locale' => 'bg', 'key' => 'ui.nav.new', 'current' => '', 'accepted' => 'Нови']);
    $batch = app(BatchSiteTextSuggestionsAction::class)->create($admin);
    $file = app(SiteTextBatchFile::class);

    $contents = $file->contents($batch);
    $json = $file->json($batch);

    expect($file->name($batch))->toBe("rateguru-site-texts-batch-{$batch->id}.json")
        ->and(json_decode($json, true, flags: JSON_THROW_ON_ERROR))->toBe($contents)
        ->and($contents['format'])->toBe('rateguru-translation-review/1')
        ->and($contents['batch'])->toBe($batch->id)
        ->and($contents['made'])->toBe(now()->toDateString())
        ->and($contents['instructions'])->toBe(SiteTextBatchFile::INSTRUCTIONS)
        ->and(array_column($contents['changes'], 'key'))->toBe(['ui.nav.hot', 'ui.nav.new', 'ui.nav.hot', 'ui.voting.votes_count'])
        ->and($contents['changes'][0])->toBe([
            'file' => 'lang/bg/ui.php',
            'line' => 'nav.hot',
            'key' => 'ui.nav.hot',
            'locale' => 'bg',
            'kind' => 'translation',
            'was' => trans('ui.nav.hot', [], 'bg'),
            'new' => 'Актуални',
            'english' => 'Hot',
            'on_site' => false,
            'why' => null,
        ])
        // A line the language lacks is added.
        ->and($contents['changes'][1]['was'])->toBe('')
        ->and($contents['changes'][2])->toMatchArray(['file' => 'lang/en/ui.php', 'kind' => 'english', 'was' => 'Hot', 'new' => 'Trending'])
        ->and($contents['changes'][3])->toMatchArray(['new' => ':count голос|:count голоси|:count голосів!', 'why' => 'An exclamation.'])
        // The repository is public: the file names nobody.
        ->and($json)->not->toContain('Ada Admin')->not->toContain('Tom Translator')
        ->and($json)->toContain('Актуални');
});

it('makes the file from the batch as it is now, without a change taken out since', function () {
    $admin = User::factory()->admin()->create();
    $one = acceptedSuggestion();
    acceptedSuggestion(['locale' => 'uk']);
    $batch = app(BatchSiteTextSuggestionsAction::class)->create($admin);

    app(BatchSiteTextSuggestionsAction::class)->takeOut($admin, $one->id);

    expect(array_column(app(SiteTextBatchFile::class)->contents($batch)['changes'], 'locale'))->toBe(['uk']);
});

it('closes a waiting suggestion a release made outdated, even while its line\'s accepted change is in a batch', function () {
    $admin = User::factory()->admin()->create();
    acceptedSuggestion();
    app(BatchSiteTextSuggestionsAction::class)->create($admin);
    $outdated = SiteTextSuggestion::factory()->create(['current' => 'What the line read before a release', 'proposed' => 'Горещи']);

    expect(siteTextRefusal(fn () => app(DecideSiteTextSuggestionAction::class)->accept($admin, $outdated->id)))->toBe('changed')
        ->and($outdated->fresh()->status)->toBe(SiteTextSuggestionStatus::Outdated);
});
