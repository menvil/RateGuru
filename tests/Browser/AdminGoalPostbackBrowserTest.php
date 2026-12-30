<?php

use App\Enums\FunnelStepType;
use App\Enums\TrafficEvent;
use App\Models\TrafficCampaign;
use App\Models\TrafficPostbackRule;
use App\Models\TrafficSource;
use App\Models\User;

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
