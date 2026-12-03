<?php

use App\Actions\Games\SaveContentSetAction;
use App\Data\Games\ContentSetDraft;
use App\Enums\MediaVariantName;
use App\Enums\PostStatus;
use App\Filament\Resources\Games\GameResource;
use App\Filament\Resources\Games\Pages\EditGameContent;
use App\Livewire\Games\PreviewGame;
use App\Models\GameContentSet;
use App\Models\GameRound;
use App\Models\GameRoundOption;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Support\Games\ContentSetDraftRules;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('public');
    ProjectSettings::factory()->create();
    $this->draft = publishableGameDraft(2);
    $this->actingAs($this->draft['admin']);
});

it('draws the set\'s rounds, the round on screen and the crowd pick', function () {
    $this->get(GameResource::getUrl('content', ['record' => $this->draft['game']]))
        ->assertOk()
        ->assertSee('Round 1')
        ->assertSee('Crowd pick')
        ->assertSee('90.0% upvotes')
        ->assertSee('Players score when they pick option A.')
        ->assertSee('2 of 2 rounds ready to publish')
        ->assertSee('Save content');
});

it('plays the round on screen in its live preview as it stands, unsaved edits included', function () {
    $page = Livewire::test(EditGameContent::class, ['record' => $this->draft['game']->id])
        ->assertSee('Live preview')
        ->set('rounds.0.question', 'Which one, before saving?');

    parse_str((string) parse_url((string) $page->viewData('liveUrl'), PHP_URL_QUERY), $query);

    expect($query)->toMatchArray(['set' => (string) $this->draft['set']->id, 'start' => 'round:0', 'framed' => '1']);

    // Inside the phone frame the page leaves out its own preview banner.
    Livewire::withQueryParams($query)->test(PreviewGame::class, ['game' => $this->draft['game']->id])
        ->assertSee('Pair 1 of 2')
        ->assertSee('Which one, before saving?')
        ->assertDontSee('nothing is recorded');

    expect(GameRound::query()->where('question', 'Which one, before saving?')->exists())->toBeFalse();
});

it('frames every pair of the live preview in the shape Photos asks for', function () {
    $page = Livewire::test(EditGameContent::class, ['record' => $this->draft['game']->id])
        ->assertSee('As uploaded');

    parse_str((string) parse_url((string) $page->viewData('liveUrl'), PHP_URL_QUERY), $query);
    expect($query)->not->toHaveKey('shape');

    $page->set('previewShape', 'portrait');
    parse_str((string) parse_url((string) $page->viewData('liveUrl'), PHP_URL_QUERY), $query);
    expect($query['shape'])->toBe('portrait');
});

it('previews a round only the draft has, from where it stands', function () {
    $page = Livewire::test(EditGameContent::class, ['record' => $this->draft['game']->id])
        ->call('addRound')
        ->set('rounds.2.question', 'A round not saved yet?');

    parse_str((string) parse_url((string) $page->viewData('liveUrl'), PHP_URL_QUERY), $query);

    Livewire::withQueryParams($query)->test(PreviewGame::class, ['game' => $this->draft['game']->id])
        ->assertSee('Pair 3 of 3')
        ->assertSee('A round not saved yet?');
});

it('shows an unsaved draft to the administrator who handed it over only', function () {
    $saved = $this->draft['set']->rounds()->first()->question;
    $page = Livewire::test(EditGameContent::class, ['record' => $this->draft['game']->id])
        ->set('rounds.0.question', 'Only mine to see?');

    parse_str((string) parse_url((string) $page->viewData('liveUrl'), PHP_URL_QUERY), $query);

    $this->actingAs(User::factory()->admin()->create());

    Livewire::withQueryParams($query)->test(PreviewGame::class, ['game' => $this->draft['game']->id])
        ->assertDontSee('Only mine to see?')
        ->assertSee($saved);
});

