<?php

use App\Actions\Engagement\BackfillEngagementFactsAction;
use App\Actions\Engagement\ClaimGuestEngagementFactsAction;
use App\Actions\Engagement\RunStreaksAction;
use App\Actions\Engagement\SaveStreakSettingsAction;
use App\Enums\EngagementSignal;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Filament\Pages\EngagementMedalPage;
use App\Filament\Pages\EngagementStreaksPage;
use App\Livewire\Account\GuruJourneyPage;
use App\Models\Comment;
use App\Models\EngagementFact;
use App\Models\EngagementMedal;
use App\Models\EngagementMedalAward;
use App\Models\EngagementSetting;
use App\Models\EngagementStreak;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Notifications\StreakAtRiskNotification;
use App\Support\Engagement\BackfillWriter;
use App\Support\Engagement\EngagementSubject;
use App\Support\Engagement\StreakSettings;
use App\Support\Notifications\NotificationMessage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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

it('names in the reminder what a day counts for, by the rules as they were that evening, in the language it is read in', function () {
    allowEngagementOnSite();
    StreakSettings::fromArray(['acts' => ['vote', 'comment']])->save();
    $this->member->notify(new StreakAtRiskNotification(4, '2026-12-10'));
    // Changed after it was told: the reminder keeps what it asked for that evening.
    StreakSettings::fromArray(['acts' => ['game']])->save();

    $notice = $this->member->notifications()->sole();

    expect(NotificationMessage::for($notice))->toBe('Your streak ends at midnight. To keep it, do at least one of these today: vote on a post, leave a comment. Days in a row: 4');

    app()->setLocale('ru');

    expect(NotificationMessage::for($notice))->toContain('хотя бы одно из этого: проголосуйте, напишите комментарий.');
});

