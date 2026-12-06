<?php

use App\Actions\Games\ChangeGameFlowAction;
use App\Actions\Games\CreateContentSetAction;
use App\Actions\Games\SaveGameFlowAction;
use App\Data\Games\GameFlowDraft;
use App\Filament\Resources\Games\GameResource;
use App\Filament\Resources\Games\Pages\EditGameFlow;
use App\Livewire\Games\PreviewGame;
use App\Models\GameFlow;
use App\Models\GameFlowStep;
use App\Models\GameRound;
use App\Models\GameRoundPersonaPick;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Queries\Games\GameFlowFactsQuery;
use App\Support\Games\Drafts\ContentSetReport;
use App\Support\Games\Flow\GameFlowTemplate;
use App\Support\Games\Publishing\GamePublishReadiness;
use Livewire\Livewire;

beforeEach(function () {
    ProjectSettings::factory()->create();
    $this->draft = publishableGameDraft(1);
    $this->actingAs($this->draft['admin']);
});

it('draws the flow in its band, the library, its steps in order and the selected step\'s settings', function () {
    $this->get(GameResource::getUrl('flow', ['record' => $this->draft['game']]))
        ->assertOk()
        ->assertSeeInOrder(['Flow', $this->draft['flow']->name, 'Not in a version yet', 'Copy flow', 'Preview'])
        ->assertSeeInOrder(['Steps', 'Landing', 'Intro', 'Game'])
        ->assertSeeInOrder(['Landing', 'Game', 'Same in every flow', 'Full Result'])
        ->assertSee('Step 1 of 3')
        ->assertSee('Hero title')
        ->assertSee('Save flow');
});

it('says who sees a step whose audience can be chosen', function () {
    Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->call('insertStep', 'share')
        ->assertSee('Everyone sees this step.')
        ->set('steps.3.audience', 'anonymous')
        ->assertSee('Logged-in visitors skip this step.');
});

it('names the versions a flow was used in', function () {
    liveGame($this->draft);

    $this->get(GameResource::getUrl('flow', ['record' => $this->draft['game']]))
        ->assertSee('Used in V1');
});

it('plays the selected step in the step preview as the flow stands, unsaved edits included', function () {
    $page = Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->set('steps.0.texts.title', 'Before saving?')
        ->set('panel', 'preview')
        ->assertSee('Preview as');

    parse_str((string) parse_url((string) $page->viewData('stepPreviewUrl'), PHP_URL_QUERY), $query);

    expect($query)->toMatchArray(['start' => 'step:'.$this->draft['flow']->steps()->orderBy('position')->first()->key(), 'framed' => '1', 'visitor' => 'anonymous']);

    Livewire::withQueryParams($query)->test(PreviewGame::class, ['game' => $this->draft['game']->id])
        ->assertSee('Before saving?');

    expect(GameFlowStep::query()->where('title', 'Before saving?')->exists())->toBeFalse();
});

it('previews a step as an anonymous visitor or a logged-in player, light or dark', function () {
    Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->call('insertStep', 'email_capture')
        ->set('panel', 'preview')
        ->assertSeeInOrder(['Preview as', 'Anonymous', 'Logged in', 'Theme', 'Dark', 'Light'])
        ->assertDontSee('Email known')
        ->assertDontSee('skip this step')
        ->set('previewVisitor', 'authenticated')
        ->assertSee('Logged-in players skip this step');
});

it('moves the delay before the next pair by half a second, within its limits', function () {
    $page = Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->call('selectStep', 1);
    $start = (float) $page->get('steps.1.settings.advance_seconds');

    $page->call('nudgeDelay', 1)->assertSet('steps.1.settings.advance_seconds', $start + 0.5);

    foreach (range(1, 20) as $ignored) {
        $page->call('nudgeDelay', 1);
    }

    $page->assertSet('steps.1.settings.advance_seconds', 8.0);
});

it('offers between two steps only the steps that fit there, and adds one', function () {
    $page = Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->call('openInsert', 3)
        ->assertSee('Steps that fit here')
        ->call('insertStep', 'share', 3)
        ->assertSet('selected', 3);

    expect(collect($page->get('steps'))->pluck('type')->all())->toBe(['landing', 'game', 'full_result', 'share']);

    $page->call('insertStep', 'intro', 3)->assertDispatched('rg-admin-toast', message: 'That step doesn’t fit there.', tone: 'error');
});

