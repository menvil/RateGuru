<?php

namespace App\Filament\Resources\StudioPlans\Pages;

use App\Actions\Studio\ApproveStudioPlanAction;
use App\Actions\Studio\DeleteStudioPlanDraftAction;
use App\Actions\Studio\RequestStudioImageAnalysisAction;
use App\Actions\Studio\UpdateStudioPlanAction;
use App\Data\Studio\StudioPlanData;
use App\Enums\CommentStatus;
use App\Enums\PostImageContext;
use App\Enums\StudioImageAnalysisStatus;
use App\Enums\StudioPlanApprovalRejection;
use App\Exceptions\Studio\CannotApproveStudioPlanException;
use App\Exceptions\Studio\CannotManageStudioPlanException;
use App\Exceptions\Studio\CannotRequestStudioImageAnalysisException;
use App\Filament\Resources\StudioPlans\Concerns\EditsStudioPlan;
use App\Filament\Resources\StudioPlans\StudioPlanFormat;
use App\Filament\Resources\StudioPlans\StudioPlanResource;
use App\Filament\Support\AdminTimeZone;
use App\Livewire\Admin\StudioPlanActionPlan;
use App\Livewire\Admin\StudioPlanDiscussionEditor;
use App\Livewire\Admin\StudioPlanTextSuggestionsCard;
use App\Models\Comment;
use App\Models\Post;
use App\Models\StudioPlan;
use App\Support\Media\PostImagePresenter;
use App\Support\Rating\RatingConfigurationManager;
use App\Support\Rating\RatingVoteDistribution;
use App\Support\Studio\StudioExecutionSwitch;
use App\Support\Studio\StudioPlanApprovalPreflight;
use App\Support\StudioAi\StudioPostWriter;
use Carbon\CarbonImmutable;
use Filament\Resources\Pages\Page;
use Filament\Support\Enums\Width;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Throwable;

/**
 * One publication's editor in Admin v2: its texts and settings saved from the
 * top bar through UpdateStudioPlanAction, its photo stored, replaced or taken
 * off and its language saved the moment they are chosen (EditsStudioPlan) —
 * each its own atomic write, handed the version the one before it left, so
 * none is in conflict with another.
 *
 * The editor remembers the version it last read or wrote (`lockVersion`): a
 * save or a photo after somebody else's save is refused, keeps what was typed
 * and says so, and Reload draws the plan as it is now. A plan deleted
 * meanwhile can no longer be saved, and one past its Draft opens closed, on
 * its Publication step, where its actions are followed as they run.
 *
 * Review and confirm, on the Publication step, approves the plan
 * (ApproveStudioPlanAction) — only as it is saved, at the version this editor
 * holds, with nothing unsaved on the page and nothing the approval preflight
 * finds in the way — once its confirmation, which says what will be written
 * and how it will run, is confirmed.
 *
 * Comments for a published post (a boost) open on their Discussion step,
 * under the post they are for — its picture, title, author, date, whether it
 * is a member's or Content Studio's, how many comments it shows, and how far
 * the analysis of its media has got, with Run analysis again. Their language
 * is chosen there, and their date is the start.
 */
final class EditStudioPlan extends Page
{
    use EditsStudioPlan;

    protected static string $resource = StudioPlanResource::class;

    protected string $view = 'filament.pages.studio-plan';

    // A screen drawn in Admin v2 brings its own header band and gutter.
    protected Width|string|null $maxContentWidth = 'rg-admin-main';

    /** The plan's texts and settings as the draft was drawn from them, in one value. */
    #[Locked]
    public string $fingerprint = '';

    /** Whether somebody else saved the plan since the draft was drawn. */
    #[Locked]
    public bool $stale = false;

    /** Whether the plan was deleted meanwhile. */
    #[Locked]
    public bool $gone = false;

    /** Whether the plan is past its Draft, so nothing here changes it. */
    #[Locked]
    public bool $closed = false;

    /** Whether Delete draft is asking to be confirmed. */
    #[Locked]
    public bool $confirmingDelete = false;

    /** Whether Review and confirm is asking to be confirmed. */
    #[Locked]
    public bool $confirmingApproval = false;

