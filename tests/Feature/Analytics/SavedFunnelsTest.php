<?php

use App\Actions\Analytics\ArchiveFunnelAction;
use App\Actions\Analytics\DeleteFunnelAction;
use App\Actions\Analytics\RestoreFunnelAction;
use App\Actions\Analytics\SaveFunnelAction;
use App\Actions\Analytics\UnarchiveFunnelAction;
use App\Enums\BuiltInGoal;
use App\Enums\GameEventType;
use App\Exceptions\Traffic\CannotManageTrafficException;
use App\Models\AnalyticsRollupState;
use App\Models\EngagementMedal;
use App\Models\EngagementMedalAward;
use App\Models\Funnel;
use App\Models\FunnelEvent;
use App\Models\GameAttempt;
use App\Models\GameEvent;
use App\Models\Post;
use App\Models\User;
use App\Queries\Analytics\FunnelQuery;
use App\Support\Analytics\AnalyticsPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/*
 * The funnels of Analytics → Funnels as they are kept: the site's own goals,
 * which nobody changes, and those administrators save, copy, archive, delete
 * and bring back, each change a line of the funnel's history.
 */

beforeEach(fn () => $this->admin = User::factory()->admin()->create());

/** @return array<string, mixed> a funnel from an arrival to an account, with what is given instead */
function funnelInput(array $with = []): array
{
    return [
        'name' => $with['name'] ?? 'Ad to sign-up',
        'definition' => ['steps' => [['type' => 'landed'], ['type' => 'voted'], ['type' => 'signed_up']], 'order' => 'in_order', 'window' => 'day', 'audience' => ['source' => 'paid:popads'], ...$with['definition'] ?? []],
        'is_goal' => $with['is_goal'] ?? false,
    ];
}

function saveFunnel(array $with = [], ?Funnel $edited = null, ?int $version = null): Funnel
{
    return app(SaveFunnelAction::class)->handle(test()->admin, $edited?->id, funnelInput($with), $version ?? $edited?->lock_version);
}

/** @return list<string> the lines of a funnel's history, the first one first */
function funnelHistory(Funnel $funnel): array
{
    return FunnelEvent::query()->where('funnel_id', $funnel->id)->orderBy('id')->get()->map(fn (FunnelEvent $event): string => $event->kind->value.': '.$event->summary)->all();
}

it('comes with the site’s own goals, each of which can be counted', function () {
    AnalyticsRollupState::current()->forceFill(['filled_at' => now(), 'refreshed_at' => now(), 'moments_filled_at' => now(), 'moments_refreshed_at' => now()])->save();
    $period = AnalyticsPeriod::read(null, now()->subDays(10)->toDateString(), now()->toDateString(), CarbonImmutable::now(), 400, 93);
    $goals = Funnel::query()->orderBy('id')->get();

    expect($goals->map(fn (Funnel $goal): ?string => $goal->built_in?->value)->all())->toBe(array_column(BuiltInGoal::cases(), 'value'));

    foreach ($goals as $goal) {
        $counts = $goal->counts();

        expect($goal->is_goal)->toBeTrue()
            ->and($goal->created_by_user_id)->toBeNull()
            ->and($counts->steps[0]->type->value)->toBe($goal->built_in->isOfGame() ? 'game_started' : 'landed')
            // Nothing of the migration's was read otherwise than it was written.
            ->and($counts->toArray())->toBe($goal->definition)
            ->and($goal->built_in->reached())->not->toBe('')
            ->and(app(FunnelQuery::class)->figures($counts, $period)?->people)->toBe(array_fill(0, count($counts->steps), 0));
    }
});

/** @return array<string, list<int>> the people of each step of each of the site's own goals */
function goalsReached(): array
{
    writeMoments();
    fillAnalyticsRollup();
    AnalyticsRollupState::current()->forceFill(['filled_at' => now(), 'refreshed_at' => now(), 'moments_filled_at' => now(), 'moments_refreshed_at' => now()])->save();
    app()->forgetScopedInstances();
    $period = AnalyticsPeriod::read(null, '2026-11-10', '2026-11-18', CarbonImmutable::now(), 400, 93);

    return Funnel::query()->whereNotNull('built_in')->get()->mapWithKeys(fn (Funnel $goal): array => [$goal->built_in->value => app(FunnelQuery::class)->figures($goal->counts(), $period)->people])->all();
}