it('adds a step from the library where it fits best, though a chooser is open elsewhere', function () {
    $page = Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->call('openInsert', 1)
        ->call('insertStep', 'share')
        ->assertNotDispatched('rg-admin-toast')
        ->assertSet('selected', 3)
        ->assertSet('insertAt', null);

    expect(collect($page->get('steps'))->pluck('type')->all())->toBe(['landing', 'game', 'full_result', 'share']);
});

it('puts a removed Full Result back into a flow with a Registration step, sending sign-up to that step', function () {
    $flow = app(ChangeGameFlowAction::class)->create($this->draft['admin'], $this->draft['game'], 'Email first', GameFlowTemplate::EmailBeforeResult);

    $page = Livewire::withQueryParams(['flow' => $flow->id])->test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->call('removeStep', 4)
        ->assertSee('Missing Full Result.')
        ->call('insertStep', 'full_result')
        ->assertNotDispatched('rg-admin-toast')
        ->assertSet('steps.4.type', 'full_result')
        ->assertSet('steps.4.settings.signup', 'step');

    expect($page->viewData('issues'))->toBe([]);
});

it('shows where an exit step leads on its card, after its button', function () {
    $page = Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->call('insertStep', 'feed')
        ->set('steps.3.texts.title', '')
        ->set('steps.3.settings.feed_sort', 'top');

    expect(collect($page->viewData('cards'))->firstWhere('label', 'Go to Feed')['summary'])->toBe('Go to the feed → top');
});

it('asks for sign-up before the result on Result Preview, its texts following the choice, and saves it', function () {
    $page = Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->call('insertStep', 'result_preview')
        ->assertSet('steps.2.type', 'result_preview')
        ->assertSee('Sign-up before the result')
        ->assertSeeInOrder(['Headline', 'Teaser message', 'Continue button'])
        ->assertDontSee('Not now link')
        ->assertDontSee('Sign-up prompt')
        ->set('steps.2.settings.ask_signup', true)
        ->assertSeeInOrder(['Not now link', 'Headline', 'Teaser message', 'Sign-up prompt', 'Not now link'])
        ->assertSee('Left empty, players read “Not now — show my result” in their language.')
        ->assertDontSee('Continue button')
        ->set('steps.2.settings.not_now', false)
        ->assertSee('No Not now: the result waits for an account.')
        ->assertDontSeeHtml('id="rg-admin-step-secondary_label"');

    expect(collect($page->viewData('cards'))->firstWhere('label', 'Result Preview')['summary'])->toBe('Sign-up before the result · no Not now');

    $page->call('save')->assertDispatched('rg-admin-toast', message: 'Flow saved', tone: 'success');

    expect(GameFlowStep::query()->where('flow_id', $this->draft['flow']->id)->where('type', 'result_preview')->sole()->settings)
        ->toMatchArray(['ask_signup' => true, 'not_now' => false]);
});

it('shows a Full Result saved before its lock had its own switches as the lock reads it, unchanged until edited', function (bool $score) {
    $step = GameFlowStep::query()->where('flow_id', $this->draft['flow']->id)->where('type', 'full_result')->sole();
    $settings = [...$step->settings, 'guest_result' => 'hidden', 'show_score' => $score];
    unset($settings['lock_shows_score'], $settings['lock_shows_profile']);
    $step->forceFill(['settings' => $settings])->save();

    Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->call('selectStep', 2)
        ->assertSet('steps.2.settings.lock_shows_score', $score)
        ->assertSet('steps.2.settings.lock_shows_profile', false)
        // Read as it is, nothing is changed: the switches match what was saved.
        ->assertSet('saved.2.settings.lock_shows_score', $score);
})->with([true, false]);

