<?php

namespace App\Actions\Studio;

use App\Actions\Studio\Concerns\LocksStudioPlanDraft;
use App\Data\Studio\StudioDiscussionGenerationData;
use App\Data\Studio\StudioPlanData;
use App\Enums\StudioDiscussionGenerationError;
use App\Enums\StudioDiscussionGenerationMode;
use App\Enums\StudioDiscussionGenerationStatus;
use App\Enums\StudioPlanPublicationMode;
use App\Enums\StudioThreadMood;
use App\Enums\UserStatus;
use App\Exceptions\Studio\CannotManageStudioPlanException;
use App\Exceptions\Studio\CannotRequestStudioDiscussionGenerationException;
use App\Jobs\Studio\GenerateStudioDiscussionJob;
use App\Models\Post;
use App\Models\StudioDiscussionNode;
use App\Models\StudioPlan;
use App\Models\StudioPlanDiscussionGeneration;
use App\Models\StudioPlanImageAnalysis;
use App\Models\User;
use App\Support\Observability\DomainLogger;
use App\Support\Studio\StudioBoostThread;
use App\Support\Studio\StudioDiscussionValidationRules;
use App\Support\StudioAi\StudioDiscussionContext;
use App\Support\StudioAi\StudioPostTextContext;
use App\Support\StudioAi\StudioThreadPlanner;
use App\Support\StudioAi\StudioThreadSlot;
use App\Support\StudioAi\StudioThreadWriter;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * An administrator asks for a thread to be written
 * (docs/architecture/studio-plans.md, "Discussion generation") — a whole one of as many
 * comments as asked for, in a mood pinned or drawn, or one comment of the
 * plan's discussion again. Nothing is sent from here: the code decides the
 * thread first (StudioThreadPlanner) — its slots from the sample library,
 * the Persona of each by its language, and when each comes; a comment
 * written again keeps its slot when the thread it came from had one — and a
 * generation is queued with them; GenerateStudioDiscussionJob makes the
 * request after the commit. Nothing of the plan is changed — not its
 * discussion, not its version — so asking never stands in the way of a save.
 *
 * In one transaction, in the project's locking order: the administrator's
 * and every Persona's `users` rows in ascending id order — the Personas the
 * thread was given, or the author of the comment written again, decided
 * before any lock — then the plan, still a Draft at the version the editor
 * was drawn from, then its photo analysis, then its generations on their
 * way. On the locked rows everything is asked again: the administrator may
 * still manage plans; every Persona is still one and not deleted — and,
 * for a new thread, still active; the comment is still in the plan's
 * discussion at the level asked; the post has a finished analysis of its
 * photo, the very one the thread was decided on, and a final title to write
 * from (StudioDiscussionContext). What it is written from is kept as hashes,
 * so a proposal is used only while the plan still has the same; a whole one
 * also keeps the fingerprint of the post's final title and description, so
 * the editor can say once a thread taken in was written for earlier texts.
 *
 * A boost's thread is written for the post it comments on, beside the
 * comments already under it (StudioBoostThread): the names it gives them are
 * kept with the generation (`anchors`, ids and names only), so the request,
 * its answer and its taking in name the same comments; a slot answering one
 * the post no longer shows refuses the request as a plan changed. For a
 * member's post, the administrator's word that everyone shown is an adult —
 * given or not, for this request alone — is kept (`adults_confirmed`,
 * `adults_basis`: `admin_checked`, `not_checked`) and logged; a comment
 * written again takes the word its tree was written with (`kept_from_tree`).
 * Any other plan is about Content Studio's own media, always of verified
 * adults: nothing is asked, no word is kept, and the basis says so
 * (`studio_media`).
 *
 * A paid request is never asked for twice by accident: while a generation of
 * the plan is waiting or running, asking again — a double click, a second tab
 * or a second administrator, for whatever operation — starts nothing and
 * returns that one; so does the plan's last generation once it has finished
 * with a proposal not taken in yet that the plan could still take in
 * (ApplyStudioDiscussionGenerationAction::fits()). Whoever asked reads what it
 * writes from the generation returned, never from what was asked. One that has
 * been on its way for longer than any live one could (isStale()) is ended as
 * lost, and the new one takes its place; a proposal the plan can no longer take
 * in — its context changed, taken in already — stays as history and stands in
 * the way of nothing.
 */
