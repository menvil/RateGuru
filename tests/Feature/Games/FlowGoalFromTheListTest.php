<?php

use App\Actions\Analytics\ArchiveFunnelAction;
use App\Actions\Analytics\DeleteFunnelAction;
use App\Actions\Analytics\SaveFunnelAction;
use App\Actions\Games\ChangeGameFlowAction;
use App\Actions\Games\MarkFlowGoalsReachedAction;
use App\Actions\Games\SaveGameFlowAction;
use App\Data\Games\GameFlowDraft;
use App\Enums\AnalyticsStep;
use App\Enums\BuiltInGoal;
use App\Enums\FunnelStepType;
use App\Enums\GameEventType;
use App\Enums\GameFlowGoal;
use App\Enums\GameVersionStatus;
use App\Enums\TrafficEvent;
use App\Enums\TrafficPostbackSkip;
use App\Exceptions\Games\CannotManageGameException;
use App\Exceptions\Traffic\CannotManageTrafficException;
use App\Livewire\Admin\FunnelList;
use App\Livewire\Admin\FunnelScreen;
use App\Models\AnalyticsMoment;
use App\Models\AnalyticsRollupState;
use App\Models\Funnel;
use App\Models\GameAttempt;
use App\Models\GameEvent;
use App\Models\GameVersion;
use App\Models\ProjectSettings;
use App\Models\TrafficConversion;
use App\Models\TrafficPostbackRule;
use App\Models\TrafficSource;
use App\Queries\Analytics\JourneyQuery;
use App\Queries\Games\GameUnpublishedChangesQuery;
use App\Support\Analytics\Funnels\FunnelStep;
use App\Support\Games\Flow\ListedGoal;
use App\Support\Games\Snapshot\GameVersionSnapshot;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * A goal of Analytics → Funnels as the goal of a game's flow
 * (docs/architecture/games.md, "Goals"): what a flow takes, what a version
 * keeps of it, which play it is marked on, and what becomes of the goal
 * itself meanwhile.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 09:00:00'));
    config(['analytics.funnels.enabled' => true]);
    ProjectSettings::factory()->create();
    recordTraffic();
    $this->draft = publishableGameDraft(1);
    $this->admin = $this->draft['admin'];
    $this->actingAs($this->admin);
    readMoments();
    $this->voters = votersGoal();
});

/** The flow saved with a goal, by its word; its steps as they are. */
function flowForGoal(?string $goal): void
{
    $flow = test()->draft['flow']->fresh();

    app(SaveGameFlowAction::class)->handle(test()->admin, $flow, new GameFlowDraft(GameFlowDraft::of($flow)->steps, $goal), $flow->lock_version);
}

/** A version of the game whose flow has the goal, published and in play; its plays are looked at two days later. */
function versionForGoal(Funnel $goal): GameVersion
{
    flowForGoal(ListedGoal::keyOf($goal->id));
    $version = liveGame(test()->draft);
    test()->travelTo(CarbonImmutable::parse('2026-11-20 12:00:00'));

    return $version;
}

/** A play begun by a person on 'dd HH:MM' of November 2026, on a visit of its own or the one given. */
function playBegun(GameVersion $version, int $person, string $at, ?int $visit = null): GameAttempt
{
    $began = CarbonImmutable::parse('2026-11-'.$at, 'UTC');

    return startedPlay($version, $person, $began, $visit ?? analyticsVisit('player-'.$person.'-'.$at, ['network_day' => $began->toDateString(), 'arrived_at' => $began])->id);
}

function markFlowGoals(): int
{
    readMoments();
    app()->forgetScopedInstances();

    return app(MarkFlowGoalsReachedAction::class)->handle(microtime(true) + 10);
}

/** Which of these plays are marked as having reached their goal. */
function reachedOf(GameAttempt ...$plays): array
{
    return array_map(fn (GameAttempt $play): bool => $play->fresh()->goal_reached_at !== null, $plays);
}

