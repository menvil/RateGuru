<?php

use App\Enums\AnalyticsStep;
use App\Enums\FunnelStepType;
use App\Models\ProjectSettings;
use App\Models\TrafficSource;
use App\Models\User;
use Carbon\CarbonImmutable;

use function Pest\Laravel\actingAs;

/**
 * Growth → Analytics → Funnels in a real browser: the list with the figures
 * that come after it, scrolling inside its card and never the page; a funnel
 * built from nothing — its steps picked, narrowed, moved and removed, what is
 * wrong with one said beside it, what it counts under it — saved and counted
 * on the list; the site's goals unfolded and one copied; the editor closed
 * with nothing changed, and asking first once something is; a funnel
 * archived, and deleted and brought back; and a count that takes long, which
 * holds up nothing else: another period chosen, a menu open, a funnel saved.
 */
beforeEach(function () {
    config()->set('analytics.funnels.enabled', true);
    ProjectSettings::factory()->create();
    readMoments();
    actingAs($this->admin = User::factory()->admin()->create());

    $day = CarbonImmutable::now('UTC')->startOfDay()->subDays(4);

    // Forty who came, thirty who opened a post, ten who signed up, all with their time for a step over.
    foreach (range(1, 40) as $person) {
        moment($person, AnalyticsStep::Arrived, $day->addMinutes($person));

        if ($person <= 30) {
            moment($person, AnalyticsStep::PostOpened, $day->addMinutes(60 + $person), ['subject' => 7]);
        }

        if ($person <= 10) {
            moment($person, AnalyticsStep::SignedUp, $day->addMinutes(120 + $person));
        }
    }
});

/** Opens the tab and waits until every figure of it was read. */
function visitFunnels(string $query = '', int $width = 1440): mixed
{
    $page = visitAdminEditor('/admin/analytics?tab=funnels&period=7d'.$query, $width);
    waitForFunnelFigures($page);

    return $page;
}

function waitForFunnelFigures(mixed $page): void
{
    waitForScript($page, "document.querySelector('[data-testid=\"funnels-read-at\"]') !== null && document.querySelector('.rg-admin-funnels__skeleton') === null", true, 15.0);
}

/** The rows on the list, each as its name, its steps and its figures. */
function funnelRows(mixed $page): array
{
    return $page->script(<<<'JS'
        [...document.querySelectorAll('[data-testid="funnel-row"]')].map((row) => [
            row.querySelector('.rg-admin-funnels__title').textContent.trim(),
            [...row.querySelectorAll('.rg-admin-funnels__step')].map((step) => step.textContent.trim().replace(/\s+/g, ' ')).join(' > '),
            row.querySelector('[data-testid="funnel-entered"]')?.textContent.trim(),
            row.querySelector('[data-testid="funnel-converted"]')?.textContent.trim().replace(/\s+/g, ' '),
        ])
    JS);
}

it('lists the funnels with their figures at every width, never wider than the screen', function (int $width) {
    keptFunnel('Ad to sign-up');
    keptFunnel('Reads a post', [FunnelStepType::Landed, FunnelStepType::PostOpened], attributes: ['is_goal' => true]);

    $page = visitFunnels('', $width);

    expect(funnelRows($page))->toBe([
        ['Reads a post', 'Landed > Opened a post', '40', '30 Too early'],
        ['Ad to sign-up', 'Landed > Opened a post > Signed up', '40', '10 Too early'],
    ])->and($page->script(<<<'JS'
        (() => {
            const scroll = document.querySelector('[data-testid="funnels"] .rg-admin-table__scroll')
            const grid = scroll.querySelector('[role="table"]')

            return {
                pageOverflows: document.documentElement.scrollWidth > window.innerWidth,
                scrollsWhenNarrower: (scroll.scrollWidth > scroll.clientWidth) === (grid.offsetWidth > scroll.clientWidth),
            }
        })()
    JS))->toBe(['pageOverflows' => false, 'scrollsWhenNarrower' => true]);

    $page->assertNoJavaScriptErrors();
})->with([1440, 1024, 390]);

