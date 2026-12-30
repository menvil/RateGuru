<?php

use App\Enums\GameDuelGateMode;
use App\Enums\GameEventType;
use App\Livewire\Games\PlayGame;
use App\Models\GameAttempt;
use App\Models\GameDuel;
use App\Models\GameEvent;
use App\Models\GameVersion;
use App\Models\MediaAsset;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Support\Locale\LanguagePrefix;
use App\Support\Urls\DisplayHost;
use Illuminate\Support\Facades\Cache;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * A Duel played on the game page: the challenge on the result, the ladder,
 * each fight a round of pairs with the rival's pick shown in its reveal, the
 * gate a guest meets before the boss, a rematch after a loss, and the ladder
 * beaten. Option 0 is the crowd's pick in every round: @alex matches one of
 * two, the boss @jessica both.
 */

beforeEach(function () {
    ProjectSettings::factory()->create();
    $this->draft = publishableGameDraft(2);
    $this->alex = User::factory()->persona()->create(['username' => 'alex']);
    $this->boss = User::factory()->persona()->create(['username' => 'jessica']);
    $this->first = duelSetAnsweredBy($this->draft, 'Duel A', $this->alex, 1);
    $bossSet = duelSetAnsweredBy($this->draft, 'Duel B', $this->boss, 2);
    $rematch = duelSetAnsweredBy($this->draft, 'Rematch', $this->alex, 1);
    $this->step = addDuelStep($this->draft, "{$this->alex->id}:{$this->first->id},{$this->boss->id}:{$bossSet->id}", (string) $rematch->id);
    $this->version = liveDuelGame($this->draft);
});

/** Answers each round of the fight on screen, the first `$right` with the crowd's pick. */
function fightOnPage(Testable $play, int $right, int $rounds = 2): Testable
{
    for ($round = 0; $round < $rounds; $round++) {
        $play->call('choose', $round < $right ? 0 : 1, $round)->call('next');
    }

    return $play;
}

it('offers the Duel on the result and takes the player to its ladder', function () {
    playToResult($this->draft['game']->slug, 2)
        ->assertSeeHtml('data-testid="game-duel-challenge"')
        // A rival's @name reads its own way inside the site's words.
        ->assertSeeHtmlInOrder(['Duel · rival 1 of 2', '@alex', 'Beat <bdi>@alex</bdi>', 'Match the crowd 1 time or more', 'Accept the challenge'])
        ->call('acceptDuel')
        ->assertSeeHtml('data-duel-phase="ladder"')
        ->assertSeeHtmlInOrder(['Ladder · 2 rivals', 'Beat 2 rivals in a row', 'The last rival is the boss.', '@alex', '@jessica', 'Boss', 'Play against @alex']);
});

it('speaks of no row of rivals and no boss on a ladder of one', function () {
    $draft = publishableGameDraft(2);
    $sam = User::factory()->persona()->create(['username' => 'sam']);
    $set = duelSetAnsweredBy($draft, 'Solo', $sam, 1);
    addDuelStep($draft, "{$sam->id}:{$set->id}");
    liveDuelGame($draft);

    $play = playToResult($draft['game']->slug, 2)->call('acceptDuel')
        ->assertSeeHtmlInOrder(['Ladder · 1 rival', 'Beat 1 rival', '@sam'])
        ->assertDontSeeHtml('data-testid="game-duel-ladder-text"')
        ->assertDontSeeHtml('in a row')
        ->call('fight');

    fightOnPage($play, 2)
        ->assertSeeHtml('data-duel-phase="champion"')
        ->assertSeeHtml('You beat your rival.')
        ->assertDontSeeHtml('in a row');
});

it('plays a fight with the rival\'s pick in each reveal, and leads a win on to the next rival', function () {
    $play = playToResult($this->draft['game']->slug, 2)->call('acceptDuel')->call('fight')
        ->assertSeeHtml('data-duel-phase="round"')
        ->call('choose', 0, 0)
        ->assertSeeHtml('data-testid="game-duel-rival-pick"')
        ->assertSeeHtml('<bdi>@alex</bdi> scored here')
        ->call('next')
        ->call('choose', 0, 1)
        ->assertSeeHtml('<bdi>@alex</bdi> missed this one')
        ->call('next');

    $play->assertSeeHtml('data-duel-phase="won"')
        ->assertSeeHtmlInOrder(['Rival 1 of 2', 'You won', '2 : 1', '@jessica', 'Next: <bdi>@jessica</bdi>']);
});

