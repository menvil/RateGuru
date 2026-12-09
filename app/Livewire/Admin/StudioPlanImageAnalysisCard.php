<?php

namespace App\Livewire\Admin;

use App\Actions\Studio\RequestStudioImageAnalysisAction;
use App\Enums\MediaStatus;
use App\Enums\MediaType;
use App\Enums\StudioImageAnalysisError;
use App\Enums\StudioImageAnalysisStatus;
use App\Exceptions\Studio\CannotManageStudioPlanException;
use App\Exceptions\Studio\CannotRequestStudioImageAnalysisException;
use App\Models\MediaAsset;
use App\Models\StudioPlan;
use App\Models\StudioPlanImageAnalysis;
use App\Models\User;
use App\Support\StudioAi\StudioImageDescription;
use App\Support\StudioAi\StudioPostWriter;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * What the model sees: the photo analysis, folded under the media on the
 * editor's Post step to one line that says how far it has got — and what
 * needs the admin, a failure with Try again among it — opened for the rest:
 * the description when there is one, what the photo is, and Re-run analysis.
 * Re-run analysis and Try again are each an explicit, paid request
 * (RequestStudioImageAnalysisAction), apart from Save draft and changing
 * nothing of the draft. The first analysis of a photo is asked for by the
 * editor the moment the photo is stored; while a new one is on its way up,
 * the card says so instead of showing anything about the one before.
 *
 * A component of its own, so that while an attempt is queued or running it
 * alone is read again every few seconds — never the editor, whose draft is
 * left as typed — and stops once the attempt has finished. It goes on while
 * its line is off screen, under the photo, as Generate post's card does, so
 * the line never lags behind the options written with the analysis; Livewire
 * slows it in a background tab.
 *
 * It is about the photo the editor showed (`imageAssetId`), and is drawn
 * afresh when that changes. An analysis of another photo is no analysis of
 * this one; a photo changed elsewhere is said to be, and nothing is sent for
 * it. Every request checks that the viewer may still manage plans.
 */
final class StudioPlanImageAnalysisCard extends Component
{
    /** Seconds between reads while an attempt is queued or running. */
    public const POLL_SECONDS = 3;

    #[Locked]
    public int $planId = 0;

    /** The saved photo the editor showed: the one Re-run analysis sends. */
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
     * Asks for the photo to be analysed again — with the attempt on screen,
     * in place of that result or failure — or, for a photo that has none,
     * for the first time.
     */
    public function analyze(mixed $replacing = null): void
    {
        if ($this->planId === 0 || $this->imageAssetId === null) {
            return;
        }

        $plan = StudioPlan::query()->find($this->planId);

        if ($plan === null) {
            $this->toast('This draft was deleted, so its photo wasn’t sent.');

            return;
        }

        try {
            app(RequestStudioImageAnalysisAction::class)->handle(
                $this->admin(),
                $plan,
                $this->imageAssetId,
                is_string($replacing) && $replacing !== '' ? $replacing : null,
            );
        } catch (CannotManageStudioPlanException $exception) {
            $this->toast(match (true) {
                $exception->isGone() => 'This draft was deleted, so its photo wasn’t sent.',
                $exception->isNotDraft() => 'This plan is no longer a draft, so its photo wasn’t sent.',
                default => 'You can’t manage publication plans any more, so the photo wasn’t sent.',
            });
        } catch (CannotRequestStudioImageAnalysisException $exception) {
            $this->toast($exception->error === StudioImageAnalysisError::StaleImage
                ? 'The photo was changed meanwhile, so it wasn’t sent. Reload the draft to analyse the photo it has now.'
                : $exception->error->message());
        }
    }

    public function render(): View
    {
        $plan = $this->planId !== 0 ? StudioPlan::query()->with('imageAnalysis')->find($this->planId) : null;
        $now = CarbonImmutable::now();
        $configured = app(StudioPostWriter::class)->isConfigured();

        $state = match (true) {
            $this->planId === 0 => 'no_image',
            $plan === null => 'gone',
            $plan->image_asset_id === null && $this->imageAssetId === null => 'no_image',
            $plan->image_asset_id !== $this->imageAssetId => 'changed',
            default => 'current',
        };

        $analysis = $state === 'current' ? $plan->imageAnalysis : null;

        if ($analysis !== null && ! $analysis->isFor($this->imageAssetId)) {
            $analysis = null;
        }

        $phase = $analysis === null ? null : self::phaseOf($analysis, $now);
        $description = $analysis?->result !== null ? StudioImageDescription::from($analysis->result) : null;
        $photo = $state === 'current' && $this->imageAssetId !== null ? MediaAsset::query()->find($this->imageAssetId) : null;
        // A video still on its way has nothing to analyse yet; the card waits for it.
        $media = match ($photo?->status) {
            MediaStatus::Processing => 'processing',
            MediaStatus::Failed => 'failed',
            default => 'ready',
        };
        // A video just made Ready has its analysis asked for a moment later,
        // by the media queue (AnalyseReadyStudioMediaAction): the card keeps
        // looking for it a while, rather than saying it was never run.
        $awaitingAnalysis = $media === 'ready' && $analysis === null && $configured && $plan?->isDraft() === true
            && $photo !== null && $photo->media_type !== MediaType::Image
            && $photo->updated_at !== null && $photo->updated_at->greaterThan($now->subMinutes(10));

        return view('livewire.admin.studio-plan-image-analysis-card', [
            'state' => $state,
            'phase' => $phase,
            'badge' => self::badge($state === 'current' ? $phase : null, $configured),
            'attemptId' => $analysis?->attempt_id,
            'error' => $phase === 'failed' ? ($analysis->error_code ?? StudioImageAnalysisError::UnexpectedFailure)->message() : null,
            'sections' => $description !== null ? self::sections($description) : null,
            'found' => $description !== null ? self::found($description) : [],
            'analysedAt' => $analysis?->finished_at?->format('d M Y, H:i'),
            'model' => $analysis?->model,
            'configured' => $configured,
            'draft' => $plan?->isDraft() === true,
            'polling' => $phase === 'queued' || $phase === 'running' || $media === 'processing' || $awaitingAnalysis,
            'media' => $awaitingAnalysis ? 'awaiting' : $media,
            // What the card calls the media while it waits: a GIF, once the asset says it is one.
            'clip' => $photo?->media_type === MediaType::Animation ? 'GIF' : 'video',
            'photo' => $photo !== null ? self::photoRows($photo) : [],
        ]);
    }

