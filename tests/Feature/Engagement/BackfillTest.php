<?php

use App\Actions\Engagement\BackfillEngagementFactsAction;
use App\Actions\Games\RecordGameAnswerAction;
use App\Enums\CommentStatus;
use App\Enums\EngagementSignal;
use App\Enums\GameAudience;
use App\Enums\ReportStatus;
use App\Enums\SocialProvider;
use App\Enums\VoteType;
use App\Livewire\Games\PlayGame;
use App\Models\Comment;
use App\Models\CommentVote;
use App\Models\EngagementFact;
use App\Models\Follow;
use App\Models\GameAttempt;
use App\Models\Post;
use App\Models\PostSave;
use App\Models\PostVote;
use App\Models\ProjectSettings;
use App\Models\Report;
use App\Models\User;
use App\Models\UserActivityDay;
use App\Support\Engagement\EngagementSubject;
use App\Support\Games\Play\GameVisitor;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

/*
 * The site's history brought into the journal (docs/architecture/engagement.md,
 * "The history"): what members did before Engagement, as the facts the site
 * would have recorded, each dated when it happened on the member's own day —
 * once, however often the history is read again, and nothing of a Persona's.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00'));
});

it('brings in what members did, dated when they did it, and nothing twice', function () {
    $member = User::factory()->create(['created_at' => '2025-06-01 09:00:00', 'email_verified_at' => '2025-06-01 09:05:00']);
    $member->forceFill(['timezone' => 'Europe/Berlin'])->save();
    $member->socialAccounts()->create(['provider' => SocialProvider::Google, 'provider_user_id' => 'g-1', 'provider_email' => $member->email, 'provider_email_verified' => true]);
    $author = User::factory()->create(['created_at' => '2026-01-01 09:00:00']);
    $post = Post::factory()->published()->for($author)->create(['published_at' => '2026-03-01 12:00:00']);
    PostVote::factory()->create(['user_id' => $member->id, 'post_id' => $post->id, 'type' => VoteType::Up, 'created_at' => '2026-03-02 23:30:00']);
    PostSave::query()->forceCreate(['user_id' => $member->id, 'post_id' => $post->id, 'created_at' => '2026-03-03 10:00:00', 'updated_at' => '2026-03-03 10:00:00']);
    Follow::query()->forceCreate(['follower_id' => $member->id, 'author_id' => $author->id, 'created_at' => '2026-03-04 10:00:00', 'updated_at' => '2026-03-04 10:00:00']);
    $comment = Comment::factory()->for($post)->for($author)->create(['status' => CommentStatus::Visible, 'created_at' => '2026-03-05 10:00:00']);
    Comment::factory()->for($post)->for($member)->create(['status' => CommentStatus::Visible, 'parent_id' => $comment->id, 'created_at' => '2026-03-05 11:00:00']);
    CommentVote::query()->forceCreate(['user_id' => $member->id, 'comment_id' => $comment->id, 'type' => VoteType::Up, 'created_at' => '2026-03-05 12:00:00', 'updated_at' => '2026-03-05 12:00:00']);
    Report::factory()->create(['reporter_id' => $member->id, 'status' => ReportStatus::Resolved, 'resolved_at' => '2026-03-06 10:00:00']);
    UserActivityDay::query()->forceCreate(['user_id' => $member->id, 'day' => '2026-03-02', 'voted' => true, 'commented' => false, 'posted' => false, 'played' => false, 'first_at' => '2026-03-02 23:30:00']);

    $written = app(BackfillEngagementFactsAction::class)->handle(CarbonImmutable::now());

    expect(engagementSignalsOf($member))->toBe(['account.anniversary', 'account.email_confirmed', 'account.registered', 'account.social_linked', 'author.followed', 'comment.posted', 'comment.replied', 'day.active', 'post.saved', 'report.upheld', 'streak.day', 'vote.cast'])
        ->and(engagementSignalsOf($author))->toContain('post.published', 'my_post.voted', 'follower.gained', 'my_comment.replied', 'my_comment.upvoted', 'comment.kept')
        // Half past eleven at night in UTC was the next morning in Berlin.
        ->and(EngagementFact::query()->where('signal', 'vote.cast')->sole()->local_day)->toBe('2026-03-03')
        // The vote's day and the reply's, each once, the vote's counted by Analytics too.
        ->and(EngagementFact::query()->where('user_id', $member->id)->where('signal', 'day.active')->orderBy('subject')->pluck('subject')->all())->toBe(['day:2026-03-03', 'day:2026-03-05'])
        ->and(EngagementFact::query()->where('signal', 'account.anniversary')->sole()->subject)->toBe('year:1')
        ->and(array_sum($written))->toBe(EngagementFact::query()->count());

    // Read again: nothing new.
    expect(array_sum(app(BackfillEngagementFactsAction::class)->handle(CarbonImmutable::now())))->toBe(0);
});

it('brings in nothing of a Persona or staff, nor for what they did', function () {
    $persona = User::factory()->persona()->create();
    $admin = User::factory()->admin()->create();
    $author = User::factory()->create();
    $post = Post::factory()->published()->for($author)->create();
    PostVote::factory()->create(['user_id' => $persona->id, 'post_id' => $post->id, 'type' => VoteType::Up]);
    Follow::query()->forceCreate(['follower_id' => $admin->id, 'author_id' => $author->id]);

    app(BackfillEngagementFactsAction::class)->handle(CarbonImmutable::now(), ['votes', 'follows']);

    expect(EngagementFact::query()->whereIn('user_id', [$persona->id, $admin->id])->exists())->toBeFalse()
        ->and(engagementSignalsOf($author))->toBe([]);
});

it('reads only the parts asked for, and names the parts it does not know', function () {
    // Signed up, the address not confirmed yet: one fact.
    User::factory()->unverified()->create();

    $this->artisan('engagement:backfill', ['--source' => ['accounts']])
        ->expectsOutput('accounts: 1 new fact')
        ->assertSuccessful();

    $this->artisan('engagement:backfill', ['--source' => ['nonsense']])->assertExitCode(2);
    // "0" is a name too, not none.
    $this->artisan('engagement:backfill', ['--source' => ['0']])->assertExitCode(2);
});

it('dates an anniversary from history on the member’s own date, as the live recorder finds it', function () {
    // 23:30 UTC on 28 February 2024 was 29 February in Berlin: its anniversary falls on 28 February in Berlin.
    $member = User::factory()->create(['created_at' => '2024-02-28 23:30:00', 'timezone' => 'Europe/Berlin']);

    app(BackfillEngagementFactsAction::class)->handle(CarbonImmutable::parse('2025-03-05 12:00:00'), ['accounts']);

    expect(EngagementFact::query()->where('user_id', $member->id)->where('signal', 'account.anniversary')->sole()->local_day)->toBe('2025-02-28');
});

it('brings in a member game as the site recorded it when it was played', function () {
    ProjectSettings::factory()->create();
    $draft = publishableGameDraft(2);
    liveGame($draft);
    $member = User::factory()->create();
    Livewire::actingAs($member)->test(PlayGame::class, ['slug' => $draft['game']->slug])->call('init')->call('continue');
    $attempt = GameAttempt::query()->sole();
    $visitor = new GameVisitor(GameAudience::Authenticated, $member->id, null);

    for ($round = 0; $round < $attempt->version->read()->roundCount(); $round++) {
        app(RecordGameAnswerAction::class)->handle($attempt, $visitor, $round, 0);
    }

    // The day of the member's streak too: brought in with each active day, as the live site counts it.
    $games = ['game.started', 'game.completed', 'game.points', 'game.perfect', 'round.answered', 'my_post.in_game', 'day.active', 'streak.day'];
    $live = EngagementFact::query()->whereIn('signal', $games)->orderBy('signal')->orderBy('subject')->get()->map(fn (EngagementFact $fact): array => [$fact->signal->value, $fact->subject, $fact->value, $fact->filters])->all();
    EngagementFact::query()->delete();

    app(BackfillEngagementFactsAction::class)->handle(CarbonImmutable::now(), ['games', 'rounds', 'pictures']);

    expect(EngagementFact::query()->orderBy('signal')->orderBy('subject')->get()->map(fn (EngagementFact $fact): array => [$fact->signal->value, $fact->subject, $fact->value, $fact->filters])->all())->toBe($live);
});

it('keeps a leap-day sign-up anniversary on 28 February in other years', function () {
    $member = User::factory()->unverified()->create(['created_at' => '2024-02-29 12:00:00']);

    app(BackfillEngagementFactsAction::class)->handle(CarbonImmutable::now(), ['accounts']);

    expect(EngagementFact::query()->where('signal', 'account.anniversary')->orderBy('subject')->get()->map(fn (EngagementFact $fact): array => [$fact->subject, $fact->local_day])->all())
        ->toBe([['year:1', '2025-02-28'], ['year:2', '2026-02-28']]);
});

it('takes back a report’s fact from history only once reopened, never for a report deleted since with its post', function () {
    $reporter = User::factory()->create();
    $reopened = Report::factory()->create(['reporter_id' => $reporter->id, 'status' => ReportStatus::Open, 'resolved_at' => null]);
    engagementFact($reporter, EngagementSignal::ReportUpheld, EngagementSubject::of('report', $reopened->id), '2026-03-06 10:00:00');
    // A report purged with the post it was about: its decision stands.
    engagementFact($reporter, EngagementSignal::ReportUpheld, EngagementSubject::of('report', 999_999), '2026-03-06 10:00:00');

    app(BackfillEngagementFactsAction::class)->handle(CarbonImmutable::now(), ['reports']);

    expect(EngagementFact::query()->where('signal', 'report.upheld')->pluck('subject')->all())->toBe(['report:999999']);
});
