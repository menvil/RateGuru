<?php

use App\Actions\Rating\ArchiveRatingOptionAction;
use App\Actions\Rating\CreateRatingOptionAction;
use App\Actions\Rating\DeleteRatingScaleAction;
use App\Actions\Rating\SaveRatingScaleAction;
use App\Actions\Rating\SwitchRatingScaleAction;
use App\Actions\Rating\UpdateRatingOptionAction;
use App\Exceptions\Rating\InvalidRatingGroupConfigurationException;
use App\Exceptions\Rating\InvalidRatingScaleException;
use App\Models\Post;
use App\Models\PostRatingTotal;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Models\RatingScale;
use App\Models\RatingVote;
use App\Models\User;
use App\Support\Rating\RatingScaleLine;
use Illuminate\Auth\Access\AuthorizationException;

beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
    $this->group = ratingQuestionWithOwnOptions(10);
    $this->save = fn (?RatingScale $scale, array $data): RatingScale => app(SaveRatingScaleAction::class)->handle($this->admin, $this->group, $scale, $data + [
        'name' => 'Europe',
        'countries' => ['DE'],
    ]);
});

/**
 * The scale's options as the admin's form sends them back: each with its id, words and end.
 *
 * @return list<array{id: int, label: string, to: float}>
 */
function scaleOptionsAsSent(RatingScale $scale): array
{
    return $scale->fresh()->currentOptions()->map(fn (RatingOption $option): array => [
        'id' => $option->id,
        'label' => $option->label,
        'to' => $option->range_to,
    ])->all();
}

/** @return array<int, int> option id => votes, as the cards read them */
function questionTotals(RatingGroup $group): array
{
    return PostRatingTotal::query()->where('rating_group_id', $group->id)->get()
        ->groupBy('rating_option_id')
        ->map(fn ($rows): int => (int) $rows->sum('votes'))
        ->all();
}

it('adds a regional scale whose options lie end to end over the question’s own', function () {
    $scale = evenRegionalScale($this->group, ['A', 'B', 'C', 'D', 'E', 'F'], ['FR', 'de'], 'Europe sizes');

    expect($scale)
        ->key->toBe('europe_sizes')
        ->countries->toBe(['DE', 'FR'])
        ->is_active->toBeTrue()
        ->and($scale->currentOptions()->map(fn (RatingOption $option): array => [$option->label, $option->range_from, $option->range_to])->all())->toBe([
            ['A', 0.0, 1.6667],
            ['B', 1.6667, 3.3333],
            ['C', 3.3333, 5.0],
            ['D', 5.0, 6.6667],
            ['E', 6.6667, 8.3333],
            ['F', 8.3333, 10.0],
        ])
        ->and($this->group->options()->count())->toBe(10);
});

it('refuses a scale it cannot read votes by', function (array $data, string $message) {
    expect(fn () => ($this->save)(null, $data))->toThrow(InvalidRatingScaleException::class, $message);
})->with([
    'one option' => [['options' => [['label' => 'A', 'to' => 10]]], 'between 2 and 15 options'],
    'bounds out of order' => [['options' => [['label' => 'A', 'to' => 6], ['label' => 'B', 'to' => 4], ['label' => 'C', 'to' => 10]]], '“B” needs a stretch'],
    'a stretch too narrow' => [['options' => [['label' => 'A', 'to' => 0.05], ['label' => 'B', 'to' => 10]]], '“A” needs a stretch of at least 0.1'],
    'the same words twice' => [['options' => [['label' => 'A', 'to' => 5], ['label' => 'a', 'to' => 10]]], 'Two options read “a”'],
    'no words' => [['options' => [['label' => ' ', 'to' => 5], ['label' => 'B', 'to' => 10]]], 'Option 1 needs words'],
    'no country' => [['countries' => [], 'options' => [['label' => 'A', 'to' => 5], ['label' => 'B', 'to' => 10]]], 'Pick at least one country'],
    'an unknown country' => [['countries' => ['DE', 'ZZ'], 'options' => [['label' => 'A', 'to' => 5], ['label' => 'B', 'to' => 10]]], 'Unknown country codes: ZZ'],
    'no name' => [['name' => '', 'options' => [['label' => 'A', 'to' => 5], ['label' => 'B', 'to' => 10]]], 'Give the scale a name'],
    'a country that is no code' => [['countries' => [['DE']], 'options' => [['label' => 'A', 'to' => 5], ['label' => 'B', 'to' => 10]]], 'Unknown country codes: ?'],
]);