it('opens the gate for a guest on the way to the boss, keeps it however often they ask, and Not now fights on', function () {
    $play = fightOnPage(playToResult($this->draft['game']->slug, 2)->call('acceptDuel')->call('fight'), 2)
        ->call('fight')
        ->assertSeeHtml('data-duel-phase="gate"')
        ->assertSeeHtml('data-testid="game-duel-save"')
        ->assertSeeHtml('data-signup-screen="gate"')
        ->assertSeeHtml('Save your progress before you face <bdi>@jessica</bdi>')
        // A second ask — a double tap on the way on — stays at the gate.
        ->call('fight')
        ->assertSeeHtml('data-duel-phase="gate"')
        ->call('skipGate')
        ->assertSeeHtml('data-duel-phase="round"');

    expect(GameEvent::query()->where('type', GameEventType::GateViewed)->count())->toBe(1)
        ->and(GameEvent::query()->where('type', GameEventType::GateDismissed)->count())->toBe(1);
});

it('keeps a guest at the gate when the boss plays only with an account', function () {
    changeDuelSettings($this->version, ['settings' => [...$this->version->read()->toArray()['flow']['steps'][3]['settings'], 'gate_mode' => GameDuelGateMode::AccountOnly->value]]);

    fightOnPage(playToResult($this->draft['game']->slug, 2)->call('acceptDuel')->call('fight'), 2)
        ->call('fight')
        ->assertSeeHtml('data-duel-phase="gate"')
        ->assertDontSeeHtml('data-testid="game-duel-gate-skip"')
        ->assertSeeHtml('You need an account to play against <bdi>@jessica</bdi>.')
        ->call('skipGate')
        ->assertSeeHtml('data-duel-phase="gate"');
});

it('shows each pair as both played it after a loss, and offers a rematch once', function () {
    $play = fightOnPage(playToResult($this->draft['game']->slug, 2)->call('acceptDuel')->call('fight'), 0)
        ->assertSeeHtml('data-duel-phase="lost"')
        ->assertSeeHtml('data-testid="game-duel-pairs"')
        ->assertSeeHtmlInOrder(['Almost!', '0 : 1', '1 rematch left', 'Rematch with new pairs'])
        ->call('rematch')
        ->assertSeeHtml('data-duel-phase="round"');

    fightOnPage($play, 0)
        ->assertSeeHtml('data-duel-phase="lost"')
        ->assertDontSeeHtml('data-testid="game-duel-rematch"');
});

it('promises no more rematches than the rival has sets for', function () {
    changeDuelSettings($this->version, ['settings' => [...$this->version->read()->toArray()['flow']['steps'][3]['settings'], 'rematches' => 2]]);

    fightOnPage(playToResult($this->draft['game']->slug, 2)->call('acceptDuel')->call('fight'), 0)
        ->assertSeeHtml('1 rematch left');
});

it('shows the title a fight won on its set, shared through the buttons the step chose', function () {
    changeDuelSettings($this->version, ['settings' => [...$this->version->read()->toArray()['flow']['steps'][3]['settings'], 'share_buttons' => 'link,x']]);

    fightOnPage(playToResult($this->draft['game']->slug, 2)->call('acceptDuel')->call('fight'), 2)
        ->assertSeeHtml('data-testid="game-duel-title-card"')
        ->assertSeeHtml('data-testid="game-duel-title-name">Oracle<')
        ->assertSeeHtml(e(route('games.duel-share', ['slug' => $this->draft['game']->slug, 'version' => 1, 'set' => $this->first->id, 'profile' => 'oracle', 'provider' => 'x'])))
        ->assertSeeHtml('data-testid="game-share-copy"')
        ->assertSeeHtml("\$wire.sharedTitle('copy_link')")
        ->assertDontSeeHtml('data-testid="game-share-facebook"')
        ->call('sharedTitle', 'copy_link');

    // A title shared is not the play's share: no Shared milestone, no share of the result.
    expect(GameEvent::query()->where('type', GameEventType::TitleShared)->value('provider'))->toBe('copy_link')
        ->and(GameEvent::query()->where('type', GameEventType::ShareClicked)->exists())->toBeFalse();
});

it('draws the title a fight won as a game\'s result is drawn: its description large over the card it goes out as', function () {
    fightOnPage(playToResult($this->draft['game']->slug, 2)->call('acceptDuel')->call('fight'), 2)
        ->assertSeeHtmlInOrder([
            'data-testid="game-duel-title-card"',
            'data-testid="game-duel-title-description"',
            'You matched every choice.',
            'rg-game__share-card-glow',
            $this->draft['game']->title,
            '<h2 class="rg-game__share-card-profile"',
            'data-testid="game-duel-title-name">Oracle</h2>',
            'data-testid="game-duel-title-score">You matched the crowd in 2 of 2 picks · <span class="rg-game__share-card-host" dir="auto">'.DisplayHost::of(url('/')).'</span>',
        ]);
});

