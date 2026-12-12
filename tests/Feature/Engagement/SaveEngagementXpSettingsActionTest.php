<?php

use App\Actions\Engagement\SaveEngagementXpSettingsAction;
use App\Enums\EngagementSignal;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Models\EngagementProfile;
use App\Models\EngagementXpEntry;
use App\Models\EngagementXpRule;
use App\Models\User;
use App\Support\Engagement\EngagementSubject;
use Carbon\CarbonImmutable;

/*
 * Saving the XP rules and the site's levels (SaveEngagementXpSettingsAction):
 * only the values given, over the rows as stored now, by an administrator who
 * may still manage Engagement, the levels checked as they will stand — and
 * from now on, never counting anyone's XP again.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00'));
    $this->admin = User::factory()->admin()->create();
});

it('writes only the values it is given, leaving the rest as stored', function () {
    app(SaveEngagementXpSettingsAction::class)->handle($this->admin, [
        'rules' => ['vote.cast' => ['xp' => 2], 'game.completed' => ['options' => ['best' => 12]]],
        'groups' => ['games' => ['daily_cap' => 250]],
        'levels' => [2 => ['name' => 'Scout']],
    ]);

    $rule = fn (string $signal): EngagementXpRule => EngagementXpRule::query()->where('signal', $signal)->sole();

    expect($rule('vote.cast'))->xp->toBe(2)->daily_limit->toBe(30)
        ->and($rule('game.completed')->options)->toBe(['finished' => 10, 'best' => 12, 'replay_percent' => 25])
        ->and(siteLevelStep(2))->name->toBe('Scout')->threshold->toBe(100);
});

it('applies from now on: XP already given stays, and the next fact gets the new value', function () {
    $member = User::factory()->create();

    engagementFact($member, EngagementSignal::VoteCast, EngagementSubject::post(1));

    app(SaveEngagementXpSettingsAction::class)->handle($this->admin, ['rules' => ['vote.cast' => ['xp' => 5]], 'levels' => [2 => ['threshold' => 3]]]);

    // Nothing is counted again on saving: the member keeps the 1 XP and level 1 until their next fact.
    expect(EngagementProfile::query()->find($member->id))->xp->toBe(1)->level->toBe(1)
        ->and(EngagementXpEntry::query()->where('user_id', $member->id)->pluck('xp')->all())->toBe([1]);

    engagementFact($member, EngagementSignal::VoteCast, EngagementSubject::post(2));

    expect(EngagementProfile::query()->find($member->id))->xp->toBe(6)->level->toBe(2);
});

it('refuses an administrator made a moderator since, and writes nothing', function () {
    // Demoted elsewhere: this copy of the account still says administrator.
    User::query()->whereKey($this->admin->id)->update(['role' => 'moderator']);

    expect(fn () => app(SaveEngagementXpSettingsAction::class)->handle($this->admin, ['rules' => ['vote.cast' => ['xp' => 9]]]))
        ->toThrow(CannotManageEngagementException::class, 'You can’t manage Engagement any more, so nothing was saved.');

    expect(EngagementXpRule::query()->where('signal', 'vote.cast')->value('xp'))->toBe(1);
});

it('refuses levels that would not climb once read with what another administrator saved, and writes nothing', function () {
    // Saved elsewhere since the caller read the levels: level 4 from 1,200.
    siteLevelStep(4)->forceFill(['threshold' => 1200])->save();

    expect(fn () => app(SaveEngagementXpSettingsAction::class)->handle($this->admin, [
        'rules' => ['vote.cast' => ['xp' => 9]],
        'levels' => [3 => ['threshold' => 1300]],
    ]))->toThrow(CannotManageEngagementException::class);

    expect(siteLevelStep(3)->threshold)->toBe(300)
        ->and(EngagementXpRule::query()->where('signal', 'vote.cast')->value('xp'))->toBe(1);
});

it('refuses what no administrator could enter', function (array $changes) {
    expect(fn () => app(SaveEngagementXpSettingsAction::class)->handle($this->admin, $changes))->toThrow(InvalidArgumentException::class);
})->with([
    'an XP over the most' => [['rules' => ['vote.cast' => ['xp' => 10_001]]]],
    'a daily limit of 0 rather than none' => [['rules' => ['vote.cast' => ['daily_limit' => 0]]]],
    'an option on another rule' => [['rules' => ['vote.cast' => ['options' => ['best' => 5]]]]],
    'an option a finished game does not read' => [['rules' => ['game.completed' => ['options' => ['bonus' => 5]]]]],
    'a replay share over 100' => [['rules' => ['game.completed' => ['options' => ['replay_percent' => 101]]]]],
    'a level with a blank name' => [['levels' => [2 => ['name' => '   ']]]],
]);
