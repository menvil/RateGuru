<?php

use App\Actions\Studio\EndOutdatedStudioThreadsAction;
use App\Enums\StudioDiscussionGenerationError;
use App\Enums\StudioDiscussionGenerationStatus;
use App\Enums\StudioPlanStatus;
use App\Exceptions\Studio\CannotManageStudioPlanException;
use App\Models\MediaAsset;
use App\Models\StudioDiscussionNode;
use App\Models\StudioPlanDiscussionGeneration;
use App\Models\StudioPlanImageAnalysis;
use App\Models\User;
use App\Support\StudioAi\StudioRandom;
use Database\Factories\StudioPlanImageAnalysisFactory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * A thread on its way in a language the post no longer has — or from an
 * analysis it no longer has — could never be taken in: it is ended at once as
 * stale_context, so one still waiting is never sent and one running keeps
 * nothing, while one in the post's language, from its analysis, goes on.
 */
beforeEach(function () {
    Queue::fake();
    Http::preventStrayRequests();
    configureStudioDiscussionGeneration();
    app()->instance(StudioRandom::class, StudioRandom::seeded(3));
    $this->admin = User::factory()->admin()->create();
    $this->plan = discussionReadyStudioPlan(['created_by_user_id' => $this->admin->id]);
    [studioPersonaWithProfile(), studioPersonaWithProfile(), studioPersonaWithProfile()];
    [$this->language] = array_values(array_diff(supportedLocales(), [config('locales.default')]));
});

it('ends a thread waiting in the language the post had, and its job sends nothing', function () {
    $generation = requestStudioDiscussion($this->admin, $this->plan, ['commentCount' => 3]);
    $this->plan->forceFill(['language' => $this->language])->save();

    expect(app(EndOutdatedStudioThreadsAction::class)->handle($this->admin, $this->plan))->toBe(1)
        ->and($generation->fresh())->status->toBe(StudioDiscussionGenerationStatus::Failed)->error_code->toBe(StudioDiscussionGenerationError::StaleContext);

    // Found ended: nothing to claim, nothing sent, nothing taken in.
    runStudioDiscussionJob($generation);

    Http::assertNothingSent();
    expect(StudioDiscussionNode::query()->where('studio_plan_id', $this->plan->id)->exists())->toBeFalse();
});

it('ends a thread from an analysis the post has no more, and leaves one in its language from its analysis to go on', function () {
    $current = requestStudioDiscussion($this->admin, $this->plan, ['commentCount' => 3]);

    expect(app(EndOutdatedStudioThreadsAction::class)->handle($this->admin, $this->plan))->toBe(0)
        ->and($current->fresh()->status)->toBe(StudioDiscussionGenerationStatus::Queued);

    // Written again: the analysis the thread was decided on is not the post's any more.
    StudioPlanImageAnalysis::query()->update(['result' => json_encode(StudioPlanImageAnalysisFactory::description(['summary' => 'Another reading of it.']))]);

    expect(app(EndOutdatedStudioThreadsAction::class)->handle($this->admin, $this->plan))->toBe(1)
        ->and($current->fresh()->error_code)->toBe(StudioDiscussionGenerationError::StaleContext);
});

it('never lands a thread that was running in the language the post had: what it wrote is kept as nothing', function () {
    Http::fake(['api.openai.com/*' => studioThreadResponder()]);
    $generation = requestStudioDiscussion($this->admin, $this->plan, ['commentCount' => 3]);

    // Chosen while the thread was on its way: the context it was written for has another language.
    $this->plan->forceFill(['language' => $this->language])->save();
    runStudioDiscussionJob($generation);

    expect($generation->fresh())->status->toBe(StudioDiscussionGenerationStatus::Failed)->error_code->toBe(StudioDiscussionGenerationError::StaleContext)->result->toBeNull()
        ->and(StudioDiscussionNode::query()->where('studio_plan_id', $this->plan->id)->exists())->toBeFalse();
});

it('changes nothing of the plan, and refuses a plan past its Draft or an administrator who may not', function () {
    $generation = StudioPlanDiscussionGeneration::factory()->create(['studio_plan_id' => $this->plan->id]);
    $this->plan->forceFill(['language' => $this->language])->save();

    expect(fn () => app(EndOutdatedStudioThreadsAction::class)->handle(User::factory()->moderator()->create(), $this->plan))
        ->toThrow(CannotManageStudioPlanException::class);

    $this->plan->forceFill(['status' => StudioPlanStatus::Approved])->save();

    expect(fn () => app(EndOutdatedStudioThreadsAction::class)->handle($this->admin, $this->plan))
        ->toThrow(CannotManageStudioPlanException::class)
        ->and($generation->fresh()->status)->toBe(StudioDiscussionGenerationStatus::Queued);

    $this->plan->forceFill(['status' => StudioPlanStatus::Draft])->save();
    app(EndOutdatedStudioThreadsAction::class)->handle($this->admin, $this->plan);

    expect($this->plan->fresh()->lock_version)->toBe(1)
        ->and($generation->fresh()->status)->toBe(StudioDiscussionGenerationStatus::Failed);
});

it('ends a thread asked for other media than the post has now, however alike their readings', function () {
    $generation = requestStudioDiscussion($this->admin, $this->plan, ['commentCount' => 3]);
    $generation->forceFill(['source_image_asset_id' => MediaAsset::factory()->create()->id])->save();

    expect(app(EndOutdatedStudioThreadsAction::class)->handle($this->admin, $this->plan))->toBe(1)
        ->and($generation->fresh())->status->toBe(StudioDiscussionGenerationStatus::Failed)->error_code->toBe(StudioDiscussionGenerationError::StaleContext);
});