it('names the option a replacement changes: the post short of votes, the one off the site, or either when the shares are closer than the set\'s gap', function () {
    $this->draft['set']->forceFill(['crowd_min_votes' => 100, 'crowd_min_gap' => 5])->save();
    $options = $this->draft['set']->rounds()->orderBy('position')->first()->options()->orderBy('position')->get();
    $page = fn () => Livewire::test(EditGameContent::class, ['record' => $this->draft['game']->id]);

    Post::query()->whereKey($options[1]->post_id)->update(['upvotes_count' => 30, 'downvotes_count' => 10]);
    $page()->assertSee('Option B’s post has 40 site votes; each post needs at least 100')
        ->assertSee('Choose another post for B')
        ->assertDontSee('Choose another post for A')
        ->assertSee('Use a correct answer');

    Post::query()->whereKey($options[1]->post_id)->update(['upvotes_count' => 895, 'downvotes_count' => 105]);
    $page()->assertSee('too close to call')
        ->assertSee('Choose another post for A')
        ->assertSee('Choose another post for B');

    Post::query()->whereKey($options[0]->post_id)->update(['status' => PostStatus::Hidden]);
    $page()->assertSee('Option A’s post is no longer on the site.')
        ->assertSee('Choose another post for A')
        ->assertDontSee('Choose another post for B')
        ->assertDontSee('Use a correct answer');
});

it('adds, duplicates, moves and removes rounds in the draft, and saves them', function () {
    $page = Livewire::test(EditGameContent::class, ['record' => $this->draft['game']->id])
        ->call('addRound')
        ->assertSet('selected', 2)
        ->set('rounds.2.question', 'A third one?')
        ->call('duplicateRound', 0)
        ->call('moveRound', 1, -1)
        ->call('removeRound', 3);

    expect(GameRound::query()->count())->toBe(2);

    $page->call('save')->assertDispatched('rg-admin-toast', message: 'Content saved', tone: 'success');

    expect(GameRound::query()->where('content_set_id', $this->draft['set']->id)->count())->toBe(3);
});

it('says what keeps a round from being published as it is edited', function () {
    Livewire::test(EditGameContent::class, ['record' => $this->draft['game']->id])
        ->call('addRound')
        ->assertSee('Question missing')
        ->assertSee('Option A: choose a post')
        ->set('rounds.2.question', 'Which?')
        ->assertDontSee('Question missing');
});

it('chooses a post for an option from the picker, never the other option\'s', function () {
    $other = $this->draft['set']->rounds()->first()->options()->where('position', 1)->first()->post_id;
    $candidate = gamePost(300, 30);

    $page = Livewire::test(EditGameContent::class, ['record' => $this->draft['game']->id])
        ->call('openPicker', 0, 0)
        ->assertSee('Choose a post for option a')
        ->assertSee('#'.$candidate->id)
        ->call('pickPost', $candidate->id);

    expect($page->get('rounds.0.options.0.post_id'))->toBe($candidate->id)
        ->and($page->get('pickerFor'))->toBeNull();

    $page->call('openPicker', 0, 1)->assertDontSee('picker-post-'.$candidate->id.'"', false);
    $page->call('pickPost', $other)->assertSet('rounds.0.options.1.post_id', $other);
});

it('shows a picture chosen for an option in the live preview before it is saved', function () {
    $key = 'r'.$this->draft['set']->rounds()->orderBy('position')->first()->id;
    $page = Livewire::test(EditGameContent::class, ['record' => $this->draft['game']->id])
        ->set("uploads.round:{$key}:1", UploadedFile::fake()->image('beach.jpg', 900, 1200));

    $upload = $page->get('uploads')["round:{$key}:1"];
    parse_str((string) parse_url((string) $page->viewData('liveUrl'), PHP_URL_QUERY), $query);

    Livewire::withQueryParams($query)->test(PreviewGame::class, ['game' => $this->draft['game']->id])
        ->assertSee('data-testid="game-option-1"', false)
        ->assertSee('preview-file/'.$upload->getFilename(), false);

    expect(GameRoundOption::query()->whereNotNull('asset_id')->exists())->toBeFalse();
});

