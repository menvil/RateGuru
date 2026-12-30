<?php

use App\Enums\AnalyticsStep;
use App\Enums\FunnelStepType;
use App\Enums\FunnelWindow;
use App\Enums\TrafficDevice;
use App\Models\ProjectSettings;
use App\Models\User;
use Carbon\CarbonImmutable;

use function Pest\Laravel\actingAs;

/**
 * Growth → Analytics → Funnels, one funnel, in a real browser: opened from the
 * list by its name with the address naming it, and closed by Back; its steps
 * as bars with the period before under them; who entered split by device; the
 * funnel beside another, side by side and one over the other; each at desktop
 * and phone width, a table wider than the screen scrolling inside its card and
 * the page never; and the funnel edited, archived and deleted from its own
 * screen.
 */
beforeEach(function () {
    config()->set(['analytics.funnels.enabled' => true, 'analytics.row_min_denominator' => 10]);
    ProjectSettings::factory()->create();
    actingAs($this->admin = User::factory()->admin()->create());
    $today = CarbonImmutable::now('UTC')->startOfDay();

    // Forty who came four days ago and twenty on the first day of the seven before, fewer at each step, all with their one day over.
    foreach ([[$today->subDays(4), 40, 30, 10], [$today->subDays(13), 20, 10, 6]] as $turn => [$day, $came, $opened, $joined]) {
        foreach (range(1, $came) as $person) {
            $visit = analyticsVisit("came-{$turn}-{$person}", ['network_day' => $day->toDateString(), 'device' => $person % 4 === 0 ? TrafficDevice::Desktop : TrafficDevice::Mobile]);
            $key = browserKey("came-{$turn}-{$person}");
            $on = ['visit_id' => $visit->id, 'session_id' => $visit->id];
            moment($key, AnalyticsStep::Arrived, $day->addMinutes($person), $on);

            if ($person <= $opened) {
                moment($key, AnalyticsStep::PostOpened, $day->addMinutes(60 + $person), [...$on, 'subject' => 7]);
            }

            if ($person <= $joined) {
                moment($key, AnalyticsStep::SignedUp, $day->addMinutes(120 + $person), $on);
            }
        }
    }

    // What a visit was — its device, its source — is read from the rollup.
    fillAnalyticsRollup();
    readMoments();
    $this->funnel = keptFunnel('Ad to sign-up', attributes: ['definition' => funnelOf([FunnelStepType::Landed, FunnelStepType::PostOpened, FunnelStepType::SignedUp], FunnelWindow::Day)->toArray()]);
    $this->reads = keptFunnel('Reads a post', attributes: ['definition' => funnelOf([FunnelStepType::Landed, FunnelStepType::PostOpened], FunnelWindow::Day)->toArray()]);
});

/** Opens a funnel's own screen by its address and waits until every figure of it was read. */
function visitFunnel(int $funnel, string $query = '', int $width = 1440): mixed
{
    $page = visitAdminEditor("/admin/analytics?tab=funnels&period=7d&funnel={$funnel}{$query}", $width);
    waitForFunnel($page);

    return $page;
}

function waitForFunnel(mixed $page): void
{
    waitForScript($page, "document.querySelector('[data-testid=\"funnel-read-at\"]') !== null && document.querySelector('.rg-admin-funnel__skeleton') === null", true, 15.0);
}

/** The steps as they read, each as its name, its people, and its two shares. */
function funnelBars(mixed $page): array
{
    return $page->script(<<<'JS'
        [...document.querySelectorAll('[data-testid="funnel-bar"]')].map((step) => [
            step.querySelector('.rg-admin-funnel__label').textContent.trim(),
            ...['people', 'kept', 'reached'].map((figure) => step.querySelector(`[data-testid="funnel-step-${figure}"]`).textContent.replace(/^\s*[^:]+:/, '').trim().replace(/\s+/g, ' ')),
        ])
    JS);
}

/** Whether nothing on the page is wider than the screen but tables that scroll in their own card. */
function funnelScreenFits(mixed $page): bool
{
    return $page->script(<<<'JS'
        document.documentElement.scrollWidth <= window.innerWidth
            && [...document.querySelectorAll('.rg-admin-funnel > *, .rg-admin-funnel__head > *, .rg-admin-funnel__controls > *, .rg-admin-funnel__row > *, .rg-admin-funnel__tools > *, .rg-admin-funnel__over > *')].every((part) => part.getBoundingClientRect().right <= window.innerWidth + 1)
    JS);
}