it('hides Full Result from guests with its offers below it, each with its own settings, in an order it moves, and saves them', function () {
    $page = Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->call('selectStep', 2)
        ->assertSet('steps.2.type', 'full_result')
        ->assertSee('Result for anonymous visitors')
        ->assertDontSee('data-testid="game-flow-hidden-result"', false)
        ->set('steps.2.settings.guest_result', 'hidden')
        // Updated, the page comes back as JSON, its curly quotes and dashes escaped: only plain words are looked for.
        ->assertSeeInOrder(['Headline', 'Sign-up prompt', 'rg-admin-step-locked_more', 'in this order', 'game-flow-offer-duel', 'game-flow-offer-post', 'game-flow-offer-feed', 'game-flow-offer-replay', 'show my result'])
        // No Duel follows this step: its challenge says how it could be offered.
        ->assertSee('No Duel follows this step: add one right after it to offer its challenge.')
        // The post's own settings open under it once it is offered.
        ->assertDontSee('Which post')
        ->set('steps.2.settings.offer_post', true)
        ->assertSee('Which post')
        ->call('moveOffer', 'post', -1)
        ->assertSet('steps.2.settings.offer_order', 'post,duel,feed,replay')
        ->call('moveOffer', 'post', -1)
        ->assertSet('steps.2.settings.offer_order', 'post,duel,feed,replay')
        // Way on to a post uses the same post: it is chosen once, under the offer, and Way on points there.
        ->set('steps.2.settings.onward', 'post')
        ->assertSeeInOrder(['game-flow-offer-post', 'Which post', 'game-flow-offer-duel', 'game-flow-way-on', 'game-flow-way-on-offered', 'set under Rate a post, above'])
        ->assertSeeHtmlInOrder(['data-testid="game-flow-way-on"', 'data-testid="game-flow-way-on-offered"'])
        ->set('steps.2.settings.offer_post', false)
        ->assertDontSee('game-flow-way-on-offered')
        ->assertSeeInOrder(['game-flow-way-on', 'Which post'])
        ->set('steps.2.settings.offer_post', true)
        ->set('steps.2.settings.onward', 'next');

    // Hidden: what the lock shows before sign-up; the card shows the result whole once it is theirs.
    expect(collect($page->viewData('cards'))->firstWhere('label', 'Full Result')['summary'])->toStartWith('Hidden from guests until sign-up, the score before it · ');

    $page->set('steps.2.settings.lock_shows_profile', true);
    expect(collect($page->viewData('cards'))->firstWhere('label', 'Full Result')['summary'])->toStartWith('Hidden from guests until sign-up, the score and the title before it · ');

    $page->set('steps.2.settings.lock_shows_score', false)->set('steps.2.settings.lock_shows_profile', false);
    expect(collect($page->viewData('cards'))->firstWhere('label', 'Full Result')['summary'])->toStartWith('Hidden from guests until sign-up · ');

    $page->set('steps.2.settings.lock_shows_score', true);

    $page->call('save')->assertDispatched('rg-admin-toast', message: 'Flow saved', tone: 'success');

    expect(GameFlowStep::query()->where('flow_id', $this->draft['flow']->id)->where('type', 'full_result')->sole()->settings)
        ->toMatchArray(['guest_result' => 'hidden', 'offer_post' => true, 'offer_order' => 'post,duel,feed,replay']);
});

it('lists the flow\'s problems as it stands, and keeps the game', function () {
    Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->call('removeStep', 2)
        ->assertSee('Missing Full Result.')
        ->call('removeStep', 1)
        ->assertSet('steps.1.type', 'game');
});

it('saves the flow from the top bar', function () {
    Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->set('steps.0.texts.title', 'Pick one')
        ->call('moveStep', 0, 1)
        ->call('save')
        ->assertDispatched('rg-admin-toast', message: 'Flow saved', tone: 'success');

    expect(GameFlowStep::query()->where('flow_id', $this->draft['flow']->id)->orderBy('position')->first()->type->value)->toBe('game')
        ->and(GameFlowStep::query()->where('type', 'landing')->sole()->title)->toBe('Pick one');
});

it('offers Save flow again at the foot of the selected step’s settings, waiting as the top bar’s waits for an unsaved change', function () {
    $html = (string) $this->get(GameResource::getUrl('flow', ['record' => $this->draft['game']]))->assertOk()->getContent();
    $disabledWhen = fn (string $button): string => preg_match('/x-bind:disabled="([^"]+)"/', $button, $match) === 1 ? $match[1] : '';

    // Each opening tag stands on a line of its own; the binding holds a “>”.
    expect(preg_match('/<button[^\n]*save-game-flow[^\n]*>/', $html, $top))->toBe(1)
        ->and(preg_match('/<button[^\n]*data-testid="game-flow-step-save"[^\n]*>/', $html, $foot))->toBe(1)
        // Drawn disabled, enabled by the same unsaved changes as the top bar's.
        ->and($foot[0])->toContain(' disabled ')
        ->and($disabledWhen($foot[0]))->not->toBe('')->toBe($disabledWhen($top[0]))
        ->and($foot[0])->toContain('wire:click="save"');

    // The Game step has no Remove step, and still its Save.
    Livewire::withQueryParams(['step' => 1])->test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->assertSeeHtml('data-testid="game-flow-step-save"')
        ->assertDontSee('Remove step');
});

