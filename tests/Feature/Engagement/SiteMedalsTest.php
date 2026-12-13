<?php

use App\Actions\Engagement\AwardMedalsAction;
use App\Actions\Engagement\ManageMedalsAction;
use App\Actions\Engagement\TellMedalSummariesAction;
use App\Enums\EngagementSignal;
use App\Jobs\Engagement\AwardMedalFromHistoryJob;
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
use Illuminate\Support\Facades\Bus;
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
        ->call('claim')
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
        ->call('claim')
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

it('never shows a draft, nor an archived medal but to who has it, on a profile or at its page', function () {
    allowEngagementOnSite();
    castVotes($this->member, 10);
    $voter = EngagementMedal::query()->where('key', 'voter')->sole();
    $stranger = User::factory()->create();

    // Archived: on its holder's profile, and its page theirs alone.
    $voter->update(['status' => EngagementMedal::ARCHIVED]);
    $shown = fn (User $owner): array => collect(app(SiteMedals::class)->showcase($owner))->flatMap(fn (array $collection): array => array_column($collection['medals'], 'key'))->all();

    expect($shown($this->member))->toContain('voter')
        ->and($shown($stranger))->not->toContain('voter')
        ->and(SiteMedals::visibleTo($voter->fresh(), $this->member))->toBeTrue()
        ->and(SiteMedals::visibleTo($voter->fresh(), $stranger))->toBeFalse()
        ->and(SiteMedals::visibleTo($voter->fresh(), null))->toBeFalse();

    // Back to a draft: nowhere, had or not.
    $voter->update(['status' => EngagementMedal::DRAFT]);

    expect($shown($this->member))->not->toContain('voter')
        ->and(SiteMedals::visibleTo($voter->fresh(), $this->member))->toBeFalse();
});

it('takes back a medal’s notice with it, and never says it in a moment', function () {
    allowEngagementOnSite();
    castVotes($this->member, 10);

    app(ManageMedalsAction::class)->revoke(User::factory()->admin()->create(), EngagementMedalAward::query()->sole(), 'Given by mistake.');

    $this->actingAs($this->member);

    expect($this->member->notifications()->where('type', MedalEarnedNotification::class)->exists())->toBeFalse();
    Livewire::test(EngagementMoment::class)->call('claim')->assertSet('kind', '');
});

it('counts the medals of a summary, not their tiers, and says every summary not read in one moment', function () {
    allowEngagementOnSite();
    $voter = EngagementMedal::query()->where('key', 'voter')->sole();
    // Bronze and Silver of one medal, given without a word.
    foreach ([1, 2] as $tier) {
        EngagementMedalAward::query()->create(['user_id' => $this->member->id, 'medal_id' => $voter->id, 'tier' => $tier, 'source' => EngagementMedalAward::FROM_HISTORY, 'awarded_at' => now()->subHour()]);
    }

    app(TellMedalSummariesAction::class)->handle(CarbonImmutable::now());

    expect($this->member->notifications()->sole()->data['count'])->toBe(1);

    EngagementMedalAward::query()->create(['user_id' => $this->member->id, 'medal_id' => EngagementMedal::query()->where('key', 'game-on')->value('id'), 'tier' => 0, 'source' => EngagementMedalAward::FROM_HISTORY, 'awarded_at' => now()->subHour()]);
    app(TellMedalSummariesAction::class)->handle(CarbonImmutable::now());
    $this->actingAs($this->member);

    Livewire::test(EngagementMoment::class)->assertSet('kind', '')
        ->call('claim')->assertSet('kind', 'medals')->assertSet('what.count', 2)->assertCount('notices', 2);

    expect($this->member->unreadNotifications()->count())->toBe(0);
});

it('gives quietly a medal a member’s facts earn while its history is still being read', function () {
    allowEngagementOnSite();
    $firstImpression = EngagementMedal::query()->where('key', 'first-impression')->sole();
    $firstImpression->update(['status' => EngagementMedal::DRAFT]);
    // A first vote, cast before the medal was switched on.
    castVotes($this->member, 1);
    Bus::fake();
    app(ManageMedalsAction::class)->activate(User::factory()->admin()->create(), $firstImpression);

    // Another medal's history, say, sends the member to be looked at before this one's run reaches them.
    expect(AwardMedalFromHistoryJob::running($firstImpression->id))->toBeTrue();

    app(AwardMedalsAction::class)->handle($this->member->fresh(), CarbonImmutable::now(), EngagementMedalAward::BY_RULE, $firstImpression->id);

    expect(EngagementMedalAward::query()->where('medal_id', $firstImpression->id)->pluck('source')->all())->toBe([EngagementMedalAward::FROM_HISTORY])
        ->and($this->member->notifications()->exists())->toBeFalse();
});
