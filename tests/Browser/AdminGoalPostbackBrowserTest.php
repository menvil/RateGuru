<?php

use App\Enums\FunnelStepType;
use App\Enums\TrafficEvent;
use App\Enums\TrafficPostbackSkip;
use App\Enums\TrafficPostbackStatus;
use App\Models\Game;
use App\Models\TrafficCampaign;
use App\Models\TrafficPostbackRule;
use App\Models\TrafficSource;
use App\Models\User;
use Carbon\CarbonImmutable;

use function Pest\Laravel\actingAs;

/*
 * A postback of a goal of Analytics → Funnels, added in its source's editor
 * (docs/architecture/traffic.md, "Postbacks of a goal").
 */
it('adds a postback of a goal at a step on the way, for one campaign', function (int $width) {
    config(['analytics.funnels.enabled' => true]);
    actingAs(User::factory()->admin()->create());
    readMoments();
    $goal = keptFunnel('Read a post, then voted', [FunnelStepType::Landed, FunnelStepType::PostOpened, FunnelStepType::Voted], ['is_goal' => true]);
    $source = TrafficSource::factory()->create(['name' => 'PopAds', 'attribution_days' => 2]);
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'name' => 'Tier 1 pops']);
    $page = visitAdminEditor('/admin/traffic-sources?tab=sources&edit='.$source->id, $width);
    $editor = '#rg-admin-traffic-source';
    $select = fn (string $label): string => "[data-testid=\"traffic-rule-goal\"] select[aria-label=\"{$label}\"]";

    waitForScript($page, "document.querySelector('{$editor} [role=\"tab\"][aria-selected=\"true\"]') !== null");
    $page->click($editor.' [role="tab"]:has-text("Postbacks")');
    $page->click($editor.' button:has-text("Add postback"):visible');
    waitForScript($page, "document.querySelector('{$editor} select[aria-label=\"Event\"]')?.checkVisibility() ?? false", true, 10.0);
    $page->select($editor.' select[aria-label="Event"]', TrafficEvent::FunnelGoal->value);
    waitForScript($page, "document.querySelector('[data-testid=\"traffic-rule-goal\"]') !== null", true, 10.0);
    expect($page->script("document.querySelector('{$select('Send')}').disabled"))->toBeTrue();

    $page->select($select('Goal'), (string) $goal->id);
    waitForScript($page, "document.querySelector('{$select('Send')}').disabled", false, 10.0);
    // A week to vote, two days for the network to be told in.
    waitForScript($page, "document.querySelector('[data-testid=\"traffic-rule-late\"]')?.textContent.includes('a click of this source counts for 2 days')", true, 10.0);
    $page->select($select('Send'), '2');
    $page->select($select('For'), (string) $campaign->id);
    $page->fill('#rg-admin-rule-url-0', 'https://pb.example.com/c?id={click_id}');
    expect($page->script('document.documentElement.scrollWidth <= window.innerWidth'))->toBeTrue();
    $page->script("document.querySelector('[data-testid=\"traffic-rule-goal\"]').scrollIntoView({ block: 'center' })");
    $page->screenshot(filename: "goal-postback-{$width}");
    $page->click($editor.' button:has-text("Save"):visible');

    eventually(fn () => expect(TrafficPostbackRule::query()->where('source_id', $source->id)->first()?->only(['goal_id', 'goal_step', 'campaign_id', 'enabled']))
        ->toBe(['goal_id' => $goal->id, 'goal_step' => 2, 'campaign_id' => $campaign->id, 'enabled' => false]));
    $page->assertNoJavaScriptErrors();
})->with([1440, 390]);

