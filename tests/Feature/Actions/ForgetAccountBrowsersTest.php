<?php

use App\Actions\Analytics\RefreshAnalyticsMomentsAction;
use App\Actions\Profile\AnonymizeUserAccountAction;
use App\Enums\GameAudience;
use App\Enums\GameEventType;
use App\Models\AccountAttribution;
use App\Models\AccountBrowser;
use App\Models\AnalyticsGamePid;
use App\Models\AnalyticsMoment;
use App\Models\AnalyticsPerson;
use App\Models\AnalyticsPid;
use App\Models\AnalyticsVisit;
use App\Models\GameAssignment;
use App\Models\GameAttempt;
use App\Models\GameEvent;
use App\Models\GameTrafficPeriod;
use App\Models\PushSubscription;
use App\Models\TrafficVisit;
use App\Models\User;
use App\Queries\Games\GameMetricsQuery;
use App\Support\Analytics\AnalyticsVisitRow;
use App\Support\Games\Analytics\GameMetricsScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/*
 * A deleted account's browsers keep their visitor cookie, and games, the
 * traffic tracker and Analytics keep its hash. Deleting the account gives
 * each of those browsers a new hash everywhere it is stored: nothing ties the
 * cookie to the history any more, and every count reads as it did.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00'));
});

/**
 * A browser's game: an assignment it holds, an attempt with an event, and a
 * share it clicked outside any attempt — each carrying the browser's hash.
 *
 * @return array{assignment: GameAssignment, attempt: GameAttempt}
 */
function browserPlayed(string $hash, ?User $claimedBy = null): array
{
    $attempt = GameAttempt::factory()->completed()->create(['visitor_hash' => $hash, 'user_id' => $claimedBy?->id, 'started_at' => '2026-11-15 10:00:00']);
    $assignment = GameAssignment::query()->forceCreate([
        'game_id' => $attempt->game_id, 'audience' => GameAudience::Anonymous, 'visitor_hash' => $hash, 'active_key' => 'v:'.$hash,
        'version_id' => $attempt->version_id, 'period_id' => GameTrafficPeriod::factory()->create(['game_id' => $attempt->game_id])->id,
        'assigned_at' => '2026-11-15 10:00:00', 'last_seen_at' => '2026-11-15 10:00:00',
    ]);
    $attempt->forceFill(['assignment_id' => $assignment->id])->save();

    foreach ([[GameEventType::View, null], [GameEventType::Started, $attempt->id], [GameEventType::ShareClicked, null]] as [$type, $attemptId]) {
        (new GameEvent)->forceFill([
            'game_id' => $attempt->game_id, 'version_id' => $attempt->version_id, 'attempt_id' => $attemptId,
            'assignment_id' => $type === GameEventType::ShareClicked ? null : $assignment->id,
            'audience' => GameAudience::Anonymous, 'user_id' => $attemptId !== null ? $claimedBy?->id : null,
            'visitor_hash' => $hash, 'type' => $type, 'occurred_at' => '2026-11-15 10:00:00',
        ])->save();
    }

    return ['assignment' => $assignment, 'attempt' => $attempt];
}

/** Every row anywhere that still names this browser hash, by table. */
function rowsNamingBrowser(string $hash): array
{
    $key = AnalyticsVisitRow::key($hash);

    return array_filter([
        'game_attempts' => GameAttempt::query()->where('visitor_hash', $hash)->count(),
        'game_events' => GameEvent::query()->where('visitor_hash', $hash)->count(),
        'game_assignments' => GameAssignment::query()->where('visitor_hash', $hash)->orWhere('active_key', 'v:'.$hash)->count(),
        'traffic_visits' => TrafficVisit::query()->where('visitor_hash', $hash)->count(),
        'analytics_visits' => AnalyticsVisit::query()->where('visitor_hash', $hash)->orWhere('visitor_key', $key)->count(),
        'analytics_pids' => AnalyticsPid::query()->whereKey($key)->count(),
        'analytics_moments' => AnalyticsMoment::query()->where('person_key', $key)->count(),
        'analytics_people' => AnalyticsPerson::query()->whereKey($key)->count(),
        'analytics_game_pids' => AnalyticsGamePid::query()->whereKey($hash)->count(),
        'account_browsers' => AccountBrowser::query()->where('visitor_hash', $hash)->count(),
        'account_attributions' => AccountAttribution::query()->where('visitor_hash', $hash)->orWhere('person_key', $key)->count(),
        'push_subscriptions' => PushSubscription::query()->where('visitor_hash', $hash)->count(),
    ]);
}

