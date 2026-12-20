<?php

use App\Actions\Posts\DeletePostAction;
use App\Actions\Rating\VoteRatingOptionAction;
use App\Actions\Users\PurgeUnconfirmedAccountAction;
use App\Enums\PostPurgeOutcome;
use App\Models\Post;
use App\Models\PostRatingTotal;
use App\Models\RatingVote;
use App\Models\User;
use App\Queries\Users\UnconfirmedAccountsQuery;
use App\Services\Posts\PostRetentionPurgeService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/*
 * The totals the cards read in place of counting the votes
 * (docs/rating/configurable-voting.md, "Stored totals") are written again
 * from the votes by every write of an answer, in its transaction: after each
 * one they are the votes counted, never a figure added to.
 */

it('counts a first answer, a changed answer and the same answer again as the votes count them', function () {
    [$group, [$first, $second]] = votableRatingQuestion();
    $post = Post::factory()->published()->create();
    RatingVote::factory()->count(2)->for($post)->for($group, 'group')->for($first, 'option')->create();
    $member = User::factory()->create();
    $vote = app(VoteRatingOptionAction::class);

    $vote->handle($member, $post, $first);

    expect(storedRatingTotals())->toBe(countedRatingVotes())
        ->and(storedRatingTotals())->toBe(["{$post->id}:{$group->id}:{$first->id}" => 3]);

    $vote->handle($member, $post, $second);

    expect(storedRatingTotals())->toBe(countedRatingVotes())
        // In the order storedRatingTotals() keeps: by key, as strings — option 10 before option 9.
        ->and(storedRatingTotals())->toBe(collect(["{$post->id}:{$group->id}:{$first->id}" => 2, "{$post->id}:{$group->id}:{$second->id}" => 1])->sortKeys()->all());

    $vote->handle($member, $post, $second);

    expect(storedRatingTotals())->toBe(countedRatingVotes());
});

it('writes again only the question answered, on the post answered', function () {
    [$group, [$option]] = votableRatingQuestion();
    [$otherGroup, [$otherOption]] = votableRatingQuestion();
    $post = Post::factory()->published()->create();
    $otherPost = Post::factory()->published()->create();
    RatingVote::factory()->for($post)->for($otherGroup, 'group')->for($otherOption, 'option')->create();
    RatingVote::factory()->for($otherPost)->for($group, 'group')->for($option, 'option')->create();
    $written = [];
    DB::listen(function (QueryExecuted $query) use (&$written): void {
        if (preg_match('/^(delete from|insert into)\W+post_rating_totals\b/i', $query->sql) === 1) {
            $written[] = $query->bindings;
        }
    });

    app(VoteRatingOptionAction::class)->handle(User::factory()->create(), $post, $option);

    expect($written)->toBe([[$post->id, $group->id], [$post->id, $group->id]])
        ->and(storedRatingTotals())->toBe(countedRatingVotes());
});

it('counts an answer that waited for the account once it is given, and leaves the totals of one already answered', function () {
    [$group, [$first, $second]] = votableRatingQuestion();
    $post = Post::factory()->published()->create();
    $member = User::factory()->create();
    $vote = app(VoteRatingOptionAction::class);

    expect($vote->answerUnlessAnswered($member, $post, $first))->toBeTrue()
        ->and(storedRatingTotals())->toBe(["{$post->id}:{$group->id}:{$first->id}" => 1]);

    expect($vote->answerUnlessAnswered($member, $post, $second))->toBeFalse()
        ->and(storedRatingTotals())->toBe(["{$post->id}:{$group->id}:{$first->id}" => 1])
        ->and(storedRatingTotals())->toBe(countedRatingVotes());
});

