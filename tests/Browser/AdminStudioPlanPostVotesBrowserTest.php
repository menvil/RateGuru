<?php

use App\Enums\StudioActionType;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Models\StudioPlan;
use App\Models\StudioPlanVote;
use App\Models\User;
use App\Support\Studio\StudioVoteValidationRules;

use function Pest\Laravel\actingAs;

/**
 * The Post step's Votes tab in a real browser: reached with Continue from the
 * post's texts, drawn whole at every width, its votes saved as each setting
 * moves, a count shown as the buttons beside it leave it, typed in before or
 * not, and a vote's moment set by hand on the Timing tab.
 */
beforeEach(function () {
    actingAs(User::factory()->admin()->create(['username' => 'daria_k']));

    $author = User::factory()->persona()->create(['username' => 'night_owl', 'display_name' => 'Night Owl']);
    collect(['Anna Fox', 'Boris Lane', 'Carl Moss'])->each(fn (string $name) => User::factory()->persona()->create(['display_name' => $name]));
    $this->plan = StudioPlan::factory()->authoredBy($author)->create(['title' => 'A quiet harbour at dawn']);
});

/** Opens the plan's editor on the Post step's Votes tab, going there as an editor does: Continue from its media and texts. */
function visitPostVotes(StudioPlan $plan, int $width = 1440): mixed
{
    $page = visitAdminEditor("/admin/studio-plans/{$plan->id}/edit", $width);

    waitForScript($page, "document.querySelector('.rg-admin-studio__position').textContent.trim()", 'Step 1 of 3 · Post · Media & texts');
    $page->click('.rg-admin-studio__footer .rg-admin-button--primary');
    waitForScript($page, "document.querySelector('.rg-admin-studio__position').textContent.trim()", 'Step 1 of 3 · Post · Votes');
    waitForScript($page, "document.querySelector('.rg-admin-studio__votes-step').hidden === false && document.querySelector('.rg-admin-studio__post-texts').hidden === true");

    return $page;
}

it('draws the Votes tab whole at every width, never scrolling the page sideways', function (int $width) {
    $page = visitPostVotes($this->plan, $width);

    expect($page->script(<<<'JS'
        (() => ({
            cards: [...document.querySelectorAll('.rg-admin-studio__votes-step .rg-admin-card__title')].map((title) => title.textContent.trim()),
            tabs: [...document.querySelectorAll('.rg-admin-studio__votes-tabs .rg-admin-tab')].map((tab) => tab.textContent.trim().replace(/\s+/g, ' ')),
            author: [...document.querySelectorAll('.rg-admin-studio__votes-author-name, .rg-admin-studio__votes-author-note')].map((part) => part.textContent.replace(/\s+/g, ' ').trim()),
            overflow: document.documentElement.scrollWidth > window.innerWidth,
        }))()
    JS))->toBe([
        'cards' => ['Post voters', 'Post votes'],
        'tabs' => ['Votes & answers', 'Voters 0', 'Timing'],
        'author' => ['Night Owl · author', 'Can’t vote on own post'],
        'overflow' => false,
    ]);
})->with([1440, 1024, 390]);

it('tells a listener that hears only changes the number a field went back to', function () {
    $page = visitPostVotes($this->plan);

    $page->click('button[aria-label="Plan up and down votes"]');
    waitForScript($page, "!! document.getElementById('rg-admin-votes-up')");

    // A change-only listener, as the rating questions' Answers field has.
    $page->script("window.rgHeard = []; document.getElementById('rg-admin-votes-up').addEventListener('change', (event) => window.rgHeard.push(event.target.value))");

    // 3 typed, then an x: the x is dropped on the way out, and the 3 stays.
    $page->keys('#rg-admin-votes-up', ['ControlOrMeta+a', '3', 'x', 'Tab']);

    waitForScript($page, "document.getElementById('rg-admin-votes-up').value", '3');
    waitForScript($page, 'window.rgHeard', ['3']);
});