it('drops a picture chosen but not stored when the draft is discarded, so a later save stores nothing of it', function () {
    $key = 'r'.$this->draft['set']->rounds()->orderBy('position')->first()->id;

    $page = Livewire::test(EditGameContent::class, ['record' => $this->draft['game']->id])
        ->set("uploads.round:{$key}:1", UploadedFile::fake()->image('beach.jpg'))
        ->call('discard')
        ->assertSet('uploads', [])
        ->assertSet('rounds.0.options.1.source', 'post');

    $page->call('save');

    expect(GameRoundOption::query()->whereNotNull('asset_id')->exists())->toBeFalse();
});

it('turns a round with an upload into one decided by its correct answer', function () {
    $key = 'r'.$this->draft['set']->rounds()->first()->id;

    Livewire::test(EditGameContent::class, ['record' => $this->draft['game']->id])
        ->set("uploads.round:{$key}:1", UploadedFile::fake()->image('b.jpg'))
        ->assertSet('rounds.0.options.1.source', 'upload')
        ->assertSee('Correct answer not set')
        ->call('markCorrect', 0, 1)
        ->assertSet('rounds.0.options.1.is_correct', true)
        ->assertDontSee('Correct answer not set');
});

it('suggests profiles for a set with none and fits them to the scored rounds', function () {
    $this->draft['set']->profiles()->delete();

    $page = Livewire::test(EditGameContent::class, ['record' => $this->draft['game']->id])
        ->call('showView', 'results')
        ->assertSee('No result profiles yet')
        ->call('addSuggestedProfiles');

    expect(collect($page->get('profiles'))->pluck('name')->all())->toBe(['Wild Card', 'Independent', 'Oracle']);

    $page->call('addRound')->call('showView', 'results')->call('fitRanges');

    expect(collect($page->get('profiles'))->map(fn ($p) => [$p['min'], $p['max']])->all())->toBe([[0, 1], [2, 2], [3, 3]]);
});

it('discards what is unsaved', function () {
    Livewire::test(EditGameContent::class, ['record' => $this->draft['game']->id])
        ->set('rounds.0.question', 'Changed')
        ->call('discard')
        ->assertSet('rounds.0.question', 'Which one would you rather see in your feed?');
});

it('keys a save\'s errors to the field they belong to', function () {
    Livewire::test(EditGameContent::class, ['record' => $this->draft['game']->id])
        ->set('rounds.0.question', str_repeat('a', 121))
        ->call('save')
        ->assertHasErrors(['rounds.0.question']);
});

it('makes a new empty set, or a copy of this one, and opens it', function () {
    $game = $this->draft['game'];
    $this->draft['set']->update(['name' => 'Standard']);

    Livewire::test(EditGameContent::class, ['record' => $game->id])
        ->call('createSet', false)
        ->assertRedirect(GameResource::getUrl('content', ['record' => $game, 'set' => GameContentSet::query()->where('name', 'New set')->sole()->id]));

    Livewire::test(EditGameContent::class, ['record' => $game->id, 'set' => $this->draft['set']->id])
        ->call('createSet', true);

    $copy = GameContentSet::query()->where('name', 'Standard copy')->sole();

    expect($copy->rounds()->count())->toBe(2);
});

it('names each set\'s rounds and versions in the set menu, and says what the set on screen may become', function () {
    $game = $this->draft['game'];
    $this->draft['set']->update(['name' => 'Standard']);

    $this->get(GameResource::getUrl('content', ['record' => $game]))
        ->assertOk()
        ->assertSeeInOrder(['Content set', 'Standard', '2 rounds · Not in any version'])
        ->assertSee('This is the only set. Add another before deleting or archiving it.')
        ->assertDontSee('Delete set')
        ->assertSee('Results belong to this set: profiles and score ranges for its rounds.')
        ->assertSee('Drag rows to reorder, or use Move up and Move down.');

    liveGame($this->draft);
    GameContentSet::factory()->create(['game_id' => $game->id, 'name' => 'Quick 3']);

    $this->get(GameResource::getUrl('content', ['record' => $game, 'set' => $this->draft['set']->id]))
        ->assertSee('2 rounds · Used in V1')
        ->assertSee('0 rounds · Not in any version')
        ->assertSee('Used in V1, so it can’t be deleted.', false)
        ->assertSee('Archive set')
        ->assertDontSee('Delete set');
});

