<?php

use App\Enums\GameAudience;
use App\Enums\GameDuelGateMode;
use App\Filament\Resources\Games\Pages\GameAnalytics;
use App\Models\AccountAttribution;
use App\Models\GameAttempt;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Queries\Games\GameMetricsQuery;
use App\Support\Games\Analytics\GameMetricsScope;
use Carbon\CarbonImmutable;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * A version's Duel step by step in the game's analytics: the people its
 * result was shown to, those who took the challenge, fought each rival, met
 * the gate and went on without saving, lost and played a rematch, beat the
 * boss, and clicked the save block on each screen.
 */

beforeEach(function () {
    ProjectSettings::factory()->create();
    $this->draft = publishableGameDraft(1);
    $alex = User::factory()->persona()->create(['username' => 'alex']);
    $boss = User::factory()->persona()->create(['username' => 'jessica']);
    $first = duelSetAnsweredBy($this->draft, 'Duel A', $alex, 1);
    $last = duelSetAnsweredBy($this->draft, 'Duel B', $boss, 1);
    $rematch = duelSetAnsweredBy($this->draft, 'Rematch', $alex, 1);
    addDuelStep($this->draft, "{$alex->id}:{$first->id},{$boss->id}:{$last->id}", (string) $rematch->id);
    $this->version = liveDuelGame($this->draft);
});

/** A guest's play, in a browser of its own — no attempt of another session to resume — as far as the result. */
function ladderGuest(string $slug, string $browser): Testable
{
    session()->flush();

    return playToResult($slug, 1, $browser);
}

it('counts the people at each step of the ladder', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-05 12:00:00'));
    $slug = $this->draft['game']->slug;
    // One goes on from the result without the Duel.
    ladderGuest($slug, str_repeat('a', 40))->call('continue');
    // One loses to the first rival, takes the rematch and loses it too.
    ladderGuest($slug, str_repeat('b', 40))->call('acceptDuel')->call('fight')->call('choose', 1, 0)->call('next')
        ->call('rematch')->call('choose', 1, 0)->call('next');
    // One beats the first rival, meets the gate, goes on without saving and beats the boss, saving from the win.
    ladderGuest($slug, str_repeat('c', 40))->call('acceptDuel')->call('fight')->call('choose', 0, 0)->call('next')
        ->call('fight')->call('skipGate')->call('choose', 0, 0)->call('next')
        ->call('signUpStarted', 'google', 'win');

    $ladder = app(GameMetricsQuery::class)->ladder(new GameMetricsScope((int) $this->version->game_id, GameAudience::Anonymous, CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-09')), (int) $this->version->id);

    expect($ladder)->toMatchArray([
        'result' => 3,
        'accepted' => 2,
        'fought' => [0 => 2, 1 => 1],
        'gate' => 1,
        'dismissed' => 1,
        // Fights: the first rival lost to twice, one rematch played.
        'losses' => 2,
        'rematches' => 1,
        'champions' => 1,
        'saves' => ['win' => 1],
        'confirmed' => 0,
    ]);
});

it('credits the Duel only with confirmed accounts signed up after the play entered it', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-05 12:00:00'));
    ladderGuest($this->draft['game']->slug, str_repeat('e', 40))->call('acceptDuel');
    $attempt = GameAttempt::query()->latest('id')->firstOrFail();
    $credited = ['credited_attempt_id' => $attempt->id];

    // Confirmed, signed up after the Duel: counted.
    AccountAttribution::factory()->confirmed()->create([...$credited, 'signed_up_at' => '2026-11-05 12:10:00']);
    // Signed up before the play entered the Duel: not the Duel's.
    AccountAttribution::factory()->confirmed()->create([...$credited, 'signed_up_at' => '2026-11-05 11:50:00']);
    // Never confirmed: not counted.
    AccountAttribution::factory()->create([...$credited, 'signed_up_at' => '2026-11-05 12:20:00']);

    $ladder = app(GameMetricsQuery::class)->ladder(new GameMetricsScope((int) $this->version->game_id, GameAudience::Anonymous, CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-09')), (int) $this->version->id);

    expect($ladder['confirmed'])->toBe(1);
});

it('shows no Not now where the gate lets a guest go on only with an account', function () {
    $duel = collect($this->version->read()->toArray()['flow']['steps'])->firstWhere('type', 'duel');
    changeDuelSettings($this->version, ['settings' => [...$duel['settings'], 'gate_mode' => GameDuelGateMode::AccountOnly->value]]);
    ladderGuest($this->draft['game']->slug, str_repeat('f', 40))->call('acceptDuel')->call('fight')->call('choose', 0, 0)->call('next');
    session()->flush();
    $this->actingAs($this->draft['admin']);

    Livewire::test(GameAnalytics::class, ['record' => $this->draft['game']->id])
        ->assertSeeInOrder(['Met the gate', 'Beat the boss'])
        ->assertDontSee('fought on without saving');
});

it('draws the ladder on the version\'s analytics', function () {
    ladderGuest($this->draft['game']->slug, str_repeat('d', 40))->call('acceptDuel')->call('fight')->call('choose', 0, 0)->call('next');
    session()->flush();
    $this->actingAs($this->draft['admin']);

    Livewire::test(GameAnalytics::class, ['record' => $this->draft['game']->id])
        ->assertSeeHtml('data-testid="game-analytics-ladder"')
        ->assertSeeInOrder(['Result shown', 'Took the challenge', 'Rival 1 · @alex', 'Boss · @jessica', 'Met the gate', 'Beat the boss']);
});
