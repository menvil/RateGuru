<?php

use App\Actions\Studio\CompleteStudioSampleImportPieceAction;
use App\Enums\StudioSampleImportError;
use App\Enums\StudioSampleImportStatus;
use App\Enums\StudioSampleKind;
use App\Enums\StudioSampleStatus;
use App\Jobs\Studio\ReadStudioSampleImportPieceJob;
use App\Models\StudioSample;
use App\Models\StudioSampleImport;
use App\Models\User;
use App\Support\StudioAi\StudioSampleReadCall;
use App\Support\StudioAi\StudioSampleReadResult;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Reading a file into the sample library, a piece a job: each job claims its
 * import, cuts the stored file again into the same pieces, sends its own and
 * keeps what comes back, pending; the last piece read turns the import to
 * Ready to review and deletes the file. A piece that fails ends the whole
 * import, keeping nothing; a job of an import no longer being read sends
 * nothing; an import nothing moves on for long enough is stale.
 */
beforeEach(function () {
    Storage::fake('local');
    Queue::fake();
    Http::preventStrayRequests();
    configureStudioImageAnalysis();
    config(['content_studio.sample_library.piece_bytes' => 1000]);
    $this->admin = User::factory()->admin()->create();
});

/** A JSON list cut into three pieces at 1,000 bytes. */
function threePieceListing(): string
{
    return json_encode(array_map(fn (int $i): array => ['body' => str_repeat('c', 280).$i], range(1, 9)), JSON_THROW_ON_ERROR);
}

it('never runs past the queue’s window, and is never retried', function () {
    $job = new ReadStudioSampleImportPieceJob(1, 'attempt', 0, 120000);

    expect($job->tries)->toBe(1)
        ->and($job->timeout)->toBeLessThanOrEqual(80)
        ->and($job->failOnTimeout)->toBeTrue()
        ->and((float) config('content_studio.sample_library.timeout'))->toBeLessThan((float) $job->timeout);
});

it('queues one job a piece, each carrying only the import, its attempt, its place and the size it was cut with', function () {
    $import = requestStudioSampleImport($this->admin, 'comments.json', threePieceListing());

    expect($import->status)->toBe(StudioSampleImportStatus::Queued)
        ->and($import->pieces_total)->toBe(3)
        ->and($import->pieces_done)->toBe(0)
        ->and($import->source_mime)->toBe('application/json')
        ->and($import->file_path)->toStartWith('studio-samples/');

    Storage::disk('local')->assertExists($import->file_path);
    Queue::assertPushed(ReadStudioSampleImportPieceJob::class, 3);

    foreach ([0, 1, 2] as $piece) {
        Queue::assertPushed(ReadStudioSampleImportPieceJob::class, fn (ReadStudioSampleImportPieceJob $job): bool => $job->importId === $import->id
            && $job->attemptId === $import->attempt_id
            && $job->pieceIndex === $piece
            && $job->pieceBytes === 1000);
    }
});

