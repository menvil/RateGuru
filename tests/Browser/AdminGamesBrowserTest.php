<?php

use App\Actions\Games\CreateGameAction;
use App\Data\Games\GameGeneralData;
use App\Enums\BuiltInGoal;
use App\Enums\GameAudience;
use App\Filament\Resources\Games\GameResource;
use App\Models\GameAttempt;
use App\Models\GameEvent;
use App\Models\GameFlowStep;
use App\Models\GameRoundOption;
use App\Models\GameTrafficPeriod;
use App\Models\GameVersion;
use App\Models\ProjectSettings;

use function Pest\Laravel\actingAs;

/**
 * Growth → Games in a real browser: the library and every tab of the editor
 * at each width, never wider than the screen; the General tab saved from the
 * top bar; a round's option filled from the post picker, played in the live
 * preview before it is saved, and saved; a round moved by dragging; a version
 * published and given the traffic; and the preview playing in its phone, with
 * Journey following it.
 *
 * No picture is uploaded here: the browser test server hands the application
 * no uploaded files. Uploads are covered through Livewire in the Feature tests.
 *
 * One kind of page per test: the test server reads the top bar's actions from
 * the first page it drew.
 */
beforeEach(function () {
    ProjectSettings::factory()->create();
    $this->draft = publishableGameDraft(2);
    actingAs($this->draft['admin']);
});

function pageOverflows(mixed $page): bool
{
    return (bool) $page->script('document.documentElement.scrollWidth > window.innerWidth');
}

it('draws the library at every width, the table scrolling inside its card and never the page', function (int $width) {
    $page = visitAdminEditor('/admin/games', $width);

    expect($page->script(<<<'JS'
        (() => {
            const scroll = document.querySelector('.rg-admin-table__scroll')
            const grid = scroll.querySelector('[role="table"]')

            return {
                columns: [...document.querySelectorAll('[role="columnheader"]')].map((cell) => cell.textContent.trim()),
                scrollsWhenNarrower: (scroll.scrollWidth > scroll.clientWidth) === (grid.offsetWidth > scroll.clientWidth),
            }
        })()
    JS))->toBe([
        'columns' => ['Game', 'Last version', 'Status', 'Plays', 'Completion', 'Goal rate', 'Last updated', 'Actions'],
        'scrollsWhenNarrower' => true,
    ])->and(pageOverflows($page))->toBeFalse();

    $page->assertNoJavaScriptErrors();
})->with([1440, 1280, 1024, 390]);

it('draws every tab of the editor at every width, never wider than the screen', function (string $tab, int $width) {
    liveGame($this->draft);
    $page = visitAdminEditor(GameResource::getUrl($tab, ['record' => $this->draft['game']]), $width);

    // A tab's badge, such as the number of versions, follows its name.
    expect($page->script("[...document.querySelectorAll('.rg-admin-tab')].map((tab) => tab.textContent.trim().split(/\\s+/)[0])"))
        ->toBe(['General', 'Content', 'Flow', 'Versions', 'Traffic', 'Value', 'Analytics', 'Preview'])
        ->and($page->script("document.querySelector('.rg-admin-tab[aria-current=\"page\"]')?.textContent.trim().split(/\\s+/)[0]"))
        ->toBe(['edit' => 'General', 'content' => 'Content', 'flow' => 'Flow', 'versions' => 'Versions', 'traffic' => 'Traffic', 'value' => 'Value', 'analytics' => 'Analytics', 'preview' => 'Preview'][$tab])
        ->and(pageOverflows($page))->toBeFalse();

    $page->assertNoJavaScriptErrors();
})->with(['edit', 'content', 'flow', 'versions', 'traffic', 'value', 'analytics', 'preview'])->with([1440, 1024, 390]);

it('saves the General tab from the top bar', function () {
    $game = $this->draft['game'];
    $page = visitAdminEditor(GameResource::getUrl('edit', ['record' => $game]));

    $page->type('#rg-admin-game-title-field', 'Taste Test');
    waitForScript($page, "document.querySelector('.rg-admin-topbar__editor .rg-admin-button--primary')?.disabled", false, 10.0);
    $page->click('.rg-admin-topbar__editor .rg-admin-button--primary');
    waitForScript($page, "document.getElementById('rg-admin-game-title')?.textContent.trim()", 'Taste Test', 10.0);

    expect($game->fresh()->title)->toBe('Taste Test');

    $page->assertNoJavaScriptErrors();
});