it('takes a goal of the list in place of one of its own, and gives it back', function () {
    flowForGoal('email');
    flowForGoal(ListedGoal::keyOf($this->voters->id));
    $flow = $this->draft['flow']->fresh();

    expect($flow->only(['goal', 'goal_id']))->toBe(['goal' => null, 'goal_id' => $this->voters->id])
        ->and($flow->flowGoal()->label())->toBe('Voted within a week')
        ->and(GameFlowDraft::of($flow)->goal)->toBe('funnel:'.$this->voters->id);

    // Saved again as it is, nothing changes; a copy has the goal too.
    $lock = $flow->lock_version;
    flowForGoal(ListedGoal::keyOf($this->voters->id));
    expect($this->draft['flow']->fresh()->lock_version)->toBe($lock)
        ->and(app(ChangeGameFlowAction::class)->create($this->admin, $this->draft['game'], 'Copy', null, $flow->id)->goal_id)->toBe($this->voters->id);

    flowForGoal('completed');
    expect($this->draft['flow']->fresh()->only(['goal', 'goal_id']))->toBe(['goal' => GameFlowGoal::Completed, 'goal_id' => null]);

    flowForGoal(null);
    expect($this->draft['flow']->fresh()->only(['goal', 'goal_id']))->toBe(['goal' => null, 'goal_id' => null]);
});

it('takes no goal that isn’t offered, and keeps one archived since', function () {
    $funnel = keptFunnel('Only a funnel');
    $archived = keptFunnel('Archived', attributes: ['is_goal' => true, 'archived_at' => now()]);

    // The last is one the game counts itself.
    foreach (['funnel:'.$funnel->id, 'funnel:'.$archived->id, 'funnel:999999', 'funnel:', 'funnel:1x', 'nothing', 'funnel:'.builtIn(BuiltInGoal::Account)->id] as $word) {
        expect(fn () => flowForGoal($word))->toThrow(ValidationException::class);
    }

    expect($this->draft['flow']->fresh()->goal_id)->toBeNull();

    flowForGoal(ListedGoal::keyOf($this->voters->id));
    app(ArchiveFunnelAction::class)->handle($this->admin, $this->voters->id);
    flowForGoal(ListedGoal::keyOf($this->voters->id));

    expect($this->draft['flow']->fresh()->goal_id)->toBe($this->voters->id);
});

it('keeps in a version what the goal counted when it was published', function () {
    $version = versionForGoal($this->voters);
    $asked = $version->flowGoal();

    expect($version->goal)->toBeNull()
        ->and($version->goal_id)->toBe($this->voters->id)
        ->and($version->snapshot_schema)->toBe(GameVersionSnapshot::SCHEMA_WITH_LISTED_GOAL)
        ->and($asked)->toBeInstanceOf(ListedGoal::class)
        ->and($asked->asks->steps[0]->type)->toBe(FunnelStepType::GameStarted)
        ->and($asked->asks->steps[0]->numberOf('game'))->toBe($this->draft['game']->id);

    // Renamed, it is the same goal: nothing to publish again. Counting something else, it is a change of the flow.
    $changes = fn (): ?array => app(GameUnpublishedChangesQuery::class)->forFlow($this->draft['game']->fresh(), $this->draft['flow']->id)?->groups;
    $this->voters->forceFill(['name' => 'Voters'])->save();
    expect($changes())->toBeNull();

    $this->voters->forceFill(['definition' => funnelOf([FunnelStepType::Landed, FunnelStepType::Commented])->toArray()])->save();
    expect($changes()[0]['title'])->toContain('Flow')
        ->and($version->fresh()->flowGoal()->is($asked))->toBeTrue()
        ->and($version->fresh()->flowGoal()->label())->toBe('Voted within a week');
});

it('keeps a version whose goal the game counts itself in the shape written before', function () {
    flowForGoal('completed');
    $version = liveGame($this->draft);

    expect($version->snapshot_schema)->toBe(3)
        ->and($version->snapshot['schema'])->toBe(3)
        ->and($version->snapshot['flow'])->not->toHaveKey('listed_goal')
        ->and($version->flowGoal())->toBe(GameFlowGoal::Completed);
});

it('is not published with a goal past the last round of its set', function () {
    $round = fn (int $at): FunnelStep => FunnelStep::of(FunnelStepType::RoundReached, ['at' => $at, 'game' => $this->draft['game']->id]);
    $past = keptFunnel('Far', [FunnelStepType::Landed, $round(50)], ['is_goal' => true]);
    flowForGoal(ListedGoal::keyOf($past->id));

    expect(fn () => liveGame($this->draft))->toThrow(CannotManageGameException::class, 'The flow\'s goal “Far” is reached at round 50, and the content set has 1. Choose another goal in Flow, or a longer set.');

    $past->forceFill(['definition' => funnelOf([FunnelStepType::Landed, $round(1)])->toArray()])->save();
    expect(liveGame($this->draft)->goal_id)->toBe($past->id);
});