it('restores an archived set from the set menu and opens it', function () {
    $game = $this->draft['game'];
    $archived = GameContentSet::factory()->create(['game_id' => $game->id, 'name' => 'Old set', 'archived_at' => now()]);

    $this->get(GameResource::getUrl('content', ['record' => $game, 'set' => $this->draft['set']->id]))
        ->assertSee('Show archived · 1');

    Livewire::test(EditGameContent::class, ['record' => $game->id, 'set' => $this->draft['set']->id])
        ->call('restoreSet', $archived->id)
        ->assertRedirect(GameResource::getUrl('content', ['record' => $game, 'set' => $archived->id]));

    expect($archived->fresh()->archived_at)->toBeNull();
});

it('moves a dragged round into the place of the round it is dropped on, keeping the round on screen', function () {
    $page = Livewire::test(EditGameContent::class, ['record' => $this->draft['game']->id])
        ->call('addRound')
        ->set('rounds.2.internal_name', 'Third')
        ->call('selectRound', 1);

    $page->call('dropRound', 2, 0);

    expect(array_column($page->get('rounds'), 'internal_name'))->toBe(['Third', 'Round 1', 'Round 2'])
        ->and($page->get('selected'))->toBe(2);

    $page->call('moveRound', 0, 1);

    expect(array_column($page->get('rounds'), 'internal_name'))->toBe(['Round 1', 'Third', 'Round 2']);
});

it('keeps the round on screen when a round above it is removed', function () {
    $page = Livewire::test(EditGameContent::class, ['record' => $this->draft['game']->id])
        ->call('addRound')
        ->call('addRound')
        ->call('selectRound', 2);
    $shown = $page->get('rounds.2.key');

    $page->call('removeRound', 0);

    expect($page->get('selected'))->toBe(1)
        ->and($page->get('rounds.1.key'))->toBe($shown);
});

it('holds the post picker to a page number, whatever the browser asks for', function () {
    Livewire::test(EditGameContent::class, ['record' => $this->draft['game']->id])
        ->call('openPicker', 0, 0)
        ->call('pickerGoToPage', '99999999999999999999')
        ->assertSet('pickerPage', 1)
        ->set('pickerPage', PHP_INT_MAX)
        ->assertSet('pickerPage', 1)
        ->call('pickerGoToPage', 2)
        ->assertSet('pickerPage', 2);
});

it('restores the archived set on screen keeping what is being edited, which then saves', function () {
    $this->draft['set']->forceFill(['archived_at' => now()])->save();

    $page = Livewire::test(EditGameContent::class, ['record' => $this->draft['game']->id, 'set' => $this->draft['set']->id])
        ->set('rounds.0.question', 'Edited while archived?')
        ->call('restoreSet')
        ->assertDispatched('rg-admin-toast', message: 'Content set restored', tone: 'success')
        ->assertSet('rounds.0.question', 'Edited while archived?');

    expect($this->draft['set']->fresh()->archived_at)->toBeNull();

    $page->call('save')->assertDispatched('rg-admin-toast', message: 'Content saved', tone: 'success');

    expect(GameRound::query()->where('question', 'Edited while archived?')->exists())->toBeTrue();
});