it('keeps each piece’s samples pending, and turns the import to review with the last piece, the file deleted', function () {
    Http::fake(['api.openai.com/*' => Http::sequence()
        ->push(studioSamplesBody([answeredSample('first 😍'), answeredSample('second')], ['usage' => ['input_tokens' => 100, 'output_tokens' => 10, 'total_tokens' => 110]]))
        ->push(studioSamplesBody([answeredSample('third', 'title')], ['id' => 'resp_second', 'usage' => ['input_tokens' => 200, 'output_tokens' => 20, 'total_tokens' => 220]]))
        ->push(studioSamplesBody([], ['id' => 'resp_last', 'usage' => ['input_tokens' => 300, 'output_tokens' => 0, 'total_tokens' => 300]]))]);
    $import = requestStudioSampleImport($this->admin, 'comments.json', threePieceListing());
    $path = $import->file_path;

    runStudioSampleImportPieceJob($import, 1);
    $reading = $import->fresh();

    expect($reading->status)->toBe(StudioSampleImportStatus::Reading)
        ->and($reading->started_at)->not->toBeNull()
        ->and($reading->pieces_done)->toBe(1)
        ->and($reading->found_count)->toBe(2);
    Storage::disk('local')->assertExists($path);

    runStudioSampleImportPieceJob($import, 0);
    runStudioSampleImportPieceJob($import, 2);
    $read = $import->fresh();

    expect($read->status)->toBe(StudioSampleImportStatus::Review)
        ->and($read->pieces_done)->toBe(3)
        ->and($read->found_count)->toBe(3)
        ->and($read->finished_at)->not->toBeNull()
        ->and($read->file_path)->toBeNull()
        ->and($read->request_id)->toBe('resp_last')
        ->and($read->input_tokens)->toBe(600)
        ->and($read->output_tokens)->toBe(30)
        ->and($read->total_tokens)->toBe(630)
        ->and($read->latency_ms)->toBeGreaterThanOrEqual(0);
    Storage::disk('local')->assertMissing($path);
    Http::assertSentCount(3);

    $samples = StudioSample::query()->where('studio_sample_import_id', $import->id)->orderBy('id')->get();

    expect($samples->pluck('status')->unique()->all())->toBe([StudioSampleStatus::Pending])
        ->and($samples->pluck('text')->all())->toBe(['first 😍', 'second', 'third'])
        ->and($samples[0]->has_emoji)->toBeTrue()
        ->and($samples[0]->word_count)->toBe(2)
        ->and($samples[2]->kind)->toBe(StudioSampleKind::Title)
        ->and($samples[0]->random_key)->toBeGreaterThanOrEqual(0.0)->toBeLessThan(1.0);
});

it('links a reply to the sample it answers in the same piece, listed before it or after', function () {
    Http::fake(['api.openai.com/*' => Http::response(studioSamplesBody([
        answeredSample('the reply listed first', 'reply', ['reply_to' => 2]),
        answeredSample('the comment', 'comment'),
        answeredSample('another comment', 'comment'),
        answeredSample('a reply listed after', 'reply', ['reply_to' => 1]),
    ]))]);
    $import = requestStudioSampleImport($this->admin, 'thread.txt', 'a thread');

    runStudioSampleImportPieceJob($import);

    $samples = StudioSample::query()->where('studio_sample_import_id', $import->id)->orderBy('id')->get();

    expect($samples[0]->reply_to_sample_id)->toBe($samples[2]->id)
        ->and($samples[3]->reply_to_sample_id)->toBe($samples[1]->id)
        ->and($samples[1]->reply_to_sample_id)->toBeNull();
});

it('ends the whole import when a piece fails, keeping nothing of it and deleting the file', function () {
    Http::fake(['api.openai.com/*' => Http::sequence()
        ->push(studioSamplesBody([answeredSample('kept for now')]))
        ->push(['error' => ['message' => 'slow down']], 429, ['x-request-id' => 'req_limited'])]);
    $import = requestStudioSampleImport($this->admin, 'comments.json', threePieceListing());
    $path = $import->file_path;

    runStudioSampleImportPieceJob($import, 0);
    runStudioSampleImportPieceJob($import, 1);
    runStudioSampleImportPieceJob($import, 2);

    $failed = $import->fresh();

    expect($failed->status)->toBe(StudioSampleImportStatus::Failed)
        ->and($failed->error_code)->toBe(StudioSampleImportError::RateLimited)
        ->and($failed->request_id)->toBe('req_limited')
        ->and($failed->file_path)->toBeNull()
        ->and($failed->finished_at)->not->toBeNull()
        ->and(StudioSample::query()->where('studio_sample_import_id', $import->id)->exists())->toBeFalse();
    Storage::disk('local')->assertMissing($path);
    // The third piece found its import failed, and sent nothing.
    Http::assertSentCount(2);
});

