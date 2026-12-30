<?php

use App\Actions\Analytics\ArchiveFunnelAction;
use App\Actions\Analytics\DeleteFunnelAction;
use App\Actions\Analytics\SaveFunnelAction;
use App\Actions\Analytics\UnarchiveFunnelAction;
use App\Actions\Traffic\RecordGoalsReachedAction;
use App\Actions\Traffic\SaveTrafficSourceAction;
use App\Actions\Traffic\TellGoalsReachedAction;
use App\Enums\AnalyticsStep;
use App\Enums\BuiltInGoal;
use App\Enums\FunnelOrder;
use App\Enums\FunnelStepType;
use App\Enums\TrafficEvent;
use App\Enums\TrafficKnownReason;
use App\Enums\TrafficPostbackSkip;
use App\Enums\TrafficPostbackStatus;
use App\Enums\TrafficSourceStatus;
use App\Exceptions\Traffic\CannotManageTrafficException;
use App\Filament\Pages\TrafficSourcesPage;
use App\Livewire\Admin\FunnelList;
use App\Livewire\Admin\FunnelScreen;
use App\Models\AnalyticsMoment;
use App\Models\AnalyticsRollupState;
use App\Models\Funnel;
use App\Models\Game;
use App\Models\Post;
use App\Models\TrafficCampaign;
use App\Models\TrafficConversion;
use App\Models\TrafficPostback;
use App\Models\TrafficPostbackRule;
use App\Models\TrafficPriceSet;
use App\Models\TrafficSource;
use App\Models\TrafficVisit;
use App\Models\TrafficVisitDetail;
use App\Models\TrafficVisitGoal;
use App\Models\User;
use App\Support\Analytics\Funnels\FunnelStep;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * The networks told of the goals of Analytics → Funnels
 * (docs/architecture/traffic.md, "Postbacks of a goal"): once a click, of
 * what is reached from the moment the postback is on, with the reasons no
 * postback is sent kept; what a source's editor takes; and what becomes of
 * the postbacks as their goal is archived, changed or deleted.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 12:00:00'));
    config(['analytics.funnels.enabled' => true]);
    recordTraffic(postbacks: true);
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
    $this->source = TrafficSource::factory()->create(['name' => 'PopAds']);
    $this->game = Game::factory()->create();
    readMoments();
    $this->voters = votersGoal();
});

/** A postback of the goal on the source, on since ten in the morning. */
function tellsOf(Funnel $goal, array $attributes = []): TrafficPostbackRule
{
    return TrafficPostbackRule::factory()->create([
        'source_id' => test()->source->id, 'event' => TrafficEvent::FunnelGoal, 'goal_id' => $goal->id, 'enabled' => true, 'told_since' => CarbonImmutable::parse('2026-11-20 10:00:00'),
        'url_template' => 'https://pb.example.com/c?id={click_id}&e={event}&v={value}', ...$attributes,
    ]);
}

/** A paid click with its network's ID that did the steps told a minute apart. */
function clickThatDid(string $browser, string $at, array $did, array $visit = [], ?string $clickId = 'CLICK'): TrafficVisit
{
    $click = paidVisit($browser, $at, $did, visit: ['campaign_id' => null, ...$visit]);
    TrafficVisitDetail::query()->forceCreate(['visit_id' => $click->id, 'click_id' => $clickId, 'landing_path' => '/', 'created_at' => now()]);

    return $click;
}

function tellGoals(): int
{
    app()->forgetScopedInstances();

    return app(TellGoalsReachedAction::class)->handle(microtime(true) + 10);
}

/** The source saved as its editor holds it, with these postbacks. */
function savePostbacks(array ...$rules): TrafficSource
{
    $page = Livewire::test(TrafficSourcesPage::class)->call('openEditor', (string) test()->source->id);

    return app(SaveTrafficSourceAction::class)->handle(test()->admin, test()->source->id, $page->get('draft')['source'], array_map(fn (array $rule): array => [
        'event' => 'funnel_goal', 'goal_code' => '', 'needs_event' => '', 'goal_step' => '', 'campaign_id' => '', 'url_template' => 'https://pb.example.com/c?id={click_id}', 'enabled' => true, ...$rule,
    ], $rules));
}