it('saves the post\'s up votes as they are set, and a vote\'s moment set by hand on the Timing tab', function () {
    $page = visitPostVotes($this->plan);
    $summary = "document.querySelector('.rg-admin-studio__votes-step .rg-admin-studio__generate-summary').textContent.replace(/\\s+/g, ' ').trim()";

    $page->click('button[aria-label="Plan up and down votes"]');
    waitForScript($page, "!! document.getElementById('rg-admin-votes-up')");

    foreach ([1 => '1 vote saved · +1 / −0 on the post · 0 answers', 2 => '2 votes saved · +2 / −0 on the post · 0 answers'] as $count => $saved) {
        $page->click('button[aria-label="Increase up votes"]');
        waitForScript($page, "document.querySelector('.rg-admin-studio__votes-stat-value').textContent.trim()", "+{$count} / −0");
        waitForScript($page, $summary, $saved);
    }

    $votes = StudioPlanVote::query()->where('studio_plan_id', $this->plan->id)->orderBy('offset_seconds')->get();

    expect($votes)->toHaveCount(2)
        ->and($votes->pluck('type')->unique()->all())->toBe([StudioActionType::VotePost])
        ->and($votes->pluck('persona_user_id'))->not->toContain($this->plan->author_user_id)
        ->and($votes->pluck('offset_seconds')->all())->toBe([300, 86_700])
        ->and($this->plan->fresh()->lock_version)->toBe(3);

    // The first vote, moved to two hours after the post: saved at once, the other kept where it was.
    $page->script("[...document.querySelectorAll('.rg-admin-studio__votes-tabs .rg-admin-tab')].find((tab) => tab.textContent.trim() === 'Timing').click()");
    waitForScript($page, "!! document.querySelector('.rg-admin-studio__votes-table [data-vote=\"post:{$votes[0]->persona_user_id}\"] .rg-admin-studio__offset-input')");
    $page->script("(() => { const input = document.querySelector('.rg-admin-studio__votes-table [data-vote=\"post:{$votes[0]->persona_user_id}\"] .rg-admin-studio__offset-input'); input.value = '120'; input.dispatchEvent(new Event('change', { bubbles: true })); })()");
    waitForScript($page, "document.querySelector('.rg-admin-studio__votes-table [data-vote=\"post:{$votes[0]->persona_user_id}\"] .rg-admin-studio__offset-input')?.value ?? ''", '2');
    waitForScript($page, "[...document.querySelectorAll('.rg-admin-studio__votes-blocks .rg-admin-badge')].some((badge) => badge.textContent.trim() === 'Set by hand')");

    $moments = [$votes[0]->persona_user_id => 7200, $votes[1]->persona_user_id => 86_700];
    ksort($moments);

    expect(StudioPlanVote::query()->where('studio_plan_id', $this->plan->id)->orderBy('persona_user_id')->pluck('offset_seconds', 'persona_user_id')->all())->toBe($moments)
        ->and($this->plan->fresh()->lock_version)->toBe(4);
});

it('keeps a vote\'s moment unless the whole field is a number the plan saved, and moves its unit from the keyboard', function () {
    $page = visitPostVotes($this->plan);
    $page->click('button[aria-label="Plan up and down votes"]');
    waitForScript($page, "!! document.getElementById('rg-admin-votes-up')");
    $page->click('button[aria-label="Increase up votes"]');
    waitForScript($page, "document.querySelector('.rg-admin-studio__votes-stat-value').textContent.trim()", '+1 / −0');

    $vote = StudioPlanVote::query()->where('studio_plan_id', $this->plan->id)->sole();
    $row = ".rg-admin-studio__votes-table [data-vote=\"post:{$vote->persona_user_id}\"]";
    $field = "document.querySelector('{$row} .rg-admin-studio__offset-input')";
    $type = fn (string $text) => $page->script("(() => { const input = {$field}; input.value = '{$text}'; input.dispatchEvent(new Event('change', { bubbles: true })) })()");

    $page->script("[...document.querySelectorAll('.rg-admin-studio__votes-tabs .rg-admin-tab')].find((tab) => tab.textContent.trim() === 'Timing').click()");
    waitForScript($page, "!! {$field}");
    $shown = $page->script("{$field}.value");

    // Not a number as a whole: put back.
    $type('2h');
    waitForScript($page, "{$field}.value", $shown);

    // A save that fails: put back too.
    gateLivewireRequests($page);
    $page->script('window.livewireGate.fail = true');
    $type('120');
    waitForScript($page, "{$field}.value", $shown);
    $page->script('window.livewireGate.fail = false');

    expect(StudioPlanVote::query()->find($vote->id)->offset_seconds)->toBe($vote->offset_seconds);

    // One tab stop, the arrows move the unit.
    $checked = "{$row} .rg-admin-studio__units [role=radio][aria-checked=true]";
    $before = $page->script("document.querySelector('{$checked}').textContent.trim()");

    expect($page->script("[...document.querySelectorAll('{$row} .rg-admin-studio__units [role=radio]')].filter((radio) => radio.tabIndex === 0).length"))->toBe(1);

    $page->keys($checked, 'ArrowRight');
    waitForScript($page, "document.querySelector('{$checked}').textContent.trim() !== '{$before}' && document.activeElement === document.querySelector('{$checked}')");
});

