<?php

use App\Actions\Engagement\RecordAnniversariesAction;
use App\Actions\Engagement\RecordHotPostsAction;
use App\Actions\Engagement\RecordKeptCommentsAction;
use App\Actions\Profile\UpdateUserProfileAction;
use App\Actions\Users\TouchMemberVisitAction;
use App\Enums\CommentStatus;
use App\Models\Comment;
use App\Models\EngagementFact;
use App\Models\GameVersionPost;
use App\Models\Post;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/*
 * What Engagement learns from the site over time rather than from one action
 * (docs/architecture/engagement.md, "What the site records"): a profile
 * completed, a member back after days away, comments kept through moderation,
 * posts on the first page of Hot, members' pictures in a game, and sign-up
 * anniversaries — each once, however often it is looked for.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00'));
});

it('records a profile completed once it has an avatar, a display name and a few words, and once only', function () {
    Storage::fake('public');
    $member = User::factory()->create();
    $profile = app(UpdateUserProfileAction::class);

    $profile->execute($member, ['display_name' => 'Ivan', 'bio' => null, 'rating_activity_visibility' => 'private'], null);

    expect(engagementSignalsOf($member))->toBe([]);

    $profile->execute($member->fresh(), ['display_name' => 'Ivan', 'bio' => 'I rate plates.', 'rating_activity_visibility' => 'private'], UploadedFile::fake()->image('me.jpg', 400, 400));
    $profile->execute($member->fresh(), ['display_name' => 'Ivan', 'bio' => 'I rate plates and posts.', 'rating_activity_visibility' => 'private'], null);

    expect(EngagementFact::query()->where('signal', 'account.profile_completed')->count())->toBe(1);
});

it('records a member back after days away, with the longest of 14, 30 and 60 days reached', function (int $daysAway, ?string $reached) {
    $member = User::factory()->create(['last_seen_at' => CarbonImmutable::now()->subDays($daysAway)]);

    app(TouchMemberVisitAction::class)->handle($member, CarbonImmutable::now());

    $fact = EngagementFact::query()->where('signal', 'account.returned')->first();

    expect($fact?->filters['days_away'] ?? null)->toBe($reached)
        ->and($fact?->value)->toBe($reached === null ? null : $daysAway);
})->with([
    'a few days' => [5, null],
    'over two weeks' => [20, '14'],
    'over a month' => [45, '30'],
    'over two months' => [70, '60'],
]);

it('reads a run whose fact could not be written again next time, never moving past it', function () {
    $member = User::factory()->create();
    $post = Post::factory()->published()->create();
    Comment::factory()->for($post)->for($member)->create(['status' => CommentStatus::Visible, 'created_at' => '2026-12-08 07:00:00']);
    // The journal refuses the write.
    DB::listen(function ($query): void {
        if (str_contains($query->sql, 'insert') && str_contains($query->sql, 'engagement_facts')) {
            throw new RuntimeException('The journal is away.');
        }
    });

    app(RecordKeptCommentsAction::class)->handle(CarbonImmutable::now());

    expect(Cache::get('engagement.kept_comments_through'))->toBeNull();
});

it('records a top-level comment kept through moderation for 48 hours, dated when they ran out, once', function () {
    $member = User::factory()->create();
    $post = Post::factory()->published()->create();
    $kept = Comment::factory()->for($post)->for($member)->create(['status' => CommentStatus::Visible, 'created_at' => '2026-12-08 07:00:00']);
    // Not 48 hours old yet; hidden by a moderator.
    Comment::factory()->for($post)->for($member)->create(['status' => CommentStatus::Visible, 'created_at' => '2026-12-09 09:00:00']);
    Comment::factory()->for($post)->for($member)->create(['status' => CommentStatus::Hidden, 'created_at' => '2026-12-08 09:00:00']);
    $deleted = Comment::factory()->for($post)->for($member)->create(['status' => CommentStatus::Visible, 'created_at' => '2026-12-08 09:00:00']);
    $deleted->delete();
    // A reply, counted when written; a Persona's; one older than the week looked back on.
    Comment::factory()->for($post)->for($member)->create(['status' => CommentStatus::Visible, 'created_at' => '2026-12-08 09:00:00', 'parent_id' => $kept->id]);
    Comment::factory()->for($post)->for(User::factory()->persona())->create(['status' => CommentStatus::Visible, 'created_at' => '2026-12-08 09:00:00']);
    Comment::factory()->for($post)->for($member)->create(['status' => CommentStatus::Visible, 'created_at' => '2026-11-20 09:00:00']);

    expect(app(RecordKeptCommentsAction::class)->handle(CarbonImmutable::now()))->toBe(1)
        // The next run reads only what came of age since the last stopped, an hour over: nothing new.
        ->and(app(RecordKeptCommentsAction::class)->handle(CarbonImmutable::now()->addMinutes(10)))->toBe(0);

    $fact = EngagementFact::query()->where('signal', 'comment.kept')->sole();

    expect($fact->subject)->toBe("comment:{$kept->id}")
        ->and($fact->occurred_at->toDateTimeString())->toBe('2026-12-10 07:00:00');
});

it('records a post on the first page of Hot for its author once, and no fresh post nobody has voted on', function () {
    $author = User::factory()->create();
    $hot = Post::factory()->published()->for($author)->create(['upvotes_count' => 12, 'hot_score' => 5.0, 'published_at' => now()->subHours(3)]);
    $fresh = Post::factory()->published()->for(User::factory())->create(['upvotes_count' => 0, 'hot_score' => 9.0, 'published_at' => now()]);
    $personas = Post::factory()->published()->for(User::factory()->persona())->create(['upvotes_count' => 30, 'hot_score' => 8.0]);

    app(RecordHotPostsAction::class)->handle(CarbonImmutable::now());
    app(RecordHotPostsAction::class)->handle(CarbonImmutable::now());

    expect(EngagementFact::query()->where('signal', 'my_post.hot')->sole()->subject)->toBe("post:{$hot->id}")
        ->and(EngagementFact::query()->where('user_id', $fresh->user_id)->exists())->toBeFalse()
        ->and(EngagementFact::query()->where('user_id', $personas->user_id)->exists())->toBeFalse();
});

it('records the members whose post pictures a published game version uses, once a post and game', function () {
    $draft = publishableGameDraft(1);

    $version = liveGame($draft);
    $postIds = GameVersionPost::query()->where('version_id', $version->id)->pluck('post_id');

    expect(EngagementFact::query()->where('signal', 'my_post.in_game')->count())->toBe(Post::query()->whereKey($postIds)->whereHas('user', fn ($query) => $query->where('role', 'user'))->count())
        ->and(EngagementFact::query()->where('signal', 'my_post.in_game')->first()?->filters)->toBe(['game' => (string) $draft['game']->id]);
});

it('records a sign-up anniversary on the member own date, once a year, and the leap day on 28 February', function () {
    $member = User::factory()->create(['created_at' => '2025-12-10 08:00:00']);
    // Signed up on 11 December in Tokyo: not their date yet at 10:00 UTC on the 10th.
    $tokyo = User::factory()->create(['created_at' => '2025-12-10 20:00:00', 'timezone' => null]);
    $tokyo->forceFill(['timezone' => 'Asia/Tokyo'])->save();
    User::factory()->create(['created_at' => '2026-03-01 08:00:00']);

    app(RecordAnniversariesAction::class)->handle(CarbonImmutable::now());
    app(RecordAnniversariesAction::class)->handle(CarbonImmutable::now());

    $fact = EngagementFact::query()->where('signal', 'account.anniversary')->sole();

    expect($fact->user_id)->toBe($member->id)
        ->and($fact->subject)->toBe('year:1')
        ->and($fact->value)->toBe(1);

    $leap = User::factory()->create(['created_at' => '2024-02-29 12:00:00']);

    expect(RecordAnniversariesAction::yearsToday($leap, CarbonImmutable::parse('2027-02-28 12:00:00')))->toBe(3)
        ->and(RecordAnniversariesAction::yearsToday($leap, CarbonImmutable::parse('2028-02-29 12:00:00')))->toBe(4)
        ->and(RecordAnniversariesAction::yearsToday($leap, CarbonImmutable::parse('2028-02-28 12:00:00')))->toBeNull();
});

it('finds every member whose anniversary is today in their own zone, across the end of February', function (string $signedUp, string $zone, string $now, int $years) {
    // Each one's anniversary is today on their own clock, though their sign-up's UTC date is two days off
    // today's, or around a February with a 29th as their sign-up's year had none.
    $member = User::factory()->create(['created_at' => $signedUp]);
    $member->forceFill(['timezone' => $zone])->save();

    expect(RecordAnniversariesAction::yearsToday($member, CarbonImmutable::parse($now)))->toBe($years);

    app(RecordAnniversariesAction::class)->handle(CarbonImmutable::parse($now));
    app(RecordAnniversariesAction::class)->handle(CarbonImmutable::parse($now));

    expect(EngagementFact::query()->where('signal', 'account.anniversary')->where('user_id', $member->id)->pluck('subject')->all())->toBe(["year:{$years}"]);
})->with([
    // 28 February 2023 at 19:00 in Los Angeles, 1 March in UTC; in 2024 the day after 28 February is the 29th.
    'west of UTC, into a leap year' => ['2023-03-01 03:00:00', 'America/Los_Angeles', '2024-02-28 12:00:00', 1],
    // 1 March 2023 at 07:00 in Tokyo, 28 February in UTC; on 1 March 2024 UTC is two days past that.
    'east of UTC, into a leap year' => ['2023-02-28 22:00:00', 'Asia/Tokyo', '2024-03-01 10:00:00', 1],
    // 29 February 2024 in Moscow, kept on 28 February of a common year.
    'a leap day, in a common year' => ['2024-02-29 05:00:00', 'Europe/Moscow', '2025-02-28 12:00:00', 1],
    // 31 December in Kiritimati (UTC+14), 30 December in UTC.
    'the end of the year, far east' => ['2024-12-30 11:00:00', 'Pacific/Kiritimati', '2025-12-31 00:30:00', 1],
]);

it('sifts the sign-ups by days within two of today, as a common and as a leap year count them', function () {
    $days = array_map(fn (array $day): string => sprintf('%02d-%02d', ...$day), RecordAnniversariesAction::signUpDays(CarbonImmutable::parse('2025-02-28 12:00:00')));

    expect($days)->toBe(['02-26', '02-27', '02-28', '02-29', '03-01', '03-02']);
});

it('looks for kept comments every hour and anniversaries at noon UTC, never one run twice at once', function (string $command, string $expression) {
    $events = collect(app(Schedule::class)->events())->filter(fn ($event): bool => str_contains((string) $event->command, $command));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe($expression)
        ->and($events->first()->withoutOverlapping)->toBeTrue();
})->with([
    'kept comments' => ['engagement:record-kept-comments', '0 * * * *'],
    'anniversaries' => ['engagement:record-anniversaries', '0 12 * * *'],
]);

it('reads the first page of Hot once the hourly recount of hot scores has finished, never on a schedule of its own', function (int $exitCode) {
    $events = collect(app(Schedule::class)->events());

    expect($events->filter(fn ($event): bool => str_contains((string) $event->command, 'engagement:record-hot-posts')))->toHaveCount(0);

    $post = Post::factory()->published()->for(User::factory())->create(['upvotes_count' => 12, 'hot_score' => 5.0]);
    $recount = $events->first(fn ($event): bool => str_contains((string) $event->command, 'posts:recalculate-hot-scores'));
    // What the scheduler does once the recount has finished, in this process: the recount itself runs as a process of
    // its own, which reads a database of its own where tests keep theirs in memory or in a transaction.
    $recount->finish(app(), $exitCode);

    expect(EngagementFact::query()->where('signal', 'my_post.hot')->sole()->subject)->toBe("post:{$post->id}");
})->with([
    'every post recounted' => [0],
    // The recount recalculates every other post and then fails: a post that always fails must not stop the rest.
    'a post it could not recount' => [1],
]);

it('says what each run found', function () {
    $this->artisan('engagement:record-kept-comments')->expectsOutput('Found 0 comments kept.')->assertSuccessful();
    $this->artisan('engagement:record-hot-posts')->expectsOutput('Found 0 posts on the first page of Hot.')->assertSuccessful();
    $this->artisan('engagement:record-anniversaries')->expectsOutput('Found 0 anniversaries.')->assertSuccessful();
});
