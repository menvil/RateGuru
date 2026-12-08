<?php

use App\Actions\Studio\DiscardStudioSampleImportAction;
use App\Actions\Studio\ExcludeStudioSampleAction;
use App\Actions\Studio\FailStudioSampleImportAction;
use App\Actions\Studio\RequestStudioSampleImportAction;
use App\Actions\Studio\RestoreStudioSampleAction;
use App\Actions\Studio\SaveStudioSampleImportAction;
use App\Enums\StudioSampleImportError;
use App\Enums\StudioSampleImportStatus;
use App\Enums\StudioSampleStatus;
use App\Exceptions\Studio\CannotManageStudioSamplesException;
use App\Exceptions\Studio\CannotRequestStudioSampleImportException;
use App\Models\StudioSample;
use App\Models\StudioSampleImport;
use App\Models\User;
use App\Support\StudioAi\StudioSampleFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/**
 * The sample library's actions: a file or pasted text queued as an import,
 * refused before anything is stored when it cannot be read; Save keeping the
 * ticked samples the library does not have yet and dropping the rest;
 * Discard keeping nothing; and a kept sample removed from the library and
 * restored. Each asks again, on the locked rows, that the administrator may
 * still manage Content Studio.
 */
beforeEach(function () {
    Storage::fake('local');
    Http::preventStrayRequests();
    configureStudioImageAnalysis();
    $this->admin = User::factory()->admin()->create();
});

/** An import ready to review, with these pending samples, by text. */
function reviewedImport(string ...$texts): StudioSampleImport
{
    $import = StudioSampleImport::factory()->review(count($texts))->create();

    foreach ($texts as $text) {
        StudioSample::factory()->pending($import)->text($text)->create();
    }

    return $import;
}

/** @return list<int> */
function pendingIdsOf(StudioSampleImport $import): array
{
    return StudioSample::query()->where('studio_sample_import_id', $import->id)->orderBy('id')->pluck('id')->all();
}

it('queues an uploaded file as an import, stored on the private disk', function () {
    Queue::fake();
    $upload = UploadedFile::fake()->createWithContent('reddit.json', '[{"body":"Nice"}]');

    $import = app(RequestStudioSampleImportAction::class)->handle($this->admin, StudioSampleFile::fromUpload($upload));

    expect($import->status)->toBe(StudioSampleImportStatus::Queued)
        ->and($import->created_by_user_id)->toBe($this->admin->id)
        ->and($import->source_name)->toBe('reddit.json')
        ->and($import->source_mime)->toBe('application/json')
        ->and($import->pieces_total)->toBe(1)
        ->and($import->requested_at)->not->toBeNull()
        ->and(Storage::disk('local')->get($import->file_path))->toBe('[{"body":"Nice"}]');
});

it('queues pasted text as an import of its own', function () {
    Queue::fake();

    $import = app(RequestStudioSampleImportAction::class)->handle($this->admin, StudioSampleFile::pasted("lol same\nnice one"));

    expect($import->source_name)->toBe('Pasted text')
        ->and($import->source_mime)->toBe('text/plain')
        ->and(Storage::disk('local')->get($import->file_path))->toBe("lol same\nnice one");
});

