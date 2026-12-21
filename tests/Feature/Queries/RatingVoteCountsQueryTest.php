<?php

use App\Models\Post;
use App\Models\PostRatingTotal;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Models\RatingVote;
use App\Queries\Rating\RatingVoteCountsQuery;
use Illuminate\Support\Facades\DB;

it('groups rating vote counts for all requested posts and groups in one query', function () {
    $posts = Post::factory()->count(2)->published()->create();
    $group = RatingGroup::factory()->create();
    $firstOption = RatingOption::factory()->for($group, 'group')->create();
    $secondOption = RatingOption::factory()->for($group, 'group')->create();

    RatingVote::factory()->count(2)->for($posts[0])->for($group, 'group')->for($firstOption, 'option')->create();
    RatingVote::factory()->for($posts[1])->for($group, 'group')->for($secondOption, 'option')->create();

    DB::flushQueryLog();
    DB::enableQueryLog();

    $counts = app(RatingVoteCountsQuery::class)->forPostsAndGroups(
        $posts->modelKeys(),
        [$group->id],
    );

    expect(DB::getQueryLog())->toHaveCount(1)
        ->and((int) $counts[$posts[0]->id][$group->id][0]->aggregate)->toBe(2)
        ->and((int) $counts[$posts[1]->id][$group->id][0]->aggregate)->toBe(1);
});

it('does not query the database for an empty boundary', function () {
    DB::flushQueryLog();
    DB::enableQueryLog();

    $counts = app(RatingVoteCountsQuery::class)->forPostsAndGroups([], []);

    expect($counts)->toBeEmpty()
        ->and(DB::getQueryLog())->toBeEmpty();
});

it('reads the stored totals, never the votes', function () {
    [$group, [$option]] = votableRatingQuestion();
    $post = Post::factory()->published()->create();
    RatingVote::factory()->count(2)->for($post)->for($group, 'group')->for($option, 'option')->create();
    // A total the votes no longer back: what is stored is what is read.
    PostRatingTotal::query()->where('post_id', $post->id)->update(['votes' => 7]);

    DB::flushQueryLog();
    DB::enableQueryLog();

    $counts = app(RatingVoteCountsQuery::class)->forPostsAndGroups([$post->id], [$group->id]);

    $queries = collect(DB::getQueryLog())->pluck('query')->all();

    expect($queries)->toHaveCount(1)
        ->and($queries[0])->toMatch('/\bfrom\W+post_rating_totals\b/i')
        ->and((int) $counts[$post->id][$group->id][0]->aggregate)->toBe(7)
        ->and((int) $counts[$post->id][$group->id][0]->rating_option_id)->toBe($option->id);
});

it('counts the votes themselves by post, question and option, every question unless some are named', function () {
    [$type, [$typeA, $typeB]] = votableRatingQuestion();
    [$mood, [$moodA]] = votableRatingQuestion();
    [$first, $second, $other] = Post::factory()->count(3)->published()->create();
    RatingVote::factory()->count(3)->for($first)->for($type, 'group')->for($typeA, 'option')->create();
    RatingVote::factory()->for($first)->for($type, 'group')->for($typeB, 'option')->create();
    RatingVote::factory()->for($first)->for($mood, 'group')->for($moodA, 'option')->create();
    RatingVote::factory()->for($second)->for($type, 'group')->for($typeB, 'option')->create();
    RatingVote::factory()->for($other)->for($type, 'group')->for($typeA, 'option')->create();
    $query = app(RatingVoteCountsQuery::class);
    $rows = fn ($builder): array => $builder->get()
        ->map(fn (RatingVote $row): array => [(int) $row->post_id, (int) $row->rating_group_id, (int) $row->rating_option_id, (int) $row->votes])
        ->sort()
        ->values()
        ->all();

    expect($rows($query->counted([$first->id, $second->id])))->toBe(collect([
        [$first->id, $type->id, $typeA->id, 3],
        [$first->id, $type->id, $typeB->id, 1],
        [$first->id, $mood->id, $moodA->id, 1],
        [$second->id, $type->id, $typeB->id, 1],
    ])->sort()->values()->all())
        ->and($rows($query->counted([$first->id], [$mood->id])))->toBe([[$first->id, $mood->id, $moodA->id, 1]]);
});

it('finds the posts whose stored totals are not their votes counted', function () {
    [$group, [$first, $second]] = votableRatingQuestion();
    [$matching, $changed, $missing, $unbacked, $empty] = Post::factory()->count(5)->published()->create();

    foreach ([$matching, $changed, $missing] as $post) {
        RatingVote::factory()->count(2)->for($post)->for($group, 'group')->for($first, 'option')->create();
    }

    // An option counted otherwise, an option chosen with no row, and a row with no votes behind it.
    PostRatingTotal::query()->where('post_id', $changed->id)->update(['votes' => 5]);
    PostRatingTotal::query()->where('post_id', $missing->id)->delete();
    PostRatingTotal::query()->insert(['post_id' => $unbacked->id, 'rating_group_id' => $group->id, 'rating_option_id' => $second->id, 'votes' => 1]);

    $posts = [$matching->id, $changed->id, $missing->id, $unbacked->id, $empty->id];

    expect(app(RatingVoteCountsQuery::class)->differingPosts($posts))->toBe([$changed->id, $missing->id, $unbacked->id])
        ->and(app(RatingVoteCountsQuery::class)->differingPosts([]))->toBe([]);
});

it('sums a set of options\' answers from the totals over every post, an archived option\'s with them', function () {
    $group = RatingGroup::factory()->create();
    $kept = RatingOption::factory()->for($group, 'group')->create();
    $archived = RatingOption::factory()->for($group, 'group')->create(['is_active' => false, 'archived_at' => now()]);
    $other = RatingOption::factory()->for($group, 'group')->create();
    $totals = [$kept->id => 3, $archived->id => 2, $other->id => 7];

    expect(RatingVoteCountsQuery::votesOf($totals, [$kept, $archived]))->toBe(5)
        ->and(RatingVoteCountsQuery::votesOf($totals, []))->toBe(0)
        ->and(RatingVoteCountsQuery::votesOf([], [$kept]))->toBe(0);
});