it('renames the set at the version on screen, and refuses a rename over another administrator\'s save', function () {
    $set = $this->draft['set'];
    $page = Livewire::test(EditGameContent::class, ['record' => $this->draft['game']->id])
        ->set('setName', 'Renamed')
        ->call('renameSet')
        ->assertDispatched('rg-admin-toast', message: 'Content set renamed', tone: 'success')
        ->set('rounds.0.question', 'Mine?');

    $data = ContentSetDraft::of(GameContentSet::query()->with(['rounds.options', 'profiles'])->find($set->id));
    $rounds = $data->rounds;
    $rounds[0]['question'] = 'Theirs?';
    app(SaveContentSetAction::class)->handle(User::factory()->admin()->create(), $set->fresh(), new ContentSetDraft($data->scoring, $rounds, $data->profiles), $set->fresh()->lock_version);

    $page->set('setName', 'Renamed again')
        ->call('renameSet')
        ->assertSet('stale', true)
        ->call('save')
        ->assertDispatched('rg-admin-toast', tone: 'error');

    expect($set->fresh()->name)->toBe('Renamed')
        ->and(GameRound::query()->where('question', 'Theirs?')->exists())->toBeTrue()
        ->and(GameRound::query()->where('question', 'Mine?')->exists())->toBeFalse();
});

it('opens a profile a save refused in its drawer, saying at each field what is wrong', function () {
    $page = Livewire::test(EditGameContent::class, ['record' => $this->draft['game']->id])
        ->call('showView', 'results')
        ->set('profiles.1.min', '')
        ->set('profiles.1.description', str_repeat('a', ContentSetDraftRules::PROFILE_DESCRIPTION_MAX + 1))
        ->set('profiles.1.share_text', str_repeat('b', ContentSetDraftRules::SHARE_TEXT_MAX + 1))
        ->call('save')
        ->assertHasErrors(['profiles.1.min', 'profiles.1.description', 'profiles.1.share_text'])
        ->assertSee('Edit profile');

    expect($page->get('editingProfile'))->toBe($page->get('profiles.1.key'));

    foreach (['min', 'description', 'share_text'] as $field) {
        $page->assertSee($page->errors()->first('profiles.1.'.$field));
    }
});

