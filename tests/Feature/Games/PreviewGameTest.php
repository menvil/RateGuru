<?php

use App\Enums\GameFlowStepType;
use App\Enums\MediaVariantName;
use App\Filament\Resources\Games\GameResource;
use App\Livewire\Games\PreviewGame;
use App\Models\GameAnswer;
use App\Models\GameAssignment;
use App\Models\GameAttempt;
use App\Models\GameDuel;
use App\Models\GameEmailCapture;
use App\Models\GameEvent;
use App\Models\GameFlowStep;
use App\Models\GameResultProfile;
use App\Models\GameRound;
use App\Models\GameRoundPersonaPick;
use App\Models\MediaAsset;
use App\Models\MediaVariant;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Support\Urls\DisplayHost;
use Illuminate\Support\Facades\Blade;
use Livewire\Livewire;

beforeEach(function () {
    ProjectSettings::factory()->create();
    $this->draft = publishableGameDraft(2);
    $this->actingAs($this->draft['admin']);
});

it('offers no language in a preview, whose place a reload would lose', function () {
    offerLocales(['ru']);

    Livewire::test(PreviewGame::class, ['game' => $this->draft['game']->id])
        ->assertSeeHtml('data-testid="game-brand"')
        ->assertDontSeeHtml('data-testid="language-switcher"');
});

it('previews a draft for an administrator only, whatever the games switch says', function () {
    $url = route('games.preview', ['game' => $this->draft['game']->id]);

    $this->get($url)->assertOk()->assertSee('Preview — draft — nothing is recorded');

    $this->actingAs(User::factory()->moderator()->create())->get($url)->assertForbidden();
    auth()->logout();
    $this->get($url)->assertRedirect(route('login'));
});

it('plays a draft through to its result and records nothing', function () {
    Livewire::withQueryParams(['set' => $this->draft['set']->id, 'flow' => $this->draft['flow']->id])
        ->test(PreviewGame::class, ['game' => $this->draft['game']->id])
        ->call('continue')->assertSee('Pair 1 of 2')
        ->call('choose', 0)->assertSee('You’re with the crowd.')
        ->call('next')->call('choose', 0)->call('next')
        ->assertSee('Oracle')
        ->assertSee('You matched the crowd in 2 of 2 picks');

    expect(GameAttempt::query()->count() + GameAnswer::query()->count() + GameAssignment::query()->count() + GameEvent::query()->count() + GameEmailCapture::query()->count())->toBe(0);
});

it('starts from a round, or straight at the result for a number of matches', function () {
    Livewire::withQueryParams(['start' => 'round:1'])->test(PreviewGame::class, ['game' => $this->draft['game']->id])
        ->assertSee('Pair 2 of 2');

    Livewire::withQueryParams(['start' => 'result:1'])->test(PreviewGame::class, ['game' => $this->draft['game']->id])
        ->assertSee('You matched the crowd in 1 of 2 picks')
        ->assertSee('Independent');
});

it('previews a draft that is not publishable yet', function () {
    GameRound::query()->first()->forceFill(['question' => null])->save();
    $this->draft['set']->profiles()->delete();

    Livewire::withQueryParams(['start' => 'round:0'])->test(PreviewGame::class, ['game' => $this->draft['game']->id])
        ->call('choose', 0)
        ->assertSee('You’re with the crowd.');
});

it('previews a published version as it was published', function () {
    $version = liveGame($this->draft);
    GameRound::query()->first()->forceFill(['question' => 'Changed in the draft'])->save();

    Livewire::withQueryParams(['version' => $version->id, 'start' => 'round:0'])->test(PreviewGame::class, ['game' => $this->draft['game']->id])
        ->assertSee('Which one would you rather see in your feed?')
        ->assertDontSee('Changed in the draft');
});

it('draws the preview frame in the editor', function () {
    $this->get(GameResource::getUrl('preview', ['record' => $this->draft['game']]))
        ->assertOk()
        ->assertSee('Preview only. Picks, emails and accounts aren’t recorded.')
        ->assertSee('data-testid="game-preview-frame"', false)
        ->assertSee(route('games.preview', ['game' => $this->draft['game']->id]), false);
});

it('frames a pair as its pictures are, and every pair in one shape when asked', function () {
    $assets = $this->draft['set']->rounds()->first()->options()->with('post')->get()->map(fn ($option): int => (int) $option->post->image_asset_id);
    $round = fn (array $query = []) => Livewire::withQueryParams(['start' => 'round:0', ...$query])->test(PreviewGame::class, ['game' => $this->draft['game']->id]);

    MediaAsset::query()->whereIn('id', $assets)->update(['width' => 1600, 'height' => 900]);
    $round()->assertSee('rg-game__pair rg-game__pair--landscape', false);

    MediaAsset::query()->whereIn('id', $assets)->update(['width' => 900, 'height' => 1600]);
    $round()->assertSee('rg-game__pair rg-game__pair--portrait', false);

    MediaAsset::query()->whereKey($assets->first())->update(['width' => 1600, 'height' => 900]);
    $round()->assertSee('rg-game__pair rg-game__pair--square', false);

    $round(['shape' => 'landscape'])->assertSee('rg-game__pair rg-game__pair--landscape', false);
    $round(['shape' => 'sideways'])->assertSee('rg-game__pair rg-game__pair--square', false);
});

