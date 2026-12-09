<?php

namespace App\Filament\Resources\StudioPlans\Pages;

use App\Actions\Studio\CreateStudioPlanAction;
use App\Actions\Studio\UpdateStudioPlanAction;
use App\Data\Studio\StudioPlanData;
use App\Exceptions\Studio\CannotManageStudioPlanException;
use App\Filament\Resources\StudioPlans\Concerns\EditsStudioPlan;
use App\Filament\Resources\StudioPlans\StudioPlanFormat;
use App\Filament\Resources\StudioPlans\StudioPlanResource;
use App\Filament\Support\AdminTimeZone;
use App\Models\StudioPlan;
use App\Queries\Personas\PersonasQuery;
use App\Support\StudioAi\StudioLanguage;
use Filament\Resources\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

/**
 * A new publication, in Admin v2: the publication editor before anything is
 * saved. Create draft in the top bar — which works on an empty editor too,
 * since a Draft may be as incomplete as it is — makes the plan through
 * CreateStudioPlanAction, and its editor opens.
 *
 * The page starts with an active Persona drawn at random as the author
 * (`startAuthorId`) — one whose own language is the project's default, the
 * post's until another is chosen; one that writes it besides only when
 * none is, and any active one when nobody writes it — to
 * change or clear; it is where the page starts from, not a change, and
 * Discard comes back to it.
 *
 * A photo needs a plan to be kept on, so the first one chosen here makes a
 * Draft first — empty but for that author — once, and is stored on it
 * straight away (EditsStudioPlan).
 * The page goes on with that plan (`planId`): later photos replace the one it
 * has, the texts typed stay as typed and unsaved, and Save draft — the top
 * bar's button says so from then on — writes them to that plan through
 * UpdateStudioPlanAction rather than making another one.
 */
final class CreateStudioPlan extends Page
{
    use EditsStudioPlan;

    /**
     * Flashed for the editor a save here opens: the plan, the step and tab
     * the page was on, and whether Generate tree, the thread of Generate
     * post, Generate post or Write again of the options asked for the save —
     * read once, so a reload neither moves the page nor generates again.
     */
    public const RESUME = 'rg-admin-studio-resume';

    /** The author the page started with, drawn at random among the default language's own Personas first: what it comes back to and what a photo's Draft is made with. */
    #[Locked]
    public ?int $startAuthorId = null;

    protected static string $resource = StudioPlanResource::class;

    protected string $view = 'filament.pages.studio-plan';

    // A screen drawn in Admin v2 brings its own header band and gutter.
    protected Width|string|null $maxContentWidth = 'rg-admin-main';

    protected static ?string $title = 'New publication';

    public function mount(): void
    {
        // The post starts in the project's default language: its author is drawn from those who write it.
        $personas = app(PersonasQuery::class);
        $this->startAuthorId = $personas->randomActiveId(StudioLanguage::default()) ?? $personas->randomActiveId(null);
        $start = new StudioPlanData(authorUserId: $this->startAuthorId);
        $this->timeZone = AdminTimeZone::current();

        $this->saved = $this->savedValuesOf($start);
        $this->fillDraft($start);
    }

    #[On('discard-studio-plan')]
    public function discard(): void
    {
        $this->fillDraft(new StudioPlanData(authorUserId: $this->startAuthorId));
        $this->resetErrorBag();
    }

    /** The editor of the plan a photo made here: the place to see it as others will. */
    #[On('reload-studio-plan')]
    public function reload(): void
    {
        if ($this->planId !== 0) {
            $this->redirect(EditStudioPlan::getUrl(['record' => $this->planId]));
        }
    }

    /**
     * Makes the plan with what the editor holds — or, once a photo has made
     * one, writes what the editor holds to it — and opens its editor on the
     * step this page was on (RESUME), going on there with what asked for the
     * save (`then`: `generate`, `post` or `suggest`). Sent twice, it makes
     * one plan.
     *
     * The thread of Generate post (`then` `thread`), asked for by itself once
     * the post is written, saves the draft a photo made in place instead:
     * the page stays where the administrator is — perhaps typing — and the
     * thread is asked for at once, nothing left waiting for a page that may
     * never open.
     */
    #[On('save-studio-plan')]
    public function save(mixed $then = null): void
    {
        $plan = $this->planId !== 0 ? StudioPlan::query()->find($this->planId) : null;

        if ($this->planId !== 0 && $plan === null) {
            $this->toast('This draft was deleted, so nothing was saved.', 'error');

            return;
        }

        $data = $this->validateDraft();
        $created = $plan === null;

        if ($plan !== null && $then === 'thread') {
            $this->saveInPlace($plan, $data);

            return;
        }

        try {
            if ($plan === null) {
                $plan = app(CreateStudioPlanAction::class)->handle($this->admin(), $data);
            } else {
                app(UpdateStudioPlanAction::class)->handle($this->admin(), $plan, $data, $this->lockVersion);
            }
        } catch (CannotManageStudioPlanException $exception) {
            $this->refuse($exception, $created ? 'nothing was created' : 'nothing was saved');

            return;
        }

        $this->planId = $plan->id;
        $this->lockVersion = $plan->lock_version;

        // Everything on the page is saved now, so leaving it for the editor
        // is not leaving unsaved changes behind.
        $this->saved = $this->savedValuesOf(StudioPlanData::of($plan));
        $this->fillDraft(StudioPlanData::of($plan));

        session()->flash('rg-admin-toast', ['message' => StudioPlanFormat::title($plan).($created ? ' created' : ' saved'), 'tone' => 'success']);
        session()->flash(self::RESUME, [
            'plan' => $plan->id,
            'step' => $this->step,
            'postTab' => $this->postTab,
            'generate' => $then === 'generate',
            'thread' => $then === 'thread',
            'post' => $then === 'post',
            'suggest' => $then === 'suggest',
        ]);

        $this->redirect(EditStudioPlan::getUrl(['record' => $plan->id]));
    }