it('is not published with a goal a game can’t have', function () {
    $ofGame = keptFunnel('The game’s own', [FunnelStepType::Landed, FunnelStepType::GameGoal], ['is_goal' => true]);
    flowForGoal(ListedGoal::keyOf($ofGame->id));

    expect(fn () => liveGame($this->draft))->toThrow(CannotManageGameException::class);
});

it('marks a play once its player did what the goal asks for after its start', function () {
    $version = versionForGoal($this->voters);
    $voted = playBegun($version, 1, '20 10:00');
    moment(1, AnalyticsStep::PostVoted, '20 10:20');
    $not = playBegun($version, 2, '20 10:00');
    moment(2, AnalyticsStep::PostVoted, '20 09:50');
    moment(2, AnalyticsStep::PostOpened, '20 10:20');

    expect(markFlowGoals())->toBe(1)
        ->and(reachedOf($voted, $not))->toBe([true, false])
        ->and(markFlowGoals())->toBe(0);

    // Days later, still in the goal's time.
    $this->travel(4)->days();
    moment(2, AnalyticsStep::PostVoted, '24 11:00');
    moment(1, AnalyticsStep::PostVoted, '24 11:00');

    expect(markFlowGoals())->toBe(1)
        ->and(reachedOf($voted, $not))->toBe([true, true])
        ->and(GameEvent::query()->where('type', GameEventType::GoalReached)->pluck('step_type')->all())->toBe(['funnel:'.$this->voters->id, 'funnel:'.$this->voters->id]);
});

it('credits the last play begun before the goal was reached, and no other', function () {
    $version = versionForGoal($this->voters);
    $first = playBegun($version, 1, '20 10:00');
    $second = playBegun($version, 1, '20 10:30', (int) $first->traffic_visit_id);
    moment(1, AnalyticsStep::PostVoted, '20 10:40');
    // Reached before the third began, the goal is its own only once reached again.
    $third = playBegun($version, 1, '20 11:00');

    expect(markFlowGoals())->toBe(1)
        ->and(reachedOf($first, $second, $third))->toBe([false, true, false]);

    moment(1, AnalyticsStep::PostVoted, '20 11:30');
    expect(markFlowGoals())->toBe(1)
        ->and(reachedOf($first, $second, $third))->toBe([false, true, true]);
});

it('counts a vote once, though two plays could each have had it', function (bool $sameVisit) {
    // Of one visit as the site's own goal is, or over a week and two of them.
    $version = versionForGoal($sameVisit ? builtIn(BuiltInGoal::VotedThree) : keptFunnel('Three in a week', [FunnelStepType::Landed, FunnelStep::of(FunnelStepType::Voted, ['times' => 3])], ['is_goal' => true]));
    $first = playBegun($version, 1, '20 10:00');
    $on = ['visit_id' => $first->traffic_visit_id, 'session_id' => $first->traffic_visit_id];
    moment(1, AnalyticsStep::PostVoted, '20 10:01', ['subject' => 1, ...$on]);
    $second = playBegun($version, 1, '20 10:10', $sameVisit ? (int) $first->traffic_visit_id : null);

    foreach ([2, 3, 4] as $post) {
        moment(1, AnalyticsStep::PostVoted, '20 10:1'.$post, ['subject' => $post, ...$on]);
    }

    expect(markFlowGoals())->toBe(1)
        ->and(reachedOf($first, $second))->toBe([true, false])
        ->and($first->fresh()->goal_done_at->toDateTimeString())->toBe('2026-11-20 10:13:00');

    // Nor later, with a vote more.
    moment(1, AnalyticsStep::PostVoted, '20 10:20', ['subject' => 5, ...$on]);
    expect(markFlowGoals())->toBe(0)
        ->and(reachedOf($first, $second))->toBe([true, false]);
})->with(['on one visit' => true, 'over two' => false]);

it('counts what one play had for no other, though two people turned out to be one since', function () {
    $version = versionForGoal($this->voters);
    $laptop = playBegun($version, 1, '20 10:05');
    moment(1, AnalyticsStep::PostVoted, '20 10:10');
    $phone = playBegun($version, 2, '20 10:07');

    expect(markFlowGoals())->toBe(1);

    // The phone's player signed in to the account of the laptop's.
    AnalyticsMoment::query()->where('person_key', 2)->update(['person_key' => 1]);
    moment(1, AnalyticsStep::PostOpened, '20 11:00');

    expect(markFlowGoals())->toBe(0)
        ->and(reachedOf($laptop, $phone))->toBe([true, false]);
});

