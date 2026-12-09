<?php

namespace App\Actions\Studio;

use App\Actions\Studio\Concerns\SettlesStudioPlan;
use App\Enums\PostStatus;
use App\Enums\StudioActionFailure;
use App\Enums\StudioActionStatus;
use App\Enums\StudioPlanStatus;
use App\Models\Post;
use App\Models\StudioAction;
use App\Models\StudioPlan;
use App\Support\Observability\DomainLogger;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * A boost whose post was hidden, rejected, deleted or purged before its
 * comments ran (docs/architecture/studio-plans.md, "Comments for a published
 * post"): everything of it not yet run — waiting, held, failed, or sent and
 * not yet claimed — is cancelled for good, `post_unavailable`, and the boost
 * settled. Called by the executor once a run of the boost found its post so,
 * and by the dispatcher for a boost none of whose actions is due yet.
 *
 * Nothing is taken back: a comment already written stays, as it does on any
 * post hidden later. A run already claimed finishes, finds the post
 * unavailable, and cancels itself. A post restored afterwards gets nothing
 * of a boost cancelled: a new one is asked for.
 *
 * Asked only of the post as it is read — never locked here — and only of an
 * approved or running boost. The boost's actions are locked in ascending id
 * order, then the plan: the order Stop remaining actions takes, so the two
 * take turns rather than deadlocking.
 */
final class CancelStudioBoostForUnavailablePostAction
{
    use SettlesStudioPlan;

    public function __construct(
        private readonly DomainLogger $logger,
    ) {}

    /**
     * @return list<int> the actions cancelled; none when the boost is no such boost, or its post still takes comments
     */
    public function handle(int $planId): array
    {
        $plan = StudioPlan::query()->find($planId);

        if ($plan === null || ! $plan->isBoost() || ! in_array($plan->status, [StudioPlanStatus::Approved, StudioPlanStatus::Running], true)
            || self::takesComments($plan->target_post_id)) {
            return [];
        }

        $cancelled = DB::transaction(function () use ($planId): array {
            $open = StudioAction::query()
                ->where('studio_plan_id', $planId)
                ->whereIn('status', [StudioActionStatus::Pending, StudioActionStatus::Held, StudioActionStatus::Failed, StudioActionStatus::Dispatched])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $cancelled = [];

            foreach ($open as $action) {
                $saved = $action->forceFill([
                    'status' => StudioActionStatus::Cancelled,
                    'failure_code' => StudioActionFailure::PostUnavailable->value,
                    'failure_reason' => null,
                    'finished_at' => now(),
                ])->save();

                if (! $saved) {
                    throw new RuntimeException('An action of the boost was not saved as cancelled.');
                }

                $cancelled[] = (int) $action->id;
            }

            $plan = StudioPlan::query()->whereKey($planId)->lockForUpdate()->first();

            if ($plan !== null && in_array($plan->status, [StudioPlanStatus::Approved, StudioPlanStatus::Running], true)) {
                $this->settlePlan($plan);
            }

            return $cancelled;
        });

        foreach ($cancelled as $id) {
            $this->logger->warning('studio.action.cancelled', [
                'studio_action_id' => $id,
                'studio_plan_id' => $planId,
                'status' => StudioActionStatus::Cancelled->value,
                'failure_code' => StudioActionFailure::PostUnavailable->value,
            ]);
        }

        $this->logger->warning('studio_plan.boost_cancelled', [
            'studio_plan_id' => $planId,
            'target_post_id' => $plan->target_post_id,
            'cancelled' => count($cancelled),
        ]);

        return $cancelled;
    }

    /** Whether the post is still there and published: one a member could comment on. */
    private static function takesComments(?int $postId): bool
    {
        return $postId !== null && Post::query()->whereKey($postId)->where('status', PostStatus::Published)->exists();
    }
}
