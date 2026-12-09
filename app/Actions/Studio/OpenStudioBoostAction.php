<?php

namespace App\Actions\Studio;

use App\Actions\Studio\Concerns\LocksStudioPlanDraft;
use App\Enums\StudioPlanKind;
use App\Enums\StudioPlanPublicationMode;
use App\Enums\StudioPlanStatus;
use App\Exceptions\Studio\CannotManageStudioPlanException;
use App\Exceptions\Studio\CannotOpenStudioBoostException;
use App\Models\Post;
use App\Models\StudioPlan;
use App\Models\User;
use App\Support\Locale\LocaleManager;
use App\Support\Observability\DomainLogger;
use App\Support\StudioAi\StudioLanguage;
use App\Support\StudioAi\StudioPostWriter;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Generate comments, on a published post in the Posts list
 * (docs/architecture/studio-plans.md, "Comments for a published post"): the
 * Draft boost of that post — comments its Personas are to write on it, a
 * Studio post or a member's — opened in the plan's editor.
 *
 * A post has at most one Draft boost: the one there is is opened again, by
 * whichever administrator; otherwise a new one is made, at version 1, its
 * creator the administrator, starting when it is approved, in the post's
 * language when the site has it, the project's otherwise. It holds no post of
 * its own — no author, photo or texts. Nothing is published, queued or
 * announced.
 *
 * In one transaction, in the order a member's comment takes its locks: the
 * administrator's `users` row — who may still manage plans — then the post,
 * still published and taking comments. Two administrators opening the same
 * post take turns on it, so they open one Draft between them.
 *
 * Once that has committed, the analysis of the post's media is asked for
 * (RequestStudioImageAnalysisAction) — nothing new when it has one already,
 * or one on its way — so its thread can be written from it. Not configured,
 * or refused, the boost stays as it is, and its comments may still be
 * written by hand.
 */
final class OpenStudioBoostAction
{
    use LocksStudioPlanDraft;

    public function __construct(
        private readonly RequestStudioImageAnalysisAction $analysis,
        private readonly StudioPostWriter $writer,
        private readonly LocaleManager $locales,
        private readonly DomainLogger $logger,
    ) {}

    /**
     * @throws CannotManageStudioPlanException when the administrator may not
     * @throws CannotOpenStudioBoostException when the post is not one that takes comments
     */
    public function handle(User $admin, int $postId): StudioPlan
    {
        if (! $admin->can('manage-studio-plans')) {
            throw CannotManageStudioPlanException::becauseUserIsNotAllowed();
        }

        /** @var array{0: StudioPlan, 1: bool} $opened */
        $opened = DB::transaction(function () use ($admin, $postId): array {
            [$lockedAdmin] = $this->lockAdministratorAndAuthor($admin);
            $post = Post::query()->whereKey($postId)->lockForUpdate()->first();

            if ($post === null || ! $post->canReceiveComments()) {
                throw CannotOpenStudioBoostException::becausePostIsUnavailable();
            }

            $draft = StudioPlan::query()
                ->where('kind', StudioPlanKind::Boost)
                ->where('target_post_id', $post->id)
                ->where('status', StudioPlanStatus::Draft)
                ->orderBy('id')
                ->first();

            if ($draft !== null) {
                return [$draft, false];
            }

            $language = is_string($post->language) && $this->locales->isSupported($post->language) ? $post->language : StudioLanguage::default();
            $plan = new StudioPlan;
            $plan->forceFill([
                'status' => StudioPlanStatus::Draft,
                'kind' => StudioPlanKind::Boost,
                'target_post_id' => $post->id,
                'created_by_user_id' => $lockedAdmin->id,
                'publication_mode' => StudioPlanPublicationMode::Now,
                'language' => $language,
                'lock_version' => 1,
            ])->save();

            return [$plan, true];
        });

        [$plan, $created] = $opened;

        if ($created) {
            $this->logger->info('studio_plan.created', [
                'studio_plan_id' => $plan->id,
                'admin_id' => $admin->id,
                'kind' => $plan->kind->value,
                'target_post_id' => $plan->target_post_id,
            ]);
        }

        $this->analyse($admin, $plan);

        return $plan;
    }

    /** The post's media analysed, when it can be and is not already. */
    private function analyse(User $admin, StudioPlan $plan): void
    {
        $media = $plan->analysedImageAssetId();

        if ($media === null || ! $this->writer->isConfigured()) {
            return;
        }

        try {
            $this->analysis->handle($admin, $plan, $media);
        } catch (Throwable $exception) {
            // The boost is open either way; its editor offers the analysis again.
            report($exception);
        }
    }
}