it('counts for each goal of a game those who got to it alone', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 12:00:00'));
    $started = ['10:01', GameEventType::Started, []];
    $finished = ['10:04', GameEventType::Completed, []];
    $left = fn (string $for): array => ['10:06', GameEventType::Exit, ['step_type' => $for]];
    $plays = [
        'finished' => [[$started, $finished]],
        'shared' => [[$started, $finished, ['10:05', GameEventType::ShareClicked, ['provider' => 'x']]]],
        'replayed' => [[$started, $finished], [['10:07', GameEventType::Started, []], ['10:07', GameEventType::Replay, []]]],
        'feed' => [[$started, $finished, $left('feed')]],
        'page' => [[$started, $finished, $left('page')]],
        'email' => [[$started, $finished, ['10:05', GameEventType::EmailCaptured, []]]],
        // Went for the next game: one started it, the other closed its page.
        'next' => [[$started, $finished, $left('next_game')], [['10:07', GameEventType::Started, []]]],
        'closed' => [[$started, $finished, $left('next_game')]],
        // Left for the feed in the middle of the game: neither finished nor gone on from a result.
        'quit' => [[$started, $left('feed')]],
    ];

    foreach ($plays as $browser => $attempts) {
        $visit = analyticsVisit($browser, ['last_seen_at' => '2026-11-15 10:30:00']);

        foreach ($attempts as $events) {
            $attempt = GameAttempt::factory()->create(['traffic_visit_id' => $visit->id, 'visitor_hash' => $visit->visitor_hash, 'started_at' => $visit->arrived_at->addMinute()]);

            foreach ($events as [$at, $type, $carries]) {
                (new GameEvent)->forceFill(['game_id' => $attempt->game_id, 'version_id' => $attempt->version_id, 'attempt_id' => $attempt->id, 'audience' => $attempt->audience, 'visitor_hash' => $attempt->visitor_hash, 'type' => $type, 'occurred_at' => "2026-11-15 {$at}:00", ...$carries])->save();
            }
        }
    }

    expect(array_filter(goalsReached(), fn (string $goal): bool => BuiltInGoal::from($goal)->isOfGame(), ARRAY_FILTER_USE_KEY))->toEqual([
        'completed' => [9, 8], 'shared' => [9, 1], 'replayed' => [9, 1], 'next_game' => [9, 2, 1], 'feed' => [9, 1], 'page' => [9, 1], 'email' => [9, 1],
    ]);
});

it('counts for each goal of the whole site those who got to it alone', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 12:00:00'));
    $day = '2026-11-15 ';
    $visit = analyticsVisit('ann', ['last_seen_at' => $day.'10:30:00']);
    $ann = memberOf('ann', $day.'10:05:00', ['credited_visit_id' => $visit->id, 'first_post_at' => $day.'10:20:00']);
    EngagementMedalAward::query()->create(['user_id' => $ann->id, 'medal_id' => EngagementMedal::query()->min('id'), 'tier' => 1, 'source' => EngagementMedalAward::BY_RULE, 'awarded_at' => $day.'10:21:00']);
    array_map(fn (string $at): int => votedAt($ann, $day.$at), ['10:22:00', '10:23:00', '10:24:00']);
    analyticsVisit('ann', ['network_day' => '2026-11-16']);
    // A browser seen before signs up too: no new visitor.
    analyticsVisit('old', ['network_day' => '2026-11-05']);
    $old = analyticsVisit('old', ['last_seen_at' => $day.'10:30:00', 'known' => true]);
    $member = memberOf('old', $day.'10:05:00', ['credited_visit_id' => $old->id]);
    // Votes on two posts, one short, and comes back two days later, not the next.
    array_map(fn (string $at): int => votedAt($member, $day.$at), ['10:12:00', '10:13:00']);
    analyticsVisit('old', ['network_day' => '2026-11-17', 'known' => true]);
    // A guest opens a post and answers its rating question; another only arrives.
    $bob = analyticsVisit('bob', ['last_seen_at' => $day.'10:30:00']);
    analyticsVisitPost($bob, Post::factory()->published()->create(['published_at' => '2026-11-01'])->id, ['waiting_rating_at' => $day.'10:10:00']);
    analyticsVisit('cat', ['last_seen_at' => $day.'10:30:00']);

    expect(array_filter(goalsReached(), fn (string $goal): bool => ! BuiltInGoal::from($goal)->isOfGame(), ARRAY_FILTER_USE_KEY))->toEqual([
        'account' => [4, 2], 'published' => [4, 2, 1], 'returned' => [4, 2, 1], 'new_account' => [3, 1, 1], 'signed_up' => [4, 2], 'post_opened' => [4, 1],
        'voted' => [4, 3], 'rated' => [4, 1], 'voted_three' => [4, 1], 'medal' => [4, 2, 1],
    ]);
});