it('gives the title\'s card the points too where a round on its set is worth more than one, as a game\'s result does', function () {
    $snapshot = $this->version->read()->toArray();

    foreach (array_keys($snapshot['duel']['sets']) as $set) {
        $snapshot['duel']['sets'][$set]['scoring']['points_per_round'] = 3;
    }

    GameVersion::query()->whereKey($this->version->id)->toBase()->update(['snapshot' => json_encode($snapshot)]);

    fightOnPage(playToResult($this->draft['game']->slug, 2)->call('acceptDuel')->call('fight'), 2)
        ->assertSeeHtml('data-testid="game-duel-title-score">You matched the crowd in 2 of 2 picks · 6 of 6 points · ');
});

it('puts the title\'s own picture on its card, as the version froze it', function () {
    $picture = MediaAsset::factory()->create();
    $snapshot = $this->version->read()->toArray();

    foreach ($snapshot['duel']['sets'] as $set => $frozen) {
        foreach ($frozen['profiles'] as $index => $profile) {
            $snapshot['duel']['sets'][$set]['profiles'][$index]['share_asset_id'] = $profile['key'] === 'oracle' ? $picture->id : null;
        }
    }

    GameVersion::query()->whereKey($this->version->id)->toBase()->update(['snapshot' => json_encode($snapshot)]);

    fightOnPage(playToResult($this->draft['game']->slug, 2)->call('acceptDuel')->call('fight'), 2)
        ->assertSeeHtmlInOrder(['data-testid="game-duel-title-card"', 'class="rg-game__share-card-image"', $picture->path, 'Oracle'])
        ->assertDontSeeHtml('rg-game__share-card-glow');
});

it('ends the ladder when the boss falls, and goes on from it', function () {
    $play = fightOnPage(playToResult($this->draft['game']->slug, 2)->call('acceptDuel')->call('fight'), 2)
        ->call('fight')->call('skipGate');

    fightOnPage($play, 2)
        ->assertSeeHtml('data-duel-phase="champion"')
        ->assertSeeHtmlInOrder(['You beat the boss!', 'You beat all 2 rivals in a row.'])
        ->call('continue')
        ->assertSeeHtml('data-testid="game-end"');
});

it('meets a signed-in player with no gate and no save block', function () {
    $this->actingAs(User::factory()->create());

    $play = Livewire::test(PlayGame::class, ['slug' => $this->draft['game']->slug])
        ->call('init')->call('continue')
        ->call('choose', 0)->call('next')->call('choose', 0)->call('next')
        ->call('acceptDuel')
        ->assertDontSeeHtml('data-testid="game-duel-save"')
        ->call('fight');

    fightOnPage($play, 2)->call('fight')
        ->assertSeeHtml('data-duel-phase="round"');
});

it('reads the texts the step was given, the rival put in, before the site\'s own words', function () {
    changeDuelSettings($this->version, ['texts' => ['challenge_title' => ['en' => 'Take on {rival}, {target} to beat']]]);

    playToResult($this->draft['game']->slug, 2)
        ->assertSeeHtml('Take on <bdi>@alex</bdi>, 1 to beat')
        ->assertDontSeeHtml('Beat <bdi>@alex</bdi>');
});

it('speaks of the fight\'s own target in the texts after it, and of the rematch\'s on the rematch button', function () {
    changeDuelSettings($this->version, ['texts' => [
        'lose_title' => ['en' => 'Needed {target} against {rival}'],
        'rematch_button' => ['en' => 'Again: {target} to beat'],
    ]]);

    fightOnPage(playToResult($this->draft['game']->slug, 2)->call('acceptDuel')->call('fight'), 0)
        ->assertSeeHtml('Needed 1 against <bdi>@alex</bdi>')
        ->assertSeeHtml('Again: 1 to beat');
});

it('counts a pick only in the fight its page drew, never in the one another tab started since', function () {
    $stale = playToResult($this->draft['game']->slug, 2)->call('acceptDuel')->call('fight')
        ->assertSeeHtml('data-duel-phase="round"');
    // Another tab of the same visitor loses that fight and starts the rematch.
    $other = Livewire::test(PlayGame::class, ['slug' => $this->draft['game']->slug])->call('init');
    fightOnPage($other, 0)->call('rematch')->assertSeeHtml('data-duel-phase="round"');
    $rematch = GameDuel::query()->latest('id')->first();

    // The first tab, still on the first fight, picks for its first pair.
    $stale->call('choose', 0, 0);

    expect($rematch->is_rematch)->toBeTrue()
        ->and($rematch->answers()->count())->toBe(0);
});

it('describes the rival\'s pick on the picture it chose, for a screen reader', function () {
    playToResult($this->draft['game']->slug, 2)->call('acceptDuel')->call('fight')
        ->call('choose', 0, 0)
        ->assertSeeHtml('id="game-option-0-rival"')
        ->assertSeeHtml('aria-describedby="game-option-0-overlay game-option-0-badge game-option-0-rival"');
});

