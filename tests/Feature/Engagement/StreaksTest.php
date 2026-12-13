<?php

use App\Actions\Engagement\ClaimGuestEngagementFactsAction;
use App\Actions\Engagement\RunStreaksAction;
use App\Enums\EngagementSignal;
use App\Filament\Pages\EngagementStreaksPage;
use App\Livewire\Account\GuruJourneyPage;
use App\Models\EngagementFact;
use App\Models\EngagementMedal;
use App\Models\EngagementMedalAward;
use App\Models\EngagementSetting;
use App\Models\EngagementStreak;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Notifications\StreakAtRiskNotification;
use App\Support\Engagement\BackfillWriter;
use App\Support\Engagement\EngagementSubject;
use App\Support\Engagement\StreakSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

/*
 * Streaks (docs/architecture/engagement.md, "Streaks"): the days in a row a
 * member did a counted thing on, kept over a missed day by a freeze, broken
 * past them; the week's freezes, the evening reminder, the Loyalty medals a
 * streak earns, and the rules an administrator sets.
 */
beforeEach(function () {
    ProjectSettings::factory()->create();
    $this->member = User::factory()->create();
});

function voteOn(User $member, string $at, int $post): void
{
    engagementFact($member, EngagementSignal::VoteCast, EngagementSubject::post($post), $at);
}

function streakOf(User $member): EngagementStreak
{
    return EngagementStreak::query()->findOrFail($member->id);
}

it('counts a day once, the days in a row building the streak and its best', function () {
    voteOn($this->member, '2026-12-08 10:00:00', 1);
    voteOn($this->member, '2026-12-08 11:00:00', 2);
    voteOn($this->member, '2026-12-09 10:00:00', 3);
    voteOn($this->member, '2026-12-10 10:00:00', 4);

    expect(streakOf($this->member))->current->toBe(3)->best->toBe(3)->last_day->toBe('2026-12-10')
        ->and(EngagementFact::query()->where('signal', 'streak.day')->count())->toBe(3);
});

it('keeps a streak over a missed day with a freeze, and starts it again past the freezes held', function () {
    voteOn($this->member, '2026-12-08 10:00:00', 1);
    EngagementStreak::query()->whereKey($this->member->id)->update(['freezes' => 1]);

    // The 9th missed: a freeze keeps it.
    voteOn($this->member, '2026-12-10 10:00:00', 2);

    expect(streakOf($this->member))->current->toBe(3)->freezes->toBe(0)
        ->and(EngagementFact::query()->where('signal', 'day.frozen')->sole()->subject)->toBe('day:2026-12-09');

    // Two missed, no freeze left: it starts again, its best kept.
    voteOn($this->member, '2026-12-13 10:00:00', 3);

    expect(streakOf($this->member))->current->toBe(1)->best->toBe(3);
});

it('makes a member’s streak from the days the history brought in, as they next act — the days its rules count only', function () {
    $writer = new BackfillWriter;

    foreach (['2026-12-06', '2026-12-07', '2026-12-08'] as $index => $day) {
        $writer->add($this->member->id, EngagementSignal::VoteCast, EngagementSubject::post(100 + $index), CarbonImmutable::parse("{$day} 10:00:00"));
        $writer->add($this->member->id, EngagementSignal::DayActive, EngagementSubject::theDay(), CarbonImmutable::parse("{$day} 10:00:00"));
    }

    // A day the site was only opened: no streak day while opening it does not count.
    $writer->add($this->member->id, EngagementSignal::DayActive, EngagementSubject::theDay(), CarbonImmutable::parse('2026-12-04 10:00:00'));
    $writer->flush();
    voteOn($this->member, '2026-12-09 10:00:00', 1);

    expect(EngagementFact::query()->where('signal', 'streak.day')->count())->toBe(4)
        ->and(streakOf($this->member))->current->toBe(4)->best->toBe(4);
});

