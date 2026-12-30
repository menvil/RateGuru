<?php

use App\Enums\AnalyticsStep;
use App\Enums\FunnelStepType;
use App\Enums\FunnelWindow;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Support\Analytics\Funnels\FunnelStep;
use Carbon\CarbonImmutable;

use function Pest\Laravel\actingAs;

/**
 * A game and the funnels of Growth → Analytics in a real browser: the game a
 * step starts unfolded under it, round by round, in one version and another,
 * with the address naming what is looked at, and folded back; and the funnels
 * with the game listed under its own analytics, a new one begun from there.
 * At desktop and phone width, with nothing wider than the screen but a table
 * scrolling inside its card.
 */
beforeEach(function () {
    config()->set(['analytics.funnels.enabled' => true, 'analytics.row_min_denominator' => 3]);
    ProjectSettings::factory()->create();
    actingAs($this->admin = User::factory()->admin()->create());
    $this->draft = publishableGameDraft(5, $this->admin);
    $this->draft['game']->forceFill(['internal_name' => 'Lakes of Norway'])->save();
    $this->five = liveGame($this->draft);
    $this->three = versionOfRounds($this->draft, 3);
    $at = CarbonImmutable::now('UTC')->startOfDay()->subDays(3)->addHours(10);
    wentThrough($this->five, 'five-', 20, [18, 16, 9, 8, 8], $at);
    wentThrough($this->three, 'three-', 8, [6, 4, 4], $at);
    moment(browserKey('five-1'), AnalyticsStep::SignedUp, $at->addMinutes(30));
    readMoments();
    $this->funnel = keptFunnel('Played, then joined', attributes: ['definition' => funnelOf([FunnelStep::of(FunnelStepType::GameStarted, ['game' => $this->draft['game']->id]), FunnelStepType::SignedUp], FunnelWindow::Day)->toArray()]);
});

/** Whether the page is no wider than the screen, nor any part of what is named sticks out of it. */
function gameFunnelsFit(mixed $page, string $parts): bool
{
    return $page->script('document.documentElement.scrollWidth <= window.innerWidth && [...document.querySelectorAll('.json_encode($parts).')].every((part) => part.getBoundingClientRect().right <= window.innerWidth + 1)');
}

/** The rounds as they read: each its name, its people, its share and who is lost there. */
function roundsInside(): string
{
    return "[...document.querySelectorAll('[data-testid=\"funnel-inside-rows\"] > li')].map((row) => ['name', 'people', 'share', 'lost'].map((part) => row.querySelector('.rg-admin-funnel__mark-' + part).textContent.replace(/^\\s*[^:]+:/, '').trim()).join(' ').trim()).join(' / ')";
}

it('unfolds the game a step starts, in one version and another, and folds it back', function (int $width) {
    $page = visitAdminEditor("/admin/analytics?tab=funnels&period=7d&funnel={$this->funnel->id}", $width);
    waitForScript($page, "document.querySelector('[data-testid=\"funnel-unfold\"]') !== null", true, 15.0);
    $page->click('@funnel-unfold');
    waitForScript($page, roundsInside(), 'Started 20 100.0% / Round 1 18 90.0% −2 / Round 2 16 80.0% −2 / Round 3 9 45.0% −7 / Round 4 8 40.0% −1 / Round 5 8 40.0% / Got to the result 8 40.0%', 15.0);

    expect($page->script('location.search'))->toBe('?tab=funnels&period=7d&funnel='.$this->funnel->id.'&inside=1')
        ->and($page->script("document.querySelector('.rg-admin-funnel__mark--most .rg-admin-funnel__mark-name').textContent.trim()"))->toBe('Round 3')
        ->and($page->script("document.querySelector('[data-testid=\"funnel-unfold\"]').getAttribute('aria-expanded')"))->toBe('true')
        ->and(gameFunnelsFit($page, '.rg-admin-funnel__inside, .rg-admin-funnel__inside *'))->toBeTrue();

    chooseFromFilter($page, '#rg-admin-funnel-inside-version', $this->three->label().' · 3 rounds');
    waitForScript($page, roundsInside(), 'Started 8 100.0% / Round 1 6 75.0% −2 / Round 2 4 50.0% −2 / Round 3 4 50.0% / Got to the result 4 50.0%', 15.0);
    expect($page->script('location.search'))->toBe('?tab=funnels&period=7d&funnel='.$this->funnel->id.'&inside=1-'.$this->three->id);

    $page->click('@funnel-unfold');
    waitForScript($page, "document.querySelector('[data-testid=\"funnel-inside\"]') === null && document.querySelector('[data-testid=\"funnel-unfold\"]') !== null");
    expect($page->script('location.search'))->toBe('?tab=funnels&period=7d&funnel='.$this->funnel->id);
    $page->assertNoJavaScriptErrors();
})->with([1440, 390]);

it('lists the funnels with the game under its analytics, and begins a new one there', function (int $width) {
    $page = visitAdminEditor("/admin/games/{$this->draft['game']->getRouteKey()}/analytics?period=7d", $width);
    waitForScript($page, "[...document.querySelectorAll('[data-testid=\"game-funnel\"]')].map((row) => [...row.querySelectorAll('[role=\"cell\"]')].map((cell) => cell.textContent.trim().replace(/\\s+/g, ' ')).join(' | ')).join(' / ')", 'Played, then joined | Started a gameLakes of Norway Signed up | This game | 28 | 1 3.6%', 15.0);
    expect(gameFunnelsFit($page, '[data-testid="game-funnels"], [data-testid="game-funnels"] > *'))->toBeTrue();

    $page->click('@game-funnels-new');
    waitForScript($page, "document.querySelector('.rg-admin-funnel-editor input[type=\"text\"], [data-testid=\"funnel-name\"]')?.value ?? ''", 'Lakes of Norway → sign-up', 15.0);
    expect($page->script('location.search'))->toContain('tab=funnels')->toContain('build=game-'.$this->draft['game']->id)->toContain('period=7d');
    $page->assertNoJavaScriptErrors();
})->with([1440, 390]);
