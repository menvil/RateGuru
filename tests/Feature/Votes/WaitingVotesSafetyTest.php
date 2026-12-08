<?php

use App\Actions\Auth\ClaimAccountWithVerifiedEmailAction;
use App\Actions\Auth\LinkSocialAccountAction;
use App\Actions\Auth\ResetPasswordAction;
use App\Actions\Votes\CastWaitingVoteAction;
use App\Actions\Votes\CountWaitingVotesAction;
use App\Actions\Votes\MoveWaitingVotesToAccountAction;
use App\Actions\Votes\PurgeWaitingVotesAction;
use App\Enums\SocialProvider;
use App\Enums\VoteType;
use App\Exceptions\Votes\CannotVoteException;
use App\Models\Post;
use App\Models\PostVote;
use App\Models\User;
use App\Models\WaitingVote;
use App\Queries\Votes\WaitingVotesQuery;
use App\Support\Auth\SocialIdentityNormalizer;
use App\Support\Votes\CountWaitingVotesOnSignIn;
use App\Support\Votes\WaitingVoter;
use App\Support\Votes\WaitingVoters;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\Password;

/*
 * The edges of the votes that wait for an account (docs/architecture/guest-votes.md): whose they are when an
 * address is taken back, when they count, how long they wait, and what they never touch.
 */

beforeEach(function () {
    turnGuestVotesOn();
    request()->setLaravelSession($this->session = app('session')->driver());
});

it('lets go the votes a creator left waiting when the owner of the address takes the account back with Google', function () {
    $account = User::factory()->unverified()->create(['email' => 'ivan@example.com']);
    makeWaitingVote(WaitingVoter::ownerOfAccount($account->id), Post::factory()->published()->create(), ['user_id' => $account->id]);

    app(ClaimAccountWithVerifiedEmailAction::class)->execute($account, app(SocialIdentityNormalizer::class)->normalize(
        SocialProvider::Google,
        fakeSocialiteUser(['id' => 'g-1', 'email' => 'ivan@example.com', 'email_verified' => true, 'hd' => 'example.com']),
    ));

    expect(WaitingVote::query()->exists())->toBeFalse()
        ->and(PostVote::query()->exists())->toBeFalse();
});

it('lets go the votes a creator left waiting when the owner of the address resets its password', function () {
    $account = User::factory()->unverified()->create(['email' => 'ivan@example.com']);
    makeWaitingVote(WaitingVoter::ownerOfAccount($account->id), Post::factory()->published()->create(), ['user_id' => $account->id]);

    app(ResetPasswordAction::class)->execute(['token' => Password::createToken($account), 'email' => $account->email, 'password' => 'a-long-new-password']);

    expect(WaitingVote::query()->exists())->toBeFalse()
        ->and(PostVote::query()->exists())->toBeFalse();
});

it('counts an unconfirmed account votes once it links a provider that proves its address', function () {
    $account = User::factory()->unverified()->create(['email' => 'ivan@example.com']);
    $post = Post::factory()->published()->create();
    makeWaitingVote(WaitingVoter::ownerOfAccount($account->id), $post, ['user_id' => $account->id]);

    app(LinkSocialAccountAction::class)->execute($account, app(SocialIdentityNormalizer::class)->normalize(
        SocialProvider::Google,
        fakeSocialiteUser(['id' => 'g-2', 'email' => 'ivan@example.com', 'email_verified' => true, 'hd' => 'example.com']),
    ));

    expect(PostVote::query()->where('user_id', $account->id)->sole()->post_id)->toBe($post->id)
        ->and(WaitingVote::query()->exists())->toBeFalse();
});

it('counts this browser votes too when a provider is linked, and says so on the next page', function () {
    $browser = asGuestBrowser();
    $account = User::factory()->unverified()->create(['email' => 'ivan@example.com']);
    $this->actingAs($account);
    $mine = Post::factory()->published()->create();
    $browsers = Post::factory()->published()->create();
    makeWaitingVote(WaitingVoter::ownerOfAccount($account->id), $mine, ['user_id' => $account->id]);
    makeWaitingVote(WaitingVoter::ownerOfBrowser($browser), $browsers);

    app(LinkSocialAccountAction::class)->execute($account, app(SocialIdentityNormalizer::class)->normalize(
        SocialProvider::Google,
        fakeSocialiteUser(['id' => 'g-3', 'email' => 'ivan@example.com', 'email_verified' => true, 'hd' => 'example.com']),
    ));

    expect(PostVote::query()->where('user_id', $account->id)->pluck('post_id')->sort()->values()->all())->toBe(collect([$mine->id, $browsers->id])->sort()->values()->all())
        ->and($this->session->get(CountWaitingVotesOnSignIn::TOAST)['message'])->toBe('Your 2 votes are counted.');
});