it('gives a country one scale of a question, a scale turned off taking none', function () {
    $europe = evenRegionalScale($this->group, ['S', 'M', 'L'], ['DE', 'FR']);

    expect(fn () => evenRegionalScale($this->group, ['1', '2'], ['FR', 'US'], 'Elsewhere'))
        ->toThrow(InvalidRatingScaleException::class, 'Already taken: France (in Europe)');

    app(SwitchRatingScaleAction::class)->handle($this->admin, $europe, false);
    $elsewhere = evenRegionalScale($this->group, ['1', '2'], ['FR', 'US'], 'Elsewhere');

    expect($elsewhere->countries)->toBe(['FR', 'US'])
        ->and(fn () => app(SwitchRatingScaleAction::class)->handle($this->admin, $europe, true))
        ->toThrow(InvalidRatingScaleException::class, 'Its countries see another scale now: France (in Elsewhere)');

    app(SwitchRatingScaleAction::class)->handle($this->admin, $elsewhere, false);

    expect(app(SwitchRatingScaleAction::class)->handle($this->admin, $europe, true)->is_active)->toBeTrue();
});

it('refuses a second scale of the same name', function () {
    evenRegionalScale($this->group, ['S', 'M'], ['DE']);

    expect(fn () => evenRegionalScale($this->group, ['S', 'M'], ['FR'], 'EUROPE'))
        ->toThrow(InvalidRatingScaleException::class, 'a scale named “EUROPE” already');
});

it('needs the question to have options of its own to lie over', function () {
    $group = RatingGroup::factory()->create();
    RatingOption::factory()->for($group, 'group')->create();

    expect(fn () => evenRegionalScale($group, ['S', 'M']))->toThrow(InvalidRatingScaleException::class, 'between 2 and 15 options of its own');
});

it('moves the votes cast for an option with its bounds when the options stay the same', function () {
    $scale = evenRegionalScale($this->group, ['A', 'B', 'C', 'D', 'E', 'F']);
    $b = $scale->currentOptions()->firstWhere('label', 'B');
    RatingVote::factory()->count(3)->for(Post::factory()->published())->for($this->group, 'group')->for($b, 'option')->create();

    $options = scaleOptionsAsSent($scale);
    $options[0]['to'] = 2.0;
    $options[1]['to'] = 3.5;
    $saved = ($this->save)($scale, ['options' => $options]);
    $own = $this->group->options()->ordered()->get();

    expect($saved->currentOptions()->modelKeys())->toBe(array_column($options, 'id'))
        ->and(RatingOption::query()->where('rating_scale_id', $scale->id)->whereNotNull('archived_at')->exists())->toBeFalse()
        ->and($b->fresh())->range_from->toBe(2.0)->range_to->toBe(3.5)
        // Three votes for 2.0–3.5: two thirds of each the third answer, a third the fourth.
        ->and(array_column(RatingScaleLine::forGroup($this->group->fresh())->results(questionTotals($this->group), $own->modelKeys()), 'count'))
        ->toBe([0, 0, 2, 1, 0, 0, 0, 0, 0, 0]);
});

it('archives a voted option whose stretch moves as options are added, its votes staying where they were cast', function () {
    $scale = evenRegionalScale($this->group, ['A', 'B', 'C', 'D', 'E', 'F']);
    $f = $scale->currentOptions()->firstWhere('label', 'F');
    $f->update(['label_translations' => ['ru' => 'Ф']]);
    RatingVote::factory()->count(25)->for(Post::factory()->published())->for($this->group, 'group')->for($f, 'option')->create();

    $options = scaleOptionsAsSent($scale);
    $options[5]['to'] = 9.2;
    $options[] = ['label' => 'G', 'to' => 10];
    $saved = ($this->save)($scale, ['options' => $options]);
    $current = $saved->currentOptions();
    $newF = $current->firstWhere('label', 'F');

    expect($current->pluck('label')->all())->toBe(['A', 'B', 'C', 'D', 'E', 'F', 'G'])
        // A to E were not moved: the same options, their votes where they were.
        ->and($current->take(5)->modelKeys())->toBe(array_column(array_slice($options, 0, 5), 'id'))
        ->and($f->fresh())->is_active->toBeFalse()->archived_at->not->toBeNull()->range_from->toBe(8.3333)->range_to->toBe(10.0)
        ->and($newF->id)->not->toBe($f->id)
        ->and($newF)->range_from->toBe(8.3333)->range_to->toBe(9.2)->label_translations->toBe(['ru' => 'Ф']);

    // 25 votes for the old F, 8.33–10, read in the scale now: 52% the new F, 48% G.
    $results = RatingScaleLine::forGroup($this->group->fresh())->results(questionTotals($this->group), $current->modelKeys());

    expect($results[$newF->id]['count'])->toBe(13)
        ->and($results[$current->firstWhere('label', 'G')->id]['count'])->toBe(12)
        ->and($results[$newF->id]['percent'])->toBe(52.0);
});