it('opens a funnel from the list, step by step, and goes back to it', function (int $width) {
    $page = visitAdminEditor('/admin/analytics?tab=funnels&period=7d', $width);
    waitForScript($page, "document.querySelector('[data-testid=\"funnels-read-at\"]') !== null", true, 15.0);
    $page->click('Ad to sign-up');
    waitForFunnel($page);

    expect(funnelBars($page))->toBe([['Landed', '40', '—', '100%'], ['Opened a post', '30', '75.0%', '75.0%'], ['Signed up', '10', '33.3%', '25.0%']])
        ->and($page->script('location.search'))->toBe('?tab=funnels&period=7d&funnel='.$this->funnel->id)
        ->and($page->script("document.querySelector('[data-testid=\"funnel-lost\"]').textContent.trim()"))->toBe('Most people are lost here: 66.7% didn’t go on to “Signed up”')
        ->and($page->script('document.activeElement.dataset.testid'))->toBe('funnel-title')
        ->and(funnelScreenFits($page))->toBeTrue();

    $page->click('@funnel-back');
    waitForScript($page, "document.querySelectorAll('[data-testid=\"funnel-row\"]').length", 2);
    expect($page->script('location.search'))->toBe('?tab=funnels&period=7d');
    $page->assertNoJavaScriptErrors();
})->with([1440, 390]);

it('shows the period before under each step, and who entered by device', function (int $width) {
    $page = visitFunnel($this->funnel->id, width: $width);
    $page->click('#rg-admin-funnel-before');
    waitForScript($page, "document.querySelectorAll('.rg-admin-funnel__before').length", 3);
    expect(funnelBars($page))->toBe([['Landed', '40 was 20', '—', '100%'], ['Opened a post', '30 was 10', '75.0% +25.0 pts', '75.0%'], ['Signed up', '10 was 6', '33.3% −26.7 pts', '25.0%']]);

    $page->click('#rg-admin-funnel-split');
    waitForScript($page, "[...document.querySelectorAll('[role=\"menuitemradio\"]')].some((option) => option.checkVisibility() && option.textContent.trim() === 'Device')");
    $page->script("[...document.querySelectorAll('[role=\"menuitemradio\"]')].find((option) => option.checkVisibility() && option.textContent.trim() === 'Device').click()");
    waitForScript($page, "[...document.querySelectorAll('[data-testid=\"funnel-group\"]')].map((row) => [...row.querySelectorAll('[role=\"cell\"]')].map((cell) => cell.textContent.trim().replace(/\\s+/g, ' ')).join(' | ')).join(' / ')", 'Mobile | 30 | 23 76.7% | 8 Best 26.7% / Desktop | 10 | 7 70.0% | 2 Lowest 20.0% / All who entered | 40 | 30 75.0% | 10 25.0%', 15.0);

    expect($page->script('location.search'))->toBe('?tab=funnels&period=7d&funnel='.$this->funnel->id.'&before=1&split=device')
        ->and(funnelScreenFits($page))->toBeTrue();
    $page->assertNoJavaScriptErrors();
})->with([1440, 390]);

it('sets the funnel beside another, side by side and one over the other', function (int $width) {
    $page = visitFunnel($this->funnel->id, width: $width);
    chooseFromMenu($page, '@funnel-with', 'Reads a post');
    waitForScript($page, "[...document.querySelectorAll('[data-testid=\"funnel-beside\"]')].map((row) => [...row.querySelectorAll('[role=\"cell\"]')].map((cell) => cell.textContent.trim().replace(/\\s+/g, ' ')).join(' | ')).join(' / ')", '1 | Landed 40 · 100% | Landed 40 · 100% | — / 2 | Opened a post 30 · 75.0% | Opened a post 30 · 75.0% | The same / 3 | Signed up 10 · 25.0% | No such step | —', 15.0);
    expect($page->script("document.querySelector('[data-testid=\"funnel-steps\"]')"))->toBeNull()
        ->and($page->script("document.querySelector('#rg-admin-funnel-before').disabled"))->toBeTrue()
        ->and(funnelScreenFits($page))->toBeTrue()
        // The last of what is chosen for it stands at the card's right edge.
        ->and($page->script(<<<'JS'
            (() => {
                const stop = document.querySelector('[data-testid="funnel-with-stop"]')
                const head = stop.closest('.rg-admin-funnel__card-head')

                return Math.round(head.getBoundingClientRect().right - parseFloat(getComputedStyle(head).paddingRight) - stop.getBoundingClientRect().right)
            })()
        JS))->toBe(0);

    $page->click('[data-testid="funnel-over"] [role="radio"]:last-child');
    waitForScript($page, "document.querySelectorAll('[data-testid=\"funnel-overlaid\"] li').length", 3);
    expect(funnelScreenFits($page))->toBeTrue();

    $page->click('@funnel-with-stop');
    waitForScript($page, "document.querySelectorAll('[data-testid=\"funnel-bar\"]').length", 3);
    expect($page->script('location.search'))->toBe('?tab=funnels&period=7d&funnel='.$this->funnel->id);
    $page->assertNoJavaScriptErrors();
})->with([1440, 390]);

