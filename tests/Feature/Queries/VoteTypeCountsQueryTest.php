<?php

use App\Enums\VoteType;
use App\Models\Comment;
use App\Models\CommentVote;
use App\Models\Post;
use App\Models\PostVote;
use App\Queries\Votes\VoteTypeCountsQuery;
use Illuminate\Support\Facades\DB;

it('counts a post\'s up and down votes in one query, and nothing of another post', function () {
    [$post, $other] = Post::factory()->count(2)->published()->create();
    PostVote::factory()->count(3)->for($post)->create(['type' => VoteType::Up]);
    PostVote::factory()->for($post)->create(['type' => VoteType::Down]);
    PostVote::factory()->count(2)->for($other)->create(['type' => VoteType::Down]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $counts = app(VoteTypeCountsQuery::class)->forPost($post->id);
    DB::disableQueryLog();

    expect($counts)->toBe(['upvotes' => 3, 'downvotes' => 1])
        ->and(DB::getQueryLog())->toHaveCount(1);
});

it('counts a comment\'s up and down votes, a side without votes as nought', function () {
    $comment = Comment::factory()->create();
    CommentVote::factory()->count(2)->for($comment)->create(['type' => VoteType::Down]);

    expect(app(VoteTypeCountsQuery::class)->forComment($comment->id))->toBe(['upvotes' => 0, 'downvotes' => 2])
        ->and(app(VoteTypeCountsQuery::class)->forComment(Comment::factory()->create()->id))->toBe(['upvotes' => 0, 'downvotes' => 0]);
});