/** What the source's editor says of the fields when it isn't saved. */
function whyNotSaved(array ...$rules): array
{
    try {
        savePostbacks(...$rules);
    } catch (ValidationException $refused) {
        return array_map(fn (array $said): string => $said[0], $refused->errors());
    }

    return [];
}

it('tells the network once of a goal its click brought, worth its price', function () {
    priceGoals([$this->voters->id => '0.10']);
    tellsOf($this->voters);
    $click = clickThatDid('ann', '20 11:00', [AnalyticsStep::PostVoted]);
    clickThatDid('bob', '20 11:00', [AnalyticsStep::PostOpened]);

    expect(tellGoals())->toBe(1)
        ->and(tellGoals())->toBe(0);

    // Voted again: the click brought the goal already.
    moment(browserKey('ann'), AnalyticsStep::PostVoted, '20 11:40', ['visit_id' => $click->id, 'subject' => 9]);
    expect(tellGoals())->toBe(0);

    $told = TrafficConversion::query()->sole();
    $postback = TrafficPostback::query()->sole();

    expect($told->only(['visit_id', 'goal_id', 'goal_step', 'postback_skip']))->toBe(['visit_id' => $click->id, 'goal_id' => $this->voters->id, 'goal_step' => null, 'postback_skip' => null])
        ->and($told->event)->toBe(TrafficEvent::FunnelGoal)
        ->and($told->value)->toBe('0.10000000')
        ->and($told->occurred_at->toDateTimeString())->toBe('2026-11-20 11:01:00')
        ->and($postback->status)->toBe(TrafficPostbackStatus::Pending)
        ->and($postback->url)->toBe('https://pb.example.com/c?id={click_id}&e=funnel_goal&v=0.1');
});

it('tells nothing that was reached before the postback was on, and nothing while it is off', function () {
    $rule = tellsOf($this->voters);
    clickThatDid('early', '20 09:30', [AnalyticsStep::PostVoted]);

    expect(tellGoals())->toBe(0);

    $rule->forceFill(['enabled' => false, 'told_since' => null])->save();
    clickThatDid('meanwhile', '20 11:00', [AnalyticsStep::PostVoted]);

    expect(tellGoals())->toBe(0)
        ->and(AnalyticsRollupState::current()->goals_told_to)->toBeNull();

    // On again from noon: what was reached while it was off stays untold.
    $rule->forceFill(['enabled' => true, 'told_since' => now()])->save();
    expect(tellGoals())->toBe(0);
    $this->travel(1)->hour();
    readMoments();
    $late = clickThatDid('late', '20 12:30', [AnalyticsStep::PostVoted]);

    expect(tellGoals())->toBe(1)
        ->and(TrafficConversion::query()->pluck('visit_id')->all())->toBe([$late->id]);
});

it('tells nothing of a click that brought the goal before the postback was on, when it brings it again', function () {
    tellsOf($this->voters);
    clickThatDid('ann', '20 09:58', [AnalyticsStep::PostVoted, AnalyticsStep::PostVoted, AnalyticsStep::PostVoted]);

    expect(tellGoals())->toBe(0)
        ->and(TrafficConversion::query()->exists())->toBeFalse();
});

it('tells of no goal while funnels are off, nor of one archived or no longer a goal', function (Closure $change) {
    tellsOf($this->voters);
    clickThatDid('ann', '20 11:00', [AnalyticsStep::PostVoted]);
    $change($this->voters);

    expect(tellGoals())->toBe(0)
        ->and(TrafficConversion::query()->count())->toBe(0);
})->with([
    'funnels switched off' => [fn () => config(['analytics.funnels.enabled' => false])],
    'archived' => [fn (Funnel $goal) => $goal->forceFill(['archived_at' => now()])->save()],
    'no longer a goal' => [fn (Funnel $goal) => $goal->forceFill(['is_goal' => false])->save()],
]);

