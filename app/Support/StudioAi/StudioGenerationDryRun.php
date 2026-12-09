<?php

namespace App\Support\StudioAi;

use App\Enums\StudioDiscussionGenerationError;
use App\Enums\StudioDiscussionGenerationMode;
use App\Enums\StudioImageAnalysisStatus;
use App\Enums\StudioThreadMood;
use App\Jobs\Studio\AnalyzeStudioPlanImageJob;
use App\Jobs\Studio\GenerateStudioDiscussionJob;
use App\Models\StudioPlan;
use App\Models\StudioPlanImageAnalysis;
use App\Queries\Studio\StudioSiteMemoryQuery;
use App\Support\Studio\StudioDiscussionValidationRules;

/**
 * Writes a plan's post and its thread as Generate post would — the post's
 * request from its media (StudioPostBriefs, StudioPostWriter), then the
 * thread for the first title it wrote (StudioThreadPlanner,
 * StudioThreadBriefs, StudioThreadComposer) — and keeps nothing: no
 * analysis, no options, no generation, no comment and no field of the plan
 * is written. What came back is handed over as a sample
 * (StudioGenerationSample) for `studio:generation:measure` to print and
 * count.
 *
 * The plan's own copy, its title set to the first option, and the analysis
 * the request wrote are held in memory only, for the thread's context
 * (StudioDiscussionContext). What the run wrote before — its titles and
 * comments, newest first — is put in front of what the site already says
 * (StudioSiteMemory::withNewer()), so the posts it writes later are held
 * against the earlier ones as the site would hold them once kept. Both requests are paid ones, sent as the jobs
 * send them; the thread is given the time the thread's job gives it.
 */
final class StudioGenerationDryRun
{
    /** Seconds the post's request is given at most: its job's, less what it keeps back for keeping the answer. */
    public const POST_SECONDS = 80.0 - AnalyzeStudioPlanImageJob::MARGIN_SECONDS;

    /** Seconds the thread is written in: the thread job's, less what it keeps back for keeping the result. */
    public const THREAD_SECONDS = 80.0 - GenerateStudioDiscussionJob::MARGIN_SECONDS;

    public function __construct(
        private readonly StudioSiteMemoryQuery $memory,
        private readonly StudioAnalysisImageReader $reader,
        private readonly StudioPostBriefs $postBriefs,
        private readonly StudioPostWriter $postWriter,
        private readonly StudioThreadPlanner $planner,
        private readonly StudioThreadBriefs $threadBriefs,
        private readonly StudioThreadComposer $composer,
    ) {}

    /**
     * @param  list<string>  $writtenTitles  the titles this run wrote before, newest first
     * @param  list<string>  $writtenComments  the comments this run wrote before, newest first
     */
    public function run(StudioPlan $plan, int $comments, ?StudioThreadMood $mood = null, array $writtenTitles = [], array $writtenComments = []): StudioGenerationSample
    {
        $language = $plan->language !== '' ? $plan->language : StudioLanguage::default();

        if ($plan->image_asset_id === null) {
            return new StudioGenerationSample((int) $plan->id, $language, postError: 'image_missing');
        }

        $memory = $this->memory->recall((int) $plan->id)->withNewer($writtenTitles, $writtenComments);

        try {
            $draft = $this->postWriter->write($this->postBriefs->for($plan, $this->reader->media((int) $plan->image_asset_id), $memory), self::POST_SECONDS);
        } catch (StudioImageAnalysisFailedException $exception) {
            return new StudioGenerationSample((int) $plan->id, $language, postCall: $exception->call, postError: $exception->error->value);
        }

        $post = fn (array $thread): StudioGenerationSample => new StudioGenerationSample(...[
            'planId' => (int) $plan->id,
            'language' => $language,
            'titles' => $draft->titles,
            'descriptions' => $draft->descriptions,
            'postCall' => $draft->call,
            ...$thread,
        ]);

        // In memory only: the plan as Generate post leaves it for its thread, and the analysis the request wrote.
        $written = clone $plan;
        $written->title = $draft->titles[0];
        $analysis = (new StudioPlanImageAnalysis)->forceFill([
            'studio_plan_id' => $plan->id,
            'source_image_asset_id' => $plan->image_asset_id,
            'status' => StudioImageAnalysisStatus::Completed,
            'result' => $draft->description->toArray(),
        ]);

        $latest = StudioDiscussionValidationRules::latestOffsetFor($plan->publication_mode, $plan->publish_at);
        $thread = $this->planner->whole($language, $draft->description, $comments, $mood, $plan->author_user_id !== null ? [$plan->author_user_id] : [], $latest);

        if ($thread['slots'] === []) {
            return $post(['mood' => $thread['mood']->value, 'threadError' => StudioDiscussionGenerationError::NoPersonas->value]);
        }

        // From here the thread's job's own time runs: its context and brief are made in it, as they are there.
        $threadStarted = hrtime(true);
        $context = StudioDiscussionContext::of($written, $analysis, array_map(fn (StudioThreadSlot $slot): int => $slot->personaUserId, $thread['slots']));

        if (! $context instanceof StudioDiscussionContext) {
            return $post(['mood' => $thread['mood']->value, 'threadError' => $context->value]);
        }

        // A publication's own photo: Content Studio's media, always of verified adults.
        $prompt = new StudioDiscussionPrompt(StudioDiscussionGenerationMode::FullDiscussion, $context, $thread['slots'], adultsConfirmed: true, latestOffsetSeconds: $latest);

        $brief = $this->threadBriefs->for($prompt, (int) $plan->id, $memory);
        $secondsLeft = self::THREAD_SECONDS - (hrtime(true) - $threadStarted) / 1e9;

        // As the job: no request with less time left than one needs.
        if ($secondsLeft < GenerateStudioDiscussionJob::LEAST_SECONDS_FOR_THE_REQUEST) {
            return $post(['mood' => $thread['mood']->value, 'threadError' => StudioDiscussionGenerationError::UnexpectedFailure->value]);
        }

        try {
            $result = $this->composer->compose($prompt, $brief, $secondsLeft);
        } catch (StudioDiscussionGenerationFailedException $exception) {
            return $post(['mood' => $thread['mood']->value, 'threadCall' => $exception->call, 'threadError' => $exception->error->value]);
        }

        return $post([
            'mood' => $thread['mood']->value,
            'comments' => array_map(fn (StudioThreadSlot $slot): array => [
                'key' => $slot->key,
                'reply_to' => $slot->replyTo,
                'persona_user_id' => $slot->personaUserId,
                'language' => $slot->language,
                'text' => $result->texts[$slot->key] ?? '',
                'flagged' => in_array($slot->key, $result->flagged, true),
                'offset_seconds' => $slot->offsetSeconds,
            ], $thread['slots']),
            // A thread of emoji alone is typed by the code: no request was sent, none is counted.
            'threadCall' => array_filter($thread['slots'], fn (StudioThreadSlot $slot): bool => ! $slot->emojiOnly) === [] ? null : $result->call,
        ]);
    }
}
