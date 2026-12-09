<?php

namespace App\Actions\Studio;

use App\Actions\Studio\Concerns\LocksStudioPlanDraft;
use App\Exceptions\Studio\CannotManageStudioPlanException;
use App\Models\StudioPlan;
use App\Models\User;
use App\Support\Observability\DomainLogger;
use App\Support\Studio\StudioPlanValidationRules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The post's language, saved on its own the moment an administrator chooses
 * it on the Post step (docs/architecture/studio-plans.md, "The editor"): the
 * rest of the plan stays as it is saved, and whatever is typed and not saved
 * yet stays so. Every request written for the post — its options with the
 * analysis, then its thread — reads the language from the plan as it is when
 * it is written, so from this save on everything is written in the language
 * chosen.
 *
 * A publication's only: comments for a published post have their language
 * saved with the rest of their draft. The language is one the site is
 * installed with (StudioPlanValidationRules), refused as the editor's
 * `language` field otherwise.
 *
 * The administrator's row and then the plan are locked (LocksStudioPlanDraft)
 * and everything is asked again on them: the administrator may still manage
 * plans, and the plan is still a Draft at the version the editor holds
 * (`$expectedLockVersion`), so a language chosen on an editor drawn before
 * somebody else's save is refused rather than written over it. The save
 * raises the version. A plan already in that language is left as it is,
 * whatever its version: nothing written is nothing written over — the
 * editor works out from its own saves whether it may take the version the
 * plan is at (EditsStudioPlan::saveChosenLanguage()).
 */
final class SetStudioPlanLanguageAction
{
    use LocksStudioPlanDraft;

    public function __construct(
        private readonly StudioPlanValidationRules $rules,
        private readonly DomainLogger $logger,
    ) {}

    /**
     * @param  int  $expectedLockVersion  the plan's lock_version as the editor holds it
     * @return bool whether the language was written now; the caller's plan is brought up to date either way
     *
     * @throws CannotManageStudioPlanException when the administrator may not, or the plan is gone, past its Draft, a boost or changed meanwhile
     * @throws ValidationException keyed `language`, for a language the site is not installed with
     */
    public function handle(User $admin, StudioPlan $plan, string $language, int $expectedLockVersion): bool
    {
        if (! $admin->can('manage-studio-plans')) {
            throw CannotManageStudioPlanException::becauseUserIsNotAllowed();
        }

        Validator::make(['language' => $language], ['language' => $this->rules->rules()['language']], $this->rules->messages())->validate();

        $written = DB::transaction(function () use ($admin, $plan, $language, $expectedLockVersion): bool {
            $this->lockAdministratorAndAuthor($admin);
            // Locked first, so whether it has the language already is asked of the row as it is.
            $current = StudioPlan::query()->whereKey($plan->getKey())->lockForUpdate()->first();

            // Nothing to write is nothing written over, whatever the version — the caller's plan brought up to
            // date all the same, so a save somebody else made meanwhile is seen there.
            if ($current !== null && $current->isDraft() && ! $current->isBoost() && $current->language === $language) {
                $plan->setRawAttributes($current->getAttributes(), true);
                $plan->unsetRelations();

                return false;
            }

            $locked = $this->currentPostDraft((int) $plan->getKey(), $expectedLockVersion, lock: false);

            $locked->forceFill([
                'language' => $language,
                'lock_version' => $locked->lock_version + 1,
            ])->save();

            $plan->setRawAttributes($locked->getAttributes(), true);
            $plan->unsetRelations();

            return true;
        });

        if ($written) {
            $this->logger->info('studio_plan.language.set', [
                'studio_plan_id' => $plan->id,
                'admin_id' => $admin->id,
                'language' => $language,
                'lock_version' => $plan->lock_version,
            ]);
        }

        return $written;
    }
}
