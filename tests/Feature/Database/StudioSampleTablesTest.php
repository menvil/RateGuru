<?php

use App\Models\StudioSample;
use App\Models\StudioSampleImport;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The sample library's tables: an import kept under the administrator who
 * gave it — whose account is never deleted from under it — its samples gone
 * with it, a reply outliving the sample it answered, and the indexes the
 * generation, the page and the duplicate check read through.
 */

/** Whether an index leads with these columns — on MySQL and MariaDB, which index a foreign key themselves, by its first column alone. */
function sampleTableIndexed(string $table, array $columns): bool
{
    $selfIndexing = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) && count($columns) === 1;

    return collect(Schema::getIndexes($table))
        ->contains(fn (array $index): bool => $selfIndexing ? $index['columns'][0] === $columns[0] : $index['columns'] === $columns);
}

it('keeps each import’s administrator, and each sample with its import and the sample it answers', function () {
    $imports = collect(Schema::getForeignKeys('studio_sample_imports'))->keyBy(fn (array $key): string => $key['columns'][0]);
    $samples = collect(Schema::getForeignKeys('studio_samples'))->keyBy(fn (array $key): string => $key['columns'][0]);

    expect($imports->keys()->all())->toBe(['created_by_user_id'])
        ->and($imports['created_by_user_id']['foreign_table'])->toBe('users')
        ->and(strtolower((string) $imports['created_by_user_id']['on_delete']))->toBeIn(['restrict', 'no action'])
        ->and($samples->keys()->sort()->values()->all())->toBe(['reply_to_sample_id', 'studio_sample_import_id'])
        ->and($samples['studio_sample_import_id']['foreign_table'])->toBe('studio_sample_imports')
        ->and(strtolower((string) $samples['studio_sample_import_id']['on_delete']))->toBe('cascade')
        ->and($samples['reply_to_sample_id']['foreign_table'])->toBe('studio_samples')
        ->and(strtolower((string) $samples['reply_to_sample_id']['on_delete']))->toBe('set null');
});

it('indexes what the library is read and checked through', function (string $table, array $columns) {
    expect(sampleTableIndexed($table, $columns))->toBeTrue();
})->with([
    'the generation’s and the filters’ narrowing' => ['studio_samples', ['status', 'kind', 'language', 'excluded_at']],
    'the random walk' => ['studio_samples', ['random_key']],
    'an import’s samples' => ['studio_samples', ['studio_sample_import_id', 'status']],
    'the same text kept already' => ['studio_samples', ['text_hash']],
    'the replies to a sample' => ['studio_samples', ['reply_to_sample_id']],
    'the imports still open, newest first' => ['studio_sample_imports', ['status', 'id']],
    'an administrator’s imports' => ['studio_sample_imports', ['created_by_user_id']],
]);

it('gives each attempt one import', function () {
    $unique = collect(Schema::getIndexes('studio_sample_imports'))->filter(fn (array $index): bool => $index['unique'])->pluck('columns')->all();

    expect($unique)->toContain(['attempt_id']);
});

it('deletes an import’s samples with it, and lets a reply outlive the sample it answered', function () {
    $import = StudioSampleImport::factory()->review()->create();
    $comment = StudioSample::factory()->create();
    $reply = StudioSample::factory()->pending($import)->create(['reply_to_sample_id' => $comment->id]);
    $other = StudioSample::factory()->pending($import)->create();

    $comment->delete();
    expect($reply->fresh()->reply_to_sample_id)->toBeNull();

    $import->delete();
    expect(StudioSample::query()->whereKey([$reply->id, $other->id])->exists())->toBeFalse();
});

it('never lets the account of whoever gave an import be deleted from under it', function () {
    $admin = User::factory()->admin()->create();
    StudioSampleImport::factory()->create(['created_by_user_id' => $admin->id]);

    expect(fn () => DB::table('users')->where('id', $admin->id)->delete())->toThrow(QueryException::class);
})->skip(fn (): bool => DB::getDriverName() === 'sqlite' && ! DB::scalar('PRAGMA foreign_keys'), 'SQLite enforces foreign keys only when they are switched on.');

it('takes only the states, kinds and statuses the library has', function (string $table, array $attributes) {
    $row = match ($table) {
        'studio_sample_imports' => StudioSampleImport::factory()->make()->getAttributes(),
        default => [...StudioSample::factory()->make(['studio_sample_import_id' => StudioSampleImport::factory()->create()->id])->getAttributes(), 'created_at' => now(), 'updated_at' => now()],
    };

    expect(fn () => DB::table($table)->insert([...$row, ...$attributes]))->toThrow(QueryException::class);
})->with([
    'an import state' => ['studio_sample_imports', ['status' => 'archived']],
    'a sample kind' => ['studio_samples', ['kind' => 'post']],
    'a sample status' => ['studio_samples', ['status' => 'maybe']],
]);
