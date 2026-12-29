<?php

use App\Actions\Push\PlanDailyPushesAction;
use App\Actions\Push\SendQueuedPushesAction;
use App\Enums\PushDeliveryStatus;
use App\Enums\PushKind;
use App\Livewire\Push\NotificationSettingsPage;
use App\Models\EngagementBoard;
use App\Models\EngagementBoardOvertake;
use App\Models\EngagementBoardScore;
use App\Models\ProjectSettings;
use App\Models\PushDelivery;
use App\Models\PushSubscription;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

/*
 * The "overtaken" push (docs/architecture/push.md, "The daily push"): a
 * member someone passed on a leaderboard since the start of their yesterday
 * is told by whom, on which board and where they stand now, once a pass,
 * ahead of every other kind — while Engagement is on the site and the pass
 * still holds.
 */

beforeEach(function () {
    bindFakeHostResolver(['fcm.googleapis.com' => ['142.250.74.42']]);
    Http::preventStrayRequests();
    ProjectSettings::query()->find(1) ?? ProjectSettings::factory()->create();
    allowEngagementOnSite();
    pushReady();

    $this->board = EngagementBoard::query()->create(['key' => 'weekly-points', 'name' => 'Weekly points', 'name_translations' => ['de' => 'Wochenpunkte'], 'measure' => 'points', 'period' => 'week', 'status' => 'active']);
    $this->period = $this->board->currentPeriod(CarbonImmutable::parse('2026-12-12 18:30', 'UTC'));
    $this->ann = User::factory()->create(['display_name' => 'Ann']);
    $this->bob = User::factory()->create(['display_name' => 'Bob']);
    // Away three days: a "come back" would be due too, and the pass goes first.
    $this->device = PushSubscription::factory()->create(['user_id' => $this->ann->id, 'timezone' => 'UTC', 'locale' => 'en', 'last_seen_at' => CarbonImmutable::parse('2026-12-09 10:00', 'UTC')]);
});

/** Ann's and Bob's scores on the board's running period, and Bob's pass of Ann at this moment. */
function overtakenOn(EngagementBoard $board, string $period, User $ann, User $bob, int $annScore, int $bobScore, string $at): void
{
    EngagementBoardScore::query()->updateOrCreate(['board_id' => $board->id, 'period' => $period, 'user_id' => $ann->id], ['score' => $annScore]);
    EngagementBoardScore::query()->updateOrCreate(['board_id' => $board->id, 'period' => $period, 'user_id' => $bob->id], ['score' => $bobScore]);
    EngagementBoardOvertake::query()->create(['board_id' => $board->id, 'period' => $period, 'user_id' => $ann->id, 'by_user_id' => $bob->id, 'day' => CarbonImmutable::parse($at, 'UTC')->toDateString(), 'at' => CarbonImmutable::parse($at, 'UTC')]);
}

it('tells a member who passed them, on which board and where they stand, ahead of any other kind, and opens the board', function () {
    overtakenOn($this->board, $this->period, $this->ann, $this->bob, 10, 20, '2026-12-12 09:00');

    expect(planDailyPushesAt('2026-12-12 18:30'))->toBe(1);

    $push = PushDelivery::query()->sole();

    expect($push->kind)->toBe(PushKind::Overtaken)
        ->and($push->title)->toBe('Bob passed you on the “Weekly points” leaderboard')
        ->and($push->body)->toBe('You’re #2 now. Ready to take your place back?')
        ->and($push->url)->toBe('/boards/weekly-points')
        ->and($push->subject)->toBe('overtaken:'.$this->board->id.':'.$this->bob->id.':2026-12-12');
});

it('names the board in the device\'s language', function () {
    $this->device->forceFill(['locale' => 'de'])->save();
    overtakenOn($this->board, $this->period, $this->ann, $this->bob, 10, 20, '2026-12-12 09:00');

    planDailyPushesAt('2026-12-12 18:30');

    expect(PushDelivery::query()->sole()->title)->toBe('Bob hat Sie in der Rangliste „Wochenpunkte“ überholt');
});

it('tells a pass once, and a new pass by the same rival another day again', function () {
    // Still inside the next evening's window: only what was told keeps it from being told again.
    overtakenOn($this->board, $this->period, $this->ann, $this->bob, 10, 20, '2026-12-12 09:00');

    $told = fn (): array => PushDelivery::query()->where('kind', PushKind::Overtaken->value)->orderBy('id')->pluck('subject')->all();

    planDailyPushesAt('2026-12-12 18:30');
    // The next evening something else may go, never the same pass again.
    planDailyPushesAt('2026-12-13 18:30');

    expect($told())->toBe(['overtaken:'.$this->board->id.':'.$this->bob->id.':2026-12-12']);

    // A new week by then: the pass is on the board's period running that day.
    overtakenOn($this->board, $this->board->currentPeriod(CarbonImmutable::parse('2026-12-14 18:30', 'UTC')), $this->ann, $this->bob, 15, 25, '2026-12-14 09:00');
    planDailyPushesAt('2026-12-14 18:30');

    expect($told())->toBe(['overtaken:'.$this->board->id.':'.$this->bob->id.':2026-12-12', 'overtaken:'.$this->board->id.':'.$this->bob->id.':2026-12-14']);
});