it('takes an option\'s answers typed straight in, saving them, the total following', function () {
    $group = RatingGroup::factory()->create(['label' => 'Is it fake or real?', 'is_active' => true]);
    $natural = RatingOption::factory()->for($group, 'group')->create(['label' => 'Natural', 'sort_order' => 1, 'is_active' => true]);
    $silicone = RatingOption::factory()->for($group, 'group')->create(['label' => 'Silicone', 'sort_order' => 2, 'is_active' => true]);
    $page = visitPostVotes($this->plan);
    $badge = "[...document.querySelectorAll('.rg-admin-studio__votes-block-head--switch')].find((head) => head.textContent.includes('Is it fake or real?')).querySelector('.rg-admin-badge').textContent.trim()";

    waitForScript($page, "!! document.querySelector('input[aria-label=\"Answers for Natural\"]')");
    $page->click('input[aria-label="Answers for Natural"]');
    $page->keys('input[aria-label="Answers for Natural"]', ['2', 'Enter']);
    waitForScript($page, $badge, '2 answers');
    $page->click('input[aria-label="Answers for Silicone"]');
    $page->keys('input[aria-label="Answers for Silicone"]', ['1', 'Enter']);
    waitForScript($page, $badge, '3 answers');

    expect(StudioPlanVote::query()->where('studio_plan_id', $this->plan->id)->where('type', StudioActionType::VoteRating)->pluck('rating_option_id')->countBy()->all())
        ->toBe([$natural->id => 2, $silicone->id => 1]);
});

it('shows the count each button leaves after a count was typed, and steps the total from the one it has now', function () {
    $group = RatingGroup::factory()->create(['label' => 'Is it fake or real?', 'is_active' => true]);
    foreach (['Natural', 'Silicone'] as $place => $label) {
        RatingOption::factory()->for($group, 'group')->create(['label' => $label, 'sort_order' => $place, 'is_active' => true]);
    }
    User::factory()->persona()->count(3)->create();
    $page = visitPostVotes($this->plan);
    $counts = "[...document.querySelectorAll('input[aria-label^=\"Answers for\"], #rg-admin-votes-answers-{$group->id}')].map((field) => field.value).join(' ')";
    waitForScript($page, $counts, '0 0 0');

    // The total stepped, then an option's answers typed: the total follows.
    $page->click('button[aria-label="Increase answers"]');
    waitForScript($page, $counts, '1 1 0');
    $page->click('input[aria-label="Answers for Silicone"]');
    $page->keys('input[aria-label="Answers for Silicone"]', ['3', 'Enter']);
    waitForScript($page, $counts, '4 1 3');

    // One answer moved off the option typed in, and back to it.
    $page->click('button[aria-label="Move an answer away from Silicone"]');
    waitForScript($page, $counts, '4 2 2');
    $page->click('button[aria-label="Move an answer to Silicone"]');
    waitForScript($page, $counts, '4 1 3');

    // A step is from the total there is now, and no answer is lost to it.
    $page->click('button[aria-label="Increase answers"]');
    waitForScript($page, "(() => { const [total, natural, silicone] = {$counts}.split(' ').map(Number); return total === 5 && natural + silicone === 5 && natural >= 1 && silicone >= 3 })()");
    waitForScript($page, "document.querySelector('.rg-admin-studio__votes-step .rg-admin-studio__generate-summary').textContent.includes('5 answers')");

    expect(StudioPlanVote::query()->where('studio_plan_id', $this->plan->id)->where('type', StudioActionType::VoteRating)->count())->toBe(5);
});

