<?php

use App\Actions\Votes\CastWaitingVoteAction;
use App\Enums\VoteType;
use App\Exceptions\Rating\CannotVoteForRatingOptionException;
use App\Exceptions\Votes\CannotVoteException;
use App\Models\Post;
use App\Models\PostVote;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Models\User;
use App\Models\WaitingVote;
use App\Support\Votes\GuestVoteSettings;
use App\Support\Votes\WaitingVoter;

beforeEach(function () {
    turnGuestVotesOn();
    $this->cast = app(CastWaitingVoteAction::class);
    $this->guest = WaitingVoter::guest(str_repeat('a', 64));
});

it('keeps a guest vote waiting without touching the post counts', function () {
    $post = Post::factory()->published()->create(['upvotes_count' => 4, 'downvotes_count' => 1]);

    expect($this->cast->onPost($this->guest, $post, VoteType::Up))->toBeTrue();

    expect(WaitingVote::query()->sole())
        ->owner->toBe('b:'.str_repeat('a', 64))
        ->user_id->toBeNull()
        ->post_id->toBe($post->id)
        ->target->toBe(WaitingVote::TARGET_POST)
        ->vote_type->toBe(VoteType::Up);
    expect($post->fresh())->upvotes_count->toBe(4)->downvotes_count->toBe(1);
    expect(PostVote::query()->exists())->toBeFalse();
});

it('takes a waiting post vote back as a member would, whichever way the second one goes', function () {
    $post = Post::factory()->published()->create();

    expect($this->cast->onPost($this->guest, $post, VoteType::Up))->toBeTrue()
        ->and($this->cast->onPost($this->guest, $post, VoteType::Down))->toBeFalse()
        ->and(WaitingVote::query()->exists())->toBeFalse()
        ->and($this->cast->onPost($this->guest, $post, VoteType::Down))->toBeTrue()
        ->and(WaitingVote::query()->sole()->vote_type)->toBe(VoteType::Down);
});

it('replaces a waiting answer to the same question', function () {
    $post = Post::factory()->published()->create();
    $group = RatingGroup::factory()->create();
    [$natural, $glam] = RatingOption::factory()->count(2)->for($group, 'group')->create();

    expect($this->cast->onRating($this->guest, $post, $natural))->toBe(CastWaitingVoteAction::ANSWER_NEW)
        ->and($this->cast->onRating($this->guest, $post, $natural))->toBe(CastWaitingVoteAction::ANSWER_SAME)
        ->and($this->cast->onRating($this->guest, $post, $glam))->toBe(CastWaitingVoteAction::ANSWER_CHANGED);

    expect(WaitingVote::query()->sole())
        ->target->toBe('rating:'.$group->id)
        ->rating_group_id->toBe($group->id)
        ->rating_option_id->toBe($glam->id);
});

it('keeps a changed answer with the browser it was changed in, as when it was cast', function () {
    $account = User::factory()->unverified()->create();
    $post = Post::factory()->published()->create();
    [$natural, $glam] = RatingOption::factory()->count(2)->for(RatingGroup::factory()->create(), 'group')->create();

    $this->cast->onRating(WaitingVoter::account($account, str_repeat('b', 64)), $post, $natural);
    $this->travel(5)->minutes();
    $this->cast->onRating(WaitingVoter::account($account, str_repeat('c', 64)), $post, $glam);

    expect(WaitingVote::query()->sole())
        ->rating_option_id->toBe($glam->id)
        ->browser_hash->toBe(str_repeat('c', 64))
        ->and(WaitingVote::query()->sole()->updated_at->isSameSecond(now()))->toBeTrue();
});

it('keeps an unconfirmed account vote waiting for the account', function () {
    $account = User::factory()->unverified()->create();
    $post = Post::factory()->published()->create();

    $this->cast->onPost(WaitingVoter::account($account, str_repeat('b', 64)), $post, VoteType::Up);

    expect(WaitingVote::query()->sole())
        ->owner->toBe('u:'.$account->id)
        ->user_id->toBe($account->id)
        ->browser_hash->toBe(str_repeat('b', 64));
});

