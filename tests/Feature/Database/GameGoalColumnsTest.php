<?php

use App\Models\GameFlow;
use App\Models\GameVersion;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Goals came after the first versions were published: the migration that
 * adds them gives every earlier version the goal its flow's steps gave it, by
 * the rule as it stood, keeps the goal a snapshot was published with, and
 * leaves the game tables' own checks in place on every engine.
 */
function versionWithSteps(array $steps, ?string $snapshotGoal = null): GameVersion
{
    $version = GameVersion::factory()->create();
    $snapshot = $version->snapshot;
    $snapshot['flow']['steps'] = array_map(fn (array $step): array => ['key' => 's'.random_int(1, 9999), 'audience' => 'all', 'texts' => [], ...$step], $steps);

    if ($snapshotGoal !== null) {
        $snapshot['flow']['goal'] = $snapshotGoal;
    }

    DB::table('game_versions')->where('id', $version->id)->update(['snapshot' => json_encode($snapshot), 'goal' => null]);

    return $version;
}

it('gives every earlier version the goal its flow\'s steps gave it', function (array $steps, string $goal) {
    $version = versionWithSteps($steps);
    $migration = require database_path('migrations/2026_11_17_100000_add_goal_to_game_flows_and_versions.php');

    $migration->down();
    $migration->up();

    expect(DB::table('game_versions')->where('id', $version->id)->value('goal'))->toBe($goal);
})->with([
    'a separate sign-up step' => [[['type' => 'game', 'settings' => []], ['type' => 'full_result', 'settings' => ['signup' => 'step']], ['type' => 'registration', 'settings' => []]], 'account'],
    'sign-up on the result' => [[['type' => 'landing', 'settings' => []], ['type' => 'game', 'settings' => []], ['type' => 'full_result', 'settings' => ['signup' => 'inline']]], 'account'],
    'an email step' => [[['type' => 'game', 'settings' => []], ['type' => 'email_capture', 'settings' => []], ['type' => 'full_result', 'settings' => ['signup' => 'none']]], 'email'],
    'a share step and the feed' => [[['type' => 'game', 'settings' => []], ['type' => 'full_result', 'settings' => ['signup' => 'none']], ['type' => 'share', 'settings' => []], ['type' => 'feed', 'settings' => []]], 'shared'],
    'nothing after the result' => [[['type' => 'game', 'settings' => []], ['type' => 'full_result', 'settings' => ['signup' => 'none']]], 'completed'],
]);

it('keeps the goal a version\'s snapshot was published with when it runs again', function () {
    $version = versionWithSteps([['type' => 'game', 'settings' => []], ['type' => 'full_result', 'settings' => ['signup' => 'step']], ['type' => 'registration', 'settings' => []]], 'replayed');
    $migration = require database_path('migrations/2026_11_17_100000_add_goal_to_game_flows_and_versions.php');

    $migration->down();
    $migration->up();

    expect(DB::table('game_versions')->where('id', $version->id)->value('goal'))->toBe('replayed');
});

it('lets no flow and no version name a goal of the list that isn’t there', function (string $table) {
    $id = $table === 'game_flows' ? GameFlow::factory()->create()->id : GameVersion::factory()->create()->id;
    $goal = keptFunnel('A goal', attributes: ['is_goal' => true])->id;
    $name = fn (int $goal): mixed => DB::transaction(fn (): int => DB::table($table)->where('id', $id)->update(['goal_id' => $goal]));

    expect(fn () => $name($goal + 1000))->toThrow(QueryException::class)
        ->and($name($goal))->toBe(1)
        ->and(fn () => DB::transaction(fn (): int => DB::table('funnels')->where('id', $goal)->delete()))->toThrow(QueryException::class);
})->with(['game_flows', 'game_versions']);

it('takes the goals of the list off the game tables, and puts them back with their checks', function () {
    $migration = require database_path('migrations/2026_12_30_180000_let_a_flow_take_a_goal_from_the_list.php');

    $migration->down();
    expect(DB::getSchemaBuilder()->hasColumn('game_flows', 'goal_id'))->toBeFalse()
        ->and(DB::getSchemaBuilder()->hasColumn('game_attempts', 'goal_done_at'))->toBeFalse();

    $migration->up();
    expect(DB::getSchemaBuilder()->hasColumn('game_versions', 'goal_id'))->toBeTrue()
        ->and((string) DB::table('sqlite_master')->where('name', 'game_versions')->value('sql'))->toContain('"status" in');
})->skip(fn (): bool => DB::getDriverName() !== 'sqlite', 'The schema is changed for good on the others.');

it('keeps the checks of the game tables it added columns to', function () {
    $sql = fn (string $table): string => (string) DB::table('sqlite_master')->where('name', $table)->value('sql');

    expect($sql('game_attempts'))->toContain('"status" in')->toContain('"audience" in')
        ->and($sql('game_versions'))->toContain('"status" in')
        ->and(DB::getSchemaBuilder()->hasColumns('game_attempts', ['goal_reached_at', 'traffic_visit_id', 'onward_kind', 'onward_post_id', 'onward_at']))->toBeTrue()
        ->and(DB::getSchemaBuilder()->hasColumns('game_versions', ['goal', 'goal_id']))->toBeTrue();
})->skip(fn (): bool => DB::getDriverName() !== 'sqlite', 'SQLite is the engine that rebuilds a table and loses its checks.');