it('tells of a goal at a step on the way, once, worth what the visit is worth so far', function () {
    $goal = keptFunnel('Read, then voted', [FunnelStepType::Landed, FunnelStepType::PostOpened, FunnelStepType::Voted], ['is_goal' => true]);
    priceGoals([$goal->id => '5']);
    tellsOf($goal, ['goal_step' => 2]);
    $click = clickThatDid('ann', '20 11:00', [AnalyticsStep::PostOpened]);

    expect(tellGoals())->toBe(1);

    moment(browserKey('ann'), AnalyticsStep::PostVoted, '20 11:20', ['visit_id' => $click->id]);

    expect(tellGoals())->toBe(0)
        ->and(TrafficConversion::query()->sole()->only(['goal_step', 'value']))->toBe(['goal_step' => 2, 'value' => '0.00000000'])
        ->and(TrafficConversion::query()->sole()->goalTold())->toBe('Read, then voted · step 2');
});

it('tells each campaign’s clicks by its own postback, and none of a campaign without one', function () {
    $campaigns = TrafficCampaign::factory()->count(3)->create(['source_id' => $this->source->id]);
    $rules = $campaigns->take(2)->map(fn (TrafficCampaign $campaign, int $turn): TrafficPostbackRule => tellsOf($this->voters, ['campaign_id' => $campaign->id, 'position' => $turn, 'url_template' => 'https://pb.example.com/'.$turn.'?id={click_id}']));
    $clicks = $campaigns->map(fn (TrafficCampaign $campaign, int $turn): TrafficVisit => clickThatDid('browser'.$turn, '20 11:00', [AnalyticsStep::PostVoted], ['campaign_id' => $campaign->id]));

    expect(tellGoals())->toBe(2)
        ->and(TrafficPostback::query()->orderBy('id')->pluck('rule_id')->all())->toBe($rules->pluck('id')->all())
        ->and(TrafficConversion::query()->orderBy('id')->pluck('visit_id')->all())->toBe($clicks->take(2)->pluck('id')->all());
});

it('counts a goal the network can’t be told of, and says why it isn’t sent', function (TrafficPostbackSkip $why, array $visit, array $source, ?string $clickId) {
    $this->source->forceFill($source)->save();
    tellsOf($this->voters);
    clickThatDid('ann', '20 10:30', [AnalyticsStep::PostOpened, AnalyticsStep::PostOpened, AnalyticsStep::PostVoted], $visit, $clickId);

    expect(tellGoals())->toBe(1)
        ->and(TrafficConversion::query()->sole()->postback_skip)->toBe($why)
        ->and(TrafficPostback::query()->count())->toBe(0);
})->with([
    'no click ID' => [TrafficPostbackSkip::NoClickId, [], [], null],
    'after the window' => [TrafficPostbackSkip::WindowClosed, ['holds_until' => '2026-11-20 10:32:00'], [], 'CLICK'],
    'the source is paused' => [TrafficPostbackSkip::SourceInactive, [], ['status' => TrafficSourceStatus::Paused], 'CLICK'],
]);

it('gives a goal that ends in an account the days an account has after the window', function () {
    $goal = builtIn(BuiltInGoal::Account);
    tellsOf($goal);
    clickThatDid('ann', '20 10:30', [AnalyticsStep::SignedUp, AnalyticsStep::Confirmed], ['holds_until' => '2026-11-20 10:31:30']);

    expect(tellGoals())->toBe(1)
        ->and(TrafficConversion::query()->sole()->postback_skip)->toBeNull();
});

it('tells of a goal the worth of the visit has counted already', function () {
    priceGoals([$this->voters->id => '0.10']);
    goalChances(array_fill_keys([$this->voters->id, builtIn(BuiltInGoal::Account)->id, builtIn(BuiltInGoal::Published)->id, builtIn(BuiltInGoal::ReturnedWeek)->id], ['opened' => 0.1]));
    countByGoals();
    tellsOf($this->voters);
    clickThatDid('ann', '20 11:00', [AnalyticsStep::PostVoted]);
    app()->forgetScopedInstances();
    app(RecordGoalsReachedAction::class)->handle(microtime(true) + 10);

    expect(tellGoals())->toBe(1);
});

