<?php

use App\Enums\StudioActionStatus;
use App\Enums\StudioPlanPublicationMode;
use App\Enums\StudioPlanStatus;
use App\Models\Post;
use App\Models\StudioAction;
use App\Models\User;
use Carbon\CarbonImmutable;

use function Pest\Laravel\actingAs;

/**
 * A publication from its Publication step to its last comment, and the
 * Action queue, in a real browser: the preview of what approval writes,
 * Review and confirm asked first, the plan run to its end — every job of it
 * handled the moment it is pushed, as the test server runs them — and
 * followed; the executor switched on from the queue, and an action cancelled
 * there with its branch; and a published post's comments started at the
 * moment it was published, from the calendar's own button. Neither page ever
 * scrolls sideways.
 *
 * One kind of page per test: the test server reads the top bar's actions
 * from the first page it drew.
 */
beforeEach(function () {
    $this->admin = User::factory()->admin()->create(['username' => 'daria_k']);
    actingAs($this->admin);
});

it('approves a historical plan from its Publication step once confirmed, runs it to its end, and follows it there', function (int $width) {
    switchStudioExecution(true);
    [$plan] = approvableStudioPlanWithDiscussion(['publication_mode' => StudioPlanPublicationMode::AtDate, 'publish_at' => CarbonImmutable::now()->subDays(5)->startOfMinute()]);
    $page = visitAdminEditor("/admin/studio-plans/{$plan->id}/edit", $width);

    $page->script("[...document.querySelectorAll('.rg-admin-studio__step')][2].click()");
    waitForScript($page, "document.querySelector('.rg-admin-studio__position')?.textContent.trim()", 'Step 3 of 3 · Publication');
    waitForScript($page, "document.querySelectorAll('.rg-admin-studio__plan [role=\"table\"] [role=\"row\"]:not(.rg-admin-table__row--head)').length", 7);

    expect($page->script(<<<'JS'
        (() => ({
            overdue: [...document.querySelectorAll('.rg-admin-card__title')].some((title) => title.textContent.trim() === 'Overdue actions'),
            ready: document.body.textContent.includes('Everything the approval checks is in order.'),
            states: [...new Set([...document.querySelectorAll('.rg-admin-studio__plan .rg-admin-badge')].map((badge) => badge.textContent.trim()))],
            review: document.querySelector('.rg-admin-studio__footer .rg-admin-button--primary')?.disabled,
            overflow: document.documentElement.scrollWidth > window.innerWidth,
        }))()
    JS))->toBe(['overdue' => true, 'ready' => true, 'states' => ['Ready to run'], 'review' => false, 'overflow' => false]);

    $page->click('.rg-admin-studio__footer .rg-admin-button--primary');
    waitForScript($page, "document.getElementById('rg-admin-studio-plan-approve-title')?.textContent.trim()", 'Confirm this publication?');
    waitForScript($page, "document.getElementById('rg-admin-studio-plan-approve').textContent.includes('7 overdue: they run right after approval')");

    $page->click('#rg-admin-studio-plan-approve .rg-admin-button--primary');

    // Opened again, closed, the plan run to its end.
    waitForScript($page, "document.querySelector('.rg-admin-studio__header .rg-admin-badge')?.textContent.trim()", 'Completed', 10.0);
    waitForScript($page, "[...document.querySelectorAll('.rg-admin-toast .rg-admin-toast__text')].at(-1)?.textContent.trim() ?? ''", 'Publication approved. Its actions run as they become due.');

    expect($page->script(<<<'JS'
        (() => ({
            step: document.querySelector('.rg-admin-studio__position')?.textContent.trim(),
            status: document.body.textContent.includes('Publication status'),
            openPost: [...document.querySelectorAll('.rg-admin-studio__plan a')].some((link) => link.textContent.trim() === 'Open post'),
            states: [...new Set([...document.querySelectorAll('.rg-admin-studio__plan [role="table"] .rg-admin-badge')].map((badge) => badge.textContent.trim()))],
            review: !! [...document.querySelectorAll('.rg-admin-studio__footer button')].find((button) => button.textContent.includes('Review and confirm')),
            overflow: document.documentElement.scrollWidth > window.innerWidth,
        }))()
    JS))->toBe(['step' => 'Step 3 of 3 · Publication', 'status' => true, 'openPost' => true, 'states' => ['Done'], 'review' => false, 'overflow' => false]);

    expect($plan->fresh()->status)->toBe(StudioPlanStatus::Completed)
        ->and(Post::query()->sole()->created_at->toDateTimeString())->toBe($plan->publish_at->toDateTimeString());
})->with([1440, 390]);

