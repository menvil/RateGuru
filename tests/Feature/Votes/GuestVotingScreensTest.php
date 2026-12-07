<?php

use App\Enums\VoteType;
use App\Livewire\Posts\PostVoting;
use App\Livewire\Votes\WaitingVotesBar;
use App\Livewire\Votes\WaitingVotesSummary;
use App\Livewire\Voting\RatingVoting;
use App\Models\Post;
use App\Models\PostVote;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Models\TrafficVisit;
use App\Models\User;
use App\Models\WaitingVote;
use App\Support\Auth\AuthSurfaceContext;
use App\Support\Votes\WaitingVoter;
use Livewire\Livewire;

const GUEST_SCREEN_TOKEN = 'GuestScreenToken000000000000000000000001';

function asGuestOnScreen(): string
{
    return asGuestBrowser(GUEST_SCREEN_TOKEN);
}

beforeEach(fn () => turnGuestVotesOn());

it('lets a guest vote and shows the vote as theirs, waiting, outside the counts', function () {
    asGuestOnScreen();
    $post = Post::factory()->published()->create();

    Livewire::withCookie((string) config('games.visitor_cookie.name'), GUEST_SCREEN_TOKEN)
        ->test(PostVoting::class, ['postId' => $post->id, 'variant' => 'rail'])
        ->call('vote', VoteType::Up->value)
        ->assertDispatched(WaitingVotesBar::CAST)
        ->assertNotDispatched('open-auth-modal')
        ->assertSeeHtml('data-testid="post-waiting-mark-'.$post->id.'"')
        ->assertSeeHtml('data-state="active"');

    expect(WaitingVote::query()->sole()->owner)->toBe(WaitingVoter::ownerOfBrowser(hash('sha256', GUEST_SCREEN_TOKEN)))
        ->and(PostVote::query()->exists())->toBeFalse()
        ->and($post->fresh()->upvotes_count)->toBe(0);
});

it('leaves the +1 off while the settings say so, the vote still marked for a screen reader', function () {
    turnGuestVotesOn(['mark_waiting' => false]);
    asGuestOnScreen();
    $post = Post::factory()->published()->create();

    Livewire::withCookie((string) config('games.visitor_cookie.name'), GUEST_SCREEN_TOKEN)
        ->test(PostVoting::class, ['postId' => $post->id, 'variant' => 'rail'])
        ->call('vote', VoteType::Up->value)
        ->assertDontSeeHtml('data-testid="post-waiting-mark-'.$post->id.'"')
        ->assertSeeHtml('data-testid="post-waiting-vote-'.$post->id.'"');
});

it('asks a guest to sign in on a vote while guest votes are off, as before', function () {
    turnGuestVotesOn(['enabled' => false]);
    $post = Post::factory()->published()->create();

    Livewire::test(PostVoting::class, ['postId' => $post->id])
        ->call('vote', VoteType::Up->value)
        ->assertDispatched('open-auth-modal');

    expect(WaitingVote::query()->exists())->toBeFalse();
});

it('lets a guest answer a rating question and see the answers so far, theirs marked as not counted yet', function () {
    asGuestOnScreen();
    $post = Post::factory()->published()->create();
    $group = RatingGroup::factory()->create(['key' => 'style']);
    [$natural] = RatingOption::factory()->count(2)->for($group, 'group')->create();

    Livewire::withCookie((string) config('games.visitor_cookie.name'), GUEST_SCREEN_TOKEN)
        ->test(RatingVoting::class, ['post' => $post, 'groupKey' => 'style'])
        ->call('vote', $natural->id)
        ->assertDispatched(WaitingVotesBar::CAST)
        ->assertSeeHtml('data-testid="rating-option-'.$post->id.'-waiting"')
        ->assertSee('Your pick isn’t counted yet');

    expect(WaitingVote::query()->sole()->rating_option_id)->toBe($natural->id);
});

it('has an account that has not confirmed its email vote the same way, its votes waiting for it', function () {
    $account = User::factory()->unverified()->create();
    $post = Post::factory()->published()->create();

    Livewire::actingAs($account)
        ->test(PostVoting::class, ['postId' => $post->id, 'variant' => 'rail'])
        ->call('vote', VoteType::Down->value)
        ->assertSeeHtml('data-testid="post-waiting-mark-'.$post->id.'"');

    expect(WaitingVote::query()->sole())->owner->toBe('u:'.$account->id)->vote_type->toBe(VoteType::Down);
});

it('counts a guest vote on the browser visit, as a member vote is counted', function () {
    $browser = asGuestOnScreen();
    $post = Post::factory()->published()->create();
    recordTraffic();
    $visit = TrafficVisit::factory()->unpaid()->create(['visitor_hash' => $browser, 'arrived_at' => now()->subMinute(), 'last_seen_at' => now()->subMinute()]);

    Livewire::withCookie((string) config('games.visitor_cookie.name'), GUEST_SCREEN_TOKEN)
        ->test(PostVoting::class, ['postId' => $post->id])
        ->call('vote', VoteType::Up->value);

    expect($visit->fresh()->votes)->toBe(1);
});