    public function mount(int|string $record): void
    {
        $plan = is_numeric($record) ? StudioPlan::query()->find((int) $record) : null;

        abort_unless(StudioPlanResource::canAccess(), 403);
        abort_unless($plan !== null && StudioPlanResource::canEdit($plan), 404);

        $this->planId = $plan->id;
        $this->boost = $plan->isBoost();
        $this->draw($plan);
        $this->rememberSavedTextsOfOtherLanguages($plan);

        // A plan past its Draft is followed where its actions are; a boost opens on its comments, what Generate comments opened it for.
        if ($this->closed) {
            $this->step = 'publication';
        } elseif ($this->boost) {
            $this->step = 'discussion';
        }

        // Created a moment ago, on the page that redirected here.
        $created = session('rg-admin-toast');

        if (is_array($created) && is_string($created['message'] ?? null)) {
            $this->toast($created['message'], is_string($created['tone'] ?? null) ? $created['tone'] : 'success');
        }

        // Saved on the new publication's page: on where it was, and on with
        // Generate tree, the thread of Generate post, Generate post or the
        // title and description options, when that saved it.
        $resume = session(CreateStudioPlan::RESUME);

        if (is_array($resume) && (int) ($resume['plan'] ?? 0) === $plan->id) {
            $this->goToStep($resume['step'] ?? null);
            $this->showPostTab($resume['postTab'] ?? null);

            foreach (['generate', 'thread', 'post', 'suggest'] as $then) {
                if (($resume[$then] ?? false) === true) {
                    $this->generateAfterSave($then);
                }
            }
        }
    }

    public function getTitle(): string
    {
        $plan = StudioPlan::query()->find($this->planId);

        return $plan !== null ? StudioPlanFormat::title($plan) : 'Publication';
    }

    /**
     * Puts back what is saved: the plan as it is now, with its version and
     * what the draft is compared to, so nothing on the page is drawn from one
     * save and compared to another. A plan deleted meanwhile leaves an empty
     * draft that can no longer be saved.
     */
    #[On('discard-studio-plan')]
    public function discard(): void
    {
        $plan = StudioPlan::query()->find($this->planId);
        $this->resetErrorBag();

        if ($plan === null) {
            $this->fillDraft(new StudioPlanData);
            $this->gone = true;

            return;
        }

        $this->draw($plan);
        $this->saidReloaded();
    }

    /**
     * Draws the plan as it is now: its version, its photo and the draft with
     * them — and says so to the discussion's editor on the page, which draws
     * its discussion again too, so one Reload brings the whole page up to date.
     */
    #[On('reload-studio-plan')]
    public function reload(): void
    {
        $plan = StudioPlan::query()->find($this->planId);

        if ($plan === null) {
            $this->gone = true;

            return;
        }

        $this->draw($plan);
        $this->resetErrorBag();
        $this->saidReloaded();
    }

    /**
     * Save draft — or Generate tree, clicked with the post changed (`then`
     * `generate`); the thread of Generate post, or Write the thread again
     * (`thread`); Generate post with a language not saved yet (`post`); or
     * Write again of the title and description options (`suggest`): the
     * discussion's editor, or the post's card, is told to go on once the
     * post is saved, or found saved already.
     */
    #[On('save-studio-plan')]
    public function save(mixed $then = null): void
    {
        if ($this->gone || $this->closed) {
            return;
        }

        $plan = StudioPlan::query()->find($this->planId);

        if ($plan === null) {
            $this->refuse(CannotManageStudioPlanException::becausePlanIsGone());

            return;
        }

        $data = $this->validateDraft();

        if (self::fingerprintOf($data) === $this->fingerprint) {
            // Nothing typed here, but somebody else saved meanwhile: the draft
            // is drawn again from their save, the page's other editors are
            // told, and nothing is generated from a version nobody looked at.
            if ($plan->lock_version !== $this->lockVersion) {
                $this->draw($plan);
                $this->saidReloaded();
                $this->toast('This draft was saved elsewhere meanwhile. It now shows that version; nothing was generated.');

                return;
            }

            $this->draw($plan);
            $this->generateAfterSave($then);

            if (! in_array($then, ['generate', 'thread', 'post', 'suggest'], true)) {
                $this->toast('Nothing to save');
            }

            return;
        }

        try {
            app(UpdateStudioPlanAction::class)->handle($this->admin(), $plan, $data, $this->lockVersion);
        } catch (CannotManageStudioPlanException $exception) {
            $this->refuse($exception);

            return;
        }

        // The plan as this save left it: the action keeps the copy it was
        // handed in step with the row it wrote — the version said to the
        // discussion's editor on the page, the rest drawn from the plan.
        $this->movedVersion($plan->lock_version);
        $this->draw($plan);
        $this->toast('Draft saved');
        $this->generateAfterSave($then);
    }

