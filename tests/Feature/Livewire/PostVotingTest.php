<?php

use App\Enums\PostStatus;
use App\Enums\VoteType;
use App\Livewire\Posts\PostVoting;
use App\Models\Post;
use App\Models\PostVote;
use App\Models\User;
use Livewire\Livewire;

it('refreshes vote counters after upvote', function () {
    $user = User::factory()->create();
    $post = Post::factory()->published()->create([
        'upvotes_count' => 0,
        'downvotes_count' => 0,
    ]);

    Livewire::actingAs($user)
        ->test(PostVoting::class, ['postId' => $post->id])
        ->assertSee('Up 0')
        ->call('vote', VoteType::Up->value)
        ->assertSee('Up 1');
});

it('keeps upvote active when clicked again in the UI', function () {
    $user = User::factory()->create();
    $post = Post::factory()->published()->create([
        'upvotes_count' => 0,
        'downvotes_count' => 0,
    ]);

    Livewire::actingAs($user)
        ->test(PostVoting::class, ['postId' => $post->id])
        ->call('vote', VoteType::Up->value)
        ->assertSee('Up 1')
        ->call('vote', VoteType::Up->value)
        ->assertSee('Up 1');

    expect($post->fresh())
        ->upvotes_count->toBe(1)
        ->downvotes_count->toBe(0);
});

it('ignores an invalid vote type without throwing', function () {
    $user = User::factory()->create();
    $post = Post::factory()->published()->create([
        'upvotes_count' => 0,
        'downvotes_count' => 0,
    ]);

    Livewire::actingAs($user)
        ->test(PostVoting::class, ['postId' => $post->id])
        ->call('vote', 'sideways')
        ->assertOk();

    $this->assertDatabaseCount('post_votes', 0);
    expect($post->fresh()->upvotes_count)->toBe(0);
});

it('clears the current vote before applying the opposite vote in the UI', function () {
    $user = User::factory()->create();
    $post = Post::factory()->published()->create([
        'upvotes_count' => 0,
        'downvotes_count' => 0,
    ]);

    Livewire::actingAs($user)
        ->test(PostVoting::class, ['postId' => $post->id])
        ->call('vote', VoteType::Up->value)
        ->assertSee('Up 1')
        ->assertSee('Down 0')
        ->call('vote', VoteType::Down->value)
        ->assertSee('Up 0')
        ->assertSee('Down 0')
        ->call('vote', VoteType::Down->value)
        ->assertSee('Up 0')
        ->assertSee('Down 1');
});

it('renders the compact rail score correctly when replacing votes', function () {
    $user = User::factory()->create();
    $post = Post::factory()->published()->create([
        'upvotes_count' => 3,
        'downvotes_count' => 2,
    ]);

    PostVote::factory()->count(3)->for($post)->create(['type' => VoteType::Up]);
    PostVote::factory()->count(2)->for($post)->create(['type' => VoteType::Down]);

    Livewire::actingAs($user)
        ->test(PostVoting::class, ['postId' => $post->id, 'variant' => 'rail'])
        ->assertSee('data-testid="post-voting-rail"', false)
        ->assertSee('aria-label="Score 1"', false)
        ->call('vote', VoteType::Up->value)
        ->assertSee('aria-label="Score 2"', false)
        ->call('vote', VoteType::Down->value)
        ->assertSee('aria-label="Score 1"', false)
        ->call('vote', VoteType::Down->value)
        ->assertSee('aria-label="Score 0"', false)
        ->call('vote', VoteType::Up->value)
        ->assertSee('aria-label="Score 1"', false)
        ->call('vote', VoteType::Up->value)
        ->assertSee('aria-label="Score 2"', false);

    expect($post->fresh())
        ->upvotes_count->toBe(4)
        ->downvotes_count->toBe(2);
});

it('keeps rail and pill variants on the same aggregate score after voting', function () {
    $user = User::factory()->create();
    $post = Post::factory()->published()->create([
        'upvotes_count' => 3,
        'downvotes_count' => 2,
    ]);

    PostVote::factory()->count(2)->for($post)->create(['type' => VoteType::Up]);
    PostVote::factory()->count(2)->for($post)->create(['type' => VoteType::Down]);
    PostVote::factory()->create([
        'user_id' => $user->id,
        'post_id' => $post->id,
        'type' => VoteType::Up,
    ]);

    Livewire::actingAs($user)
        ->test(PostVoting::class, ['postId' => $post->id, 'variant' => 'rail'])
        ->assertSee('aria-label="Score 1"', false)
        ->call('vote', VoteType::Down->value)
        ->assertSee('aria-label="Score 0"', false)
        ->call('vote', VoteType::Down->value)
        ->assertSee('aria-label="Score -1"', false);

    Livewire::actingAs($user)
        ->test(PostVoting::class, ['postId' => $post->id, 'variant' => 'pill'])
        ->assertSee('aria-label="Score -1"', false);

    expect($post->fresh())
        ->upvotes_count->toBe(2)
        ->downvotes_count->toBe(3);
});