it('puts the share of players beaten in the gate\'s own title, and gives way to the site\'s words without one', function () {
    $settings = $this->version->read()->toArray()['flow']['steps'][3];
    changeDuelSettings($this->version, ['texts' => [...$settings['texts'], 'gate_title' => ['en' => 'Better than {percent}%: save before {rival}']]]);

    // Too few players yet to say a share: the site's own words.
    fightOnPage(playToResult($this->draft['game']->slug, 2)->call('acceptDuel')->call('fight'), 2)
        ->call('fight')
        ->assertSeeHtml('Save your progress before you face <bdi>@jessica</bdi>')
        ->assertDontSeeHtml('{percent}');
});

it('puts the share of players beaten into any of the Duel\'s texts once there is one', function () {
    $settings = $this->version->read()->toArray()['flow']['steps'][3];
    changeDuelSettings($this->version, ['texts' => [...$settings['texts'], 'win_title' => ['en' => 'Better than {percent}% of players']]]);

    foreach (range(1, 10) as $player) {
        GameAttempt::factory()->completed(0)->create(['version_id' => $this->version->id]);
    }

    fightOnPage(playToResult($this->draft['game']->slug, 2)->call('acceptDuel')->call('fight'), 2)
        ->assertSeeHtml('Better than 90% of players');
});

it('does not read the share of players during a fight, where no text says it', function () {
    $settings = $this->version->read()->toArray()['flow']['steps'][3];
    changeDuelSettings($this->version, ['texts' => [...$settings['texts'], 'win_title' => ['en' => 'Better than {percent}% of players']]]);
    $fight = playToResult($this->draft['game']->slug, 2)->call('acceptDuel')->call('fight');
    Cache::flush();

    $fight->call('choose', 0, 0)->assertSeeHtml('data-duel-phase="round"');

    expect(Cache::has("games:better-than:{$this->version->id}:2"))->toBeFalse();
});

it('puts the share of players beaten into the challenge on the result', function () {
    $settings = $this->version->read()->toArray()['flow']['steps'][3];
    changeDuelSettings($this->version, ['texts' => [...$settings['texts'], 'challenge_text' => ['en' => 'You beat {percent}% of players. Now beat {rival}.']]]);

    foreach (range(1, 10) as $player) {
        GameAttempt::factory()->completed(0)->create(['version_id' => $this->version->id]);
    }

    playToResult($this->draft['game']->slug, 2)
        ->assertSeeHtml('You beat 90% of players. Now beat <bdi>@alex</bdi>.');
});

it('passes the Duel by when the result goes on without its challenge', function () {
    playToResult($this->draft['game']->slug, 2)
        ->call('continue')
        ->assertSeeHtml('data-testid="game-end"');
});

it('shares a title won on a language edition\'s page at the plain address', function () {
    [$edition] = twoTranslatedLocales();
    offerLocales([$edition]);
    allowLanguageEditions();
    app(LanguagePrefix::class)->use($edition);
    $route = ['slug' => $this->draft['game']->slug, 'version' => 1, 'set' => $this->first->id, 'profile' => 'oracle'];

    $play = fightOnPage(playToResult($this->draft['game']->slug, 2)->call('acceptDuel')->call('fight'), 2)
        ->assertSeeHtml('data-testid="game-duel-title-card"');

    $plain = app(LanguagePrefix::class)->plain(fn (): string => route('games.duel-result', $route));
    $prefixed = app(LanguagePrefix::class)->within($edition, fn (): string => route('games.duel-result', $route));

    expect($prefixed)->toContain("/{$edition}/games/")
        ->and($play->html())->toContain(e($plain))->not->toContain(e($prefixed))->not->toContain(e(json_encode($prefixed)));
});

it('sends a guest who signs up from a Duel on a language edition\'s page back to the game in that edition, on the page and after an update alike', function () {
    [$edition] = twoTranslatedLocales();
    offerLocales([$edition]);
    allowLanguageEditions();
    $slug = $this->draft['game']->slug;
    $browser = str_repeat('s', 40);
    $returns = function (string $html): array {
        preg_match_all('/name="_auth_return_to" value="([^"]*)"|_auth_return_to=([^"&]+)/', html_entity_decode($html), $found);

        return array_values(array_unique(array_map(urldecode(...), array_filter([...$found[1], ...$found[2]]))));
    };

    app(LanguagePrefix::class)->use($edition);
    $updated = playToResult($slug, 2, $browser)->call('acceptDuel')->html();
    app(LanguagePrefix::class)->use(null);

    // The page itself, the attempt resumed on the Duel's ladder.
    $page = $this->withCookie((string) config('games.visitor_cookie.name'), $browser)->get("/{$edition}/games/{$slug}")->assertOk()->getContent();

    expect($returns($updated))->toBe(["/{$edition}/games/{$slug}"])
        ->and($returns($page))->toBe(["/{$edition}/games/{$slug}"]);
});