it('reads a file through to review when a worker runs its jobs at once', function () {
    Http::fake(['api.openai.com/*' => Http::response(studioSamplesBody([answeredSample('so cute'), answeredSample('agreed', 'reply', ['reply_to' => 0])]))]);

    $import = requestStudioSampleImport($this->admin, 'thread.html', '<p>so cute</p><p>agreed</p>');

    expect($import->status)->toBe(StudioSampleImportStatus::Review)
        ->and($import->found_count)->toBe(2)
        ->and($import->file_path)->toBeNull()
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('stores and queues nothing when reading is off, the file holds nothing, or the administrator may not', function (Closure $request, string $exception) {
    Queue::fake();

    expect(fn () => $request($this))->toThrow($exception);

    expect(StudioSampleImport::query()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
    Queue::assertNothingPushed();
})->with([
    'not configured' => [function () {
        configureStudioImageAnalysis(['enabled' => false]);
        requestStudioSampleImport(test()->admin, 'a.txt', 'hello');
    }, CannotRequestStudioSampleImportException::class],
    'a page with only a script' => [fn () => requestStudioSampleImport(test()->admin, 'a.html', '<script>var a = 1;</script>'), CannotRequestStudioSampleImportException::class],
    'UTF-16 with nothing in it' => [fn () => requestStudioSampleImport(test()->admin, 'a.txt', "\xFF\xFE\x20\x00\x0A\x00"), CannotRequestStudioSampleImportException::class],
    'a moderator' => [fn () => requestStudioSampleImport(User::factory()->moderator()->create(), 'a.txt', 'hello'), CannotManageStudioSamplesException::class],
]);

it('says why reading is not configured', function () {
    configureStudioImageAnalysis(['enabled' => false]);

    try {
        requestStudioSampleImport($this->admin, 'a.txt', 'hello');
    } catch (CannotRequestStudioSampleImportException $exception) {
        expect($exception->error)->toBe(StudioSampleImportError::NotConfigured);

        return;
    }

    throw new RuntimeException('It was not refused.');
});

it('saves the ticked samples the library does not have, and drops the rest', function () {
    StudioSample::factory()->text('Already  KEPT here')->create();
    StudioSample::factory()->text('removed once')->excluded()->create();
    $import = reviewedImport('new one', 'already kept here', 'not ticked', 'new one', 'Removed once', 'also new 😍');
    [$new, $kept, $unticked, $twin, $removed, $alsoNew] = pendingIdsOf($import);

    $saved = app(SaveStudioSampleImportAction::class)->handle($this->admin, $import->id, [$new, $kept, $twin, $removed, (string) $alsoNew, 'nonsense']);

    expect($saved)->toBe(['kept' => 2, 'duplicates' => 3, 'unticked' => 1]);

    $import->refresh();

    expect($import->status)->toBe(StudioSampleImportStatus::Saved)
        ->and($import->kept_count)->toBe(2)
        ->and($import->decided_at)->not->toBeNull()
        ->and(StudioSample::query()->where('studio_sample_import_id', $import->id)->orderBy('id')->pluck('id')->all())->toBe([$new, $alsoNew])
        ->and(StudioSample::query()->whereKey([$new, $alsoNew])->pluck('status')->unique()->all())->toBe([StudioSampleStatus::Kept]);
});

it('keeps nothing of another import’s samples ticked by mistake', function () {
    $import = reviewedImport('mine');
    $other = reviewedImport('not mine');

    app(SaveStudioSampleImportAction::class)->handle($this->admin, $import->id, pendingIdsOf($other));

    expect($import->fresh()->kept_count)->toBe(0)
        ->and(StudioSample::query()->where('studio_sample_import_id', $other->id)->value('status'))->toBe(StudioSampleStatus::Pending);
});

it('saves only an import ready to review, for an administrator who may', function (Closure $import, ?Closure $admin, string $reason) {
    $import = $import();

    try {
        app(SaveStudioSampleImportAction::class)->handle($admin !== null ? $admin() : $this->admin, $import->id, pendingIdsOf($import));
    } catch (CannotManageStudioSamplesException $exception) {
        expect($exception->reason)->toBe($reason);

        return;
    }

    throw new RuntimeException('It was saved.');
})->with([
    'still reading' => [fn () => StudioSampleImport::factory()->reading()->create(), null, 'status'],
    'saved already' => [fn () => StudioSampleImport::factory()->saved()->create(), null, 'status'],
    'discarded' => [fn () => StudioSampleImport::factory()->discarded()->create(), null, 'status'],
    'a moderator' => [fn () => reviewedImport('a'), fn () => User::factory()->moderator()->create(), 'not_allowed'],
    'a banned administrator' => [fn () => reviewedImport('a'), fn () => User::factory()->admin()->banned()->create(), 'not_allowed'],
]);

it('takes its turn behind any other save: it locks every import waiting for review, in id order, before reading what the library keeps', function () {
    $first = reviewedImport('one');
    $import = reviewedImport('two');
    $last = reviewedImport('three');
    $ticked = pendingIdsOf($import);
    DB::enableQueryLog();

    app(SaveStudioSampleImportAction::class)->handle($this->admin, $import->id, $ticked);

    $locks = [];
    $read = null;

    foreach (DB::getQueryLog() as $at => $query) {
        $sql = strtolower($query['query']);

        if (str_contains($sql, 'studio_sample_imports') && str_contains($sql, 'for update')) {
            $locks[$at] = (int) $query['bindings'][0];
        }

        $read ??= str_contains($sql, 'from "studio_samples"') || str_contains($sql, 'from `studio_samples`') ? $at : null;
    }

    expect(array_slice(array_values($locks), 0, 3))->toBe([$first->id, $import->id, $last->id])
        ->and($read)->toBeGreaterThan(array_key_last($locks));
})->skip(fn (): bool => DB::getDriverName() === 'sqlite', 'SQLite takes no row locks: it lets one writer at a time.');

it('refuses to save an import that is gone', function () {
    expect(fn () => app(SaveStudioSampleImportAction::class)->handle($this->admin, 999999, []))
        ->toThrow(CannotManageStudioSamplesException::class, 'The sample import no longer exists.');
});

it('discards any import not decided yet, keeping none of its samples — one still being read stopping there', function (Closure $import) {
    $import = $import();
    StudioSample::factory()->pending($import)->create();

    app(DiscardStudioSampleImportAction::class)->handle($this->admin, $import->id);

    expect($import->fresh()->status)->toBe(StudioSampleImportStatus::Discarded)
        ->and($import->fresh()->decided_at)->not->toBeNull()
        ->and(StudioSample::query()->where('studio_sample_import_id', $import->id)->exists())->toBeFalse();
})->with([
    'ready to review' => [fn () => StudioSampleImport::factory()->review()->create()],
    'failed' => [fn () => StudioSampleImport::factory()->failed()->create()],
    'stalled' => [fn () => StudioSampleImport::factory()->reading()->create(['requested_at' => now()->subHour(), 'started_at' => now()->subHour(), 'updated_at' => now()->subHour()])],
    'still queued' => [fn () => StudioSampleImport::factory()->create()],
    'being read now' => [fn () => StudioSampleImport::factory()->reading()->create()],
]);

it('stops an import being read: its next part claims nothing, and a part read meanwhile keeps nothing', function () {
    Queue::fake();
    Http::fake();
    $import = requestStudioSampleImport($this->admin, 'huge.txt', 'a file uploaded by mistake');
    $queuedPart = $import->current_part;

    app(DiscardStudioSampleImportAction::class)->handle($this->admin, $import->id);
    runStudioSampleImportPieceJob($import, $queuedPart);

    expect($import->fresh()->status)->toBe(StudioSampleImportStatus::Discarded)
        ->and($import->fresh()->current_part)->toBeNull()
        ->and(app(FailStudioSampleImportAction::class)->handle($import->id, $import->attempt_id, StudioSampleImportError::UnexpectedFailure))->toBeFalse()
        ->and($import->fresh()->status)->toBe(StudioSampleImportStatus::Discarded);
    Http::assertNothingSent();
    Storage::disk('local')->assertMissing($import->file_path);
});

it('deletes the stored file of an import discarded while it waited', function () {
    Queue::fake();
    $import = requestStudioSampleImport($this->admin, 'a.txt', 'hello');

    // No worker took it: an hour later it is stalled.
    $this->travel(1)->hour();
    app(DiscardStudioSampleImportAction::class)->handle($this->admin, $import->id);

    Storage::disk('local')->assertMissing($import->file_path);
    expect($import->fresh()->file_path)->toBeNull();
});

it('does not discard an import decided already', function (Closure $import) {
    $import = $import();

    expect(fn () => app(DiscardStudioSampleImportAction::class)->handle($this->admin, $import->id))
        ->toThrow(CannotManageStudioSamplesException::class);
})->with([
    'saved' => [fn () => StudioSampleImport::factory()->saved()->create()],
    'discarded' => [fn () => StudioSampleImport::factory()->discarded()->create()],
]);

it('removes a kept sample from the library and restores it, each once', function () {
    $sample = StudioSample::factory()->create();

    expect(app(ExcludeStudioSampleAction::class)->handle($this->admin, $sample->id))->toBeTrue();
    $removedAt = $sample->fresh()->excluded_at;

    expect($removedAt)->not->toBeNull()
        ->and($sample->fresh()->isInLibrary())->toBeFalse()
        ->and(app(ExcludeStudioSampleAction::class)->handle($this->admin, $sample->id))->toBeFalse()
        ->and($sample->fresh()->excluded_at?->equalTo($removedAt))->toBeTrue()
        ->and(app(RestoreStudioSampleAction::class)->handle($this->admin, $sample->id))->toBeTrue()
        ->and($sample->fresh()->excluded_at)->toBeNull()
        ->and($sample->fresh()->isInLibrary())->toBeTrue()
        ->and(app(RestoreStudioSampleAction::class)->handle($this->admin, $sample->id))->toBeFalse();
});

it('neither removes nor restores a sample still pending, gone, or for someone who may not', function (Closure $sample, ?Closure $admin) {
    $id = $sample();
    $who = $admin !== null ? $admin() : $this->admin;

    expect(fn () => app(ExcludeStudioSampleAction::class)->handle($who, $id))->toThrow(CannotManageStudioSamplesException::class)
        ->and(fn () => app(RestoreStudioSampleAction::class)->handle($who, $id))->toThrow(CannotManageStudioSamplesException::class);
})->with([
    'pending' => [fn () => StudioSample::factory()->pending()->create()->id, null],
    'gone' => [fn () => 999999, null],
    'a moderator' => [fn () => StudioSample::factory()->create()->id, fn () => User::factory()->moderator()->create()],
]);
