<?php

use App\Actions\Studio\CompleteStudioSampleImportPieceAction;
use App\Actions\Studio\StartStudioSampleImportPieceAction;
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
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Reading a file into the sample library, a part a job, one after another:
 * each job claims its import at its part, cuts the stored file again into
 * the same pieces, sends its own and keeps what comes back, pending, then
 * queues the next part; the last part read turns the import to Ready to
 * review and deletes the file. A part cut short or too slow is read in
 * halves, at most three times over; a part that fails otherwise ends the
 * whole import, keeping nothing; a job of a part not the import's current
 * one sends nothing; an import nothing moves on for long enough is stale.
 */
beforeEach(function () {
    Storage::fake('local');
    Queue::fake();
    Http::preventStrayRequests();
    configureStudioImageAnalysis();
    config(['content_studio.sample_library.piece_bytes' => 1000, 'content_studio.sample_library.text_piece_bytes' => 1000]);
    $this->admin = User::factory()->admin()->create();
});

/** A JSON list cut into three pieces at 1,000 bytes. */
function threePieceListing(): string
{
    return json_encode(array_map(fn (int $i): array => ['body' => str_repeat('c', 280).$i], range(1, 9)), JSON_THROW_ON_ERROR);
}

/** @return list<string> the parts queued for this import, in order */
function queuedParts(StudioSampleImport $import): array
{
    return Queue::pushed(ReadStudioSampleImportPieceJob::class, fn (ReadStudioSampleImportPieceJob $job): bool => $job->importId === $import->id)
        ->map(fn (ReadStudioSampleImportPieceJob $job): string => $job->part)
        ->values()
        ->all();
}

it('never runs past the queue’s window, and is never retried', function () {
    $job = new ReadStudioSampleImportPieceJob(1, 'attempt', '0');

    expect($job->tries)->toBe(1)
        ->and($job->timeout)->toBeLessThanOrEqual(80)
        ->and($job->failOnTimeout)->toBeTrue()
        ->and((float) config('content_studio.sample_library.timeout'))->toBeLessThan((float) $job->timeout);
});

it('queues only the first part, carrying only the import, its attempt and the part', function () {
    $import = requestStudioSampleImport($this->admin, 'comments.json', threePieceListing());

    expect($import->status)->toBe(StudioSampleImportStatus::Queued)
        ->and($import->pieces_total)->toBe(3)
        ->and($import->pieces_done)->toBe(0)
        ->and($import->piece_bytes)->toBe(1000)
        ->and($import->current_part)->toBe('0')
        ->and($import->file_path)->toStartWith('studio-samples/')
        ->and(queuedParts($import))->toBe(['0']);

    Storage::disk('local')->assertExists($import->file_path);
    Queue::assertPushed(ReadStudioSampleImportPieceJob::class, fn (ReadStudioSampleImportPieceJob $job): bool => $job->attemptId === $import->attempt_id);
});