it('saves the flow from the foot of the selected step’s settings as from the top bar', function () {
    $page = Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->assertSeeHtml('wire:click="save" data-testid="game-flow-step-save"')
        ->set('steps.0.texts.title', 'Saved from below')
        ->call('save')
        ->assertDispatched('rg-admin-toast', message: 'Flow saved', tone: 'success');

    expect(GameFlowStep::query()->where('type', 'landing')->sole()->title)->toBe('Saved from below')
        ->and($page->get('saved'))->toBe($page->get('steps'));
});

it('keeps the step on screen when a step above it is removed', function () {
    $page = Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->call('insertStep', 'share')
        ->call('selectStep', 2);
    $shown = $page->get('steps.2.key');

    $page->call('removeStep', 0);

    expect($page->get('selected'))->toBe(1)
        ->and($page->get('steps.1.key'))->toBe($shown);
});

it('restores the archived flow on screen keeping what is being edited, which then saves', function () {
    $this->draft['flow']->forceFill(['archived_at' => now()])->save();
    GameFlow::factory()->create(['game_id' => $this->draft['game']->id, 'position' => 1]);

    $page = Livewire::withQueryParams(['flow' => $this->draft['flow']->id])->test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->set('steps.0.texts.title', 'Edited while archived')
        ->call('restoreFlow')
        ->assertDispatched('rg-admin-toast', message: 'Flow restored', tone: 'success')
        ->assertSet('steps.0.texts.title', 'Edited while archived');

    expect($this->draft['flow']->fresh()->archived_at)->toBeNull();

    $page->call('save')->assertDispatched('rg-admin-toast', message: 'Flow saved', tone: 'success');

    expect(GameFlowStep::query()->where('title', 'Edited while archived')->exists())->toBeTrue();
});

it('renames the flow at the version on screen, and refuses a rename over another administrator\'s save', function () {
    $flow = $this->draft['flow'];
    $page = Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->set('flowName', 'Renamed')
        ->call('renameFlow')
        ->assertDispatched('rg-admin-toast', message: 'Flow renamed', tone: 'success')
        ->set('steps.0.texts.title', 'Mine');

    $theirs = GameFlowDraft::of($flow->fresh()->load('steps'))->steps;
    $theirs[0]['texts']['title'] = 'Theirs';
    app(SaveGameFlowAction::class)->handle(User::factory()->admin()->create(), $flow->fresh(), new GameFlowDraft($theirs), $flow->fresh()->lock_version);

    $page->set('flowName', 'Renamed again')
        ->call('renameFlow')
        ->assertSet('stale', true)
        ->call('save')
        ->assertDispatched('rg-admin-toast', tone: 'error');

    expect($flow->fresh()->name)->toBe('Renamed')
        ->and(GameFlowStep::query()->where('title', 'Theirs')->exists())->toBeTrue()
        ->and(GameFlowStep::query()->where('title', 'Mine')->exists())->toBeFalse();
});

it('shows the flow\'s name as stored after a rename, and its stored name again after a rename refused', function () {
    $flow = $this->draft['flow'];

    Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->set('flowName', '   ')
        ->call('renameFlow')
        ->assertDispatched('rg-admin-toast', message: 'Give the flow a name.', tone: 'error')
        ->assertSet('flowName', $flow->name)
        ->set('flowName', '  Renamed  ')
        ->call('renameFlow')
        ->assertDispatched('rg-admin-toast', message: 'Flow renamed', tone: 'success')
        ->assertSet('flowName', 'Renamed');

    expect($flow->fresh()->name)->toBe('Renamed');
});

it('asks before the page is left with unsaved changes, unless it goes away on purpose', function () {
    Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->assertSeeHtml('x-on:beforeunload.window="if (! $store.adminEditor.leaving && rgAdminEditorListChanges(');
});