it('gives a deleted account\'s browser a new hash everywhere, the same one in every table, and leaves other browsers alone', function () {
    $member = User::factory()->create();
    $hash = hash('sha256', 'members-browser');
    $other = hash('sha256', 'someone-elses-browser');

    $played = browserPlayed($hash, claimedBy: $member);
    browserPlayed($other);
    analyticsVisit('members-browser', ['game_id' => $played['attempt']->game_id]);
    analyticsVisit('someone-elses-browser', ['game_id' => $played['attempt']->game_id]);
    AccountBrowser::factory()->create(['user_id' => $member->id, 'visitor_hash' => $hash]);
    AccountAttribution::factory()->confirmed()->create(['user_id' => $member->id, 'visitor_hash' => $hash]);
    AnalyticsGamePid::query()->insert([['visitor_hash' => $hash, 'pid' => 7], ['visitor_hash' => $other, 'pid' => 8]]);
    fillAnalyticsRollup();
    app(RefreshAnalyticsMomentsAction::class)->handle('2026-11-15');
    expect(rowsNamingBrowser($hash))->toHaveKey('analytics_moments');
    // The browser's guest subscription, not the account's: kept, without the browser.
    $guestDevice = PushSubscription::factory()->create(['visitor_hash' => $hash]);
    PushSubscription::factory()->create(['visitor_hash' => $other]);

    $otherRows = rowsNamingBrowser($other);
    $pid = AnalyticsPid::query()->whereKey(AnalyticsVisitRow::key($hash))->value('pid');
    $firstDay = AnalyticsPerson::query()->whereKey(AnalyticsVisitRow::key($hash))->value('first_day');

    app(AnonymizeUserAccountAction::class)->execute($member);

    expect(rowsNamingBrowser($hash))->toBe([])
        ->and(rowsNamingBrowser($other))->toBe($otherRows);

    expect($guestDevice->refresh()->visitor_hash)->toBeNull()
        ->and($guestDevice->gone_at)->toBeNull();

    // One new hash, carried by every row the old one was.
    $new = (string) TrafficVisit::query()->where('visitor_hash', '!=', $other)->value('visitor_hash');
    $newKey = AnalyticsVisitRow::key($new);

    expect($new)->toMatch('/^[0-9a-f]{64}$/')
        ->and(GameAttempt::query()->whereKey($played['attempt']->id)->value('visitor_hash'))->toBe($new)
        ->and(GameEvent::query()->where('visitor_hash', $new)->count())->toBe(3)
        ->and($played['assignment']->fresh()->only(['visitor_hash', 'active_key']))->toBe(['visitor_hash' => $new, 'active_key' => 'v:'.$new])
        ->and(AnalyticsVisit::query()->where('visitor_key', $newKey)->value('visitor_hash'))->toBe($new)
        ->and(AnalyticsPid::query()->whereKey($newKey)->value('pid'))->toBe($pid, 'the person keeps their number in the precomputed cells')
        ->and(AnalyticsPerson::query()->whereKey($newKey)->value('first_day'))->toBe($firstDay)
        ->and(AnalyticsGamePid::query()->whereKey($new)->value('pid'))->toBe(7);
});

