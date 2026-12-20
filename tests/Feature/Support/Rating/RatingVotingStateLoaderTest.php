<?php

use App\Models\Post;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Models\RatingVote;
use App\Models\User;
use App\Support\Rating\RatingVotingStateLoader;
use Illuminate\Support\Facades\DB;

it('preloads rating distributions and selected options for multiple posts', function () {
    $user = User::factory()->create();
    $posts = Post::factory()->count(2)->published()->create();
    $group = RatingGroup::factory()->create(['key' => 'type']);
    $first = RatingOption::factory()->for($group, 'group')->create();
    $second = RatingOption::factory()->for($group, 'group')->create();

    RatingVote::factory()->for($user)->for($posts[0])->for($group, 'group')->for($first, 'option')->create();
    RatingVote::factory()->for($posts[1])->for($group, 'group')->for($second, 'option')->create();

    $states = app(RatingVotingStateLoader::class)->forPosts($posts, $user);

    expect($states[$posts[0]->id]['type']['selected_option_id'])->toBe($first->id)
        ->and($states[$posts[0]->id]['type']['distribution'][$first->id]['count'])->toBe(1)
        ->and($states[$posts[1]->id]['type']['selected_option_id'])->toBeNull()
        ->and($states[$posts[1]->id]['type']['distribution'][$second->id]['count'])->toBe(1);
});

it('preloads feed rating state with a fixed number of queries', function () {
    $posts = Post::factory()->count(5)->published()->create();
    $user = User::factory()->create();
    $group = RatingGroup::factory()->create(['key' => 'type']);
    RatingOption::factory()->count(2)->for($group, 'group')->create();

    DB::flushQueryLog();
    DB::enableQueryLog();

    app(RatingVotingStateLoader::class)->forPosts($posts, $user);

    // The questions, their options and their regional scales (none here, so no scale's options), the posts'
    // totals and the member's own answers: as many for five posts as for one.
    expect(DB::getQueryLog())->toHaveCount(5);
});
