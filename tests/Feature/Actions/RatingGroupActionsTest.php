<?php

use App\Actions\Rating\CreateRatingGroupAction;
use App\Actions\Rating\UnarchiveRatingOptionAction;
use App\Actions\Rating\UpdateRatingGroupAction;
use App\Actions\Rating\UpdateRatingOptionAction;
use App\Exceptions\Rating\InvalidRatingGroupConfigurationException;
use App\Exceptions\Rating\RatingOptionIsArchivedException;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/** A group with this many active options. */
function rangedGroup(int $active, bool $isActive = true): RatingGroup
{
    $group = RatingGroup::factory()->create(['is_active' => $isActive]);
    RatingOption::factory()->count($active)->for($group, 'group')->create(['is_active' => true]);

    return $group;
}

it('creates a group inactive, refusing to start it active', function () {
    $admin = User::factory()->admin()->create();
    $data = ['key' => 'real_or_fake', 'label' => 'Real or fake', 'sort_order' => 1];

    expect(fn () => app(CreateRatingGroupAction::class)->handle($admin, [...$data, 'is_active' => true]))
        ->toThrow(InvalidRatingGroupConfigurationException::class);

    expect(app(CreateRatingGroupAction::class)->handle($admin, $data))->is_active->toBeFalse()->key->toBe('real_or_fake');
});

it('authorizes creating and changing groups inside the actions', function () {
    $moderator = User::factory()->moderator()->create();
    $group = rangedGroup(2);

    expect(fn () => app(CreateRatingGroupAction::class)->handle($moderator, ['key' => 'blocked', 'label' => 'Blocked']))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(UpdateRatingGroupAction::class)->handle($moderator, $group, ['label' => 'Blocked']))
        ->toThrow(AuthorizationException::class);

    expect(RatingGroup::query()->where('key', 'blocked')->exists())->toBeFalse()
        ->and($group->fresh()->label)->not->toBe('Blocked');
});

it('authorizes unarchiving an option inside the action', function () {
    $moderator = User::factory()->moderator()->create();
    $group = rangedGroup(4);
    $archived = RatingOption::factory()->for($group, 'group')->create(['is_active' => false, 'archived_at' => now()]);

    expect(fn () => app(UnarchiveRatingOptionAction::class)->handle($moderator, $archived))
        ->toThrow(AuthorizationException::class);

    expect($archived->fresh()->archived_at)->not->toBeNull();
});

it('refuses to switch on a group with fewer or more active options than a group takes, and keeps it as it was', function (int $active) {
    $group = rangedGroup($active, isActive: false);

    expect(fn () => app(UpdateRatingGroupAction::class)->handle(User::factory()->admin()->create(), $group, ['is_active' => true]))
        ->toThrow(InvalidRatingGroupConfigurationException::class);

    expect($group->fresh()->is_active)->toBeFalse();
})->with([
    'fewer' => [RatingGroup::FEWEST_OPTIONS - 1],
    'more' => [RatingGroup::MOST_OPTIONS + 1],
]);

it('lets an inactive group have too few options while they are made, and refuses to activate it then', function () {
    $admin = User::factory()->admin()->create();
    $group = rangedGroup(1, isActive: false);

    app(UpdateRatingGroupAction::class)->handle($admin, $group, ['label' => 'Tricks']);

    expect($group->fresh()->label)->toBe('Tricks');

    expect(fn () => app(UpdateRatingGroupAction::class)->handle($admin, $group, ['is_active' => true]))
        ->toThrow(InvalidRatingGroupConfigurationException::class);

    expect($group->fresh()->is_active)->toBeFalse();
});

it('never changes a group\'s key', function () {
    $group = rangedGroup(2);
    $key = $group->key;

    app(UpdateRatingGroupAction::class)->handle(User::factory()->admin()->create(), $group, ['key' => 'forged', 'label' => 'Renamed']);

    expect($group->fresh())->key->toBe($key)->label->toBe('Renamed');
});

it('unarchives an option inactive, leaving the group\'s active options as they were', function () {
    $group = rangedGroup(2);
    $option = RatingOption::factory()->for($group, 'group')->create(['is_active' => false, 'archived_at' => now()]);

    app(UnarchiveRatingOptionAction::class)->handle(User::factory()->admin()->create(), $option);

    expect($option->fresh())->archived_at->toBeNull()->is_active->toBeFalse()
        ->and($group->options()->active()->count())->toBe(2);
});

it('unarchives an option inactive even when it was stored active', function () {
    $group = rangedGroup(4);
    $option = RatingOption::factory()->for($group, 'group')->create(['is_active' => true, 'archived_at' => now()]);

    app(UnarchiveRatingOptionAction::class)->handle(User::factory()->admin()->create(), $option);

    expect($option->fresh())->archived_at->toBeNull()->is_active->toBeFalse();
});

it('leaves an option that is not archived as it is, rather than switching it off past the minimum', function () {
    $group = rangedGroup(2);
    $option = $group->options()->firstOrFail();

    expect(app(UnarchiveRatingOptionAction::class)->handle(User::factory()->admin()->create(), $option))->toBeFalse()
        ->and($option->fresh()->is_active)->toBeTrue()
        ->and($group->options()->active()->count())->toBe(2);
});

it('refuses to make an archived option active through an edit drawn before it was archived', function () {
    $group = rangedGroup(2);
    $option = RatingOption::factory()->for($group, 'group')->create(['is_active' => false]);
    $drawn = $option->fresh();
    $option->update(['archived_at' => now()]);

    expect(fn () => app(UpdateRatingOptionAction::class)->handle(User::factory()->admin()->create(), $drawn, ['label' => 'Back', 'is_active' => true]))
        ->toThrow(RatingOptionIsArchivedException::class);

    expect($option->fresh())->is_active->toBeFalse()->label->not->toBe('Back');
});

it('still saves an archived option\'s text while it stays inactive', function () {
    $group = rangedGroup(2);
    $option = RatingOption::factory()->for($group, 'group')->create(['is_active' => false, 'archived_at' => now()]);

    app(UpdateRatingOptionAction::class)->handle(User::factory()->admin()->create(), $option, ['label' => 'Renamed', 'is_active' => false]);

    expect($option->fresh())->label->toBe('Renamed')->archived_at->not->toBeNull();
});