it('goes back to the total the server has, not to the one typed over it, when the field is emptied', function () {
    $group = RatingGroup::factory()->create(['label' => 'Is it fake or real?', 'is_active' => true]);
    RatingOption::factory()->for($group, 'group')->create(['label' => 'Natural', 'is_active' => true]);
    $page = visitPostVotes($this->plan);
    $total = "#rg-admin-votes-answers-{$group->id}";
    $held = "document.querySelector('{$total}').value";
    $most = (string) StudioVoteValidationRules::MOST_VOTES;
    waitForScript($page, $held, '0');

    // More than a question may have: the server takes the most.
    $page->click($total);
    $page->keys($total, [...str_split($most.'0'), 'Enter']);
    waitForScript($page, $held, $most);

    $page->script("document.querySelector('{$total}').select()");
    $page->keys($total, ['Backspace']);
    expect($page->script($held))->toBe('');
    $page->keys($total, ['Enter']);
    expect($page->script($held))->toBe($most);
});

it('sends nothing for a number field emptied to type another, gives the number back when the field is left, and saves the number typed', function () {
    $page = visitPostVotes($this->plan);
    $summary = "document.querySelector('.rg-admin-studio__votes-step .rg-admin-studio__generate-summary').textContent.replace(/\\s+/g, ' ').trim()";

    $page->click('button[aria-label="Plan up and down votes"]');
    waitForScript($page, "!! document.getElementById('rg-admin-votes-up')");
    $page->click('button[aria-label="Increase up votes"]');
    waitForScript($page, $summary, '1 vote saved · +1 / −0 on the post · 0 answers');
    $version = $this->plan->fresh()->lock_version;

    // Focused, the number is selected: Backspace empties the field, and nothing is sent for it.
    $page->click('#rg-admin-votes-up');
    $page->keys('#rg-admin-votes-up', ['Backspace']);
    $page->script('new Promise((resolve) => setTimeout(() => resolve(true), 700))');

    expect($page->script("document.getElementById('rg-admin-votes-up').value"))->toBe('')
        ->and($page->script("!! document.getElementById('livewire-error')"))->toBeFalse()
        ->and($this->plan->fresh()->lock_version)->toBe($version);

    // Left empty, the field gets its number back.
    $page->script("document.getElementById('rg-admin-votes-up').blur()");
    waitForScript($page, "document.getElementById('rg-admin-votes-up').value", '1');

    // A number typed is saved: three up votes, drawn from as many voters.
    $page->click('#rg-admin-votes-up');
    $page->keys('#rg-admin-votes-up', ['3']);
    waitForScript($page, $summary, '3 votes saved · +3 / −0 on the post · 0 answers');

    expect($page->script("!! document.getElementById('livewire-error')"))->toBeFalse()
        ->and(StudioPlanVote::query()->where('studio_plan_id', $this->plan->id)->where('type', StudioActionType::VotePost)->count())->toBe(3);
});

it('asks before the page is left with a change of the votes that could not be saved', function () {
    $page = visitPostVotes($this->plan);
    $page->click('button[aria-label="Plan up and down votes"]');
    waitForScript($page, "!! document.getElementById('rg-admin-votes-up')");

    expect(pageAsksBeforeLeaving($page))->toBeFalse();

    // More up votes than there are Personas: not saved, and kept to fix.
    $page->script("(() => { const input = document.getElementById('rg-admin-votes-up'); input.value = '40'; input.dispatchEvent(new Event('input', { bubbles: true })); input.dispatchEvent(new Event('change', { bubbles: true })) })()");
    waitForScript($page, 'Alpine.store("rgPostVotes")?.unsaved === true || !! Livewire.all().find((component) => component.name === "admin.studio-plan-post-votes-editor")?.$wire.unsaved');

    expect(pageAsksBeforeLeaving($page))->toBeTrue();
});
