<?php

use App\Enums\AnalyticsStep;
use App\Enums\FunnelStepType;
use App\Enums\TrafficChannel;
use App\Enums\TrafficDevice;
use App\Models\Game;
use App\Models\GameVersion;
use App\Models\ProjectSettings;
use App\Models\TrafficPriceSet;
use App\Models\TrafficSource;
use App\Models\TrafficStepValue;
use App\Models\TrafficVisitStay;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;

use function Pest\Laravel\actingAs;

/**
 * Traffic sources → Value in a real browser: another goal given a price beside
 * the three the site's prices name and saved with them, and each step's worth
 * by the goals beside today's, narrowed to a game and a device — at desktop
 * and phone width, the table wider than its card only inside it; and the worth
 * switched to count by them, and back; and a step set by hand, from the pencil
 * of the game's Value tab to the list and off it.
 */
beforeEach(function () {
    config()->set('analytics.funnels.enabled', true);
    ProjectSettings::factory()->create();
    actingAs(User::factory()->admin()->create());
    $came = CarbonImmutable::now('UTC')->startOfDay()->subDays(40);
    $source = TrafficSource::factory()->create(['name' => 'PopAds']);
    $game = Game::factory()->create(['title' => 'Trust your eyes']);
    GameVersion::factory()->create(['game_id' => $game->id, 'round_count' => 4]);
    $this->voters = keptFunnel('Voted within a week of coming to the site', [FunnelStepType::Landed, FunnelStepType::Voted], ['is_goal' => true]);

    // Forty clicks: twenty started, ten confirmed an account, four of those published a post, and eight others voted.
    foreach (range(1, 40) as $n) {
        $at = $came->addMinutes($n);
        $visit = analyticsVisit("p{$n}", [
            'arrived_at' => $at, 'network_day' => $came->toDateString(), 'channel' => TrafficChannel::Network, 'source_id' => $source->id, 'game_id' => $game->id, 'device' => TrafficDevice::Mobile, 'country' => 'US',
            'click_hash' => hash('sha256', "p{$n}"), 'source_key' => 'paid:'.$source->id, 'holds_until' => $at->addDay(),
            'started_at' => $n <= 20 ? $at : null, 'signup_at' => $n <= 10 ? $at : null, 'account_at' => $n <= 10 ? $at : null, 'post_published_at' => $n <= 4 ? $at : null,
        ]);
        $did = [
            AnalyticsStep::Arrived,
            ...($n <= 10 ? [AnalyticsStep::SignedUp, AnalyticsStep::Confirmed] : []),
            ...($n <= 4 ? [AnalyticsStep::FirstPost] : []),
            ...($n > 30 && $n <= 38 ? [AnalyticsStep::PostVoted] : []),
        ];

        foreach ($did as $minute => $step) {
            moment(browserKey("p{$n}"), $step, $at->addMinutes($minute), ['visit_id' => $visit->id, 'session_id' => $visit->id]);
        }
    }

    // The stays under a click are kept by then: who came back would have been seen to.
    TrafficVisitStay::query()->create(['visit_id' => $visit->id, 'began_at' => $came->addHours(5), 'last_at' => $came->addHours(5)]);
    fillAnalyticsRollup();
    readMoments();
    priceGoals([$this->voters->id => '0.10']);
    Artisan::call('traffic:work-out-worth');
});

/** The steps of the comparison as they read, each cell on one line. */
function comparedSteps(mixed $page): array
{
    return $page->script(<<<'JS'
        [...document.querySelectorAll('[data-testid="step-worth"] [role="row"][data-testid]')].map((row) => [...row.children].map((cell) => cell.innerText.trim().replace(/\s+/g, ' ')))
    JS);
}

it('shows what each step is worth both ways, narrowed to a game and a device', function (int $width) {
    $page = visitAdminEditor('/admin/traffic-sources?tab=value', $width);
    waitForScript($page, "document.querySelectorAll('[data-testid=\"step-worth\"] [role=\"row\"][data-testid]').length", 4, 15.0);

    expect(comparedSteps($page)[0])->toBe(['Page opened', '$0.225', '$0.245', '+$0.0200 +8.9%', '25% $0.125 today 25%', '10% $0.100 today 10%', '0.00% $0 today 0.00%', '20% $0.0200 today —'])
        ->and($page->script('document.documentElement.scrollWidth <= document.documentElement.clientWidth'))->toBeTrue();
    $page->screenshot(fullPage: true, filename: "step-worth-{$width}");

    chooseFromFilter($page, '#rg-admin-step-worth-device', 'Desktop');
    waitForScript($page, "document.querySelector('[data-testid=\"step-worth\"]').textContent.includes('from 0 visits of this slice')", true, 10.0);
    chooseFromFilter($page, '#rg-admin-step-worth-of', 'Trust your eyes');
    waitForScript($page, "document.querySelector('[data-testid=\"step-worth\"]').textContent.includes('lean on the level above')", true, 10.0);
})->with([1440, 390]);