it('tells nothing of a pass that no longer holds, one older than yesterday, or one while Engagement is off', function (string $case) {
    match ($case) {
        'won back' => overtakenOn($this->board, $this->period, $this->ann, $this->bob, 30, 20, '2026-12-12 09:00'),
        // Read by the batch, which looks two days back, but before the start of their yesterday.
        'too old' => overtakenOn($this->board, $this->period, $this->ann, $this->bob, 10, 20, '2026-12-10 20:00'),
        'engagement off' => [overtakenOn($this->board, $this->period, $this->ann, $this->bob, 10, 20, '2026-12-12 09:00'), allowEngagementOnSite(false)],
    };

    planDailyPushesAt('2026-12-12 18:30');

    expect(PushDelivery::query()->where('kind', PushKind::Overtaken->value)->exists())->toBeFalse();
})->with(['won back', 'too old', 'engagement off']);

it('cancels a queued pass once Engagement is switched off before it goes', function () {
    Http::fake();
    overtakenOn($this->board, $this->period, $this->ann, $this->bob, 10, 20, '2026-12-12 09:00');
    planDailyPushesAt('2026-12-12 18:30');
    allowEngagementOnSite(false);
    $this->travelTo(CarbonImmutable::parse('2026-12-12 19:00', 'UTC'));

    app(SendQueuedPushesAction::class)->handle();

    expect(PushDelivery::query()->sole()->status)->toBe(PushDeliveryStatus::Cancelled);
    Http::assertNothingSent();
});

it('offers leaderboards among the kinds to a member while Engagement is on, and to nobody else', function () {
    $kinds = fn (): array => Livewire::test(NotificationSettingsPage::class)->viewData('kinds');

    expect($kinds())->not->toContain(PushKind::Overtaken);

    $this->actingAs($this->ann);

    expect($kinds())->toContain(PushKind::Overtaken);

    allowEngagementOnSite(false);

    expect($kinds())->not->toContain(PushKind::Overtaken);
});

it('tells the next evening of a pass made in the hour between planning and sending', function () {
    $carol = User::factory()->create(['display_name' => 'Carol']);
    overtakenOn($this->board, $this->period, $this->ann, $this->bob, 10, 20, '2026-12-12 09:00');
    planDailyPushesAt('2026-12-12 18:30');
    // Carol passes Ann at 18:45, after this evening's push was planned and before it is due.
    EngagementBoardScore::query()->create(['board_id' => $this->board->id, 'period' => $this->period, 'user_id' => $carol->id, 'score' => 15]);
    EngagementBoardOvertake::query()->create(['board_id' => $this->board->id, 'period' => $this->period, 'user_id' => $this->ann->id, 'by_user_id' => $carol->id, 'day' => '2026-12-12', 'at' => CarbonImmutable::parse('2026-12-12 18:45', 'UTC')]);

    planDailyPushesAt('2026-12-13 18:30');

    expect(PushDelivery::query()->where('kind', PushKind::Overtaken->value)->orderBy('id')->pluck('title')->all())
        ->toBe(['Bob passed you on the “Weekly points” leaderboard', 'Carol passed you on the “Weekly points” leaderboard']);
});

it('cancels a queued pass that no longer holds when it goes, or a device that is no longer its member\'s', function (string $case) {
    Http::fake();
    overtakenOn($this->board, $this->period, $this->ann, $this->bob, 10, 20, '2026-12-12 09:00');
    planDailyPushesAt('2026-12-12 18:30');

    match ($case) {
        'won back' => EngagementBoardScore::query()->where('user_id', $this->ann->id)->update(['score' => 30]),
        'board archived' => $this->board->forceFill(['status' => 'archived'])->save(),
        'signed out' => $this->device->forceFill(['user_id' => null])->save(),
    };

    $this->travelTo(CarbonImmutable::parse('2026-12-12 19:00', 'UTC'));
    app(SendQueuedPushesAction::class)->handle();

    expect(PushDelivery::query()->sole()->status)->toBe(PushDeliveryStatus::Cancelled);
    Http::assertNothingSent();
})->with(['won back', 'board archived', 'signed out']);