it('tells of a goal whose times share what they counted, recorded already', function () {
    $thrice = keptFunnel('Three votes', [FunnelStepType::Landed, FunnelStep::of(FunnelStepType::Voted, ['times' => 3])], ['is_goal' => true]);
    priceGoals([$thrice->id => '0.10']);
    goalChances(array_fill_keys(Funnel::query()->where('is_goal', true)->pluck('id')->all(), ['opened' => 0.1]));
    countByGoals();
    tellsOf($thrice);
    $click = clickThatDid('ann', '20 11:00', []);

    foreach ([1, 2, 3] as $minute) {
        moment(browserKey('ann'), AnalyticsStep::PostVoted, '20 11:0'.$minute, ['visit_id' => $click->id, 'subject' => $minute]);
    }

    app()->forgetScopedInstances();
    app(RecordGoalsReachedAction::class)->handle(microtime(true) + 10);

    expect(TrafficVisitGoal::query()->where('visit_id', $click->id)->where('goal_id', $thrice->id)->exists())->toBeTrue()
        ->and(tellGoals())->toBe(1);
});

it('tells once of what one person did, whichever click it is credited to', function () {
    tellsOf($this->voters);
    clickThatDid('ann', '20 10:30', []);
    $later = clickThatDid('ann', '20 11:00', [AnalyticsStep::PostVoted]);
    clickThatDid('bob', '20 11:00', []);
    expect(tellGoals())->toBe(1)->and(TrafficConversion::query()->sole()->visit_id)->toBe($later->id);

    // They sign in to an account they had: the click told is a known visitor's, and the vote falls to the one before.
    $later->forceFill(['known' => true, 'known_reason' => TrafficKnownReason::Login])->save();
    moment(browserKey('ann'), AnalyticsStep::PostOpened, '20 11:30', ['visit_id' => $later->id]);
    moment(browserKey('bob'), AnalyticsStep::PostVoted, '20 11:01');

    // Somebody else's vote of the same second is told of.
    expect(tellGoals())->toBe(1)
        ->and(TrafficPostback::query()->count())->toBe(2)
        ->and(TrafficConversion::query()->whereIn('visit_id', TrafficVisit::query()->where('visitor_hash', $later->visitor_hash)->select('id'))->count())->toBe(1);
});

it('tells each source’s clicks by its own postback, worth the country’s share of the price', function () {
    priceGoals([$this->voters->id => '0.10']);
    $theirs = TrafficSource::factory()->create(['name' => 'Another']);
    $silent = TrafficSource::factory()->create(['name' => 'No postback']);
    tellsOf($this->voters, ['goal_code' => 'OURS', 'url_template' => 'https://pb.example.com/?g={goal_code}&v={value}&id={click_id}']);
    tellsOf($this->voters, ['goal_code' => 'THEIRS', 'source_id' => $theirs->id, 'url_template' => 'https://pb.example.com/?g={goal_code}&v={value}&id={click_id}']);
    clickThatDid('ann', '20 11:00', [AnalyticsStep::PostVoted], ['worth_percent' => 50]);
    clickThatDid('bob', '20 11:00', [AnalyticsStep::PostVoted], ['source_id' => $theirs->id]);
    clickThatDid('cat', '20 11:00', [AnalyticsStep::PostVoted], ['source_id' => $silent->id]);

    expect(tellGoals())->toBe(2)
        ->and(TrafficPostback::query()->orderBy('id')->pluck('url', 'source_id')->all())->toBe([
            $this->source->id => 'https://pb.example.com/?g=OURS&v=0.05&id={click_id}',
            $theirs->id => 'https://pb.example.com/?g=THEIRS&v=0.1&id={click_id}',
        ]);
});

it('tells of an account at the price of one', function () {
    tellsOf(builtIn(BuiltInGoal::Account));
    clickThatDid('ann', '20 11:00', [AnalyticsStep::SignedUp, AnalyticsStep::Confirmed]);

    expect(tellGoals())->toBe(1)
        ->and((float) TrafficConversion::query()->sole()->value)->toBe((float) TrafficPriceSet::current()->account_price)->toBeGreaterThan(0.0);
});