it('reads a streak already kept again from a history brought in after it, and from a guest’s days claimed', function () {
    // The site live before the history: a vote today makes the row.
    voteOn($this->member, '2026-12-10 10:00:00', 1);

    expect(streakOf($this->member))->current->toBe(1);

    $writer = new BackfillWriter;

    foreach (['2026-12-06', '2026-12-07', '2026-12-09'] as $index => $day) {
        $writer->add($this->member->id, EngagementSignal::VoteCast, EngagementSubject::post(200 + $index), CarbonImmutable::parse("{$day} 10:00:00"));
    }

    $writer->flush();

    // The 9th and 10th in a row; the 6th and 7th the best before them.
    expect(streakOf($this->member))->current->toBe(2)->best->toBe(2)->last_day->toBe('2026-12-10');

    // A game on the 8th as a guest, claimed: the gap filled, five days in a row.
    $browser = browserHashOf('GuestBrowserToken00000000000000000000009');
    guestFact($browser, EngagementSignal::GameCompleted, EngagementSubject::of('attempt', 9), '2026-12-08 10:00:00');
    app(ClaimGuestEngagementFactsAction::class)->handle($this->member, $browser);

    expect(streakOf($this->member))->current->toBe(5)->best->toBe(5)->last_day->toBe('2026-12-10');
});

it('counts the days a guest played on for the account that claims them', function () {
    $browser = browserHashOf('GuestBrowserToken00000000000000000000001');
    guestFact($browser, EngagementSignal::GameCompleted, EngagementSubject::of('attempt', 1), '2026-12-09 10:00:00');
    guestFact($browser, EngagementSignal::GameCompleted, EngagementSubject::of('attempt', 2), '2026-12-10 10:00:00');

    app(ClaimGuestEngagementFactsAction::class)->handle($this->member, $browser);

    expect(streakOf($this->member))->current->toBe(2)->last_day->toBe('2026-12-10');
});

it('counts the acts a day counts for at first while no rules are saved', function () {
    EngagementSetting::query()->whereKey('streaks')->delete();
    Cache::flush();

    expect(StreakSettings::current()->acts)->toBe(StreakSettings::COUNTED_FIRST);
});

it('counts only the acts the rules count, from the moment they are saved', function () {
    engagementFact($this->member, EngagementSignal::SiteOpened, EngagementSubject::theDay(), '2026-12-08 10:00:00');

    expect(EngagementStreak::query()->find($this->member->id))->toBeNull();

    StreakSettings::fromArray([...StreakSettings::current()->toArray(), 'acts' => ['visit']])->save();
    engagementFact($this->member, EngagementSignal::SiteOpened, EngagementSubject::theDay(), '2026-12-09 10:00:00');

    expect(streakOf($this->member)->current)->toBe(1);
});

it('gives a freeze for each week kept, and the week freezes each Monday, up to the most a member holds', function () {
    foreach (range(1, 7) as $day) {
        voteOn($this->member, sprintf('2026-12-%02d 10:00:00', $day), $day);
    }

    expect(streakOf($this->member)->freezes)->toBe(1);

    expect(app(RunStreaksAction::class)->giveWeeklyFreezes())->toBe(1)
        ->and(streakOf($this->member)->freezes)->toBe(2)
        // Two is the most a member holds.
        ->and(app(RunStreaksAction::class)->giveWeeklyFreezes())->toBe(0);
});

it('never takes freezes away for a week kept, from a member holding more than the most since lowered', function () {
    foreach (range(1, 6) as $day) {
        voteOn($this->member, sprintf('2026-12-%02d 10:00:00', $day), $day);
    }

    EngagementStreak::query()->whereKey($this->member->id)->update(['freezes' => 5]);
    voteOn($this->member, '2026-12-07 10:00:00', 7);

    expect(streakOf($this->member)->freezes)->toBe(5);
});

it('gives each member the week’s freezes once, filling to the most a member holds', function () {
    StreakSettings::fromArray([...StreakSettings::current()->toArray(), 'free_each_week' => 2, 'most_freezes' => 5])->save();
    $held = [2 => User::factory()->create(), 4 => User::factory()->create(), 5 => User::factory()->create()];

    foreach ($held as $freezes => $member) {
        EngagementStreak::query()->create(['user_id' => $member->id, 'current' => 1, 'best' => 1, 'last_day' => '2026-12-10', 'freezes' => $freezes]);
    }

    expect(app(RunStreaksAction::class)->giveWeeklyFreezes())->toBe(2)
        ->and(EngagementStreak::query()->orderBy('user_id')->pluck('freezes')->all())->toBe([4, 5, 5]);

    // Spent meanwhile, then asked again the same week — a second scheduler, a run by hand: nothing more.
    EngagementStreak::query()->update(['freezes' => 0]);

    expect(app(RunStreaksAction::class)->giveWeeklyFreezes())->toBe(0)
        ->and(EngagementStreak::query()->pluck('freezes')->unique()->all())->toBe([0])
        // The next week's first run gives them again.
        ->and(app(RunStreaksAction::class)->giveWeeklyFreezes(CarbonImmutable::now()->addWeek()))->toBe(3);
});

