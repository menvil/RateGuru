<?php

use App\Enums\GameAudience;
use App\Filament\Resources\Games\Pages\GameAnalytics;
use App\Livewire\Games\PlayGame;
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

/** A guest's play through the result, each fight given as the rounds it gets right (one round a fight). */
function ladderPlay(string $slug, string $browser): Testable
{
    // A browser of its own: no attempt of another's session to resume.
    session()->flush();

    return Livewire::withCookie((string) config('games.visitor_cookie.name'), $browser)
        ->test(PlayGame::class, ['slug' => $slug])
        ->call('init')->call('continue')->call('choose', 0)->call('next');
}

it('counts the people at each step of the ladder', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-05 12:00:00'));
    $slug = $this->draft['game']->slug;
    // One goes on from the result without the Duel.
    ladderPlay($slug, str_repeat('a', 40))->call('continue');
    // One loses to the first rival, takes the rematch and loses it too.
    ladderPlay($slug, str_repeat('b', 40))->call('acceptDuel')->call('fight')->call('choose', 1, 0)->call('next')
        ->call('rematch')->call('choose', 1, 0)->call('next');
    // One beats the first rival, meets the gate, goes on without saving and beats the boss, saving from the win.
    ladderPlay($slug, str_repeat('c', 40))->call('acceptDuel')->call('fight')->call('choose', 0, 0)->call('next')
        ->call('fight')->call('skipGate')->call('choose', 0, 0)->call('next')
        ->call('signUpStarted', 'google', 'win');

    $ladder = app(GameMetricsQuery::class)->ladder(new GameMetricsScope((int) $this->version->game_id, GameAudience::Anonymous, CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-09')), (int) $this->version->id);

    expect($ladder)->toMatchArray([
        'result' => 3,
        'accepted' => 2,
        'fought' => [0 => 2, 1 => 1],
        'gate' => 1,
        'dismissed' => 1,
        // One person's two losses at the same place: one person who lost there.
        'lost' => 1,
        'rematched' => 1,
        'champions' => 1,
        'saves' => ['win' => 1],
        'confirmed' => 0,
    ]);
});

it('draws the ladder on the version\'s analytics', function () {
    ladderPlay($this->draft['game']->slug, str_repeat('d', 40))->call('acceptDuel')->call('fight')->call('choose', 0, 0)->call('next');
    session()->flush();
    $this->actingAs($this->draft['admin']);

    Livewire::test(GameAnalytics::class, ['record' => $this->draft['game']->id])
        ->assertSeeHtml('data-testid="game-analytics-ladder"')
        ->assertSeeInOrder(['Result shown', 'Took the challenge', 'Rival 1 · @alex', 'Boss · @jessica', 'Met the gate', 'Beat the boss']);
});