it('tells nothing by a postback switched off while the goals were looked for', function () {
    $rule = tellsOf($this->voters);
    clickThatDid('ann', '20 11:00', [AnalyticsStep::PostVoted]);
    TrafficVisit::retrieved(fn () => TrafficPostbackRule::query()->whereKey($rule->id)->update(['enabled' => false, 'told_since' => null]));

    expect(tellGoals())->toBe(0)->and(TrafficConversion::query()->exists())->toBeFalse();
});

it('looks no further back than what may still be told of, however long the postback is on', function () {
    tellsOf($this->voters, ['told_since' => CarbonImmutable::parse('2026-10-01')]);
    $old = clickThatDid('ann', '02 11:00', [AnalyticsStep::PostVoted]);
    clickThatDid('bob', '12 11:00', [AnalyticsStep::PostVoted]);
    $lately = clickThatDid('cat', '14 11:00', [AnalyticsStep::PostVoted]);
    $fails = true;
    DB::listen(function (QueryExecuted $query) use (&$fails): void {
        throw_if($fails && str_contains($query->sql, 'reached_at'), new RuntimeException('Too long.'));
    });

    // Where it begins, as nothing is told yet.
    tellGoals();
    expect(AnalyticsRollupState::current()->goals_told_to)->toBe((int) AnalyticsMoment::query()->where('visit_id', $old->id)->max('id'));

    $fails = false;
    expect(tellGoals())->toBe(1)->and(TrafficConversion::query()->pluck('visit_id')->all())->toBe([$lately->id]);
});

it('goes on without a goal that can no longer be counted, and tells the others', function () {
    $broken = keptFunnel('Broken', attributes: ['is_goal' => true, 'definition' => ['steps' => 'none']]);
    tellsOf($broken);
    tellsOf($this->voters, ['position' => 1]);
    clickThatDid('ann', '20 11:00', [AnalyticsStep::PostVoted]);

    expect(tellGoals())->toBe(1);
});

it('begins to tell of a goal from the moment the postback is switched on, turned to another goal, or on again', function () {
    savePostbacks(['goal_id' => $this->voters->id, 'enabled' => false]);
    $rule = TrafficPostbackRule::query()->sole();
    expect($rule->told_since)->toBeNull();

    savePostbacks(['id' => $rule->id, 'goal_id' => $this->voters->id]);
    expect($rule->refresh()->told_since->toDateTimeString())->toBe('2026-11-20 12:00:00')
        ->and($rule->only(['goal_id', 'goal_step', 'campaign_id']))->toBe(['goal_id' => $this->voters->id, 'goal_step' => null, 'campaign_id' => null]);

    // Another address: it goes on.
    $this->travel(5)->minutes();
    savePostbacks(['id' => $rule->id, 'goal_id' => $this->voters->id, 'url_template' => 'https://pb.example.com/other?id={click_id}']);
    expect($rule->refresh()->told_since->toDateTimeString())->toBe('2026-11-20 12:00:00');

    savePostbacks(['id' => $rule->id, 'goal_id' => builtIn(BuiltInGoal::Account)->id]);
    expect($rule->refresh()->told_since->toDateTimeString())->toBe('2026-11-20 12:05:00');

    // Of an event of the visit's own again: nothing of the goal is kept.
    savePostbacks(['id' => $rule->id, 'event' => 'started', 'goal_id' => $this->voters->id, 'goal_step' => '2']);
    expect($rule->refresh()->only(['goal_id', 'goal_step', 'campaign_id', 'told_since']))->toBe(['goal_id' => null, 'goal_step' => null, 'campaign_id' => null, 'told_since' => null]);
});

it('says what is wrong with a postback of a goal where it is', function () {
    $three = keptFunnel('Read, then voted', [FunnelStepType::Landed, FunnelStepType::PostOpened, FunnelStepType::Voted], ['is_goal' => true]);
    $archived = keptFunnel('Old', attributes: ['is_goal' => true, 'archived_at' => now()]);
    $watched = keptFunnel('Only watched');
    $theirs = TrafficCampaign::factory()->create();

    expect(whyNotSaved([]))->toBe(['rules.0.goal_id' => 'Choose the goal it tells of.'])
        ->and(whyNotSaved(['goal_id' => $watched->id]))->toBe(['rules.0.goal_id' => 'Choose the goal it tells of.'])
        ->and(whyNotSaved(['goal_id' => $archived->id])['rules.0.goal_id'])->toStartWith('This goal is archived.')
        ->and(whyNotSaved(['goal_id' => $archived->id, 'enabled' => false]))->toBe([])
        ->and(whyNotSaved(['goal_id' => $three->id, 'goal_step' => '2']))->toBe([])
        ->and(whyNotSaved(['goal_id' => $three->id, 'goal_step' => '1']))->toHaveKey('rules.0.goal_step')
        ->and(whyNotSaved(['goal_id' => $three->id, 'goal_step' => '3']))->toHaveKey('rules.0.goal_step')
        ->and(whyNotSaved(['goal_id' => $three->id, 'campaign_id' => (string) $theirs->id]))->toHaveKey('rules.0.campaign_id');
});

