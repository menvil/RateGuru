<?php

use App\Livewire\Posts\PostVoting;
use App\Models\Post;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * What a post's page costs the database: the post is read once, and the
 * components drawn inside it are handed it rather than reading it again.
 */

/** @return list<string> the SQL the post's page ran, warm */
function postPageSql(Post $post, ?User $viewer): array
{
    if ($viewer !== null) {
        test()->actingAs($viewer);
    }

    // Measured warm, as most pages are drawn: the menus' and the settings' caches filled by a page before.
    test()->get(route('posts.show', $post))->assertOk();

    DB::flushQueryLog();
    DB::enableQueryLog();
    test()->get(route('posts.show', $post))->assertOk();
    DB::disableQueryLog();

    return array_map(fn (array $query): string => $query['query'], DB::getQueryLog());
}

it('reads the post once for its page, its vote buttons included', function (string $who) {
    $post = Post::factory()->published()->create(['upvotes_count' => 3, 'downvotes_count' => 1]);
    $viewer = $who === 'member' ? User::factory()->create() : null;

    // The published post by its id, as the page and its vote buttons each read it: once now. (The route's own
    // lookup of the address, and the comments' check of their post, are other queries.)
    $reads = array_filter(postPageSql($post, $viewer), fn (string $query): bool => preg_match('/^select \* from [`"]posts[`"] where [`"]status[`"] = \? and [`"]posts[`"]\.[`"]id[`"] = \?/', $query) === 1);

    expect($reads)->toHaveCount(1);
})->with(['guest', 'member']);

it('asks for the post again once a vote has changed it, and for a post that is not public', function () {
    $post = Post::factory()->published()->create(['upvotes_count' => 2]);

    $voting = Livewire::test(PostVoting::class, ['postId' => $post->id, 'post' => $post, 'variant' => 'pill'])
        ->assertViewHas('upvotes', 2);

    // Changed since: the page's copy is not used again.
    $post->forceFill(['upvotes_count' => 5])->save();

    $voting->dispatch('post-voted.'.$post->id, postId: $post->id)
        ->assertViewHas('upvotes', 5);

    // A post handed over that is not public is not taken for one.
    $draft = Post::factory()->draft()->create(['upvotes_count' => 9]);

    Livewire::test(PostVoting::class, ['postId' => $draft->id, 'post' => $draft, 'variant' => 'pill'])
        ->assertViewHas('available', false);

    // Nor is another post's: the buttons draw their own post's counts.
    $own = Post::factory()->published()->create(['upvotes_count' => 4]);
    $other = Post::factory()->published()->create(['upvotes_count' => 40]);

    Livewire::test(PostVoting::class, ['postId' => $own->id, 'post' => $other, 'variant' => 'pill'])
        ->assertViewHas('upvotes', 4);
});
