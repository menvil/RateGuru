<?php

use App\Actions\Notifications\TellActivitySummariesAction;
use App\Actions\Votes\VoteCommentAction;
use App\Actions\Votes\VotePostAction;
use App\Enums\VoteType;
use App\Livewire\Notifications\NotificationBell;
use App\Models\Comment;
use App\Models\CommentVote;
use App\Models\Follow;
use App\Models\Post;
use App\Models\PostVote;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Notifications\ActivitySummaryNotification;
use App\Support\Notifications\NotificationMessage;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\DatabaseNotification;
use Livewire\Livewire;

/*
 * The evening's summary: how many votes and followers a day brought, once a day and in the member's own evening.
 */

/** @return list<string> what the member's summaries say, the newest first */
function summaries(User $member): array
{
    return $member->notifications()->where('type', ActivitySummaryNotification::class)->reorder()->latest()->orderByDesc('id')->get()
        ->map(fn (DatabaseNotification $notice): string => NotificationMessage::for($notice))->values()->all();
}

function votesFor(Post|Comment $what, int $count, VoteType $type = VoteType::Up): void
{
    $what instanceof Post
        ? PostVote::factory()->count($count)->for($what)->create(['type' => $type])
        : CommentVote::factory()->count($count)->for($what)->create(['type' => $type]);
}

function followersOf(User $member, int $count): void
{
    User::factory()->count($count)->create()->each(fn (User $follower) => Follow::factory()->create(['author_id' => $member->id, 'follower_id' => $follower->id]));
}

/** Tells the summaries due at a moment of the test's clock. */
function tellSummaries(string $at): int
{
    test()->travelTo(CarbonImmutable::parse($at, 'UTC'));

    return app(TellActivitySummariesAction::class)->handle(CarbonImmutable::now());
}

beforeEach(function () {
    app()->setLocale('en');
    ProjectSettings::factory()->create(['feature_flags' => ['show_follow_buttons' => true]]);
    $this->travelTo(CarbonImmutable::parse('2027-01-10 12:00:00', 'UTC'));
    $this->member = User::factory()->create(['timezone' => 'UTC']);
    $this->post = Post::factory()->published()->for($this->member)->create();
});

it('says in the evening how many upvotes and followers the day brought, in one notice', function () {
    votesFor($this->post, 9);
    votesFor(Comment::factory()->for($this->member)->create(), 3);
    votesFor($this->post, 2, VoteType::Down);
    followersOf($this->member, 1);
    // Their own vote is no news.
    CommentVote::factory()->for(Comment::factory()->for($this->member)->create())->for($this->member)->create(['type' => VoteType::Up]);

    expect(tellSummaries('2027-01-10 17:50:00'))->toBe(0)
        ->and(tellSummaries('2027-01-10 18:00:00'))->toBe(1)
        ->and(summaries($this->member))->toBe(['12 upvotes and 1 new follower'])
        // Once a day.
        ->and(tellSummaries('2027-01-10 19:00:00'))->toBe(0);
});

it('comes in the evening of the member\'s own time', function (?string $timezone, string $before, string $open) {
    $this->member->forceFill(['timezone' => $timezone])->save();
    votesFor($this->post, 1);

    expect(tellSummaries($before))->toBe(0)
        ->and(tellSummaries($open))->toBe(1)
        ->and(summaries($this->member))->toBe(['1 upvote']);
})->with([
    'New York' => ['America/New_York', '2027-01-10 22:50:00', '2027-01-10 23:00:00'],
    'Kolkata' => ['Asia/Kolkata', '2027-01-10 12:20:00', '2027-01-10 12:30:00'],
    'none known' => [null, '2027-01-10 17:50:00', '2027-01-10 18:00:00'],
]);

it('says nothing on a day that brought nothing, nor of downvotes', function () {
    votesFor($this->post, 5, VoteType::Down);

    expect(tellSummaries('2027-01-10 18:00:00'))->toBe(0)
        ->and(summaries($this->member))->toBe([]);
});

it('counts each vote on one evening only: what came after the summary is the next one\'s', function () {
    votesFor($this->post, 2);
    tellSummaries('2027-01-10 18:00:00');
    $this->member->unreadNotifications->markAsRead();

    $this->travelTo(CarbonImmutable::parse('2027-01-10 18:30:00', 'UTC'));
    votesFor($this->post, 3);
    expect(tellSummaries('2027-01-11 18:00:00'))->toBe(1)
        ->and(summaries($this->member))->toBe(['3 upvotes', '2 upvotes'])
        ->and(tellSummaries('2027-01-12 18:00:00'))->toBe(0);
});

