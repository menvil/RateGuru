<?php

use App\Exceptions\Rating\InvalidRatingGroupConfigurationException;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Support\Rating\RatingConfigurationManager;

it('fails when a rating group has fewer active options than a group takes', function () {
    $group = RatingGroup::factory()->create();
    RatingOption::factory()->for($group, 'group')->create(['is_active' => true]);

    app(RatingConfigurationManager::class)
        ->validateGroupHasAllowedOptionCount($group);
})->throws(InvalidRatingGroupConfigurationException::class);

it('fails when a rating group has more active options than a group takes', function () {
    $group = RatingGroup::factory()->create();
    RatingOption::factory()->count(RatingGroup::MOST_OPTIONS + 1)->for($group, 'group')->create(['is_active' => true]);

    app(RatingConfigurationManager::class)
        ->validateGroupHasAllowedOptionCount($group);
})->throws(InvalidRatingGroupConfigurationException::class);

it('accepts rating groups at the active option count boundaries', function (int $activeOptionCount) {
    $group = RatingGroup::factory()->create();
    RatingOption::factory()->count($activeOptionCount)->for($group, 'group')->create([
        'is_active' => true,
    ]);

    app(RatingConfigurationManager::class)
        ->validateGroupHasAllowedOptionCount($group);

    expect(true)->toBeTrue();
})->with([RatingGroup::FEWEST_OPTIONS, RatingGroup::MOST_OPTIONS]);

it('does not count inactive rating options', function () {
    // The most active options a group takes and inactive ones besides: counted with them, the group would have too many.
    $group = RatingGroup::factory()->create();
    RatingOption::factory()->count(RatingGroup::MOST_OPTIONS)->for($group, 'group')->create(['is_active' => true]);
    RatingOption::factory()->count(5)->for($group, 'group')->create(['is_active' => false]);

    app(RatingConfigurationManager::class)
        ->validateGroupHasAllowedOptionCount($group);

    expect(true)->toBeTrue();
});