it('stops rail vote clicks from bubbling to the feed card', function () {
    $post = Post::factory()->published()->create();

    Livewire::test(PostVoting::class, ['postId' => $post->id, 'variant' => 'rail'])
        ->assertSee('x-on:click.stop', false)
        ->assertSee('x-on:keydown.enter.stop', false)
        ->assertSee('x-on:keydown.space.stop', false)
        ->assertDontSee('x-on:keydown.stop', false)
        ->assertSee('wire:click.stop="vote(\'up\')"', false)
        ->assertSee('wire:click.stop="vote(\'down\')"', false);
});

it('refreshes matching post voting instances after another rail votes', function () {
    $post = Post::factory()->published()->create(['upvotes_count' => 1, 'downvotes_count' => 0]);

    $component = Livewire::test(PostVoting::class, [
        'postId' => $post->id,
        'variant' => 'rail',
        'hasPreloadedState' => true,
        'preloadedUpvotes' => 1,
        'preloadedDownvotes' => 0,
    ])->assertSeeHtml('data-testid="post-upvote-count-'.$post->id.'"');

    // Another rail's vote counts the post anew.
    $post->forceFill(['upvotes_count' => 7])->save();

    $component->dispatch('post-voted.'.$post->id, postId: $post->id)
        ->assertSet('hasPreloadedState', false);

    expect($component->html())->toMatch('/data-testid="post-upvote-count-'.$post->id.'"[^>]*>\s*7\s*</');
});

it('renders distinct test ids for rail and pill variants', function () {
    $post = Post::factory()->published()->create();

    Livewire::test(PostVoting::class, ['postId' => $post->id, 'variant' => 'rail'])
        ->assertSee('data-testid="post-voting-rail"', false);

    Livewire::test(PostVoting::class, ['postId' => $post->id, 'variant' => 'pill'])
        ->assertSee('data-testid="post-voting-pill"', false)
        ->assertDontSee('data-testid="post-voting-rail"', false);
});

it('has vote loading state markup', function () {
    $post = Post::factory()->published()->create();

    Livewire::test(PostVoting::class, ['postId' => $post->id])
        ->assertSee('wire:loading', false)
        ->assertSee('wire:loading.attr="disabled"', false);
});

it('renders post voting buttons with accessible visual states', function () {
    $user = User::factory()->create();
    $post = Post::factory()->published()->create();

    PostVote::factory()->create([
        'user_id' => $user->id,
        'post_id' => $post->id,
        'type' => VoteType::Up,
    ]);

    Livewire::actingAs($user)
        ->test(PostVoting::class, ['postId' => $post->id])
        ->assertSee('aria-pressed="true"', false)
        ->assertSee('data-state="active"', false)
        ->assertSee('border-rg-goodBorder', false)
        ->assertSee('focus-visible:ring-rg-accent', false);
});

it('can render post voting component', function () {
    $post = Post::factory()->published()->create();

    Livewire::test(PostVoting::class, ['postId' => $post->id])
        ->assertStatus(200)
        ->assertSee('Up')
        ->assertSee('Down');
});

it('asks a guest to sign in, in the authentication modal too, only after a vote attempt', function () {
    $post = Post::factory()->published()->create();

    Livewire::test(PostVoting::class, ['postId' => $post->id])
        ->assertDontSee('Sign in to vote.')
        ->assertNotDispatched('open-auth-modal')
        ->assertSee('wire:click.stop="vote(\'up\')"', false)
        ->assertSee('wire:click.stop="vote(\'down\')"', false)
        ->call('vote', VoteType::Up->value)
        ->assertSet('error', 'Sign in to vote.')
        ->assertSee('Sign in to vote.')
        ->assertDispatched('post-vote-error', postId: $post->id, message: 'Sign in to vote.')
        ->assertDispatched('open-auth-modal', mode: 'login', trigger: 'vote');

    $this->assertDatabaseCount('post_votes', 0);
});