final class RequestStudioDiscussionGenerationAction
{
    use LocksStudioPlanDraft;

    public function __construct(
        private readonly StudioThreadWriter $writer,
        private readonly StudioThreadPlanner $planner,
        private readonly FailStudioDiscussionGenerationAction $fail,
        private readonly ApplyStudioDiscussionGenerationAction $apply,
        private readonly DomainLogger $logger,
    ) {}

    /**
     * @return StudioPlanDiscussionGeneration the generation queued now, or the one already on its way, or the finished one still to be taken in — whatever its operation
     *
     * @throws CannotManageStudioPlanException when the administrator may not, or the plan is gone, past its Draft or changed meanwhile
     * @throws CannotRequestStudioDiscussionGenerationException when generation is not configured, or the post, the Personas or the comment cannot be written from
     * @throws ValidationException keyed as the request's fields, for a count out of bounds
     */
    public function handle(User $admin, StudioPlan $plan, StudioDiscussionGenerationData $data): StudioPlanDiscussionGeneration
    {
        try {
            if (! $admin->can('manage-studio-plans')) {
                throw CannotManageStudioPlanException::becauseUserIsNotAllowed();
            }

            if (! $this->writer->isConfigured()) {
                throw new CannotRequestStudioDiscussionGenerationException(StudioDiscussionGenerationError::NotConfigured);
            }

            $this->validate($data);

            // Decided before any lock, so the Personas' rows are locked before the plan's.
            ['slots' => $slots, 'mood' => $mood, 'analysis' => $analysisHash, 'aliases' => $aliases, 'adults' => $adults] = $this->decide($plan, $data);
            $personaIds = array_values(array_unique(array_map(fn (StudioThreadSlot $slot): int => $slot->personaUserId, $slots)));
            sort($personaIds);
            $now = CarbonImmutable::now();

            /** @var array{0: StudioPlanDiscussionGeneration, 1: bool, 2: list<array{0: int, 1: int, 2: string}>} $outcome */
            $outcome = DB::transaction(fn (): array => $this->queue($admin, $plan, $data, $slots, $mood, $analysisHash, $personaIds, $now, $aliases, $adults));
        } catch (CannotManageStudioPlanException|CannotRequestStudioDiscussionGenerationException|ValidationException $refusal) {
            $this->logger->warning('studio.discussion_generation.rejected', [
                'studio_plan_id' => $plan->getKey(),
                'admin_id' => $admin->getKey(),
                'mode' => $data->mode->value,
                'target_node_id' => $data->targetNodeId,
                'error_code' => self::refusalCode($refusal),
            ]);

            throw $refusal;
        }

        [$generation, $queued, $lost] = $outcome;

        foreach ($lost as [$planId, $generationId, $attemptId]) {
            $this->logger->warning('studio.discussion_generation.failed', [
                'studio_plan_id' => $planId,
                'generation_id' => $generationId,
                'attempt_id' => $attemptId,
                'status' => StudioDiscussionGenerationStatus::Failed->value,
                'error_code' => StudioDiscussionGenerationError::UnexpectedFailure->value,
                'reason' => 'lost',
            ]);
        }

        if (! $queued) {
            return $generation;
        }

        $this->logger->info('studio.discussion_generation.requested', [
            'studio_plan_id' => $generation->studio_plan_id,
            'generation_id' => $generation->id,
            'attempt_id' => $generation->attempt_id,
            'admin_id' => $admin->getKey(),
            'mode' => $generation->mode->value,
            'target_node_id' => $generation->target_node_id,
            'comments' => count($slots),
            'mood' => $mood?->value,
            'personas' => count($generation->persona_user_ids),
            'status' => $generation->status->value,
            'kind' => $generation->parameters['kind'] ?? 'publication',
            'target_post_id' => $generation->parameters['target_post_id'] ?? null,
            'posted_comments' => $aliases !== null ? count($aliases) : null,
            'adults_confirmed' => $adults[0],
            'adults_basis' => $adults[1],
        ]);

        try {
            GenerateStudioDiscussionJob::dispatch($generation->id, $generation->attempt_id)->afterCommit();
        } catch (Throwable $exception) {
            report($exception);

            // The queue could not take the job — or, run inline, it failed and
            // has already said so. Either way the generation ends here, and
            // asking again is the administrator's choice.
            $this->fail->handle($generation->id, $generation->attempt_id, StudioDiscussionGenerationError::UnexpectedFailure);
        }

        return $generation->refresh();
    }

