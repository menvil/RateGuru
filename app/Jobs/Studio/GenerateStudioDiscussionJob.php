<?php

namespace App\Jobs\Studio;

use App\Actions\Studio\CompleteStudioDiscussionGenerationAction;
use App\Actions\Studio\FailStudioDiscussionGenerationAction;
use App\Actions\Studio\StartStudioDiscussionGenerationAction;
use App\Enums\StudioDiscussionGenerationError;
use App\Models\StudioPlan;
use App\Models\StudioPlanImageAnalysis;
use App\Support\StudioAi\StudioDiscussionContext;
use App\Support\StudioAi\StudioDiscussionGenerationFailedException;
use App\Support\StudioAi\StudioDiscussionPrompt;
use App\Support\StudioAi\StudioThreadBriefs;
use App\Support\StudioAi\StudioThreadComposer;
use App\Support\StudioAi\StudioThreadWriter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Writes one thread generation's comments through StudioThreadComposer: one
 * request to OpenAI for the words of every slot but those of emoji alone,
 * and — only for the slots the code's checks turned down, and only while
 * this job has time left for it — one more.
 *
 * It carries only the generation's id and attempt id — no Persona, no
 * analysis, no discussion and no key — and its timings nest as the post's
 * request does: the provider's 70 s inside this job's 80 s, inside the Redis
 * queue's 90 s retry_after; the second request is given only what is left
 * of the job's time. Exactly once, at most: the job claims its generation
 * before anything else (StartStudioDiscussionGenerationAction), and only a
 * queued generation with that attempt id can be claimed, so a job delivered
 * twice sends nothing. It is never retried: a retry may be a second paid
 * call, and a worker that died after sending leaves the generation to be
 * asked for again only by an administrator.
 *
 * Once claimed it reads the plan as it is now and sends nothing unless the
 * plan is still a Draft whose post, photo, analysis, discussion and Personas
 * are the ones the generation was asked for (its hashes), and writing
 * threads is still configured; then it sends the slots the generation keeps
 * with the stored analysis — never the photo. No transaction is open while
 * it waits for the provider. What comes back is kept through
 * CompleteStudioDiscussionGenerationAction, which checks the plan again; a
 * failure ends the generation with its reason
 * (FailStudioDiscussionGenerationAction).
 */
final class GenerateStudioDiscussionJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 80;

    public bool $failOnTimeout = true;

    /** Seconds of the job's own time kept back for keeping what comes back. */
    public const MARGIN_SECONDS = 5;

    /** The least time the first request is sent with: less, and it is not paid for at all. */
    public const LEAST_SECONDS_FOR_THE_REQUEST = 15;

    public function __construct(
        public readonly int $generationId,
        public readonly string $attemptId,
    ) {}

    public function handle(
        StartStudioDiscussionGenerationAction $start,
        StudioThreadWriter $writer,
        StudioThreadBriefs $briefs,
        StudioThreadComposer $composer,
        CompleteStudioDiscussionGenerationAction $complete,
        FailStudioDiscussionGenerationAction $fail,
    ): void {
        $started = hrtime(true);
        $generation = $start->handle($this->generationId, $this->attemptId);

        if ($generation === null) {
            return;
        }

        $plan = StudioPlan::query()->find($generation->studio_plan_id);

        // Gone with its plan since the claim: nothing is left to fail.
        if ($plan === null) {
            return;
        }

        $context = $plan->isDraft()
            ? StudioDiscussionContext::of($plan, StudioPlanImageAnalysis::query()->where('studio_plan_id', $plan->id)->first(), $generation->persona_user_ids, $generation->postedAliases())
            : null;
        $prompt = $context instanceof StudioDiscussionContext ? StudioDiscussionPrompt::for($generation, $context, $plan) : null;

        $refusal = match (true) {
            ! $plan->isDraft() => StudioDiscussionGenerationError::PlanClosed,
            // A boost's post hidden, rejected or deleted since.
            $context === StudioDiscussionGenerationError::PostUnavailable => $context,
            ! $context instanceof StudioDiscussionContext, $prompt === null,
            ! $generation->isFor($context->imageAssetId, $context->analysisHash, $context->discussionHash, $context->personasHash) => StudioDiscussionGenerationError::StaleContext,
            ! $writer->isConfigured() => StudioDiscussionGenerationError::NotConfigured,
            default => null,
        };

        if ($refusal !== null) {
            $fail->handle($this->generationId, $this->attemptId, $refusal);

            return;
        }

        $brief = $briefs->for($prompt, (int) $plan->id);
        // What is left of this job's own time once the brief is made, a few seconds kept back for keeping the result.
        $secondsLeft = $this->timeout - self::MARGIN_SECONDS - (hrtime(true) - $started) / 1e9;

        if ($secondsLeft < self::LEAST_SECONDS_FOR_THE_REQUEST) {
            $fail->handle($this->generationId, $this->attemptId, StudioDiscussionGenerationError::UnexpectedFailure);

            return;
        }

        try {
            $result = $composer->compose($prompt, $brief, $secondsLeft);
        } catch (StudioDiscussionGenerationFailedException $exception) {
            $fail->handle($this->generationId, $this->attemptId, $exception->error, $exception->call);

            return;
        }

        $complete->handle($this->generationId, $this->attemptId, $result);
    }

    /**
     * The job ended without finishing — an exception, a timeout: its
     * generation fails, for a fixed reason, so nobody waits for it. Nothing the
     * exception said is kept.
     */
    public function failed(?Throwable $exception = null): void
    {
        app(FailStudioDiscussionGenerationAction::class)->handle($this->generationId, $this->attemptId, StudioDiscussionGenerationError::UnexpectedFailure);
    }
}
