<?php

use App\Actions\Votes\CountWaitingVotesAction;
use App\Actions\Votes\PurgeWaitingVotesAction;
use App\Enums\VoteType;
use App\Models\Post;
use App\Models\PostVote;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Models\RatingVote;
use App\Models\User;
use App\Models\WaitingVote;
use App\Support\Votes\CountWaitingVotesOnSignIn;
use App\Support\Votes\WaitingVoter;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;

beforeEach(function () {
    turnGuestVotesOn();
    request()->setLaravelSession($this->session = app('session')->driver());
});

it('counts a guest browser votes when a member signs in from it, and says so on the next page', function () {
    $browser = asGuestBrowser();
    $member = User::factory()->create();
    $post = Post::factory()->published()->create();
    $group = RatingGroup::factory()->create();
    $option = RatingOption::factory()->for($group, 'group')->create();
    makeWaitingVote(WaitingVoter::ownerOfBrowser($browser), $post);
    makeWaitingVote(WaitingVoter::ownerOfBrowser($browser), $post, ['target' => WaitingVote::ratingTarget($group->id), 'vote_type' => null, 'rating_group_id' => $group->id, 'rating_option_id' => $option->id]);

    event(new Login('web', $member, false));

    expect(PostVote::query()->where('user_id', $member->id)->sole()->type)->toBe(VoteType::Up)
        ->and($post->fresh()->upvotes_count)->toBe(1)
        ->and(RatingVote::query()->where('user_id', $member->id)->sole()->rating_option_id)->toBe($option->id)
        ->and(WaitingVote::query()->exists())->toBeFalse()
        ->and($this->session->get(CountWaitingVotesOnSignIn::TOAST)['message'])->toBe('Your 2 votes are counted.');
});

it('keeps the member own vote and answer, and lets the waiting ones go', function () {
    $member = User::factory()->create();
    $post = Post::factory()->published()->create();
    $group = RatingGroup::factory()->create();
    [$theirs, $waiting] = RatingOption::factory()->count(2)->for($group, 'group')->create();
    PostVote::query()->create(['user_id' => $member->id, 'post_id' => $post->id, 'type' => VoteType::Down]);
    RatingVote::query()->forceCreate(['user_id' => $member->id, 'post_id' => $post->id, 'rating_group_id' => $group->id, 'rating_option_id' => $theirs->id]);
    makeWaitingVote(WaitingVoter::ownerOfAccount($member->id), $post);
    makeWaitingVote(WaitingVoter::ownerOfAccount($member->id), $post, ['target' => WaitingVote::ratingTarget($group->id), 'vote_type' => null, 'rating_group_id' => $group->id, 'rating_option_id' => $waiting->id]);

    $counted = app(CountWaitingVotesAction::class)->handle($member);

    expect($counted->counted)->toBe(0)->and($counted->skipped)->toBe(2)
        ->and(PostVote::query()->sole()->type)->toBe(VoteType::Down)
        ->and(RatingVote::query()->sole()->rating_option_id)->toBe($theirs->id)
        ->and(WaitingVote::query()->exists())->toBeFalse()
        ->and($counted->message())->toBe('Your waiting votes were on posts you had already voted on, or are no longer possible.');
});

it('lets go a waiting vote on the member own post, on a post gone and for a retired option', function () {
    $member = User::factory()->create();
    $own = Post::factory()->published()->for($member)->create();
    $gone = Post::factory()->published()->create();
    $post = Post::factory()->published()->create();
    $retired = RatingOption::factory()->create(['archived_at' => now()]);
    $counts = Post::factory()->published()->create();
    $owner = WaitingVoter::ownerOfAccount($member->id);
    makeWaitingVote($owner, $own);
    makeWaitingVote($owner, $gone);
    makeWaitingVote($owner, $post, ['target' => WaitingVote::ratingTarget($retired->rating_group_id), 'vote_type' => null, 'rating_group_id' => $retired->rating_group_id, 'rating_option_id' => $retired->id]);
    makeWaitingVote($owner, $counts);
    $gone->delete();

    $counted = app(CountWaitingVotesAction::class)->handle($member);

    expect([$counted->counted, $counted->skipped])->toBe([1, 3])
        ->and(PostVote::query()->sole()->post_id)->toBe($counts->id)
        ->and($counted->message())->toBe('1 of your 4 waiting votes are counted: you had voted on the others already, or they are no longer possible.');
});

it('counts the later of two waiting votes on the same post, from the account and the browser', function () {
    $browser = asGuestBrowser();
    $member = User::factory()->create();
    $post = Post::factory()->published()->create();
    makeWaitingVote(WaitingVoter::ownerOfAccount($member->id), $post, ['vote_type' => VoteType::Down, 'updated_at' => now()->subHour()]);
    makeWaitingVote(WaitingVoter::ownerOfBrowser($browser), $post, ['vote_type' => VoteType::Up]);

    $counted = app(CountWaitingVotesAction::class)->handle($member, $browser);

    expect($counted->counted)->toBe(1)->and($counted->skipped)->toBe(0)
        ->and(PostVote::query()->sole()->type)->toBe(VoteType::Up);
});

it('has an email sign-up take the browser votes over, to count them once its address is confirmed', function () {
    $browser = asGuestBrowser();
    $account = User::factory()->unverified()->create();
    $post = Post::factory()->published()->create();
    makeWaitingVote(WaitingVoter::ownerOfBrowser($browser), $post);

    event(new Registered($account));

    expect(WaitingVote::query()->sole())->owner->toBe('u:'.$account->id)->user_id->toBe($account->id)
        ->and(PostVote::query()->exists())->toBeFalse();

    $account->markEmailAsVerified();
    $this->actingAs($account);
    event(new Verified($account));

    expect(PostVote::query()->where('user_id', $account->id)->sole()->post_id)->toBe($post->id)
        ->and(WaitingVote::query()->exists())->toBeFalse()
        ->and($this->session->get(CountWaitingVotesOnSignIn::TOAST)['message'])->toBe('Your vote is counted.');
});

it('counts the votes once', function () {
    $browser = asGuestBrowser();
    $member = User::factory()->create();
    makeWaitingVote(WaitingVoter::ownerOfBrowser($browser), Post::factory()->published()->create());

    event(new Registered($member));
    $this->session->forget(CountWaitingVotesOnSignIn::TOAST);
    event(new Login('web', $member, false));

    expect(PostVote::query()->count())->toBe(1)
        ->and($this->session->has(CountWaitingVotesOnSignIn::TOAST))->toBeFalse();
});

it('deletes a guest waiting votes after the days kept, and an account after its week', function () {
    $now = CarbonImmutable::parse('2026-12-20 12:00:00');
    $post = Post::factory()->published()->create();
    $account = User::factory()->unverified()->create();
    makeWaitingVote('b:old', $post, ['created_at' => $now->subDays(4)]);
    $fresh = makeWaitingVote('b:fresh', $post, ['created_at' => $now->subDays(2)]);
    $accounts = makeWaitingVote(WaitingVoter::ownerOfAccount($account->id), $post, ['user_id' => $account->id, 'created_at' => $now->subDays(4)]);
    makeWaitingVote('u:0', $post, ['user_id' => $account->id, 'created_at' => $now->subDays(9)]);

    expect(app(PurgeWaitingVotesAction::class)->handle($now, 3))->toBe(2)
        ->and(WaitingVote::query()->pluck('id')->sort()->values()->all())->toBe(collect([$fresh->id, $accounts->id])->sort()->values()->all());

});
