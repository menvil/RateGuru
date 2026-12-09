<?php

namespace App\Queries\Studio;

use App\Actions\Studio\ApplyStudioDiscussionGenerationAction;
use App\Enums\StudioDiscussionGenerationError;
use App\Enums\StudioDiscussionGenerationMode;
use App\Enums\StudioDiscussionGenerationStatus;
use App\Models\StudioPlan;
use App\Models\StudioPlanDiscussionGeneration;
use App\Support\StudioAi\StudioDiscussionContext;
use Carbon\CarbonImmutable;

/**
 * What the editor's Post step says of a plan's thread, read here so the
 * step's components never reach the generations themselves
 * (docs/architecture/studio-plans.md, "The editor"): whether a whole thread
 * is on its way, ready to be taken in, out of date, or why the last one
 * wrote nothing; how many comments the discussion has; and whether the
 * thread taken in was written for other texts, or in another language, than
 * the post has now.
 */
final class StudioPlanThreadQuery
{
    public function __construct(private readonly ApplyStudioDiscussionGenerationAction $apply) {}

    /**
     * Where the plan's newest whole thread is: on its way; written and about
     * to be taken in; out of date — written for the post, photo or Personas
     * as they were before a save, a re-run analysis or a change of a
     * Persona, so the plan can no longer take it in and the paid thread
     * would be lost unseen; written to replace a discussion nobody had
     * changed, which somebody changed, voted on or kept as is meanwhile, so
     * the discussion was kept (`kept`); failed for another reason, or lost on
     * its way — which may be asked for again, nothing written; or taken in,
     * or none asked for. A thread written in a language the post no longer
     * has — ended as the post was written again in its own, or kept as
     * nothing — is no news of its own: what the discussion is says it.
     *
     * @return array{phase: 'writing'|'ready'|'stale'|'kept'|'failed'|'written'|'none', comments: int, error: string|null}
     */
    public function progress(StudioPlan $plan, CarbonImmutable $now): array
    {
        $last = StudioPlanDiscussionGeneration::query()
            ->where('studio_plan_id', $plan->id)
            ->where('mode', StudioDiscussionGenerationMode::FullDiscussion)
            ->latest('id')
            ->first();
        $comments = $plan->discussionNodes()->count();
        $state = fn (string $phase, ?string $error = null): array => ['phase' => $phase, 'comments' => $comments, 'error' => $error];
        $taken = fn (): array => $state($comments > 0 ? 'written' : 'none');

        if ($last === null || $last->applied_at !== null) {
            return $taken();
        }

        if ($last->isUnderway($now)) {
            return $state('writing');
        }

        $otherLanguage = $last->writtenInOtherLanguage($plan->language);

        if ($last->status === StudioDiscussionGenerationStatus::Completed) {
            return match (true) {
                $this->apply->fits($plan, $last) => $state('ready'),
                $otherLanguage => $taken(),
                ($last->parameters['while_untouched'] ?? false) === true && $comments > 0
                    && StudioPlanDiscussionGeneration::lastTreeTakenIn((int) $plan->id)?->untouchedIn($plan) !== true => $state('kept'),
                default => $state('stale'),
            };
        }

        if ($last->error_code === StudioDiscussionGenerationError::StaleContext && $otherLanguage) {
            return $taken();
        }

        // Waiting or running far longer than a live one could: its worker died, or none took it. Nothing was written.
        if ($last->status->isInProgress()) {
            return $state('failed', 'it did not finish, so no thread was written. It can be asked for again.');
        }

        $error = $last->error_code ?? StudioDiscussionGenerationError::UnexpectedFailure;

        return $error === StudioDiscussionGenerationError::StaleContext ? $state('stale') : $state('failed', $error->message());
    }

    /**
     * The thread a Draft's discussion was taken in as: whether there is one,
     * how many comments the discussion has, whether the whole tree taken in
     * last was written for other texts than the plan holds now, the
     * languages it stands for — the one it was written in, and the one it
     * was kept for since, as StudioPlanDiscussionGeneration::writtenInOtherLanguage()
     * reads them — the one it was written in when that is not the post's now
     * (`otherLanguage`), and whether the discussion is still that tree as it
     * was taken in (untouched()).
     *
     * @return array{has: bool, comments: int, staleTexts: bool, languages: list<string>, otherLanguage: string|null, untouched: bool}
     */
    public function takenIn(?StudioPlan $plan): array
    {
        $comments = $plan !== null && $plan->isDraft() ? $plan->discussionNodes()->count() : 0;
        $tree = $plan !== null && $comments > 0 ? StudioPlanDiscussionGeneration::lastTreeTakenIn((int) $plan->id) : null;
        // Written in one, and kept as is for another since (KeepStudioDiscussionAction): it stands for both.
        $languages = array_values(array_unique(array_filter(
            [$tree?->parameters['language'] ?? null, $tree?->parameters['kept_language'] ?? null],
            fn (mixed $language): bool => is_string($language) && $language !== '',
        )));

        return [
            'has' => $tree !== null,
            'comments' => $comments,
            'staleTexts' => $tree?->writtenForOtherTexts(StudioDiscussionContext::textFingerprint($plan?->title, $plan?->description)) ?? false,
            'languages' => $languages,
            'otherLanguage' => $plan !== null && $tree?->writtenInOtherLanguage($plan->language) === true ? (string) $tree->parameters['language'] : null,
            'untouched' => $plan !== null && $tree?->untouchedIn($plan) === true,
        ];
    }

    /**
     * Whether the plan's discussion is still the whole tree taken in last,
     * exactly as it was taken in — no comment written, edited, moved, written
     * again or deleted since, by hand or otherwise — with no vote prepared on
     * any of its comments, and never kept as is since (KeepStudioDiscussionAction):
     * work and word of the administrator's that a new thread would take away.
     * Only such a discussion is replaced unasked by the thread written again
     * in a language the post is given — asked when the thread is asked for,
     * and again when it is taken in (ApplyStudioDiscussionGenerationAction).
     * A tree taken in before the discussion it made was kept with it
     * (`taken_in_discussion`) cannot say, so it counts as changed.
     */
    public function untouched(StudioPlan $plan): bool
    {
        return StudioPlanDiscussionGeneration::lastTreeTakenIn((int) $plan->id)?->untouchedIn($plan) === true;
    }
}