it('lets one postback a click tell of one goal', function () {
    [$one, $other] = TrafficCampaign::factory()->count(2)->create(['source_id' => $this->source->id])->all();
    $goal = ['goal_id' => $this->voters->id];
    $second = 'https://pb.example.com/second?id={click_id}';

    expect(whyNotSaved($goal, [...$goal, 'url_template' => $second])['rules.1.goal_id'])->toContain('one postback a click for one goal')
        ->and(whyNotSaved([...$goal, 'campaign_id' => (string) $one->id], [...$goal, 'url_template' => $second]))->toHaveKey('rules.1.goal_id')
        ->and(whyNotSaved([...$goal, 'campaign_id' => (string) $one->id], [...$goal, 'campaign_id' => (string) $other->id]))->toBe([])
        ->and(whyNotSaved($goal, [...$goal, 'url_template' => $second, 'enabled' => false]))->toBe([]);
});

it('tells of an account by its goal or by its event, not by both', function () {
    $account = ['goal_id' => builtIn(BuiltInGoal::Account)->id];
    $event = ['event' => 'account', 'url_template' => 'https://pb.example.com/account?id={click_id}'];

    expect(whyNotSaved($event, $account)['rules.1.goal_id'])->toContain('one postback for one account')
        ->and(whyNotSaved([...$event, 'enabled' => false], $account))->toBe([])
        ->and(whyNotSaved($event, [...$account, 'enabled' => false]))->toBe([])
        ->and(whyNotSaved($event, ['goal_id' => $this->voters->id]))->toBe([]);
});

it('refuses a goal or a campaign that is no number', function () {
    expect(whyNotSaved(['goal_id' => [$this->voters->id]]))->toHaveKey('rules.0.goal_id')
        ->and(whyNotSaved(['goal_id' => $this->voters->id, 'campaign_id' => ['1']]))->toHaveKey('rules.0.campaign_id');
});

it('switches the postbacks of a goal off as it is archived, and never on by itself', function () {
    $rule = tellsOf($this->voters);
    app(ArchiveFunnelAction::class)->handle($this->admin, $this->voters->id);

    expect($rule->refresh()->only(['enabled', 'told_since']))->toBe(['enabled' => false, 'told_since' => null]);

    app(UnarchiveFunnelAction::class)->handle($this->admin, $this->voters->id);
    expect($rule->refresh()->enabled)->toBeFalse();
});

it('refuses a source’s editor opened before the goal was archived, which holds its postback as it was', function () {
    $other = TrafficSource::factory()->create();
    $rule = tellsOf($this->voters);
    $page = Livewire::test(TrafficSourcesPage::class)->call('openEditor', (string) $this->source->id);
    app(ArchiveFunnelAction::class)->handle($this->admin, $this->voters->id);
    app(UnarchiveFunnelAction::class)->handle($this->admin, $this->voters->id);
    $page->call('saveSource');

    expect($rule->refresh()->enabled)->toBeFalse()
        // Of a source with none of its postbacks nothing changed.
        ->and($other->refresh()->lock_version)->toBe(1)
        ->and($this->source->refresh()->lock_version)->toBe(2);
});