it('takes the page’s width, no figure running into the one beside it', function (int $width, bool $anotherGoal) {
    // A long goal's name widens the table: without it the width is the page's all the same.
    if (! $anotherGoal) {
        priceGoals([]);
        Artisan::call('traffic:work-out-worth');
    }

    $page = visitAdminEditor('/admin/traffic-sources?tab=value', $width);
    waitForScript($page, "document.querySelector('[data-testid=\"step-worth\"] [role=\"row\"]') !== null");

    expect($page->script(<<<'JS'
        (() => {
            const value = document.querySelector('.rg-admin-games__value')
            const page = value.parentElement
            const box = (part) => {
                if (part.tagName === 'INPUT') return part.getBoundingClientRect()
                const range = document.createRange()
                range.selectNodeContents(part)

                return range.getBoundingClientRect()
            }
            const close = []

            for (const row of value.querySelectorAll('[role="row"], .rg-admin-traffic__outcome')) {
                const parts = [...row.querySelectorAll('*')]
                    .filter((part) => part.tagName === 'INPUT' || (part.children.length === 0 && part.textContent.trim() !== ''))
                    .map((part) => ({ says: part.textContent.trim() || 'a field', cell: [...row.children].find((cell) => cell.contains(part)), ...(({ left, right, top, bottom }) => ({ left, right, top, bottom }))(box(part)) }))
                    .filter((part) => part.right > part.left)

                for (const one of parts) {
                    for (const next of parts) {
                        // On one line, in two cells, the one before the other: at least a word's space between them.
                        if (one.cell !== next.cell && one.left <= next.left && one.bottom > next.top + 2 && next.bottom > one.top + 2 && next.left - one.right < 8) {
                            close.push(`${one.says} | ${next.says}`)
                        }
                    }
                }
            }

            return {
                room: Math.round(page.clientWidth - parseFloat(getComputedStyle(page).paddingLeft) - parseFloat(getComputedStyle(page).paddingRight) - value.offsetWidth),
                overflow: document.documentElement.scrollWidth > window.innerWidth,
                close,
                cut: [...value.querySelectorAll('.rg-admin-traffic__sources input')].filter((field) => {
                    const { font, paddingLeft, paddingRight } = getComputedStyle(field)
                    const pen = document.createElement('canvas').getContext('2d')
                    pen.font = font

                    return pen.measureText(field.value || field.placeholder).width > field.clientWidth - parseFloat(paddingLeft) - parseFloat(paddingRight)
                }).length,
            }
        })()
    JS))->toBe(['room' => 0, 'overflow' => false, 'close' => [], 'cut' => 0]);
})->with([[2560, false], [1920, true], [1920, false], [1620, false], [1440, false], [1280, true], [1024, true], [780, true], [700, true], [620, true], [390, true]]);

it('has a source on one line wherever the smaller cards stand beside it', function (int $width, bool $beside) {
    $page = visitAdminEditor('/admin/traffic-sources?tab=value', $width);
    waitForScript($page, "document.querySelector('.rg-admin-traffic__source-row:not(.rg-admin-games__value-row--head)') !== null");

    expect($page->script(<<<'JS'
        (() => {
            const row = document.querySelector('.rg-admin-traffic__source-row:not(.rg-admin-games__value-row--head)')
            const [first, second] = [...row.children].map((cell) => cell.getBoundingClientRect())
            const [main, side] = ['main', 'side'].map((part) => document.querySelector(`.rg-admin-games__value-${part}`).getBoundingClientRect())

            return { oneLine: first.right <= second.left, beside: main.right <= side.left }
        })()
    JS))->toBe(['oneLine' => true, 'beside' => $beside]);
})->with([[1920, true], [1620, true], [1619, false], [1440, false]]);

it('gives another goal a price, saved with the site’s own', function () {
    $medal = keptFunnel('Commented', [FunnelStepType::Landed, FunnelStepType::Commented], ['is_goal' => true]);
    $page = visitAdminEditor('/admin/traffic-sources?tab=value', 1440);
    waitForScript($page, "document.querySelectorAll('[data-testid=\"traffic-value-goal\"]').length", 1, 15.0);

    $page->select('[data-testid="traffic-value-add-goal"]', (string) $medal->id);
    waitForScript($page, "document.querySelectorAll('[data-testid=\"traffic-value-goal\"]').length", 2, 10.0);
    $page->fill('[aria-label="Price of Commented"]', '0.03')->press('Save prices');
    eventually(fn () => expect(TrafficPriceSet::current()->goalPrices())->toBe([$this->voters->id => '0.1000', $medal->id => '0.0300']));
    waitForScript($page, "document.querySelector('[data-testid=\"step-worth\"]').textContent.includes('“Commented” is being counted')", true, 10.0);
});