    /**
     * The thread as the code decides it on the plan as it is now, unlocked:
     * its slots with their Personas and times, its mood, and the hash of the
     * analysis it was decided on — which the locked plan must still have.
     *
     * @return array{slots: list<StudioThreadSlot>, mood: StudioThreadMood|null, analysis: string, aliases: array<int, string>|null, adults: array{0: bool|null, 1: string}}
     */
    private function decide(StudioPlan $plan, StudioDiscussionGenerationData $data): array
    {
        $current = StudioPlan::query()->whereKey($plan->getKey())->first() ?? throw CannotManageStudioPlanException::becausePlanIsGone();
        $post = $current->isBoost() && $current->target_post_id !== null ? Post::query()->find($current->target_post_id) : null;

        if ($current->isBoost() && ($post === null || ! $post->canReceiveComments())) {
            throw new CannotRequestStudioDiscussionGenerationException(StudioDiscussionGenerationError::PostUnavailable);
        }

        $photo = StudioPostTextContext::of($current->analysedImageAssetId(), StudioPlanImageAnalysis::query()->where('studio_plan_id', $current->id)->first());

        if ($photo === null || ! $photo->complete) {
            throw new CannotRequestStudioDiscussionGenerationException(StudioDiscussionGenerationError::AnalysisMissing);
        }

        if ($post === null && StudioPlanData::normalizedText($current->title) === null) {
            throw new CannotRequestStudioDiscussionGenerationException(StudioDiscussionGenerationError::IncompletePost);
        }

        $language = $current->language;
        $posted = $post !== null ? StudioBoostThread::forPlan($post, $current) : null;
        $member = $current->targetsMemberPost();
        // The administrator's word about a member's post counts for this request alone; Content Studio's own media are always of verified adults.
        $adults = match (true) {
            ! $member => [null, 'studio_media'],
            // A comment written again is written as the tree it belongs to was, whatever the page says.
            $data->mode->isTargeted() => self::adultsOfTree((int) $current->id),
            default => [$data->adultsConfirmed === true, $data->adultsConfirmed === true ? 'admin_checked' : 'not_checked'],
        };
        // What the planner may draw: for Content Studio's own media always, for a member's post only on a yes.
        $verified = ! $member || $adults[0] === true;
        $decided = ['aliases' => $posted?->aliases(), 'adults' => $adults];

        if (! $data->mode->isTargeted() && $post !== null) {
            $thread = $this->planner->boost(
                $language,
                $photo->description,
                $data->commentCount,
                $data->mood,
                // The post's author, and every Persona that commented on it or is still to in another plan.
                array_values(array_unique(array_filter([(int) $post->user_id, ...$posted->personasTakingPart($current->id)]))),
                $posted,
                $current->publication_mode === StudioPlanPublicationMode::AtDate && $current->publish_at !== null ? $current->publish_at->utc() : CarbonImmutable::now('UTC'),
                StudioDiscussionValidationRules::latestOffsetFor($current->publication_mode, $current->publish_at),
                // Content Studio's own post always; a member's post on the administrator's answer for this request.
                $verified,
                // A Persona that wrote a comment on the post may still answer in its branch.
                $posted->personasAnsweringInOwnBranch($current->id),
            );

            if ($thread['slots'] === []) {
                throw new CannotRequestStudioDiscussionGenerationException(StudioDiscussionGenerationError::NoPersonas);
            }

            return ['slots' => $thread['slots'], 'mood' => $thread['mood'], 'analysis' => $photo->analysisHash, ...$decided];
        }

        if (! $data->mode->isTargeted()) {
            $thread = $this->planner->whole(
                $language,
                $photo->description,
                $data->commentCount,
                $data->mood,
                $current->author_user_id !== null ? [$current->author_user_id] : [],
                StudioDiscussionValidationRules::latestOffsetFor($current->publication_mode, $current->publish_at),
            );

            if ($thread['slots'] === []) {
                throw new CannotRequestStudioDiscussionGenerationException(StudioDiscussionGenerationError::NoPersonas);
            }

            return ['slots' => $thread['slots'], 'mood' => $thread['mood'], 'analysis' => $photo->analysisHash, ...$decided];
        }

        $scope = StudioDiscussionContext::scopeOf($current, $data->mode, $data->targetNodeId);
        $node = $scope !== null ? StudioDiscussionNode::query()->where('studio_plan_id', $current->id)->find($scope[0]) : null;

        if ($node === null) {
            throw new CannotRequestStudioDiscussionGenerationException(StudioDiscussionGenerationError::InvalidTarget);
        }

        $parent = $node->parent_id !== null ? StudioDiscussionNode::query()->where('studio_plan_id', $current->id)->find($node->parent_id) : null;
        $labels = StudioDiscussionContext::labelsOf($current);
        // A boost's reply to a comment already under the post answers it by the name the request gives it.
        $answered = $node->reply_to_comment_id !== null ? $posted?->comment($node->reply_to_comment_id) : null;

        if ($node->reply_to_comment_id !== null && $answered === null) {
            throw new CannotRequestStudioDiscussionGenerationException(StudioDiscussionGenerationError::InvalidTarget);
        }

        return [
            'slots' => [$this->planner->again(
                (int) $current->id,
                $language,
                $photo->description,
                $node->persona_user_id,
                $parent !== null ? ($labels[$parent->id] ?? null) : $answered['alias'] ?? null,
                $node->offset_seconds,
                $verified,
                $answered['language'] ?? null,
            )],
            'mood' => null,
            'analysis' => $photo->analysisHash,
            ...$decided,
        ];
    }