    /**
     * What waited for the post to be saved goes on now: Generate tree, which
     * asks before it replaces comments; the thread of Generate post or Write
     * the thread again, which asked already; Generate post; or Write again
     * of the title and description options.
     */
    private function generateAfterSave(mixed $then): void
    {
        match ($then) {
            'generate' => $this->dispatch(StudioPlanDiscussionEditor::GENERATE_EVENT, planId: $this->planId),
            // Asked without asking again only on the word the page kept for it, never on the browser's.
            'thread' => $this->threadConfirmed(),
            'post' => $this->dispatch(StudioPlanTextSuggestionsCard::POST_EVENT, planId: $this->planId),
            'suggest' => $this->dispatch(StudioPlanTextSuggestionsCard::GENERATE_EVENT, planId: $this->planId),
            default => null,
        };
    }

    /** Somebody else saved the plan: what this editor holds is out of date until Reload. */
    protected function versionMovedElsewhere(): void
    {
        $this->stale = true;
    }

    /** The plan's version was taken with the post as drawn: nothing here is out of date — said, if it was said to be. */
    protected function versionTaken(): bool
    {
        $wasStale = $this->stale;
        $this->stale = false;

        return $wasStale;
    }

    /** Whether the plan's texts and settings are the ones the draft was drawn from: its fingerprint. */
    protected function holdsSaved(StudioPlan $plan): bool
    {
        return hash_equals($this->fingerprint, self::fingerprintOf(StudioPlanData::of($plan)));
    }

    /**
     * Review and confirm: the confirmation of the approval, once the plan is
     * a Draft at the version this editor holds, nothing on the page is
     * unsaved — the votes' own editors are asked in the browser — and the
     * approval preflight finds nothing in its way. Otherwise says why not.
     */
    public function askToApprove(): void
    {
        $this->confirmingApproval = false;
        $plan = $this->approvablePlan();

        if ($plan === null) {
            return;
        }

        $problems = app(StudioPlanApprovalPreflight::class)->problems($plan);

        if ($problems !== []) {
            $this->toast('This plan isn’t ready to publish yet: '.$problems[0]->message(), 'error');

            return;
        }

        $this->confirmingApproval = true;
    }

    public function closeApproval(): void
    {
        $this->confirmingApproval = false;
    }

    /**
     * Approves the plan as it is saved, at the version this editor holds —
     * every action it will run written at once, and the executor woken — and
     * opens it again, closed, where its actions are followed as they run.
     */
    public function approve(): void
    {
        $this->confirmingApproval = false;
        $plan = $this->approvablePlan();

        if ($plan === null) {
            return;
        }

        try {
            app(ApproveStudioPlanAction::class)->handle($this->admin(), $plan, $this->lockVersion);
        } catch (CannotApproveStudioPlanException $exception) {
            $this->refuseApproval($exception);

            return;
        }

        session()->flash('rg-admin-toast', [
            'message' => app(StudioExecutionSwitch::class)->isOn()
                ? 'Publication approved. Its actions run as they become due.'
                : 'Publication approved. The executor is switched off, so nothing runs until it is switched on in the Action queue.',
            'tone' => 'success',
        ]);

        $this->redirect(self::getUrl(['record' => $plan->id]));
    }

