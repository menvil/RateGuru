<?php

use App\Models\Post;
use App\Models\PostRatingTotal;
use App\Models\RatingOption;
use App\Models\RatingVote;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * post_rating_totals: one row per option chosen on a post, keyed by post,
 * question and option, and filled by a data migration with the answers given
 * before the totals were kept.
 */

function fillPostRatingTotalsMigration(): object
{
    return require database_path('migrations/2026_12_19_100100_fill_post_rating_totals_table.php');
}

it('keys the totals by post, question and option, the post leading for a page\'s posts read at once', function () {
    $primary = collect(Schema::getIndexes('post_rating_totals'))->firstWhere('primary', true);

    expect(Schema::hasColumns('post_rating_totals', ['post_id', 'rating_group_id', 'rating_option_id', 'votes']))->toBeTrue()
        ->and($primary['columns'] ?? null)->toBe(['post_id', 'rating_group_id', 'rating_option_id']);
});

it('refuses a second row of one option on one post, and an option of another question', function () {
    [$group, [$option]] = votableRatingQuestion();
    [, [$otherOption]] = votableRatingQuestion();
    $post = Post::factory()->published()->create();
    PostRatingTotal::query()->insert(['post_id' => $post->id, 'rating_group_id' => $group->id, 'rating_option_id' => $option->id, 'votes' => 1]);

    // Each refusal in a savepoint of its own: on PostgreSQL a refused statement aborts the transaction around it.
    expect(fn () => DB::transaction(fn () => PostRatingTotal::query()->insert(['post_id' => $post->id, 'rating_group_id' => $group->id, 'rating_option_id' => $option->id, 'votes' => 2])))
        ->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => PostRatingTotal::query()->insert(['post_id' => $post->id, 'rating_group_id' => $group->id, 'rating_option_id' => $otherOption->id, 'votes' => 1])))
        ->toThrow(QueryException::class)
        ->and(storedRatingTotals())->toBe(["{$post->id}:{$group->id}:{$option->id}" => 1]);
});

it('lets the totals go with a post or an option deleted by code that knows nothing of them', function () {
    // A release from before the totals deletes a post's votes, then the post: after a rollback, and while a
    // deploy has migrated but not yet switched. Derived rows must not refuse it.
    [$group, [$option, $other]] = votableRatingQuestion();
    [$post, $kept] = Post::factory()->count(2)->published()->create();
    PostRatingTotal::query()->insert([
        ['post_id' => $post->id, 'rating_group_id' => $group->id, 'rating_option_id' => $option->id, 'votes' => 1],
        ['post_id' => $kept->id, 'rating_group_id' => $group->id, 'rating_option_id' => $option->id, 'votes' => 2],
        ['post_id' => $kept->id, 'rating_group_id' => $group->id, 'rating_option_id' => $other->id, 'votes' => 3],
    ]);

    Post::withTrashed()->whereKey($post->id)->forceDelete();
    RatingOption::query()->whereKey($other->id)->delete();

    expect(storedRatingTotals())->toBe(["{$kept->id}:{$group->id}:{$option->id}" => 2]);
});

it('fills the totals with the answers given before they were kept, deleted posts\' among them, and fills them again the same', function () {
    [$type, [$typeA, $typeB]] = votableRatingQuestion();
    [$mood, [$moodA]] = votableRatingQuestion();
    $posts = Post::factory()->count(3)->published()->create();
    RatingVote::factory()->count(3)->for($posts[0])->for($type, 'group')->for($typeA, 'option')->create();
    RatingVote::factory()->for($posts[0])->for($type, 'group')->for($typeB, 'option')->create();
    RatingVote::factory()->for($posts[0])->for($mood, 'group')->for($moodA, 'option')->create();
    RatingVote::factory()->count(2)->for($posts[2])->for($type, 'group')->for($typeB, 'option')->create();
    $posts[2]->delete();
    $counted = countedRatingVotes();
    PostRatingTotal::query()->delete();

    fillPostRatingTotalsMigration()->up();

    expect(storedRatingTotals())->toBe($counted)
        ->and($counted)->toBe(collect([
            "{$posts[0]->id}:{$type->id}:{$typeA->id}" => 3,
            "{$posts[0]->id}:{$type->id}:{$typeB->id}" => 1,
            "{$posts[0]->id}:{$mood->id}:{$moodA->id}" => 1,
            "{$posts[2]->id}:{$type->id}:{$typeB->id}" => 2,
        ])->sortKeys()->all());

    fillPostRatingTotalsMigration()->up();

    expect(storedRatingTotals())->toBe($counted);

    fillPostRatingTotalsMigration()->down();

    expect(PostRatingTotal::query()->exists())->toBeFalse();
});