it('keeps the buttons of the list at its right edge, whatever the width leaves beside the text', function (int $width) {
    $page = visitAdminEditor('/admin/analytics?tab=funnels&period=7d', $width);
    waitForScript($page, "document.querySelector('[data-testid=\"funnels-new\"]') !== null");

    expect($page->script(<<<'JS'
        (() => {
            const toolbar = document.querySelector('.rg-admin-funnels__toolbar')

            return Math.round(toolbar.getBoundingClientRect().right - parseFloat(getComputedStyle(toolbar).paddingRight) - document.querySelector('[data-testid="funnels-new"]').getBoundingClientRect().right)
        })()
    JS))->toBe(0);
})->with([1920, 1440, 1024, 390]);

it('builds a funnel, says what it counts as it is built, and lists it once saved', function (int $width) {
    $page = visitAdminEditor('/admin/analytics?tab=funnels&period=7d', $width);
    waitForScript($page, "document.querySelector('[data-testid=\"funnels-empty\"]') !== null");
    $page->click('@funnels-new');
    waitForScript($page, "document.querySelector('[data-testid=\"funnel-editor\"]') !== null");
    $said = fn (string $text): mixed => waitForScript($page, "document.querySelector('[data-testid=\"funnel-preview\"]')?.textContent.replace(/\\s+/g, ' ').includes(".json_encode($text).')', true, 15.0);
    $steps = fn (): array => $page->script("[...document.querySelectorAll('[data-testid=\"funnel-step\"]')].map((step) => step.querySelector('select').selectedOptions[0].textContent.trim())");
    $choose = function (string $selector, string $value) use ($page): void {
        $page->script("(() => { const select = document.querySelector('{$selector}'); select.value = '{$value}'; select.dispatchEvent(new Event('change', { bubbles: true })) })()");
    };

    // Nobody here came on a visit known to be a first one.
    $said('nobody entered.');
    $choose('#rg-admin-funnel-new_only', '');
    $said('40 entered, 10 got to the end so far. Too early for a share');

    // One day is over for everyone.
    $choose('#rg-admin-funnel-window', 'day');
    $said('40 entered, 10 got to the end (25.0%).');

    // A step that needs to be told more says so, and the funnel waits.
    $page->click('@funnel-step-add');
    waitForScript($page, "document.querySelectorAll('[data-testid=\"funnel-step\"]').length", 3);
    $choose('[data-testid="funnel-step"]:nth-child(3) select', 'flow_step');
    waitForScript($page, "document.querySelector('[data-testid=\"funnel-step-error\"]')?.textContent.trim()", 'Pick a step of the game’s flow.');
    $said('What it counts is shown once the steps are right.');

    $choose('[data-testid="funnel-step"]:nth-child(3) select', 'post_opened');
    waitForScript($page, "document.querySelector('[data-testid=\"funnel-step-error\"]') === null");
    $page->click('[data-testid="funnel-step"]:nth-child(3) button[aria-label="Move step 3 up"]');
    waitForScript($page, "[...document.querySelectorAll('[data-testid=\"funnel-step\"]')].map((step) => step.querySelector('select').value).join()", 'landed,post_opened,signed_up');
    expect($steps())->toBe(['Landed', 'Opened a post', 'Signed up']);
    $said('40 entered, 10 got to the end (25.0%). 40 30 10');

    expect($page->script("(() => { const panel = document.querySelector('[data-testid=\"funnel-editor\"] .rg-admin-drawer__body') ?? document.querySelector('.rg-admin-drawer__body'); return panel.scrollWidth <= panel.clientWidth && document.documentElement.scrollWidth <= window.innerWidth })()"))->toBeTrue();

    $page->fill('#rg-admin-funnel-name', 'Reads, then joins');
    waitForScript($page, "document.querySelector('[data-testid=\"funnel-save\"]').disabled", false);
    $page->click('@funnel-save');
    waitForScript($page, "document.querySelector('[data-testid=\"funnel-editor\"]') === null && document.querySelector('[data-testid=\"funnel-title\"]')?.textContent.trim()", 'Reads, then joins');
    $page->click('@funnel-back');
    waitForFunnelFigures($page);

    expect(funnelRows($page))->toBe([['Reads, then joins', 'Landed > Opened a post > Signed up', '40', '10 25.0%']])
        ->and($page->script('location.search'))->toBe('?tab=funnels&period=7d');
    expect($page->script(adminPageScrollLocked()))->toBeFalse();
    $page->assertNoJavaScriptErrors();
})->with([1440, 390]);