it('keeps a goal a network has a postback of', function () {
    tellsOf($this->voters, ['enabled' => false, 'told_since' => null]);
    $saved = fn (bool $goal) => app(SaveFunnelAction::class)->handle($this->admin, $this->voters->id, ['name' => $this->voters->name, 'definition' => $this->voters->definition, 'is_goal' => $goal], $this->voters->lock_version);

    expect(fn () => app(DeleteFunnelAction::class)->handle($this->admin, $this->voters->id))->toThrow(CannotManageTrafficException::class, 'has a postback to “PopAds”')
        ->and(fn () => $saved(false))->toThrow(CannotManageTrafficException::class, 'has a postback to “PopAds”');

    Livewire::test(FunnelList::class)->assertSee('Postback to PopAds')->assertSee('offered nowhere; its postbacks are switched off');
    Livewire::test(FunnelScreen::class, ['funnelId' => $this->voters->id])->assertSee('Postback to “PopAds”')->assertSee('offered nowhere; its postbacks are switched off');
});

it('tells by the new steps from the moment a goal is changed, and keeps the step a postback is sent at', function () {
    $goal = keptFunnel('Read, then voted', [FunnelStepType::Landed, FunnelStepType::PostOpened, FunnelStepType::Voted], ['is_goal' => true]);
    $rule = tellsOf($goal, ['goal_step' => 2]);
    $save = fn (array $definition, string $name = 'Read, then voted') => app(SaveFunnelAction::class)->handle($this->admin, $goal->id, ['name' => $name, 'definition' => $definition, 'is_goal' => true], $goal->refresh()->lock_version);

    $save($goal->definition, 'Read and voted');
    expect($rule->refresh()->told_since->toDateTimeString())->toBe('2026-11-20 10:00:00');

    $save(funnelOf([FunnelStepType::Landed, FunnelStepType::PostOpened, FunnelStepType::SignedUp])->toArray());
    expect($rule->refresh()->told_since->toDateTimeString())->toBe('2026-11-20 12:00:00')
        ->and(fn () => $save(funnelOf([FunnelStepType::Landed, FunnelStepType::Voted])->toArray()))->toThrow(CannotManageTrafficException::class, 'is sent at step 2')
        ->and(fn () => $save([...funnelOf([FunnelStepType::Landed, FunnelStepType::PostOpened, FunnelStepType::Voted])->toArray(), 'order' => FunnelOrder::AnyOrder->value]))->toThrow(CannotManageTrafficException::class);
});

it('offers the goals, their steps and the campaigns in the source’s editor', function () {
    $goal = keptFunnel('Read, then voted', [FunnelStepType::Landed, FunnelStepType::PostOpened, FunnelStepType::Voted], ['is_goal' => true]);
    keptFunnel('Only watched');
    $campaign = TrafficCampaign::factory()->create(['source_id' => $this->source->id, 'name' => 'Tier 1 pops']);
    $this->source->forceFill(['attribution_days' => 2])->save();

    $page = Livewire::test(TrafficSourcesPage::class)->call('openEditor', (string) $this->source->id)
        ->call('addRule')
        ->assertSee('A goal from Funnels')
        ->set('draft.rules.0.event', 'funnel_goal')
        ->assertSeeInOrder(['Choose a goal', 'Read, then voted', 'Voted within a week', 'Built in'])
        ->assertDontSee('Only watched')
        ->assertSee('Tier 1 pops')
        ->set('draft.rules.0.goal_id', (string) $goal->id)
        ->assertSee('Step 2 · ')
        // A week to vote, two days to be told in.
        ->assertSee('This goal can take 7 days, and a click of this source counts for 2 days.')
        ->set('draft.rules.0.goal_step', '2')
        ->set('draft.rules.0.goal_id', (string) $this->voters->id)
        ->assertSet('draft.rules.0.goal_step', '')
        ->set('draft.rules.0.campaign_id', (string) $campaign->id)
        ->set('draft.rules.0.url_template', 'https://pb.example.com/c?id={click_id}')
        ->set('draft.rules.0.enabled', true)
        ->call('saveSource')
        ->assertHasNoErrors();

    $rule = TrafficPostbackRule::query()->sole();
    expect($rule->only(['goal_id', 'goal_step', 'campaign_id', 'enabled']))->toBe(['goal_id' => $this->voters->id, 'goal_step' => null, 'campaign_id' => $campaign->id, 'enabled' => true]);

    $page->call('openEditor', (string) $this->source->id)->assertSet('draft.rules.0.goal_id', (string) $this->voters->id)->assertSet('draft.rules.0.campaign_id', (string) $campaign->id);
});