it('fills a round’s option from the post picker and saves it', function () {
    $game = app(CreateGameAction::class)->handle($this->draft['admin'], new GameGeneralData(title: 'Picker Game', internalName: 'Picker Game', slug: 'picker-game'));
    $post = gamePost(900, 100);
    $page = visitAdminEditor(GameResource::getUrl('content', ['record' => $game]), 1440);

    expect($page->script('Alpine.store("adminEditor").changes'))->toBe(0);

    $page->click('aside button[wire\\:click="addRound"]');
    waitForScript($page, "!! document.querySelector('button[wire\\\\:click^=\"openPicker\"]')", true, 10.0);
    // A round only the draft has is unsaved.
    waitForScript($page, 'Alpine.store("adminEditor").changes > 0', true, 10.0);
    // The option's tile opens the picker, as its Choose post does.
    $page->click('.rg-admin-games__option-tile[wire\\:click="openPicker(0, 0)"]');
    waitForScript($page, "!! document.querySelector('#rg-admin-game-picker .rg-admin-games__picker-item')", true, 10.0);
    $page->click('#rg-admin-game-picker button[wire\\:click="pickPost('.$post->id.')"]');
    waitForScript($page, "document.body.textContent.includes('#".$post->id."') && ! document.querySelector('#rg-admin-game-picker .rg-admin-games__picker-item')", true, 10.0);
    // The live preview plays the round before it is saved: at 1440, beside the sets and rounds, it opens over the page.
    $page->click('.rg-admin-games__live-open');
    waitForScript($page, "!! document.querySelector('[data-testid=\"game-live-preview\"]')?.contentDocument?.querySelector('[data-testid=\"game-option-0\"]')", true, 10.0);
    // Closed again, so the top bar it covers takes the click.
    $page->click('.rg-admin-games__live-close');
    waitForScript($page, "getComputedStyle(document.querySelector('.rg-admin-games__pane--live')).display === 'none'", true, 10.0);
    $page->click('.rg-admin-topbar__editor .rg-admin-button--primary');
    waitForScript($page, '! (window.Alpine?.store("adminEditor")?.changes > 0)', true, 10.0);

    expect(GameRoundOption::query()->where('post_id', $post->id)->exists())->toBeTrue();

    $page->assertNoJavaScriptErrors();
});

it('moves a round by dragging it, counts the move as one change, and writes later edits to that round alone', function () {
    $set = $this->draft['set'];
    $page = visitAdminEditor(GameResource::getUrl('content', ['record' => $this->draft['game']]), 1440);

    // Round 2 dragged onto Round 1: it takes the first place, and Round 1 stays on screen.
    $page->script(<<<'JS'
        (() => {
            const rows = [...document.querySelectorAll('.rg-admin-games__round-row')]
            const transfer = new DataTransfer()
            rows[1].dispatchEvent(new DragEvent('dragstart', { bubbles: true, dataTransfer: transfer }))
            rows[0].dispatchEvent(new DragEvent('dragover', { bubbles: true, cancelable: true, dataTransfer: transfer }))
            rows[0].dispatchEvent(new DragEvent('drop', { bubbles: true, cancelable: true, dataTransfer: transfer }))
            rows[1].dispatchEvent(new DragEvent('dragend', { bubbles: true, dataTransfer: transfer }))
        })()
    JS);
    waitForScript($page, "[...document.querySelectorAll('.rg-admin-games__round-name')].map((name) => name.textContent.trim()).join()", 'Round 2,Round 1', 10.0);

    expect($page->script('Alpine.store("adminEditor").changes'))->toBe(1)
        ->and($page->script("document.getElementById('rg-admin-round-name').value"))->toBe('Round 1');

    $page->type('#rg-admin-round-question', 'Moved, then edited?');
    waitForScript($page, 'Alpine.store("adminEditor").changes', 2, 10.0);
    $page->click('.rg-admin-topbar__editor .rg-admin-button--primary');
    waitForScript($page, '! (window.Alpine?.store("adminEditor")?.changes > 0)', true, 10.0);

    $rounds = $set->rounds()->get()->keyBy('internal_name');

    expect($rounds['Round 2']->position)->toBe(0)
        ->and($rounds['Round 1']->position)->toBe(1)
        ->and($rounds['Round 1']->question)->toBe('Moved, then edited?')
        ->and($rounds['Round 2']->question)->not->toBe('Moved, then edited?');

    $page->assertNoJavaScriptErrors();
});

it('adds a step at the end of a flow, counts it as unsaved, and saves it in its place', function () {
    $page = visitAdminEditor(GameResource::getUrl('flow', ['record' => $this->draft['game']]), 1440);

    expect($page->script('Alpine.store("adminEditor").changes'))->toBe(0);

    $page->click('button[wire\\:click="insertStep(\'share\')"]');
    waitForScript($page, 'Alpine.store("adminEditor").changes > 0', true, 10.0);
    $page->click('.rg-admin-topbar__editor .rg-admin-button--primary');
    waitForScript($page, 'Alpine.store("adminEditor").changes === 0', true, 10.0);

    expect(GameFlowStep::query()->where('flow_id', $this->draft['flow']->id)->orderBy('position')->pluck('type')->map(fn ($type) => $type->value)->all())
        ->toBe(['landing', 'game', 'full_result', 'share']);

    $page->assertNoJavaScriptErrors();
});

