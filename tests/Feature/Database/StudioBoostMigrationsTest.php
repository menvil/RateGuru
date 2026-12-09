<?php

use App\Enums\StudioPlanKind;
use App\Models\Comment;
use App\Models\Post;
use App\Models\StudioDiscussionNode;
use App\Models\StudioPlan;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * A plan's kind and the post a boost comments on, and the comment already
 * under it a boost's reply answers: added on every engine — on SQLite in
 * place, keeping the closed sets the plan's table checks — every plan made
 * before them a publication, and taken off again on the way down.
 */

function studioBoostMigration(string $name): object
{
    return require database_path("migrations/{$name}.php");
}

it('makes every plan made before it a publication, its kind a closed set', function () {
    $plan = StudioPlan::factory()->create();

    expect($plan->fresh()->kind)->toBe(StudioPlanKind::Publication)
        ->and($plan->fresh()->target_post_id)->toBeNull()
        ->and(fn () => DB::transaction(fn () => DB::table('studio_plans')->where('id', $plan->id)->update(['kind' => 'campaign'])))->toThrow(QueryException::class);
});

it('lets a purged post go from the boost that commented on it, and a purged comment take the replies prepared to it', function () {
    $post = memberPublishedPost();
    $comment = postedComment($post, '2026-12-01 00:15:00');
    $boost = studioBoostOf($post, analysed: false);
    $reply = StudioDiscussionNode::factory()->answering($comment)->create(['studio_plan_id' => $boost->id, 'persona_user_id' => User::factory()->persona()->create()->id]);

    DB::transaction(fn () => DB::table('comments')->where('id', $comment->id)->delete());
    expect(StudioDiscussionNode::query()->find($reply->id))->toBeNull();

    DB::transaction(fn () => DB::table('posts')->where('id', $post->id)->delete());
    expect($boost->fresh())->not->toBeNull()
        ->and($boost->fresh()->target_post_id)->toBeNull()
        ->and(Post::withTrashed()->find($post->id))->toBeNull()
        ->and(Comment::withTrashed()->find($comment->id))->toBeNull();
});

it('takes the columns off on the way down and puts them back on the way up, the plans kept', function () {
    $plan = StudioPlan::factory()->create();
    $nodes = studioBoostMigration('2026_12_10_100100_add_reply_to_comment_to_studio_plan_discussion_nodes_table');
    $plans = studioBoostMigration('2026_12_10_100000_add_kind_and_target_post_to_studio_plans_table');

    $nodes->down();
    $plans->down();

    expect(Schema::hasColumns('studio_plans', ['kind', 'target_post_id']))->toBeFalse()
        ->and(Schema::hasColumn('studio_plan_discussion_nodes', 'reply_to_comment_id'))->toBeFalse()
        ->and(DB::table('studio_plans')->where('id', $plan->id)->exists())->toBeTrue();

    $plans->up();
    $nodes->up();

    expect(Schema::hasColumns('studio_plans', ['kind', 'target_post_id']))->toBeTrue()
        ->and(Schema::hasColumn('studio_plan_discussion_nodes', 'reply_to_comment_id'))->toBeTrue()
        ->and(DB::table('studio_plans')->where('id', $plan->id)->value('kind'))->toBe('publication');
});
