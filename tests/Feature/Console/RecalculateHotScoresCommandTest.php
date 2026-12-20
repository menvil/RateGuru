<?php

use App\Models\Post;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;

it('handles empty database gracefully', function () {
    $this->artisan('posts:recalculate-hot-scores')
        ->expectsOutput('Recalculated hot scores for 0 posts.')
        ->assertExitCode(0);
});

it('recalculates hot scores for all posts', function () {
    $this->travelTo(CarbonImmutable::parse('2026-05-14 12:00:00'));

    $first = Post::factory()->published()->create([
        'upvotes_count' => 10,
        'downvotes_count' => 0,
        'comments_count' => 1,
        'hot_score' => 0,
        'created_at' => CarbonImmutable::parse('2026-05-14 10:00:00'),
    ]);

    $second = Post::factory()->published()->create([
        'upvotes_count' => 2,
        'downvotes_count' => 0,
        'comments_count' => 5,
        'hot_score' => 0,
        'created_at' => CarbonImmutable::parse('2026-05-13 10:00:00'),
    ]);

    $this->artisan('posts:recalculate-hot-scores')
        ->expectsOutput('Recalculated hot scores for 2 posts.')
        ->assertExitCode(0);

    expect((float) $first->fresh()->hot_score)->toBeGreaterThan(0);
    expect((float) $second->fresh()->hot_score)->toBeGreaterThan(0);
});

it('does not count a post deleted after its chunk was read', function () {
    $first = Post::factory()->published()->create();
    $second = Post::factory()->published()->create();

    // The second post goes once the first is saved, after the chunk holding
    // both was read.
    Post::saved(function (Post $saved) use ($first, $second): void {
        if ($saved->is($first)) {
            Post::query()->whereKey($second->id)->delete();
        }
    });

    $this->artisan('posts:recalculate-hot-scores')
        ->expectsOutput('Recalculated hot scores for 1 posts.')
        ->assertExitCode(0);
});

it('recalculates hot scores using chunk option', function () {
    Post::factory()->count(3)->published()->create([
        'upvotes_count' => 1,
        'hot_score' => 0,
    ]);

    $this->artisan('posts:recalculate-hot-scores --chunk=1')
        ->assertExitCode(0);

    expect(Post::query()->where('hot_score', '>', 0)->count())->toBe(3);
});

it('handles invalid chunk size by defaulting to minimum', function (string $chunk): void {
    $post = Post::factory()->published()->create([
        'upvotes_count' => 1,
        'hot_score' => 0,
    ]);

    $this->artisan('posts:recalculate-hot-scores', [
        '--chunk' => $chunk,
    ])->assertExitCode(0);

    expect((float) $post->fresh()->hot_score)->toBeGreaterThan(0);
})->with(['0', '-5', 'not-a-number']);

it('continues processing posts and reports failures', function () {
    $valid = Post::factory()->published()->create([
        'upvotes_count' => 1,
        'hot_score' => 0,
    ]);

    Post::factory()->published()->create([
        'created_at' => null,
        'hot_score' => 0,
    ]);

    $this->artisan('posts:recalculate-hot-scores')
        ->expectsOutput('Recalculated hot scores for 1 posts.')
        ->assertExitCode(1);

    expect((float) $valid->fresh()->hot_score)->toBeGreaterThan(0);
});

it('is scheduled hourly, so the score of a post nobody touches still decays', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains($event->command ?? '', 'posts:recalculate-hot-scores'))
        ->values();

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('0 * * * *')
        ->and($events->first()->withoutOverlapping)->toBeTrue()
        // Lapsing within the hour, so a sweep killed midway stops the decay for no longer.
        ->and($events->first()->expiresAt)->toBe(60);
});

it('runs in the scheduler\'s own process, after every other task of its minute has started', function () {
    // A restore waits for schedule:run to end before its backup: this sweep, a writer, is inside that wait.
    $events = array_values(app(Schedule::class)->events());
    $sweep = collect($events)->search(fn ($event): bool => str_contains($event->command ?? '', 'posts:recalculate-hot-scores'));

    expect($events[$sweep]->runInBackground)->toBeFalse()
        ->and($sweep)->toBe(count($events) - 1);
});

it('lowers the score of an old post nobody has voted on or commented since', function () {
    $this->travelTo(CarbonImmutable::parse('2026-05-14 12:00:00'));
    $post = Post::factory()->published()->create([
        'upvotes_count' => 10,
        'downvotes_count' => 0,
        'comments_count' => 2,
        'created_at' => CarbonImmutable::parse('2026-05-14 11:00:00'),
    ]);
    $this->artisan('posts:recalculate-hot-scores')->assertExitCode(0);
    $fresh = (float) $post->fresh()->hot_score;

    $this->travelTo(CarbonImmutable::parse('2026-05-17 12:00:00'));
    $this->artisan('posts:recalculate-hot-scores')->assertExitCode(0);

    expect((float) $post->fresh()->hot_score)->toBeLessThan($fresh);
});

it('reads each post once, under its lock, whatever the chunk boundaries', function (int $posts) {
    Post::factory()->count($posts)->published()->create(['upvotes_count' => 3, 'hot_score' => 0]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->artisan('posts:recalculate-hot-scores', ['--chunk' => 2])->assertExitCode(0);
    DB::disableQueryLog();

    $postReads = array_values(array_filter(
        array_column(DB::getQueryLog(), 'query'),
        fn (string $query): bool => preg_match('/^select\b.*\bfrom\W+posts\W/i', $query) === 1 && ! str_contains(strtolower($query), 'count('),
    ));
    // The chunks read only ids; every other read of a post is a post's whole row, read under its lock.
    $chunks = array_filter($postReads, fn (string $query): bool => preg_match('/^select\W+(\w+\W+)?id\W+from/i', $query) === 1);
    $locked = array_diff_key($postReads, $chunks);

    // One locked read a post, its score saved from it; SQLite takes no row lock, so says none.
    expect($locked)->toHaveCount($posts)
        ->and(count($chunks))->toBeLessThanOrEqual(intdiv($posts, 2) + 1)
        ->and(array_filter($locked, fn (string $query): bool => ! str_contains(strtolower($query), 'for update')))->toBe(DB::getDriverName() === 'sqlite' ? $locked : [])
        ->and(Post::query()->where('hot_score', '>', 0)->count())->toBe($posts);
})->with(['an odd number' => [5], 'a whole number of chunks' => [4]]);
