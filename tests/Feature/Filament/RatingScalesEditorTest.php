<?php

use App\Actions\Rating\SwitchRatingScaleAction;
use App\Filament\Resources\RatingGroups\Pages\EditRatingGroup;
use App\Livewire\Admin\RatingScalesEditor;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\RatingOption;
use App\Models\RatingScale;
use App\Models\RatingVote;
use App\Models\User;
use Livewire\Livewire;

/**
 * A question's regional scales on its admin page: added and changed in a
 * drawer whose bounds lie over the question's own options, turned off and
 * on, removed while nobody answered in them; the map and the results read
 * every vote in any scale; and the question's own options can only be
 * renamed while it has one.
 */
beforeEach(function () {
    ProjectSettings::factory()->create();
    $this->actingAs(User::factory()->admin()->create());
    $this->group = ratingQuestionWithOwnOptions(10);
});

it('adds a scale from the drawer, its options split evenly over the question’s own', function () {
    $editor = Livewire::test(RatingScalesEditor::class, ['groupId' => $this->group->id])
        ->assertSee('No regional scales')
        ->call('createScale')
        ->assertSet('draftCount', 10)
        ->set('draftCount', 4)
        ->assertSet('draftOptions', [
            ['id' => null, 'label' => '', 'to' => 2.5],
            ['id' => null, 'label' => '', 'to' => 5.0],
            ['id' => null, 'label' => '', 'to' => 7.5],
            ['id' => null, 'label' => '', 'to' => 10.0],
        ])
        ->set('draftName', 'Europe')
        ->set('countryToAdd', 'DE')
        ->set('countryToAdd', 'fr')
        ->assertSet('draftCountries', ['DE', 'FR']);

    foreach (['S', 'M', 'L', 'XL'] as $index => $label) {
        $editor->set("draftOptions.{$index}.label", $label);
    }

    $editor->set('draftOptions.0.to', 3.1)
        ->call('saveScale')
        ->assertHasNoErrors()
        ->assertDispatched('rating-scales-changed')
        ->assertDispatched('rg-admin-toast', message: 'Europe added', tone: 'success', action: null)
        ->assertSet('scaleCreating', false)
        ->assertSee('Europe')
        ->assertSee('Germany, France')
        ->assertSee('Bounds moved by hand');

    $scale = RatingScale::query()->sole();

    expect($scale->countries)->toBe(['DE', 'FR'])
        ->and($scale->currentOptions()->map(fn (RatingOption $option): array => [$option->label, $option->range_from, $option->range_to])->all())
        ->toBe([['S', 0.0, 3.1], ['M', 3.1, 5.0], ['L', 5.0, 7.5], ['XL', 7.5, 10.0]]);
});

it('says in the drawer why a scale was refused, keeping what was typed', function () {
    evenRegionalScale($this->group, ['S', 'M'], ['DE']);

    Livewire::test(RatingScalesEditor::class, ['groupId' => $this->group->id])
        ->call('createScale')
        ->set('draftName', 'Germany too')
        ->set('countryToAdd', 'DE')
        ->set('draftCount', 2)
        ->set('draftOptions.0.label', 'A')
        ->set('draftOptions.1.label', 'B')
        ->call('saveScale')
        ->assertHasErrors('scale')
        ->assertSee('Already taken: Germany (in Europe)')
        ->assertSet('draftName', 'Germany too')
        ->assertSet('scaleCreating', true);

    expect(RatingScale::query()->count())->toBe(1);
});

it('changes a scale’s bounds, the votes cast for it moving with them', function () {
    $scale = evenRegionalScale($this->group, ['A', 'B', 'C', 'D', 'E', 'F']);
    $b = $scale->currentOptions()->firstWhere('label', 'B');
    RatingVote::factory()->count(2)->for(Post::factory()->published())->for($this->group, 'group')->for($b, 'option')->create();

    Livewire::test(RatingScalesEditor::class, ['groupId' => $this->group->id])
        ->call('editScale', $scale->id)
        ->assertSet('draftName', 'Europe')
        ->assertSee('Moved bounds move the votes already cast for them')
        ->assertSee('Someone answered in it: turn it off rather than remove it.')
        ->set('draftOptions.1.to', 3.5)
        ->call('saveScale')
        ->assertHasNoErrors()
        ->assertDispatched('rg-admin-toast', message: 'Europe saved', tone: 'success', action: null);

    expect($b->fresh()->range_to)->toBe(3.5);
});