it('gives a game played again to the play it was asked of', function () {
    $again = keptFunnel('Again, then voted', [FunnelStepType::Landed, FunnelStep::of(FunnelStepType::AfterResult, ['did' => 'replay']), FunnelStepType::Voted], ['is_goal' => true]);
    $version = versionForGoal($again);
    $first = playBegun($version, 1, '20 10:00');
    moment(1, AnalyticsStep::GameReplayed, '20 10:05', ['subject' => $version->game_id, 'visit_id' => $first->traffic_visit_id]);
    $second = playBegun($version, 1, '20 10:05', (int) $first->traffic_visit_id);
    moment(1, AnalyticsStep::PostVoted, '20 10:06');

    expect(markFlowGoals())->toBe(1)
        ->and(reachedOf($first, $second))->toBe([true, false]);
});

it('marks one of two plays begun in one second on a visit, and never the other', function () {
    $version = versionForGoal($this->voters);
    $one = playBegun($version, 1, '20 10:00');
    $other = playBegun($version, 1, '20 10:00', (int) $one->traffic_visit_id);
    moment(1, AnalyticsStep::PostVoted, '20 10:20');

    expect(markFlowGoals())->toBe(1);
    moment(1, AnalyticsStep::PostVoted, '20 10:30');

    expect(markFlowGoals())->toBe(0)
        ->and(reachedOf($one, $other))->toBe([false, true]);
});

it('finds no goal reached more than a week ago', function () {
    $version = versionForGoal($this->voters);
    $play = playBegun($version, 1, '20 10:00');
    moment(1, AnalyticsStep::PostVoted, '20 10:20');
    $this->travelTo(CarbonImmutable::parse('2026-11-28 12:00:00'));
    moment(1, AnalyticsStep::PostOpened, '28 11:00');

    expect(markFlowGoals())->toBe(0)
        ->and(reachedOf($play))->toBe([false]);
});

it('takes nothing for a version from a later play of another with another goal', function () {
    $version = versionForGoal($this->voters);
    flowForGoal('completed');
    $other = liveGame([...$this->draft, 'game' => $this->draft['game']->fresh()]);
    $of = playBegun($version, 1, '20 10:00');
    $later = playBegun($other, 1, '20 10:30');
    moment(1, AnalyticsStep::PostVoted, '20 10:40');

    expect(markFlowGoals())->toBe(0)
        ->and(reachedOf($of, $later))->toBe([false, false]);
});

it('leaves a play what an earlier one of another version, with another goal, did nothing with', function () {
    $three = keptFunnel('Three in a week', [FunnelStepType::Landed, FunnelStep::of(FunnelStepType::Voted, ['times' => 3])], ['is_goal' => true]);
    versionForGoal($three);
    flowForGoal('completed');
    $other = liveGame([...$this->draft, 'game' => $this->draft['game']->fresh()]);
    flowForGoal(ListedGoal::keyOf($three->id));
    $version = liveGame([...$this->draft, 'game' => $this->draft['game']->fresh()]);
    $earlier = playBegun($other, 1, '20 10:00');
    moment(1, AnalyticsStep::PostVoted, '20 10:01', ['subject' => 1]);
    $play = playBegun($version, 1, '20 10:10');

    foreach ([2, 3, 4] as $post) {
        moment(1, AnalyticsStep::PostVoted, '20 10:1'.$post, ['subject' => $post]);
    }

    expect(markFlowGoals())->toBe(1)
        ->and(reachedOf($earlier, $play))->toBe([false, true])
        ->and($play->fresh()->goal_done_at->toDateTimeString())->toBe('2026-11-20 10:14:00');
});

it('asks a version as it was published, whatever became of the goal since', function () {
    $version = versionForGoal($this->voters);
    $this->voters->forceFill(['definition' => funnelOf([FunnelStepType::Landed, FunnelStepType::Commented])->toArray()])->save();
    app(ArchiveFunnelAction::class)->handle($this->admin, $this->voters->id);
    $voted = playBegun($version, 1, '20 10:00');
    moment(1, AnalyticsStep::PostVoted, '20 10:20');
    $commented = playBegun($version, 2, '20 10:00');
    moment(2, AnalyticsStep::Commented, '20 10:20');

    expect(markFlowGoals())->toBe(1)
        ->and(reachedOf($voted, $commented))->toBe([true, false]);
});

