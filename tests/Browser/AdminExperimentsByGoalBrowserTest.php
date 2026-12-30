<?php

use App\Enums\AnalyticsStep;
use App\Enums\FunnelStepType;
use App\Enums\GameStatus;
use App\Models\Game;
use App\Models\ProjectSettings;
use App\Models\User;
use Carbon\CarbonImmutable;

use function Pest\Laravel\actingAs;

/**
 * A traffic period's page in Growth → Experiments in a real browser: a goal of
 * Analytics chosen under its table, the versions compared by it as soon as it
 * is counted, the goal in the address and there again when that is opened. At
 * desktop and phone width, with nothing wider than the screen but a table
 * scrolling inside its card.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-30 12:00:00'));
    config()->set('analytics.funnels.enabled', true);
    ProjectSettings::factory()->create();
    actingAs(User::factory()->admin()->create());
    $this->period = comparisonPeriod(Game::factory()->status(GameStatus::Live)->create(['internal_name' => 'Lakes of Norway']), [7 => 60, 8 => 40], '2026-11-02 09:00:00', '2026-11-20 09:00:00');
    $this->goal = keptFunnel('On to a post', [FunnelStepType::Landed, FunnelStepType::PostOpened], ['is_goal' => true]);

    foreach ([[7, 1, 24, 10], [8, 101, 16, 13]] as [$version, $from, $players, $reached]) {
        for ($person = $from; $person < $from + $players; $person++) {
            playerInPeriod($this->period, $version, $person, '05 10:00');

            if ($person < $from + $reached) {
                moment($person, AnalyticsStep::PostOpened, '05 10:20');
            }
        }
    }

    readMoments();
});

it('compares the versions by the goal chosen, and keeps it in the address', function (int $width) {
    $rows = "[...document.querySelectorAll('[data-testid=\"period-goal-row\"]')].map((row) => [...row.querySelectorAll('[role=\"cell\"]')].map((cell) => cell.textContent.trim().replace(/\\s+/g, ' ')).join(' | ')).join(' / ')";
    $compared = 'V7 Reference | 24 | 10 | 41.7% | — / V8 | 16 | 13 | 81.3% | +39.6 pp · Strong evidence';
    $fits = 'document.documentElement.scrollWidth <= window.innerWidth && [...document.querySelectorAll(\'[data-testid="period-goals"], [data-testid="period-goals"] > *, #rg-admin-period-goal\')].every((part) => part.getBoundingClientRect().right <= window.innerWidth + 1)';
    $page = visitAdminEditor('/admin/experiments?period='.$this->period->id, $width);
    waitForScript($page, "document.querySelector('#rg-admin-period-goal') !== null", true, 15.0);
    chooseFromFilter($page, '#rg-admin-period-goal', 'On to a post');
    waitForScript($page, $rows, $compared, 15.0);

    expect($page->script('location.search'))->toBe('?period='.$this->period->id.'&goal='.$this->goal->id)
        ->and($page->script($fits))->toBeTrue();
    $page->assertNoJavaScriptErrors();

    $again = visitAdminEditor('/admin/experiments?period='.$this->period->id.'&goal='.$this->goal->id, $width);
    waitForScript($again, $rows, $compared, 15.0);

    // As long a name as a goal can have is cut in its button, and widens nothing.
    $this->goal->forceFill(['name' => str_repeat('On to a post ', 9).'yes'])->save();
    $long = visitAdminEditor('/admin/experiments?period='.$this->period->id.'&goal='.$this->goal->id, $width);
    waitForScript($long, $rows, $compared, 15.0);
    expect($long->script("document.querySelector('#rg-admin-period-goal').textContent.includes('On to a post On to a post')"))->toBeTrue()
        ->and($long->script($fits))->toBeTrue();
})->with([1440, 390]);
