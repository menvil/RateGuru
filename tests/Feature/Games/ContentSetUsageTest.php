<?php

use App\Actions\Games\ApplyGameTrafficAction;
use App\Actions\Games\ChangeContentSetAction;
use App\Actions\Games\PublishGameVersionAction;
use App\Actions\Games\SaveContentSetAction;
use App\Data\Games\ContentSetDraft;
use App\Enums\GameAudience;
use App\Enums\GameSetRole;
use App\Exceptions\Games\CannotManageGameException;
use App\Filament\Resources\Games\Pages\EditGameContent;
use App\Models\GameContentSet;
use App\Models\GameRoundPersonaPick;
use App\Models\GameVersionContentSet;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Queries\Games\GameDraftQuery;
use App\Queries\Games\GameUnpublishedChangesQuery;
use App\Support\Games\Drafts\ContentSetReport;
use App\Support\Games\Publishing\GamePublishReadiness;
use Livewire\Livewire;

beforeEach(function () {
    ProjectSettings::factory()->create();
    $this->draft = publishableGameDraft(2);
    $this->mike = User::factory()->persona()->create(['username' => 'mike']);
    $this->jessica = User::factory()->persona()->create(['username' => 'jessica']);
});

it('records the main set a version froze', function () {
    $version = app(PublishGameVersionAction::class)->handle($this->draft['admin'], $this->draft['game'], $this->draft['set']->id, $this->draft['flow']->id);

    expect(GameVersionContentSet::query()->where('version_id', $version->id)->get(['content_set_id', 'role', 'rung'])->map(fn ($use): array => [$use->content_set_id, $use->role, $use->rung])->all())
        ->toBe([[$this->draft['set']->id, GameSetRole::Main, null]]);
});

it('keeps a set a version froze in its Duel from being deleted', function () {
    $first = duelSetAnsweredBy($this->draft, 'Duel A', $this->mike, 1);
    $boss = duelSetAnsweredBy($this->draft, 'Duel B', $this->jessica, 2);
    addDuelStep($this->draft, "{$this->mike->id}:{$first->id},{$this->jessica->id}:{$boss->id}");
    frozenDuelVersion($this->draft);

    expect(fn () => app(ChangeContentSetAction::class)->delete($this->draft['admin'], $boss))
        ->toThrow(CannotManageGameException::class, 'A published version was made from this set. Archive it instead.')
        ->and(GameContentSet::query()->find($boss->id))->not->toBeNull();
});

it('says where a set plays and where it could, on its Usage tab', function () {
    $first = duelSetAnsweredBy($this->draft, 'Duel A', $this->mike, 1);
    $boss = duelSetAnsweredBy($this->draft, 'Duel B', $this->jessica, 2);
    addDuelStep($this->draft, "{$this->mike->id}:{$first->id},{$this->jessica->id}:{$boss->id}");
    frozenDuelVersion($this->draft);
    $this->actingAs($this->draft['admin']);

    Livewire::withQueryParams(['set' => $boss->id])->test(EditGameContent::class, ['record' => $this->draft['game']->id])
        ->set('pane', 'usage')
        ->assertSee('V1 · Boss · @jessica')
        ->assertSee('No traffic')
        ->assertSee('1 Persona answered every round: each can be a rival here.');

    Livewire::withQueryParams(['set' => $boss->id])->test(EditGameContent::class, ['record' => $this->draft['game']->id])
        ->assertSee('Used in V1');
});

it('names a Duel set\'s edits since the version in traffic that froze it', function () {
    $first = duelSetAnsweredBy($this->draft, 'Duel A', $this->mike, 1);
    $boss = duelSetAnsweredBy($this->draft, 'Duel B', $this->jessica, 2);
    addDuelStep($this->draft, "{$this->mike->id}:{$first->id},{$this->jessica->id}:{$boss->id}");
    $version = frozenDuelVersion($this->draft);
    app(ApplyGameTrafficAction::class)->handle($this->draft['admin'], $this->draft['game'], GameAudience::Anonymous, [$version->id => 100]);
    $this->travel(1)->minutes();
    $data = ContentSetDraft::of($boss->fresh());
    $rounds = $data->rounds;
    $rounds[0]['question'] = 'Which one now?';

    app(SaveContentSetAction::class)->handle($this->draft['admin'], $boss->fresh(), new ContentSetDraft($data->scoring, $rounds, $data->profiles), $boss->fresh()->lock_version);

    $changes = app(GameUnpublishedChangesQuery::class)->forSet($this->draft['game']->fresh(), $boss->id);

    // Published again, the Duel set is frozen with the version's own main set and flow.
    expect($changes)->not->toBeNull()
        ->and($changes->groups)->toBe([['title' => 'Duel set “Duel B”', 'changes' => ['Round 1 · Question']]])
        ->and($changes->setId)->toBe($this->draft['set']->id)
        ->and($changes->flowId)->toBe($this->draft['flow']->id);
});

