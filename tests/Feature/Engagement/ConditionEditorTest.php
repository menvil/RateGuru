<?php

use App\Livewire\Admin\EngagementConditionEditor;
use App\Models\User;
use Livewire\Livewire;

/*
 * The condition editor (EngagementConditionEditor): rows built from the
 * signals, each kept to what its signal can be counted and narrowed by, the
 * condition in words as it is built, and a row's problem said under it.
 */
beforeEach(function () {
    $this->actingAs(User::factory()->admin()->create());
});

it('starts from one row, and says the condition in words', function () {
    Livewire::test(EngagementConditionEditor::class)
        ->assertSet('condition.match', 'all')
        ->assertCount('condition.rows', 1)
        ->assertSee('Voted on a post: count at least 1, all time.');
});

it('keeps a row to what its signal can be counted and narrowed by', function () {
    Livewire::test(EngagementConditionEditor::class, ['condition' => ['match' => 'all', 'rows' => [['signal' => 'vote.cast', 'count' => 'distinct_categories', 'op' => 'gte', 'value' => 3, 'filters' => ['category' => '4']]]]])
        ->call('pickSignal', 0, 'round.answered')
        // A round is not counted by category, nor narrowed by one.
        ->assertSet('condition.rows.0.count', 'count')
        ->assertSet('condition.rows.0.filters', [])
        ->call('pickCount', 0, 'accuracy')
        ->assertSet('condition.rows.0.sample', 20)
        ->call('addFilter', 0, 'outcome|right')
        ->assertSet('condition.rows.0.filters', ['outcome' => 'right'])
        ->call('removeFilter', 0, 'outcome')
        ->assertSet('condition.rows.0.filters', []);
});

it('adds rows of what must not be true, never removing the last of what must be', function () {
    Livewire::test(EngagementConditionEditor::class)
        ->call('addRow', true)
        ->assertSet('condition.rows.1.not', true)
        ->call('removeRow', 0)
        ->assertCount('condition.rows', 2)
        ->call('removeRow', 1)
        ->assertCount('condition.rows', 1);
});

it('gives a period of days its days, and a season its dates', function () {
    Livewire::test(EngagementConditionEditor::class)
        ->call('pickPeriod', 0, 'rolling')
        ->assertSet('condition.rows.0.period', ['type' => 'rolling', 'days' => 30])
        ->call('pickPeriod', 0, 'season')
        ->assertSet('condition.rows.0.period.from', now()->utc()->format('Y-m-d'));
});

it('says what is wrong with a row under it', function () {
    Livewire::test(EngagementConditionEditor::class)
        ->set('condition.rows.0.value', 2000000)
        ->assertSee('A threshold is 0 to 1,000,000, and a share 0 to 100.')
        ->assertSee('Not complete yet.');
});

it('shows each tier threshold in place of the first row', function () {
    Livewire::test(EngagementConditionEditor::class, ['tiers' => true])
        ->assertSee('count at least each tier’s threshold', false)
        ->assertDontSee('Matches about');
});

it('takes the screen condition as it holds one on every request, whatever the screen handed over', function () {
    Livewire::test(EngagementConditionEditor::class)
        // As the binding copies a screen's raw condition in: no rows at all.
        ->set('condition', ['rows' => []])
        ->call('pickSignal', 0, 'post.saved')
        ->assertSet('condition.rows.0.signal', 'post.saved')
        ->assertSet('condition.match', 'all');

    // A row as stored, its empty fields left out.
    Livewire::test(EngagementConditionEditor::class, ['condition' => ['match' => 'all', 'rows' => [['signal' => 'vote.cast', 'count' => 'count', 'op' => 'gte', 'value' => 3, 'period' => ['type' => 'all']]]]])
        ->assertSet('condition.rows.0.filters', [])
        ->assertSee('Voted on a post: count at least 3, all time.');
});

it('keeps the row tiers climb to a way of counting that can climb', function () {
    Livewire::test(EngagementConditionEditor::class, ['tiers' => true])
        ->call('pickCount', 0, 'first')
        ->assertSet('condition.rows.0.count', 'count')
        // A row of what must not be true is no row tiers climb.
        ->call('addRow', true)
        ->call('pickCount', 1, 'first')
        ->assertSet('condition.rows.1.count', 'first');

    Livewire::test(EngagementConditionEditor::class)
        ->call('pickCount', 0, 'first')
        ->assertSet('condition.rows.0.count', 'first');
});

it('is for administrators', function () {
    $this->actingAs(User::factory()->moderator()->create());

    Livewire::test(EngagementConditionEditor::class)->assertForbidden();
});