it('takes back the page\'s leaving when an archive is refused, so what is unsaved asks again', function () {
    $page = Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->call('askFlow', 'archive')
        ->call('confirmFlow')
        ->assertDispatched('rg-admin-toast', message: 'A game keeps at least one flow. Add another before archiving this one.', tone: 'error')
        ->assertNoRedirect();

    expect(array_column($page->effects['xjs'] ?? [], 'expression'))->toContain('$store.adminEditor.leaving = false')
        ->and($this->draft['flow']->fresh()->isArchived())->toBeFalse();
});

it('marks the archived flow on screen as current in the flow menu', function () {
    GameFlow::factory()->create(['game_id' => $this->draft['game']->id, 'position' => 1]);
    $this->draft['flow']->forceFill(['archived_at' => now()])->save();

    $url = GameResource::getUrl('flow', ['record' => $this->draft['game'], 'flow' => $this->draft['flow']->id]);
    $html = $this->get($url)->assertOk()->getContent();

    expect($html)->toMatch('#<a href="'.preg_quote(e($url), '#').'" class="rg-admin-games__set-item rg-admin-games__set-item--current"\s+aria-current="true"\s*>#');
});

it('names the + after the last step for where it adds one', function () {
    Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->assertSeeHtml('aria-label="Between steps 2 and 3"')
        ->assertSeeHtml('aria-label="After step 3"')
        ->assertDontSeeHtml('aria-label="Between steps 3 and 4"');
});

it('chooses the post a step sends visitors to from the list of posts with their pictures', function () {
    $post = tap(gamePost(3, 1))->update(['title' => 'A cat in a box']);

    // Full Result, sending visitors on to a post.
    Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->set('selected', 2)
        ->set('steps.2.settings.onward', 'post')
        ->set('steps.2.settings.post_target', 'chosen')
        ->assertSee('Choose a post')
        ->call('openPicker')
        ->assertSee('Choose a post to send visitors to')
        ->assertViewHas('picker', fn (array $picker): bool => collect($picker['posts'])->contains('title', 'A cat in a box'))
        ->set('pickerSearch', 'box')
        ->assertSee('A cat in a box')
        ->call('pickPost', $post->id)
        ->assertSet('picking', false)
        ->assertSet('steps.2.settings.post_id', $post->id)
        ->assertSee('Choose another post')
        // The chosen post shows with its picture, small, beside its title.
        ->assertViewHas('linkedPost', fn (array $linked): bool => $linked['title'] === 'A cat in a box' && $linked['thumbnail'] !== null);
});

it('lets Full Result go on to a page, set as Go to Page sets one, and asks for what it lacks', function () {
    Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->set('selected', 2)
        ->set('steps.2.settings.onward', 'page')
        ->assertSee('Where it leads')
        ->assertSee('Choose a category')
        ->assertSee('Missing settings: Category.')
        ->set('steps.2.settings.destination', 'tag')
        ->assertSee('Missing settings: Tag.')
        ->set('steps.2.settings.tag', 'cats')
        ->assertSee('Go to a page: #cats tag');
});

