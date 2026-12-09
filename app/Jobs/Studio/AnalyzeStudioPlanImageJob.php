<?php

namespace App\Jobs\Studio;

use App\Actions\Studio\CompleteStudioImageAnalysisAction;
use App\Actions\Studio\FailStudioImageAnalysisAction;
use App\Actions\Studio\StartStudioImageAnalysisAction;
use App\Enums\StudioImageAnalysisError;
use App\Models\StudioPlan;
use App\Support\StudioAi\StudioAnalysisImageReader;
use App\Support\StudioAi\StudioClock;
use App\Support\StudioAi\StudioImageAnalysisFailedException;
use App\Support\StudioAi\StudioPostBriefs;
use App\Support\StudioAi\StudioPostWriter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Writes one attempt's post from its photo — or a video's frames: one
 * request to OpenAI, at most, through StudioPostWriter — the analysis of the
 * media and the post's title and description options, on the slots
 * StudioPostBriefs makes from the sample library, in the plan's language.
 *
 * It carries only the analysis row's id and the attempt id — no model, no
 * image and no key. The timings nest, as Translation AI's jobs' do:
 *
 *   a clip's frames             5 s   in all (StudioAnalysisFrameReader)
 *   provider request timeout   70 s   at most
 *   this job's timeout         80 s   its own, ahead of the worker's
 *   Redis queue retry_after    90 s
 *   queue worker timeout      120 s
 *
 * so the job is stopped well before Redis would hand it to another worker as
 * if it had been lost. Exactly once, at most: the job claims its attempt
 * before anything else (StartStudioImageAnalysisAction), and only a queued
 * attempt with that id can be claimed, so a job delivered twice — or one of
 * an attempt replaced since — sends nothing. It is never retried: a retry
 * may be a second paid call, and trying again is the administrator's choice.
 *
 * Once claimed it checks, on the plan as it is now, that the plan is still a
 * Draft whose photo is the one the attempt is for, and that analysis is still
 * configured; then it reads the photo — a video's or a GIF's frames, within
 * their own budget, its poster when they cannot be taken
 * (StudioAnalysisImageReader::media()) — makes the brief and sends them. One
 * monotonic clock (StudioClock) counts it all from the job's start: whatever
 * the claim, the frames and the brief took, the request is given what is
 * left of the job's time,
 * MARGIN_SECONDS kept back for keeping its answer — the configured 70 s at
 * most — and is not sent at all with less than
 * LEAST_SECONDS_FOR_THE_REQUEST. No transaction is open while it waits for
 * the provider. What comes back is kept through
 * CompleteStudioImageAnalysisAction, which checks the plan again; a failure
 * ends the attempt with its reason (FailStudioImageAnalysisAction).
 */
final class AnalyzeStudioPlanImageJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 80;

    public bool $failOnTimeout = true;

    /** Seconds of the job's own time kept back for keeping what comes back. */
    public const MARGIN_SECONDS = 5;

    /** The least time the request is sent with: less, and it is not paid for at all. */
    public const LEAST_SECONDS_FOR_THE_REQUEST = 15;

    public function __construct(
        public readonly int $analysisId,
        public readonly string $attemptId,
    ) {}

    public function handle(
        StartStudioImageAnalysisAction $start,
        StudioAnalysisImageReader $reader,
        StudioPostBriefs $briefs,
        StudioPostWriter $writer,
        CompleteStudioImageAnalysisAction $complete,
        FailStudioImageAnalysisAction $fail,
        StudioClock $clock,
    ): void {
        // The clock the frames' budget reads too (StudioAnalysisFrameReader),
        // so the job and the frames count the same seconds.
        $started = $clock->seconds();
        $analysis = $start->handle($this->analysisId, $this->attemptId);

        if ($analysis === null) {
            return;
        }

        $plan = StudioPlan::query()->find($analysis->studio_plan_id);

        // Gone with its plan since the claim: nothing is left to fail.
        if ($plan === null) {
            return;
        }

        $refusal = match (true) {
            ! $plan->isDraft() => StudioImageAnalysisError::PlanClosed,
            ! $analysis->isFor($plan->analysedImageAssetId()) => StudioImageAnalysisError::StaleImage,
            ! $writer->isConfigured() => StudioImageAnalysisError::NotConfigured,
            default => null,
        };

        if ($refusal !== null) {
            $fail->handle($this->analysisId, $this->attemptId, $refusal);

            return;
        }

        try {
            $brief = $briefs->for($plan, $reader->media($analysis->source_image_asset_id));
            // What is left of this job's own time once the photo or the frames are read and the brief made.
            $secondsLeft = $this->timeout - self::MARGIN_SECONDS - ($clock->seconds() - $started);

            if ($secondsLeft < self::LEAST_SECONDS_FOR_THE_REQUEST) {
                $fail->handle($this->analysisId, $this->attemptId, StudioImageAnalysisError::UnexpectedFailure);

                return;
            }

            $draft = $writer->write($brief, $secondsLeft);
        } catch (StudioImageAnalysisFailedException $exception) {
            $fail->handle($this->analysisId, $this->attemptId, $exception->error, $exception->call);

            return;
        }

        $complete->handle($this->analysisId, $this->attemptId, $draft);
    }

    /**
     * The job ended without finishing — an exception, a timeout: its attempt
     * fails, for a fixed reason, so the editor never waits for it. Nothing the
     * exception said is kept.
     */
    public function failed(?Throwable $exception = null): void
    {
        app(FailStudioImageAnalysisAction::class)->handle($this->analysisId, $this->attemptId, StudioImageAnalysisError::UnexpectedFailure);
    }
}