it('adds to the summary not read yet, which stays one notice', function () {
    votesFor($this->post, 2);
    tellSummaries('2027-01-10 18:00:00');
    $id = $this->member->notifications()->sole()->id;

    $this->travelTo(CarbonImmutable::parse('2027-01-11 12:00:00', 'UTC'));
    votesFor($this->post, 1);
    followersOf($this->member, 2);
    tellSummaries('2027-01-11 18:00:00');

    // Much later, and still not read.
    $this->travelTo(CarbonImmutable::parse('2027-02-20 12:00:00', 'UTC'));
    votesFor($this->post, 1);
    tellSummaries('2027-02-20 18:00:00');

    expect(summaries($this->member))->toBe(['While you were away: 4 upvotes and 2 new followers'])
        ->and($this->member->notifications()->sole()->id)->toBe($id);
});

it('leaves out a vote taken back and what a deleted post had', function () {
    votesFor($this->post, 3);
    PostVote::query()->first()->delete();
    $gone = Post::factory()->published()->for($this->member)->create();
    votesFor($gone, 5);
    votesFor(Comment::factory()->for($this->member)->for($gone)->create(), 4);
    $gone->delete();

    tellSummaries('2027-01-10 18:00:00');
    expect(summaries($this->member))->toBe(['2 upvotes']);
});

it('counts what the member wants to hear of', function (array $off, array $expected) {
    $this->member->forceFill(['notices_off' => $off])->save();
    votesFor($this->post, 2);
    followersOf($this->member, 3);

    tellSummaries('2027-01-10 18:00:00');
    expect(summaries($this->member))->toBe($expected);
})->with([
    'no votes' => [['votes'], ['3 new followers']],
    'no followers' => [['followers'], ['2 upvotes']],
    'neither' => [['votes', 'followers'], []],
]);

it('gives someone who moves time zones no second summary the same evening', function () {
    votesFor($this->post, 1);
    expect(tellSummaries('2027-01-10 18:00:00'))->toBe(1);

    // Kiritimati, where it is already the next day's evening six hours later.
    $this->member->forceFill(['timezone' => 'Pacific/Kiritimati'])->save();
    votesFor($this->post, 1);
    expect(tellSummaries('2027-01-11 04:30:00'))->toBe(0)
        ->and(tellSummaries('2027-01-12 04:30:00'))->toBe(1);
});

it('tells no Persona, whose bell nobody reads', function () {
    $persona = User::factory()->persona()->create();
    votesFor(Post::factory()->published()->for($persona)->create(), 1);
    votesFor($this->post, 1);

    expect(tellSummaries('2027-01-10 18:00:00'))->toBe(1)
        ->and($persona->notifications()->count())->toBe(0);
});

it('loses nothing of an evening the scheduler missed', function () {
    votesFor($this->post, 1);
    tellSummaries('2027-01-10 18:00:00');
    $this->member->unreadNotifications->markAsRead();

    foreach (['2027-01-10 18:00:00', '2027-01-10 19:00:00', '2027-01-11 12:00:00'] as $at) {
        $this->travelTo(CarbonImmutable::parse($at, 'UTC'));
        votesFor($this->post, 1);
    }

    // None ran on the 11th, and on the 12th only at the end of the evening.
    expect(tellSummaries('2027-01-12 20:50:00'))->toBe(1)
        ->and(summaries($this->member))->toBe(['3 upvotes', '1 upvote']);
});

it('counts a vote from when it was written: a guest\'s from when they have an account, an upvote from when it was made of a downvote', function () {
    $comment = Comment::factory()->for($this->member)->for($this->post)->create();
    [$guest, $fan] = User::factory()->count(2)->create();
    votesFor($this->post, 1);
    app(VoteCommentAction::class)->handle($fan, $comment, VoteType::Down);
    tellSummaries('2027-01-10 18:00:00');
    $this->member->unreadNotifications->markAsRead();

    $this->travelTo(CarbonImmutable::parse('2027-01-11 10:00:00', 'UTC'));
    app(VotePostAction::class)->castUnlessVoted($guest, $this->post, VoteType::Up, CarbonImmutable::parse('2027-01-05 10:00:00', 'UTC'));
    app(VoteCommentAction::class)->handle($fan, $comment, VoteType::Up);

    expect($guest->postVotes()->sole()->created_at->toDateTimeString())->toBe('2027-01-05 10:00:00')
        ->and(tellSummaries('2027-01-11 18:00:00'))->toBe(1)
        ->and(summaries($this->member))->toBe(['2 upvotes', '1 upvote']);
});

