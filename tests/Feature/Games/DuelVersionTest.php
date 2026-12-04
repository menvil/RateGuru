<?php

use App\Actions\Games\CreateContentSetAction;
use App\Actions\Games\PublishGameVersionAction;
use App\Actions\Games\SaveContentSetAction;
use App\Data\Games\ContentSetDraft;
use App\Enums\GameFlowStepType;
use App\Exceptions\Games\CannotManageGameException;
use App\Filament\Resources\Games\Pages\GameVersions;
use App\Models\GameContentSet;
use App\Models\GameFlowStep;
use App\Models\GameRoundPersonaPick;
use App\Models\GameVersion;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Queries\Games\GameDraftQuery;
use App\Queries\Games\GameFlowFactsQuery;
use App\Queries\Games\GameUnpublishedChangesQuery;
use App\Support\Games\Drafts\ContentSetReport;
use App\Support\Games\Flow\FlowIssue;
use App\Support\Games\Flow\GameFlowValidator;
use App\Support\Games\Publishing\GamePublishReadiness;
use App\Support\Games\Publishing\VersionSnapshotBuilder;
use Livewire\Livewire;

beforeEach(function () {
    ProjectSettings::factory()->create();
    $this->draft = publishableGameDraft(2);
});

/** A copy of the main set — two rounds the crowd decided for A — answered by a Persona: A in as many rounds as it should match. */
function duelSetAnsweredBy(array $draft, string $name, User $persona, int $matches): GameContentSet
{
    $set = app(CreateContentSetAction::class)->handle($draft['admin'], $draft['game'], $name, $draft['set']->id)->fresh();

    foreach ($set->rounds as $index => $round) {
        GameRoundPersonaPick::factory()->create(['round_id' => $round->id, 'persona_user_id' => $persona->id, 'option_position' => $index < $matches ? 0 : 1]);
    }

    return $set;
}

function addDuelStep(array $draft, string $rungs, string $rematchSets = ''): GameFlowStep
{
    return GameFlowStep::factory()->create([
        'flow_id' => $draft['flow']->id,
        'position' => 3,
        'type' => GameFlowStepType::Duel,
        'settings' => [...GameFlowStepType::Duel->defaultSettings(), 'rungs' => $rungs, 'rematch_sets' => $rematchSets],
    ]);
}

it('freezes the main set\'s Personas\' answers into a version published now', function () {
    $persona = User::factory()->persona()->create();
    $rounds = $this->draft['set']->rounds()->orderBy('position')->get();

    foreach ($rounds as $index => $round) {
        GameRoundPersonaPick::factory()->create(['round_id' => $round->id, 'persona_user_id' => $persona->id, 'option_position' => $index]);
    }

    $version = app(PublishGameVersionAction::class)->handle($this->draft['admin'], $this->draft['game'], $this->draft['set']->id, $this->draft['flow']->id);
    $snapshot = $version->fresh()->read();

    expect($version->snapshot_schema)->toBe(3)
        ->and($snapshot->personas)->toHaveCount(1)
        ->and($snapshot->personas[0]->userId)->toBe($persona->id)
        ->and($snapshot->personas[0]->picks)->toBe(['r'.$rounds[0]->id => 0, 'r'.$rounds[1]->id => 1])
        ->and($snapshot->duel)->toBeNull();
});

it('freezes a Duel\'s sets and its ladder, each rival\'s target counted on its frozen set', function () {
    $mike = User::factory()->persona()->create(['username' => 'mike']);
    $jessica = User::factory()->persona()->create(['username' => 'jessica']);
    $first = duelSetAnsweredBy($this->draft, 'Duel A', $mike, 1);
    $boss = duelSetAnsweredBy($this->draft, 'Duel B', $jessica, 2);
    $rematch = duelSetAnsweredBy($this->draft, 'Rematch', $mike, 0);
    addDuelStep($this->draft, "{$mike->id}:{$first->id},{$jessica->id}:{$boss->id}", (string) $rematch->id);
    // A language only the boss's set is written in is still one the version speaks.
    $boss->rounds()->orderBy('position')->first()->update(['question_translations' => ['fr' => 'Laquelle ?']]);
    $flow = app(GameDraftQuery::class)->flow($this->draft['game']->id, $this->draft['flow']->id);
    $duelSets = array_map(fn (GameContentSet $set): ContentSetReport => ContentSetReport::of($set), app(GameDraftQuery::class)->duelSets($this->draft['game']->id, $flow));

    $snapshot = VersionSnapshotBuilder::build($this->draft['game'], ContentSetReport::of($this->draft['set']->load(GameDraftQuery::FROZEN_SET_RELATIONS)), $flow, $duelSets);

    expect($snapshot->locales)->toContain('fr')
        ->and(array_keys($duelSets))->toBe([$first->id, $boss->id, $rematch->id])
        ->and($snapshot->duel->rungs)->toBe([
            ['persona' => $mike->id, 'name' => 'mike', 'set' => 'c'.$first->id, 'target' => 1],
            ['persona' => $jessica->id, 'name' => 'jessica', 'set' => 'c'.$boss->id, 'target' => 2],
        ])
        ->and($snapshot->duel->rematchSets)->toBe(['c'.$rematch->id])
        ->and($snapshot->duel->set('c'.$boss->id)->rounds)->toHaveCount(2)
        ->and($snapshot->duel->set('c'.$boss->id)->rounds[0]->answer)->toBe(0)
        ->and($snapshot->postIds())->toHaveCount(count(array_unique([...$snapshot->postIds()])));
});

