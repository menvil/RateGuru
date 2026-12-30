<?php

use App\Enums\BuiltInGoal;
use App\Enums\FunnelStepType;
use App\Enums\TrafficEvent;
use App\Enums\TrafficPostbackSkip;
use App\Enums\TrafficPostbackStatus;
use App\Enums\TrafficSourceStatus;
use App\Filament\Pages\TrafficSourcesPage;
use App\Livewire\Admin\CampaignGoals;
use App\Livewire\Admin\FunnelScreen;
use App\Livewire\Admin\GoalPostbacks;
use App\Models\Funnel;
use App\Models\Game;
use App\Models\TrafficCampaign;
use App\Models\TrafficPostbackRule;
use App\Models\TrafficSource;
use App\Models\User;
use App\Support\Analytics\Funnels\FunnelStep;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * A goal's own screen in Analytics → Funnels, Postbacks: the networks told of
 * it and their campaigns, what became of the clicks that brought it in the
 * page's days, and the latest of them; the way from there, and from Campaigns
 * by goal in Traffic sources, to a network's postbacks with one of the goal
 * begun.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 12:00:00'));
    config(['analytics.funnels.enabled' => true]);
    recordTraffic(postbacks: true);
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
    $this->source = TrafficSource::factory()->create(['name' => 'PopAds', 'attribution_days' => 7, 'click_id_ttl_hours' => 48]);
    $this->game = Game::factory()->create();
    $this->campaign = TrafficCampaign::factory()->create(['source_id' => $this->source->id, 'name' => 'US popunder']);
    readMoments();
    $this->voters = votersGoal();
});

/** The card's data over the last thirty days. */
function postbacksOf(Funnel $goal, array $given = [])
{
    return Livewire::test(GoalPostbacks::class, ['goalId' => $goal->id, 'period' => '30d', 'from' => '', 'to' => '', ...$given])->call('load');
}

/** The figures of the card's rows, by the ID the network gave each, or its campaign. */
function postbackFigures(Funnel $goal, array $given = []): array
{
    return collect(postbacksOf($goal, $given)->viewData('rows'))->mapWithKeys(fn (array $row): array => [$row['code'] ?? $row['campaign'] => array_intersect_key($row, array_flip(['reached', 'sent', 'late', 'notSent', 'forgotten']))])->all();
}

it('counts the clicks of each postback by what became of them', function () {
    $own = tellsOf($this->voters, ['campaign_id' => $this->campaign->id, 'goal_code' => 'VOTE']);
    $rest = tellsOf($this->voters, ['campaign_id' => TrafficCampaign::factory()->create(['source_id' => $this->source->id, 'name' => 'DE popunder'])->id, 'enabled' => false]);
    $us = ['campaign_id' => $this->campaign->id];
    broughtGoal($this->voters, 'ann', '18 10:00', TrafficPostbackStatus::Delivered, $us, $own);
    broughtGoal($this->voters, 'bob', '18 11:00', TrafficPostbackStatus::Delivered, $us, $own);
    broughtGoal($this->voters, 'cid', '19 10:00', TrafficPostbackStatus::Pending, $us, $own);
    broughtGoal($this->voters, 'dan', '19 11:00', TrafficPostbackSkip::ClickIdExpired, $us);
    broughtGoal($this->voters, 'eve', '19 12:00', TrafficPostbackStatus::Expired, $us, $own);
    broughtGoal($this->voters, 'fay', '19 13:00', TrafficPostbackSkip::KnownVisitor, $us);
    broughtGoal($this->voters, 'gus', '19 14:00', TrafficPostbackStatus::Failed, $us, $own);
    // Of no campaign: told of by a postback since removed. And one from before these days.
    broughtGoal($this->voters, 'hal', '19 15:00', null);
    broughtGoal($this->voters, 'ida', '01 10:00', TrafficPostbackStatus::Delivered, $us, $own);

    $card = postbacksOf($this->voters, ['period' => 'custom', 'from' => '2026-11-10', 'to' => '2026-11-20']);
    $rows = array_map(fn (array $row): array => array_intersect_key($row, array_flip(['campaign', 'state', 'code', 'takes', 'reached', 'sent', 'waiting', 'late', 'notSent'])), $card->viewData('rows'));

    expect($rows)->toBe([
        ['reached' => 7, 'sent' => 2, 'waiting' => 1, 'late' => 2, 'notSent' => 2, 'campaign' => 'US popunder', 'state' => 'on since 20 Nov, 10:00', 'code' => 'VOTE', 'takes' => '48 h'],
        ['reached' => 0, 'sent' => 0, 'waiting' => 0, 'late' => 0, 'notSent' => 0, 'campaign' => 'DE popunder', 'state' => 'off', 'code' => null, 'takes' => '48 h'],
        ['reached' => 1, 'sent' => 0, 'waiting' => 0, 'late' => 0, 'notSent' => 1, 'campaign' => 'No longer told', 'state' => null, 'code' => null, 'takes' => null],
    ])
        ->and($card->viewData('why'))->toEqualCanonicalizing([
            'The network no longer keeps the click ID' => 1, 'The network didn’t take it in time' => 1, 'A known visitor: not a new user' => 1, 'The network didn’t take it' => 1, 'Postbacks were switched off then' => 1,
        ]);

    $card->assertSee('US popunder')->assertSee('1 on the way')->assertSee('PopAds · off')->assertSeeHtml(e(TrafficSourcesPage::getUrl(['tab' => 'sources', 'edit' => $this->source->id, 'tell' => $this->voters->id.'-'.$this->campaign->id])));
    expect($rest->enabled)->toBeFalse();
});