it('keeps every funnel to compare with within reach in a low window', function () {
    foreach (range(1, 12) as $more) {
        keptFunnel('Another '.$more);
    }

    $page = visitAdminEditor("/admin/analytics?tab=funnels&period=7d&funnel={$this->funnel->id}", height: 600);
    waitForFunnel($page);
    // Its button in the middle of the window: less room than the menu needs both above and below.
    $page->script("(() => { const button = document.querySelector('#rg-admin-funnel-with'); button.scrollIntoView({ block: 'center' }) })()");
    $page->click('@funnel-with');
    waitForScript($page, "document.activeElement.getAttribute('role')", 'menuitem');

    expect($page->script(<<<'JS'
        (() => {
            const menu = document.activeElement.closest('.rg-admin-row-menu__menu')
            const frame = menu.getBoundingClientRect()
            const items = [...menu.querySelectorAll('[role=menuitem]')]
            const places = [...items.keys()]
            // Every item the keys get to is seen whole inside the menu.
            const press = (key) => {
                document.activeElement.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true }))
                const box = document.activeElement.getBoundingClientRect()

                return box.height > 0 && box.top >= frame.top && box.bottom <= frame.bottom ? items.indexOf(document.activeElement) : 'out of sight'
            }

            return {
                inTheWindow: frame.top >= 0 && frame.bottom <= window.innerHeight,
                scrolls: menu.scrollHeight > menu.clientHeight,
                end: press('End') === places.at(-1),
                up: places.slice(0, -1).reverse().every((place) => press('ArrowUp') === place),
                down: places.slice(1).every((place) => press('ArrowDown') === place),
                home: press('Home') === 0,
                fromTheTop: menu.scrollTop,
            }
        })()
    JS))->toBe(['inTheWindow' => true, 'scrolls' => true, 'end' => true, 'up' => true, 'down' => true, 'home' => true, 'fromTheTop' => 0]);
});

it('shows what is asked for next, though the count of what was before is still on its way, and keeps the focus on what asked', function () {
    $page = visitFunnel($this->funnel->id);
    countSlowly($page);
    $page->click('@funnel-refresh');
    waitForScript($page, 'window.slowCounts > 0');
    $page->click('#rg-admin-funnel-before');
    waitForScript($page, "new URLSearchParams(location.search).get('before') === '1' && document.querySelector('#rg-admin-funnel-before').getAttribute('aria-checked')", 'true');
    waitForScript($page, 'document.activeElement.id', 'rg-admin-funnel-before');
    waitForScript($page, "document.querySelectorAll('.rg-admin-funnel__before').length", 3, 15.0);

    // Every answer to what was asked before has landed by now.
    waitForFunnel($page);
    expect($page->script("document.querySelector('#rg-admin-funnel-before').getAttribute('aria-checked')"))->toBe('true')
        ->and(funnelBars($page)[0])->toBe(['Landed', '40 was 20', '—', '100%']);

    // The other funnel put away while both are counted, its figures don't bring it back.
    $page = visitFunnel($this->funnel->id, '&with='.$this->reads->id);
    countSlowly($page);
    $page->click('@funnel-refresh');
    waitForScript($page, 'window.slowCounts > 0');
    $page->click('@funnel-with-stop');
    waitForScript($page, "document.querySelectorAll('[data-testid=\"funnel-bar\"]').length", 3, 15.0);
    waitForScript($page, 'document.activeElement.id', 'rg-admin-funnel-with');
    waitForFunnel($page);
    proveNothingHappensFor($page, 1.6, 'a count of the two funnels, asked for before, brings the comparison back');
    expect($page->script("document.querySelector('[data-testid=\"funnel-comparison\"]')"))->toBeNull()
        ->and($page->script('location.search'))->toBe('?tab=funnels&period=7d&funnel='.$this->funnel->id);

    // Back on the list, the focus is on the funnel it came from.
    $page->click('@funnel-back');
    waitForScript($page, 'document.activeElement.id', 'rg-admin-funnel-open-'.$this->funnel->id);
    $page->assertNoJavaScriptErrors();
});

it('edits, archives and deletes a funnel from its own screen', function () {
    $page = visitFunnel($this->funnel->id);
    $page->click('@funnel-edit');
    waitForScript($page, "document.querySelector('#rg-admin-funnel-name')?.value", 'Ad to sign-up');
    $page->fill('#rg-admin-funnel-name', 'Ad to account');
    waitForScript($page, "document.querySelector('[data-testid=\"funnel-save\"]').disabled", false);
    $page->click('@funnel-save');
    waitForScript($page, "document.querySelector('[data-testid=\"funnel-editor\"]') === null && document.querySelector('[data-testid=\"funnel-title\"]').textContent.trim()", 'Ad to account');
    waitForFunnel($page);

    chooseFromMenu($page, '@funnel-more', 'Archive');
    waitForScript($page, "document.querySelector('[data-testid=\"funnel-archived\"]') !== null");
    chooseFromMenu($page, '@funnel-more', 'Take out of the archive');
    waitForScript($page, "document.querySelector('[data-testid=\"funnel-archived\"]') === null");
    chooseFromMenu($page, '@funnel-more', 'Delete');
    waitForScript($page, "document.querySelectorAll('[data-testid=\"funnel-row\"]').length", 1);
    waitForScript($page, "[...document.querySelectorAll('.rg-admin-toast button')].some((button) => button.textContent.trim() === 'Undo')");
    $page->script("[...document.querySelectorAll('.rg-admin-toast button')].find((button) => button.textContent.trim() === 'Undo').click()");
    waitForScript($page, "document.querySelectorAll('[data-testid=\"funnel-row\"]').length", 2);
    $page->assertNoJavaScriptErrors();
});