    /**
     * The plan as Review and confirm finds it — a Draft at this editor's
     * version, with nothing on the page unsaved — or none, with the reason
     * said.
     */
    private function approvablePlan(): ?StudioPlan
    {
        if ($this->gone || $this->closed) {
            return null;
        }

        $plan = StudioPlan::query()->find($this->planId);

        if ($plan === null) {
            $this->refuse(CannotManageStudioPlanException::becausePlanIsGone(), 'approved');

            return null;
        }

        if (! $plan->isDraft()) {
            $this->refuse(CannotManageStudioPlanException::becausePlanIsNotDraft(), 'approved');

            return null;
        }

        if ($this->stale || $plan->lock_version !== $this->lockVersion) {
            $this->refuse(CannotManageStudioPlanException::becausePlanChanged(), 'approved');

            return null;
        }

        if ($this->unsavedValues() > 0) {
            $this->toast('Save your changes first: approval publishes the draft as it is saved.', 'error');

            return null;
        }

        return $plan;
    }

    /** Says why the plan was not approved, keeping the draft as it is until Reload. */
    private function refuseApproval(CannotApproveStudioPlanException $exception): void
    {
        match ($exception->rejection) {
            StudioPlanApprovalRejection::AccessDenied => $this->refuse(CannotManageStudioPlanException::becauseUserIsNotAllowed(), 'approved'),
            StudioPlanApprovalRejection::PlanGone => $this->refuse(CannotManageStudioPlanException::becausePlanIsGone(), 'approved'),
            StudioPlanApprovalRejection::NotDraft => $this->refuse(CannotManageStudioPlanException::becausePlanIsNotDraft(), 'approved'),
            StudioPlanApprovalRejection::StaleVersion => $this->refuse(CannotManageStudioPlanException::becausePlanChanged(), 'approved'),
            default => $this->toast('This plan isn’t ready to publish yet: '.($exception->problems !== [] ? $exception->problems[0]->message() : 'its author can’t publish any more.'), 'error'),
        };
    }

    /**
     * The plan moved on while its Action plan was followed — approved
     * elsewhere, running, completed: the header says so, and a plan past its
     * Draft is closed here.
     */
    #[On(StudioPlanActionPlan::MOVED_EVENT)]
    public function planMoved(mixed $planId = null): void
    {
        $plan = StudioPlan::query()->find($this->planId);

        if ($plan === null) {
            $this->gone = true;

            return;
        }

        $this->closed = ! $plan->isDraft();
    }

    /**
     * Run analysis again, for a boost: the analysis of its post's media asked
     * for anew — replacing the attempt on screen, failed or stopped — so its
     * thread can be written from it.
     */
    public function analyse(mixed $replacing = null): void
    {
        $plan = StudioPlan::query()->find($this->planId);
        $media = $plan?->analysedImageAssetId();

        if ($plan === null || ! $plan->isBoost() || $media === null || $this->closed) {
            return;
        }

        try {
            app(RequestStudioImageAnalysisAction::class)->handle($this->admin(), $plan, $media, is_string($replacing) ? $replacing : null);
        } catch (CannotManageStudioPlanException $exception) {
            $this->refuse($exception, 'analysed');

            return;
        } catch (CannotRequestStudioImageAnalysisException) {
            $this->toast('The post’s media can’t be analysed right now.', 'error');

            return;
        } catch (Throwable $exception) {
            report($exception);
            $this->toast('The analysis couldn’t be asked for. Try again.', 'error');

            return;
        }

        $this->toast('The post’s media is being analysed.', 'info');
    }

    public function askToDelete(): void
    {
        $this->confirmingDelete = ! $this->gone && ! $this->closed;
    }

    public function closeConfirmation(): void
    {
        $this->confirmingDelete = false;
    }