it('calls vote action when up button is clicked', function () {
    $user = User::factory()->create();
    $post = Post::factory()->published()->create();

    Livewire::actingAs($user)
        ->test(PostVoting::class, ['postId' => $post->id])
        ->call('vote', VoteType::Up->value)
        // Named by its post, which is how the post's card knows the vote is its own and clears its error.
        ->assertDispatched('post-voted', postId: $post->id);

    $this->assertDatabaseHas('post_votes', [
        'user_id' => $user->id,
        'post_id' => $post->id,
        'type' => VoteType::Up->value,
    ]);
});

it('shows vote rate limit error without mutating counters', function () {
    config()->set('rate_limits.vote.max_attempts', 1);
    config()->set('rate_limits.vote.decay_seconds', 60);

    $user = User::factory()->create();
    $first = Post::factory()->published()->create(['upvotes_count' => 0]);
    $second = Post::factory()->published()->create(['upvotes_count' => 0]);

    Livewire::actingAs($user)
        ->test(PostVoting::class, ['postId' => $first->id])
        ->call('vote', VoteType::Up->value)
        ->assertDispatched('post-voted');

    Livewire::actingAs($user)
        ->test(PostVoting::class, ['postId' => $second->id])
        ->call('vote', VoteType::Up->value)
        ->assertSet('error', 'You are voting too quickly. Please try again later.')
        ->assertNotDispatched('post-voted')
        // Signed in already: the refusal is the member's, not a reason to sign in.
        ->assertNotDispatched('open-auth-modal');

    expect($first->fresh()->upvotes_count)->toBe(1);
    expect($second->fresh()->upvotes_count)->toBe(0);
});

it('shows an error instead of throwing when the post is no longer available', function () {
    $user = User::factory()->create();
    $post = Post::factory()->published()->create();

    $component = Livewire::actingAs($user)
        ->test(PostVoting::class, ['postId' => $post->id]);

    $post->update(['status' => PostStatus::Hidden]);

    $component->call('vote', VoteType::Up->value)
        ->assertOk()
        ->assertSet('error', 'This post is no longer available.')
        ->assertNotDispatched('post-voted');

    $this->assertDatabaseCount('post_votes', 0);
});

it('prevents voting on an own post before the user attempts to vote', function () {
    $owner = User::factory()->create();
    $post = Post::factory()->published()->for($owner)->create();

    $html = Livewire::actingAs($owner)
        ->test(PostVoting::class, ['postId' => $post->id])
        ->assertDontSee('You cannot vote on your own post.')
        ->html();

    expect($html)
        ->toMatch('/<button(?=[^>]*data-testid="post-upvote-button-'.$post->id.'")[^>]*\sdisabled(?:\s|=|>)/')
        ->toMatch('/<button(?=[^>]*data-testid="post-downvote-button-'.$post->id.'")[^>]*\sdisabled(?:\s|=|>)/');
});

it('silently blocks own post vote attempt without setting or displaying an error', function () {
    $owner = User::factory()->create();
    $post = Post::factory()->published()->for($owner)->create();

    Livewire::actingAs($owner)
        ->test(PostVoting::class, ['postId' => $post->id])
        ->call('vote', VoteType::Up->value)
        ->assertSet('error', '')
        ->assertNotDispatched('post-voted')
        ->assertDontSee('You cannot vote on your own post.');
});

it('silently blocks own post vote attempt in rail variant without error or dispatch', function () {
    $owner = User::factory()->create();
    $post = Post::factory()->published()->for($owner)->create();

    Livewire::actingAs($owner)
        ->test(PostVoting::class, ['postId' => $post->id, 'variant' => 'rail'])
        ->call('vote', VoteType::Up->value)
        ->assertSet('error', '')
        ->assertNotDispatched('post-vote-error')
        ->assertDontSee('You cannot vote on your own post.');
});

it('calls vote action when down button is clicked', function () {
    $user = User::factory()->create();
    $post = Post::factory()->published()->create();

    Livewire::actingAs($user)
        ->test(PostVoting::class, ['postId' => $post->id])
        ->call('vote', VoteType::Down->value)
        ->assertDispatched('post-voted');

    $this->assertDatabaseHas('post_votes', [
        'user_id' => $user->id,
        'post_id' => $post->id,
        'type' => VoteType::Down->value,
    ]);
});

it('draws the post as it is once a vote on it is refused, not as the page had it', function () {
    $user = User::factory()->create();
    $post = Post::factory()->published()->create();

    $voting = Livewire::actingAs($user)->test(PostVoting::class, [
        'postId' => $post->id,
        'hasPreloadedState' => true,
        'preloadedCanVote' => true,
    ]);

    // Taken down after the page was drawn.
    $post->update(['status' => PostStatus::Hidden]);

    $voting->call('vote', VoteType::Up->value)
        ->assertSee('data-testid="post-voting-unavailable"', false);
});
