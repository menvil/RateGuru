<?php

namespace App\Livewire\Admin;

use App\Actions\Studio\RequestStudioImageAnalysisAction;
use App\Enums\StudioImageAnalysisError;
use App\Enums\StudioImageAnalysisStatus;
use App\Enums\StudioPostTextGenerationStatus;
use App\Exceptions\Studio\CannotManageStudioPlanException;
use App\Exceptions\Studio\CannotRequestStudioImageAnalysisException;
use App\Models\StudioPlan;
use App\Models\StudioPlanImageAnalysis;
use App\Models\StudioPlanTextGeneration;
use App\Models\User;
use App\Support\Media\PostImagePresenter;
use App\Support\StudioAi\StudioPostBriefs;
use App\Support\StudioAi\StudioPostTextContext;
use App\Support\StudioAi\StudioPostWriter;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Renderless;
use Livewire\Component;

/**
 * Title and description options, on the editor's Post step: the photo and
 * what its analysis says, and the options the same request wrote with it
 * (docs/architecture/studio-plans.md, "Post text suggestions") —
 * the newest batch written for the photo and the analysis the plan has now,
 * its titles and its descriptions side by side. Generate writes the post
 * again from its photo — the analysis with it — through
 * RequestStudioImageAnalysisAction, an explicit, paid request; Try again
 * does after a failure. A new batch takes the place of the one before; the
 * earlier ones stay stored, but are shown no more.
 *
 * Choosing a title or a description hands it to the editor's draft
 * (`use-studio-suggestion`), as typing it would: nothing is saved, nothing
 * else changes, and the final texts stay the editor's to edit and to save
 * with Save draft. A batch written for another photo or analysis is shown no
 * more and used never.
 *
 * A component of its own, so that while the request is on its way it alone
 * is read again every few seconds, never the editor, whose draft is left as
 * typed. It is drawn afresh for every photo, and every request checks that
 * the viewer may still manage plans.
 */
final class StudioPlanTextSuggestionsCard extends Component
{
    /** Seconds between reads while the request is on its way. */
    public const POLL_SECONDS = 3;

    /**
     * Said by the plan's editor once it saved the draft for a Generate that
     * asked it to: the options are asked for now.
     */
    public const GENERATE_EVENT = 'studio-text-suggestions-generate';

    #[Locked]
    public int $planId = 0;

    /** The saved photo the editor showed: the one options are asked for. */
    #[Locked]
    public ?int $imageAssetId = null;

    public function boot(): void
    {
        abort_unless(Gate::allows('manage-studio-plans'), 403);
    }

    /** @param  int  $planId  0 on a new publication, before a photo has made its Draft */
    public function mount(int $planId = 0, ?int $imageAssetId = null): void
    {
        $this->planId = $planId;
        $this->imageAssetId = $imageAssetId;
    }

    /**
     * Writes the post from its photo: the first time, again, or in place of
     * a failure — the analysis with it.
     */
    public function generate(): void
    {
        if ($this->planId === 0 || $this->imageAssetId === null) {
            return;
        }

        $plan = StudioPlan::query()->with('imageAnalysis')->find($this->planId);

        if ($plan === null) {
            $this->toast('This draft was deleted, so nothing was sent.');

            return;
        }

        $analysis = $plan->imageAnalysis;
        $replacing = $analysis !== null && $analysis->isFor($this->imageAssetId) && ! $analysis->isUnderway(CarbonImmutable::now())
            ? $analysis->attempt_id
            : null;

        try {
            app(RequestStudioImageAnalysisAction::class)->handle($this->admin(), $plan, $this->imageAssetId, $replacing);
        } catch (CannotManageStudioPlanException $exception) {
            $this->toast(match (true) {
                $exception->isGone() => 'This draft was deleted, so nothing was sent.',
                $exception->isNotDraft() => 'This plan is no longer a draft, so nothing was sent.',
                default => 'You can’t manage publication plans any more, so nothing was sent.',
            });
        } catch (CannotRequestStudioImageAnalysisException $exception) {
            $this->toast($exception->error === StudioImageAnalysisError::StaleImage
                ? 'The photo was changed meanwhile, so nothing was sent. Reload the draft to write texts for the photo it has now.'
                : $exception->error->message());
        }
    }

    /** The editor saved the draft for Generate: the options are asked for now. */
    #[On(self::GENERATE_EVENT)]
    public function generateOnceSaved(mixed $planId = null): void
    {
        if ((int) $planId === $this->planId) {
            $this->generate();
        }
    }

    /**
     * The plan was saved or drawn again on the page: drawn again here too —
     * unless it was the discussion or the votes, which change nothing here.
     */
    #[On(StudioPlanDiscussionEditor::VERSION_EVENT)]
    #[On(StudioPlanDiscussionEditor::RELOAD_EVENT)]
    #[Renderless]
    public function planMoved(mixed $source = null): void
    {
        if (! in_array($source, ['discussion', StudioPlanPostVotesEditor::SOURCE, StudioPlanDiscussionVotesEditor::SOURCE], true)) {
            $this->forceRender();
        }
    }

