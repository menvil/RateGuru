<?php

use App\Enums\UserStatus;
use App\Models\User;

use function Pest\Laravel\actingAs;

/**
 * People in a real browser: the list at each width, a sanction from the row
 * menu with the keyboard and Undo, and a person's editor in the drawer over
 * the list — its unsaved count, Cancel, a change of role saved after
 * confirming it, and a sanction from it with Undo.
 *
 * One kind of page per test: the test server reads the top bar's actions
 * from the first page it drew.
 */
beforeEach(function () {
    $this->admin = User::factory()->admin()->create(['username' => 'daria_k']);
    actingAs($this->admin);

    $this->member = User::factory()->create(['username' => 'grumpy_max', 'name' => 'Max Wagner', 'trust_level' => 0, 'created_at' => now()->subDay()]);
});

it('draws the list in Admin v2 at every width, the less needed columns giving way, the table scrolling inside its card and never the page', function (int $width, array $shown) {
    $page = visitAdminEditor('/admin/users', $width);

    expect($page->script(<<<'JS'
        (() => {
            const scroll = document.querySelector('.rg-admin-table__scroll')
            const grid = scroll.querySelector('[role="table"]')

            return {
                headings: [...document.querySelectorAll('h1')].map((h) => h.textContent.trim()),
                columns: [...document.querySelectorAll('[role="columnheader"]')].map((cell) => cell.textContent.trim()),
                shown: [...document.querySelectorAll('[role="columnheader"]')].filter((cell) => cell.checkVisibility()).map((cell) => cell.textContent.trim()),
                // Every row draws as many cells as the header, on as many tracks as the grid has.
                aligned: [...document.querySelectorAll('[role="row"]')].every((row) => [...row.children].filter((cell) => cell.checkVisibility()).length
                    === getComputedStyle(row).gridTemplateColumns.split(' ').length),
                scrollsWhenNarrower: (scroll.scrollWidth > scroll.clientWidth) === (grid.offsetWidth > scroll.clientWidth),
                overflow: document.documentElement.scrollWidth > window.innerWidth,
            }
        })()
    JS))->toBe([
        'headings' => ['Users'],
        'columns' => ['Username', 'Email', 'Location', 'Role', 'Status', 'Trust', 'Posts', 'Post votes', 'Answers', 'Comments', 'Comment votes', 'Reports filed', 'Reports received', 'Actions'],
        'shown' => $shown,
        'aligned' => true,
        'scrollsWhenNarrower' => true,
        'overflow' => false,
    ]);
})->with([
    // The less needed columns give way as the card narrows, until the card scrolls.
    'a wide screen' => [1920, ['Username', 'Email', 'Location', 'Role', 'Status', 'Trust', 'Posts', 'Post votes', 'Answers', 'Comments', 'Comment votes', 'Reports filed', 'Reports received', 'Actions']],
    'a laptop' => [1440, ['Username', 'Email', 'Location', 'Status', 'Posts', 'Answers', 'Reports received', 'Actions']],
    'a small laptop' => [1280, ['Username', 'Email', 'Location', 'Status', 'Reports received', 'Actions']],
    'a tablet sideways' => [1024, ['Username', 'Email', 'Location', 'Status', 'Reports received', 'Actions']],
    'a tablet' => [768, ['Username', 'Email', 'Status', 'Reports received', 'Actions']],
    'a phone' => [390, ['Username', 'Email', 'Status', 'Reports received', 'Actions']],
]);

it('limits someone from the row menu with the keyboard, and Undo restores access', function () {
    $page = visitAdminEditor('/admin/users');
    $trigger = "#rg-admin-user-{$this->member->id}-actions";

    $page->keys($trigger, 'ArrowDown');
    waitForScript($page, "document.activeElement?.closest('{$trigger}-menu') !== null");

    // Down to Limit: Edit user, View posts, Mark trusted, Limit.
    foreach (range(1, 3) as $step) {
        $page->keys(':focus', 'ArrowDown');
    }
    waitForScript($page, "document.activeElement?.querySelector('.rg-admin-menu__label')?.textContent.trim()", 'Limit');
    $page->keys(':focus', 'Enter');

    waitForScript($page, "document.querySelector('.rg-admin-dialog__title')?.textContent.trim()", 'Limit grumpy_max?');
    confirmAdminDialog($page);
    waitForScript($page, "document.querySelector('#rg-admin-user-{$this->member->id} .rg-admin-badge')?.textContent.trim()", 'Limited');

    expect($this->member->fresh()->status)->toBe(UserStatus::Limited);

    $page->click('.rg-admin-toast .rg-admin-toast__action');
    waitForScript($page, "document.querySelector('#rg-admin-user-{$this->member->id} .rg-admin-badge')?.textContent.trim()", 'Active');

    expect($this->member->fresh()->status)->toBe(UserStatus::Active);
});