    /**
     * The administrator's answer the whole tree taken in last was written
     * with, kept for a comment of it written again (`kept_from_tree`); none
     * checked without one.
     *
     * @return array{0: bool, 1: string}
     */
    private static function adultsOfTree(int $planId): array
    {
        $tree = StudioPlanDiscussionGeneration::lastTreeTakenIn($planId);

        return $tree !== null ? [$tree->adultsConfirmed() === true, 'kept_from_tree'] : [false, 'not_checked'];
    }

    /**
     * @param  list<StudioThreadSlot>  $slots
     * @param  list<int>  $personaIds
     * @param  array<int, string>|null  $aliases  a boost's: the names given the comments already under its post, by id
     * @param  array{0: bool|null, 1: string}  $adults  the adult register for this request, and on what it rests
     * @return array{0: StudioPlanDiscussionGeneration, 1: bool, 2: list<array{0: int, 1: int, 2: string}>}
     */
    private function queue(User $admin, StudioPlan $plan, StudioDiscussionGenerationData $data, array $slots, ?StudioThreadMood $mood, string $analysisHash, array $personaIds, CarbonImmutable $now, ?array $aliases, array $adults): array
    {
        $users = $this->lockUsersInOrder((int) $admin->getKey(), ...$personaIds);
        $lockedAdmin = $users->get($admin->getKey());

        if ($lockedAdmin === null || ! $lockedAdmin->can('manage-studio-plans')) {
            throw CannotManageStudioPlanException::becauseUserIsNotAllowed();
        }

        $locked = $this->currentDraft((int) $plan->getKey(), $data->expectedLockVersion);
        $analysis = StudioPlanImageAnalysis::query()->where('studio_plan_id', $locked->id)->lockForUpdate()->first();

        // The role and the status that count are the ones the rows have now:
        // a comment written again keeps its author whatever its status, but a
        // new thread is given active Personas only.
        foreach ($personaIds as $id) {
            $persona = $users->get($id);

            if ($persona === null || ! $persona->isPersona() || $persona->isTombstoned()
                || (! $data->mode->isTargeted() && $persona->status !== UserStatus::Active)) {
                throw new CannotRequestStudioDiscussionGenerationException(StudioDiscussionGenerationError::InvalidPersona);
            }
        }

        $context = StudioDiscussionContext::of($locked, $analysis, $personaIds, $aliases);

        if (! $context instanceof StudioDiscussionContext) {
            throw new CannotRequestStudioDiscussionGenerationException($context);
        }

        // The thread was decided on this very analysis, or the plan changed since it was read.
        if (! hash_equals($analysisHash, $context->analysisHash)) {
            throw CannotManageStudioPlanException::becausePlanChanged();
        }

        // A comment already under the post a slot answers is one the post still shows.
        foreach ($slots as $slot) {
            if ($slot->replyTo !== null && str_starts_with($slot->replyTo, StudioBoostThread::ALIAS)
                && ! ($context->thread?->named($slot->replyTo)['repliable'] ?? false)) {
                throw CannotManageStudioPlanException::becausePlanChanged();
            }
        }

        $scope = $data->mode->isTargeted() ? $context->scope($data->mode, $data->targetNodeId) : [];

        if ($scope === null) {
            throw new CannotRequestStudioDiscussionGenerationException(StudioDiscussionGenerationError::InvalidTarget);
        }

        // The comment's author as the locked plan's discussion has it: the
        // row locked must be its, or the comment changed since it was read.
        if ($data->mode->isTargeted() && StudioDiscussionContext::authorsOf($locked, $scope) !== $personaIds) {
            throw CannotManageStudioPlanException::becausePlanChanged();
        }

        $onTheirWay = StudioPlanDiscussionGeneration::query()
            ->where('studio_plan_id', $locked->id)
            ->whereIn('status', [StudioDiscussionGenerationStatus::Queued->value, StudioDiscussionGenerationStatus::Running->value])
            ->orderByDesc('id')
            ->lockForUpdate()
            ->get();

        $underway = $onTheirWay->first(fn (StudioPlanDiscussionGeneration $generation): bool => $generation->isUnderway($now));

        if ($underway !== null) {
            return [$underway, false, []];
        }

        // Finished, paid for and not taken in yet, while the plan could still
        // take it in: that one is taken in, not another written.
        $last = StudioPlanDiscussionGeneration::query()->where('studio_plan_id', $locked->id)->orderByDesc('id')->lockForUpdate()->first();

        if ($last !== null && $last->status === StudioDiscussionGenerationStatus::Completed && $this->apply->fits($locked, $last)) {
            return [$last, false, []];
        }

        // Lost on their way: ended, so the new generation is the plan's only one.
        $lost = [];

        foreach ($onTheirWay as $generation) {
            self::saved($generation->forceFill([
                'status' => StudioDiscussionGenerationStatus::Failed,
                'error_code' => StudioDiscussionGenerationError::UnexpectedFailure,
                'finished_at' => $now,
            ]));
            $lost[] = [$generation->studio_plan_id, $generation->id, $generation->attempt_id];
        }

        $targetId = $scope[0] ?? null;
        $generation = new StudioPlanDiscussionGeneration;

        self::saved($generation->forceFill([
            'studio_plan_id' => $locked->id,
            'requested_by_user_id' => $lockedAdmin->id,
            'mode' => $data->mode,
            'target_node_id' => $targetId,
            'persona_user_ids' => $personaIds,
            'parameters' => [
                'mode' => $data->mode->value,
                'target_node_id' => $targetId,
                'persona_user_ids' => $personaIds,
                // As many as asked for, and as many as the thread has: fewer when fewer active Personas were left.
                'comments_asked' => $data->mode->isTargeted() ? 1 : $data->commentCount,
                'comment_count' => count($slots),
                'mood' => $mood?->value,
                // The mood pinned, none when it was drawn.
                'mood_asked' => $data->mood?->value,
                'language' => $context->language,
                'slots' => array_map(fn (StudioThreadSlot $slot): array => $slot->toArray(), $slots),
                'expected_lock_version' => $data->expectedLockVersion,
                // Whether the site's adult register was confirmed for this request, and on what it rests.
                'adults_confirmed' => $adults[0],
                'adults_basis' => $adults[1],
                // A boost's post, and the names given the comments already under it: ids and names, never a text.
                ...($locked->isBoost() ? [
                    'kind' => $locked->kind->value,
                    'target_post_id' => $locked->target_post_id,
                    'anchors' => array_map(fn (int $id, string $alias): array => ['comment_id' => $id, 'alias' => $alias], array_keys($context->thread?->aliases() ?? []), array_values($context->thread?->aliases() ?? [])),
                ] : []),
                // The post's texts a whole thread is written for, so the editor
                // can say once they have changed since.
                ...($data->mode->isTargeted() ? [] : ['source_text_fingerprint' => StudioDiscussionContext::textFingerprint($locked->title, $locked->description)]),
                // Replacing unasked a discussion nobody changed since it was taken in: taken in only while that
                // is still true (ApplyStudioDiscussionGenerationAction).
                ...(! $data->mode->isTargeted() && $data->whileUntouched ? ['while_untouched' => true] : []),
            ],
            'source_lock_version' => $locked->lock_version,
            'source_image_asset_id' => $context->imageAssetId,
            'source_analysis_hash' => $context->analysisHash,
            'source_discussion_hash' => $context->discussionHash,
            'source_personas_hash' => $context->personasHash,
            'status' => StudioDiscussionGenerationStatus::Queued,
            'attempt_id' => (string) Str::uuid(),
            'requested_at' => $now,
        ]));

        return [$generation, true, $lost];
    }