    /**
     * Deletes the Draft as it was drawn, and goes back to the list. Delete
     * draft told the page it is leaving, so nothing unsaved asks first; a
     * deletion refused takes that back.
     */
    public function delete(): void
    {
        // The answer to Delete draft's question, and only that.
        if (! $this->confirmingDelete) {
            return;
        }

        $this->confirmingDelete = false;
        $plan = StudioPlan::query()->find($this->planId);

        if ($plan === null) {
            $this->js('$store.adminEditor.leaving = false');
            $this->refuse(CannotManageStudioPlanException::becausePlanIsGone(), 'deleted');

            return;
        }

        try {
            app(DeleteStudioPlanDraftAction::class)->handle($this->admin(), $plan, $this->lockVersion);
        } catch (CannotManageStudioPlanException $exception) {
            $this->js('$store.adminEditor.leaving = false');
            $this->refuse($exception, 'deleted');

            return;
        }

        // Nothing is left to save, so leaving is not leaving changes behind.
        $this->fillDraft(StudioPlanData::of($plan));
        $this->saved = $this->savedValuesOf(StudioPlanData::of($plan));

        session()->flash('rg-admin-toast', ['message' => StudioPlanFormat::title($plan).' deleted', 'tone' => 'success']);

        $this->redirect(ListStudioPlans::getUrl());
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $plan = StudioPlan::query()->with(['imageAsset.variants', 'createdBy'])->find($this->planId);

        return [
            'creating' => false,
            'plan' => $plan === null ? null : [
                'id' => (int) $plan->id,
                'title' => StudioPlanFormat::title($plan),
                'state' => StudioPlanFormat::state($plan->status),
                'created' => $plan->created_at?->format('d M Y'),
                'createdBy' => $plan->createdBy !== null && ! $plan->createdBy->isTombstoned() ? (string) $plan->createdBy->username : null,
                'updated' => $plan->updated_at?->format('d M Y, H:i'),
            ],
            'readOnly' => $this->closed || $this->gone,
            'target' => $plan !== null && $plan->isBoost() ? $this->targetViewData($plan) : null,
            ...$this->editorViewData($plan),
        ];
    }

    /**
     * The post a boost writes comments for: what it is, whose, when it was
     * published, how many comments it shows and how far the analysis of its
     * media has got, for its card over every step; and its media, its up and
     * down votes and the answers to its rating questions, for the Post
     * step's Post tab, which shows it as it is now.
     *
     * @return array<string, mixed>
     */
    private function targetViewData(StudioPlan $plan): array
    {
        $post = $plan->target_post_id !== null ? Post::withTrashed()->with(['user', 'imageAsset.variants'])->find($plan->target_post_id) : null;

        if ($post === null) {
            return ['gone' => true];
        }

        $analysis = $plan->imageAnalysis;
        $media = $plan->analysedImageAssetId();
        $now = CarbonImmutable::now();
        $published = $post->published_at ?? $post->created_at;
        $presenter = app(PostImagePresenter::class)->forModeration();
        $video = $presenter->assetVideo($post->imageAsset, PostImageContext::Standalone);

        return [
            'gone' => false,
            'id' => (int) $post->id,
            'title' => (string) $post->title,
            'url' => $post->canReceiveComments() ? route('posts.show', $post) : null,
            'available' => $post->canReceiveComments(),
            'thumbnail' => $presenter->thumbnailUrl($post),
            // The Post tab's media, at the size an editor shows it: a photo, or a video with its poster.
            'preview' => $presenter->assetPreviewUrl($post->imageAsset),
            'video' => $video !== null ? ['src' => $video->src, 'poster' => $video->poster] : null,
            'author' => $post->user !== null ? StudioPlanFormat::author($post->user) : null,
            'member' => $plan->targetsMemberPost(),
            'published' => $published !== null ? CarbonImmutable::instance($published)->setTimezone($this->zone())->format('d M Y, H:i') : null,
            // Every comment the post shows, however many: the thread a generation is written with keeps the latest.
            'comments' => Comment::query()->where('post_id', $post->id)->where('status', CommentStatus::Visible)->count(),
            // Its votes and its answers as the site shows them now, before anything of the plan is cast.
            'up' => (int) $post->upvotes_count,
            'down' => (int) $post->downvotes_count,
            'ratings' => self::targetRatings($post),
            'analysis' => match (true) {
                $media === null => 'none',
                ! app(StudioPostWriter::class)->isConfigured() => 'unconfigured',
                $analysis === null || ! $analysis->isFor($media) => 'missing',
                $analysis->isUnderway($now) => 'running',
                $analysis->status === StudioImageAnalysisStatus::Completed => 'complete',
                default => 'failed',
            },
            'attempt' => $analysis !== null && $analysis->isFor($media) ? $analysis->attempt_id : null,
        ];
    }

