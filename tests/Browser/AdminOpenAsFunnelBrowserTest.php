<?php

use App\Enums\AnalyticsStep;
use App\Enums\FunnelStepType;
use App\Enums\FunnelWindow;
use App\Enums\TrafficCampaignStatus;
use App\Enums\TrafficChannel;
use App\Models\Funnel;
use App\Models\ProjectSettings;
use App\Models\TrafficCampaign;
use App\Models\TrafficSource;
use App\Models\User;
use Carbon\CarbonImmutable;

use function Pest\Laravel\actingAs;

/**
 * Goals and funnels on Analytics' other tabs, in a real browser: a goal
 * chosen over Overview's sources counted by itself into a column of its own,
 * kept in the address, at desktop and phone width, the table wider than its
 * card only inside it; the Acquisition funnel and a campaign's row opened in
 * the editor of a new funnel, which is saved from there.
 */
beforeEach(function () {
    config()->set(['analytics.funnels.enabled' => true, 'analytics.row_min_denominator' => 5]);
    ProjectSettings::factory()->create();
    actingAs(User::factory()->admin()->create());
    // Long enough ago for everyone's time to be over.
    $day = CarbonImmutable::now('UTC')->startOfDay()->subDays(20);
    $popads = TrafficSource::factory()->create(['name' => 'PopAds']);
    $this->campaign = TrafficCampaign::factory()->create(['source_id' => $popads->id, 'name' => 'US popunder', 'status' => TrafficCampaignStatus::Active]);
    $this->readers = keptFunnel('Opened a post', attributes: ['is_goal' => true, 'definition' => funnelOf([FunnelStepType::Landed, FunnelStepType::PostOpened], FunnelWindow::Day)->toArray()]);
    $ad = ['channel' => TrafficChannel::Network, 'source_id' => $popads->id, 'campaign_id' => $this->campaign->id, 'source_key' => 'paid:'.$popads->id, 'campaign_key' => 'paid:'.$this->campaign->id];

    foreach (['reddit:organic' => [10, 6, []], 'paid:'.$popads->id => [8, 2, $ad]] as $source => [$came, $opened, $of]) {
        foreach (range(1, $came) as $person) {
            $visit = analyticsVisit("{$source} {$person}", ['network_day' => $day->toDateString(), 'source_key' => $source, ...$of, ...($of === [] ? [] : ['click_hash' => hash('sha256', $source.$person)])]);
            $on = ['visit_id' => $visit->id, 'session_id' => $visit->id];
            moment(browserKey("{$source} {$person}"), AnalyticsStep::Arrived, $day->addMinutes($person), $on);

            if ($person <= $opened) {
                moment(browserKey("{$source} {$person}"), AnalyticsStep::PostOpened, $day->addMinutes(60 + $person), [...$on, 'subject' => 7]);
            }
        }
    }

    fillAnalyticsRollup();
    readMoments();
});

it('counts the goal chosen into a column of its own, kept in the address, and takes it away again', function (int $width) {
    $page = visitAdminEditor('/admin/analytics?period=30d', $width);
    $heads = "document.querySelectorAll('.rg-admin-analytics__sources [role=columnheader]').length";
    waitForScript($page, $heads, 8);
    $choose = function (string $goal) use ($page): void {
        $page->click('#rg-admin-analytics-goal');
        $item = "[...document.querySelectorAll('#rg-admin-analytics-goal-menu [role=menuitemradio]')].find((item) => item.checkVisibility() && item.textContent.trim() === ".json_encode($goal).')';
        waitForScript($page, $item.' !== undefined');
        $page->script($item.'.click()');
    };

    $choose('Opened a post');
    waitForScript($page, $heads, 9);
    waitForScript($page, "document.querySelector('[data-testid=\"source-goals-read-at\"]') !== null && document.querySelector('.rg-admin-source-goals__skeleton') === null", true, 15.0);

    expect($page->script("[...document.querySelectorAll('[data-testid=\"source-goal\"]')].map((cell) => cell.innerText.trim().replace(/\\s+/g, ' '))"))->toBe(['6 60.0%', '2 25.0%', '8 44.4%'])
        ->and($page->script('new URLSearchParams(location.search).get("goal")'))->toBe((string) $this->readers->id)
        ->and($page->script('document.documentElement.scrollWidth <= window.innerWidth'))->toBeTrue();

    // Drawn anew for another device, the column is read again, of its people.
    $choose('None');
    waitForScript($page, $heads, 8);
    expect($page->script("document.querySelector('[data-testid=\"source-goals\"]')"))->toBeNull()
        ->and($page->script('new URLSearchParams(location.search).has("goal")'))->toBeFalse();
    $page->assertNoJavascriptErrors();
})->with(['desktop' => 1440, 'phone' => 390]);

it('opens a card and a campaign’s row in the editor of a new funnel, and saves it from there', function () {
    $page = visitAdminEditor('/admin/analytics?period=30d', 1440);
    waitForScript($page, "document.querySelector('[data-testid=\"analytics-acquisition-as-funnel\"]') !== null");
    $page->script("document.querySelector('[data-testid=\"analytics-acquisition-as-funnel\"]').click()");
    waitForScript($page, "document.querySelector('.rg-admin-drawer input')?.value", 'Acquisition');
    expect($page->script('new URLSearchParams(location.search).get("build")'))->toBe('as-acquisition');

    $page->navigate('/admin/analytics?tab=campaigns&period=30d');
    $icon = "document.querySelector('[aria-label=\"Funnel for US popunder\"]')";
    waitForScript($page, $icon.' !== null');
    $page->script($icon.'.click()');
    waitForScript($page, "document.querySelector('.rg-admin-drawer input')?.value", 'US popunder → sign-up');
    $page->script("document.querySelector('[data-testid=\"funnel-save\"]').click()");

    eventually(fn () => expect(Funnel::query()->where('name', 'US popunder → sign-up')->first()?->counts()->audience->campaign)->toBe('paid:'.$this->campaign->id));
    waitForScript($page, 'new URLSearchParams(location.search).has("build") || new URLSearchParams(location.search).has("for[campaign]")', false);
    $page->assertNoJavascriptErrors();
});
