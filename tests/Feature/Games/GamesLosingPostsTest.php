<?php

use App\Actions\Games\ApplyGameTrafficAction;
use App\Actions\Games\ChangeGameStatusAction;
use App\Actions\Games\PublishGameVersionAction;
use App\Enums\GameAudience;
use App\Enums\GameStatus;
use App\Enums\PostStatus;
use App\Enums\UserStatus;
use App\Filament\Resources\Games\GameResource;
use App\Filament\Resources\Games\Pages\ListGames;
use App\Filament\Resources\Posts\Pages\ListPosts;
use App\Filament\Resources\Reports\Pages\ListReports;
use App\Livewire\Moderation\InlinePostModeration;
use App\Models\GameVersion;
use App\Models\GameVersionPost;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\TrafficSource;
use App\Models\User;
use App\Notifications\GameStoppedNotification;
use App\Queries\Games\GamesLosingPostsQuery;
use App\Support\Games\GameLosingPosts;
use App\Support\Games\LostGameVersion;
use App\Support\Games\Traffic\TrafficScope;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * A published version that shows a post no longer on the site can be played by nobody, and a live game with no other
 * stops: said before a post is hidden, marked in the games list and in its editor, and told to the administrators once
 * (docs/architecture/games.md, "Versions").
 */

beforeEach(fn () => ProjectSettings::factory()->create());

/** The post in the draft's round, counted from 1, at option A. */
function postInPair(array $draft, int $pair): Post
{
    return $draft['set']->rounds()->orderBy('position')->get()[$pair - 1]->options()->orderBy('position')->firstOrFail()->post;
}

/** What ifTheyLeft() says of one game, in a line each. */
function lossesInWords(array $postIds): array
{
    return array_map(fn (GameLosingPosts $game): string => "{$game->versionNames()} · {$game->place()} · ".($game->whom() ?? 'nobody'), app(GamesLosingPostsQuery::class)->ifTheyLeft($postIds));
}

/** The draft's next version, its given round's first option another post, with these shares for an audience. */
function nextVersion(array $draft, int $pair, array $shares, GameAudience ...$audiences): GameVersion
{
    $draft['set']->rounds()->orderBy('position')->get()[$pair - 1]->options()->orderBy('position')->firstOrFail()->update(['post_id' => gamePost(900, 100)->id]);
    $version = app(PublishGameVersionAction::class)->handle($draft['admin'], $draft['game']->fresh(), $draft['set']->id, $draft['flow']->id);

    foreach ($audiences as $audience) {
        app(ApplyGameTrafficAction::class)->handle($draft['admin'], $draft['game']->fresh(), $audience, $shares + [$version->id => 100 - array_sum($shares)]);
    }

    return $version;
}

it('says which live game a post takes with it, in which pair, and that it stops', function () {
    $draft = publishableGameDraft(3);
    liveGame($draft);
    $post = postInPair($draft, 2);

    expect(app(GamesLosingPostsQuery::class)->ifTheyLeft([$post->id]))
        ->toEqual([new GameLosingPosts($draft['game']->id, $draft['game']->title, [new LostGameVersion('V1', $draft['set']->id, [2])], GameAudience::cases(), true)])
        ->and(lossesInWords([$post->id, postInPair($draft, 3)->id]))->toBe(['V1 · pairs 2 and 3 · players'])
        ->and(lossesInWords([gamePost(1, 1)->id, 0]))->toBe([])
        ->and(lossesInWords([]))->toBe([]);
});

it('says whom it stops for: nobody with another version left, one audience alone, or everyone', function () {
    $draft = publishableGameDraft(2);
    $first = liveGame($draft);
    $inFirst = postInPair($draft, 1);
    $inBoth = postInPair($draft, 2);
    nextVersion($draft, 1, [$first->id => 50], GameAudience::Anonymous);

    // Guests get V1 and V2, members V1 alone.
    expect(lossesInWords([$inFirst->id]))->toBe(['V1 · pair 1 · logged-in players'])
        ->and(lossesInWords([$inBoth->id]))->toBe(['V1 and V2 · pair 2 · players']);

    app(ApplyGameTrafficAction::class)->handle($draft['admin'], $draft['game']->fresh(), GameAudience::Authenticated, [$first->id => 50, $draft['game']->versions()->where('number', 2)->value('id') => 50]);

    expect(lossesInWords([$inFirst->id]))->toBe(['V1 · pair 1 · nobody']);
});