it('turns a scale off and on from the drawer, and keeps one turned off as it was', function () {
    $scale = evenRegionalScale($this->group, ['S', 'M', 'L']);

    $editor = Livewire::test(RatingScalesEditor::class, ['groupId' => $this->group->id])
        ->call('editScale', $scale->id)
        ->set('draftActive', false)
        ->call('saveScale')
        ->assertDispatched('rg-admin-toast', message: 'Europe turned off', tone: 'success', action: null)
        ->assertSee('Off');

    expect($scale->fresh()->is_active)->toBeFalse();

    $editor->call('editScale', $scale->id)
        ->assertSee('Switch it on to change it')
        ->set('draftOptions.0.label', 'Small')
        ->set('draftActive', true)
        ->call('saveScale')
        ->assertDispatched('rg-admin-toast', message: 'Europe switched on', tone: 'success', action: null);

    expect($scale->fresh())->is_active->toBeTrue()
        ->and($scale->fresh()->currentOptions()->first()->label)->toBe('S');
});

it('removes a scale nobody answered in once asked twice', function () {
    $scale = evenRegionalScale($this->group, ['S', 'M']);

    Livewire::test(RatingScalesEditor::class, ['groupId' => $this->group->id])
        ->call('editScale', $scale->id)
        ->call('askToRemoveScale')
        ->assertSee('Remove Europe')
        ->call('removeScale')
        ->assertDispatched('rg-admin-toast', message: 'Europe removed', tone: 'success', action: null)
        ->assertDispatched('rating-scales-changed');

    expect(RatingScale::query()->exists())->toBeFalse();
});

it('shows the results over every post in the scale picked, and where the votes were cast', function () {
    $scale = evenRegionalScale($this->group, ['A', 'B', 'C', 'D', 'E', 'F']);
    RatingVote::factory()->count(5)->for(Post::factory()->published())->for($this->group, 'group')->for($scale->currentOptions()->firstWhere('label', 'E'), 'option')->create();

    Livewire::test(RatingScalesEditor::class, ['groupId' => $this->group->id])
        ->assertViewHas('results', fn (array $results): bool => array_column($results['rows'], 'count') === [0, 0, 0, 0, 0, 0, 1, 3, 1, 0]
            && $results['from'] === [['name' => 'Europe', 'votes' => 5]])
        ->set('resultsIn', (string) $scale->id)
        ->assertViewHas('results', fn (array $results): bool => array_column($results['rows'], 'count') === [0, 0, 0, 0, 5, 0])
        ->assertSee('Scale map');
});

it('saves whether the question’s own options read the same in every language as it is switched', function () {
    Livewire::test(RatingScalesEditor::class, ['groupId' => $this->group->id])
        ->set('ownSame', true)
        ->assertDispatched('rg-admin-toast', message: 'Own options read the same in every language', tone: 'success', action: null);

    expect($this->group->fresh()->same_in_every_language)->toBeTrue();
});

it('lets the question’s own options only be renamed on its page while it has a scale', function () {
    evenRegionalScale($this->group, ['S', 'M']);
    $first = $this->group->options()->ordered()->first();

    Livewire::test(EditRatingGroup::class, ['record' => $this->group->id])
        ->assertSee('Regional scales lie over these options')
        ->call('createOption')
        ->assertDispatched('rg-admin-toast', fn (string $event, array $params): bool => str_contains($params['message'], 'can be renamed, but not added'))
        ->call('askToArchive', $first->id)
        ->assertSet('confirming', null)
        ->call('editOption', $first->id)
        ->set('draftOptionLabel', 'One')
        ->call('saveOption')
        ->assertHasNoErrors();

    expect($first->fresh())->label->toBe('One')->archived_at->toBeNull();
});

