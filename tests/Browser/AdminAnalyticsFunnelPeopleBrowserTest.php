<?php

use App\Enums\AnalyticsStep;
use App\Enums\FunnelStepType;
use App\Enums\FunnelWindow;
use App\Enums\TrafficDevice;
use App\Models\ProjectSettings;
use App\Models\TrafficSource;
use App\Models\User;
use Carbon\CarbonImmutable;

use function Pest\Laravel\actingAs;

/**
 * Growth → Analytics → Funnels → the people of a step, in a real browser at
 * desktop and phone width: opened from the step over the funnel's screen with
 * the address naming them, narrowed by a value pressed and by the pickers,
 * paged with the focus on the list, a journey opened and come back from with
 * the focus on whose it was; a reload shows the same, and Escape closes it
 * with the focus on the step's button; a count cut off says so and is asked
 * for again; and nothing of it leaves the drawer at any width between.
 */
beforeEach(function () {
    config()->set('analytics.row_min_denominator', 10);
    ProjectSettings::factory()->create();
    actingAs($this->admin = User::factory()->admin()->create());
    $popads = TrafficSource::factory()->create(['name' => 'PopAds']);
    $day = CarbonImmutable::now('UTC')->startOfDay()->subDays(4);

    // Eighty who came four days ago, a minute apart: sixty stopped at once, ten after a post, ten signed up.
    foreach (range(1, 80) as $person) {
        $visit = analyticsVisit('came-'.$person, [
            'network_day' => $day->toDateString(),
            'arrived_at' => $day->addMinutes($person),
            'source_key' => $person % 4 === 0 ? 'google:organic' : 'paid:'.$popads->id,
            'device' => $person % 2 === 0 ? TrafficDevice::Desktop : TrafficDevice::Mobile,
            'country' => ['DE', 'US', 'BR', null][$person % 4],
            'landing_key' => $person % 3 === 0 ? 'posts.show' : 'feed',
        ]);
        $on = ['visit_id' => $visit->id, 'session_id' => $visit->id];
        moment(browserKey('came-'.$person), AnalyticsStep::Arrived, $day->addMinutes($person), $on);

        if ($person > 60) {
            moment(browserKey('came-'.$person), AnalyticsStep::PostOpened, $day->addMinutes(60 + $person), [...$on, 'subject' => 7]);
        }

        if ($person > 70) {
            moment(browserKey('came-'.$person), AnalyticsStep::SignedUp, $day->addMinutes(120 + $person), $on);
        }
    }

    fillAnalyticsRollup();
    readMoments();
    $this->funnel = keptFunnel('Ad to sign-up', attributes: ['definition' => funnelOf([FunnelStepType::Landed, FunnelStepType::PostOpened, FunnelStepType::SignedUp], FunnelWindow::Day)->toArray()]);
});

function waitForPeople(mixed $page): void
{
    waitForScript($page, "document.querySelector('[data-testid=\"funnel-people\"]') !== null && document.querySelector('[data-testid=\"funnel-people\"] .rg-admin-funnel__skeleton') === null", true, 15.0);
}

/** @return list<string> the parts of the drawer that are drawn past its edges, and the page where it is wider than the screen: none */
function funnelPeopleOverflow(mixed $page): array
{
    return $page->script(<<<'JS'
        (() => {
            const drawer = document.getElementById('rg-admin-funnel-people').getBoundingClientRect()
            const parts = [...document.querySelectorAll('#rg-admin-funnel-people :is(.rg-admin-funnel-people__top, .rg-admin-funnel-people__group, .rg-admin-funnel-people__row, .rg-admin-funnel-people__bar, .rg-admin-funnel-people__head, .rg-admin-drawer__footer) > *')]
                .filter((part) => part.getClientRects().length > 0)
                .filter((part) => part.getBoundingClientRect().right > drawer.right + 1 || part.getBoundingClientRect().left < drawer.left - 1)

            return [...parts.map((part) => part.outerHTML.slice(0, 120)), ...(document.documentElement.scrollWidth > window.innerWidth ? ['the page'] : [])]
        })()
    JS);
}