it('runs what waited the moment the executor is switched on in the Action queue, and cancels an action there with its branch once confirmed', function (int $width) {
    switchStudioExecution(false);
    [$plan, $saved] = approvableStudioPlanWithDiscussion();
    approveStudioPlan($this->admin, $plan);
    $actions = studioActionsByNode($plan, $saved);
    $page = visitAdminEditor('/admin/studio-actions', $width);

    waitForScript($page, "document.querySelector('.rg-admin-studio-queue__executor-text strong')?.textContent.trim()", 'Executor off.');
    expect($page->script('document.documentElement.scrollWidth > window.innerWidth'))->toBeFalse();

    // Switched on, asked first: the post, due now, runs at once.
    $page->click('.rg-admin-studio-queue__executor .rg-admin-button');
    waitForScript($page, "document.getElementById('rg-admin-studio-execution-switch-title')?.textContent.trim()", 'Switch the executor on?');
    $page->click('#rg-admin-studio-execution-switch .rg-admin-button--primary');
    waitForScript($page, "document.querySelector('.rg-admin-studio-queue__executor-text strong')?.textContent.trim()", 'Executor on.');

    expect($actions['post']->fresh()->status)->toBe(StudioActionStatus::Done);

    // c1, still to come, cancelled with its two replies.
    $page->click("[wire\\:click=\"askToCancel({$actions['c1']->id})\"]");
    waitForScript($page, "document.getElementById('rg-admin-studio-action-cancel-title')?.textContent.trim()", 'Cancel this action?');
    $page->click('#rg-admin-studio-action-cancel .rg-admin-button--primary');
    waitForScript($page, "[...document.querySelectorAll('.rg-admin-toast .rg-admin-toast__text')].at(-1)?.textContent.trim() ?? ''", 'Action #'.$actions['c1']->id.' cancelled with 2 actions depending on it');

    expect(StudioAction::query()->whereKey([$actions['c1']->id, $actions['c2']->id, $actions['c3']->id])->pluck('status')->unique()->values()->all())->toBe([StudioActionStatus::Cancelled])
        ->and($page->script('document.documentElement.scrollWidth > window.innerWidth'))->toBeFalse();
})->with([1440, 390]);

it('starts a published post\'s comments at the moment it was published, from a button of the calendar, which lets nothing be chosen before it', function () {
    $post = memberPublishedPost('2026-12-10 09:12:41');
    $boost = studioBoostOf($post);
    $page = visitAdminEditor("/admin/studio-plans/{$boost->id}/edit");
    $dialog = '#rg-admin-studio-publish-at-dialog';
    $value = "document.querySelector('#rg-admin-studio-publish-at .rg-admin-date-time__value')?.textContent.trim()";
    $preset = "[...document.querySelectorAll('{$dialog} .rg-admin-date-time__preset')].find((pick) => pick.textContent.trim() === 'Post published')";

    $page->script("[...document.querySelectorAll('.rg-admin-studio__step')][2].click()");
    waitForScript($page, "document.querySelector('.rg-admin-studio__position')?.textContent.trim()", 'Step 3 of 3 · Publication');
    $page->script("[...document.querySelectorAll('.rg-admin-radio-card')].find((card) => card.textContent.includes('Start at a chosen moment')).click()");
    waitForScript($page, $value, 'Choose a date and time');

    // In another zone — the browser's own, which the page asks for — the same moment, a wall clock of that zone.
    $page->script(<<<'JS'
        (() => {
            const options = Intl.DateTimeFormat.prototype.resolvedOptions
            Intl.DateTimeFormat.prototype.resolvedOptions = function () { return { ...options.call(this), timeZone: 'Asia/Tokyo' } }
        })()
    JS);
    $page->script("Livewire.find(document.querySelector('#rg-admin-studio-publish-at').closest('[wire\\\\:id]').getAttribute('wire:id')).useZone('Asia/Tokyo')");
    waitForScript($page, "document.querySelector('#rg-admin-studio-publish-at-hint').textContent.includes('Asia/Tokyo')");

    $page->click('#rg-admin-studio-publish-at');
    // Open, with the focus on a day: the one it opens on.
    waitForScript($page, "document.activeElement?.closest('{$dialog}') !== null && ! {$preset}.disabled");
    $page->script("{$preset}.click()");
    waitForScript($page, "document.querySelector('{$dialog} .rg-admin-date-time__summary').textContent.trim().startsWith('Thu 10 Dec 2026 · 18:12:41')");

    expect($page->script("document.querySelector('{$dialog} button[aria-label=\"Wednesday 9 December 2026\"]').disabled"))->toBeTrue()
        ->and($page->script("document.querySelector('{$dialog} button[aria-label=\"Thursday 10 December 2026\"]').disabled"))->toBeFalse();

    $page->script("[...document.querySelectorAll('{$dialog} button')].find((button) => button.textContent.trim() === 'Apply').click()");
    waitForScript($page, $value, 'Thu 10 Dec 2026 · 18:12:41');
    $page->click('.rg-admin-topbar__editor .rg-admin-button--primary');
    waitForScript($page, "[...document.querySelectorAll('.rg-admin-toast .rg-admin-toast__text')].at(-1)?.textContent.trim() ?? ''", 'Draft saved');

    expect($boost->fresh()->publish_at->toDateTimeString())->toBe('2026-12-10 09:12:41');
});