it('saves a funnel as its editor holds it', function () {
    $funnel = saveFunnel(['name' => "  Ad to\n sign-up ", 'definition' => ['steps' => [['type' => 'landed'], ['type' => 'voted', 'times' => '3', 'post' => ''], ['type' => 'signed_up']]], 'is_goal' => true])->fresh();

    expect($funnel->name)->toBe('Ad to sign-up')
        ->and($funnel->definition)->toBe(['steps' => [['type' => 'landed'], ['type' => 'voted', 'times' => 3], ['type' => 'signed_up']], 'order' => 'in_order', 'window' => 'day', 'audience' => ['source' => 'paid:popads']])
        ->and($funnel->is_goal)->toBeTrue()
        ->and($funnel->built_in)->toBeNull()
        ->and($funnel->created_by_user_id)->toBe($this->admin->id)
        ->and($funnel->lock_version)->toBe(1)
        ->and(funnelHistory($funnel))->toBe(['created: 3 steps, within 1 day, a goal'])
        ->and(saveFunnel(['name' => '0'])->fresh()->name)->toBe('0');
});

it('refuses a change that doesn’t say which version it was made from', function () {
    $funnel = saveFunnel();

    expect(fn () => app(SaveFunnelAction::class)->handle($this->admin, $funnel->id, funnelInput(['name' => 'Another'])))->toThrow(fn (CannotManageTrafficException $refused) => expect($refused->isStale())->toBeTrue());
    expect($funnel->fresh())->name->toBe($funnel->name)->lock_version->toBe(1);
});

it('says what is wrong by the field it is about, and saves nothing', function (array $with, string $field) {
    saveFunnel(['name' => 'Taken']);
    Funnel::factory()->create(['name' => "Caf\u{e9}"]);
    Funnel::factory()->create(['name' => 'Ο δρόμος']);
    $before = Funnel::query()->count();

    expect(fn () => saveFunnel($with))->toThrow(fn (ValidationException $invalid) => expect(array_keys($invalid->errors()))->toBe([$field]));
    expect(Funnel::query()->count())->toBe($before)->and(FunnelEvent::query()->count())->toBe(1);
})->with([
    'no name' => [['name' => ' '], 'name'],
    'a name too long' => [['name' => str_repeat('a', 121)], 'name'],
    'the name of another' => [['name' => 'tAKEN'], 'name'],
    'the name of another in a script with two small letters for one capital' => [['name' => 'Ο ΔΡΌΜΟΣ'], 'name'],
    'the name of the site’s own' => [['name' => 'signed up'], 'name'],
    'a name that only looks another' => [['name' => "Signed\u{a0} up\u{200b}"], 'name'],
    'a name with what nobody sees between two spaces' => [['name' => "Signed \u{200b} up"], 'name'],
    'a name written with other characters' => [['name' => "Cafe\u{301}"], 'name'],
    'a step nobody knows' => [['definition' => ['steps' => [['type' => 'landed'], ['type' => 'clicked']]]], 'steps.1'],
    'a round not said' => [['definition' => ['steps' => [['type' => 'landed'], ['type' => 'voted'], ['type' => 'round_reached']]]], 'steps.2'],
    'one step' => [['definition' => ['steps' => [['type' => 'landed']]]], 'definition'],
    'no time' => [['definition' => ['window' => 'year']], 'definition'],
]);

