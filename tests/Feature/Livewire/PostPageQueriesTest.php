<?php

use App\Enums\PostStatus;
use App\Livewire\Posts\PostShow;
use App\Livewire\Posts\PostVoting;
use App\Models\EngagementProfile;
use App\Models\Post;
use App\Models\User;
use Livewire\Livewire;

/*
 * What a post's page costs the database: the post is read once — by the
 * route, whose copy the page draws from — and the components drawn inside it
 * are handed it rather than reading it again.
 */

it('reads the post once for its page — the route\'s read, not one more — its vote buttons included', function (string $who) {
    $post = Post::factory()->published()->withImage()->create(['upvotes_count' => 3, 'downvotes_count' => 1]);
    $viewer = $who === 'member' ? User::factory()->create() : null;

    // Any read of the post by its id: the route's, and the page's and its vote buttons' were one more each.
    $reads = array_filter(warmPageSql(route('posts.show', $post), $viewer), fn (string $query): bool => preg_match('/^select \* from [`"]posts[`"] where .*[`"]id[`"] = \?/', $query) === 1);

    expect($reads)->toHaveCount(1);
})->with(['guest', 'member']);

it('draws from the route\'s post what it drew from its own read', function () {
    allowEngagementOnSite();
    $author = User::factory()->withAvatar()->create();
    EngagementProfile::query()->create(['user_id' => $author->id, 'xp' => 800, 'level' => 4]);
    $post = Post::factory()->published()->withImage()->for($author)->create();

    $page = Livewire::test(PostShow::class, ['post' => Post::query()->withTrashed()->findOrFail($post->id)]);
    $drawn = $page->instance()->post;

    // Everything the page's own read loads is there, without being read again as the page is drawn.
    expect($drawn->relationLoaded('user'))->toBeTrue()
        ->and($drawn->relationLoaded('imageAsset'))->toBeTrue()
        ->and($drawn->imageAsset->relationLoaded('variants'))->toBeTrue()
        ->and($drawn->user->relationLoaded('avatarAsset'))->toBeTrue()
        ->and($drawn->user->avatarAsset->relationLoaded('variants'))->toBeTrue()
        ->and($drawn->user->relationLoaded('engagementProfile'))->toBeTrue()
        ->and($drawn->relationLoaded('tags'))->toBeTrue();
});

it('reads the post as it is now on a later request of the page, and finds none that is no longer public', function () {
    $post = Post::factory()->published()->create(['title' => 'Before']);
    $page = Livewire::test(PostShow::class, ['post' => $post])->assertSee('Before');

    $post->forceFill(['title' => 'After'])->save();

    // A Livewire request of the page keeps nothing of the route's post: it reads the post again.
    $page->set('deleteError', null)->assertSee('After');

    // Hidden since the route read it, it is not drawn from that read.
    $hidden = Post::factory()->published()->create();
    $routeRead = Post::query()->withTrashed()->findOrFail($hidden->id);
    $hidden->forceFill(['status' => PostStatus::Hidden])->save();
    $routeRead->status = PostStatus::Hidden;

    Livewire::test(PostShow::class, ['post' => $routeRead])->assertNotFound();
});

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