it('closes the editor at once with nothing changed, and asks first once something is', function () {
    keptFunnel('To an account');
    $page = visitFunnels();
    $open = function () use ($page): void {
        chooseFromMenu($page, 'button[aria-label="More actions for To an account"]', 'Edit');
        waitForScript($page, "document.querySelector('[data-testid=\"funnel-editor\"]') !== null");
    };
    $closed = fn (): mixed => waitForScript($page, "document.querySelector('[data-testid=\"funnel-editor\"]') === null && document.querySelector('.rg-admin-drawer') === null");

    $open();
    $page->keys('html > body', 'Escape');
    $closed();

    $open();
    $page->fill('#rg-admin-funnel-name', 'To a member');
    waitForScript($page, "document.querySelector('[data-testid=\"funnel-unsaved\"]').textContent.trim()", 'Unsaved changes');
    $page->keys('#rg-admin-funnel-name', 'Escape');
    waitForScript($page, "document.querySelector('[data-testid=\"funnel-discard\"]') !== null");

    // Asked, the drawer is still there with everything in it.
    expect($page->script("document.querySelector('#rg-admin-funnel-name').value"))->toBe('To a member');
    $page->click('@funnel-stay');
    waitForScript($page, "document.querySelector('[data-testid=\"funnel-cancel\"]') !== null");
    $page->click('@funnel-cancel');
    waitForScript($page, "document.querySelector('[data-testid=\"funnel-discard\"]') !== null");
    $page->click('@funnel-discard');
    $closed();

    expect(funnelRows($page)[0][0])->toBe('To an account');
    $page->assertNoJavaScriptErrors();
});

it('unfolds the site’s goals and copies one, archives a funnel, and brings back one deleted', function () {
    keptFunnel('To an account');
    $page = visitFunnels();

    $page->click('@funnels-built-in');
    waitForScript($page, "document.querySelectorAll('[data-testid=\"funnel-row\"]').length", 19);
    waitForFunnelFigures($page);

    $menu = fn (string $name, string $item) => chooseFromMenu($page, 'button[aria-label="More actions for '.$name.'"]', $item);

    $menu('Signed up', 'Duplicate');
    waitForScript($page, "document.querySelector('#rg-admin-funnel-name')?.value", 'Signed up 2');
    $page->click('@funnel-save');
    waitForScript($page, "document.querySelector('[data-testid=\"funnel-editor\"]') === null && document.querySelector('[data-testid=\"funnel-title\"]')?.textContent.trim()", 'Signed up 2');
    $page->click('@funnel-back');
    waitForScript($page, "document.querySelectorAll('[data-testid=\"funnel-row\"]').length", 2);
    $page->click('@funnels-built-in');
    waitForScript($page, "document.querySelectorAll('[data-testid=\"funnel-row\"]').length", 20);

    $menu('To an account', 'Archive');
    waitForScript($page, "document.querySelector('[data-testid=\"funnels-archived\"]')?.textContent.includes('Archived · 1')");

    $menu('Signed up 2', 'Delete');
    waitForScript($page, "[...document.querySelectorAll('.rg-admin-toast button')].some((button) => button.textContent.trim() === 'Undo')");
    waitForScript($page, "document.querySelectorAll('[data-testid=\"funnel-row\"]').length", 18);
    $page->script("[...document.querySelectorAll('.rg-admin-toast button')].find((button) => button.textContent.trim() === 'Undo').click()");
    waitForScript($page, "document.querySelectorAll('[data-testid=\"funnel-row\"]').length", 19);
    $page->assertNoJavaScriptErrors();
});