    /** queued, running, stale — waiting or running for longer than a live attempt could — failed or completed. */
    private static function phaseOf(StudioPlanImageAnalysis $analysis, CarbonImmutable $now): string
    {
        if ($analysis->status->isInProgress() && $analysis->isStale($now)) {
            return 'stale';
        }

        return match ($analysis->status) {
            StudioImageAnalysisStatus::Queued => 'queued',
            StudioImageAnalysisStatus::Running => 'running',
            StudioImageAnalysisStatus::Failed => 'failed',
            StudioImageAnalysisStatus::Completed => 'completed',
        };
    }

    /**
     * The badge on the card's folded line: how far the photo's analysis has got.
     *
     * @return array{label: string, tone: string, dot: bool}
     */
    private static function badge(?string $phase, bool $configured): array
    {
        return match (true) {
            $phase === 'queued', $phase === 'running' => ['label' => 'Analysing', 'tone' => 'info', 'dot' => false],
            $phase === 'completed' => ['label' => 'Done', 'tone' => 'success', 'dot' => true],
            $phase === 'failed', $phase === 'stale' => ['label' => 'Failed', 'tone' => 'warning', 'dot' => false],
            ! $configured => ['label' => 'Not configured', 'tone' => 'outline', 'dot' => false],
            default => ['label' => 'Not started', 'tone' => 'outline', 'dot' => false],
        };
    }

    /**
     * What the analysed photo is, row by row: icon, label and value.
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private static function photoRows(MediaAsset $photo): array
    {
        return array_values(array_filter([
            $photo->original_filename !== null ? ['file', 'File', (string) $photo->original_filename] : null,
            $photo->width !== null && $photo->height !== null ? ['ruler', 'Dimensions', $photo->width.' × '.$photo->height] : null,
            $photo->duration_ms !== null ? ['timer', 'Length', ((int) round($photo->duration_ms / 1000)).' s'] : null,
            (int) $photo->byte_size > 0 ? ['hard-drive', 'Size', Number::fileSize((int) $photo->byte_size, precision: 1)] : null,
            $photo->mime_type !== 'application/octet-stream' ? ['file-image', 'Format', strtoupper((string) Str::after($photo->mime_type, '/'))] : null,
        ]));
    }

    /**
     * The description as the card lists it, field by field — and, written
     * with the post's options, what a visitor notices first.
     *
     * @return list<array{label: string, text?: string, items?: list<string>}>
     */
    private static function sections(StudioImageDescription $description): array
    {
        return [
            ['label' => 'Scene summary', 'text' => $description->summary],
            ['label' => 'Subjects', 'items' => $description->subjects],
            ['label' => 'Actions', 'items' => $description->actions],
            ['label' => 'Setting', 'text' => $description->setting],
            ['label' => 'Composition', 'text' => $description->composition],
            ['label' => 'Notable details', 'items' => $description->notableDetails],
            ['label' => 'Visible text', 'items' => $description->visibleText],
            ['label' => 'Uncertainties', 'items' => $description->uncertainties],
            // What a visitor notices: the thread's slots are hooked on these.
            ...($description->viewerNotes !== null ? [
                ['label' => 'Noticed about her', 'items' => $description->aboutHer()],
                ['label' => 'Around her', 'items' => $description->inScene()],
            ] : []),
            // A video's or a GIF's, seen as frames: what moves, and how.
            ...($description->motion() !== null ? [['label' => 'Motion', 'text' => $description->motion()]] : []),
        ];
    }

    /**
     * What the analysis found, counted for the one line the card is folded
     * to: its subjects, actions and notable details — a kind with none left
     * out, and said so when all three have none — and, for a video or GIF
     * seen as frames, that it noted motion.
     *
     * @return list<string>
     */
    private static function found(StudioImageDescription $description): array
    {
        $counted = array_filter([
            'subject' => count($description->subjects),
            'action' => count($description->actions),
            'detail' => count($description->notableDetails),
        ]);

        return [
            // None of the three counted is not nothing at all: the summary, the setting and the rest are still there.
            ...($counted !== []
                ? array_map(fn (string $noun, int $count): string => $count.' '.Str::plural($noun, $count), array_keys($counted), array_values($counted))
                : ['No subjects, actions or details noted']),
            ...($description->motion() !== null ? ['motion'] : []),
        ];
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
