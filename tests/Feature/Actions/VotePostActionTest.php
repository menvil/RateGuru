<?php

use App\Actions\Votes\VotePostAction;
use App\Enums\VoteType;
use App\Exceptions\Votes\CannotVoteException;
use App\Models\Post;
use App\Models\PostVote;
use App\Models\User;
use Illuminate\Support\Facades\DB;

it('allows user to upvote a published post', function () {
    $user = User::factory()->create();
    $post = Post::factory()->published()->create([
        'upvotes_count' => 0,
        'downvotes_count' => 0,
    ]);

    app(VotePostAction::class)->handle($user, $post, VoteType::Up);

    $this->assertDatabaseHas('post_votes', [
        'user_id' => $user->id,
        'post_id' => $post->id,
        'type' => VoteType::Up->value,
    ]);

    $post->refresh();
    expect($post->upvotes_count)->toBe(1);
    expect($post->downvotes_count)->toBe(0);
});

it('allows user to downvote a published post', function () {
    $user = User::factory()->create();
    $post = Post::factory()->published()->create([
        'upvotes_count' => 0,
        'downvotes_count' => 0,
    ]);

    app(VotePostAction::class)->handle($user, $post, VoteType::Down);

    $this->assertDatabaseHas('post_votes', [
        'user_id' => $user->id,
        'post_id' => $post->id,
        'type' => VoteType::Down->value,
    ]);

    $post->refresh();
    expect($post->upvotes_count)->toBe(0);
    expect($post->downvotes_count)->toBe(1);
});

it('says whether it cast a vote or took one back', function () {
    $user = User::factory()->create();
    $post = Post::factory()->published()->create();

    expect(app(VotePostAction::class)->handle($user, $post, VoteType::Up))->toBeTrue()
        ->and(app(VotePostAction::class)->handle($user, $post->fresh(), VoteType::Down))->toBeFalse()
        ->and(PostVote::query()->where('post_id', $post->id)->exists())->toBeFalse()
        ->and(app(VotePostAction::class)->handle($user, $post->fresh(), VoteType::Down))->toBeTrue();
});

it('toggles upvote off when clicked again', function () {
    $user = User::factory()->create();
    $post = Post::factory()->published()->create();

    app(VotePostAction::class)->handle($user, $post, VoteType::Up);
    app(VotePostAction::class)->handle($user, $post->fresh(), VoteType::Up);

    $this->assertDatabaseMissing('post_votes', [
        'user_id' => $user->id,
        'post_id' => $post->id,
    ]);

    expect($post->fresh()->upvotes_count)->toBe(0);
    expect($post->fresh()->downvotes_count)->toBe(0);
});

it('toggles downvote off when clicked again', function () {
    $user = User::factory()->create();
    $post = Post::factory()->published()->create();

    app(VotePostAction::class)->handle($user, $post, VoteType::Down);
    app(VotePostAction::class)->handle($user, $post->fresh(), VoteType::Down);

    $this->assertDatabaseMissing('post_votes', [
        'user_id' => $user->id,
        'post_id' => $post->id,
    ]);

    expect($post->fresh()->upvotes_count)->toBe(0);
    expect($post->fresh()->downvotes_count)->toBe(0);
});

it('clears upvote before allowing a downvote', function () {
    $user = User::factory()->create();
    $post = Post::factory()->published()->create();

    app(VotePostAction::class)->handle($user, $post, VoteType::Up);
    app(VotePostAction::class)->handle($user, $post->fresh(), VoteType::Down);

    $this->assertDatabaseMissing('post_votes', [
        'user_id' => $user->id,
        'post_id' => $post->id,
    ]);

    expect(PostVote::query()->count())->toBe(0);
    expect($post->fresh()->upvotes_count)->toBe(0);
    expect($post->fresh()->downvotes_count)->toBe(0);

    app(VotePostAction::class)->handle($user, $post->fresh(), VoteType::Down);

    $this->assertDatabaseHas('post_votes', [
        'user_id' => $user->id,
        'post_id' => $post->id,
        'type' => VoteType::Down->value,
    ]);

    expect($post->fresh()->upvotes_count)->toBe(0);
    expect($post->fresh()->downvotes_count)->toBe(1);
});