it('saves a flow from the foot of the selected step’s settings once something is unsaved', function () {
    $page = visitAdminEditor(GameResource::getUrl('flow', ['record' => $this->draft['game']]), 1440);
    $foot = "document.querySelector('[data-testid=\"game-flow-step-save\"]')";

    expect($page->script($foot.'.disabled'))->toBeTrue();

    $page->type('#rg-admin-step-title', 'Saved from below');
    waitForScript($page, $foot.'.disabled', false, 10.0);

    // Still enabled once the server drew the pane again around it.
    expect($page->script("(() => { const id = {$foot}.closest('[wire\\\\:id]').getAttribute('wire:id'); return Livewire.find(id).\$refresh().then(() => ! {$foot}.disabled) })()"))->toBeTrue();

    $page->click('[data-testid="game-flow-step-save"]');
    waitForScript($page, 'Alpine.store("adminEditor").changes === 0 && '.$foot.'.disabled', true, 10.0);

    expect(GameFlowStep::query()->where('flow_id', $this->draft['flow']->id)->where('type', 'landing')->sole()->title)->toBe('Saved from below');

    $page->assertNoJavaScriptErrors();
});

it('chooses a flow’s goal from the keyboard, and closes the goals back to Change', function () {
    $page = visitAdminEditor(GameResource::getUrl('flow', ['record' => $this->draft['game']]), 1440);
    $focused = 'document.activeElement?.dataset.testid ?? null';
    $closed = "getComputedStyle(document.getElementById('rg-admin-games-goal-menu')).display === 'none' && document.querySelector('[data-testid=\"game-flow-goal-change\"]').getAttribute('aria-expanded') === 'false'";

    // The goals open on the one in force: this flow follows its steps.
    $page->keys('[data-testid="game-flow-goal-change"]', 'Enter');
    waitForScript($page, $focused, 'game-flow-goal-option-steps', 10.0);
    $page->keys(':focus', 'ArrowDown');
    waitForScript($page, $focused, 'game-flow-goal-option-account', 10.0);
    $page->keys(':focus', 'ArrowUp');
    waitForScript($page, $focused, 'game-flow-goal-option-steps', 10.0);
    $page->keys(':focus', 'Escape');
    waitForScript($page, $focused, 'game-flow-goal-change', 10.0);
    waitForScript($page, $closed, true, 10.0);

    // Down opens them too; End and Enter choose the last goal, back on Change.
    $page->keys('[data-testid="game-flow-goal-change"]', 'ArrowDown');
    waitForScript($page, $focused, 'game-flow-goal-option-steps', 10.0);
    $page->keys(':focus', 'End');
    // The last of the whole site's: what it asks for from the start of this game is told on the card.
    $medal = builtIn(BuiltInGoal::Medal);
    waitForScript($page, $focused, 'game-flow-goal-option-funnel:'.$medal->id, 10.0);
    $page->keys(':focus', 'Enter');
    waitForScript($page, "document.querySelector('.rg-admin-games__goal-name')?.textContent.trim()", $medal->name, 10.0);
    waitForScript($page, "document.querySelectorAll('[data-testid=\"game-flow-goal-steps\"] li').length", count($medal->counts()->fromGame($this->draft['game']->id)->steps), 10.0);
    waitForScript($page, $focused, 'game-flow-goal-change', 10.0);
    waitForScript($page, $closed, true, 10.0);

    $page->assertNoJavaScriptErrors();
});

it('keeps a goal’s name inside its card on a phone, however long', function () {
    $medal = builtIn(BuiltInGoal::Medal);
    $medal->forceFill(['name' => str_repeat('Medal', 24)])->save();
    $this->draft['flow']->forceFill(['goal' => null, 'goal_id' => $medal->id])->save();
    $page = visitAdminEditor(GameResource::getUrl('flow', ['record' => $this->draft['game']]), 390);
    waitForScript($page, "document.querySelector('.rg-admin-games__goal-name')?.textContent.trim()", $medal->name, 10.0);
    $inside = fn (string $parts, string $box): bool => (bool) $page->script("(() => { const box = document.querySelector('{$box}'); return box.scrollWidth <= box.clientWidth && [...document.querySelectorAll('{$parts}')].every((part) => part.getBoundingClientRect().right <= box.getBoundingClientRect().right) })()");

    expect(pageOverflows($page))->toBeFalse()
        ->and($inside('.rg-admin-games__goal-name, [data-testid="game-flow-goal-change"]', '.rg-admin-games__goal'))->toBeTrue();
    $page->click('[data-testid="game-flow-goal-change"]');
    waitForScript($page, 'document.activeElement?.dataset.testid ?? null', 'game-flow-goal-option-funnel:'.$medal->id, 10.0);
    expect($inside('.rg-admin-games__goal-option-name', '#rg-admin-games-goal-menu'))->toBeTrue();
    $page->assertNoJavaScriptErrors();
});