it('knows what a member was told by the account, not by a browser another account shared, nor by the device it went to', function () {
    $dan = User::factory()->create(['display_name' => 'Dan']);
    overtakenOn($this->board, $this->period, $this->ann, $this->bob, 10, 20, '2026-12-12 09:00');
    planDailyPushesAt('2026-12-12 18:30');

    // Ann's phone is replaced: the pass she was told of is still told, on the new phone too.
    $this->device->forceFill(['gone_at' => CarbonImmutable::parse('2026-12-13 08:00', 'UTC')])->save();
    PushSubscription::factory()->create(['user_id' => $this->ann->id, 'timezone' => 'UTC', 'locale' => 'en', 'last_seen_at' => CarbonImmutable::parse('2026-12-13 09:00', 'UTC')]);
    // Her old browser now belongs to Dan, passed at 18:00 yesterday, before Ann's push was planned there.
    $shared = PushSubscription::factory()->create(['user_id' => $dan->id, 'timezone' => 'UTC', 'locale' => 'en', 'last_seen_at' => CarbonImmutable::parse('2026-12-13 09:00', 'UTC')]);
    PushDelivery::query()->update(['subscription_id' => $shared->id]);
    overtakenOn($this->board, $this->period, $dan, $this->bob, 12, 20, '2026-12-12 18:00');

    planDailyPushesAt('2026-12-13 18:30');

    expect(PushDelivery::query()->where('kind', PushKind::Overtaken->value)->orderBy('id')->get(['person_key', 'title'])->map(fn (PushDelivery $push): string => $push->person_key.' '.$push->title)->all())
        ->toBe(['u:'.$this->ann->id.' Bob passed you on the “Weekly points” leaderboard', 'u:'.$dan->id.' Bob passed you on the “Weekly points” leaderboard']);
});

it('tells the next evening of a pass the board\'s count wrote while that evening\'s planning ran, stamped a moment before it', function () {
    planDailyPushesAt('2026-12-12 18:30');
    // Committed after the planning read the boards, stamped five minutes before it.
    overtakenOn($this->board, $this->period, $this->ann, $this->bob, 10, 20, '2026-12-12 18:25');

    planDailyPushesAt('2026-12-13 18:30');

    expect(PushDelivery::query()->where('kind', PushKind::Overtaken->value)->pluck('subject')->all())
        ->toBe(['overtaken:'.$this->board->id.':'.$this->bob->id.':2026-12-12']);
});

it('tells the member their place as it stands when the push goes', function () {
    Http::fake(['https://fcm.googleapis.com/*' => Http::response('', 201)]);
    overtakenOn($this->board, $this->period, $this->ann, $this->bob, 10, 20, '2026-12-12 09:00');
    planDailyPushesAt('2026-12-12 18:30');

    expect(PushDelivery::query()->sole()->body)->toBe('You’re #2 now. Ready to take your place back?');

    // Another member goes ahead of her before 19:00.
    EngagementBoardScore::query()->create(['board_id' => $this->board->id, 'period' => $this->period, 'user_id' => User::factory()->create()->id, 'score' => 30]);
    $this->travelTo(CarbonImmutable::parse('2026-12-12 19:00', 'UTC'));
    app(SendQueuedPushesAction::class)->handle();

    expect(PushDelivery::query()->sole())
        ->status->toBe(PushDeliveryStatus::Sent)
        ->body->toBe('You’re #3 now. Ready to take your place back?');
});

it('writes the member\'s place as the device\'s language writes a number, whatever language the planning runs in', function () {
    app()->setLocale('en');
    $pass = ['by_name' => 'Bob', 'by_username' => 'bob', 'name' => 'Weekly points', 'name_translations' => [], 'place' => 1234];

    expect(PlanDailyPushesAction::overtakenFill($pass, 'de')['{place}'])->toBe('1.234')
        ->and(PlanDailyPushesAction::overtakenFill($pass, 'ru')['{place}'])->toBe("1\u{a0}234")
        ->and(PlanDailyPushesAction::overtakenFill($pass, 'en')['{place}'])->toBe('1,234');
});

it('cancels a pass whose board moved on to a new period before it went', function () {
    Http::fake();
    // Evening in New York is past midnight in UTC, where a weekly board's week ends.
    $this->device->forceFill(['timezone' => 'America/New_York'])->save();
    $sunday = $this->board->currentPeriod(CarbonImmutable::parse('2026-12-13 12:00', 'UTC'));
    overtakenOn($this->board, $sunday, $this->ann, $this->bob, 10, 20, '2026-12-13 15:00');
    planDailyPushesAt('2026-12-13 23:30');

    expect(PushDelivery::query()->sole()->kind)->toBe(PushKind::Overtaken);

    $this->travelTo(CarbonImmutable::parse('2026-12-14 00:00', 'UTC'));
    app(SendQueuedPushesAction::class)->handle();

    expect(PushDelivery::query()->sole()->status)->toBe(PushDeliveryStatus::Cancelled);
    Http::assertNothingSent();
});