it('lists goals alone, by the address too, and starts a funnel from a template', function () {
    keptFunnel('To an account');
    $page = visitFunnels();
    $page->click('[data-testid="funnels-only"] [role="radio"]:last-child');
    waitForScript($page, "location.search.includes('only=goals') && document.querySelector('[data-testid=\"funnels-empty\"]')?.textContent.includes('No goals of your own')");

    $page->click('Start from a template')->click('Duelist');
    waitForScript($page, "document.querySelector('#rg-admin-funnel-name')?.value", 'Duelist');
    expect($page->script("document.querySelectorAll('[data-testid=\"funnel-step\"]').length"))->toBe(4);
    $page->assertNoJavaScriptErrors();
});

it('shows another period, or goals alone, though the count of the one before is still on its way', function () {
    // Three more, eleven days ago: of the last 30 days, not of the last 7.
    foreach (range(51, 53) as $person) {
        moment($person, AnalyticsStep::Arrived, CarbonImmutable::now('UTC')->startOfDay()->subDays(11)->addMinutes($person));
    }

    keptFunnel('To an account');
    keptFunnel('A goal', attributes: ['is_goal' => true]);
    $page = visitFunnels('&only=goals');
    countSlowly($page);
    $page->click('@funnels-refresh');
    waitForScript($page, 'window.slowCounts > 0');
    $page->click('[data-testid="funnels-only"] [role="radio"]:first-child');
    waitForScript($page, "[...document.querySelectorAll('[data-testid=\"funnel-row\"] .rg-admin-funnels__title')].map((title) => title.textContent.trim()).join()", 'A goal,To an account');
    // Drawn anew, the choice made keeps the focus.
    waitForScript($page, 'document.activeElement.textContent.trim()', 'All');
    $page->script("Livewire.find(document.querySelector('[data-testid=\"funnels\"]').parentElement.closest('[wire\\\\:id]').getAttribute('wire:id')).\$set('period', '30d')");
    waitForScript($page, "document.querySelector('[data-testid=\"funnel-entered\"]')?.textContent.trim()", '43', 15.0);

    // Every answer to what was asked before has landed by now.
    waitForFunnelFigures($page);
    expect(array_map(fn (array $row): array => [$row[0], $row[2]], funnelRows($page)))->toBe([['A goal', '43'], ['To an account', '43']])
        ->and($page->script('location.search'))->toBe('?tab=funnels&period=30d');
    $page->assertNoJavaScriptErrors();
});

it('keeps an open menu open while figures land, and opens the funnel saved though the list still counts', function () {
    foreach (['First', 'Second', 'Third'] as $name) {
        keptFunnel($name);
    }

    $page = visitFunnels();
    countSlowly($page);
    $page->click('@funnels-refresh');
    waitForScript($page, 'window.slowCounts > 0');
    $page->click('#rg-admin-funnel-templates');
    waitForFunnelFigures($page);
    expect($page->script("(() => { const menu = document.querySelector('#rg-admin-funnel-templates-menu'); return menu.checkVisibility() && menu.contains(document.activeElement) && document.querySelector('#rg-admin-funnel-templates').getAttribute('aria-expanded') === 'true' })()"))->toBeTrue();
    $page->script("[...document.querySelectorAll('#rg-admin-funnel-templates-menu [role=menuitem]')].find((item) => item.textContent.includes('Duelist')).click()");
    waitForScript($page, "document.querySelector('#rg-admin-funnel-name')?.value", 'Duelist');

    $page->script("window.slowCounts = 0; document.querySelector('[data-testid=\"funnels-refresh\"]').click()");
    waitForScript($page, 'window.slowCounts > 0');
    $page->click('@funnel-save');
    waitForScript($page, "document.querySelector('[data-testid=\"funnel-title\"]')?.textContent.trim()", 'Duelist', 15.0);
    waitForScript($page, "document.querySelector('[data-testid=\"funnel-read-at\"]') !== null", true, 15.0);
    $page->click('@funnel-back');
    waitForFunnelFigures($page);
    expect(funnelRows($page))->toHaveCount(4);
    $page->assertNoJavaScriptErrors();
});

