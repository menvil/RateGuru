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

it('names a quest’s task controls apart from its audience’s, drawn on one page', function () {
    Livewire::test(EngagementConditionEditor::class)->assertSeeHtml('id="rg-admin-condition-0-signal"');
    Livewire::test(EngagementConditionEditor::class, ['tasks' => true])
        ->assertSeeHtml('id="rg-admin-condition-task-0-signal"')
        ->assertSeeHtml('for="rg-admin-condition-task-0-signal"')
        ->assertDontSeeHtml('id="rg-admin-condition-0-signal"');
});

it('shows no members matching a challenge’s tasks, which count each member’s own days from joining', function () {
    Livewire::test(EngagementConditionEditor::class, ['tasks' => true, 'period' => ['type' => 'joined']])
        ->assertDontSee('Matches about')
        ->assertDontSee('spreads among the members');
    Livewire::test(EngagementConditionEditor::class, ['tasks' => true])->assertSee('Matches about');
});

it('keeps a quest’s task to at least once, never at most or exactly', function () {
    Livewire::test(EngagementConditionEditor::class, ['tasks' => true, 'condition' => ['match' => 'all', 'rows' => [['signal' => 'vote.cast', 'count' => 'count', 'op' => 'lte', 'value' => 0, 'filters' => []]]]])
        ->assertSet('condition.rows.0.op', 'gte')
        ->assertSet('condition.rows.0.value', 1)
        ->assertDontSeeHtml('value="lte"');
    Livewire::test(EngagementConditionEditor::class)->assertSeeHtml('value="lte"');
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

it('keeps the row tiers climb at least each tier’s threshold, and a signal counted only whether there is one said why it cannot be that row', function () {
    // A row that said "exactly" before tiers were chosen.
    Livewire::test(EngagementConditionEditor::class, ['tiers' => true, 'condition' => ['match' => 'all', 'rows' => [['signal' => 'level.reached', 'count' => 'best', 'op' => 'eq', 'value' => 3]]]])
        ->assertSet('condition.rows.0.op', 'gte')
        // Counted only whether there is one: it keeps that, and says why tiers cannot climb it.
        ->call('pickSignal', 0, 'account.registered')
        ->assertSet('condition.rows.0.count', 'first')
        ->assertSee('Tiers climb this row’s threshold: count it a way that can climb', false)
        // Another signal climbs again, as it can be counted.
        ->call('pickSignal', 0, 'level.reached')
        ->assertSet('condition.rows.0.count', 'best');
});

it('says a stored row of whether there is one as it reads: never, where it counts none', function () {
    Livewire::test(EngagementConditionEditor::class, ['condition' => ['match' => 'all', 'rows' => [
        ['signal' => 'vote.cast', 'count' => 'count', 'op' => 'gte', 'value' => 1],
        ['signal' => 'post.saved', 'count' => 'first', 'op' => 'lte', 'value' => 0],
    ]]])->assertSeeHtml('<span class="rg-admin-condition__fixed">never</span>');

    expect(EngagementConditionEditor::firstSays(['op' => 'lte', 'value' => 1, 'not' => false]))->toBe('either way')
        ->and(EngagementConditionEditor::firstSays(['op' => 'eq', 'value' => 1, 'not' => true]))->toBe('happened');
});

it('reads a stored row’s yes and no as a condition row does: "false" is no', function () {
    Livewire::test(EngagementConditionEditor::class, ['condition' => ['match' => 'all', 'rows' => [['signal' => 'round.answered', 'count' => 'count', 'op' => 'gte', 'value' => 1, 'not' => 'false', 'per_play' => 'false']]]])
        ->assertSet('condition.rows.0.not', false)
        ->assertSet('condition.rows.0.per_play', false);
});

it('stops reading members for an administrator who lost the right meanwhile', function () {
    $editor = Livewire::test(EngagementConditionEditor::class);
    auth()->user()->forceFill(['role' => 'moderator'])->save();

    $editor->call('addRow')->assertForbidden();
});

it('is for administrators', function () {
    $this->actingAs(User::factory()->moderator()->create());

    Livewire::test(EngagementConditionEditor::class)->assertForbidden();
});