it('counts a game stopped that only a split for one source keeps playing', function () {
    $draft = publishableGameDraft(2);
    liveGame($draft);
    $post = postInPair($draft, 1);
    $second = nextVersion($draft, 1, []);
    gameSplit($draft, TrafficScope::source(TrafficSource::factory()->create()->id), [$second->id => 100]);

    expect(lossesInWords([$post->id]))->toBe(['V1 · pair 1 · players']);
});

it('tells the pair of each version where it moved, and opens the set it was published from', function () {
    $draft = publishableGameDraft(2);
    $first = liveGame($draft);
    $post = postInPair($draft, 1);
    $rounds = $draft['set']->rounds()->orderBy('position')->get();
    $rounds[0]->update(['position' => 9]);
    $rounds[1]->update(['position' => 0]);
    $rounds[0]->update(['position' => 1]);
    $second = app(PublishGameVersionAction::class)->handle($draft['admin'], $draft['game']->fresh(), $draft['set']->id, $draft['flow']->id);
    app(ApplyGameTrafficAction::class)->handle($draft['admin'], $draft['game']->fresh(), GameAudience::Anonymous, [$first->id => 50, $second->id => 50]);

    expect(lossesInWords([$post->id]))->toBe(['V1 and V2 · pair 1 (V1) and pair 2 (V2) · players'])
        ->and(app(GamesLosingPostsQuery::class)->ifTheyLeft([$post->id])[0]->setId())->toBe($draft['set']->id);
});

it('names the Duel that shows the post, and its set where the main game does not', function () {
    $draft = publishableGameDraft(2);
    $persona = User::factory()->persona()->create();
    $rival = duelSetAnsweredBy($draft, 'Rival set', $persona, 1);
    addDuelStep($draft, "{$persona->id}:{$rival->id}");
    $shared = postInPair($draft, 1);
    $own = gamePost(900, 100);
    $rival->rounds()->orderBy('position')->get()[1]->options()->orderBy('position')->firstOrFail()->update(['post_id' => $own->id]);
    $version = liveDuelGame($draft);
    // As Publish lists them, which the helper leaves out.
    foreach ($version->read()->postIds() as $postId) {
        GameVersionPost::query()->create(['version_id' => $version->id, 'post_id' => $postId]);
    }

    expect(lossesInWords([$shared->id]))->toBe(['V1 · pair 1 and its Duel · players'])
        ->and(app(GamesLosingPostsQuery::class)->ifTheyLeft([$shared->id])[0]->setId())->toBe($draft['set']->id)
        ->and(lossesInWords([$own->id]))->toBe(['V1 · its Duel · players'])
        ->and(app(GamesLosingPostsQuery::class)->ifTheyLeft([$own->id])[0]->setId())->toBe($rival->id);
});

it('leaves out a game that is not live, a version without traffic, and one already lost', function () {
    $paused = publishableGameDraft(1);
    liveGame($paused);
    app(ChangeGameStatusAction::class)->handle($paused['admin'], $paused['game']->fresh(), GameStatus::Paused);

    $live = publishableGameDraft(2);
    liveGame($live);
    $post = postInPair($live, 1);
    nextVersion($live, 1, []);
    $query = app(GamesLosingPostsQuery::class);

    expect(lossesInWords([postInPair($paused, 1)->id]))->toBe([])
        // V2 has no traffic, so its own post takes nothing.
        ->and(lossesInWords([postInPair($live, 1)->id]))->toBe([])
        ->and($query->lost($query->liveGameIds()))->toBe([]);

    $post->update(['status' => PostStatus::Hidden]);

    expect(lossesInWords([postInPair($live, 2)->id]))->toBe([])
        ->and($query->lost($query->liveGameIds()))->toEqual([$live['game']->id => new GameLosingPosts($live['game']->id, $live['game']->title, [new LostGameVersion('V1', $live['set']->id, [1])], GameAudience::cases(), true)])
        ->and($query->lost([]))->toBe([]);
});