it('looks for nothing while no version has such a goal, while funnels are off, and for one long retired', function () {
    $version = versionForGoal($this->voters);
    $play = playBegun($version, 1, '20 10:00');
    moment(1, AnalyticsStep::PostVoted, '20 10:20');

    config(['analytics.funnels.enabled' => false]);
    expect(markFlowGoals())->toBe(0)
        ->and(AnalyticsRollupState::current()->flow_goals_marked_to)->toBeNull();

    config(['analytics.funnels.enabled' => true]);
    $version->forceFill(['status' => GameVersionStatus::Retired, 'retired_at' => now()->subDays(98)])->save();
    expect(markFlowGoals())->toBe(0);

    // Out of traffic for a day: its plays have their time still.
    $version->forceFill(['retired_at' => now()->subDay()])->save();
    expect(markFlowGoals())->toBe(1)
        ->and(reachedOf($play))->toBe([true]);
});

it('looks again for a goal that couldn’t be counted, and marks the rest meanwhile', function () {
    $version = versionForGoal($this->voters);
    $play = playBegun($version, 1, '20 10:00');
    moment(1, AnalyticsStep::PostVoted, '20 10:20');
    Exceptions::fake();
    $fails = true;
    DB::listen(function (QueryExecuted $query) use (&$fails): void {
        if ($fails && str_contains($query->sql, 'analytics_moments') && str_contains($query->sql, 'done_at')) {
            throw new RuntimeException('Not now.');
        }
    });

    expect(markFlowGoals())->toBe(0)
        ->and(AnalyticsRollupState::current()->flow_goals_mark_tries)->toBe(1);
    Exceptions::assertReported(RuntimeException::class);

    $fails = false;
    expect(markFlowGoals())->toBe(1)
        ->and(reachedOf($play))->toBe([true])
        ->and(AnalyticsRollupState::current()->flow_goals_mark_tries)->toBe(0);
});

it('marks the plays of other versions while the snapshot of one can’t be read', function () {
    $broken = versionForGoal($this->voters);
    $version = liveGame([...$this->draft, 'game' => $this->draft['game']->fresh()]);
    DB::table('game_versions')->where('id', $broken->id)->update(['snapshot' => json_encode([...$broken->snapshot, 'schema' => 99])]);
    $play = playBegun($version, 1, '20 10:00');
    moment(1, AnalyticsStep::PostVoted, '20 10:20');
    Exceptions::fake();

    expect(markFlowGoals())->toBe(1)
        ->and(reachedOf($play))->toBe([true]);
    Exceptions::assertReported(InvalidArgumentException::class);
});

it('tells the network of a goal by when it was reached, whenever it is found', function () {
    recordTraffic(postbacks: true);
    $this->source = TrafficSource::factory()->create(['name' => 'PopAds']);
    $this->game = $this->draft['game'];
    TrafficPostbackRule::factory()->create(['source_id' => $this->source->id, 'event' => TrafficEvent::Goal]);
    $version = versionForGoal($this->voters);
    // The click lets the browser go at 10:30, and the goal is found at noon.
    $click = paidVisit('ann', '20 10:00', visit: ['campaign_id' => null, 'holds_until' => CarbonImmutable::parse('2026-11-20 10:30:00')]);
    $play = playBegun($version, browserKey('ann'), '20 10:01', $click->id);
    moment(browserKey('ann'), AnalyticsStep::PostVoted, '20 10:20', ['visit_id' => $click->id]);

    expect(markFlowGoals())->toBe(1);

    $told = TrafficConversion::query()->where('event', TrafficEvent::Goal)->sole();
    expect($told->occurred_at->toDateTimeString())->toBe('2026-11-20 10:20:00')
        ->and($told->postback_skip)->not->toBe(TrafficPostbackSkip::WindowClosed)
        ->and($click->fresh()->goal_at->toDateTimeString())->toBe('2026-11-20 10:20:00')
        // Found at noon: what counts attempts reads those changed since it last did.
        ->and($play->fresh()->goal_reached_at->toDateTimeString())->toBe('2026-11-20 12:00:00')
        ->and(app(JourneyQuery::class)->journey([$play->visitor_hash], null, null)['attempts'][0]['goal']->toDateTimeString())->toBe('2026-11-20 10:20:00');
});