it('reads the parts one after another, each queueing the next, and turns the import to review with the last, the file deleted', function () {
    Http::fake(['api.openai.com/*' => Http::sequence()
        ->push(studioSamplesBody([answeredSample('first 😍'), answeredSample('second')], ['usage' => ['input_tokens' => 100, 'output_tokens' => 10, 'total_tokens' => 110]]))
        ->push(studioSamplesBody([answeredSample('third', 'title')], ['id' => 'resp_second', 'usage' => ['input_tokens' => 200, 'output_tokens' => 20, 'total_tokens' => 220]]))
        ->push(studioSamplesBody([], ['id' => 'resp_last', 'usage' => ['input_tokens' => 300, 'output_tokens' => 0, 'total_tokens' => 300]]))]);
    $import = requestStudioSampleImport($this->admin, 'comments.json', threePieceListing());
    $path = $import->file_path;

    runStudioSampleImportPieceJob($import, '0');
    $reading = $import->fresh();

    expect($reading->status)->toBe(StudioSampleImportStatus::Reading)
        ->and($reading->started_at)->not->toBeNull()
        ->and($reading->current_part)->toBe('1')
        ->and($reading->pieces_done)->toBe(1)
        ->and($reading->found_count)->toBe(2)
        ->and(queuedParts($import))->toBe(['0', '1']);
    Storage::disk('local')->assertExists($path);

    // Delivered twice: the part is read already, so nothing is sent again.
    runStudioSampleImportPieceJob($import, '0');
    Http::assertSentCount(1);

    runStudioSampleImportPieceJob($import, '1');
    runStudioSampleImportPieceJob($import, '2');
    $read = $import->fresh();

    expect($read->status)->toBe(StudioSampleImportStatus::Review)
        ->and($read->current_part)->toBeNull()
        ->and($read->pieces_done)->toBe(3)
        ->and($read->found_count)->toBe(3)
        ->and($read->finished_at)->not->toBeNull()
        ->and($read->file_path)->toBeNull()
        ->and($read->request_id)->toBe('resp_last')
        ->and($read->input_tokens)->toBe(600)
        ->and($read->output_tokens)->toBe(30)
        ->and($read->total_tokens)->toBe(630)
        ->and(queuedParts($import))->toBe(['0', '1', '2']);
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

it('claims a part only when it is the import’s part to read now', function () {
    Http::fake();
    $import = requestStudioSampleImport($this->admin, 'comments.json', threePieceListing());

    runStudioSampleImportPieceJob($import, '1');
    runStudioSampleImportPieceJob($import, '0.1');

    Http::assertNothingSent();
    expect($import->fresh()->status)->toBe(StudioSampleImportStatus::Queued);
});

it('links a reply to the sample it answers in the same part, listed before it or after, writing each link with its reply', function () {
    Http::fake(['api.openai.com/*' => Http::response(studioSamplesBody([
        answeredSample('the reply listed first', 'reply', ['reply_to' => 2]),
        answeredSample('the comment', 'comment'),
        answeredSample('another comment', 'comment'),
        answeredSample('a reply listed after', 'reply', ['reply_to' => 1]),
    ]))]);
    $import = requestStudioSampleImport($this->admin, 'thread.txt', 'a thread');
    DB::enableQueryLog();

    runStudioSampleImportPieceJob($import);

    $samples = StudioSample::query()->where('studio_sample_import_id', $import->id)->get()->keyBy('text');

    expect($samples['the reply listed first']->reply_to_sample_id)->toBe($samples['another comment']->id)
        ->and($samples['a reply listed after']->reply_to_sample_id)->toBe($samples['the comment']->id)
        ->and($samples['the comment']->reply_to_sample_id)->toBeNull()
        // The sample answered is written first, so no link is written afterwards.
        ->and($samples['another comment']->id)->toBeLessThan($samples['the reply listed first']->id)
        ->and(collect(DB::getQueryLog())->filter(fn (array $query): bool => str_starts_with(strtolower($query['query']), 'update "studio_samples"') || str_starts_with(strtolower($query['query']), 'update `studio_samples`')))->toBeEmpty();
});

it('reads a part cut short in halves, then goes on to the next piece', function () {
    Http::fake(['api.openai.com/*' => Http::sequence()
        ->push(studioSamplesBody([], ['status' => 'incomplete', 'usage' => ['input_tokens' => 500, 'output_tokens' => 16000, 'total_tokens' => 16500]]))
        ->push(studioSamplesBody([answeredSample('from the first half')]))
        ->push(studioSamplesBody([answeredSample('from the second half')]))]);
    $import = requestStudioSampleImport($this->admin, 'comments.json', threePieceListing());

    runStudioSampleImportPieceJob($import, '0');

    expect($import->fresh()->status)->toBe(StudioSampleImportStatus::Reading)
        ->and($import->fresh()->current_part)->toBe('0.0')
        ->and($import->fresh()->pieces_done)->toBe(0)
        ->and($import->fresh()->total_tokens)->toBe(16500)
        ->and(queuedParts($import))->toBe(['0', '0.0']);

    runStudioSampleImportPieceJob($import, '0.0');
    expect($import->fresh()->current_part)->toBe('0.1')
        ->and($import->fresh()->pieces_done)->toBe(0);

    runStudioSampleImportPieceJob($import, '0.1');
    expect($import->fresh()->current_part)->toBe('1')
        ->and($import->fresh()->pieces_done)->toBe(1)
        ->and($import->fresh()->found_count)->toBe(2)
        ->and(queuedParts($import))->toBe(['0', '0.0', '0.1', '1']);

    // The halves are the piece's items, each sent whole, and nothing else.
    $sent = Http::recorded()->map(fn (array $call): string => $call[0]->data()['input'][0]['content'][1]['text'])->all();

    expect(json_decode($sent[1], true))->toHaveCount(1)
        ->and(json_decode($sent[2], true))->toHaveCount(2)
        ->and([...json_decode($sent[1], true), ...json_decode($sent[2], true)])->toBe(json_decode($sent[0], true));
});

it('reads a part too slow to answer in halves too', function () {
    Http::fake(fn () => throw new ConnectException('cURL error 28: Operation timed out', new PsrRequest('POST', 'https://api.openai.com/v1/responses')));
    $import = requestStudioSampleImport($this->admin, 'comments.json', threePieceListing());

    runStudioSampleImportPieceJob($import, '0');

    expect($import->fresh()->status)->toBe(StudioSampleImportStatus::Reading)
        ->and($import->fresh()->current_part)->toBe('0.0');
});

it('fails the import as too dense once a part was halved three times, or cannot be halved at all', function (string $name, Closure $bytes, string $part) {
    Http::fake(['api.openai.com/*' => Http::response(studioSamplesBody([], ['status' => 'incomplete']))]);
    $import = requestStudioSampleImport($this->admin, $name, $bytes());
    $import->forceFill(['status' => StudioSampleImportStatus::Reading, 'current_part' => $part])->save();

    runStudioSampleImportPieceJob($import, $part);

    expect($import->fresh()->status)->toBe(StudioSampleImportStatus::Failed)
        ->and($import->fresh()->error_code)->toBe(StudioSampleImportError::PartTooDense)
        ->and(StudioSampleImportError::PartTooDense->message())->toContain('Split the file')
        ->and(queuedParts($import))->toBe(['0']);
})->with([
    'halved three times' => ['notes.txt', fn (): string => implode("\n", array_map(fn (int $i): string => "comment number {$i} ".str_repeat('x', 30), range(1, 20))), '0.1.0.1'],
    'a screenshot' => ['shot.jpg', fn (): string => jpegMarkerBytes(), '0'],
]);

it('ends the whole import when a part fails otherwise, keeping nothing of it and deleting the file', function () {
    Http::fake(['api.openai.com/*' => Http::sequence()
        ->push(studioSamplesBody([answeredSample('kept for now')]))
        ->push(['error' => ['message' => 'slow down']], 429, ['x-request-id' => 'req_limited'])]);
    $import = requestStudioSampleImport($this->admin, 'comments.json', threePieceListing());
    $path = $import->file_path;

    runStudioSampleImportPieceJob($import, '0');
    runStudioSampleImportPieceJob($import, '1');

    $failed = $import->fresh();

    expect($failed->status)->toBe(StudioSampleImportStatus::Failed)
        ->and($failed->error_code)->toBe(StudioSampleImportError::RateLimited)
        ->and($failed->request_id)->toBe('req_limited')
        ->and($failed->file_path)->toBeNull()
        ->and($failed->current_part)->toBeNull()
        ->and($failed->finished_at)->not->toBeNull()
        ->and(StudioSample::query()->where('studio_sample_import_id', $import->id)->exists())->toBeFalse()
        ->and(queuedParts($import))->toBe(['0', '1']);
    Storage::disk('local')->assertMissing($path);
});

it('sends nothing for an import no longer being read, or gone, and says it skipped the part', function (Closure $change) {
    Http::fake();
    Log::spy();
    $import = requestStudioSampleImport($this->admin, 'notes.txt', 'some text');
    $queuedAs = $import->attempt_id;

    $change($import);
    app()->call([new ReadStudioSampleImportPieceJob($import->id, $queuedAs, '0'), 'handle']);

    Http::assertNothingSent();
    Log::shouldHaveReceived('info')->withArgs(fn (string $event): bool => $event === 'studio.sample_import.piece_skipped');
    Log::shouldNotHaveReceived('info', ['studio.sample_import.discarded', Mockery::any()]);
})->with([
    'discarded' => [fn (StudioSampleImport $import) => $import->forceFill(['status' => StudioSampleImportStatus::Discarded, 'current_part' => null])->save()],
    'failed' => [fn (StudioSampleImport $import) => $import->forceFill(['status' => StudioSampleImportStatus::Failed])->save()],
    'another attempt' => [fn (StudioSampleImport $import) => $import->forceFill(['attempt_id' => (string) Str::uuid()])->save()],
    'deleted' => [fn (StudioSampleImport $import) => $import->delete()],
]);

it('keeps nothing a part read after its import was discarded, and queues nothing after it', function () {
    Log::spy();
    $import = StudioSampleImport::factory()->reading()->create(['pieces_total' => 2]);
    $result = new StudioSampleReadResult([], new StudioSampleReadCall('gpt', 10, 'resp_late', 200, 100, 10, 110));
    $import->forceFill(['status' => StudioSampleImportStatus::Discarded])->save();

    expect(app(CompleteStudioSampleImportPieceAction::class)->handle($import->id, $import->attempt_id, '0', $result))->toBeFalse()
        ->and($import->fresh()->pieces_done)->toBe(0)
        ->and($import->fresh()->total_tokens)->toBeNull();
    Queue::assertNothingPushed();
    // The tokens it spent are only in the log.
    Log::shouldHaveReceived('info')->withArgs(fn (string $event, array $context): bool => $event === 'studio.sample_import.piece_skipped' && $context['total_tokens'] === 110);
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

    (new ReadStudioSampleImportPieceJob($import->id, $import->attempt_id, '0'))->failed(new RuntimeException('secret trace'));

    expect($import->fresh()->status)->toBe(StudioSampleImportStatus::Failed)
        ->and($import->fresh()->error_code)->toBe(StudioSampleImportError::UnexpectedFailure);
});

it('counts a later part’s claim as progress, so a part reached after a long wait on the queue is not stalled', function () {
    config(['content_studio.sample_library.stale_after_seconds' => 300]);
    Http::fake(['api.openai.com/*' => Http::response(studioSamplesBody([]))]);
    $import = requestStudioSampleImport($this->admin, 'comments.json', threePieceListing());
    runStudioSampleImportPieceJob($import, '0');
    $startedAt = $import->fresh()->started_at;

    // The next part waited 299 s behind other work; claimed now, it is read for up to 70 s more.
    $this->travel(299)->seconds();
    $claimed = app(StartStudioSampleImportPieceAction::class)->handle($import->id, $import->attempt_id, '1');
    $this->travel(60)->seconds();

    expect($claimed)->not->toBeNull()
        ->and($import->fresh()->isStale(now()))->toBeFalse()
        ->and($import->fresh()->started_at->equalTo($startedAt))->toBeTrue();

    // Nothing claimed or read since: past the window it is stalled.
    $this->travel(300)->seconds();
    expect($import->fresh()->isStale(now()))->toBeTrue();
});

it('takes an import nothing has moved on for longer than any part could as stale, measured from its last progress', function () {
    config(['content_studio.sample_library.stale_after_seconds' => 300]);
    $this->travelTo(now()->startOfMinute());

    $queued = StudioSampleImport::factory()->create(['requested_at' => now()->subSeconds(301)]);
    $reading = StudioSampleImport::factory()->reading(2)->create(['pieces_total' => 9, 'requested_at' => now()->subHour(), 'started_at' => now()->subHour()]);
    $review = StudioSampleImport::factory()->review()->create(['requested_at' => now()->subDay()]);

    // A part read lately keeps a long import — waiting behind a long queue — alive.
    $this->travel(400)->seconds();
    $reading->forceFill(['pieces_done' => 3, 'current_part' => '3'])->save();

    expect($queued->fresh()->isStale(now()))->toBeTrue()
        ->and($queued->fresh()->isUnderway(now()))->toBeFalse()
        ->and($reading->fresh()->isStale(now()))->toBeFalse()
        ->and($reading->fresh()->isUnderway(now()))->toBeTrue()
        ->and($review->fresh()->isStale(now()))->toBeFalse();
});
