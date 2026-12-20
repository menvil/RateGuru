<?php

use App\Models\Post;
use App\Models\PostRatingTotal;
use App\Models\RatingVote;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;

/*
 * The stored totals the cards read, counted again from the votes
 * (docs/rating/configurable-voting.md, "Stored totals"): with --check only
 * the posts that differ are reported, failing; without it those posts' totals
 * are written again under their locks, and the difference is logged.
 */

/**
 * Three posts' answers, two of them stored wrongly: a count changed, and a
 * row of an option nobody chose on a post nobody answered.
 *
 * @return array{changed: Post, unbacked: Post, matching: Post}
 */
function driftedRatingTotals(): array
{
    [$group, [$first, $second]] = votableRatingQuestion();
    [$changed, $matching, $unbacked] = Post::factory()->count(3)->published()->create();
    RatingVote::factory()->count(2)->for($changed)->for($group, 'group')->for($first, 'option')->create();
    RatingVote::factory()->for($matching)->for($group, 'group')->for($second, 'option')->create();
    PostRatingTotal::query()->where('post_id', $changed->id)->update(['votes' => 9]);
    PostRatingTotal::query()->insert(['post_id' => $unbacked->id, 'rating_group_id' => $group->id, 'rating_option_id' => $first->id, 'votes' => 4]);

    return ['changed' => $changed, 'unbacked' => $unbacked, 'matching' => $matching];
}

it('reports the posts whose stored totals differ from their votes with --check, failing and writing nothing', function () {
    ['changed' => $changed, 'unbacked' => $unbacked] = driftedRatingTotals();
    $before = storedRatingTotals();

    $this->artisan('ratings:rebuild-totals', ['--check' => true])
        ->expectsOutputToContain("The rating totals of 2 of 3 posts differ from their votes: {$changed->id}, {$unbacked->id}.")
        ->assertFailed();

    expect(storedRatingTotals())->toBe($before)
        ->and(storedRatingTotals())->not->toBe(countedRatingVotes());
});

it('writes again the totals that differ, logging them, and leaves the rest', function () {
    ['changed' => $changed, 'unbacked' => $unbacked, 'matching' => $matching] = driftedRatingTotals();
    Log::spy();

    $this->artisan('ratings:rebuild-totals')
        ->expectsOutputToContain("Wrote again the rating totals of 2 of 3 posts, which differed from their votes: {$changed->id}, {$unbacked->id}.")
        ->assertSuccessful();

    expect(storedRatingTotals())->toBe(countedRatingVotes())
        ->and(PostRatingTotal::query()->where('post_id', $matching->id)->sole()->votes)->toBe(1);

    Log::shouldHaveReceived('warning')
        ->once()
        ->withArgs(fn (string $message, array $context): bool => $message === 'Stored rating totals differed from their votes.'
            && $context === ['posts' => 2, 'post_ids' => [$changed->id, $unbacked->id], 'rewritten' => true]);

    $this->artisan('ratings:rebuild-totals', ['--check' => true])
        ->expectsOutputToContain('The rating totals of 3 posts match their votes.')
        ->assertSuccessful();
});

it('rebuilds every total from nothing, deleted posts\' among them', function () {
    [$group, [$first, $second]] = votableRatingQuestion();
    $posts = Post::factory()->count(3)->published()->create();
    RatingVote::factory()->count(2)->for($posts[0])->for($group, 'group')->for($first, 'option')->create();
    RatingVote::factory()->for($posts[1])->for($group, 'group')->for($second, 'option')->create();
    RatingVote::factory()->for($posts[2])->for($group, 'group')->for($second, 'option')->create();
    $posts[2]->delete();
    $counted = countedRatingVotes();
    PostRatingTotal::query()->delete();

    $this->artisan('ratings:rebuild-totals')->assertSuccessful();

    expect(storedRatingTotals())->toBe($counted)
        ->and($counted)->toHaveCount(3);
});

it('checks and writes one post only when one is named', function () {
    ['changed' => $changed, 'unbacked' => $unbacked] = driftedRatingTotals();

    $this->artisan('ratings:rebuild-totals', ['--post-id' => $changed->id])
        ->expectsOutputToContain("Wrote again the rating totals of 1 of 1 posts, which differed from their votes: {$changed->id}.")
        ->assertSuccessful();

    expect(PostRatingTotal::query()->where('post_id', $changed->id)->sole()->votes)->toBe(2)
        ->and(PostRatingTotal::query()->where('post_id', $unbacked->id)->sole()->votes)->toBe(4);
});

it('compares the totals with the votes every hour, in the background, without overlapping', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains($event->command ?? '', 'ratings:rebuild-totals'))
        ->values();

    expect($events)->toHaveCount(1)
        ->and($events[0]->expression)->toBe('10 * * * *')
        ->and($events[0]->command)->not->toContain('--check')
        ->and($events[0]->withoutOverlapping)->toBeTrue()
        ->and($events[0]->runInBackground)->toBeTrue();
});

it('refuses a post id that is not one, rather than checking another post or none', function (string $postId) {
    [$group, [$option]] = votableRatingQuestion();
    $post = Post::factory()->published()->create(['id' => 123]);
    RatingVote::factory()->for($post)->for($group, 'group')->for($option, 'option')->create();
    PostRatingTotal::query()->where('post_id', $post->id)->update(['votes' => 9]);

    $this->artisan('ratings:rebuild-totals', ['--post-id' => $postId])
        ->expectsOutputToContain('--post-id takes a post\'s id.')
        ->assertExitCode(1);

    // Nothing was written: post 123's total still differs.
    expect(storedRatingTotals()["123:{$group->id}:{$option->id}"])->toBe(9);
})->with(['digits then letters' => ['123abc'], 'not a number' => ['not-a-number'], 'zero' => ['0'], 'negative' => ['-123'], 'blank' => ['   '], 'empty' => ['']]);

it('fails for a post id no post has, rather than passing on nothing checked', function () {
    [$group, [$option]] = votableRatingQuestion();
    $post = Post::factory()->published()->create();
    RatingVote::factory()->for($post)->for($group, 'group')->for($option, 'option')->create();

    $this->artisan('ratings:rebuild-totals', ['--post-id' => (string) ($post->id + 1000)])
        ->expectsOutputToContain('nothing was checked')
        ->assertExitCode(1);

    // With no post asked for, the run checks them all and passes.
    $this->artisan('ratings:rebuild-totals')->assertExitCode(0);
});