it('leaves the browser votes to the sign-in when a provider links an account nobody is signed in to here', function () {
    $browser = asGuestBrowser();
    $account = User::factory()->unverified()->create(['email' => 'ivan@example.com']);
    $post = Post::factory()->published()->create();
    makeWaitingVote(WaitingVoter::ownerOfBrowser($browser), $post);

    app(LinkSocialAccountAction::class)->execute($account, app(SocialIdentityNormalizer::class)->normalize(
        SocialProvider::Google,
        fakeSocialiteUser(['id' => 'g-4', 'email' => 'ivan@example.com', 'email_verified' => true, 'hd' => 'example.com']),
    ));

    expect(WaitingVote::query()->count())->toBe(1)
        ->and($this->session->has(CountWaitingVotesOnSignIn::TOAST))->toBeFalse();

    $this->actingAs($account->fresh());
    event(new Login('web', $account->fresh(), false));

    expect(PostVote::query()->where('user_id', $account->id)->sole()->post_id)->toBe($post->id)
        ->and($this->session->get(CountWaitingVotesOnSignIn::TOAST)['message'])->toBe('Your vote is counted.');
});

it('keeps a guest browser votes taken over at sign-up for the account whole week', function () {
    $account = User::factory()->unverified()->create();
    $vote = makeWaitingVote(WaitingVoter::ownerOfBrowser(str_repeat('e', 64)), Post::factory()->published()->create(), ['created_at' => now()->subDays(6)]);

    app(MoveWaitingVotesToAccountAction::class)->handle($account, str_repeat('e', 64));

    expect(app(PurgeWaitingVotesAction::class)->handle(CarbonImmutable::now()->addDays(3), 7))->toBe(0)
        ->and($vote->fresh())->owner->toBe('u:'.$account->id);
});

it('never has a member who changed their address and not confirmed it yet vote as if they were new', function () {
    $member = User::factory()->create();
    $member->forceFill(['email' => 'new@example.com', 'email_verified_at' => null])->save();

    expect($member->fresh()->email_first_verified_at)->not->toBeNull()
        ->and(app(WaitingVoters::class)->waits($member->fresh()))->toBeFalse();
});

it('counts and lists no vote on a post hidden since', function () {
    $owner = WaitingVoter::ownerOfBrowser(str_repeat('f', 64));
    makeWaitingVote($owner, Post::factory()->published()->create());
    makeWaitingVote($owner, Post::factory()->hidden()->create());

    expect(app(WaitingVotesQuery::class)->count($owner))->toBe(1)
        ->and(app(WaitingVotesQuery::class)->latest($owner, 3))->toHaveCount(1);
});

it('says nothing to an administrator who confirmed someone else address', function () {
    $account = User::factory()->unverified()->create();
    makeWaitingVote(WaitingVoter::ownerOfAccount($account->id), Post::factory()->published()->create(), ['user_id' => $account->id]);
    $this->actingAs(User::factory()->admin()->create());

    $account->markEmailAsVerified();
    event(new Verified($account));

    expect(PostVote::query()->where('user_id', $account->id)->count())->toBe(1)
        ->and($this->session->has(CountWaitingVotesOnSignIn::TOAST))->toBeFalse();
});

it('leaves a vote to wait when a failure that may pass stops it from counting', function () {
    $member = User::factory()->create();
    $post = Post::factory()->published()->create();
    $vote = makeWaitingVote(WaitingVoter::ownerOfAccount($member->id), $post);
    // The post's counts cannot be saved, as a deadlock would stop them.
    $failing = true;
    Post::saving(function () use (&$failing): void {
        if ($failing) {
            throw new RuntimeException('deadlock detected');
        }
    });

    $counted = app(CountWaitingVotesAction::class)->handle($member);
    $failing = false;

    expect([$counted->counted, $counted->skipped])->toBe([0, 0])
        ->and($vote->fresh())->not->toBeNull()
        ->and(PostVote::query()->exists())->toBeFalse();

    $retried = app(CountWaitingVotesAction::class)->handle($member);

    expect([$retried->counted, $retried->skipped])->toBe([1, 0])
        ->and(PostVote::query()->where('user_id', $member->id)->sole()->post_id)->toBe($post->id)
        ->and($post->fresh()->upvotes_count)->toBe(1)
        ->and(WaitingVote::query()->exists())->toBeFalse();
});

it('limits a guest votes by their network too, so a browser dropping its cookie meets a limit', function () {
    config(['rate_limits.guest_vote_network.max_attempts' => 2]);
    $posts = Post::factory()->published()->count(3)->create();
    $cast = app(CastWaitingVoteAction::class);

    $cast->onPost(WaitingVoter::guest(str_repeat('1', 64), '203.0.113.7'), $posts[0], VoteType::Up);
    $cast->onPost(WaitingVoter::guest(str_repeat('2', 64), '203.0.113.7'), $posts[1], VoteType::Up);

    expect(fn () => $cast->onPost(WaitingVoter::guest(str_repeat('3', 64), '203.0.113.7'), $posts[2], VoteType::Up))
        ->toThrow(CannotVoteException::class);
});

it('counts the browser votes of an account confirmed while its sign-in waited to take them over', function () {
    $browser = asGuestBrowser();
    $account = User::factory()->unverified()->create();
    $stale = User::query()->findOrFail($account->id);
    $account->markEmailAsVerified();
    $post = Post::factory()->published()->create();
    makeWaitingVote(WaitingVoter::ownerOfBrowser($browser), $post);

    event(new Login('web', $stale, false));

    expect(PostVote::query()->where('user_id', $account->id)->sole()->post_id)->toBe($post->id)
        ->and(WaitingVote::query()->exists())->toBeFalse();
});