it('calls the goal in a journey what it was called when the version was published', function () {
    $version = versionForGoal($this->voters);
    $play = playBegun($version, 1, '19 10:00');
    $this->voters->forceFill(['name' => 'Voters'])->save();
    $goal = fn (): ?string => app(JourneyQuery::class)->journey([$play->visitor_hash], null, null)['versions'][$version->id]['goal'];

    expect($goal())->toBe('Voted within a week');

    // Of a version that says nothing of its name, the name it has now.
    $snapshot = $version->snapshot;
    unset($snapshot['flow']['listed_goal']);
    DB::table('game_versions')->where('id', $version->id)->update(['snapshot' => json_encode($snapshot)]);
    expect($goal())->toBe('Voters');
});

it('tells the network of the flow’s goal, worth the goal’s own price', function () {
    recordTraffic(postbacks: true);
    $this->source = TrafficSource::factory()->create(['name' => 'PopAds']);
    $this->game = $this->draft['game'];
    TrafficPostbackRule::factory()->create(['source_id' => $this->source->id, 'event' => TrafficEvent::Goal]);
    priceGoals([$this->voters->id => '0.10']);
    $version = versionForGoal($this->voters);
    $click = paidVisit('ann', '20 10:00', visit: ['campaign_id' => null]);
    playBegun($version, browserKey('ann'), '20 10:01', $click->id);
    moment(browserKey('ann'), AnalyticsStep::PostVoted, '20 10:20', ['visit_id' => $click->id]);

    expect(markFlowGoals())->toBe(1);

    $told = TrafficConversion::query()->where('event', TrafficEvent::Goal)->sole();
    expect($told->only(['visit_id', 'goal', 'step', 'goal_id']))->toBe(['visit_id' => $click->id, 'goal' => 'funnel:'.$this->voters->id, 'step' => null, 'goal_id' => null])
        ->and($told->value)->toBe('0.10000000')
        ->and($click->fresh()->goal_at)->not->toBeNull();
});

it('names the goal in a visitor’s journey', function () {
    $version = versionForGoal($this->voters);
    $play = playBegun($version, 1, '20 10:00');
    $journey = app(JourneyQuery::class)->journey([$play->visitor_hash], null, null);

    expect($journey['versions'][$version->id]['goal'])->toBe('Voted within a week');
});

it('can’t be deleted, or stop being a goal, while a flow has it', function () {
    flowForGoal(ListedGoal::keyOf($this->voters->id));
    $of = $this->draft['game']->title.' · '.$this->draft['flow']->name;

    expect(fn () => app(DeleteFunnelAction::class)->handle($this->admin, $this->voters->id))
        ->toThrow(CannotManageTrafficException::class, '“Voted within a week” is the goal of the games’ flows “'.$of.'”. Archive it instead, or give them another goal first.')
        ->and(fn () => app(SaveFunnelAction::class)->handle($this->admin, $this->voters->id, ['name' => $this->voters->name, 'is_goal' => false, 'definition' => $this->voters->definition], $this->voters->lock_version))
        ->toThrow(CannotManageTrafficException::class, 'Give them another goal before it stops being one.');

    Livewire::test(FunnelScreen::class, ['funnelId' => $this->voters->id])->assertSeeHtml('data-testid="funnel-flows"')->assertSee('The goal of “'.$of.'”');
    Livewire::test(FunnelList::class)->assertSee('Goal of 1 flow of a game');

    // A version keeps what the goal counted, and is no reason to keep the goal.
    liveGame($this->draft);
    flowForGoal('completed');
    app(DeleteFunnelAction::class)->handle($this->admin, $this->voters->id);

    expect(Funnel::query()->find($this->voters->id))->toBeNull()
        ->and(GameVersion::query()->sole()->flowGoal()->label())->toBe('Voted within a week');
});

it('gives the goals the game counts itself their own marks, whichever built-in goal is the same', function () {
    $offered = collect(BuiltInGoal::cases())->reject(fn (BuiltInGoal $goal): bool => $goal->ofFlow() !== null)->map->value->values()->all();

    expect($offered)->toBe(['published', 'returned', 'returned_week', 'signed_up', 'post_opened', 'voted', 'rated', 'voted_three', 'medal']);
});