it('counts a click under the postback that sent it, whichever would send it now', function () {
    $us = ['campaign_id' => $this->campaign->id];
    $old = tellsOf($this->voters, ['goal_code' => 'EVERY', 'enabled' => false, 'told_since' => null]);
    $new = tellsOf($this->voters, ['goal_code' => 'US', ...$us, 'position' => 1]);
    broughtGoal($this->voters, 'ann', '18 10:00', TrafficPostbackStatus::Delivered, $us, $old);
    broughtGoal($this->voters, 'bob', '18 11:00', TrafficPostbackStatus::Delivered, $us, $new);
    // By one removed since.
    broughtGoal($this->voters, 'cid', '18 12:00', TrafficPostbackStatus::Delivered, $us);
    $sent = ['reached' => 1, 'sent' => 1, 'late' => 0, 'notSent' => 0, 'forgotten' => 0];

    expect(postbackFigures($this->voters))->toBe(['US' => $sent, 'EVERY' => $sent, 'No longer told' => $sent]);
});

it('doesn’t say of a postback no longer kept that it wasn’t sent', function () {
    $rule = tellsOf($this->voters, ['goal_code' => 'VOTE', 'told_since' => CarbonImmutable::parse('2026-11-01')]);
    broughtGoal($this->voters, 'ann', '10 10:00', TrafficPostbackStatus::Delivered, by: $rule);
    broughtGoal($this->voters, 'bob', '10 11:00', TrafficPostbackSkip::KnownVisitor);
    broughtGoal($this->voters, 'cid', '10 12:00', null);
    $then = ['period' => 'custom', 'from' => '2026-11-10', 'to' => '2026-11-10'];
    expect(postbackFigures($this->voters, $then)['VOTE'])->toBe(['reached' => 3, 'sent' => 1, 'late' => 0, 'notSent' => 2, 'forgotten' => 0]);

    $this->travelTo(CarbonImmutable::parse('2027-02-25 12:00:00'));
    $this->artisan('traffic:purge-expired')->assertSuccessful();
    $card = postbacksOf($this->voters, $then)->assertSee('2 no longer kept');

    expect(postbackFigures($this->voters, $then)['VOTE'])->toBe(['reached' => 3, 'sent' => 0, 'late' => 0, 'notSent' => 1, 'forgotten' => 2])
        ->and($card->viewData('why'))->toBe(['A known visitor: not a new user' => 1])
        ->and(array_map(fn (array $click): string => $click['outcome']->label(), $card->viewData('latest')))->toBe(['No longer kept', 'Not sent', 'No longer kept']);
});

it('says for how long a network can be told of an account, and that the source sends nothing for now', function () {
    $this->source->update(['click_id_ttl_hours' => null]);
    tellsOf(builtIn(BuiltInGoal::Account));
    tellsOf($this->voters);
    $row = fn (Funnel $goal): array => array_intersect_key(postbacksOf($goal)->viewData('rows')[0], array_flip(['takes', 'state']));

    expect($row(builtIn(BuiltInGoal::Account)))->toBe(['state' => 'on since 20 Nov, 10:00', 'takes' => '14 days'])
        ->and($row($this->voters)['takes'])->toBe('7 days');

    $this->source->update(['status' => TrafficSourceStatus::Paused]);
    expect($row($this->voters)['state'])->toBe('the source is paused');
});

