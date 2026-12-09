<?php

use App\Enums\CommentStatus;
use App\Enums\StudioPlanStatus;
use App\Models\Comment;
use App\Models\Post;
use App\Models\StudioDiscussionNode;
use App\Models\StudioPlan;
use App\Queries\Studio\StudioSiteMemoryQuery;
use App\Support\StudioAi\StudioSiteMemory;
use Illuminate\Support\Carbon;

/**
 * What the site already says: the titles and comments of its latest posts —
 * published ones and the Studio plans not run yet, the newest hundred of
 * them together — newest first, the plan being written for left out.
 */
afterEach(function () {
    Carbon::setTestNow();
});

it('remembers the titles and comments of the latest published posts and Studio plans not run yet, newest first', function () {
    Carbon::setTestNow('2026-12-01 10:00:00');
    $old = Post::factory()->published()->create(['title' => 'An older post']);
    Comment::factory()->create(['post_id' => $old->id, 'body' => 'An older comment']);

    Carbon::setTestNow('2026-12-02 10:00:00');
    $draft = StudioPlan::factory()->create(['title' => 'A draft of a post']);
    StudioDiscussionNode::factory()->create(['studio_plan_id' => $draft->id, 'body' => 'A comment of a draft']);
    StudioPlan::factory()->create(['title' => 'A finished plan', 'status' => StudioPlanStatus::Completed]);
    Post::factory()->create(['title' => 'A post not published']);

    Carbon::setTestNow('2026-12-03 10:00:00');
    $new = Post::factory()->published()->create(['title' => 'The newest post']);
    Comment::factory()->create(['post_id' => $new->id, 'body' => 'The newest comment']);

    $memory = app(StudioSiteMemoryQuery::class)->recall();

    expect($memory)->toBeInstanceOf(StudioSiteMemory::class)
        ->and($memory->titles)->toBe(['The newest post', 'A draft of a post', 'An older post'])
        ->and($memory->comments)->toBe(['The newest comment', 'A comment of a draft', 'An older comment']);
});

it('leaves the plan being written for out of what it is held against', function () {
    $plan = StudioPlan::factory()->create(['title' => 'This very plan']);
    StudioDiscussionNode::factory()->create(['studio_plan_id' => $plan->id, 'body' => 'Its own comment']);

    $memory = app(StudioSiteMemoryQuery::class)->recall($plan->id);

    expect($memory->titles)->toBe([])
        ->and($memory->comments)->toBe([]);
});

it('remembers the hundred latest posts only', function () {
    Carbon::setTestNow('2026-12-01 10:00:00');
    Post::factory()->published()->create(['title' => 'Forgotten by now']);

    Carbon::setTestNow('2026-12-02 10:00:00');
    Post::factory()->published()->count(StudioSiteMemoryQuery::POSTS)->sequence(fn ($sequence) => ['title' => 'Post '.$sequence->index])->create();

    expect(app(StudioSiteMemoryQuery::class)->recall()->titles)->toHaveCount(StudioSiteMemoryQuery::POSTS)->not->toContain('Forgotten by now');
});

it('tells the model the newest titles and comments of more than one word, each once, and holds every one of them against a text', function () {
    $memory = new StudioSiteMemory(
        ['The usual suspects again', 'The usual suspects again', 'Wow'],
        ['Gorgeous', 'Okay I am blushing now', 'Okay I am blushing now'],
    );

    expect($memory->titlesTold())->toBe(['The usual suspects again', 'Wow'])
        ->and($memory->commentsTold())->toBe(['Okay I am blushing now'])
        ->and($memory->repeatsTitle('the usual suspects here'))->toBeTrue()
        ->and($memory->repeatsComment('okay i am done'))->toBeTrue()
        ->and($memory->repeatsComment('Gorgeous'))->toBeFalse();
});

it('remembers no comment hidden by moderation or deleted, and the comments of a plan still running', function () {
    $post = Post::factory()->published()->create(['title' => 'A post']);
    Comment::factory()->create(['post_id' => $post->id, 'body' => 'A comment people see']);
    Comment::factory()->create(['post_id' => $post->id, 'body' => 'A comment moderation hid', 'status' => CommentStatus::Hidden]);
    Comment::factory()->create(['post_id' => $post->id, 'body' => 'A comment its author deleted'])->delete();
    $running = StudioPlan::factory()->create(['title' => 'A plan running', 'status' => StudioPlanStatus::Running]);
    StudioDiscussionNode::factory()->create(['studio_plan_id' => $running->id, 'body' => 'A comment still to be posted']);

    $memory = app(StudioSiteMemoryQuery::class)->recall();

    expect($memory->comments)->toEqualCanonicalizing(['A comment people see', 'A comment still to be posted'])
        ->and($memory->titles)->toContain('A plan running');
});