it('leads from a goal, and from a campaign not told of its own, to the network’s postbacks with one begun', function (int $width) {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 12:00:00'));
    config(['analytics.funnels.enabled' => true]);
    recordTraffic(postbacks: true);
    actingAs(User::factory()->admin()->create());
    readMoments();
    $this->source = TrafficSource::factory()->create(['name' => 'PopAds', 'attribution_days' => 7, 'click_id_ttl_hours' => 48]);
    $this->game = Game::factory()->create();
    $goal = votersGoal();
    $told = TrafficCampaign::factory()->create(['source_id' => $this->source->id, 'name' => 'US popunder', 'external_id' => '1001', 'goal_id' => $goal->id]);
    $other = TrafficCampaign::factory()->create(['source_id' => $this->source->id, 'name' => 'DE popunder', 'external_id' => '1002', 'goal_id' => $goal->id]);
    $rule = tellsOf($goal, ['campaign_id' => $told->id, 'goal_code' => 'VOTE']);
    foreach ([TrafficPostbackStatus::Delivered, TrafficPostbackStatus::Delivered, TrafficPostbackStatus::Pending, TrafficPostbackSkip::ClickIdExpired, TrafficPostbackSkip::KnownVisitor] as $hour => $became) {
        broughtGoal($goal, 'visitor '.$hour, '19 1'.$hour.':00', $became, ['campaign_id' => $told->id], $rule);
    }
    paidVisit('of the other', '19 16:00', visit: ['campaign_id' => $other->id]);

    $page = visitAdminEditor('/admin/analytics?tab=funnels&period=30d&funnel='.$goal->id, $width);
    waitForScript($page, "document.querySelectorAll('[data-testid=\"goal-click\"]').length", 5, 15.0);
    waitForScript($page, "document.querySelector('[data-testid=\"funnel-counting\"]') === null", true, 15.0);
    expect($page->script("document.querySelector('[data-testid=\"goal-postback\"]').textContent.replace(/\\s+/g, ' ')"))->toContain('US popunder')->toContain('1 on the way')
        ->and($page->script('document.documentElement.scrollWidth <= window.innerWidth'))->toBeTrue()
        // At the card's right edge, however wide it is beside the text.
        ->and($page->script(<<<'JS'
            (() => {
                const head = document.querySelector('[data-testid="goal-postbacks"] .rg-admin-funnel__card-head')

                return Math.round(head.getBoundingClientRect().right - parseFloat(getComputedStyle(head).paddingRight) - document.querySelector('[data-testid="goal-tell"]').getBoundingClientRect().right)
            })()
        JS))->toBe(0);
    $page->script("document.querySelector('[data-testid=\"goal-postbacks\"]').scrollIntoView({ block: 'start' })");
    $page->screenshot(filename: "goal-postbacks-card-{$width}");

    $page->click('[data-testid="goal-tell"] button');
    clickAndWaitForNewPage($page, '[data-testid="goal-tell"] [role="menuitem"]:has-text("PopAds")');
    $editor = '#rg-admin-traffic-source';
    waitForScript($page, "document.querySelectorAll('{$editor} [data-testid=\"traffic-rule-goal\"]').length", 2, 15.0);
    waitForScript($page, "[...document.querySelectorAll('{$editor} [data-testid=\"traffic-rule-goal\"] select[aria-label=\"Goal\"]')].every((select) => select.checkVisibility() && select.value === '{$goal->id}')", true, 10.0);

    // From the campaign, for it alone.
    $page->navigate('/admin/traffic-sources?tab=campaigns&period=30d');
    $tell = 'button[aria-label^="Tell the network of DE popunder"]';
    waitForScript($page, "document.querySelector('{$tell}') !== null && document.querySelector('[data-testid=\"campaign-goals-counting\"]') === null", true, 15.0);
    $page->script("document.querySelector('[data-testid=\"campaign-goals\"]').scrollIntoView({ block: 'center' })");
    $page->screenshot(filename: "campaign-goals-told-{$width}");
    $page->click($tell);
    waitForScript($page, "document.querySelectorAll('{$editor} [data-testid=\"traffic-rule-goal\"] select[aria-label=\"For\"]')[1]?.checkVisibility() ?? false", true, 15.0);
    expect($page->script("document.querySelectorAll('{$editor} select[aria-label=\"For\"]')[1].value"))->toBe((string) $other->id);
    $page->screenshot(filename: "goal-postback-begun-{$width}");
    $page->click($editor.' button:has-text("Save"):visible');

    eventually(fn () => expect(TrafficPostbackRule::query()->where('campaign_id', $other->id)->first()?->only(['goal_id', 'enabled']))->toBe(['goal_id' => $goal->id, 'enabled' => false]));
    waitForScript($page, "new URL(location.href).searchParams.has('tell')", false, 10.0);
    // Where the administrator was, not back at the source's first pane.
    expect($page->script("document.querySelector('{$editor} [role=\"tab\"][aria-selected=\"true\"]').textContent.trim()"))->toContain('Postbacks');
    $page->assertNoJavaScriptErrors();
})->with([1440, 390]);