it('saves a change at the version its editor was drawn from, and says what changed', function () {
    $funnel = saveFunnel();
    $changed = saveFunnel(['name' => 'Ad to account', 'definition' => ['steps' => [['type' => 'landed'], ['type' => 'signed_up']], 'window' => 'week', 'audience' => []], 'is_goal' => true], $funnel);

    expect($changed->fresh())->name->toBe('Ad to account')->lock_version->toBe(2)->updated_by_user_id->toBe($this->admin->id)
        ->and(funnelHistory($funnel))->toBe(['created: 3 steps, within 1 day', 'changed: Renamed from “Ad to sign-up”. Steps changed. Time changed. Who enters changed. Made a goal'])
        ->and(fn () => saveFunnel(['name' => 'Mine'], $funnel, version: 1))->toThrow(CannotManageTrafficException::class, 'Someone saved this funnel after you opened it.')
        ->and($changed->fresh()->name)->toBe('Ad to account');
});

it('changes nothing of a funnel saved as it was, nor of what its engine keeps in another order', function () {
    $funnel = saveFunnel();
    $same = saveFunnel(['definition' => ['audience' => ['new_only' => false, 'source' => 'paid:popads']]], $funnel);

    expect($same->fresh()->lock_version)->toBe(1)->and(funnelHistory($funnel))->toHaveCount(1);
});

it('keeps its own name in another case', function () {
    $funnel = saveFunnel();

    expect(saveFunnel(['name' => 'AD TO SIGN-UP'], $funnel)->fresh()->name)->toBe('AD TO SIGN-UP');
});

it('never changes one of the site’s own goals', function () {
    $goal = Funnel::query()->where('built_in', BuiltInGoal::Account)->sole();
    $before = $goal->getAttributes();

    foreach ([
        fn () => saveFunnel(['name' => 'Mine'], $goal),
        fn () => app(DeleteFunnelAction::class)->handle($this->admin, $goal->id),
        fn () => app(ArchiveFunnelAction::class)->handle($this->admin, $goal->id),
    ] as $change) {
        expect($change)->toThrow(CannotManageTrafficException::class, 'The site’s own goals don’t change.');
    }

    expect($goal->fresh()->getAttributes())->toBe($before);
});

it('deletes a funnel and brings it back as it was, once', function () {
    $funnel = saveFunnel();
    app(ArchiveFunnelAction::class)->handle($this->admin, $funnel->id, 1);

    expect(fn () => app(DeleteFunnelAction::class)->handle($this->admin, $funnel->id, 1))->toThrow(CannotManageTrafficException::class);

    app(DeleteFunnelAction::class)->handle($this->admin, $funnel->id, 2);
    app(DeleteFunnelAction::class)->handle($this->admin, $funnel->id);
    expect(Funnel::query()->whereKey($funnel->id)->exists())->toBeFalse()
        ->and(fn () => saveFunnel(['name' => 'Again'], $funnel))->toThrow(CannotManageTrafficException::class, 'This funnel no longer exists.')
        // A list drawn before it was deleted can't bring it back by taking it out of the archive.
        ->and(fn () => app(UnarchiveFunnelAction::class)->handle($this->admin, $funnel->id, 2))->toThrow(CannotManageTrafficException::class, 'This funnel no longer exists.');

    foreach (range(1, 2) as $undo) {
        $back = app(RestoreFunnelAction::class)->handle($this->admin, $funnel->id)->fresh();

        expect($back->isArchived())->toBeTrue()->and($back->definition)->toBe($funnel->definition)->and($back->lock_version)->toBe(4);
    }

    expect(funnelHistory($funnel))->toBe(['created: 3 steps, within 1 day', 'archived: Archived', 'deleted: Deleted', 'restored: Brought back after being deleted']);
});

it('takes a funnel out of the archive at the version it was shown at', function () {
    $funnel = saveFunnel();
    app(ArchiveFunnelAction::class)->handle($this->admin, $funnel->id);

    expect(fn () => app(UnarchiveFunnelAction::class)->handle($this->admin, $funnel->id, 1))->toThrow(CannotManageTrafficException::class, 'Someone saved this funnel after you opened it.')
        ->and(app(UnarchiveFunnelAction::class)->handle($this->admin, $funnel->id, 2)->fresh()->isArchived())->toBeFalse()
        ->and(app(UnarchiveFunnelAction::class)->handle($this->admin, $funnel->id)->lock_version)->toBe(3)
        ->and(funnelHistory($funnel))->toBe(['created: 3 steps, within 1 day', 'archived: Archived', 'restored: Taken out of the archive']);
});