it('counts the answers again without those of an unconfirmed account removed, on every post it answered and on no other', function () {
    [$type, [$typeA, $typeB]] = votableRatingQuestion();
    [$mood, [$moodA]] = votableRatingQuestion();
    $bot = User::factory()->unverified()->create(['created_at' => now()->subDays(8)]);
    $member = User::factory()->create();
    $answered = Post::factory()->count(3)->published()->create();
    $untouched = Post::factory()->published()->create();

    foreach ($answered as $post) {
        RatingVote::factory()->for($post)->for($type, 'group')->for($typeA, 'option')->create(['user_id' => $bot->id]);
        RatingVote::factory()->for($post)->for($mood, 'group')->for($moodA, 'option')->create(['user_id' => $bot->id]);
        RatingVote::factory()->for($post)->for($type, 'group')->for($typeB, 'option')->create(['user_id' => $member->id]);
    }

    RatingVote::factory()->for($untouched)->for($type, 'group')->for($typeA, 'option')->create(['user_id' => $member->id]);
    // A post it answered and nothing more keeps its counts: only its answers' totals are counted again.
    $before = Post::query()->whereKey($answered->modelKeys())->orderBy('id')->get(['id', 'comments_count', 'language_stale_at', 'hot_score'])->toArray();

    app(PurgeUnconfirmedAccountAction::class)->handle((int) $bot->id, UnconfirmedAccountsQuery::cutoff());

    $expected = [];

    foreach ($answered as $post) {
        $expected["{$post->id}:{$type->id}:{$typeB->id}"] = 1;
    }

    $expected["{$untouched->id}:{$type->id}:{$typeA->id}"] = 1;
    ksort($expected);

    expect(storedRatingTotals())->toBe(countedRatingVotes())
        ->and(storedRatingTotals())->toBe($expected)
        ->and(Post::query()->whereKey($answered->modelKeys())->orderBy('id')->get(['id', 'comments_count', 'language_stale_at', 'hot_score'])->toArray())->toBe($before);
});

it('locks the posts an unconfirmed account only answered with every other post it touched, in one pass in ascending id', function () {
    [$group, [$option]] = votableRatingQuestion();
    $bot = User::factory()->unverified()->create(['created_at' => now()->subDays(8)]);
    $post = Post::factory()->published()->create();
    RatingVote::factory()->for($post)->for($group, 'group')->for($option, 'option')->create(['user_id' => $bot->id]);
    $locks = [];
    DB::listen(function (QueryExecuted $query) use (&$locks): void {
        $sql = str_replace(['"', '`'], '', strtolower($query->sql));

        if (str_starts_with($sql, 'select * from posts where') && str_contains($sql, 'order by id asc')) {
            $locks[] = $sql;
        }
    });

    app(PurgeUnconfirmedAccountAction::class)->handle((int) $bot->id, UnconfirmedAccountsQuery::cutoff());

    $lock = DB::connection()->getDriverName() === 'sqlite' ? '' : ' for update';

    expect($locks)->toHaveCount(1)
        ->and($locks[0])->toContain('or id in (select post_id from rating_votes where user_id = ?)')
        ->and($locks[0])->toEndWith("order by id asc{$lock}")
        ->and(storedRatingTotals())->toBe([]);
});

it('removes a post\'s totals with its graph, and no other post\'s', function () {
    config(['posts.author_delete_retention_days' => 30]);
    [$group, [$option]] = votableRatingQuestion();
    $owner = User::factory()->create();
    $post = Post::factory()->published()->for($owner)->create();
    $kept = Post::factory()->published()->create();
    RatingVote::factory()->count(2)->for($post)->for($group, 'group')->for($option, 'option')->create();
    RatingVote::factory()->for($kept)->for($group, 'group')->for($option, 'option')->create();
    app(DeletePostAction::class)->handle($owner, $post);
    Post::withTrashed()->whereKey($post->id)->update(['deleted_at' => now()->subDays(40)]);

    expect(PostRatingTotal::query()->where('post_id', $post->id)->sole()->votes)->toBe(2)
        ->and(app(PostRetentionPurgeService::class)->purge($post->id))->toBe(PostPurgeOutcome::Purged)
        ->and(storedRatingTotals())->toBe(["{$kept->id}:{$group->id}:{$option->id}" => 1])
        ->and(storedRatingTotals())->toBe(countedRatingVotes());
});