it('applies only the switch the admin moved, never one another admin moved meanwhile', function () {
    $scale = evenRegionalScale($this->group, ['S', 'M', 'L']);
    $other = User::factory()->admin()->create();

    // Open while on; turned off by someone else; saved with the switch untouched: refused, still off.
    $editor = Livewire::test(RatingScalesEditor::class, ['groupId' => $this->group->id])->call('editScale', $scale->id);
    app(SwitchRatingScaleAction::class)->handle($other, $scale, false);
    $editor->set('draftOptions.0.label', 'Small')->call('saveScale')->assertHasErrors('scale');

    expect($scale->fresh()->is_active)->toBeFalse();

    // Open while off; switched on by someone else; saved with the switch untouched: still on.
    $editor = Livewire::test(RatingScalesEditor::class, ['groupId' => $this->group->id])->call('editScale', $scale->id);
    app(SwitchRatingScaleAction::class)->handle($other, $scale, true);
    $editor->call('saveScale')->assertHasNoErrors();

    expect($scale->fresh()->is_active)->toBeTrue();
});

it('offers no Remove for a scale an author answered in, though nobody voted', function () {
    $scale = evenRegionalScale($this->group, ['S', 'M']);
    Post::factory()->published()->create()->authorAnswers()->create(['rating_group_id' => $this->group->id, 'rating_option_id' => $scale->currentOptions()->first()->id]);

    Livewire::test(RatingScalesEditor::class, ['groupId' => $this->group->id])
        ->call('editScale', $scale->id)
        ->assertSee('Someone answered in it: turn it off rather than remove it.');
});

it('puts Sort and Active back after a scale added meanwhile refuses them, so the option can still be renamed', function () {
    $first = $this->group->options()->ordered()->first();
    $page = Livewire::test(EditRatingGroup::class, ['record' => $this->group->id])
        ->call('editOption', $first->id)
        ->set('draftOptionSort', 999);

    // Another administrator adds a scale while the drawer is open.
    evenRegionalScale($this->group, ['S', 'M']);

    $page->call('saveOption')
        ->assertHasErrors('draftOptionActive')
        ->assertSet('draftOptionSort', $first->sort_order)
        ->set('draftOptionLabel', 'One')
        ->call('saveOption')
        ->assertHasNoErrors();

    expect($first->fresh())->label->toBe('One')->sort_order->toBe($first->sort_order);
});

it('reads the question’s own options again when the page around it changes them', function () {
    $editor = Livewire::test(RatingScalesEditor::class, ['groupId' => $this->group->id])
        ->assertViewHas('length', 10);

    $this->group->options()->ordered()->first()->update(['is_active' => false]);

    $editor->dispatch('rating-options-changed')
        ->assertViewHas('length', 9);
});

it('tells its scales card when the page saves, switches, archives, unarchives or deletes an option', function () {
    [$first, $second, $third] = $this->group->options()->ordered()->take(3)->get()->all();
    $third->update(['is_active' => false, 'archived_at' => now()]);
    $page = Livewire::test(EditRatingGroup::class, ['record' => $this->group->id]);

    $page->call('editOption', $first->id)->set('draftOptionLabel', 'One')->call('saveOption')->assertDispatched('rating-options-changed');
    $page->call('deactivateOption', $second->id)->assertDispatched('rating-options-changed');
    $page->call('archiveOption', $second->id)->assertDispatched('rating-options-changed');
    $page->call('unarchiveOption', $third->id)->assertDispatched('rating-options-changed');
    $page->call('deleteOption', $third->id)->assertDispatched('rating-options-changed');

    expect(RatingOption::query()->find($third->id))->toBeNull();
});

it('turns a scale off from the drawer whatever the draft holds', function () {
    $scale = evenRegionalScale($this->group, ['S', 'M', 'L']);

    Livewire::test(RatingScalesEditor::class, ['groupId' => $this->group->id])
        ->call('editScale', $scale->id)
        ->set('draftOptions.0.label', '')
        ->set('draftActive', false)
        ->call('saveScale')
        ->assertHasNoErrors()
        ->assertDispatched('rg-admin-toast', message: 'Europe turned off', tone: 'success', action: null);

    expect($scale->fresh())->is_active->toBeFalse()
        ->and($scale->fresh()->currentOptions()->first()->label)->toBe('S');
});

it('asks before removing a scale even when the call skips the question', function () {
    $scale = evenRegionalScale($this->group, ['S', 'M']);

    $editor = Livewire::test(RatingScalesEditor::class, ['groupId' => $this->group->id])
        ->call('editScale', $scale->id)
        ->call('removeScale')
        ->assertSet('confirmingRemove', true);

    expect(RatingScale::query()->find($scale->id))->not->toBeNull();

    $editor->call('removeScale');

    expect(RatingScale::query()->find($scale->id))->toBeNull();
});