    /**
     * The count of a whole thread within a discussion's bounds, and the
     * comment written again named.
     *
     * @throws ValidationException keyed as the request's fields
     */
    private function validate(StudioDiscussionGenerationData $data): void
    {
        $mostNodes = min($this->writer->maxNodes(), StudioDiscussionValidationRules::MOST_NODES);

        Validator::make($data->toArray(), $data->mode === StudioDiscussionGenerationMode::FullDiscussion ? [
            'targetNodeId' => ['prohibited'],
            'commentCount' => ['integer', 'min:1', 'max:'.$mostNodes],
        ] : [
            'targetNodeId' => ['required', 'integer:strict', 'min:1'],
        ], [
            'targetNodeId.prohibited' => 'A whole thread is not written for one comment.',
            'targetNodeId.*' => 'Choose the comment to write again.',
            'commentCount.*' => "Ask for 1 to {$mostNodes} comments.",
        ])->validate();
    }

    private static function refusalCode(Throwable $refusal): string
    {
        return match (true) {
            $refusal instanceof CannotRequestStudioDiscussionGenerationException => $refusal->error->value,
            $refusal instanceof CannotManageStudioPlanException && $refusal->isStale() => StudioDiscussionGenerationError::StaleVersion->value,
            $refusal instanceof CannotManageStudioPlanException && $refusal->isNotDraft() => StudioDiscussionGenerationError::PlanClosed->value,
            $refusal instanceof CannotManageStudioPlanException && $refusal->isGone() => 'plan_gone',
            $refusal instanceof CannotManageStudioPlanException => 'access_denied',
            default => 'invalid_request',
        };
    }

    /**
     * A save a model event cancels returns false rather than throwing; here
     * it fails the whole request, as an exception would.
     */
    private static function saved(Model $model): void
    {
        if (! $model->save()) {
            throw new RuntimeException('A write of the discussion generation was not saved: '.$model::class.'.');
        }
    }
}