it('changes no count a game\'s Analytics shows', function () {
    $member = User::factory()->create();
    $played = browserPlayed(hash('sha256', 'members-browser'), claimedBy: $member);
    $gameId = (int) $played['attempt']->game_id;
    foreach (['a', 'b'] as $guest) {
        $attempt = GameAttempt::factory()->completed()->create(['version_id' => $played['attempt']->version_id, 'visitor_hash' => hash('sha256', $guest), 'started_at' => '2026-11-15 10:00:00']);
        (new GameEvent)->forceFill([
            'game_id' => $gameId, 'version_id' => $attempt->version_id, 'attempt_id' => null, 'assignment_id' => null,
            'audience' => GameAudience::Anonymous, 'visitor_hash' => hash('sha256', $guest), 'type' => GameEventType::View, 'occurred_at' => '2026-11-15 10:00:00',
        ])->save();
    }
    AccountBrowser::factory()->create(['user_id' => $member->id, 'visitor_hash' => hash('sha256', 'members-browser')]);

    $scope = new GameMetricsScope($gameId, GameAudience::Anonymous, CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-30'));
    $before = [app(GameMetricsQuery::class)->visitors($scope), app(GameMetricsQuery::class)->funnels($scope)];

    app(AnonymizeUserAccountAction::class)->execute($member);
    app()->forgetScopedInstances();

    expect([app(GameMetricsQuery::class)->visitors($scope), app(GameMetricsQuery::class)->funnels($scope)])->toEqual($before)
        ->and($before[0])->toBe(3);
});

it('forgets every browser an account is known by, each with a hash of its own', function () {
    $member = User::factory()->create();
    $browsers = [hash('sha256', 'phone'), hash('sha256', 'laptop')];
    browserPlayed($browsers[0], claimedBy: $member);
    AccountBrowser::factory()->create(['user_id' => $member->id, 'visitor_hash' => $browsers[1]]);
    analyticsVisit('laptop');

    app(AnonymizeUserAccountAction::class)->execute($member);

    expect(rowsNamingBrowser($browsers[0]))->toBe([])
        ->and(rowsNamingBrowser($browsers[1]))->toBe([])
        ->and(GameAttempt::query()->value('visitor_hash'))->not->toBe(TrafficVisit::query()->value('visitor_hash'));
});

it('leaves a browser another account is known by too as it is, so that account keeps its history', function () {
    $member = User::factory()->create();
    $housemate = User::factory()->create();
    $shared = hash('sha256', 'family-computer');
    browserPlayed($shared, claimedBy: $member);
    analyticsVisit('family-computer');
    AccountBrowser::factory()->create(['user_id' => $member->id, 'visitor_hash' => $shared]);
    AccountBrowser::factory()->create(['user_id' => $housemate->id, 'visitor_hash' => $shared]);
    $before = rowsNamingBrowser($shared);

    app(AnonymizeUserAccountAction::class)->execute($member);

    expect(rowsNamingBrowser($shared))->toBe([...$before, 'account_browsers' => 1]);
});

it('forgets a shared browser once the last living account it was shared with is deleted too', function () {
    $member = User::factory()->create();
    $housemate = User::factory()->create();
    $shared = hash('sha256', 'family-computer');
    browserPlayed($shared, claimedBy: $member);
    browserPlayed($shared, claimedBy: $housemate);

    app(AnonymizeUserAccountAction::class)->execute($member);
    $keptForTheHousemate = rowsNamingBrowser($shared);

    app(AnonymizeUserAccountAction::class)->execute($housemate);

    expect($keptForTheHousemate)->not->toBe([])
        ->and(rowsNamingBrowser($shared))->toBe([]);
});

it('locks every account it shares a browser with, in the order of their ids, before deleting it, and reads whether they live with a lock', function () {
    $housemate = User::factory()->create();
    $member = User::factory()->create();
    $shared = hash('sha256', 'family-computer');
    browserPlayed($shared, claimedBy: $member);
    AccountBrowser::factory()->create(['user_id' => $housemate->id, 'visitor_hash' => $shared]);
    $onUsers = [];
    DB::listen(function (QueryExecuted $query) use (&$onUsers): void {
        $sql = str_replace(['"', '`'], '', strtolower($query->sql));

        if (str_starts_with($sql, 'select id from users ') || str_contains($sql, ' from users where users.id = ?') || str_starts_with($sql, 'update users ')) {
            $onUsers[] = $sql;
        }
    });
    $lock = DB::connection()->getDriverName() === 'sqlite' ? '' : ' for update';

    app(AnonymizeUserAccountAction::class)->execute($member);

    // Before anything else on the account, both are locked in one order: two
    // deletions of accounts sharing the browser take turns, never each
    // reading the other as living before it commits, and never deadlock.
    expect($onUsers[0])->toBeIn([
        "select id from users where users.id in ({$member->id}, {$housemate->id}) order by id asc{$lock}",
        "select id from users where users.id in ({$housemate->id}, {$member->id}) order by id asc{$lock}",
    ]);

    // And whether the housemate lives is read with a lock, so a deletion that
    // committed meanwhile is read as its tombstone under any isolation level.
    expect(array_values(array_filter($onUsers, fn (string $sql): bool => str_contains($sql, 'anonymized_at is null'))))
        ->toBe(["select id from users where users.id in ({$housemate->id}) and anonymized_at is null{$lock}"]);
});

it('leaves a browser as it is while another account\'s game events carry it', function () {
    $member = User::factory()->create();
    $housemate = User::factory()->create();
    $shared = hash('sha256', 'family-computer');
    ['attempt' => $attempt] = browserPlayed($shared, claimedBy: $member);
    // The housemate went on, signed in, with a game the browser had begun: only the events name them.
    (new GameEvent)->forceFill([
        'game_id' => $attempt->game_id, 'version_id' => $attempt->version_id, 'attempt_id' => null, 'assignment_id' => null,
        'audience' => GameAudience::Authenticated, 'user_id' => $housemate->id,
        'visitor_hash' => $shared, 'type' => GameEventType::ShareClicked, 'occurred_at' => '2026-11-15 11:00:00',
    ])->save();
    $before = rowsNamingBrowser($shared);

    app(AnonymizeUserAccountAction::class)->execute($member);

    expect(rowsNamingBrowser($shared))->toBe($before);
});

it('writes the new hash only where Analytics keeps one', function () {
    $member = User::factory()->create();
    $hash = hash('sha256', 'members-browser');
    AccountBrowser::factory()->create(['user_id' => $member->id, 'visitor_hash' => $hash]);
    analyticsVisit('members-browser');
    fillAnalyticsRollup();
    // The refresh keeps the hash only of a game's or a paid click's visit.
    AnalyticsVisit::query()->update(['visitor_hash' => null]);

    app(AnonymizeUserAccountAction::class)->execute($member);

    expect(AnalyticsVisit::query()->whereNotNull('visitor_hash')->count())->toBe(0)
        ->and(AnalyticsVisit::query()->where('visitor_key', AnalyticsVisitRow::key($hash))->count())->toBe(0);
});