it('refuses a waiting vote while guest votes are off', function () {
    turnGuestVotesOn(['enabled' => false]);

    expect(fn () => $this->cast->onPost($this->guest, Post::factory()->published()->create(), VoteType::Up))
        ->toThrow(CannotVoteException::class);
    expect(WaitingVote::query()->exists())->toBeFalse();
});

it('refuses a waiting vote for an account whose votes count, and for one on its own post', function () {
    $member = User::factory()->create();
    $account = User::factory()->unverified()->create();

    expect(fn () => $this->cast->onPost(WaitingVoter::account($member, ''), Post::factory()->published()->create(), VoteType::Up))
        ->toThrow(CannotVoteException::class)
        ->and(fn () => $this->cast->onPost(WaitingVoter::account($account, ''), Post::factory()->published()->for($account)->create(), VoteType::Up))
        ->toThrow(CannotVoteException::class);
});

it('refuses a waiting vote on a post that takes no votes, and an answer an option no longer takes', function () {
    $hidden = Post::factory()->hidden()->create();
    $post = Post::factory()->published()->create();
    $retired = RatingOption::factory()->create(['archived_at' => now()]);

    expect(fn () => $this->cast->onPost($this->guest, $hidden, VoteType::Up))->toThrow(CannotVoteException::class)
        ->and(fn () => $this->cast->onRating($this->guest, $post, $retired))->toThrow(CannotVoteForRatingOptionException::class);
});

it('keeps no more waiting votes on published posts than one voter may hold, a post hidden since taking no place', function () {
    $author = User::factory()->create();
    $posts = Post::factory()->published()->for($author)->count(GuestVoteSettings::MOST_WAITING + 1)->create();
    $hidden = Post::factory()->hidden()->for($author)->create();
    $vote = fn (Post $post): array => [
        'owner' => $this->guest->owner,
        'browser_hash' => $this->guest->browserHash,
        'post_id' => $post->id,
        'target' => WaitingVote::TARGET_POST,
        'vote_type' => 'up',
        'created_at' => now(),
        'updated_at' => now(),
    ];
    WaitingVote::query()->insert([...$posts->take(GuestVoteSettings::MOST_WAITING - 1)->map($vote)->all(), $vote($hidden)]);
    $last = $posts[GuestVoteSettings::MOST_WAITING - 1];
    $over = $posts[GuestVoteSettings::MOST_WAITING];

    expect($this->cast->onPost($this->guest, $last, VoteType::Up))->toBeTrue()
        ->and(fn () => $this->cast->onPost($this->guest, $over, VoteType::Up))->toThrow(CannotVoteException::class)
        ->and(WaitingVote::query()->where('post_id', $over->id)->exists())->toBeFalse();
});

it('casts no vote for an account confirmed since its instance was read, the account row deciding', function () {
    $account = User::factory()->unverified()->create();
    $stale = User::query()->findOrFail($account->id);
    $account->markEmailAsVerified();

    expect(fn () => $this->cast->onPost(WaitingVoter::account($stale, ''), Post::factory()->published()->create(), VoteType::Up))
        ->toThrow(CannotVoteException::class);
    expect(WaitingVote::query()->exists())->toBeFalse();
});

it('asks an unconfirmed account at its limit to confirm its address, not to sign in', function () {
    $account = User::factory()->unverified()->create();
    $posts = Post::factory()->published()->for(User::factory()->create())->count(GuestVoteSettings::MOST_WAITING + 1)->create();
    WaitingVote::query()->insert($posts->take(GuestVoteSettings::MOST_WAITING)->map(fn (Post $post): array => [
        'owner' => 'u:'.$account->id, 'browser_hash' => '', 'user_id' => $account->id, 'post_id' => $post->id,
        'target' => WaitingVote::TARGET_POST, 'vote_type' => 'up', 'created_at' => now(), 'updated_at' => now(),
    ])->all());

    expect(fn () => $this->cast->onPost(WaitingVoter::account($account, ''), $posts->last(), VoteType::Up))
        ->toThrow(CannotVoteException::class, __('ui.account_confirmation.required'));
});