it('clears downvote before allowing an upvote', function () {
    $user = User::factory()->create();
    $post = Post::factory()->published()->create();

    app(VotePostAction::class)->handle($user, $post, VoteType::Down);
    app(VotePostAction::class)->handle($user, $post->fresh(), VoteType::Up);

    $this->assertDatabaseMissing('post_votes', [
        'user_id' => $user->id,
        'post_id' => $post->id,
    ]);

    expect(PostVote::query()->count())->toBe(0);
    expect($post->fresh()->upvotes_count)->toBe(0);
    expect($post->fresh()->downvotes_count)->toBe(0);

    app(VotePostAction::class)->handle($user, $post->fresh(), VoteType::Up);

    $this->assertDatabaseHas('post_votes', [
        'user_id' => $user->id,
        'post_id' => $post->id,
        'type' => VoteType::Up->value,
    ]);

    expect($post->fresh()->upvotes_count)->toBe(1);
    expect($post->fresh()->downvotes_count)->toBe(0);
});

it('does not allow guest to vote', function () {
    $post = Post::factory()->published()->create([
        'upvotes_count' => 0,
        'downvotes_count' => 0,
    ]);

    try {
        app(VotePostAction::class)->handle(null, $post, VoteType::Up);
        $this->fail('Expected CannotVoteException was not thrown.');
    } catch (CannotVoteException $e) {
        expect(PostVote::query()->count())->toBe(0);
        expect($post->fresh()->upvotes_count)->toBe(0);
    }
});

it('does not allow banned user to vote', function () {
    $user = User::factory()->banned()->create();
    $post = Post::factory()->published()->create([
        'upvotes_count' => 0,
        'downvotes_count' => 0,
    ]);

    try {
        app(VotePostAction::class)->handle($user, $post, VoteType::Up);
        $this->fail('Expected CannotVoteException was not thrown.');
    } catch (CannotVoteException $e) {
        expect(PostVote::query()->count())->toBe(0);
        expect($post->fresh()->upvotes_count)->toBe(0);
    }
});

it('does not allow users to vote on their own posts', function () {
    $user = User::factory()->create();
    $post = Post::factory()->published()->for($user)->create([
        'upvotes_count' => 0,
        'downvotes_count' => 0,
    ]);

    try {
        app(VotePostAction::class)->handle($user, $post, VoteType::Up);
        $this->fail('Expected CannotVoteException was not thrown.');
    } catch (CannotVoteException $e) {
        expect($e->getMessage())->toBe('You cannot vote on your own post.');
        expect(PostVote::query()->count())->toBe(0);
        expect($post->fresh()->upvotes_count)->toBe(0);
    }
});

it('does not allow voting on non-published posts', function (string $state) {
    $user = User::factory()->create();
    $post = Post::factory()->{$state}()->create([
        'upvotes_count' => 0,
        'downvotes_count' => 0,
    ]);

    try {
        app(VotePostAction::class)->handle($user, $post, VoteType::Up);
        $this->fail('Expected CannotVoteException was not thrown.');
    } catch (CannotVoteException $e) {
        expect(PostVote::query()->count())->toBe(0);
        expect($post->fresh()->upvotes_count)->toBe(0);
    }
})->with(['hidden', 'pending', 'rejected']);

it('reads the post once and counts its votes in one pass when a vote is cast, changed or taken back', function () {
    $post = Post::factory()->published()->create();
    $voter = User::factory()->create();
    PostVote::factory()->count(2)->for($post)->create(['type' => VoteType::Down]);

    foreach ([VoteType::Up, VoteType::Up] as $type) {
        $post->load('user');

        DB::flushQueryLog();
        DB::enableQueryLog();
        app(VotePostAction::class)->handle($voter, $post, $type);
        DB::disableQueryLog();

        $sql = array_column(DB::getQueryLog(), 'query');
        $postReads = array_filter($sql, fn (string $query): bool => preg_match('/^select\b.*\bfrom\W+posts\W/i', $query) === 1);
        $voteCounts = array_filter($sql, fn (string $query): bool => preg_match('/^select\b.*count\(\*\).*\bfrom\W+post_votes\W/i', $query) === 1);
        // The relations the caller's post carries are not loaded again either.
        $authorReads = array_filter($sql, fn (string $query): bool => preg_match('/^select\b.*\bfrom\W+users\W.*\bin\s*\(/i', $query) === 1);

        expect($postReads)->toHaveCount(1)
            ->and($voteCounts)->toHaveCount(1)
            ->and($authorReads)->toBe([]);
    }

    expect($post->fresh())->upvotes_count->toBe(0)->downvotes_count->toBe(2);
});