    /**
     * Writes what the editor holds to the Draft a photo made, staying on the
     * page: what it compares the draft with and its version are the plan's
     * now, and the thread is asked for (EditsStudioPlan::threadConfirmed()).
     */
    private function saveInPlace(StudioPlan $plan, StudioPlanData $data): void
    {
        try {
            app(UpdateStudioPlanAction::class)->handle($this->admin(), $plan, $data, $this->lockVersion);
        } catch (CannotManageStudioPlanException $exception) {
            $this->refuse($exception, 'nothing was saved');

            return;
        }

        $this->movedVersion($plan->lock_version);
        $this->saved = $this->savedValuesOf(StudioPlanData::of($plan));
        $this->toast('Draft saved');
        $this->threadConfirmed();
    }

    /** A part of the post was saved alone — its language, or its texts: what the page compares the draft with is the plan as it is now. */
    protected function savedInPart(StudioPlan $plan): void
    {
        $this->saved = $this->savedValuesOf(StudioPlanData::of($plan));
    }

    /** A new publication is approved from its own editor, once its draft is saved. */
    public function askToApprove(): void
    {
        $this->toast('Save the draft before approving it.', 'info');
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $plan = $this->planId !== 0 ? StudioPlan::query()->with('imageAsset.variants')->find($this->planId) : null;

        return [
            'creating' => true,
            'plan' => null,
            'readOnly' => false,
            ...$this->editorViewData($plan),
        ];
    }

    /** Whether the plan's texts and settings are the ones this page last saw saved: the Draft it started as, until Save draft. */
    protected function holdsSaved(StudioPlan $plan): bool
    {
        return $this->savedValuesOf(StudioPlanData::of($plan)) === $this->saved;
    }

    /** The plan a photo made here, or — for the first one — an empty Draft made for it now. */
    protected function photoPlan(): ?StudioPlan
    {
        if ($this->planId !== 0) {
            $plan = StudioPlan::query()->find($this->planId);

            if ($plan === null) {
                $this->refusePhoto(CannotManageStudioPlanException::becausePlanIsGone());
            }

            return $plan;
        }

        try {
            $plan = $this->createPhotoDraft();
        } catch (CannotManageStudioPlanException $exception) {
            $this->refusePhoto($exception);

            return null;
        }

        $this->planId = $plan->id;
        $this->lockVersion = $plan->lock_version;

        return $plan;
    }

    /**
     * The empty Draft a first photo is kept on, made with the author the page
     * started with — or with none, once that Persona can't be chosen any
     * more: the photo is no reason to refuse, and an author picked on the
     * page could not help, since the Draft is made from the one it started
     * with. The author left to choose is said when the draft is saved.
     */
    private function createPhotoDraft(): StudioPlan
    {
        try {
            return app(CreateStudioPlanAction::class)->handle($this->admin(), new StudioPlanData(authorUserId: $this->startAuthorId));
        } catch (CannotManageStudioPlanException $exception) {
            if (! $exception->isAuthorUnavailable() || $this->startAuthorId === null) {
                throw $exception;
            }
        } catch (ValidationException $exception) {
            // Checked before the lock: the same refusal, said as a field error.
            if (! array_key_exists('authorUserId', $exception->errors()) || $this->startAuthorId === null) {
                throw $exception;
            }
        }

        $plan = app(CreateStudioPlanAction::class)->handle($this->admin(), new StudioPlanData);

        // The page starts from the authorless Draft only once there is one: a
        // retry refused too leaves it where it started.
        $this->startAuthorId = null;
        $this->saved = $this->savedValuesOf(new StudioPlanData);

        return $plan;
    }

    protected function refusePhoto(CannotManageStudioPlanException $exception, string $what = 'saved'): void
    {
        $this->refuse($exception, "the photo wasn’t {$what}");
    }

    protected function refusePart(CannotManageStudioPlanException $exception, string $part): void
    {
        $this->refuse($exception, "{$part} wasn’t saved");
    }

    /** Says why nothing, or the photo, was written; a draft changed by somebody else is theirs to see in its editor. */
    private function refuse(CannotManageStudioPlanException $exception, string $nothing): void
    {
        if ($exception->isAuthorUnavailable()) {
            $this->step = 'post';
            $this->addError('authorUserId', 'This persona can’t be chosen any more. Choose another one, or no author.');

            return;
        }

        if ($exception->isStale()) {
            $this->dispatch('rg-admin-toast',
                message: "Someone saved this draft meanwhile, so {$nothing}.",
                tone: 'error',
                action: ['label' => 'Open it', 'event' => 'reload-studio-plan', 'params' => []],
            );

            return;
        }

        $this->toast(match (true) {
            $exception->isGone() => "This draft was deleted, so {$nothing}.",
            $exception->isNotDraft() => "This plan is no longer a draft, so {$nothing}.",
            default => "You can’t manage publication plans any more, so {$nothing}.",
        }, 'error');
    }
}
