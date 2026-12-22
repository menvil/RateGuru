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
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Notifications\GameStoppedNotification;
use App\Queries\Games\GamesLosingPostsQuery;
use App\Support\Games\GameLosingPosts;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * A published version that shows a post no longer on the site can be played by nobody, and a live game with no other
 * stops: said before a post is hidden, marked in the games list, and told to the administrators once
 * (docs/architecture/games.md, "Versions").
 */

beforeEach(fn () => ProjectSettings::factory()->create());

/** The post in the draft's round, counted from 1, at option A. */
function postInPair(array $draft, int $pair): Post
{
    return $draft['set']->rounds()->orderBy('position')->get()[$pair - 1]->options()->orderBy('position')->firstOrFail()->post;
}

it('says which live game a post takes with it, in which pair, and that it stops', function () {
    $draft = publishableGameDraft(3);
    liveGame($draft);
    $post = postInPair($draft, 2);

    expect(app(GamesLosingPostsQuery::class)->ifTheyLeft([$post->id]))
        ->toEqual([new GameLosingPosts($draft['game']->id, $draft['game']->title, ['V1'], [2], true)])
        ->and(app(GamesLosingPostsQuery::class)->ifTheyLeft([$post->id, postInPair($draft, 3)->id])[0]->place())->toBe('pairs 2 and 3')
        ->and(app(GamesLosingPostsQuery::class)->ifTheyLeft([gamePost(1, 1)->id, 0]))->toBe([])
        ->and(app(GamesLosingPostsQuery::class)->ifTheyLeft([]))->toBe([]);
});

it('says that the other versions go on when they do not show the post', function () {
    $draft = publishableGameDraft(2);
    $first = liveGame($draft);
    $lost = postInPair($draft, 1);
    $draft['set']->rounds()->orderBy('position')->firstOrFail()->options()->orderBy('position')->firstOrFail()->update(['post_id' => gamePost(900, 100)->id]);
    $second = app(PublishGameVersionAction::class)->handle($draft['admin'], $draft['game']->fresh(), $draft['set']->id, $draft['flow']->id);
    app(ApplyGameTrafficAction::class)->handle($draft['admin'], $draft['game']->fresh(), GameAudience::cases()[0], [$first->id => 50, $second->id => 50]);

    expect(app(GamesLosingPostsQuery::class)->ifTheyLeft([$lost->id]))->toEqual([new GameLosingPosts($draft['game']->id, $draft['game']->title, ['V1'], [1], false)])
        // Shown by both.
        ->and(app(GamesLosingPostsQuery::class)->ifTheyLeft([postInPair($draft, 2)->id])[0])->versions->toBe(['V1', 'V2'])->stops->toBeTrue();
});

it('leaves out a game that is not live, a version without traffic, and one already lost', function () {
    $paused = publishableGameDraft(1);
    liveGame($paused);
    app(ChangeGameStatusAction::class)->handle($paused['admin'], $paused['game']->fresh(), GameStatus::Paused);

    $live = publishableGameDraft(2);
    liveGame($live);
    $first = postInPair($live, 1);
    $query = app(GamesLosingPostsQuery::class);

    expect($query->ifTheyLeft([postInPair($paused, 1)->id]))->toBe([])
        ->and($query->lost($query->liveGameIds()))->toBe([]);

    $first->update(['status' => PostStatus::Hidden]);

    expect($query->ifTheyLeft([postInPair($live, 2)->id]))->toBe([])
        ->and($query->lost($query->liveGameIds()))->toEqual([$live['game']->id => new GameLosingPosts($live['game']->id, $live['game']->title, ['V1'], [1], true)]);
});

it('warns whoever hides the post, from Posts and from Reports, and links the game for those who run games', function () {
    $draft = publishableGameDraft(3);
    liveGame($draft);
    $post = postInPair($draft, 2);
    $report = reportOn($post);

    $this->actingAs($draft['admin']);
    Livewire::test(ListPosts::class, ['status' => 'published'])
        ->call('askToHide', $post->id)
        ->assertSee('The game “'.$draft['game']->title.'” stops for players: pair 2 shows this post.')
        ->assertSeeHtml(GameResource::getUrl('content', ['record' => $draft['game']->id]))
        ->call('closeConfirmation')
        ->call('askToHide', gamePost(1, 1)->id)
        ->assertDontSeeHtml('moderation-game-lost');

    $this->actingAs(User::factory()->moderator()->create());
    Livewire::test(ListReports::class)
        ->call('select', $report->id)
        ->call('askToHideTarget')
        ->assertSee('The game “'.$draft['game']->title.'” stops for players: pair 2 shows this post.')
        ->assertDontSee('Open the game’s content');
});

it('marks a stopped game in the list, with the pair to replace', function () {
    $draft = publishableGameDraft(3);
    liveGame($draft);
    $this->actingAs($draft['admin']);

    $this->get(GameResource::getUrl('index'))->assertOk()->assertDontSee('game-lost');

    postInPair($draft, 3)->update(['status' => PostStatus::Hidden]);

    Livewire::test(ListGames::class)
        ->assertSee('Stopped')
        ->assertSee('Replace pair 3')
        ->assertSeeHtml('href="'.GameResource::getUrl('content', ['record' => $draft['game']]).'"');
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

it('writes what stopped, where, and what to do', function () {
    $draft = publishableGameDraft(1);
    $mail = (new GameStoppedNotification(new GameLosingPosts($draft['game']->id, 'Trust Your Taste', ['V1', 'V2'], [2, 5], true)))->toMail($draft['admin']);

    expect($mail->subject)->toBe('“Trust Your Taste” has stopped')
        ->and($mail->introLines[0])->toContain('pairs 2 and 5')->toContain('V1 and V2')
        ->and($mail->actionUrl)->toBe(GameResource::getUrl('content', ['record' => $draft['game']->id], panel: 'admin'));
});