it('warns whoever hides the post, from Posts and from Reports, and links the game for those who run games', function () {
    $draft = publishableGameDraft(3);
    liveGame($draft);
    $post = postInPair($draft, 2);
    $report = reportOn($post);

    $this->actingAs($draft['admin']);
    Livewire::test(ListPosts::class, ['status' => 'published'])
        ->call('askToHide', $post->id)
        ->assertSee('The game “'.$draft['game']->title.'” stops for players: this post is in pair 2.')
        ->assertSeeHtml('href="'.GameResource::getUrl('content', ['record' => $draft['game']->id, 'set' => $draft['set']->id]).'"')
        ->call('closeConfirmation')
        ->call('askToHide', gamePost(1, 1)->id)
        ->assertDontSeeHtml('moderation-game-lost');

    $this->actingAs(User::factory()->moderator()->create());
    Livewire::test(ListReports::class)
        ->call('select', $report->id)
        ->call('askToHideTarget')
        ->assertSee('The game “'.$draft['game']->title.'” stops for players: this post is in pair 2.')
        ->assertDontSee('Open the game’s content');
});

it('says so before hiding on the site itself, and hides when asked again', function (string $variant) {
    $draft = publishableGameDraft(2);
    liveGame($draft);
    $post = postInPair($draft, 1);
    $this->actingAs(User::factory()->moderator()->create());

    $page = Livewire::test(InlinePostModeration::class, ['postId' => $post->id, 'variant' => $variant])
        ->call('hide')
        ->assertSee(trans_choice('ui.moderation.hide_stops_games', 1, ['games' => $draft['game']->title]))
        ->assertNotDispatched('post-moderated');
    expect($post->fresh()->status)->toBe(PostStatus::Published);

    $page->call('hideAnyway')->assertDispatched('post-moderated')->assertDontSee('moderation-stops-games', false);
    expect($post->fresh()->status)->toBe(PostStatus::Hidden);

    $other = gamePost(1, 1);
    Livewire::test(InlinePostModeration::class, ['postId' => $other->id, 'variant' => $variant])->call('hide')->assertDispatched('post-moderated');
    expect($other->fresh()->status)->toBe(PostStatus::Hidden);
})->with(['panel', 'menu']);

it('hides for nobody who may not moderate, asked either way', function (string $variant, string $method, ?Closure $as) {
    $draft = publishableGameDraft(1);
    liveGame($draft);
    $post = postInPair($draft, 1);
    $as === null ? auth()->logout() : $this->actingAs($as());

    Livewire::test(InlinePostModeration::class, ['postId' => $post->id, 'variant' => $variant])
        ->call($method)
        ->assertSet('error', __('ui.moderation.not_allowed'))
        ->assertSet('stopsGames', null)
        ->assertNotDispatched('post-moderated');
    expect($post->fresh()->status)->toBe(PostStatus::Published);
})->with(['panel', 'menu'])->with(['hide', 'hideAnyway'])->with(['a guest' => [null], 'a member' => [fn () => User::factory()->create()]]);

it('takes back what the last try said before it warns', function () {
    $draft = publishableGameDraft(1);
    liveGame($draft);
    $this->actingAs(User::factory()->moderator()->create());

    Livewire::test(InlinePostModeration::class, ['postId' => postInPair($draft, 1)->id])
        ->set('reason', str_repeat('a', InlinePostModeration::REASON_LIMIT + 1))
        ->call('hideAnyway')
        ->assertNotSet('error', null)
        ->set('reason', 'spam')
        ->call('hide')
        ->assertSet('error', null)
        ->assertSet('stopsGames', [$draft['game']->title]);
});

it('names the one game hiding the post would stop, and every game when it would stop several', function () {
    $first = publishableGameDraft(1);
    liveGame($first);
    $post = postInPair($first, 1);
    $this->actingAs(User::factory()->moderator()->create());

    Livewire::test(InlinePostModeration::class, ['postId' => $post->id])
        ->call('hide')
        ->assertSee('This post is in the game “'.$first['game']->title.'”. While the post is hidden, it can’t be played.');

    $second = publishableGameDraft(1);
    $second['set']->rounds()->orderBy('position')->firstOrFail()->options()->orderBy('position')->firstOrFail()->update(['post_id' => $post->id]);
    liveGame($second);

    Livewire::test(InlinePostModeration::class, ['postId' => $post->id])
        ->call('hide')
        ->assertSet('stopsGames', fn (array $titles): bool => count($titles) === 2)
        ->assertSee('This post is in these games: ')
        ->assertSee($first['game']->title)
        ->assertSee($second['game']->title)
        ->assertSee('While the post is hidden, they can’t be played.');
    expect($post->fresh()->status)->toBe(PostStatus::Published);
});