it('holds back a version whose Duel plays a set that isn\'t ready, and names what it would freeze', function () {
    $mike = User::factory()->persona()->create(['username' => 'mike']);
    $unready = duelSetAnsweredBy($this->draft, 'Duel A', $mike, 1);
    $unready->profiles()->delete();
    addDuelStep($this->draft, "{$mike->id}:{$unready->id}");
    $flow = app(GameDraftQuery::class)->flow($this->draft['game']->id, $this->draft['flow']->id);
    $duelSets = array_map(fn (GameContentSet $set): ContentSetReport => ContentSetReport::of($set), app(GameDraftQuery::class)->duelSets($this->draft['game']->id, $flow));

    $readiness = GamePublishReadiness::of($this->draft['game'], ContentSetReport::of($this->draft['set']), $flow, [$this->draft['game']->id], duelSets: $duelSets);

    expect(collect($readiness->lines)->pluck('text')->all())->toContain('The Duel\'s set “Duel A” has result profiles that don\'t cover every result. Fix them in Content → Results: they are the titles players win there.');

    $this->actingAs($this->draft['admin']);

    Livewire::test(GameVersions::class, ['record' => $this->draft['game']->id])
        ->set('publishSetId', $this->draft['set']->id)
        ->set('publishFlowId', $this->draft['flow']->id)
        ->assertSee('This version freezes')
        ->assertSee('@mike on Duel A · target 1 of 2');
});

it('names the Personas\' answers among the changes since the version a set was published in', function () {
    $persona = User::factory()->persona()->create();
    $version = app(PublishGameVersionAction::class)->handle($this->draft['admin'], $this->draft['game'], $this->draft['set']->id, $this->draft['flow']->id);
    $this->travel(1)->minutes();
    $data = ContentSetDraft::of($this->draft['set']->fresh());

    app(SaveContentSetAction::class)->handle($this->draft['admin'], $this->draft['set']->fresh(), new ContentSetDraft($data->scoring, $data->rounds, $data->profiles, [
        ['user_id' => $persona->id, 'picks' => array_fill_keys(array_column($data->rounds, 'key'), 0)],
    ]), $this->draft['set']->fresh()->lock_version);

    $changes = app(GameUnpublishedChangesQuery::class)->sinceVersion($this->draft['game']->fresh(), $version, $this->draft['set']->id, $this->draft['flow']->id);

    expect(collect($changes->groups)->flatMap(fn (array $group): array => $group['changes'])->all())->toContain('Personas’ answers');
});

it('freezes only the answers of Personas still Personas that answered every round', function () {
    [$whole, $partial, $demoted] = User::factory()->persona()->count(3)->create()->all();
    $rounds = $this->draft['set']->rounds()->orderBy('position')->get();

    foreach ($rounds as $round) {
        GameRoundPersonaPick::factory()->create(['round_id' => $round->id, 'persona_user_id' => $whole->id, 'option_position' => 0]);
        GameRoundPersonaPick::factory()->create(['round_id' => $round->id, 'persona_user_id' => $demoted->id, 'option_position' => 0]);
    }

    GameRoundPersonaPick::factory()->create(['round_id' => $rounds->first()->id, 'persona_user_id' => $partial->id, 'option_position' => 0]);
    $demoted->forceFill(['role' => 'user'])->save();

    $version = app(PublishGameVersionAction::class)->handle($this->draft['admin'], $this->draft['game'], $this->draft['set']->id, $this->draft['flow']->id);

    expect(array_map(fn ($persona): int => $persona->userId, $version->fresh()->read()->personas))->toBe([$whole->id]);
});

it('says nothing of Personas\' answers against a version frozen before they were kept', function () {
    $version = app(PublishGameVersionAction::class)->handle($this->draft['admin'], $this->draft['game'], $this->draft['set']->id, $this->draft['flow']->id);
    $persona = User::factory()->persona()->create();
    $data = ContentSetDraft::of($this->draft['set']->fresh());
    $snapshot = $version->snapshot;
    $snapshot['schema'] = 2;
    unset($snapshot['personas'], $snapshot['duel']);
    GameVersion::query()->whereKey($version->id)->toBase()->update(['snapshot' => json_encode($snapshot), 'snapshot_schema' => 2]);
    $this->travel(1)->minutes();

    app(SaveContentSetAction::class)->handle($this->draft['admin'], $this->draft['set']->fresh(), new ContentSetDraft($data->scoring, $data->rounds, $data->profiles, [
        ['user_id' => $persona->id, 'picks' => array_fill_keys(array_column($data->rounds, 'key'), 0)],
    ]), $this->draft['set']->fresh()->lock_version);

    expect(app(GameUnpublishedChangesQuery::class)->sinceVersion($this->draft['game']->fresh(), GameVersion::query()->find($version->id), $this->draft['set']->id, $this->draft['flow']->id))->toBeNull();
});

it('names a Duel set that is gone in the reasons a version is held back, never as the main set gone', function () {
    $mike = User::factory()->persona()->create();
    $gone = duelSetAnsweredBy($this->draft, 'Duel A', $mike, 1);
    addDuelStep($this->draft, "{$mike->id}:{$gone->id}");
    $gone->delete();
    $flow = $this->draft['flow']->fresh('steps');
    $drafts = $flow->steps->map(fn (GameFlowStep $step) => $step->draft())->values()->all();

    expect(array_map(fn (FlowIssue $issue): string => $issue->message, GameFlowValidator::issues($drafts, $flow->goal, app(GameFlowFactsQuery::class)->for($drafts, (int) $this->draft['game']->id))))
        ->toContain('Rival 1’s content set is no longer one of this game’s. Choose another set.');
    expect(fn () => app(PublishGameVersionAction::class)->handle($this->draft['admin'], $this->draft['game'], $this->draft['set']->id, $this->draft['flow']->id))
        ->toThrow(fn (CannotManageGameException $exception) => expect($exception->getMessage())->toStartWith('This version can’t be published yet:')->not->toContain('This content set is gone'));
});