it('counts the unsaved changes in a person\'s drawer, and keeps nothing on Cancel', function () {
    $page = visitAdminEditor('/admin/users');

    $page->click("#rg-admin-user-{$this->member->id} .rg-admin-table__name");
    waitForScript($page, "document.querySelector('#rg-admin-user-editor .rg-admin-drawer__title')?.textContent.trim()", 'grumpy_max', 10.0);
    waitForScript($page, 'location.search', "?user={$this->member->id}");

    $page->type('#rg-admin-user-name', 'Max W.');
    waitForScript($page, "document.querySelector('.rg-admin-editor-drawer__unsaved')?.textContent.trim()", '1 unsaved change');
    $page->click('.rg-admin-radio-card:last-child');
    waitForScript($page, "document.querySelector('.rg-admin-editor-drawer__unsaved')?.textContent.trim()", '2 unsaved changes');

    $page->click('#rg-admin-user-editor .rg-admin-drawer__footer .rg-admin-button--secondary');
    waitForScript($page, "document.getElementById('rg-admin-user-editor') === null");

    $page->click("#rg-admin-user-{$this->member->id} .rg-admin-table__name");
    waitForScript($page, "document.getElementById('rg-admin-user-name')?.value", 'Max Wagner');

    expect($this->member->fresh()->name)->toBe('Max Wagner');
});

it('saves a change of role from the drawer once it is confirmed over it', function () {
    $page = visitAdminEditor("/admin/users?user={$this->member->id}");

    waitForScript($page, "!! document.getElementById('rg-admin-user-editor')", true, 10.0);
    // By its name: the roles come in the editor's order, not a fixed place.
    $page->script("[...document.querySelectorAll('.rg-admin-user__role [role=\"radio\"]')].find((radio) => radio.textContent.trim() === 'Moderator').click()");
    waitForScript($page, "! document.querySelector('#rg-admin-user-editor .rg-admin-drawer__footer .rg-admin-button--primary').disabled");
    $page->click('#rg-admin-user-editor .rg-admin-drawer__footer .rg-admin-button--primary');

    waitForScript($page, "document.querySelector('.rg-admin-dialog__title')?.textContent.trim()", 'Change role to Moderator?');
    confirmAdminDialog($page);
    waitForScript($page, "[...document.querySelectorAll('.rg-admin-toast .rg-admin-toast__text')].at(-1)?.textContent.trim() ?? ''", 'Changes to grumpy_max saved');
    waitForScript($page, "document.getElementById('rg-admin-user-editor') === null");

    expect($this->member->fresh()->role->value)->toBe('moderator');
});

it('keeps the list still under the drawer once the role confirmation over it has gone, and scrolls again once the save has closed the drawer too', function () {
    // A regression check of the counted lock where two overlays go one answer apart: the confirmation with the
    // editor's own answer, the drawer with the list's after it. Both going with one answer, which once left the page
    // locked for good, is the sample library's test.
    User::factory()->count(30)->create();
    $page = visitAdminEditor("/admin/users?user={$this->member->id}");

    waitForScript($page, "!! document.getElementById('rg-admin-user-editor')", true, 10.0);
    $page->script("[...document.querySelectorAll('.rg-admin-user__role [role=\"radio\"]')].find((radio) => radio.textContent.trim() === 'Moderator').click()");
    waitForScript($page, "! document.querySelector('#rg-admin-user-editor .rg-admin-drawer__footer .rg-admin-button--primary').disabled");
    $page->click('#rg-admin-user-editor .rg-admin-drawer__footer .rg-admin-button--primary');
    waitForScript($page, "document.querySelector('.rg-admin-dialog__title')?.textContent.trim()", 'Change role to Moderator?');

    expect($page->script(adminPageScrollLocked()))->toBeTrue();

    // Noted as the editor's answer is drawn, before the list's can be: the confirmation gone, the drawer still there.
    $page->script("() => { window.__rgBetweenAnswers = null; Livewire.hook('morphed', ({ component }) => { if (component.name === 'admin.user-editor' && window.__rgBetweenAnswers === null && ! document.querySelector('.rg-admin-dialog')) { window.__rgBetweenAnswers = { drawer: !! document.getElementById('rg-admin-user-editor'), locked: ".adminPageScrollLocked().' } } }); return true }');
    confirmAdminDialog($page);
    waitForScript($page, "document.getElementById('rg-admin-user-editor') === null");

    expect($page->script('window.__rgBetweenAnswers'))->toBe(['drawer' => true, 'locked' => true]);
    assertAdminPageScrolls($page);
    expect($this->member->fresh()->role->value)->toBe('moderator');
});