it('knows the networks told of every account by the site’s own milestone', function () {
    $account = builtIn(BuiltInGoal::Account);
    $rule = TrafficPostbackRule::factory()->create(['source_id' => $this->source->id, 'event' => TrafficEvent::Account]);
    $open = fn () => Livewire::withQueryParams(['tab' => 'sources', 'edit' => $this->source->id, 'tell' => $account->id])->test(TrafficSourcesPage::class);

    $card = postbacksOf($account)->assertSeeHtml('data-testid="goal-postbacks-accounts"')->assertSee('told to “PopAds”')->assertDontSee('no ad network is told of it');
    expect($card->viewData('networks')[0]['hint'])->toBe('It is told of every account already');
    postbacksOf($this->voters)->assertDontSeeHtml('data-testid="goal-postbacks-accounts"');

    // On or off, it is what the editor opens at: a second would tell of each account twice.
    expect($open()->assertSeeHtml('x-init="pane = \'postbacks\'"')->get('draft')['rules'])->toHaveCount(1);
    $rule->update(['enabled' => false]);
    expect($open()->get('draft')['rules'])->toHaveCount(1);
    postbacksOf($account)->assertDontSeeHtml('data-testid="goal-postbacks-accounts"');
});

it('waits for the screen to be in a browser, and says when it couldn’t be read', function () {
    $given = ['goalId' => $this->voters->id, 'period' => '30d', 'from' => '', 'to' => ''];
    tellsOf($this->voters);
    $card = Livewire::test(GoalPostbacks::class, $given)->assertSeeHtml('wire:init="load"')->assertSee('Reading…')->assertDontSeeHtml('data-testid="goal-postback"');
    $card->call('load')->assertDontSeeHtml('wire:init')->assertSeeHtml('data-testid="goal-postback"');

    DB::listen(fn (QueryExecuted $query) => throw_if(str_contains($query->sql, 'long_ago'), new RuntimeException('Too long.')));
    Livewire::test(GoalPostbacks::class, $given)->call('load')->assertOk()->assertSee('couldn’t be read');
});

it('says it couldn’t be read when the goal itself can’t be', function () {
    $card = Livewire::test(GoalPostbacks::class, ['goalId' => $this->voters->id, 'period' => '30d', 'from' => '', 'to' => '']);
    DB::listen(fn (QueryExecuted $query) => throw_if(str_contains($query->sql, '"is_goal"') || str_contains($query->sql, '`is_goal`'), new RuntimeException('Not now.')));

    $card->call('load')->assertOk()->assertSee('couldn’t be read');
});

it('is for administrators alone, on its own too, and for as long as they are', function () {
    $given = ['goalId' => $this->voters->id, 'period' => '30d', 'from' => '', 'to' => ''];
    $card = Livewire::test(GoalPostbacks::class, $given);
    $this->actingAs(User::factory()->moderator()->create());

    $card->call('load')->assertForbidden();
    Livewire::test(GoalPostbacks::class, $given)->assertForbidden();
});

it('reads the names in the goal’s steps once, however many postbacks are at a step', function () {
    $goal = keptFunnel('Played, then voted', [FunnelStepType::Landed, FunnelStep::of(FunnelStepType::GameStarted, ['game' => $this->game->id]), FunnelStepType::Voted], ['is_goal' => true]);
    $names = 0;
    DB::listen(function (QueryExecuted $query) use (&$names): void {
        $names += (int) preg_match('/from ["`]games["`]/', $query->sql);
    });
    $draw = function () use ($goal, &$names): int {
        app()->forgetScopedInstances();
        $names = 0;
        postbacksOf($goal)->assertSee('At step 2 · Started a game: '.$this->game->title);

        return $names;
    };
    tellsOf($goal, ['goal_step' => 2]);
    $ofOne = $draw();

    foreach (range(1, 3) as $n) {
        tellsOf($goal, ['goal_step' => 2, 'campaign_id' => TrafficCampaign::factory()->create(['source_id' => $this->source->id])->id]);
    }

    expect($ofOne)->toBeGreaterThan(0)->and($draw())->toBe($ofOne);
});

it('lists the latest clicks that got there, how long after the click and what the network was told', function () {
    tellsOf($this->voters);
    foreach (range(1, 9) as $hour) {
        broughtGoal($this->voters, 'early'.$hour, '02 0'.$hour.':00', TrafficPostbackStatus::Delivered);
    }
    broughtGoal($this->voters, 'ann', '19 10:00', TrafficPostbackStatus::Delivered, ['campaign_id' => $this->campaign->id]);
    broughtGoal($this->voters, 'bob', '19 11:00', TrafficPostbackSkip::NoClickId);

    // Whatever the days on screen.
    $latest = postbacksOf($this->voters, ['period' => 'today'])->assertSee('19 Nov, 11:05')->viewData('latest');

    expect($latest)->toHaveCount(10)
        ->and(array_slice(array_map(fn (array $click): array => [$click['at'], $click['took'], $click['from'], $click['outcome']->label(), $click['why']], $latest), 0, 2))->toBe([
            ['19 Nov, 11:05', '5 min', 'PopAds', 'Not sent', 'No click ID to report'],
            ['19 Nov, 10:05', '5 min', 'PopAds · US popunder', 'Sent', null],
        ]);
});