it('opens over the funnel from its step, narrows the list and pages it, all in the address', function (int $width) {
    $page = visitAdminEditor("/admin/analytics?tab=funnels&period=7d&funnel={$this->funnel->id}", $width);
    waitForScript($page, "document.querySelectorAll('[data-testid=\"funnel-who\"]').length", 3, 15.0);
    $page->click('#rg-admin-funnel-people-of-1');
    waitForPeople($page);

    expect($page->script("document.querySelector('[data-testid=\"funnel-people-about\"]').textContent"))->toBe('60 people did “Landed” and didn’t go on to “Opened a post” within 1 day: 75.0% of those whose time is over.')
        ->and($page->script("document.querySelectorAll('[data-testid=\"funnel-person\"]').length"))->toBe(50)
        ->and(funnelPeopleOverflow($page))->toBe([]);
    waitForScript($page, 'decodeURIComponent(location.search)', "?tab=funnels&period=7d&funnel={$this->funnel->id}&people[step]=1");

    // The next page, the focus on the list's own heading.
    $page->click('#rg-admin-funnel-people .rg-admin-pagination [aria-label="Next page"]');
    waitForScript($page, "document.querySelectorAll('[data-testid=\"funnel-person\"]').length", 10);
    waitForScript($page, 'document.activeElement.id', 'rg-admin-funnel-people-list');
    waitForScript($page, 'decodeURIComponent(location.search)', "?tab=funnels&period=7d&funnel={$this->funnel->id}&people[step]=1&people[page]=2");

    // Told apart by country, from the keyboard: the focus stays on what they are told apart by.
    $page->click('[data-testid="funnel-people-by"] [role="radio"]:nth-child(2)');
    waitForScript($page, "[...document.querySelectorAll('[data-testid=\"funnel-people-group\"] > span:first-child')].map((name) => name.textContent.trim()).sort().join()", 'Desktop,Mobile');
    waitForScript($page, "document.activeElement.closest('[data-testid=\"funnel-people-by\"]') !== null", true);
    $page->keys('[data-testid="funnel-people-by"] [role="radio"][aria-checked="true"]', 'ArrowRight');
    waitForScript($page, "[...document.querySelectorAll('[data-testid=\"funnel-people-group\"] > span:first-child')].map((name) => name.textContent.trim()).sort().join()", 'Brazil,Germany,Not recorded,United States');
    waitForScript($page, "document.activeElement.closest('[data-testid=\"funnel-people-by\"]')?.querySelector('[aria-checked=\"true\"]') === document.activeElement", true);

    // One of them pressed: the list is theirs alone, from its first page.
    $page->script("[...document.querySelectorAll('[data-testid=\"funnel-people-group\"]')].find((group) => group.textContent.includes('Germany')).click()");
    waitForScript($page, "document.querySelectorAll('[data-testid=\"funnel-person\"]').length", 15);
    waitForPeople($page);
    expect($page->script("document.querySelector('[data-testid=\"funnel-people-only-country\"]').value"))->toBe('DE')
        ->and($page->script("document.querySelectorAll('[data-testid=\"funnel-people-group\"][aria-pressed=\"true\"]').length"))->toBe(1);
    $page->select('[data-testid="funnel-people-only-landing"]', 'post');
    waitForScript($page, "document.querySelectorAll('[data-testid=\"funnel-person\"]').length", 5);
    waitForScript($page, 'decodeURIComponent(location.search)', "?tab=funnels&period=7d&funnel={$this->funnel->id}&people[step]=1&people[by]=country&people[country]=DE&people[landing]=post");

    // Reloaded, it is as it was; Escape closes it.
    $page->script('location.reload()');
    waitForScript($page, "document.querySelectorAll('[data-testid=\"funnel-person\"]').length", 5, 15.0);
    $page->click('@funnel-people-clear');
    waitForScript($page, "document.querySelectorAll('[data-testid=\"funnel-person\"]').length", 50);
    $page->keys('#rg-admin-funnel-people', 'Escape');
    waitForScript($page, "document.querySelector('[data-testid=\"funnel-people\"]')", null);
    waitForScript($page, 'location.search', '?tab=funnels&period=7d&funnel='.$this->funnel->id);

    // Opened from its button, closed by Escape: the focus is on the button again.
    $page->click('#rg-admin-funnel-people-of-1');
    waitForPeople($page);
    $page->keys('#rg-admin-funnel-people', 'Escape');
    waitForScript($page, 'document.activeElement.id', 'rg-admin-funnel-people-of-1');
    $page->assertNoJavaScriptErrors();
})->with([1440, 390]);