it('tells names apart under one lock, taken after the administrator’s and before any name is read', function () {
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = [strtolower(str_replace(['"', '`'], '', $query->sql)), $query->bindings];
    });
    // SQLite writes one at a time whatever is locked, so it writes no lock down.
    $locks = DB::getDriverName() === 'sqlite' ? '' : 'for update';
    $at = function (string $sql, string $lock = '', ?string $bound = null) use (&$queries): int {
        foreach ($queries as $place => [$ran, $bindings]) {
            if (str_starts_with($ran, $sql) && ($lock === '' || str_contains($ran, $lock)) && ($bound === null || in_array($bound, $bindings, true))) {
                return $place;
            }
        }

        return -1;
    };
    $inOrder = function () use ($at, $locks): void {
        $names = $at('select id from funnels where built_in = ?', $locks, BuiltInGoal::Account->value);

        expect($at('select * from users', $locks))->toBeGreaterThan(-1)->toBeLessThan($names)
            ->and($names)->toBeLessThan($at('select name from funnels'));
    };
    $funnel = saveFunnel();
    $inOrder();

    app(DeleteFunnelAction::class)->handle($this->admin, $funnel->id);
    $queries = [];
    app(RestoreFunnelAction::class)->handle($this->admin, $funnel->id);
    $inOrder();
});

it('leaves a funnel deleted while another has its name', function () {
    $funnel = saveFunnel();
    app(DeleteFunnelAction::class)->handle($this->admin, $funnel->id);
    $other = saveFunnel(['name' => 'ad to sign-up']);

    expect(fn () => app(RestoreFunnelAction::class)->handle($this->admin, $funnel->id))->toThrow(CannotManageTrafficException::class, 'Another funnel has taken the name “Ad to sign-up”');

    app(DeleteFunnelAction::class)->handle($this->admin, $other->id);
    expect(app(RestoreFunnelAction::class)->handle($this->admin, $funnel->id)->trashed())->toBeFalse();
});

it('offers an archived funnel nowhere, and changes it only once it is back', function () {
    $funnel = saveFunnel();
    app(ArchiveFunnelAction::class)->handle($this->admin, $funnel->id);
    app(ArchiveFunnelAction::class)->handle($this->admin, $funnel->id);

    expect(Funnel::query()->offered()->whereKey($funnel->id)->exists())->toBeFalse()
        ->and(Funnel::query()->whereKey($funnel->id)->exists())->toBeTrue()
        ->and($funnel->fresh()->lock_version)->toBe(2)
        ->and(fn () => saveFunnel(['name' => 'Mine'], $funnel->fresh()))->toThrow(CannotManageTrafficException::class, 'This funnel is archived.');
});

it('holds so many funnels at most, those deleted left out', function () {
    $first = saveFunnel();
    Funnel::factory()->count(SaveFunnelAction::MOST_FUNNELS - 1)->create(['created_by_user_id' => $this->admin->id]);

    expect(fn () => saveFunnel(['name' => 'One more']))->toThrow(CannotManageTrafficException::class, 'the most there can be');

    app(DeleteFunnelAction::class)->handle($this->admin, $first->id);
    saveFunnel(['name' => 'One more']);
    expect(fn () => app(RestoreFunnelAction::class)->handle($this->admin, $first->id))->toThrow(CannotManageTrafficException::class, 'so it stays deleted');
});

it('asks again whether the administrator may, on their locked row', function () {
    $funnel = saveFunnel();
    User::query()->whereKey($this->admin->id)->update(['role' => 'user']);

    foreach ([
        fn () => saveFunnel(['name' => 'Mine']),
        fn () => app(DeleteFunnelAction::class)->handle($this->admin, $funnel->id),
        fn () => app(ArchiveFunnelAction::class)->handle($this->admin, $funnel->id),
        fn () => app(RestoreFunnelAction::class)->handle($this->admin, $funnel->id),
        fn () => app(UnarchiveFunnelAction::class)->handle($this->admin, $funnel->id),
    ] as $change) {
        expect($change)->toThrow(fn (CannotManageTrafficException $refused) => expect($refused->isNotAllowed())->toBeTrue());
    }
});