it('counts by goals once asked, and by accounts again', function (int $width) {
    $page = visitAdminEditor('/admin/traffic-sources?tab=value', $width);
    $card = 'document.querySelector(\'[data-testid="traffic-value-counting"]\').textContent';
    waitForScript($page, "document.querySelector('[data-testid=\"traffic-value-count-by\"]') !== null", true, 15.0);

    $page->click('[data-testid="traffic-value-count-by"]');
    waitForScript($page, "document.querySelector('#rg-admin-traffic-counting')?.checkVisibility() ?? false", true, 10.0);
    $page->screenshot(filename: "worth-switch-{$width}");
    $page->click('#rg-admin-traffic-counting .rg-admin-button--primary');
    waitForScript($page, $card.'.includes("Count by accounts again")', true, 10.0);
    eventually(fn () => expect(TrafficPriceSet::current()->by_goals)->toBeTrue());
    waitForScript($page, "document.querySelector('[data-testid=\"step-worth\"]').textContent.includes('beside the one by accounts')", true, 10.0);
    expect($page->script('document.documentElement.scrollWidth <= document.documentElement.clientWidth'))->toBeTrue();
    $page->screenshot(fullPage: true, filename: "worth-by-goals-{$width}");

    $page->click('[data-testid="traffic-value-count-by"]');
    waitForScript($page, "document.querySelector('#rg-admin-traffic-counting')?.checkVisibility() ?? false", true, 10.0);
    $page->click('#rg-admin-traffic-counting .rg-admin-button--primary');
    eventually(fn () => expect(TrafficPriceSet::current()->by_goals)->toBeFalse());
})->with([1440, 390]);

it('sets a step by hand from the game’s Value tab, and takes it off', function (int $width) {
    $game = Game::query()->firstOrFail();
    $page = visitAdminEditor('/admin/games/'.$game->id.'/value', $width);
    waitForScript($page, "document.querySelector('[data-testid=\"game-value-by-hand-started\"]') !== null", true, 15.0);
    clickAndWaitForNewPage($page, '[data-testid="game-value-by-hand-started"]');

    waitForScript($page, "document.querySelector('[data-testid=\"values-by-hand-form\"]')?.checkVisibility() ?? false", true, 15.0);
    waitForScript($page, "(() => { const at = document.querySelector('[data-testid=\"values-by-hand\"]').getBoundingClientRect(); return at.top >= 60 && at.top < innerHeight; })()", true, 10.0);
    waitForScript($page, "document.activeElement?.getAttribute('aria-label') === 'Game'", true, 10.0);
    $page->fill('[data-testid="values-by-hand-form"] input[aria-label="Worth in dollars"]', '0.12');
    $page->fill('[data-testid="values-by-hand-form"] input[aria-label="Note"]', 'Until the new network settles');
    $page->screenshot(filename: "hand-form-{$width}");
    $page->click('[data-testid="values-by-hand-form"] button[type="submit"]');
    waitForScript($page, "document.querySelector('[data-testid=\"value-by-hand\"]')?.textContent.includes('\$0.120') ?? false", true, 10.0);
    waitForScript($page, "! location.search.includes('hand=')", true, 10.0);
    waitForScript($page, "document.activeElement?.dataset.testid === 'values-by-hand-add'", true, 10.0);

    // Changed from its line: the form takes the focus, and the address opens that one.
    $page->click('[data-testid="value-by-hand"] button[aria-label^="Change"]');
    waitForScript($page, "document.activeElement?.getAttribute('aria-label') === 'Worth in dollars'", true, 10.0);
    waitForScript($page, "location.search.includes('hand={$game->id}.started')", true, 10.0);
    $page->click('[data-testid="values-by-hand-form"] .rg-admin-by-hand__actions button[type="button"]');
    waitForScript($page, "document.activeElement?.dataset.testid === 'values-by-hand-add'", true, 10.0);
    expect($page->script('document.documentElement.scrollWidth <= document.documentElement.clientWidth'))->toBeTrue();
    $page->screenshot(filename: "hand-list-{$width}");

    $page->click('[data-testid="value-by-hand"] button[aria-label^="Take off"]');
    waitForScript($page, "document.querySelector('[data-testid=\"value-by-hand\"]') === null", true, 10.0);
    expect(TrafficStepValue::query()->count())->toBe(0);
})->with([1440, 390]);