it('builds a Duel\'s ladder from the sets Personas answered, weakest first, and saves it with the flow', function () {
    $sets = collect(['Duel A', 'Duel B'])->map(function (string $name) {
        $copy = app(CreateContentSetAction::class)->handle($this->draft['admin'], $this->draft['game'], $name, $this->draft['set']->id);

        return $copy->fresh();
    });
    $strong = User::factory()->persona()->create(['username' => 'strong']);
    $weak = User::factory()->persona()->create(['username' => 'weak']);

    foreach ($sets as $set) {
        foreach ($set->rounds as $round) {
            // The crowd picked A in every round: A matches, B misses.
            GameRoundPersonaPick::factory()->create(['round_id' => $round->id, 'persona_user_id' => $strong->id, 'option_position' => 0]);
            GameRoundPersonaPick::factory()->create(['round_id' => $round->id, 'persona_user_id' => $weak->id, 'option_position' => 1]);
        }
    }

    $page = Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->call('insertStep', 'duel')
        ->assertSet('steps.3.type', 'duel')
        ->assertSee('No rival yet')
        ->call('addRung')
        ->call('addRung');

    expect($page->get('steps.3.settings.rungs'))->toBe("{$weak->id}:{$sets[0]->id},{$strong->id}:{$sets[1]->id}")
        ->and($page->viewData('duel')['rungs'][1]['target'])->toBe('1 of 1')
        ->and($page->viewData('duel')['rungs'][1]['boss'])->toBeTrue();

    $page->call('setRungPersona', 0, $strong->id)
        ->call('moveRung', 1, -1)
        ->set('steps.3.settings.rematches', 0)
        ->call('toggleDuelChoice', 'save_screens', 'lose')
        ->call('toggleDuelChoice', 'share_buttons', 'email')
        ->set('steps.3.texts.challenge_title', 'Beat {rival}')
        ->call('save')
        ->assertHasNoErrors();

    $duel = GameFlow::query()->find($this->draft['flow']->id)->steps->last();

    expect($duel->settings['rungs'])->toBe("{$strong->id}:{$sets[1]->id},{$strong->id}:{$sets[0]->id}")
        ->and($duel->settings['rematches'])->toBe(0)
        ->and($duel->settings['save_screens'])->toBe('result,ladder,win')
        ->and($duel->settings['share_buttons'])->toBe('share,link,x,facebook,whatsapp,telegram')
        ->and($duel->text('challenge_title'))->toBe('Beat {rival}');

    // The same Persona twice is a problem the flow names.
    $page->assertSee('The same Persona stands twice on the ladder.');
});

it('says a ladder rival hasn\'t answered its set, and holds the version back until it has', function () {
    $set = app(CreateContentSetAction::class)->handle($this->draft['admin'], $this->draft['game'], 'Duel A', $this->draft['set']->id)->fresh();
    $persona = User::factory()->persona()->create(['username' => 'halfway']);
    GameRoundPersonaPick::factory()->create(['round_id' => $set->rounds->first()->id, 'persona_user_id' => $persona->id, 'option_position' => 0]);
    GameRound::factory()->create(['content_set_id' => $set->id, 'position' => 5]);

    $page = Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->call('insertStep', 'duel')
        ->set('steps.3.settings.rungs', "{$persona->id}:{$set->id}")
        ->assertSee('@halfway hasn’t chosen in every round of “Duel A”.')
        ->call('save');

    $flow = $this->draft['flow']->fresh();
    // As publishing checks it: with what the game's sets and Personas hold.
    $facts = app(GameFlowFactsQuery::class)->for($flow->steps->map(fn (GameFlowStep $step) => $step->draft())->values()->all(), (int) $this->draft['game']->id);
    $readiness = GamePublishReadiness::of($this->draft['game'], ContentSetReport::of($this->draft['set']->fresh()), $flow, [$this->draft['game']->id], $facts);

    expect($readiness->isReady())->toBeFalse()
        ->and(collect($readiness->lines)->pluck('text')->all())->toContain('The flow has 1 problem. Fix it in Flow.');
});

it('keeps a rematch set ticked in the list after it is archived, so it can be unticked, and never adds a rival on a rematch set', function () {
    $duelSet = app(CreateContentSetAction::class)->handle($this->draft['admin'], $this->draft['game'], 'Duel A', $this->draft['set']->id)->fresh();
    $rematch = app(CreateContentSetAction::class)->handle($this->draft['admin'], $this->draft['game'], 'Rematch', $this->draft['set']->id)->fresh();
    $persona = User::factory()->persona()->create();

    foreach ([$duelSet, $rematch] as $set) {
        GameRoundPersonaPick::factory()->create(['round_id' => $set->rounds->first()->id, 'persona_user_id' => $persona->id, 'option_position' => 0]);
    }

    $page = Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->call('insertStep', 'duel')
        ->call('toggleRematchSet', $duelSet->id)
        ->call('addRung');

    // Duel A comes first but is ticked for rematches, so the rival goes on the next free set.
    expect($page->get('steps.3.settings.rungs'))->toBe("{$persona->id}:{$rematch->id}");

    $duelSet->forceFill(['archived_at' => now()])->save();
    $page->call('$refresh');

    expect(collect($page->viewData('duel')['rematchSets'])->firstWhere('id', $duelSet->id))->toMatchArray(['name' => 'Duel A (archived)', 'on' => true]);

    $page->call('toggleRematchSet', $duelSet->id);

    expect($page->get('steps.3.settings.rematch_sets'))->toBe('');
});
