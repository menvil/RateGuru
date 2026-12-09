<?php

namespace App\Actions\Studio;

use App\Actions\Studio\Concerns\LocksStudioPlanDraft;
use App\Data\Studio\StudioPlanData;
use App\Exceptions\Studio\CannotManageStudioPlanException;
use App\Models\StudioPlan;
use App\Models\User;
use App\Support\Observability\DomainLogger;
use App\Support\Studio\StudioDiscussionValidationRules;
use App\Support\Studio\StudioPlanValidationRules;
use App\Support\Studio\StudioVoteValidationRules;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * An administrator's save of a Draft: its author, texts, category, tags, the
 * author's answers and when it is to be published — everything StudioPlanData
 * holds, and nothing else. The photo has actions of its own, and changing the
 * author leaves it as it is: the photo is the uploading administrator's, not
 * the Persona's, so nothing is moved, stored or generated again.
 *
 * Saving a date publishes nothing: a plan is published only once approved.
 *
 * The administrator's row and the chosen author's are locked in ascending id
 * order, then the plan (LocksStudioPlanDraft), and everything is asked again
 * on them: the administrator may still manage plans, the author is still a
 * Persona that is not deleted — a Limited, Banned or Shadowbanned one still
 * may be, whether it can publish is asked on approval — and the plan is still
 * a Draft at the version the editor was drawn from (`$expectedLockVersion`),
 * so a save made before somebody else's is refused rather than written over
 * it. A date that would carry the discussion or the votes the plan has saved
 * past the latest date a post may carry is refused too, the discussion and
 * the votes left as they are (StudioDiscussionValidationRules and
 * StudioVoteValidationRules, validatePlanDate()). A new author leaves the
 * votes as they are too: one the author would now cast on its own post is
 * found by the checks the votes are held to next, never taken away or given
 * to another Persona here. The save raises the version.
 *
 * A boost holds no post of its own: only its start — its mode and date — and
 * its language are saved, and anything else given is refused. Its start is
 * no earlier than the post it comments on, and leaves no reply before the
 * comment already there that it answers (validatePlanDate()).
 */
final class UpdateStudioPlanAction
{
    use LocksStudioPlanDraft;

    public function __construct(
        private readonly StudioPlanValidationRules $rules,
        private readonly StudioDiscussionValidationRules $discussionRules,
        private readonly StudioVoteValidationRules $voteRules,
        private readonly DomainLogger $logger,
    ) {}

    /**
     * @param  int  $expectedLockVersion  the plan's lock_version as the editor was drawn from it
     *
     * @throws CannotManageStudioPlanException when the administrator may not, the author is no Persona to choose, or the plan is gone, past its Draft or changed meanwhile
     * @throws ValidationException keyed as the editor's fields, `publishAt` among them for a date the discussion or the votes do not fit
     */
    public function handle(User $admin, StudioPlan $plan, StudioPlanData $changes, int $expectedLockVersion): void
    {
        if (! $admin->can('manage-studio-plans')) {
            throw CannotManageStudioPlanException::becauseUserIsNotAllowed();
        }

        $changes = $this->rules->validated($changes);

        DB::transaction(function () use ($admin, $plan, $changes, $expectedLockVersion): void {
            $this->lockAdministratorAndAuthor($admin, $changes->authorUserId);
            $locked = $this->currentDraft((int) $plan->getKey(), $expectedLockVersion);

            if ($locked->isBoost()) {
                self::holdsNoPost($changes);
            }

            // On the locked plan, so the discussion and the votes it reads cannot change meanwhile.
            $this->discussionRules->validatePlanDate($locked, $changes->publicationMode, $changes->publishAt);
            $this->voteRules->validatePlanDate($locked, $changes->publicationMode, $changes->publishAt);

            $locked->fill($changes->attributes());
            $locked->forceFill(['lock_version' => $locked->lock_version + 1])->save();

            $plan->setRawAttributes($locked->getAttributes(), true);
            $plan->unsetRelations();
        });

        $this->logger->info('studio_plan.updated', [
            'studio_plan_id' => $plan->id,
            'admin_id' => $admin->id,
        ]);
    }

    /**
     * A boost's save carries nothing of a post: no author, texts, category,
     * tags or answers.
     *
     * @throws ValidationException keyed as the editor's field given
     */
    private static function holdsNoPost(StudioPlanData $changes): void
    {
        $given = match (true) {
            $changes->authorUserId !== null => 'authorUserId',
            $changes->title !== null => 'title',
            $changes->description !== null => 'description',
            $changes->sourceUrl !== null => 'sourceUrl',
            $changes->categoryId !== null => 'categoryId',
            $changes->tagIds !== [] => 'tagIds',
            $changes->authorAnswerOptionIds !== [] => 'authorAnswerOptionIds',
            default => null,
        };

        if ($given !== null) {
            throw ValidationException::withMessages([$given => 'Comments for a published post have no post of their own to change.']);
        }
    }
}
