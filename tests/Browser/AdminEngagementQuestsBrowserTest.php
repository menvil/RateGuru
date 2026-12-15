<?php

use App\Models\EngagementMedal;
use App\Models\EngagementQuest;
use App\Models\User;

use function Pest\Laravel\actingAs;

/*
 * Engagement → Quests in a real browser: the list and a quest's page at every
 * width without the page scrolling sideways; and a quest's tasks built in the
 * condition editor in its tasks mode, its weekdays and its reward, reaching
 * the quest as saved.
 */
beforeEach(function () {
    actingAs(User::factory()->admin()->create());
});

it('fits every width without the page scrolling sideways', function (string $url) {
    $page = visitAdminEditor($url);

    foreach ([1440, 1024, 390] as $width) {
        resizeAndSettle($page, $width, 900);

        expect($page->script('document.documentElement.scrollWidth > window.innerWidth'))->toBeFalse("the page scrolls sideways at {$width} on {$url}");
    }

    $page->assertNoJavaScriptErrors();
})->with(['/admin/engagement/quests', '/admin/engagement/quests?kind=personal', '/admin/engagement/quests/daily-set', '/admin/engagement/quests/try-the-games']);

it('saves a quest’s tasks, weekdays and reward, the task counted over the quest’s day', function () {
    // A medal members can earn, for the reward: a quest gives none switched off.
    EngagementMedal::query()->where('key', 'getting-warm')->update(['status' => EngagementMedal::ACTIVE]);
    $page = visitAdminEditor('/admin/engagement/quests/daily-set');
    // At a desktop's width, whatever width a test before it left the browser at.
    resizeAndSettle($page, 1440, 900);

    waitForScript($page, "document.querySelector('[data-condition-editor] .rg-admin-condition__summary')?.textContent.includes('Done when: Voted on a post')");
    // A daily quest's tasks count its day: no period to choose, no row of what must not be.
    expect($page->script("document.getElementById('rg-admin-condition-task-0-period') === null && document.getElementById('rg-admin-condition-task-0-signal') !== null"))->toBeTrue()
        ->and($page->script("[...document.querySelectorAll('[data-condition-editor] button')].some((button) => button.textContent.includes('Exclude'))"))->toBeFalse();

    $page->select('#rg-admin-condition-task-0-signal', 'game.completed');
    waitForScript($page, "document.querySelector('[data-condition-editor] .rg-admin-condition__summary')?.textContent.includes('Game completed')");
    // The page's own copy of the tasks has it too, before anything else asks the server: the editor hands it over.
    waitForScript($page, "Livewire.all().some((component) => component.\$wire.data?.tasks?.rows?.[0]?.signal === 'game.completed')");
    $page->click('button.rg-admin-quests__day:nth-child(7)');
    waitForScript($page, "document.querySelector('button.rg-admin-quests__day:nth-child(7)').getAttribute('aria-pressed')", 'false');
    $page->click('Add reward');
    waitForScript($page, "document.querySelectorAll('.rg-admin-quests__reward').length", 2);

    $page->click('.rg-admin-topbar__editor .rg-admin-button--primary');
    waitForScript($page, "document.querySelector('.rg-admin-toast .rg-admin-toast__text')?.textContent.trim()", 'Saved Daily set.');

    $quest = EngagementQuest::query()->where('key', 'daily-set')->sole();

    expect($quest->tasks['rows'][0])->toMatchArray(['signal' => 'game.completed', 'period' => ['type' => 'today']])
        ->and($quest->days)->toBe([1, 2, 3, 4, 5, 6])
        ->and(array_column($quest->rewards, 'type'))->toBe(['xp', 'medal']);

    $page->assertNoJavaScriptErrors();
});