it('limits someone from their drawer, the drawer and the row both showing it, and Undo restores access', function () {
    $page = visitAdminEditor("/admin/users?user={$this->member->id}");

    waitForScript($page, "!! document.getElementById('rg-admin-user-editor')", true, 10.0);
    $page->script("[...document.querySelectorAll('#rg-admin-user-editor .rg-admin-reports__actions .rg-admin-button')].find((button) => button.textContent.trim() === 'Limit').click()");

    waitForScript($page, "document.querySelector('.rg-admin-dialog__title')?.textContent.trim()", 'Limit grumpy_max?');
    confirmAdminDialog($page);

    // The drawer stays open, over a list that shows the change too.
    waitForScript($page, "document.querySelector('#rg-admin-user-editor .rg-admin-user__status .rg-admin-badge')?.textContent.trim()", 'Limited');
    waitForScript($page, "document.querySelector('#rg-admin-user-{$this->member->id} .rg-admin-badge')?.textContent.trim()", 'Limited');

    expect($this->member->fresh()->status)->toBe(UserStatus::Limited);

    $page->click('.rg-admin-toast .rg-admin-toast__action');
    waitForScript($page, "document.querySelector('#rg-admin-user-{$this->member->id} .rg-admin-badge')?.textContent.trim()", 'Active');
    waitForScript($page, "document.querySelector('#rg-admin-user-editor .rg-admin-user__status .rg-admin-badge')?.textContent.trim()", 'Active');

    expect($this->member->fresh()->status)->toBe(UserStatus::Active);
});

it('fits a person\'s seven counts in the editor, five-digit figures too, in one row and three to a row on a phone', function (int $width, array $rows) {
    $page = visitAdminEditor("/admin/users?user={$this->member->id}", $width);
    waitForScript($page, "document.querySelectorAll('.rg-admin-editor-drawer__stats .rg-admin-stat').length === 7");

    expect($page->script(<<<'JS'
        (() => {
            const stats = [...document.querySelectorAll('.rg-admin-editor-drawer__stats .rg-admin-stat')]
            // As large a figure as a busy account has, in every count.
            stats.forEach((stat) => { stat.querySelector('.rg-admin-stat__value').textContent = '12,345' })
            const tops = [...new Set(stats.map((stat) => Math.round(stat.getBoundingClientRect().top)))].sort((a, b) => a - b)

            return {
                rows: tops.map((top) => stats.filter((stat) => Math.round(stat.getBoundingClientRect().top) === top).map((stat) => stat.querySelector('.rg-admin-stat__label').textContent.trim())),
                // Each figure stays inside its own count, never over the next: its text measured, not its box, which
                // stretches to the count's width however wide the figure is.
                fits: stats.every((stat) => {
                    const text = document.createRange()
                    text.selectNodeContents(stat.querySelector('.rg-admin-stat__value'))
                    const value = text.getBoundingClientRect()
                    const box = stat.getBoundingClientRect()

                    return value.left >= box.left - 0.5 && value.right <= box.right + 0.5
                }),
                overflow: document.documentElement.scrollWidth > window.innerWidth,
            }
        })()
    JS))->toBe(['rows' => $rows, 'fits' => true, 'overflow' => false]);
})->with([
    'a laptop' => [1440, [['Posts', 'Post votes', 'Answers', 'Comments', 'Comment votes', 'Reports filed', 'Reports received']]],
    'a phone' => [390, [['Posts', 'Post votes', 'Answers'], ['Comments', 'Comment votes'], ['Reports filed', 'Reports received']]],
]);