it('says a goal can be too late by the step it is sent at, as only a whole one that ends in an account has the days of one', function () {
    $goal = keptFunnel('Voted, then an account', [FunnelStepType::Landed, FunnelStepType::Voted, FunnelStepType::Confirmed], ['is_goal' => true]);
    $this->source->forceFill(['attribution_days' => 1])->save();

    Livewire::test(TrafficSourcesPage::class)->call('openEditor', (string) $this->source->id)
        ->call('addRule')
        ->set('draft.rules.0.event', 'funnel_goal')
        ->set('draft.rules.0.goal_id', (string) $goal->id)
        ->assertDontSee('This goal can take')
        ->set('draft.rules.0.goal_step', '2')
        ->assertSee('This goal can take 7 days, and a click of this source counts for 1 day.')
        ->set('draft.rules.0.goal_step', '')
        ->assertDontSee('This goal can take');
});

it('keeps a postback at another step beside one of the same goal and address, one of the two on', function () {
    $goal = ['goal_id' => keptFunnel('Read, then voted', [FunnelStepType::Landed, FunnelStepType::PostOpened, FunnelStepType::Voted], ['is_goal' => true])->id];

    expect(whyNotSaved([...$goal, 'goal_step' => '2'], [...$goal, 'enabled' => false]))->toBe([])
        ->and(TrafficPostbackRule::query()->orderBy('position')->get()->map->only(['goal_step', 'enabled'])->all())->toBe([['goal_step' => 2, 'enabled' => true], ['goal_step' => null, 'enabled' => false]])
        ->and(whyNotSaved([...$goal, 'goal_step' => '2'], $goal)['rules.1.goal_id'])->toContain('one postback a click for one goal')
        ->and(whyNotSaved([...$goal, 'goal_step' => '2'], [...$goal, 'goal_step' => '2', 'enabled' => false])['rules.1.url_template'])->toContain('already sends this address')
        ->and(whyNotSaved($goal, [...$goal, 'goal_step' => '0', 'enabled' => false])['rules.1.url_template'])->toContain('already sends this address');
});

it('offers no goal while funnels are switched off', function () {
    config(['analytics.funnels.enabled' => false]);

    Livewire::test(TrafficSourcesPage::class)->call('openEditor', (string) $this->source->id)->call('addRule')->assertDontSee('A goal from Funnels');
});

it('names the goal in the logs', function () {
    tellsOf($this->voters);
    clickThatDid('ann', '20 11:00', [AnalyticsStep::PostVoted]);
    tellGoals();

    Livewire::test(TrafficSourcesPage::class)->call('load')->call('showTab', 'logs')->assertSee('Voted within a week');
});

it('looks for the goals each minute, as the steps are written', function () {
    tellsOf($this->voters);
    $click = clickThatDid('ann', '20 11:00', []);
    AnalyticsRollupState::query()->delete();
    $this->artisan('analytics:refresh-visits')->assertSuccessful();
    app()->forgetScopedInstances();
    $this->artisan('analytics:refresh-visits')->assertSuccessful();

    expect(AnalyticsRollupState::current()->goals_told_to)->not->toBeNull()
        ->and(TrafficConversion::query()->exists())->toBeFalse();

    // A guest's vote on the page it landed on, as the site records one.
    $this->travel(1)->minute();
    analyticsVisitPost($click, Post::factory()->published()->create()->id, ['first_at' => now(), 'waiting_vote_at' => now()]);
    TrafficVisit::query()->whereKey($click->id)->update(['last_seen_at' => now()]);
    app()->forgetScopedInstances();
    $this->artisan('analytics:refresh-visits')->expectsOutputToContain('Found 1 goals of clicks')->assertSuccessful();

    expect(TrafficConversion::query()->sole()->only(['visit_id', 'goal_id']))->toBe(['visit_id' => $click->id, 'goal_id' => $this->voters->id])
        ->and(TrafficPostback::query()->sole()->status)->toBe(TrafficPostbackStatus::Pending);
});