it('says at which step a network is told, that postbacks are off, and that nobody is told', function () {
    postbacksOf($this->voters)->assertSee('None: this goal is only watched here')->assertDontSeeHtml('data-testid="goal-postback"');

    $long = keptFunnel('Opened, then voted', [FunnelStepType::Landed, FunnelStepType::PostOpened, FunnelStepType::Voted], ['is_goal' => true]);
    tellsOf($long, ['goal_step' => 2]);
    postbacksOf($long)->assertSee('At step 2 · Opened a post')->assertDontSeeHtml('data-testid="goal-postbacks-off"');

    recordTraffic(postbacks: false);
    postbacksOf($long)->assertSeeHtml('data-testid="goal-postbacks-off"');
});

it('is on the screen of a goal alone, and drawn anew as the figures are refreshed', function () {
    $given = fn (Funnel $funnel): array => ['funnelId' => $funnel->id, 'period' => '30d', 'from' => '', 'to' => ''];
    Livewire::test(FunnelScreen::class, $given($this->voters))->assertSeeLivewire(GoalPostbacks::class);
    Livewire::test(FunnelScreen::class, $given(keptFunnel('A plain funnel', [FunnelStepType::Landed, FunnelStepType::Voted])))->assertDontSeeLivewire(GoalPostbacks::class);

    $screen = Livewire::test(FunnelScreen::class, $given($this->voters));
    $key = $screen->viewData('postbacks')['key'];
    $this->travel(1)->minutes();
    expect($screen->call('refreshFigures')->viewData('postbacks')['key'])->not->toBe($key);
});

it('offers the networks that haven’t ended, and none for a goal archived', function () {
    TrafficSource::factory()->create(['name' => 'Ended network', 'status' => TrafficSourceStatus::Ended]);
    $another = TrafficSource::factory()->create(['name' => 'ExoClick']);
    tellsOf($this->voters, ['campaign_id' => $this->campaign->id]);

    expect(postbacksOf($this->voters)->viewData('networks'))->toBe([
        ['name' => 'ExoClick', 'hint' => null, 'href' => TrafficSourcesPage::getUrl(['tab' => 'sources', 'edit' => $another->id, 'tell' => $this->voters->id])],
        ['name' => 'PopAds', 'hint' => 'It has one for 1 campaign', 'href' => TrafficSourcesPage::getUrl(['tab' => 'sources', 'edit' => $this->source->id, 'tell' => $this->voters->id])],
    ]);

    $this->voters->forceFill(['archived_at' => now()])->save();
    expect(postbacksOf($this->voters)->viewData('networks'))->toBeNull();
    TrafficPostbackRule::query()->delete();
    postbacksOf($this->voters)->assertSee('A goal in the archive is told to nobody');
});