it('archives an option with votes taken away and deletes one without', function () {
    $scale = evenRegionalScale($this->group, ['AA', 'A', 'B', 'C']);
    [$aa, $a, $b, $c] = $scale->currentOptions()->all();
    RatingVote::factory()->for(Post::factory()->published())->for($this->group, 'group')->for($aa, 'option')->create();

    $saved = ($this->save)($scale, ['options' => [
        ['id' => $a->id, 'label' => 'A', 'to' => 5],
        ['id' => $c->id, 'label' => 'C', 'to' => 10],
    ]]);

    expect($saved->currentOptions()->pluck('label')->all())->toBe(['A', 'C'])
        ->and($aa->fresh())->not->toBeNull()->archived_at->not->toBeNull()
        ->and($b->fresh())->toBeNull()
        // Unvoted, A and C moved in place.
        ->and($saved->currentOptions()->modelKeys())->toBe([$a->id, $c->id]);
});

it('keeps a scale turned off as it was', function () {
    $scale = evenRegionalScale($this->group, ['S', 'M', 'L']);
    app(SwitchRatingScaleAction::class)->handle($this->admin, $scale, false);

    expect(fn () => ($this->save)($scale, ['options' => scaleOptionsAsSent($scale)]))
        ->toThrow(InvalidRatingScaleException::class, 'Switch it on to change it');
});

it('deletes a scale nobody answered in and turns off, never deletes, one someone did', function () {
    $empty = evenRegionalScale($this->group, ['S', 'M'], ['FR'], 'Empty');
    $answered = evenRegionalScale($this->group, ['S', 'M'], ['DE'], 'Answered');
    // An author's answer counts as an answer, the archived option's too.
    $option = $answered->currentOptions()->first();
    Post::factory()->published()->create()->authorAnswers()->create(['rating_group_id' => $this->group->id, 'rating_option_id' => $option->id]);
    $option->update(['is_active' => false, 'archived_at' => now()]);

    app(DeleteRatingScaleAction::class)->handle($this->admin, $empty);

    expect(RatingScale::query()->find($empty->id))->toBeNull()
        ->and(RatingOption::query()->where('rating_scale_id', $empty->id)->exists())->toBeFalse()
        ->and(fn () => app(DeleteRatingScaleAction::class)->handle($this->admin, $answered))
        ->toThrow(InvalidRatingScaleException::class, 'Turn it off instead');
});

it('lets the question’s own options only be renamed while it has a scale', function () {
    $scale = evenRegionalScale($this->group, ['S', 'M']);
    $first = $this->group->options()->ordered()->first();

    expect(fn () => app(CreateRatingOptionAction::class)->handle($this->admin, $this->group, ['key' => 'own_11', 'label' => '11']))
        ->toThrow(InvalidRatingGroupConfigurationException::class, 'its own options can only be renamed')
        ->and(fn () => app(ArchiveRatingOptionAction::class)->handle($this->admin, $first))
        ->toThrow(InvalidRatingGroupConfigurationException::class, 'its own options can only be renamed')
        ->and(fn () => app(UpdateRatingOptionAction::class)->handle($this->admin, $first, ['sort_order' => 999]))
        ->toThrow(InvalidRatingGroupConfigurationException::class, 'its own options can only be renamed');

    app(UpdateRatingOptionAction::class)->handle($this->admin, $first, ['label' => 'One', 'sort_order' => 10]);
    expect($first->fresh()->label)->toBe('One');

    app(DeleteRatingScaleAction::class)->handle($this->admin, $scale);
    app(ArchiveRatingOptionAction::class)->handle($this->admin, $first);
    expect($first->fresh()->archived_at)->not->toBeNull();
});

it('lets only those who may change the question change its scales', function () {
    $scale = evenRegionalScale($this->group, ['S', 'M']);
    $member = User::factory()->create();

    expect(fn () => app(SaveRatingScaleAction::class)->handle($member, $this->group, null, ['name' => 'X', 'countries' => ['FR'], 'options' => []]))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(SwitchRatingScaleAction::class)->handle($member, $scale, false))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(DeleteRatingScaleAction::class)->handle($member, $scale))
        ->toThrow(AuthorizationException::class);
});