it('sends nothing for an import no longer being read, or gone', function (Closure $change) {
    Http::fake();
    $import = requestStudioSampleImport($this->admin, 'notes.txt', 'some text');
    $queuedAs = $import->attempt_id;

    $change($import);
    app()->call([new ReadStudioSampleImportPieceJob($import->id, $queuedAs, 0, 1000), 'handle']);

    Http::assertNothingSent();
})->with([
    'discarded' => [fn (StudioSampleImport $import) => $import->forceFill(['status' => StudioSampleImportStatus::Discarded])->save()],
    'failed' => [fn (StudioSampleImport $import) => $import->forceFill(['status' => StudioSampleImportStatus::Failed])->save()],
    'another attempt' => [fn (StudioSampleImport $import) => $import->forceFill(['attempt_id' => (string) Str::uuid()])->save()],
    'deleted' => [fn (StudioSampleImport $import) => $import->delete()],
]);

it('keeps nothing a piece read after its import was discarded', function () {
    $import = StudioSampleImport::factory()->reading()->create();
    $result = new StudioSampleReadResult([], new StudioSampleReadCall('gpt', 10));
    $import->forceFill(['status' => StudioSampleImportStatus::Discarded])->save();

    expect(app(CompleteStudioSampleImportPieceAction::class)->handle($import->id, $import->attempt_id, 0, $result))->toBeFalse()
        ->and($import->fresh()->pieces_done)->toBe(0);
});

it('fails, sending nothing, when reading is switched off meanwhile or the stored file is gone', function (Closure $change, StudioSampleImportError $error) {
    Http::fake();
    $import = requestStudioSampleImport($this->admin, 'notes.txt', 'some text');

    $change($import);
    runStudioSampleImportPieceJob($import);

    expect($import->fresh()->status)->toBe(StudioSampleImportStatus::Failed)
        ->and($import->fresh()->error_code)->toBe($error);
    Http::assertNothingSent();
})->with([
    'switched off' => [fn () => configureStudioImageAnalysis(['enabled' => false]), StudioSampleImportError::NotConfigured],
    'file gone' => [fn (StudioSampleImport $import) => Storage::disk('local')->delete($import->file_path), StudioSampleImportError::FileMissing],
]);

it('fails for a fixed reason when the job itself fails, saying nothing of why', function () {
    $import = requestStudioSampleImport($this->admin, 'notes.txt', 'some text');

    (new ReadStudioSampleImportPieceJob($import->id, $import->attempt_id, 0, 1000))->failed(new RuntimeException('secret trace'));

    expect($import->fresh()->status)->toBe(StudioSampleImportStatus::Failed)
        ->and($import->fresh()->error_code)->toBe(StudioSampleImportError::UnexpectedFailure);
});

it('takes an import nothing has moved on for longer than any piece could as stale', function () {
    config(['content_studio.sample_library.stale_after_seconds' => 300]);
    $this->travelTo(now()->startOfMinute());

    $queued = StudioSampleImport::factory()->create(['requested_at' => now()->subSeconds(301)]);
    $justQueued = StudioSampleImport::factory()->create(['requested_at' => now()->subSeconds(30)]);
    $reading = StudioSampleImport::factory()->reading(2)->create(['requested_at' => now()->subHour(), 'started_at' => now()->subHour()]);
    $review = StudioSampleImport::factory()->review()->create(['requested_at' => now()->subDay()]);

    // A piece read lately keeps a long import alive.
    $this->travel(400)->seconds();
    $reading->forceFill(['pieces_done' => 3])->save();

    expect($queued->fresh()->isStale(now()))->toBeTrue()
        ->and($queued->fresh()->isUnderway(now()))->toBeFalse()
        ->and($queued->fresh()->isDiscardable(now()))->toBeTrue()
        ->and($justQueued->fresh()->isStale(now()))->toBeTrue()
        ->and($reading->fresh()->isStale(now()))->toBeFalse()
        ->and($reading->fresh()->isUnderway(now()))->toBeTrue()
        ->and($reading->fresh()->isDiscardable(now()))->toBeFalse()
        ->and($review->fresh()->isStale(now()))->toBeFalse()
        ->and($review->fresh()->isDiscardable(now()))->toBeTrue();
});