it('leaves the focus with the steps as they are moved and removed, the source chosen chosen, and Enter in a search saves nothing', function (int $width) {
    foreach (['Aaa', 'Bbb', 'Ccc'] as $name) {
        TrafficSource::factory()->create(['name' => $name]);
    }

    $funnel = keptFunnel('To an account');
    $page = visitFunnels('&build='.$funnel->id, $width);
    waitForScript($page, "document.querySelector('[data-testid=\"funnel-editor\"]') !== null");
    $does = fn (int $step, string $what): mixed => $page->click('[data-testid="funnel-step"]:nth-child('.$step.') [data-does="'.$what.'"]');
    $kinds = fn (string $order): mixed => waitForScript($page, "[...document.querySelectorAll('[data-testid=\"funnel-step\"]')].map((step) => step.querySelector('select').value).join()", $order);

    $does(3, 'up');
    $kinds('landed,signed_up,post_opened');
    waitForScript($page, "document.activeElement.getAttribute('aria-label')", 'Move step 2 up');
    // To the top, where it can't go further up.
    $does(2, 'up');
    $kinds('signed_up,landed,post_opened');
    waitForScript($page, 'document.activeElement.labels?.[0]?.textContent.trim()', 'What step 1 is');
    $does(1, 'remove');
    $kinds('landed,post_opened');
    waitForScript($page, 'document.activeElement.labels?.[0]?.textContent.trim()', 'What step 1 is');

    $choose = fn (string $text): mixed => $page->script("(() => { const select = document.querySelector('#rg-admin-funnel-source'); select.value = [...select.options].find((option) => option.textContent.trim().startsWith('{$text}')).value; select.dispatchEvent(new Event('change', { bubbles: true })) })()");
    $chosen = "[document.querySelector('#rg-admin-funnel-source').selectedOptions[0].textContent.trim(), Livewire.find(document.querySelector('#rg-admin-funnel-source').closest('[wire\\\\:id]').getAttribute('wire:id')).audience.source].join(' ')";
    $sources = TrafficSource::query()->pluck('id', 'name');

    foreach (['Ccc', 'Bbb', 'Aaa'] as $name) {
        $choose($name);
        waitForScript($page, $chosen, $name.' · paid_ads paid:'.$sources[$name]);
        // The answer that puts the source chosen first, a request later at most.
        proveNothingHappensFor($page, 1.5, 'another source chosen by the options changing places');
        expect($page->script($chosen))->toBe($name.' · paid_ads paid:'.$sources[$name]);
    }

    $page->fill('[data-testid="funnel-step"]:nth-child(2) input[id^="rg-admin-funnel-post-"]', 'quiet');
    $page->keys('[data-testid="funnel-step"]:nth-child(2) input[id^="rg-admin-funnel-post-"]', 'Enter');
    waitForScript($page, "document.querySelector('.rg-admin-funnel-editor__found') !== null");
    expect($page->script("document.querySelector('[data-testid=\"funnel-editor\"]') !== null"))->toBeTrue()->and($funnel->fresh()->lock_version)->toBe(1);
    $page->assertNoJavaScriptErrors();
})->with([1440, 390]);

it('has every column and menu of the list in sight, whatever the width leaves', function (int $width) {
    $page = visitAdminEditor('/admin/analytics?tab=funnels&period=7d', $width);
    waitForScript($page, "(() => { const card = document.querySelector('[data-testid=\"funnels\"] .rg-admin-table__scroll').getBoundingClientRect(), icon = document.querySelector('[data-testid=\"funnels-empty\"] svg')?.getBoundingClientRect(); return icon !== undefined && Math.abs((icon.left + icon.right) / 2 - (card.left + card.right) / 2) < 2 })()");

    keptFunnel('To an account');
    $page = visitFunnels('', $width);
    $page->click('#rg-admin-funnel-templates');

    expect($page->script("(() => { const box = document.querySelector('#rg-admin-funnel-templates-menu').getBoundingClientRect(); return box.width > 0 && box.left >= 0 && box.right <= window.innerWidth })()"))->toBeTrue();

    if ($width === 1440) {
        expect($page->script("(() => { const scroll = document.querySelector('[data-testid=\"funnels\"] .rg-admin-table__scroll'); return scroll.scrollWidth <= scroll.clientWidth })()"))->toBeTrue();
    }
})->with([1440, 390]);