it('opens every unpublished change from the keyboard, and keeps the list open while the page draws again', function () {
    liveGame($this->draft);
    $this->travel(1)->minutes();
    $rounds = $this->draft['set']->rounds()->orderBy('position')->get();
    $rounds[0]->forceFill(['question' => 'Which one, now?', 'description' => 'Go with your gut.', 'reveal_message' => 'Most picked this one.'])->save();
    $rounds[1]->forceFill(['question' => 'And this one?'])->save();
    $page = visitAdminEditor(GameResource::getUrl('content', ['record' => $this->draft['game']]), 1440);
    $all = "document.querySelector('[data-testid=\"game-unpublished-all\"]')";

    expect($page->script($all.'.open'))->toBeFalse();

    $page->keys('.rg-admin-games__unpublished-toggle', 'Enter');
    waitForScript($page, $all.'.open', true, 10.0);

    expect($page->script("(() => { const id = {$all}.closest('[wire\\\\:id]').getAttribute('wire:id'); return Livewire.find(id).\$refresh().then(() => {$all}.open) })()"))->toBeTrue()
        ->and($page->script($all.'.textContent'))->toContain('Round 2 · Question');

    $page->assertNoJavaScriptErrors();
});

it('publishes a version from Versions after asking, and gives it every visitor in Traffic', function () {
    $page = visitAdminEditor(GameResource::getUrl('versions', ['record' => $this->draft['game']]), 1280);

    $page->click('button[wire\\:click="askPublish"]');
    waitForScript($page, "!! document.querySelector('#rg-admin-game-publish button[wire\\\\:click=\"publish\"]')", true, 10.0);
    $page->click('#rg-admin-game-publish button[wire\\:click="publish"]');
    waitForScript($page, "document.body.textContent.includes('Publish V2')", true, 10.0);

    $version = GameVersion::query()->sole();
    expect($version->number)->toBe(1);

    $page = visitAdminEditor(GameResource::getUrl('traffic', ['record' => $this->draft['game']]), 1280);
    $page->click('button[wire\\:click="addVersion(\'anonymous\', '.$version->id.')"]');
    waitForScript($page, "!! document.getElementById('rg-admin-share-anonymous-".$version->id."')", true, 10.0);
    $page->click('button[wire\\:click="splitEvenly(\'anonymous\')"]');
    waitForScript($page, "document.getElementById('rg-admin-share-anonymous-".$version->id."')?.value", '100', 10.0);
    $page->click('button[wire\\:click="apply(\'anonymous\')"]');
    waitForScript($page, "document.body.textContent.includes('Current')", true, 10.0);

    expect(GameTrafficPeriod::query()->where('audience', GameAudience::Anonymous->value)->sole()->shares())->toBe([$version->id => 100]);

    $page->assertNoJavaScriptErrors();
});

it('plays the draft in the preview’s phone, marks the step on screen in Journey, and records nothing', function () {
    $page = visitAdminEditor(GameResource::getUrl('preview', ['record' => $this->draft['game']]), 1440);

    // Inside the phone the page draws the game alone: the band says it is a preview.
    waitForScript($page, <<<'JS'
        (() => {
            const doc = document.querySelector('.rg-admin-games__phone [data-testid="game-preview-frame"]')?.contentDocument

            return !! doc?.querySelector('[data-testid="game-start"]') && ! doc.querySelector('[data-testid="game-preview-banner"]')
        })()
    JS, true, 15.0);

    expect($page->script("document.querySelector('.rg-admin-games__preview-chip')?.textContent.trim()"))->toBe('Preview mode');
    // Journey marks the step once the frame has told the page which one it shows — waited for, as on every later step.
    waitForScript($page, "document.querySelector('.rg-admin-games__journey-step--current')?.textContent.trim()", 'Landing', 10.0);

    $page->script("document.querySelector('[data-testid=\"game-preview-frame\"]').contentDocument.querySelector('[data-testid=\"game-start\"]').click()");
    waitForScript($page, "!! document.querySelector('[data-testid=\"game-preview-frame\"]').contentDocument.querySelector('[data-testid=\"game-option-0\"]')", true, 10.0);
    waitForScript($page, "document.querySelector('.rg-admin-games__journey-step--current')?.textContent.trim()", 'Game', 10.0);

    expect(GameAttempt::query()->exists())->toBeFalse()
        ->and(GameEvent::query()->exists())->toBeFalse();

    $page->assertNoJavaScriptErrors();
});