it('counts the waiting votes in the bar, saying itself what a message would, and opens the dialog at the numbers set, once each', function () {
    turnGuestVotesOn(['open_after' => [2]]);
    $browser = asGuestOnScreen();
    makeWaitingVote(WaitingVoter::ownerOfBrowser($browser), Post::factory()->published()->create());

    $bar = Livewire::withCookie((string) config('games.visitor_cookie.name'), GUEST_SCREEN_TOKEN)
        ->test(WaitingVotesBar::class)
        ->assertSee('1 vote waiting')
        ->assertSee('Sign in so it counts')
        ->dispatch(WaitingVotesBar::CAST)
        ->assertNotDispatched('toast')
        ->assertNotDispatched('open-auth-modal');

    makeWaitingVote(WaitingVoter::ownerOfBrowser($browser), Post::factory()->published()->create());

    $bar->dispatch(WaitingVotesBar::CAST)
        ->assertDispatched('open-auth-modal', mode: 'login', trigger: 'waiting_votes')
        ->assertNotDispatched('toast')
        ->assertSee('2 votes waiting');

    $bar->dispatch(WaitingVotesBar::CAST)->assertNotDispatched('open-auth-modal');
});

it('never opens the dialog by itself when it opens only on a tap', function () {
    turnGuestVotesOn(['open_window' => 'tap', 'open_after' => [1]]);
    $browser = asGuestOnScreen();
    makeWaitingVote(WaitingVoter::ownerOfBrowser($browser), Post::factory()->published()->create());

    Livewire::withCookie((string) config('games.visitor_cookie.name'), GUEST_SCREEN_TOKEN)
        ->test(WaitingVotesBar::class)
        ->dispatch(WaitingVotesBar::CAST)
        ->assertNotDispatched('open-auth-modal');
});

it('lists the waiting votes above the sign-in with the taste match', function () {
    $browser = asGuestOnScreen();
    $owner = WaitingVoter::ownerOfBrowser($browser);
    makeWaitingVote($owner, Post::factory()->published()->create(['title' => 'Golden hour', 'upvotes_count' => 9, 'downvotes_count' => 1]));
    makeWaitingVote($owner, Post::factory()->published()->create(['title' => 'Red room', 'upvotes_count' => 1, 'downvotes_count' => 5]));
    makeWaitingVote($owner, Post::factory()->published()->create(['title' => 'Poolside', 'upvotes_count' => 4, 'downvotes_count' => 2]));

    Livewire::withCookie((string) config('games.visitor_cookie.name'), GUEST_SCREEN_TOKEN)
        ->test(WaitingVotesSummary::class)
        ->assertDontSeeHtml('data-testid="waiting-votes-summary"')
        ->dispatch('open-auth-modal', mode: 'login', trigger: 'waiting_votes')
        ->assertSee('Your 3 votes are waiting')
        ->assertSee('67%')
        ->assertSee('You agreed with most people on 2 of 3 votes.')
        ->assertSee('Golden hour')
        ->assertSee('Kept on this device for 7 days.');
});

it('keeps the waiting votes above a sign-up the dialog comes back with, refused', function () {
    $browser = asGuestOnScreen();
    makeWaitingVote(WaitingVoter::ownerOfBrowser($browser), Post::factory()->published()->create(['title' => 'Golden hour']));

    $this->withCookie((string) config('games.visitor_cookie.name'), GUEST_SCREEN_TOKEN)
        ->from('/')
        ->post('/register', [
            AuthSurfaceContext::SURFACE_FIELD => AuthSurfaceContext::MODAL,
            AuthSurfaceContext::MODE_FIELD => 'register',
            AuthSurfaceContext::RETURN_FIELD => '/',
            'name' => 'Sam',
            'email' => 'sam@example.com',
            'password' => 'short',
            'password_confirmation' => 'short',
            'age_terms' => '1',
        ])
        ->assertRedirect('/');

    $this->withCookie((string) config('games.visitor_cookie.name'), GUEST_SCREEN_TOKEN)
        ->get('/')
        ->assertOk()
        ->assertSee('data-auth-modal-open="true"', false)
        ->assertSee('data-testid="waiting-votes-summary"', false)
        ->assertSee('Your vote is waiting')
        ->assertSee('Golden hour');
});

it('says nothing above the sign-in while no vote waits', function () {
    asGuestOnScreen();

    Livewire::withCookie((string) config('games.visitor_cookie.name'), GUEST_SCREEN_TOKEN)
        ->test(WaitingVotesSummary::class)
        ->assertDontSeeHtml('data-testid="waiting-votes-summary"');
});

it('tells an unconfirmed account its votes count once its email is confirmed', function () {
    $account = User::factory()->unverified()->create(['email' => 'sam@example.com']);
    makeWaitingVote(WaitingVoter::ownerOfAccount($account->id), Post::factory()->published()->create(), ['user_id' => $account->id]);

    $this->actingAs($account)->get(route('feed'))
        ->assertSee('and to count your votes', false)
        ->assertSee('1 vote waits for your email');
});