it('names a Duel set\'s Personas\' answers as changed once a rival on it is no longer a Persona, the set itself unsaved', function () {
    $first = duelSetAnsweredBy($this->draft, 'Duel A', $this->mike, 1);
    $boss = duelSetAnsweredBy($this->draft, 'Duel B', $this->jessica, 2);
    addDuelStep($this->draft, "{$this->mike->id}:{$first->id},{$this->jessica->id}:{$boss->id}");
    // Nothing of the set saved in the second the version is published, nor after it.
    $this->travel(1)->minutes();
    $version = frozenDuelVersion($this->draft);
    app(ApplyGameTrafficAction::class)->handle($this->draft['admin'], $this->draft['game'], GameAudience::Anonymous, [$version->id => 100]);
    $this->travel(1)->minutes();

    $this->jessica->forceFill(['role' => 'user'])->save();

    expect(app(GameUnpublishedChangesQuery::class)->forSet($this->draft['game']->fresh(), $boss->id)?->groups)
        ->toBe([['title' => 'Duel set “Duel B”', 'changes' => ['Personas’ answers']]]);
});

it('refuses the main set as a rival\'s set', function () {
    $persona = User::factory()->persona()->create();

    foreach ($this->draft['set']->rounds as $round) {
        GameRoundPersonaPick::factory()->create(['round_id' => $round->id, 'persona_user_id' => $persona->id, 'option_position' => 0]);
    }

    addDuelStep($this->draft, "{$persona->id}:{$this->draft['set']->id}");
    $flow = app(GameDraftQuery::class)->flow($this->draft['game']->id, $this->draft['flow']->id);
    $duelSets = array_map(fn (GameContentSet $set): ContentSetReport => ContentSetReport::of($set), app(GameDraftQuery::class)->duelSets($this->draft['game']->id, $flow));

    $readiness = GamePublishReadiness::of($this->draft['game'], ContentSetReport::of($this->draft['set']), $flow, [$this->draft['game']->id], duelSets: $duelSets);

    expect(collect($readiness->lines)->pluck('text')->all())->toContain('“'.$this->draft['set']->name.'” is both the main game and a Duel\'s set. A player would meet the same pairs twice: choose another set for one of them.');
});

it('counts on Usage only Personas still Personas, and holds back an archived set or one that scores nothing', function () {
    $set = duelSetAnsweredBy($this->draft, 'Duel A', $this->mike, 1);
    $this->mike->forceFill(['role' => 'user'])->save();
    $this->actingAs($this->draft['admin']);

    Livewire::withQueryParams(['set' => $set->id])->test(EditGameContent::class, ['record' => $this->draft['game']->id])
        ->set('pane', 'usage')
        ->assertSee('No Persona answered every round yet.');

    $set->forceFill(['archived_at' => now()])->save();

    Livewire::withQueryParams(['set' => $set->id])->test(EditGameContent::class, ['record' => $this->draft['game']->id])
        ->set('pane', 'usage')
        ->assertSee('The set is archived: restore it first.');

    // Said as publishing says it, for the main game and a Duel alike.
    $set->forceFill(['archived_at' => null])->save();
    $set->rounds()->update(['unscored' => true]);

    Livewire::withQueryParams(['set' => $set->id])->test(EditGameContent::class, ['record' => $this->draft['game']->id])
        ->set('pane', 'usage')
        ->assertSee('Every round plays without points. Score at least one round.')
        ->assertDontSee('Rounds or result profiles need fixing first.');
});