it('tells later nothing that came while it was switched off', function () {
    $this->member->forceFill(['notices_off' => ['votes']])->save();
    votesFor($this->post, 4);
    expect(tellSummaries('2027-01-10 18:00:00'))->toBe(0);

    $this->member->forceFill(['notices_off' => null])->save();
    $this->travelTo(CarbonImmutable::parse('2027-01-11 09:00:00', 'UTC'));
    votesFor($this->post, 1);

    expect(tellSummaries('2027-01-11 18:00:00'))->toBe(1)
        ->and(summaries($this->member))->toBe(['1 upvote']);
});

it('says nothing again of what was switched off since the summary not read yet', function (string $off, string $expected) {
    votesFor($this->post, 2);
    followersOf($this->member, 3);
    tellSummaries('2027-01-10 18:00:00');

    $this->member->forceFill(['notices_off' => [$off]])->save();
    $this->travelTo(CarbonImmutable::parse('2027-01-11 09:00:00', 'UTC'));
    votesFor($this->post, 1);
    followersOf($this->member, 1);
    tellSummaries('2027-01-11 18:00:00');

    expect(summaries($this->member))->toBe([$expected]);
})->with([['votes', 'While you were away: 4 new followers'], ['followers', 'While you were away: 3 upvotes']]);

it('counts nobody twice in one notice, nor what was taken back since', function () {
    $fan = User::factory()->create();
    votesFor($this->post, 1);
    app(VotePostAction::class)->handle($fan, $this->post, VoteType::Up);
    followersOf($this->member, 1);
    tellSummaries('2027-01-10 18:00:00');

    $this->travelTo(CarbonImmutable::parse('2027-01-11 10:00:00', 'UTC'));
    // Taken back, and given again.
    app(VotePostAction::class)->handle($fan, $this->post, VoteType::Up);
    app(VotePostAction::class)->handle($fan, $this->post, VoteType::Up);
    Follow::query()->delete();
    tellSummaries('2027-01-11 18:00:00');

    expect(summaries($this->member))->toBe(['While you were away: 2 upvotes']);
});

it('tells the others when one cannot be told', function () {
    $other = User::factory()->create(['timezone' => 'UTC']);
    votesFor($this->post, 1);
    votesFor(Post::factory()->published()->for($other)->create(), 1);
    DatabaseNotification::creating(function (DatabaseNotification $notice): void {
        throw_if((int) $notice->notifiable_id === (int) $this->member->id, RuntimeException::class, 'Not written.');
    });

    expect(tellSummaries('2027-01-10 18:00:00'))->toBe(1)
        ->and(summaries($other))->toBe(['1 upvote']);
});

it('is told by the command the scheduler runs', function () {
    votesFor($this->post, 1);
    $this->travelTo(CarbonImmutable::parse('2027-01-10 18:00:00', 'UTC'));

    $this->artisan('notifications:tell-summaries')->expectsOutput('Told 1 members.')->assertSuccessful();
});

it('leads from the bell to the member\'s profile, under the name they have now', function () {
    votesFor($this->post, 1);
    tellSummaries('2027-01-10 18:00:00');
    $this->member->forceFill(['username' => 'renamed'])->save();
    $notice = $this->member->notifications()->sole();

    Livewire::actingAs($this->member)->test(NotificationBell::class)->assertSee('1 upvote')->assertSeeHtml(route('notifications.open', $notice->id));
    $this->actingAs($this->member)->get(route('notifications.open', $notice->id))->assertRedirect(route('profile.show', 'renamed'));
});

it('says the numbers in the form each takes in the reader\'s language', function (string $locale, string $expected) {
    app()->setLocale($locale);
    votesFor($this->post, 2);
    followersOf($this->member, 5);
    tellSummaries('2027-01-10 18:00:00');

    expect(summaries($this->member))->toBe([$expected]);
})->with([
    ['ru', '2 голоса «за» и 5 новых подписчиков'],
    ['de', '2 positive Stimmen und 5 neue Follower'],
    ['pl', '2 głosy za i 5 nowych obserwujących'],
]);
