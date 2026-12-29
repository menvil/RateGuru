<?php

use App\Livewire\Account\GuruJourneyPage;
use App\Livewire\Notifications\NotificationBell;
use App\Models\EngagementChallenge;
use App\Models\EngagementChallengeEntry;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Notifications\ChallengeCompletedNotification;
use App\Support\Engagement\SiteChallenges;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

/**
 * Challenges on a member's journey (docs/architecture/engagement.md,
 * "Challenges"): a card to join with its rules accepted, its tasks' progress
 * and time left, where the prize stands, the bell's notice when it is done —
 * in the member's language — and nothing of it while Engagement is off.
 */
beforeEach(function () {
    ProjectSettings::factory()->create();
    allowEngagementOnSite();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00'));
    $this->member = User::factory()->create(['created_at' => '2026-11-01 10:00:00']);
});

/** The challenge the journey shows here: US Welcome, three $5 gift cards, translated into German, with its rules. */
function journeyChallenge(array $more = []): EngagementChallenge
{
    return liveChallenge(['key' => 'us-welcome', 'name' => 'US Welcome', 'prize' => 'A $5 gift card', 'prize_translations' => ['de' => 'Ein 5-$-Gutschein'], 'prizes' => 3, 'rules' => 'One prize a person.', ...$more]);
}

it('shows a member a challenge to join, its prize and the prizes left, and joins them once they accept its rules', function () {
    journeyChallenge();
    $page = Livewire::actingAs($this->member)->test(GuruJourneyPage::class)
        ->assertSee('US Welcome')->assertSee('Prize: A $5 gift card')->assertSee('Prizes left: 3')->assertSee('One prize a person.');

    $page->call('joinChallenge', 'us-welcome', false)->assertDispatched('toast', message: 'Tick the box to accept the rules.');

    expect(EngagementChallengeEntry::query()->sole()->joined_at)->toBeNull();

    $page->call('joinChallenge', 'us-welcome', true)->assertDispatched('toast', message: 'You joined the challenge. Finish its tasks in time.');

    expect(EngagementChallengeEntry::query()->sole())->joined_at->not->toBeNull()->consented_at->not->toBeNull();

    // Its progress and time left, in the member's days in it.
    voteFor($this->member, 1, '2026-12-10 13:00:00');

    $card = app(SiteChallenges::class)->for($this->member->fresh(), CarbonImmutable::now())[0];

    expect($card)->toMatchArray(['state' => 'doing', 'timeLeft' => '1 week'])
        ->and($card['tasks'][0])->toMatchArray(['counted' => 1, 'needed' => 2, 'done' => false]);
});

it('says where the prize stands once it is done, tells it in the bell, and says the prize in the member’s language', function () {
    journeyChallenge();
    Livewire::actingAs($this->member)->test(GuruJourneyPage::class)->call('joinChallenge', 'us-welcome', true);
    voteFor($this->member, 1, '2026-12-10 13:00:00');
    voteFor($this->member, 2, '2026-12-10 13:00:00');

    expect($this->member->notifications()->where('type', ChallengeCompletedNotification::class)->sole()->data)
        ->toMatchArray(['message_key' => 'engagement.challenge_completed_review']);

    Livewire::actingAs($this->member)->test(GuruJourneyPage::class)->assertSee('Your prize is being checked.');
    Livewire::actingAs($this->member)->test(NotificationBell::class)->assertSee('Challenge done: your prize is being checked.');

    app()->setLocale('de');

    expect(app(SiteChallenges::class)->for($this->member, CarbonImmutable::now())[0])->toMatchArray(['prize' => 'Ein 5-$-Gutschein', 'state' => 'done', 'prizeState' => 'review']);
});

it('says when every place is taken, and tells a member why they could not join', function () {
    journeyChallenge(['prizes' => 1]);
    $other = User::factory()->create();
    Livewire::actingAs($other)->test(GuruJourneyPage::class)->call('joinChallenge', 'us-welcome', true);

    Livewire::actingAs($this->member)->test(GuruJourneyPage::class)
        ->assertSee('No places left.')
        ->call('joinChallenge', 'us-welcome', true)->assertDispatched('toast', message: 'Every place in this challenge is taken.');
});

it('shows nothing of challenges once Engagement is switched off, and joins no one', function () {
    journeyChallenge();
    $page = Livewire::actingAs($this->member)->test(GuruJourneyPage::class)->assertSee('US Welcome');
    // A challenge done before it was switched off, told in the bell.
    $this->member->notify(new ChallengeCompletedNotification((int) EngagementChallenge::query()->sole()->id, EngagementChallengeEntry::IN_REVIEW));
    Livewire::actingAs($this->member)->test(NotificationBell::class)->assertSee('Challenge done: your prize is being checked.');
    allowEngagementOnSite(false);

    $page->call('joinChallenge', 'us-welcome', true)->assertForbidden();

    expect(EngagementChallengeEntry::query()->whereNotNull('joined_at')->exists())->toBeFalse();

    // Neither its card on the journey, which is not there at all, nor its notice in the bell.
    $this->actingAs($this->member)->get(route('account.journey'))->assertNotFound();
    Livewire::actingAs($this->member)->test(NotificationBell::class)->assertDontSee('Challenge done');
});

it('tells a member why they could not join a challenge deleted while their page was open', function () {
    $challenge = journeyChallenge();
    $page = Livewire::actingAs($this->member)->test(GuruJourneyPage::class);
    $challenge->delete();

    $page->call('joinChallenge', 'us-welcome', true)->assertDispatched('toast', message: 'This challenge is not taking new members right now.');
});

it('says time is up once a member’s last moments were looked at, and lets a challenge they did leave the journey after two weeks', function () {
    journeyChallenge(['closes_at' => null]);
    Livewire::actingAs($this->member)->test(GuruJourneyPage::class)->call('joinChallenge', 'us-welcome', true);
    // A week on, just due: a fact of their last moments may still complete it, so it is not over yet.
    $this->travelTo(CarbonImmutable::parse('2026-12-17 12:05:00'));

    expect(app(SiteChallenges::class)->for($this->member, CarbonImmutable::now())[0])->toMatchArray(['state' => 'doing', 'timeLeft' => null]);

    // Half an hour on, not yet settled: out of time.
    $this->travelTo(CarbonImmutable::parse('2026-12-17 12:31:00'));

    expect(app(SiteChallenges::class)->for($this->member, CarbonImmutable::now())[0])->toMatchArray(['state' => 'out', 'timeLeft' => null]);

    // Done instead and its prize given, its challenge still open: there for two weeks from then, then gone. A prize
    // waiting for a check stays until it is decided.
    EngagementChallengeEntry::query()->update(['completed_at' => '2026-12-12 12:00:00', 'prize' => 'approved', 'decided_at' => '2026-12-12 13:00:00']);

    expect(app(SiteChallenges::class)->for($this->member, CarbonImmutable::now()))->toHaveCount(1);

    $this->travelTo(CarbonImmutable::parse('2026-12-27 12:00:00'));

    expect(app(SiteChallenges::class)->for($this->member, CarbonImmutable::now()))->toBe([]);
});