it('starts at any step of the flow, one after the game with every round played as the crowd did', function () {
    $steps = $this->draft['flow']->steps()->get();

    Livewire::withQueryParams(['start' => 'step:'.$steps->last()->key()])->test(PreviewGame::class, ['game' => $this->draft['game']->id])
        ->assertSee('You matched the crowd in 2 of 2 picks');

    Livewire::withQueryParams(['start' => 'step:'.$steps->first()->key()])->test(PreviewGame::class, ['game' => $this->draft['game']->id])
        ->assertSee('Start playing');
});

it('plays as an anonymous visitor unless a logged-in player is asked for', function () {
    Livewire::withQueryParams(['visitor' => 'authenticated'])->test(PreviewGame::class, ['game' => $this->draft['game']->id])
        ->assertSet('visitorMode', 'authenticated');

    Livewire::withQueryParams(['visitor' => 'known'])->test(PreviewGame::class, ['game' => $this->draft['game']->id])
        ->assertSet('visitorMode', 'anonymous');
});

it('puts the profile\'s description large above the result card, the site\'s address on it, and no agreement line', function () {
    Livewire::withQueryParams(['start' => 'result:2'])->test(PreviewGame::class, ['game' => $this->draft['game']->id])
        ->assertSeeInOrder(['game-profile-description', 'You matched every choice.', 'rg-game__share-card', 'Oracle', 'You matched the crowd in 2 of 2 picks · <span class="rg-game__share-card-host" dir="auto" data-testid="game-byline">'.DisplayHost::of(url('/')).'</span>'], false)
        ->assertDontSee('agreement')
        ->assertDontSee('rg-game__eyebrow', false);
});

it('shows the teaser under the player\'s numbers, or in their place on one line', function () {
    $flow = $this->draft['flow'];
    $flow->steps()->where('position', 2)->update(['position' => 3]);
    $step = GameFlowStep::factory()->type(GameFlowStepType::ResultPreview)->create(['flow_id' => $flow->id, 'position' => 2]);
    $preview = fn () => Livewire::withQueryParams(['start' => 'step:'.$step->key()])->test(PreviewGame::class, ['game' => $this->draft['game']->id]);

    $preview()
        ->assertSeeInOrder(['You matched 2 of 2', 'Your result profile is ready.', 'See my profile'])
        ->assertDontSee('class="rg-game__line"', false)
        ->assertDontSee('rg-game__eyebrow', false);

    $step->update(['settings' => ['show_partial' => false]]);

    $preview()
        ->assertSeeInOrder(['class="rg-game__line"', 'rg-game__title rg-game__fit', '--rg-game-line-chars: 29', 'Your result profile is ready.'], false)
        ->assertDontSee('You matched');
});

it('leaves out its banner inside an editor\'s frame, which says itself that it is a preview', function () {
    Livewire::withQueryParams(['framed' => 1])->test(PreviewGame::class, ['game' => $this->draft['game']->id])
        ->assertDontSee('nothing is recorded');

    Livewire::withQueryParams([])->test(PreviewGame::class, ['game' => $this->draft['game']->id])
        ->assertSee('Preview — draft — nothing is recorded');
});

it('gives a profile the result step hides away by neither its picture nor its sign', function () {
    $step = GameFlowStep::query()->where('flow_id', $this->draft['flow']->id)->where('type', 'full_result')->sole();
    $step->forceFill(['settings' => [...$step->settings, 'show_profile' => false]])->save();
    $picture = MediaAsset::factory()->create();
    GameResultProfile::query()->where('key', 'oracle')->update(['share_asset_id' => $picture->id]);
    $result = fn () => Livewire::withQueryParams(['start' => 'result:2'])->test(PreviewGame::class, ['game' => $this->draft['game']->id]);

    $result()->assertDontSee($picture->path)
        ->assertSeeHtml(Blade::render('<x-ui.icon name="award" class="size-16" />'))
        ->assertDontSeeHtml(Blade::render('<x-ui.icon name="sparkles" class="size-16" />'));

    $cover = MediaAsset::factory()->create();
    $this->draft['game']->forceFill(['cover_asset_id' => $cover->id])->save();

    $result()->assertSee($cover->path)->assertDontSee($picture->path);
});