    /**
     * Each rating question under the post with how many answered each of its
     * own options, as the post's page reads them (RatingVoteDistribution): the
     * stored totals (post_rating_totals), an answer given in a regional scale
     * read into the question's own options by how they overlap — never the
     * scale of wherever the administrator happens to be.
     *
     * @return list<array{label: string, total: int, options: list<array{label: string, count: int}>}>
     */
    private static function targetRatings(Post $post): array
    {
        $ratings = [];

        foreach (app(RatingConfigurationManager::class)->activeGroups() as $group) {
            $options = array_values(array_map(fn (array $row): array => [
                'label' => $row['option']->translatedLabel(),
                'count' => $row['count'],
            ], app(RatingVoteDistribution::class)->forPostAndGroup($post, $group, $group->options)));
            $ratings[] = ['label' => $group->translatedLabel(), 'total' => array_sum(array_column($options, 'count')), 'options' => $options];
        }

        return $ratings;
    }

    protected function photoPlan(): ?StudioPlan
    {
        $plan = StudioPlan::query()->find($this->planId);

        if ($plan === null) {
            $this->refusePhoto(CannotManageStudioPlanException::becausePlanIsGone());
        }

        return $plan;
    }

    protected function refusePhoto(CannotManageStudioPlanException $exception, string $what = 'saved'): void
    {
        $this->refuse($exception, $what, 'the photo');
    }

    protected function refusePart(CannotManageStudioPlanException $exception, string $part): void
    {
        $this->refuse($exception, 'saved', $part);
    }

    /**
     * Says why nothing — or the photo — was saved, removed or deleted,
     * keeping the draft as it is until Reload.
     */
    private function refuse(CannotManageStudioPlanException $exception, string $what = 'saved', ?string $subject = null): void
    {
        if ($exception->isAuthorUnavailable() && ! $this->boost) {
            $this->step = 'post';
            $this->addError('authorUserId', 'This persona can’t be chosen any more. Choose another one, or no author.');

            return;
        }

        $nothing = $subject !== null ? "{$subject} wasn’t {$what}" : "nothing was {$what}";

        if ($exception->isStale()) {
            $this->stale = true;
            $this->dispatch('rg-admin-toast',
                message: $what === 'deleted' && $subject === null
                    ? 'Someone saved this draft after you opened it, so it wasn’t deleted.'
                    : "Someone saved this draft after you opened it, so {$nothing}.",
                tone: 'error',
                action: ['label' => 'Reload', 'event' => 'reload-studio-plan', 'params' => []],
            );

            return;
        }

        if ($exception->isGone()) {
            $this->gone = true;
            $what === 'deleted' && $subject === null
                ? $this->toast('This draft was already deleted.', 'info')
                : $this->toast("This draft was deleted, so {$nothing}.", 'error');

            return;
        }

        if ($exception->isNotDraft()) {
            $this->closed = true;
            $this->toast("This plan is no longer a draft, so {$nothing}.", 'error');

            return;
        }

        $this->toast("You can’t manage publication plans any more, so {$nothing}.", 'error');
    }

    /** Draws the plan as it is: what is saved, its version, and the draft with them. */
    private function draw(StudioPlan $plan): void
    {
        // Drawn afresh: in the zone the administrator's session has now.
        $this->timeZone = AdminTimeZone::current();
        $this->settle($plan);
        $this->fillDraft(StudioPlanData::of($plan));
        $this->stale = false;
        $this->closed = ! $plan->isDraft();
    }

    /** A part of the post was saved alone — its language, or its texts: what the draft was drawn from is the plan as it is now, what is typed staying as typed. */
    protected function savedInPart(StudioPlan $plan): void
    {
        $this->settle($plan);
    }

    /** Takes what is saved now as what the draft was drawn from, keeping the draft as typed. */
    private function settle(StudioPlan $plan): void
    {
        $data = StudioPlanData::of($plan);

        $this->lockVersion = $plan->lock_version;
        $this->fingerprint = self::fingerprintOf($data);
        $this->saved = $this->savedValuesOf($data);
    }
}
