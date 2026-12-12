<?php

use App\Models\EngagementBoard;
use App\Models\EngagementBoardScore;
use App\Models\ProjectSettings;
use App\Models\User;
use Carbon\CarbonImmutable;

use function Pest\Laravel\actingAs;

/*
 * Leaderboards in a real browser (docs/architecture/engagement.md,
 * "Leaderboards"): the site's list and a board's standings, and Engagement →
 * Leaderboards with a board's page, at a phone's width and a desktop's without
 * the page scrolling sideways.
 */
beforeEach(function () {
    ProjectSettings::factory()->create();
    allowEngagementOnSite();
    $board = EngagementBoard::query()->create(['key' => 'weekly-points', 'name' => 'Weekly points', 'measure' => 'points', 'period' => 'week', 'status' => 'active']);
    $period = (string) $board->currentPeriod(CarbonImmutable::now());

    foreach ([120, 90, 90, 40] as $score) {
        EngagementBoardScore::query()->create(['board_id' => $board->id, 'period' => $period, 'user_id' => User::factory()->create()->id, 'score' => $score]);
    }
});

it('fits the leaderboards on the site on a phone and a desktop', function (string $url, int $width) {
    actingAs(User::factory()->create());
    $page = visit($url);
    resizeAndSettle($page, $width, 900);

    $page->assertSee('Weekly points');

    expect($page->script('document.documentElement.scrollWidth > window.innerWidth'))->toBeFalse("{$url} scrolls sideways at {$width}");

    $page->assertNoJavaScriptErrors();
})->with(['/boards', '/boards/weekly-points'])->with([390, 1440]);

it('fits Engagement → Leaderboards and a board’s page at every width', function (string $url) {
    actingAs(User::factory()->admin()->create());
    $page = visitAdminEditor($url);

    foreach ([1440, 1024, 390] as $width) {
        resizeAndSettle($page, $width, 900);

        expect($page->script('document.documentElement.scrollWidth > window.innerWidth'))->toBeFalse("the page scrolls sideways at {$width} on {$url}");
    }

    $page->assertNoJavaScriptErrors();
})->with(['/admin/engagement/boards', '/admin/engagement/boards/weekly-points', '/admin/engagement/titles', '/admin/engagement']);