it('stays within the drawer at any width', function () {
    $page = visitAdminEditor("/admin/analytics?tab=funnels&period=7d&funnel={$this->funnel->id}&people[step]=1&people[by]=country", 640);
    waitForPeople($page);
    $overflow = [];

    foreach ([640, 700, 734, 768, 900, 1024, 1180] as $width) {
        $page->resize($width, 900);
        waitForScript($page, 'window.innerWidth', $width);
        $overflow[$width] = funnelPeopleOverflow($page);
    }

    expect(array_filter($overflow))->toBe([]);
});

it('says so when a count is cut off, and counts again', function () {
    $page = visitAdminEditor("/admin/analytics?tab=funnels&period=7d&funnel={$this->funnel->id}", 1440);
    waitForScript($page, "document.querySelectorAll('[data-testid=\"funnel-who\"]').length", 3, 15.0);
    // The next count never answers.
    $page->script(<<<'JS'
        (() => {
            const send = window.fetch
            window.fetch = (address, options) => String(options?.body).includes('readNext') ? Promise.reject(new TypeError('cut off')) : send(address, options)
            window.answerAgain = () => { window.fetch = send }
        })()
    JS);
    $page->click('#rg-admin-funnel-people-of-1');
    waitForScript($page, "document.querySelector('[data-testid=\"funnel-people-lost\"]')?.checkVisibility() ?? false", true, 15.0);

    $page->script('window.answerAgain()');
    $page->click('[data-testid="funnel-people-lost"] button');
    waitForPeople($page);
    expect($page->script("document.querySelectorAll('[data-testid=\"funnel-person\"]').length"))->toBe(50)
        ->and($page->script("document.querySelector('[data-testid=\"funnel-people-lost\"]')"))->toBeNull();
});

it('opens a journey and comes back to the same people, the focus on whose it was', function (int $width) {
    $page = visitAdminEditor("/admin/analytics?tab=funnels&period=7d&funnel={$this->funnel->id}", $width);
    waitForScript($page, "document.querySelectorAll('[data-testid=\"funnel-who\"]').length", 3, 15.0);
    $page->click('#rg-admin-funnel-people-of-2');
    waitForPeople($page);
    $page->script("document.querySelectorAll('[data-testid=\"funnel-person-journey\"]')[7].scrollIntoView({ block: 'center' })");
    $who = $page->script("document.querySelectorAll('[data-testid=\"funnel-person\"]')[7].querySelector('.rg-admin-funnel-people__id').textContent.trim()");
    expect($who)->toBe(visitorOf('came-63'));

    $page->script("document.querySelectorAll('[data-testid=\"funnel-person-journey\"]')[7].click()");
    waitForScript($page, "document.querySelector('[data-testid=\"analytics-journey-funnel\"] p')?.textContent", 'Stopped after “Opened a post” in “Ad to sign-up”: didn’t go on to “Signed up” within 1 day.', 15.0);
    expect($page->script('decodeURIComponent(location.search)'))->toContain('tab=journeys')->toContain('who='.$who)->toContain('people[step]=2')
        ->and($page->script("document.querySelector('[data-testid=\"funnel-people\"]')"))->toBeNull();

    $page->click('@analytics-journey-back');
    waitForPeople($page);
    waitForScript($page, "document.activeElement.closest('[data-testid=\"funnel-person\"]')?.querySelector('.rg-admin-funnel-people__id').textContent.trim()", $who);
    expect($page->script('decodeURIComponent(location.search)'))->toBe("?tab=funnels&period=7d&funnel={$this->funnel->id}&people[step]=2");
    $page->assertNoJavaScriptErrors();
})->with([1440, 390]);