it('says under the share image upload why a file is refused', function () {
    $page = Livewire::test(EditGameContent::class, ['record' => $this->draft['game']->id])->call('showView', 'results');
    $key = $page->get('profiles.0.key');

    $page->call('editProfile', $key)
        ->set('uploads.profile:'.$key, UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf'))
        ->assertHasErrors(['uploads.profile:'.$key])
        ->assertSee($page->errors()->first('uploads.profile:'.$key));
});

it('drops the share image chosen for a profile with the profile, so a later save stores nothing of it', function () {
    $assets = MediaAsset::query()->count();
    $page = Livewire::test(EditGameContent::class, ['record' => $this->draft['game']->id])
        ->call('showView', 'results')
        ->call('addProfile');
    $key = $page->get('editingProfile');

    $page->set('uploads.profile:'.$key, UploadedFile::fake()->image('share.png', 1200, 630))
        ->call('removeProfile', $key);

    expect($page->get('uploads'))->not->toHaveKey('profile:'.$key);

    $page->call('save')->assertDispatched('rg-admin-toast', message: 'Content saved', tone: 'success');

    expect(MediaAsset::query()->count())->toBe($assets);
});

it('asks before the page is left with unsaved changes, unless it goes away on purpose', function () {
    Livewire::test(EditGameContent::class, ['record' => $this->draft['game']->id])
        ->assertSeeHtml('x-on:beforeunload.window="if (! $store.adminEditor.leaving && rgAdminEditorListChanges(');
});

it('takes back the page\'s leaving when an archive is refused, so what is unsaved asks again', function () {
    $page = Livewire::test(EditGameContent::class, ['record' => $this->draft['game']->id])
        ->call('askSet', 'archive')
        ->call('confirmSet')
        ->assertDispatched('rg-admin-toast', message: 'A game keeps at least one content set. Add another before archiving this one.', tone: 'error')
        ->assertNoRedirect();

    expect(array_column($page->effects['xjs'] ?? [], 'expression'))->toContain('$store.adminEditor.leaving = false')
        ->and($this->draft['set']->fresh()->isArchived())->toBeFalse();
});

it('saves the crowd settings the product asks for when the browser sends none', function () {
    config(['games.crowd.min_votes' => 37, 'games.crowd.min_gap' => 3]);

    Livewire::test(EditGameContent::class, ['record' => $this->draft['game']->id])
        ->set('scoring', ['points_per_round' => 1])
        ->call('save')
        ->assertDispatched('rg-admin-toast', message: 'Content saved', tone: 'success');

    expect($this->draft['set']->fresh()->only(['crowd_min_votes', 'crowd_min_gap']))->toBe(['crowd_min_votes' => 37, 'crowd_min_gap' => 3]);
});

it('says an uploaded option has no photo yet, or one that can\'t be shown', function () {
    Livewire::test(EditGameContent::class, ['record' => $this->draft['game']->id])
        ->call('setSource', 0, 0, 'upload')
        ->call('setSource', 0, 1, 'upload')
        ->set('rounds.0.options.1.asset_id', MediaAsset::factory()->failed()->create()->id)
        ->assertSee('Option A photo missing')
        ->assertSee('Option B image unavailable');
});

it('refuses a video post for an option even when its id is sent past the picker', function () {
    Storage::fake('public');
    $video = videoPostWithPosterVariants([], MediaVariantName::PostFeed640, MediaVariantName::PostFeed1280);
    $before = $this->draft['set']->rounds()->first()->options()->where('position', 0)->first()->post_id;

    Livewire::test(EditGameContent::class, ['record' => $this->draft['game']->id])
        ->call('openPicker', 0, 0)
        ->call('pickPost', $video->id)
        ->assertSet('rounds.0.options.0.post_id', $before);
});

it('adds Personas with strengths spread over the rounds, switches a choice, fills one from a strength and saves them with the set', function () {
    $personas = User::factory()->persona()->count(3)->create();

    $page = Livewire::test(EditGameContent::class, ['record' => $this->draft['game']->id])
        ->set('pane', 'personas')
        ->assertSee('No Personas answer this set')
        ->call('openPersonas')
        ->assertSee('Add Personas')
        ->set('personaChoice', $personas->pluck('id')->map(fn (int $id): string => (string) $id)->all())
        ->call('addChosenPersonas')
        ->assertSet('choosingPersonas', false)
        ->assertSee('@'.$personas[0]->username);

    $rows = $page->viewData('personaTable')['rows'];
    $keys = array_column($page->get('rounds'), 'key');

    expect($rows)->toHaveCount(3)
        ->and(collect($rows)->pluck('matches')->sort()->values()->all())->toBe([0, 1, 2]);

    $first = $personas[0]->id;
    $page->call('setStrength', $first, 2);

    expect(collect($page->viewData('personaTable')['rows'])->firstWhere('id', $first)['matches'])->toBe(2);

    // The crowd picked option A in every round, so B misses.
    $page->call('togglePick', $first, $keys[0]);

    expect(collect($page->viewData('personaTable')['rows'])->firstWhere('id', $first)['matches'])->toBe(1);

    $page->dispatch('save-game-content')->assertHasNoErrors();

    $saved = ContentSetDraft::of($this->draft['set']->fresh());

    expect($saved->personas)->toHaveCount(3)
        ->and(collect($saved->personas)->firstWhere('user_id', $first)['picks'])->toBe(['r'.$this->draft['set']->rounds()->first()->id => 1, 'r'.$this->draft['set']->rounds()->get()[1]->id => 0]);
});

it('gives every Persona a choice in a round added or copied, and forgets its choice in a round removed', function () {
    $persona = User::factory()->persona()->create();

    $page = Livewire::test(EditGameContent::class, ['record' => $this->draft['game']->id])
        ->set('pane', 'personas')
        ->call('openPersonas')
        ->set('personaChoice', [(string) $persona->id])
        ->call('addChosenPersonas')
        ->call('setStrength', $persona->id, 0)
        ->call('addRound')
        ->call('duplicateRound', 0);

    $keys = array_column($page->get('rounds'), 'key');
    $picks = $page->get('personas')[0]['picks'];

    expect(array_keys($picks))->toEqualCanonicalizing($keys)
        ->and($picks[$keys[1]])->toBe($picks[$keys[0]]);

    $page->call('removeRound', 0);

    expect(array_keys($page->get('personas')[0]['picks']))->toEqualCanonicalizing(array_column($page->get('rounds'), 'key'));
});

it('adds only active Personas, at random as many as asked for, and removes one', function () {
    User::factory()->persona()->count(4)->create();
    $member = User::factory()->create();

    $page = Livewire::test(EditGameContent::class, ['record' => $this->draft['game']->id])
        ->set('pane', 'personas')
        ->call('openPersonas')
        ->set('personaChoice', [(string) $member->id])
        ->call('addChosenPersonas')
        ->assertSet('personas', [])
        ->set('randomPersonas', 3)
        ->call('addRandomPersonas');

    expect($page->get('personas'))->toHaveCount(3);

    $page->call('removePersona', $page->get('personas')[0]['user_id']);

    expect($page->get('personas'))->toHaveCount(2);
});

it('spreads new Personas over the rounds that have an answer, and adds none to a set without rounds', function () {
    $personas = User::factory()->persona()->count(3)->create();
    $ids = $personas->pluck('id')->map(fn (int $id): string => (string) $id)->all();

    // A third round without posts yet has no answer: only the two decided rounds spread the strengths.
    $page = Livewire::test(EditGameContent::class, ['record' => $this->draft['game']->id])
        ->call('addRound')
        ->set('pane', 'personas')
        ->call('openPersonas')
        ->set('personaChoice', $ids)
        ->call('addChosenPersonas');

    expect(collect($page->viewData('personaTable')['rows'])->pluck('matches')->sort()->values()->all())->toBe([0, 1, 2])
        ->and($page->viewData('personaTable')['rows'][0]['cells'][0]['pick'])->toBeIn(['A', 'B']);

    $set = GameContentSet::factory()->create(['game_id' => $this->draft['game']->id]);

    Livewire::withQueryParams(['set' => $set->id])->test(EditGameContent::class, ['record' => $this->draft['game']->id])
        ->set('pane', 'personas')
        ->assertSee('Add a round first')
        ->set('personaChoice', $ids)
        ->call('addChosenPersonas')
        ->assertSet('personas', []);
});

it('opens the Personas pane at a Persona that can no longer answer, saying why the set can\'t be saved', function () {
    $persona = User::factory()->persona()->create();

    $page = Livewire::test(EditGameContent::class, ['record' => $this->draft['game']->id])
        ->set('pane', 'personas')
        ->call('openPersonas')
        ->set('personaChoice', [(string) $persona->id])
        ->call('addChosenPersonas');

    $persona->forceFill(['role' => 'user'])->save();

    $page->set('pane', 'rounds')
        ->dispatch('save-game-content')
        ->assertHasErrors('personas.0.user_id')
        ->assertSet('pane', 'personas')
        ->assertSee('Only a Content Studio Persona can answer a set.');
});

it('takes every Persona off the set with its last round, and refuses a choice of more Personas than fit', function () {
    $persona = User::factory()->persona()->create();

    $page = Livewire::test(EditGameContent::class, ['record' => $this->draft['game']->id])
        ->set('pane', 'personas')
        ->call('openPersonas')
        ->set('personaChoice', [(string) $persona->id])
        ->call('addChosenPersonas')
        ->call('removeRound', 1)
        ->call('removeRound', 0);

    expect($page->get('personas'))->toBe([]);

    $many = User::factory()->persona()->count(ContentSetDraftRules::MOST_PERSONAS + 1)->create();

    Livewire::test(EditGameContent::class, ['record' => $this->draft['game']->id])
        ->set('pane', 'personas')
        ->call('openPersonas')
        ->set('personaChoice', $many->pluck('id')->map(fn (int $id): string => (string) $id)->all())
        // Said in the drawer while the Add button is off, before anything is clicked.
        ->assertSeeHtml('data-testid="game-personas-over-room"')
        ->assertSee('Only 60 more Personas fit on this set. Untick 1.')
        ->call('addChosenPersonas')
        ->assertDispatched('rg-admin-toast', message: 'Only 60 more Personas fit on this set. Untick 1.', tone: 'error')
        ->assertSet('personas', []);
});