it('marks a stopped game in the list and in its editor, with the pair to replace', function () {
    $draft = publishableGameDraft(3);
    liveGame($draft);
    $this->actingAs($draft['admin']);

    $this->get(GameResource::getUrl('index'))->assertOk()->assertDontSee('game-lost');

    postInPair($draft, 3)->update(['status' => PostStatus::Hidden]);

    $page = Livewire::test(ListGames::class)
        ->assertSee('Replace pair 3')
        ->assertSeeHtml('href="'.GameResource::getUrl('content', ['record' => $draft['game'], 'set' => $draft['set']->id]).'"');
    expect($page->viewData('rows')[0]['status']['label'])->toBe('Stopped');

    $this->get(GameResource::getUrl('edit', ['record' => $draft['game']]))->assertOk()->assertSee('Status · Stopped');
});

it('tells the active administrators once of a stop, and anew once the game has played again', function () {
    Notification::fake();
    $draft = publishableGameDraft(2);
    liveGame($draft);
    $banned = User::factory()->admin()->create(['status' => UserStatus::Banned]);
    $post = postInPair($draft, 1);

    $this->artisan('games:tell-of-stopped')->expectsOutputToContain('Told of 0 stopped games')->assertSuccessful();

    $post->update(['status' => PostStatus::Hidden]);
    $this->artisan('games:tell-of-stopped')->expectsOutputToContain('Told of 1 stopped games')->assertSuccessful();
    $this->artisan('games:tell-of-stopped')->expectsOutputToContain('Told of 0 stopped games')->assertSuccessful();

    Notification::assertSentToTimes($draft['admin'], GameStoppedNotification::class, 1);
    Notification::assertNotSentTo($banned, GameStoppedNotification::class);

    $post->update(['status' => PostStatus::Published]);
    $this->artisan('games:tell-of-stopped')->assertSuccessful();
    expect($draft['game']->fresh()->stopped_told_at)->toBeNull();

    $post->update(['status' => PostStatus::Hidden]);
    $this->artisan('games:tell-of-stopped')->assertSuccessful();
    Notification::assertSentToTimes($draft['admin'], GameStoppedNotification::class, 2);
});

it('keeps a stop to be told while it cannot be sent, or there is nobody to send it to', function () {
    Exceptions::fake();
    $draft = publishableGameDraft(1);
    liveGame($draft);
    postInPair($draft, 1)->update(['status' => PostStatus::Hidden]);
    Notification::shouldReceive('send')->once()->andThrow(new RuntimeException('no queue'));

    $this->artisan('games:tell-of-stopped')->expectsOutputToContain('Told of 0 stopped games')->assertSuccessful();
    Exceptions::assertReported(RuntimeException::class);
    expect($draft['game']->fresh()->stopped_told_at)->toBeNull();

    User::query()->update(['status' => UserStatus::Banned]);
    $this->artisan('games:tell-of-stopped')->expectsOutputToContain('Told of 0 stopped games')->assertSuccessful();
    expect($draft['game']->fresh()->stopped_told_at)->toBeNull();
});

it('writes what stopped, for whom, where, and what to do', function () {
    $draft = publishableGameDraft(1);
    $version = new LostGameVersion('V1', $draft['set']->id, [2, 5]);
    $mail = fn (GameLosingPosts $game) => (new GameStoppedNotification($game))->toMail($draft['admin']);

    $everyone = $mail(new GameLosingPosts($draft['game']->id, 'Trust Your Taste', [$version], GameAudience::cases(), true));
    expect($everyone->subject)->toBe('“Trust Your Taste” has stopped')
        ->and($everyone->introLines[0])->toContain('in pairs 2 and 5')->toContain('V1 can’t be given out')->toContain('players have no other version')
        ->and($everyone->actionUrl)->toBe(GameResource::getUrl('content', ['record' => $draft['game']->id, 'set' => $draft['set']->id], panel: 'admin'));

    expect($mail(new GameLosingPosts($draft['game']->id, 'Trust Your Taste', [$version], [GameAudience::Anonymous], false))->subject)->toBe('“Trust Your Taste” has stopped for anonymous visitors');
});