it('counts the streaks standing today on Engagement → Streaks as a member’s journey reads one, and refuses rules of no act', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00'));
    $this->actingAs(User::factory()->admin()->create());
    // Today, yesterday; two days ago with no freeze, broken; four days ago kept by three freezes.
    foreach ([['2026-12-10', 0, 3], ['2026-12-09', 0, 9], ['2026-12-08', 0, 20], ['2026-12-06', 3, 6]] as [$day, $freezes, $current]) {
        EngagementStreak::query()->create(['user_id' => User::factory()->create()->id, 'current' => $current, 'best' => $current, 'last_day' => $day, 'freezes' => $freezes]);
    }

    Livewire::test(EngagementStreaksPage::class)
        ->assertViewHas('onStreak', 3)
        ->assertViewHas('longest', 9)
        ->set('data.acts', ['bogus' => true])
        ->dispatch('save-engagement-streaks')
        ->assertHasErrors(['data.acts']);
});

it('reminds a member kept by a freeze on the day their last one runs out, not while freezes still cover today', function () {
    allowEngagementOnSite();
    $evening = CarbonImmutable::parse('2026-12-10 20:30:00');
    voteOn($this->member, '2026-12-08 10:00:00', 1);
    EngagementStreak::query()->whereKey($this->member->id)->update(['freezes' => 1]);
    $other = User::factory()->create();
    voteOn($other, '2026-12-09 10:00:00', 2);
    EngagementStreak::query()->whereKey($other->id)->update(['freezes' => 1]);

    expect(app(RunStreaksAction::class)->remind($evening))->toBe(1)
        ->and($this->member->notifications()->count())->toBe(1)
        ->and($other->notifications()->count())->toBe(0);
});

it('reminds a member in their evening of a streak that counted yesterday, once, while Engagement is on', function () {
    $this->member->forceFill(['timezone' => 'Asia/Tokyo'])->save();
    voteOn($this->member, '2026-12-09 03:00:00', 1);
    $evening = CarbonImmutable::parse('2026-12-10 11:05:00'); // 20:05 in Tokyo

    expect(app(RunStreaksAction::class)->remind($evening))->toBe(0);

    allowEngagementOnSite();

    expect(app(RunStreaksAction::class)->remind(CarbonImmutable::parse('2026-12-10 10:00:00')))->toBe(0)
        ->and(app(RunStreaksAction::class)->remind($evening))->toBe(1)
        ->and(app(RunStreaksAction::class)->remind($evening->addMinutes(15)))->toBe(0)
        ->and($this->member->notifications()->sole()->type)->toBe(StreakAtRiskNotification::class);
});

it('earns the Loyalty medals by the streak, a day a freeze kept counting', function () {
    EngagementMedal::query()->where('key', 'getting-warm')->update(['status' => EngagementMedal::ACTIVE]);
    voteOn($this->member, '2026-12-08 10:00:00', 1);
    EngagementStreak::query()->whereKey($this->member->id)->update(['freezes' => 1]);
    voteOn($this->member, '2026-12-10 10:00:00', 2);

    expect(EngagementMedalAward::query()->where('user_id', $this->member->id)->exists())->toBeTrue();
});

it('shows the streak on the journey', function () {
    allowEngagementOnSite();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00'));
    voteOn($this->member, '2026-12-09 10:00:00', 1);
    voteOn($this->member, '2026-12-10 10:00:00', 2);

    Livewire::actingAs($this->member)->test(GuruJourneyPage::class)
        ->assertSee('Days in a row: 2')
        ->assertSee('Best: 2');
});

it('saves the streak rules from Engagement, never a day that counts for nothing', function () {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(EngagementStreaksPage::class)
        ->set('data.acts.visit', true)
        ->set('data.most_freezes', 3)
        ->set('data.remind_at', '21:00')
        ->dispatch('save-engagement-streaks')
        ->assertHasNoErrors();

    expect(StreakSettings::current())->acts->toContain('visit')->mostFreezes->toBe(3)->remindAt->toBe('21:00');

    $page = Livewire::test(EngagementStreaksPage::class);

    foreach (array_keys(StreakSettings::ACTS) as $act) {
        $page->set("data.acts.{$act}", false);
    }

    $page->dispatch('save-engagement-streaks')->assertHasErrors(['data.acts']);
});
