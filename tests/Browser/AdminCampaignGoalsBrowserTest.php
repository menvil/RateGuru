<?php

use App\Enums\AnalyticsStep;
use App\Enums\FunnelStepType;
use App\Enums\FunnelWindow;
use App\Enums\TrafficCampaignStatus;
use App\Enums\TrafficChannel;
use App\Models\ProjectSettings;
use App\Models\TrafficCampaign;
use App\Models\TrafficSource;
use App\Models\User;
use Carbon\CarbonImmutable;

use function Pest\Laravel\actingAs;

/**
 * Traffic sources → Campaigns, Campaigns by goal, in a real browser: the table
 * read by itself after the page is drawn, at desktop and phone width, wider
 * than its panel only inside it; another goal chosen, and one put beside it,
 * kept in the address; and a campaign opened from its row, given a goal of its
 * own, judged by it the moment it is saved.
 */
beforeEach(function () {
    config()->set(['analytics.funnels.enabled' => true, 'analytics.row_min_denominator' => 5]);
    ProjectSettings::factory()->create();
    actingAs(User::factory()->admin()->create());
    // Long enough ago for everyone's time to be over, whatever the goal gives.
    $day = CarbonImmutable::now('UTC')->startOfDay()->subDays(20);
    $source = TrafficSource::factory()->create(['name' => 'PopAds']);
    $this->readers = keptFunnel('Opened a post', attributes: ['is_goal' => true, 'definition' => funnelOf([FunnelStepType::Landed, FunnelStepType::PostOpened], FunnelWindow::Day)->toArray()]);

    foreach (['US popunder, adults, evening hours' => [10, 6], 'DE popunder' => [8, 2]] as $name => [$came, $opened]) {
        $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'name' => $name, 'status' => TrafficCampaignStatus::Active]);

        foreach (range(1, $came) as $person) {
            $visit = analyticsVisit("{$name} {$person}", [
                'network_day' => $day->toDateString(), 'channel' => TrafficChannel::Network, 'source_id' => $source->id, 'campaign_id' => $campaign->id,
                'click_hash' => hash('sha256', $name.$person), 'source_key' => 'paid:'.$source->id, 'campaign_key' => 'paid:'.$campaign->id, 'spend' => '0.30',
            ]);
            $on = ['visit_id' => $visit->id, 'session_id' => $visit->id];
            moment(browserKey("{$name} {$person}"), AnalyticsStep::Arrived, $day->addMinutes($person), $on);

            if ($person <= $opened) {
                moment(browserKey("{$name} {$person}"), AnalyticsStep::PostOpened, $day->addMinutes(60 + $person), [...$on, 'subject' => 7]);
            }
        }
    }

    fillAnalyticsRollup();
    readMoments();
});

/** The rows of the table as they read, each cell on one line, once every figure of it is read. */
function campaignGoalRows(mixed $page): array
{
    waitForScript($page, "document.querySelector('[data-testid=\"campaign-goals-read-at\"]') !== null && document.querySelector('.rg-admin-campaign-goals__skeleton') === null", true, 15.0);

    return $page->script(<<<'JS'
        [...document.querySelectorAll('[data-testid="campaign-goals-row"]')].map((row) => [...row.children].slice(1).map((cell) => cell.innerText.trim().replace(/\s+/g, ' ')))
    JS);
}

/** Chooses a goal in one of the two menus over the table. */
function chooseGoal(mixed $page, string $menu, string $goal): void
{
    $page->click($menu);
    $item = "[...document.querySelectorAll('{$menu}-menu [role=menuitemradio]')].find((item) => item.checkVisibility() && item.textContent.trim() === ".json_encode($goal).')';
    waitForScript($page, $item.' !== undefined');
    $page->script($item.'.click()');
}

it('counts every campaign’s goal by itself, then the goal chosen and another beside it, each kept in the address', function (int $width) {
    $page = visitAdminEditor('/admin/traffic-sources?tab=campaigns&period=30d', $width);

    // Nobody signed up: every campaign's own goal is the confirmed account.
    expect(campaignGoalRows($page))->toBe([
        ['Account confirmed As every campaign', '10', '$3.00', '0', '0.0%', '—'],
        ['Account confirmed As every campaign', '8', '$2.40', '0', '0.0%', '—'],
    ]);

    chooseGoal($page, '#rg-admin-traffic-goal', 'Opened a post');
    waitForScript($page, "document.querySelector('.rg-admin-campaign-goals__table')?.textContent.includes('Reached “Opened a post”')");
    expect(array_map(fn (array $row): array => array_slice($row, 3), campaignGoalRows($page)))->toBe([['6', '60.0%', '$0.500'], ['2', '25.0%', '$1.20']]);

    chooseGoal($page, '#rg-admin-traffic-goal-with', 'Each campaign’s own');
    waitForScript($page, "document.querySelectorAll('.rg-admin-campaign-goals__table [role=columnheader]').length", 10);
    expect(array_map(fn (array $row): array => array_slice($row, 3), campaignGoalRows($page)))->toBe([['6', '60.0%', '$0.500', '0', '0.0%', '—'], ['2', '25.0%', '$1.20', '0', '0.0%', '—']])
        ->and($page->script('new URLSearchParams(location.search).get("goal") + " " + new URLSearchParams(location.search).get("beside")'))->toBe($this->readers->id.' own')
        // Two goals fit a desktop's panel whole; on a phone the table scrolls inside it, and the page never does.
        ->and($page->script("(({scrollWidth, clientWidth}) => scrollWidth <= clientWidth)(document.querySelector('.rg-admin-campaign-goals .rg-admin-table__scroll'))"))->toBe($width > 1000)
        ->and($page->script('document.documentElement.scrollWidth <= document.documentElement.clientWidth'))->toBeTrue()
        ->and($page->script("(() => { const panel = document.querySelector('[data-testid=\"traffic-campaign-goals\"]').getBoundingClientRect(); return panel.left >= 0 && panel.right <= document.documentElement.clientWidth })()"))->toBeTrue();
})->with(['desktop' => 1440, 'phone' => 390]);

it('opens a campaign from its row and judges it by the goal it is given the moment it is saved', function () {
    $page = visitAdminEditor('/admin/traffic-sources?tab=campaigns&period=30d');
    campaignGoalRows($page);

    $page->click('[data-testid="campaign-goals"] [aria-label="Open campaign DE popunder"]');
    waitForScript($page, "document.querySelector('#rg-admin-campaign-goal')?.checkVisibility() === true");
    $page->select('#rg-admin-campaign-goal', (string) $this->readers->id)->press('Save');

    waitForScript($page, "document.querySelectorAll('[data-testid=\"campaign-goals-row\"]')[1]?.innerText.includes('Its own')");
    expect(array_map(fn (array $row): array => array_slice($row, 3), campaignGoalRows($page)))->toBe([['0', '0.0%', '—'], ['2', '25.0%', '$1.20']])
        // Its panel, still open, has the change in its history.
        ->and($page->script("document.body.innerText.includes('Judged by the goal “Opened a post”')"))->toBeTrue();
});