it('opens a network’s postbacks with one of the goal begun, off, unless the clicks have theirs', function () {
    TrafficPostbackRule::factory()->create(['source_id' => $this->source->id, 'event' => TrafficEvent::Account, 'url_template' => 'https://pb.example.com/c?id={click_id}&g={goal_code}']);
    $open = fn (string $tell) => Livewire::withQueryParams(['tab' => 'sources', 'edit' => $this->source->id, 'tell' => $tell])->test(TrafficSourcesPage::class);

    $page = $open($this->voters->id.'-'.$this->campaign->id)->assertSeeHtml('x-init="pane = \'postbacks\'"');
    expect($page->get('draft')['rules'])->toHaveCount(2)
        ->and($page->get('draft')['rules'][1])->toBe(['id' => null, 'event' => 'funnel_goal', 'goal_code' => '', 'needs_event' => '', 'url_template' => 'https://pb.example.com/c?id={click_id}&g={goal_code}', 'enabled' => false, 'goal_id' => (string) $this->voters->id, 'goal_step' => '', 'campaign_id' => (string) $this->campaign->id])
        ->and(TrafficPostbackRule::query()->count())->toBe(1);

    // Saved, it is there: neither the address nor a reload begins another.
    $page->set('draft.rules.1.enabled', true)->call('saveSource')->assertHasNoErrors()->assertDispatched('postbacks-changed')->assertSet('tell', '');
    expect($open($this->voters->id.'-'.$this->campaign->id)->get('draft')['rules'])->toHaveCount(2)
        // For every campaign it is another postback.
        ->and($open((string) $this->voters->id)->get('draft')['rules'])->toHaveCount(3);

    // Of a goal archived, what is there already, to be removed; for every campaign as for one.
    $this->voters->forceFill(['archived_at' => now()])->save();
    expect($open((string) $this->voters->id)->assertSet('tell', (string) $this->voters->id)->get('draft')['rules'])->toHaveCount(2);

    // Another archived, one that isn't, a campaign of another source, and nothing a goal's ID can be: the source alone.
    $archived = keptFunnel('Archived', attributes: ['is_goal' => true, 'archived_at' => now()]);
    $theirs = TrafficCampaign::factory()->create();
    $kept = builtIn(BuiltInGoal::Voted)->id;
    foreach ([(string) $archived->id, '999999', 'x', '1.2', '1-2-3', '-1', $kept.'-', $kept.'--34', $kept.'-0', $kept.'-x', $kept.'-'.$theirs->id] as $tell) {
        expect($open($tell)->assertSet('tell', '')->get('draft')['rules'])->toHaveCount(2);
    }

    $page->call('closeEditor')->assertSet('edit', '')->assertSet('tell', '');
});

it('says beside each campaign whether its network is told of its goal, and leads to where it is', function () {
    $us = $this->campaign;
    $de = TrafficCampaign::factory()->create(['source_id' => $this->source->id, 'name' => 'DE popunder', 'goal_id' => $this->voters->id]);
    TrafficSource::factory()->placement()->create(['name' => 'A banner']);
    $told = function (): array {
        app()->forgetScopedInstances();

        return collect(Livewire::test(CampaignGoals::class, ['period' => '30d', 'from' => '', 'to' => '', 'where' => [], 'stage' => 'all', 'goal' => CampaignGoals::OWN, 'with' => ''])->call('readNext')->viewData('rows'))->mapWithKeys(fn (array $row): array => [$row['name'] => $row['told']['of'].($row['told']['but'] === null ? '' : ': '.$row['told']['but'])])->all();
    };
    foreach ([$us, $de] as $campaign) {
        paidVisit('of '.$campaign->name, '19 10:00', visit: ['campaign_id' => $campaign->id]);
    }

    expect($told())->toBe(['DE popunder' => 'nothing', 'US popunder' => 'nothing']);

    // Of whatever each game's goal is; then of the account, which is what a campaign without a goal of its own is judged by.
    TrafficPostbackRule::factory()->create(['source_id' => $this->source->id, 'event' => TrafficEvent::Goal]);
    expect($told())->toBe(['DE popunder' => 'game', 'US popunder' => 'game']);
    TrafficPostbackRule::factory()->create(['source_id' => $this->source->id, 'event' => TrafficEvent::Account]);
    expect($told())->toBe(['DE popunder' => 'game', 'US popunder' => 'goal']);

    $rule = tellsOf($this->voters, ['campaign_id' => $us->id]);
    expect($told()['DE popunder'])->toBe('game');
    $rule->update(['campaign_id' => $de->id]);
    expect($told()['DE popunder'])->toBe('goal');

    // Said where nothing is sent for now, whatever is on.
    $this->source->update(['status' => TrafficSourceStatus::Paused]);
    expect($told()['DE popunder'])->toBe('goal: The source is paused');
    $this->source->update(['status' => TrafficSourceStatus::Active]);
    recordTraffic(postbacks: false);
    expect($told()['DE popunder'])->toBe('goal: All postbacks are off');

    $rule->delete();
    Livewire::test(TrafficSourcesPage::class)->dispatch('tell-network', source: $this->source->id, goal: $this->voters->id, campaign: $de->id)
        ->assertSet('edit', (string) $this->source->id)->assertSet('tell', $this->voters->id.'-'.$de->id)
        ->assertSet('draft.rules.2.goal_id', (string) $this->voters->id);

    // Asked for no campaign there can be, it begins none for all of them.
    foreach ([-34, 0, '', 'x', $de->id + 1000] as $campaign) {
        Livewire::test(TrafficSourcesPage::class)->dispatch('tell-network', source: $this->source->id, goal: $this->voters->id, campaign: $campaign)
            ->assertSet('tell', '')->assertCount('draft.rules', 2);
    }
});
