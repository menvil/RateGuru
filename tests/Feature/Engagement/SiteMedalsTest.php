<?php

use App\Actions\Engagement\ManageMedalsAction;
use App\Actions\Engagement\TellMedalSummariesAction;
use App\Enums\EngagementSignal;
use App\Livewire\Account\GuruJourneyPage;
use App\Livewire\Engagement\EngagementMoment;
use App\Livewire\Engagement\MedalPage;
use App\Livewire\Profile\ProfilePage;
use App\Models\EngagementMedal;
use App\Models\EngagementMedalAward;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Notifications\MedalEarnedNotification;
use App\Notifications\MedalsSummaryNotification;
use App\Support\Engagement\EngagementSubject;
use App\Support\Engagement\SiteMedals;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

/*
 * Medals on the site (docs/architecture/engagement.md, "On the site"): a
 * member's showcase on their profile, a medal's page, a medal earned told at
 * once and those given without a word told together, and the medals a member
 * is closest to on their journey — none of it while Engagement is off.
 */
beforeEach(function () {
    ProjectSettings::factory()->create();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00'));
    $this->member = User::factory()->create();
    EngagementMedal::query()->whereIn('key', ['game-on', 'voter', 'eternal-guru'])->update(['status' => EngagementMedal::ACTIVE]);
});

function castVotes(User $member, int $count): void
{
    foreach (range(1, $count) as $post) {
        engagementFact($member, EngagementSignal::VoteCast, EngagementSubject::post($post));
    }
}

it('tells a medal earned at once while Engagement is on, and keeps the medals given without a word for one summary', function () {
    allowEngagementOnSite();
    castVotes($this->member, 10);

    $notice = $this->member->notifications()->sole();

    expect($notice->type)->toBe(MedalEarnedNotification::class)
        ->and($notice->data['tier'])->toBe(1)
        ->and(EngagementMedalAward::query()->sole()->notified_at)->not->toBeNull();

    // Switched on: the members whose history earns it get it, and are told later, together.
    EngagementMedal::query()->where('key', 'first-impression')->update(['status' => EngagementMedal::DRAFT]);
    app(ManageMedalsAction::class)->activate(User::factory()->admin()->create(), EngagementMedal::query()->where('key', 'first-impression')->sole());

    expect(app(TellMedalSummariesAction::class)->handle(CarbonImmutable::now()))->toBe(0);

    $this->travel(TellMedalSummariesAction::SETTLE_MINUTES + 1)->minutes();

    expect(app(TellMedalSummariesAction::class)->handle(CarbonImmutable::now()))->toBe(1)
        ->and($this->member->notifications()->where('type', MedalsSummaryNotification::class)->sole())
        ->data->toMatchArray(['count' => 1, 'message_params' => ['count' => 1]])
        ->and(EngagementMedalAward::query()->whereNull('notified_at')->exists())->toBeFalse();
});

it('tells nothing while Engagement is off, then everything in one summary once it is on', function () {
    castVotes($this->member, 10);

    expect($this->member->notifications()->count())->toBe(0)
        ->and(app(TellMedalSummariesAction::class)->handle(CarbonImmutable::now()->addHour()))->toBe(0);

    allowEngagementOnSite();

    expect(app(TellMedalSummariesAction::class)->handle(CarbonImmutable::now()->addHour()))->toBe(1);
});

it('shows a member showcase on their profile, a hidden medal not earned as a silhouette', function () {
    allowEngagementOnSite();
    castVotes($this->member, 10);

    Livewire::test(ProfilePage::class, ['username' => $this->member->username])
        ->call('setTab', 'medals')
        ->assertSee('The Voter')
        ->assertSee('Bronze')
        ->assertSee('Hidden medal')
        ->assertDontSee('Eternal Guru')
        // Of Activity's medals switched on, The Voter alone.
        ->assertSee('1 of 1');
});

it('links a showcase medal only where the viewer may open its page', function () {
    allowEngagementOnSite();
    EngagementMedal::query()->where('key', 'eternal-guru')->update(['condition' => json_encode(['match' => 'all', 'rows' => [['signal' => 'vote.cast', 'count' => 'first', 'op' => 'gte', 'value' => 1, 'period' => ['type' => 'all']]]])]);
    castVotes($this->member, 1);
    $showcase = fn (?User $viewer) => collect(app(SiteMedals::class)->showcase($this->member, $viewer))->flatMap(fn (array $collection): array => $collection['medals'])->keyBy('key');

    expect($showcase($this->member)['eternal-guru']['linked'])->toBeTrue()
        ->and($showcase(User::factory()->create())['eternal-guru']['linked'])->toBeFalse()
        ->and($showcase(null)['voter']['linked'])->toBeTrue();
});

it('shows a medal moment at the highest tier one count gave, reading its tiers together', function () {
    allowEngagementOnSite();
    castVotes($this->member, 50);

    Livewire::actingAs($this->member)->test(EngagementMoment::class)
        ->assertSee('The Voter · Silver')
        ->call('seen');

    expect($this->member->unreadNotifications()->count())->toBe(0);
});

it('lists each member once among those who earned a medal recently, members only', function () {
    allowEngagementOnSite();
    castVotes($this->member, 50);
    $moderator = User::factory()->moderator()->create();
    EngagementMedalAward::query()->create(['user_id' => $moderator->id, 'medal_id' => EngagementMedal::query()->where('key', 'voter')->value('id'), 'tier' => 1, 'source' => 'manual', 'awarded_at' => now()]);

    $recent = Livewire::test(MedalPage::class, ['key' => 'voter'])->viewData('recent');

    expect($recent->pluck('user_id')->all())->toBe([$this->member->id]);
});

it('shows a medal page while Engagement is on, a hidden one only to who has it', function () {
    $this->get(route('medals.show', 'voter'))->assertNotFound();

    allowEngagementOnSite();
    castVotes($this->member, 10);

    Livewire::actingAs($this->member)->test(MedalPage::class, ['key' => 'voter'])
        ->assertSee('The Voter')
        ->assertSee('Cast 10 votes.')
        ->assertSee('Cast 5,000 votes.')
        ->assertSee('You earned it on')
        ->assertSee('@'.$this->member->username);

    $this->get(route('medals.show', 'eternal-guru'))->assertNotFound();
});

it('shows the medal a moment says, and reads its notice when closed', function () {
    allowEngagementOnSite();
    castVotes($this->member, 10);

    Livewire::actingAs($this->member)->test(EngagementMoment::class)
        ->assertSee('New medal!')
        ->assertSee('The Voter · Bronze')
        ->call('seen');

    expect($this->member->unreadNotifications()->count())->toBe(0);
});

it('shows the medals a member is closest to on their journey', function () {
    allowEngagementOnSite();
    castVotes($this->member, 12);

    // 12 votes: Silver at 50 is next for The Voter.
    Livewire::actingAs($this->member)->test(GuruJourneyPage::class)
        ->assertSee('Your next achievements')
        ->assertSee('The Voter · Silver')
        ->assertSee('12 of 50');
});