    /**
     * A field set on a request that also carries another editor's write is
     * drawn too: the listener above is renderless (#[Renderless]), which
     * Livewire honours only when a request carries nothing else.
     */
    public function updated(): void
    {
        $this->forceRender();
    }

    public function useTitle(mixed $generationId, mixed $index): void
    {
        $this->use('title', $generationId, $index);
    }

    public function useDescription(mixed $generationId, mixed $index): void
    {
        $this->use('description', $generationId, $index);
    }

    public function render(): View
    {
        $plan = $this->planId !== 0 ? StudioPlan::query()->with(['imageAnalysis', 'imageAsset.variants'])->find($this->planId) : null;
        $now = CarbonImmutable::now();
        $analysis = $plan?->imageAnalysis !== null && $plan->imageAnalysis->isFor($plan->image_asset_id) ? $plan->imageAnalysis : null;
        $context = $plan !== null ? StudioPostTextContext::of($plan->image_asset_id, $analysis) : null;

        $state = match (true) {
            $this->planId === 0 => 'no_image',
            $plan === null => 'gone',
            $plan->image_asset_id === null && $this->imageAssetId === null => 'no_image',
            $plan->image_asset_id !== $this->imageAssetId => 'changed',
            default => 'ready',
        };

        $phase = $state === 'ready' ? self::phaseOf($analysis, $now) : null;
        $batches = $state === 'ready' && $context !== null && $context->complete
            ? StudioPlanTextGeneration::query()->where('studio_plan_id', $plan->id)->where('status', StudioPostTextGenerationStatus::Completed)->orderByDesc('id')->get()
                ->filter(fn (StudioPlanTextGeneration $generation): bool => $generation->isFor($context->imageAssetId, $context->analysisHash))
                ->values()
            : collect();
        $batch = $batches->first();

        return view('livewire.admin.studio-plan-text-suggestions-card', [
            'state' => $state,
            'phase' => $phase,
            'error' => $phase === 'failed' ? ($analysis->error_code ?? StudioImageAnalysisError::UnexpectedFailure)->message() : null,
            'configured' => app(StudioPostWriter::class)->isConfigured(),
            // As many placeholders as the request writes options.
            'titleCount' => StudioPostBriefs::titleOptions(),
            'descriptionCount' => StudioPostBriefs::descriptionOptions(),
            'draft' => $plan?->isDraft() === true,
            'photo' => $plan?->imageAsset !== null && $plan->image_asset_id === $this->imageAssetId ? app(PostImagePresenter::class)->assetPreviewUrl($plan->imageAsset) : null,
            'summary' => $state === 'ready' && $context !== null && $context->complete ? $context->description->summary : null,
            'batch' => $batch === null ? null : [
                'id' => (int) $batch->id,
                'set' => $batches->count(),
                'titles' => array_values(array_filter((array) $batch->titles, is_string(...))),
                'descriptions' => array_values(array_filter((array) $batch->descriptions, is_string(...))),
            ],
            'polling' => $phase === 'queued' || $phase === 'running',
        ]);
    }

    /**
     * Where the request for this photo is: never asked, on its way, ended
     * without a result, or lost on its way; done when it has written.
     */
    private static function phaseOf(?StudioPlanImageAnalysis $analysis, CarbonImmutable $now): string
    {
        if ($analysis === null) {
            return 'none';
        }

        if ($analysis->status->isInProgress()) {
            return match (true) {
                $analysis->isStale($now) => 'stale',
                $analysis->status === StudioImageAnalysisStatus::Queued => 'queued',
                default => 'running',
            };
        }

        return $analysis->status === StudioImageAnalysisStatus::Failed ? 'failed' : 'completed';
    }

    /**
     * Hands one text of a batch to the editor's draft — only from a batch
     * written for the photo and the analysis the plan has now.
     */
    private function use(string $field, mixed $generationId, mixed $index): void
    {
        $plan = $this->planId !== 0 ? StudioPlan::query()->with('imageAnalysis')->find($this->planId) : null;
        $context = $plan !== null ? StudioPostTextContext::of($plan->image_asset_id, $plan->imageAnalysis) : null;
        $generation = $plan !== null && is_numeric($generationId)
            ? StudioPlanTextGeneration::query()->where('studio_plan_id', $plan->id)->whereKey((int) $generationId)->first()
            : null;

        if ($plan === null || $context === null || ! $context->complete || $generation === null || $plan->image_asset_id !== $this->imageAssetId
            || $generation->status !== StudioPostTextGenerationStatus::Completed
            || ! $generation->isFor($context->imageAssetId, $context->analysisHash)) {
            $this->toast('These options were written for an earlier photo or analysis, so nothing was used.');

            return;
        }

        $texts = $field === 'title' ? $generation->titles : $generation->descriptions;
        $text = is_numeric($index) && is_array($texts) ? ($texts[(int) $index] ?? null) : null;

        if (is_string($text)) {
            $this->dispatch('use-studio-suggestion', field: $field, text: $text);
        }
    }

    private function admin(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    private function toast(string $message): void
    {
        $this->dispatch('rg-admin-toast', message: $message, tone: 'error');
    }
}