it('names what a day counts for now in a reminder written before reminders named it', function () {
    StreakSettings::fromArray(['acts' => ['game']])->save();
    $this->member->notify(new StreakAtRiskNotification(4, '2026-12-10'));
    $notice = $this->member->notifications()->sole();
    $notice->forceFill(['data' => Arr::except($notice->data, 'acts')])->save();

    expect(NotificationMessage::for($notice->refresh()))->toContain('do at least one of these today: finish a game.')
        ->and($notice->data['message_params'])->toBe(['days' => 4]);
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

it('counts a day looked at after a later one, joining the runs either side of it, a freeze for the week they make together', function () {
    foreach (['2026-12-01', '2026-12-02', '2026-12-03'] as $index => $day) {
        voteOn($this->member, "{$day} 10:00:00", 10 + $index);
    }

    // The 4th's vote waits, looked at after the 5th to the 7th's: the streak starts again on the 5th meanwhile.
    foreach (['2026-12-05', '2026-12-06', '2026-12-07'] as $index => $day) {
        voteOn($this->member, "{$day} 10:00:00", 20 + $index);
    }

    expect(streakOf($this->member))->current->toBe(3)->freezes->toBe(0);

    voteOn($this->member, '2026-12-04 10:00:00', 30);

    expect(streakOf($this->member))->current->toBe(7)->best->toBe(7)->last_day->toBe('2026-12-07')->freezes->toBe(1)
        ->and(EngagementFact::query()->where('signal', 'streak.day')->where('subject', 'day:2026-12-04')->value('value'))->toBe(1);

    // Looked at again, it changes nothing, nor gives the week twice.
    engagementFact($this->member, EngagementSignal::RatingAnswered, EngagementSubject::of('post', 30, 'question', 1), '2026-12-04 11:00:00');

    expect(streakOf($this->member))->current->toBe(7)->freezes->toBe(1);
});

it('gives back the freeze a day took once an action of that day is looked at after all', function () {
    voteOn($this->member, '2026-12-08 10:00:00', 1);
    EngagementStreak::query()->whereKey($this->member->id)->update(['freezes' => 1]);
    voteOn($this->member, '2026-12-10 10:00:00', 2);

    expect(streakOf($this->member)->freezes)->toBe(0);

    // The 9th's vote, looked at late: the 9th was a day they acted on, not one a freeze kept.
    voteOn($this->member, '2026-12-09 22:00:00', 3);

    expect(streakOf($this->member))->current->toBe(3)->freezes->toBe(1)
        ->and(EngagementFact::query()->where('signal', 'day.frozen')->exists())->toBeFalse()
        ->and(EngagementFact::query()->where('signal', 'streak.day')->where('subject', 'day:2026-12-09')->value('value'))->toBe(1);
});

it('gives a freeze for each week a member coming back over days kept by freezes reaches', function () {
    StreakSettings::fromArray([...StreakSettings::current()->toArray(), 'most_freezes' => 10])->save();

    foreach (range(1, 6) as $day) {
        voteOn($this->member, sprintf('2026-12-%02d 10:00:00', $day), $day);
    }

    // Seven days missed, seven freezes held: back on the 14th, the 7th and the 14th both reached.
    EngagementStreak::query()->whereKey($this->member->id)->update(['freezes' => 7]);
    voteOn($this->member, '2026-12-14 10:00:00', 14);

    expect(streakOf($this->member))->current->toBe(14)->freezes->toBe(2);
});

it('keeps a claimed guest day after the account’s last over the days between by its freezes, as its own action would', function () {
    voteOn($this->member, '2026-12-08 10:00:00', 1);
    EngagementStreak::query()->whereKey($this->member->id)->update(['freezes' => 1]);
    $browser = browserHashOf('GuestBrowserToken00000000000000000000010');
    guestFact($browser, EngagementSignal::GameCompleted, EngagementSubject::of('attempt', 10), '2026-12-10 10:00:00');

    app(ClaimGuestEngagementFactsAction::class)->handle($this->member, $browser);

    expect(streakOf($this->member))->current->toBe(3)->freezes->toBe(0)->last_day->toBe('2026-12-10')
        ->and(EngagementFact::query()->where('signal', 'day.frozen')->sole()->subject)->toBe('day:2026-12-09');
});

it('brings in a streak day for every comment and post of the history, on the day it was sent', function () {
    $post = Post::factory()->create(['user_id' => $this->member->id, 'created_at' => '2026-12-05 10:00:00', 'published_at' => null]);
    Comment::factory()->create(['user_id' => $this->member->id, 'post_id' => $post->id, 'created_at' => '2026-12-06 10:00:00']);

    app(BackfillEngagementFactsAction::class)->handle(CarbonImmutable::parse('2026-12-10 12:00:00'), ['comments', 'posts']);

    expect(EngagementFact::query()->where('user_id', $this->member->id)->where('signal', 'streak.day')->orderBy('local_day')->pluck('local_day')->all())
        ->toBe(['2026-12-05', '2026-12-06']);
});

it('tells no member the streak ends when the week’s freezes came after it was read, and writes the notice with the day it is for', function () {
    allowEngagementOnSite();
    $evening = CarbonImmutable::parse('2026-12-10 20:30:00');
    voteOn($this->member, '2026-12-09 10:00:00', 1);
    $streak = streakOf($this->member);
    // Read as due, then given a freeze before it is told.
    EngagementStreak::query()->whereKey($this->member->id)->update(['freezes' => 1]);

    $member = $this->member->fresh();

    expect((fn () => $this->tell($streak, $member, $evening))->call(app(RunStreaksAction::class)))->toBeFalse()
        ->and($this->member->notifications()->exists())->toBeFalse();

    EngagementStreak::query()->whereKey($this->member->id)->update(['freezes' => 0]);

    expect(app(RunStreaksAction::class)->remind($evening))->toBe(1)
        ->and($this->member->notifications()->sole()->data)->toMatchArray(['day' => '2026-12-10', 'days' => 1]);
});

it('takes a reminder out of the bell once its midnight has passed, reminders on or off, never one told for today', function () {
    allowEngagementOnSite();
    $this->member->forceFill(['timezone' => 'America/Los_Angeles'])->save();
    $other = User::factory()->create();
    voteOn($this->member, '2026-12-09 10:00:00', 1);
    voteOn($other, '2026-12-09 10:00:00', 2);
    // Each told in their own evening of the 10th.
    app(RunStreaksAction::class)->remind(CarbonImmutable::parse('2026-12-10 20:30:00'));
    app(RunStreaksAction::class)->remind(CarbonImmutable::parse('2026-12-11 04:30:00'));

    expect($this->member->notifications()->count())->toBe(1)->and($other->notifications()->count())->toBe(1);

    // Reminders switched off since. At 07:00 UTC it is the 11th in UTC, still 23:00 on the 10th in Los Angeles.
    StreakSettings::fromArray([...StreakSettings::current()->toArray(), 'remind' => false])->save();

    expect(app(RunStreaksAction::class)->forgetPastReminders(CarbonImmutable::parse('2026-12-11 07:00:00')))->toBe(1)
        ->and($other->notifications()->count())->toBe(0)
        ->and($this->member->notifications()->count())->toBe(1);

    $this->artisan('engagement:streaks')->assertSuccessful();
});

it('gives a streak begun while the week’s freezes are given its week on the next run', function () {
    $other = User::factory()->create();
    EngagementStreak::query()->create(['user_id' => $other->id, 'current' => 1, 'best' => 1, 'last_day' => '2026-12-10', 'freezes' => 0]);
    // A first counted action lands as the week's freezes are being given: after they are added, before the week is marked.
    $begun = false;
    DB::listen(function ($query) use (&$begun): void {
        if (! $begun && preg_match('/freezes[`"]?\s*=\s*[`"]?freezes[`"]?\s*\+/', $query->sql) === 1) {
            $begun = true;
            EngagementStreak::query()->create(['user_id' => $this->member->id, 'current' => 1, 'best' => 1, 'last_day' => '2026-12-10', 'freezes' => 0]);
        }
    });

    app(RunStreaksAction::class)->giveWeeklyFreezes();

    expect($begun)->toBeTrue()
        ->and(streakOf($this->member)->freezes_week)->toBeNull()
        ->and(app(RunStreaksAction::class)->giveWeeklyFreezes())->toBe(1)
        ->and(streakOf($this->member)->freezes)->toBe(1);
});

it('counts a streak standing on a member’s own day, west of UTC still yesterday, and finds a medal’s streak row wherever it is', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-14 00:30:00'));
    $this->actingAs(User::factory()->admin()->create());
    // Still the 13th in Los Angeles: a streak whose last day was the 12th stands there, not in UTC.
    $west = User::factory()->create(['timezone' => 'America/Los_Angeles']);
    EngagementStreak::query()->create(['user_id' => $west->id, 'current' => 4, 'best' => 4, 'last_day' => '2026-12-12', 'freezes' => 0]);
    // A vote count first, the days in a row second.
    EngagementMedal::query()->where('key', 'getting-warm')->update(['condition' => json_encode(['match' => 'all', 'rows' => [
        ['signal' => 'vote.cast', 'count' => 'count', 'op' => 'gte', 'value' => 1, 'period' => ['type' => 'all']],
        ['signal' => 'streak.day', 'count' => 'streak', 'op' => 'gte', 'value' => 3, 'period' => ['type' => 'all']],
    ]])]);

    Livewire::test(EngagementStreaksPage::class)
        ->assertViewHas('onStreak', 1)
        ->assertViewHas('longest', 4)
        ->assertViewHas('milestones', fn (array $milestones): bool => collect($milestones)->contains(fn (array $medal): bool => $medal['days'] === '3'));
});

it('shows on the journey the freezes left once the days missed take theirs, and what counts for the streak', function () {
    allowEngagementOnSite();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00'));
    voteOn($this->member, '2026-12-08 10:00:00', 1);
    EngagementStreak::query()->whereKey($this->member->id)->update(['freezes' => 2]);

    // The 9th missed: one of the two is spoken for.
    Livewire::actingAs($this->member)->test(GuruJourneyPage::class)
        ->assertSee('Freezes: 1')
        ->assertSee('What counts: votes, comments, posts, finished games, finished duels');
});

it('refuses the streak rules from an administrator no longer one, and keeps them as they were', function () {
    $admin = User::factory()->admin()->create();
    $admin->forceFill(['role' => 'user'])->save();
    $before = StreakSettings::current()->toArray();

    expect(fn () => app(SaveStreakSettingsAction::class)->handle($admin, StreakSettings::fromArray([...$before, 'most_freezes' => 9])))
        ->toThrow(CannotManageEngagementException::class);

    Cache::flush();

    expect(StreakSettings::current()->toArray())->toBe($before);
});

it('shows a medal in tiers climbing the streak by its tiers’ days, not the value its row keeps', function () {
    $this->actingAs(User::factory()->admin()->create());
    $medal = EngagementMedal::query()->create([
        'key' => 'streak-tiers', 'name' => 'Streak tiers', 'type' => EngagementMedal::TIERS, 'status' => EngagementMedal::ACTIVE, 'xp' => 0,
        'condition' => ['match' => 'all', 'rows' => [['signal' => 'streak.day', 'count' => 'streak', 'op' => 'gte', 'value' => 1, 'period' => ['type' => 'all']]]],
    ]);

    foreach ([7, 14, 30] as $position => $threshold) {
        $medal->tiers()->create(['position' => $position + 1, 'threshold' => $threshold, 'xp' => 10]);
    }

    Livewire::test(EngagementStreaksPage::class)
        ->assertViewHas('milestones', fn (array $milestones): bool => collect($milestones)->contains(fn (array $row): bool => $row['name'] === 'Streak tiers' && $row['days'] === '7 · 14 · 30'));
});

it('gives back the freeze of a day the history shows a member acted on', function () {
    voteOn($this->member, '2026-12-08 10:00:00', 1);
    EngagementStreak::query()->whereKey($this->member->id)->update(['freezes' => 1]);
    voteOn($this->member, '2026-12-10 10:00:00', 2);

    expect(streakOf($this->member)->freezes)->toBe(0);

    // The history brings in a vote of the 9th, the day the freeze kept.
    $writer = new BackfillWriter;
    $writer->add($this->member->id, EngagementSignal::VoteCast, EngagementSubject::post(300), CarbonImmutable::parse('2026-12-09 10:00:00'));
    $writer->flush();

    expect(streakOf($this->member))->current->toBe(3)->freezes->toBe(1)
        ->and(EngagementFact::query()->where('signal', 'day.frozen')->exists())->toBeFalse();
});

it('makes a first streak from every day the history has, a claimed day older than its last taking its place', function () {
    // The history up to the 10th, and no streak row yet.
    $writer = new BackfillWriter;

    foreach (['2026-12-08', '2026-12-09', '2026-12-10'] as $index => $day) {
        $writer->add($this->member->id, EngagementSignal::VoteCast, EngagementSubject::post(400 + $index), CarbonImmutable::parse("{$day} 10:00:00"));
    }

    $writer->flush();
    $browser = browserHashOf('GuestBrowserToken00000000000000000000011');
    guestFact($browser, EngagementSignal::GameCompleted, EngagementSubject::of('attempt', 11), '2026-12-07 10:00:00');

    app(ClaimGuestEngagementFactsAction::class)->handle($this->member, $browser);

    expect(streakOf($this->member))->current->toBe(4)->best->toBe(4)->last_day->toBe('2026-12-10');
});

it('reads a streak medal’s days from a row that must be true, never one that must not', function () {
    $this->actingAs(User::factory()->admin()->create());
    EngagementMedal::query()->where('key', 'getting-warm')->update(['condition' => json_encode(['match' => 'all', 'rows' => [
        ['signal' => 'streak.day', 'count' => 'streak', 'op' => 'gte', 'value' => 7, 'period' => ['type' => 'all'], 'not' => true],
        ['signal' => 'streak.day', 'count' => 'streak', 'op' => 'gte', 'value' => 3, 'period' => ['type' => 'all']],
    ]])]);

    Livewire::test(EngagementStreaksPage::class)
        ->assertViewHas('milestones', fn (array $milestones): bool => collect($milestones)->contains(fn (array $row): bool => $row['href'] === EngagementMedalPage::getUrl(['medal' => 'getting-warm']) && $row['days'] === '3'));
});