it('lets a pair grow no wider than its smaller picture is drawn at its own pixels', function () {
    $assets = $this->draft['set']->rounds()->first()->options()->orderBy('position')->with('post')->get()->map(fn ($option): int => (int) $option->post->image_asset_id);
    $round = fn () => Livewire::withQueryParams(['start' => 'round:0'])->test(PreviewGame::class, ['game' => $this->draft['game']->id]);

    // Both wide: a frame is 4:3, and a picture fills it at full size as wide as itself or its height allows.
    MediaAsset::query()->whereIn('id', $assets)->update(['width' => 1600, 'height' => 900]);
    MediaVariant::query()->where('media_asset_id', $assets[0])->where('name', MediaVariantName::PostFeed1280)->update(['width' => 1280, 'height' => 960]);
    MediaVariant::query()->where('media_asset_id', $assets[1])->where('name', MediaVariantName::PostFeed1280)->update(['width' => 900, 'height' => 600]);

    $round()->assertSee('--rg-game-widest: 800px', false);

    // A picture whose size isn't known holds nothing back.
    MediaVariant::query()->where('media_asset_id', $assets[1])->delete();
    MediaAsset::query()->whereKey($assets[1])->update(['width' => null, 'height' => null]);

    $round()->assertDontSee('--rg-game-widest', false);
});

it('plays a draft\'s Duel in the preview from its challenge to the boss, recording nothing', function () {
    $alex = User::factory()->persona()->create(['username' => 'alex']);
    $boss = User::factory()->persona()->create(['username' => 'jessica']);
    $first = duelSetAnsweredBy($this->draft, 'Duel A', $alex, 1);
    $last = duelSetAnsweredBy($this->draft, 'Duel B', $boss, 2);
    addDuelStep($this->draft, "{$alex->id}:{$first->id},{$boss->id}:{$last->id}");

    $preview = Livewire::withQueryParams(['start' => 'result:2'])->test(PreviewGame::class, ['game' => $this->draft['game']->id])
        ->assertSeeHtml('data-testid="game-duel-challenge"')
        ->call('acceptDuel')
        ->assertSeeHtml('data-duel-phase="ladder"')
        ->call('fight')
        // A pick sent for a round not on screen answers nothing, as in the game.
        ->call('choose', 1, 1)
        ->assertDontSeeHtml('data-testid="game-duel-rival-pick"')
        ->call('choose', 0, 0)
        ->assertSeeHtml('data-testid="game-duel-rival-pick"')
        ->call('next')->call('choose', 0, 1)->call('next')
        ->assertSeeHtml('data-duel-phase="won"')
        // The gate before the boss, for the anonymous visitor the preview plays as.
        ->call('fight')
        ->assertSeeHtml('data-duel-phase="gate"')
        ->call('skipGate')
        ->call('choose', 0, 0)->call('next')->call('choose', 0, 1)->call('next')
        ->assertSeeHtml('data-duel-phase="champion"');

    expect(GameDuel::query()->count())->toBe(0)
        ->and(GameAttempt::query()->count())->toBe(0)
        ->and($preview->get('fights'))->toHaveCount(2);
});

it('plays the Duel as the signed-in player a guest became on a Result Preview: no gate before the boss', function () {
    $alex = User::factory()->persona()->create(['username' => 'alex']);
    $boss = User::factory()->persona()->create(['username' => 'jessica']);
    $first = duelSetAnsweredBy($this->draft, 'Duel A', $alex, 1);
    $last = duelSetAnsweredBy($this->draft, 'Duel B', $boss, 2);
    replaceFlowSteps($this->draft['flow'], [GameFlowStepType::Game, GameFlowStepType::ResultPreview, GameFlowStepType::FullResult], settings: [
        'result_preview' => ['ask_signup' => true],
    ]);
    addDuelStep($this->draft, "{$alex->id}:{$first->id},{$boss->id}:{$last->id}");
    $preview = GameFlowStep::query()->where('flow_id', $this->draft['flow']->id)->where('type', GameFlowStepType::ResultPreview->value)->sole();

    Livewire::withQueryParams(['start' => 'step:'.$preview->key(), 'visitor' => 'anonymous'])->test(PreviewGame::class, ['game' => $this->draft['game']->id])
        ->call('signUp')
        ->assertSeeHtml('data-testid="game-duel-challenge"')
        ->call('acceptDuel')->call('fight')
        ->call('choose', 0, 0)->call('next')->call('choose', 0, 1)->call('next')
        ->assertSeeHtml('data-duel-phase="won"')
        ->call('fight')
        ->assertDontSeeHtml('data-duel-phase="gate"')
        ->assertSeeHtml('data-duel-phase="round"');
});

it('keeps a Duel\'s sets as the preview froze them for the rest of the playthrough, a set saved meanwhile notwithstanding', function () {
    $alex = User::factory()->persona()->create(['username' => 'alex']);
    $first = duelSetAnsweredBy($this->draft, 'Duel A', $alex, 1);
    addDuelStep($this->draft, "{$alex->id}:{$first->id}");

    $preview = Livewire::withQueryParams(['start' => 'result:2'])->test(PreviewGame::class, ['game' => $this->draft['game']->id])
        ->call('acceptDuel')->call('fight');
    // The set saved again mid-fight: @alex now misses the first pair.
    GameRoundPersonaPick::query()->whereIn('round_id', $first->rounds()->pluck('id'))->where('persona_user_id', $alex->id)->update(['option_position' => 1]);

    $preview->call('choose', 0, 0)
        ->assertSeeHtml('<bdi>@alex</bdi> matched the crowd here');
});
