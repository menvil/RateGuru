<?php

use App\Enums\GameVersionStatus;
use App\Enums\UserRole;
use App\Models\AccountBrowser;
use App\Models\GameAttempt;
use App\Models\GameContentSet;
use App\Models\GameRoundPersonaPick;
use App\Models\GameVersion;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Queries\Games\GameResultPercentileQuery;

/*
 * "Better than N% of players": the version's Personas on its main set and
 * every person who completed the game on that set, each once at their best,
 * said with ten results or more and the player ahead of more than half.
 */

beforeEach(function () {
    ProjectSettings::factory()->create();
    $this->draft = publishableGameDraft(2);
    $this->version = liveGame($this->draft);
});

/** People who completed the game with these matches, each a guest's browser of their own unless named. */
function playedBy(GameVersion $version, array $matches, array $attributes = []): void
{
    foreach ($matches as $count) {
        GameAttempt::factory()->completed($count)->create(['version_id' => $version->id, ...$attributes]);
    }
}

function betterThan(GameVersion $version, int $matches): ?int
{
    return app(GameResultPercentileQuery::class)->betterThan($version, $version->read(), $matches);
}

it('says the share of players a result beats once there are ten, and only when it beats more than half', function () {
    playedBy($this->version, [0, 0, 0, 0, 0, 0, 0, 1, 2, 2]);

    expect(betterThan($this->version, 2))->toBe(80)
        ->and(betterThan($this->version, 1))->toBe(70)
        ->and(betterThan($this->version, 0))->toBeNull();
});

it('says nothing with fewer than ten results to compare with', function () {
    playedBy($this->version, [0, 0, 0, 0, 0, 0, 0, 0, 2]);

    expect(betterThan($this->version, 2))->toBeNull();
});

it('counts each person once, at their best, and leaves staff and Personas out', function () {
    playedBy($this->version, [0, 0, 0, 0, 0, 0, 0, 0, 0]);
    // One guest who played twice: their best reached 2.
    playedBy($this->version, [0, 2], ['visitor_hash' => str_repeat('a', 64)]);
    $moderator = User::factory()->create(['role' => UserRole::Moderator]);
    playedBy($this->version, [0, 0, 0], ['user_id' => $moderator->id]);

    // Ten people: nine at 0 and one who reached 2 — the moderator is no player.
    expect(betterThan($this->version, 2))->toBe(90);
});

it('counts the game on the same main set in every version, and the version\'s Personas as frozen with it', function () {
    $persona = User::factory()->persona()->create();

    foreach ($this->draft['set']->rounds as $round) {
        GameRoundPersonaPick::factory()->create(['round_id' => $round->id, 'persona_user_id' => $persona->id, 'option_position' => 1]);
    }

    $second = frozenDuelVersion($this->draft, 2);
    playedBy($this->version, [0, 0, 0, 0]);
    playedBy($second, [0, 0, 0, 0, 2]);

    // Nine people across both versions and the Persona, who matched none: ten.
    expect(betterThan($second, 2))->toBe(90)
        ->and(betterThan($this->version, 2))->toBeNull();
});

it('shows the share on the result card, the player\'s own result among the players', function () {
    playedBy($this->version, array_fill(0, 10, 0));

    // Eleven people with the player: ten beaten.
    playToResult($this->draft['game']->slug, 2)
        ->assertSeeHtml('data-testid="game-better-than">Better than 90% of players<');
});

it('counts a guest\'s browser an account signed in on only as that account', function () {
    playedBy($this->version, array_fill(0, 9, 0));
    $member = User::factory()->create();
    AccountBrowser::factory()->create(['user_id' => $member->id, 'visitor_hash' => str_repeat('b', 64)]);
    // The same person: once as a guest in that browser, once signed in.
    playedBy($this->version, [0], ['visitor_hash' => str_repeat('b', 64)]);
    playedBy($this->version, [2], ['user_id' => $member->id]);

    // Ten people: nine at 0 and the member, at their best 2.
    expect(betterThan($this->version, 2))->toBe(90);
});

it('compares only versions with the same number of scoring rounds, and never says better than everyone', function () {
    playedBy($this->version, array_fill(0, 10, 0));
    $longer = GameVersion::factory()->create([
        'game_id' => $this->draft['game']->id,
        'number' => 2,
        'content_set_id' => $this->draft['set']->id,
        'flow_id' => $this->draft['flow']->id,
        'snapshot' => [...$this->version->read()->toArray(), 'rounds' => [...$this->version->read()->toArray()['rounds'], ...$this->version->read()->toArray()['rounds']]],
    ]);
    playedBy($longer, array_fill(0, 10, 4));

    // A result shown to nobody counted — staff, a preview — beats all ten here, and is said as 99%.
    expect(betterThan($this->version, 2))->toBe(99);
});

it('counts the versions of the same main set, retired ones too, and leaves out the game on another set', function () {
    playedBy($this->version, array_fill(0, 5, 0));
    $retired = frozenDuelVersion($this->draft, 2);
    $retired->forceFill(['status' => GameVersionStatus::Retired, 'retired_at' => now()])->save();
    playedBy($retired, array_fill(0, 5, 0));
    $elsewhere = GameVersion::factory()->create([
        'game_id' => $this->draft['game']->id,
        'number' => 3,
        'content_set_id' => GameContentSet::factory()->create(['game_id' => $this->draft['game']->id])->id,
        'flow_id' => $this->draft['flow']->id,
        'snapshot' => $this->version->read()->toArray(),
    ]);
    playedBy($elsewhere, array_fill(0, 30, 2));

    // Ten people on this set, all at 0; the thirty who reached 2 on another set are not among them.
    expect(betterThan($this->version, 2))->toBe(99)
        ->and(betterThan($retired, 1))->toBe(99)
        ->and($retired->scored_round_count)->toBe($this->version->scored_round_count);
});

it('shows the share on the card whatever the step once said about the score: the card shows it whenever it is drawn', function () {
    playedBy($this->version, array_fill(0, 10, 0));
    $this->draft['flow']->steps()->where('type', 'full_result')->first()->forceFill(['settings' => [...$this->draft['flow']->steps()->where('type', 'full_result')->first()->settings, 'show_score' => false]])->save();
    $shown = liveGame($this->draft);
    playedBy($shown, array_fill(0, 10, 0));

    playToResult($this->draft['game']->slug, 2)->assertSeeHtml('data-testid="game-better-than"');
});
