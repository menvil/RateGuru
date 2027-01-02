<?php

namespace App\Filament\Pages;

use App\Actions\Translations\AnswerSiteTextQuestionAction;
use App\Actions\Translations\BatchSiteTextSuggestionsAction;
use App\Actions\Translations\DecideSiteTextSuggestionAction;
use App\Actions\Translations\RevertSiteTextSuggestionAction;
use App\Enums\SiteTextSuggestionKind;
use App\Enums\SiteTextSuggestionStatus;
use App\Exceptions\Translations\CannotSuggestSiteTextChangeException;
use App\Filament\Support\AdminNavigationGroup;
use App\Filament\Support\ListPageNumber;
use App\Models\SiteTextBatch;
use App\Models\SiteTextNote;
use App\Models\SiteTextSuggestion;
use App\Models\User;
use App\Queries\Translations\SiteTextBatchesQuery;
use App\Queries\Translations\SiteTextNotesQuery;
use App\Queries\Translations\SiteTextSuggestionsQuery;
use App\Support\Locale\LocaleManager;
use App\Support\Translations\SiteTextBatchFile;
use App\Support\Translations\SiteTextCatalog;
use App\Support\Translations\TranslationCatalogInspector;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/**
 * Suggestions: the changes translators suggest to the site's own text, for an
 * administrator to decide. Waiting lists what is to be decided — accept as
 * proposed or edited, or reject with a reason the translator reads; Accepted
 * what waits for a release, with Undo accept, and puts it in a batch; Batches
 * the batches made, each downloaded as the file the release is made from,
 * again whenever it is needed, with what is in it — any of which can be taken
 * out; History what is closed — a change on the site with Revert, which
 * accepts the change back. Each tab can be narrowed to one language, English
 * included. An accepted change says whether the running release reads it
 * yet; translations:settle-reviews marks the ones it reads as on the site.
 *
 * Nothing decided here changes the site: these lines come with a release.
 * Every decision is DecideSiteTextSuggestionAction's, on the suggestion read
 * again under a lock; a question waits beside the changes and is answered
 * (AnswerSiteTextQuestionAction), its answer kept as the line's note when
 * asked to.
 */
final class SiteTextSuggestionsPage extends Page
{
    /** The tabs, in order, and their labels. */
    public const TABS = ['waiting' => 'Waiting', 'accepted' => 'Accepted', 'batches' => 'Batches', 'history' => 'History'];

    protected string $view = 'filament.pages.site-text-suggestions';

    // A screen drawn in Admin v2 brings its own header band and gutter.
    protected Width|string|null $maxContentWidth = 'rg-admin-main';

    protected static string|UnitEnum|null $navigationGroup = AdminNavigationGroup::LOCALIZATION;

    protected static ?string $navigationLabel = 'Suggestions';

    protected static ?string $title = 'Suggestions';

    protected static ?string $slug = 'translation-center/suggestions';

    protected static ?int $navigationSort = 21;

    /** The open tab; whatever a link puts here reads as a tab. */
    #[Url(as: 'tab', except: 'waiting')]
    public mixed $tab = 'waiting';

    /** The language the list is narrowed to, `en` for the English; none for all. */
    #[Url(as: 'language', except: '')]
    public mixed $language = '';

    /** The batch Accepted is narrowed to, from a batch's Show its changes; none for every accepted change. */
    #[Url(as: 'batch', except: '')]
    public mixed $batch = '';

    #[Url(as: 'page', except: 1)]
    public mixed $pageNumber = 1;

    /** The suggestion being rejected, and why. */
    #[Locked]
    public ?int $rejecting = null;

    public string $reason = '';

    /** The question being answered, the answer, and whether it is kept as the line's note. */
    #[Locked]
    public ?int $answering = null;

    public string $answer = '';

    public bool $keepAsNote = false;

    /** The line's note as the answer form showed it, which keeping the answer replaces only if it is still so. */
    #[Locked]
    public string $noteSeen = '';

    /** The suggestion being edited before it is accepted, and the edit. */
    #[Locked]
    public ?int $editing = null;

    public string $edited = '';

    public static function canAccess(): bool
    {
        return Gate::allows('manage-project-settings');
    }

    /** How many wait to be decided, beside the navigation item. */
    public static function getNavigationBadge(): ?string
    {
        $waiting = app(SiteTextSuggestionsQuery::class)->waitingCount();

        return $waiting > 0 ? (string) $waiting : null;
    }

    public static function getNavigationBadgeTooltip(): string
    {
        return 'Waiting for a decision or an answer';
    }

    public function mount(): void
    {
        $this->normalize();
    }

    /** A new tab or language starts again from the first page. */
    public function updated(string $property): void
    {
        if (in_array($property, ['tab', 'language', 'batch'], true)) {
            $this->pageNumber = 1;
        }

        // A batch narrows Accepted alone; another tab lets go of it.
        if ($property === 'tab' && $this->tab !== 'accepted') {
            $this->batch = '';
        }

        $this->normalize();
    }

    public function goToPage(mixed $page): void
    {
        $this->pageNumber = ListPageNumber::from($page);
    }

    public function accept(mixed $id): void
    {
        $this->decide($id, fn (DecideSiteTextSuggestionAction $decide, User $actor) => $decide->accept($actor, $id), 'Accepted. It comes with the next release that brings it.');
    }

    public function startEdit(mixed $id): void
    {
        $this->answering = null;
        $suggestion = self::idOf($id) === null ? null : SiteTextSuggestion::query()->find(self::idOf($id));
        $this->rejecting = null;
        $this->editing = $suggestion?->status === SiteTextSuggestionStatus::Open ? $suggestion->id : null;
        $this->edited = (string) $suggestion?->proposed;
        $this->resetErrorBag();
    }

    public function acceptEdited(): void
    {
        if ($this->editing === null) {
            return;
        }

        $id = $this->editing;
        $this->decide($id, fn (DecideSiteTextSuggestionAction $decide, User $actor) => $decide->accept($actor, $id, $this->edited), 'Accepted as edited. It comes with the next release that brings it.');
    }

    public function startReject(mixed $id): void
    {
        $this->answering = null;
        $this->editing = null;
        $this->rejecting = self::idOf($id);
        $this->reason = '';
        $this->resetErrorBag();
    }

    public function reject(): void
    {
        if ($this->rejecting === null) {
            return;
        }

        $id = $this->rejecting;
        $this->decide($id, fn (DecideSiteTextSuggestionAction $decide, User $actor) => $decide->reject($actor, $id, $this->reason), 'Rejected. The translator sees why.');
    }

    public function reopen(mixed $id): void
    {
        $this->decide($id, fn (DecideSiteTextSuggestionAction $decide, User $actor) => $decide->reopen($actor, $id), 'It waits to be decided again, with any it had closed.');
    }

    /** Puts every accepted change not in a batch yet — of the language on the page, when one is — in a new batch. */
    public function makeBatch(): void
    {
        $actor = auth()->user();

        try {
            if (! $actor instanceof User) {
                throw CannotSuggestSiteTextChangeException::becauseUserIsNotAllowed();
            }

            $batch = app(BatchSiteTextSuggestionsAction::class)->create($actor, (string) $this->language);
        } catch (CannotSuggestSiteTextChangeException $exception) {
            $this->dispatch('rg-admin-toast', message: $exception->getMessage(), tone: 'error');

            return;
        }

        $this->tab = 'batches';
        $this->batch = '';
        $this->pageNumber = 1;
        $this->dispatch('rg-admin-toast', message: "Batch #{$batch->id} made. Download it here and hand it to whoever makes the next release.", tone: 'success');
    }

    /** Takes an accepted change out of its batch: it waits for the next one, or can be taken back. */
    public function takeOut(mixed $id): void
    {
        $actor = auth()->user();

        try {
            if (! $actor instanceof User) {
                throw CannotSuggestSiteTextChangeException::becauseUserIsNotAllowed();
            }

            app(BatchSiteTextSuggestionsAction::class)->takeOut($actor, $id);
        } catch (CannotSuggestSiteTextChangeException $exception) {
            $this->dispatch('rg-admin-toast', message: $exception->getMessage(), tone: 'error');

            return;
        }

        $this->dispatch('rg-admin-toast', message: 'Taken out of the batch. A file downloaded before still has it: download the batch again.', tone: 'success');
    }

    /** Revert: takes back a change on the site with a new, reverse change, accepted to come with a release. */
    public function revert(mixed $id): void
    {
        $actor = auth()->user();

        try {
            if (! $actor instanceof User) {
                throw CannotSuggestSiteTextChangeException::becauseUserIsNotAllowed();
            }

            app(RevertSiteTextSuggestionAction::class)->handle($actor, $id);
        } catch (CannotSuggestSiteTextChangeException $exception) {
            $this->dispatch('rg-admin-toast', message: $exception->getMessage(), tone: 'error');

            return;
        }

        $this->dispatch('rg-admin-toast', message: 'Reverted: the change back is accepted and waits under Accepted to be put in a batch.', tone: 'success');
    }

    /** The batch as the file the release is made from, made now from what is in it. */
    public function download(mixed $id): ?StreamedResponse
    {
        $batch = is_int($id) || (is_string($id) && ctype_digit($id)) ? SiteTextBatch::query()->find((int) $id) : null;

        if ($batch === null) {
            $this->dispatch('rg-admin-toast', message: CannotSuggestSiteTextChangeException::becauseTheBatchIsUnknown()->getMessage(), tone: 'error');

            return null;
        }

        $file = app(SiteTextBatchFile::class);
        $json = $file->json($batch);

        return response()->streamDownload(function () use ($json): void {
            echo $json;
        }, $file->name($batch), ['Content-Type' => 'application/json; charset=UTF-8']);
    }

    public function startAnswer(mixed $id): void
    {
        $this->editing = null;
        $this->rejecting = null;
        $this->answering = self::idOf($id);
        $question = $this->answering === null ? null : SiteTextSuggestion::query()->find($this->answering);
        $this->noteSeen = $question === null ? '' : (string) app(SiteTextNotesQuery::class)->find($question->key)?->note;
        $this->answer = '';
        $this->keepAsNote = false;
        $this->resetErrorBag();
    }

    /** Answers the question being answered; the translator reads the answer in the line's row. */
    public function answerQuestion(): void
    {
        // Sent twice — a second click while the first was on its way — the second finds nothing to answer.
        if ($this->answering === null) {
            return;
        }

        $actor = auth()->user();

        try {
            if (! $actor instanceof User) {
                throw CannotSuggestSiteTextChangeException::becauseUserIsNotAllowed();
            }

            app(AnswerSiteTextQuestionAction::class)->handle($actor, $this->answering, $this->answer, $this->keepAsNote, $this->noteSeen);
        } catch (CannotSuggestSiteTextChangeException $exception) {
            if ($exception->reason === CannotSuggestSiteTextChangeException::REASON_NO_ANSWER) {
                $this->addError('answer', $exception->getMessage());

                return;
            }

            // The line left the release while the answer was written: it is sent again without the note.
            if ($exception->reason === CannotSuggestSiteTextChangeException::REASON_UNKNOWN_TEXT && $this->keepAsNote) {
                $this->keepAsNote = false;
                $this->addError('answer', 'This line is no longer in the release, so the answer cannot be its note. Send it as an answer alone.');

                return;
            }

            // The note changed while the answer was written: nothing is lost, the note as it is now is shown.
            if ($exception->reason === CannotSuggestSiteTextChangeException::REASON_NOTE_CHANGED) {
                $question = SiteTextSuggestion::query()->find($this->answering);
                $this->noteSeen = $question === null ? '' : (string) app(SiteTextNotesQuery::class)->find($question->key)?->note;
                $this->addError('answer', 'Someone changed the line’s note while you wrote this: read it again above, then send.');

                return;
            }

            $this->dispatch('rg-admin-toast', message: $exception->getMessage(), tone: 'error');
            $this->cancel();

            return;
        }

        $note = $this->keepAsNote;
        $this->cancel();
        $this->dispatch('rg-admin-toast', message: $note ? 'Answered, and kept as the line’s note for every translator.' : 'Answered. The translator reads it in the line’s row.', tone: 'success');
    }

    public function cancel(): void
    {
        $this->editing = null;
        $this->rejecting = null;
        $this->answering = null;
        $this->resetErrorBag();
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $query = app(SiteTextSuggestionsQuery::class);
        $batches = app(SiteTextBatchesQuery::class);
        $language = (string) $this->language;
        $batch = $this->batch === '' ? null : (int) $this->batch;
        $counts = [...$query->counts($language), 'batches' => $batches->count($language)];
        $catalog = app(SiteTextCatalog::class);
        $notes = $this->tab === 'waiting' ? app(SiteTextNotesQuery::class)->all() : [];
        $busy = [];
        $latest = [];
        $list = fn (): LengthAwarePaginator => $this->tab === 'batches'
            ? $batches->paginate($language, (int) $this->pageNumber)
            : $query->paginate((string) $this->tab, $language, (int) $this->pageNumber, $this->tab === 'accepted' ? $batch : null);
        $paginator = $list();

        // The last page emptied while earlier ones still have some: show the last one there is.
        if ($paginator->total() > 0 && $paginator->currentPage() > $paginator->lastPage()) {
            $this->pageNumber = $paginator->lastPage();
            $paginator = $list();
        }

        // The Batches tab lists batches, every other tab suggestions.
        $made = array_filter($paginator->items(), fn (SiteTextBatch|SiteTextSuggestion $listed): bool => $listed instanceof SiteTextBatch);
        $suggestions = array_filter($paginator->items(), fn (SiteTextBatch|SiteTextSuggestion $listed): bool => $listed instanceof SiteTextSuggestion);

        // History: a change on the site is offered Revert only while no other change to its line waits.
        if ($this->tab === 'history') {
            $busy = $query->linesWithAChangeWaiting($suggestions);
            $latest = $query->lastOnTheSiteOf($suggestions);
        }

        return [
            'tabs' => collect(self::TABS)->map(fn (string $label, string $id): array => [
                'id' => $id,
                'label' => $label,
                'count' => number_format($counts[$id]),
                'href' => self::getUrl(array_filter(['tab' => $id === 'waiting' ? null : $id, 'language' => $language === '' ? null : $language])),
                // A tab is a real address: a click with a modifier key opens it in a new tab, as the browser does.
                'attributes' => ['x-on:click' => "if (! (\$event.metaKey || \$event.ctrlKey || \$event.shiftKey || \$event.altKey)) { \$event.preventDefault(); \$wire.\$set('tab', '{$id}') }"],
            ])->values()->all(),
            'languages' => self::languageOptions(),
            'paginator' => $paginator,
            'rows' => $this->tab === 'batches'
                ? array_map(fn (SiteTextBatch $batch): array => $this->batchRow($batch, $language), $made)
                : array_map(fn (SiteTextSuggestion $suggestion): array => self::row($suggestion, $catalog, $notes, $busy, $latest), $suggestions),
            // Accepted: how many wait to be put in a batch, and the batch narrowed to.
            'unbatched' => $this->tab === 'accepted' ? $query->unbatchedCount($language) : 0,
            'batch' => $batch,
        ];
    }

    /**
     * One suggestion as its row shows it, with whether the line still reads as
     * when it was suggested — a release may have changed it since.
     *
     * @param  array<string, SiteTextNote>  $notes
     * @param  list<string>  $busy  the lines with a change waiting or accepted (SiteTextSuggestionsQuery::line())
     * @param  list<int>  $latest  the Live suggestions that are their line's last on the site
     * @return array<string, mixed>
     */
    private static function row(SiteTextSuggestion $suggestion, SiteTextCatalog $catalog, array $notes = [], array $busy = [], array $latest = []): array
    {
        $english = $suggestion->kind === SiteTextSuggestionKind::English;
        $locales = app(LocaleManager::class);
        $text = $catalog->find($suggestion->key, $english ? (string) array_key_first(TranslationCenterPage::targets()) : $suggestion->locale);

        return [
            'id' => $suggestion->id,
            'locale' => $suggestion->locale,
            'language' => $english ? 'English' : $locales->label($suggestion->locale),
            'direction' => $locales->direction($suggestion->locale),
            'key' => $suggestion->key,
            'area' => $text !== null ? SiteTextCatalog::areaLabel($text->catalog) : null,
            'english' => $english ? null : $text?->english,
            'current' => $suggestion->current,
            'proposed' => $suggestion->proposed,
            'accepted' => $suggestion->accepted,
            'why' => $suggestion->why,
            'fromAi' => $suggestion->from_ai,
            'question' => $suggestion->kind === SiteTextSuggestionKind::Question,
            'answer' => $suggestion->answer,
            // A question's line's note, which keeping the answer as the note replaces.
            'note' => $suggestion->kind === SiteTextSuggestionKind::Question ? ($notes[$suggestion->key]->note ?? null) : null,
            'reason' => $suggestion->reason,
            'status' => $suggestion->status,
            'author' => $suggestion->author?->name,
            'decider' => $suggestion->decider?->name,
            'when' => $suggestion->created_at->format('j M Y'),
            'decidedWhen' => $suggestion->decided_at?->format('j M Y'),
            'batch' => $suggestion->batch_id,
            // Open, but a release changed the line since: accepting it closes it instead.
            'outdated' => $suggestion->status === SiteTextSuggestionStatus::Open && $suggestion->isOutdatedFor($text),
            // Accepted: whether the running release reads it yet, still reads what it read, or something else.
            // "english": the release reads it, over English changed since it was accepted — not on the site as reviewed.
            'release' => $suggestion->status === SiteTextSuggestionStatus::Accepted
                ? ($suggestion->releaseState($text) === 'live' && ! $suggestion->isOnTheSiteAsReviewed($text) ? 'english' : $suggestion->releaseState($text))
                : null,
            'reads' => $text === null ? null : ($english ? $text->english : $text->translation),
            'lineGone' => $text === null,
            // On the site, still read as it left the line, not one that added it, and nothing else waiting for
            // the line: Revert can take it back. The Action asks again, for a change sent meanwhile.
            'revertable' => $suggestion->status === SiteTextSuggestionStatus::Live && $suggestion->current !== '' && $suggestion->isOnTheSiteAsReviewed($text)
                && ! in_array(SiteTextSuggestionsQuery::line($suggestion), $busy, true)
                // Only the line's last change on the site: an earlier one reading the same would put back the wrong text.
                && in_array($suggestion->id, $latest, true),
            'siteTextsUrl' => $english ? null : SiteTextsPage::getUrl(['locale' => $suggestion->locale, 'key' => $suggestion->key]),
        ];
    }

    /**
     * One batch as the Batches tab shows it: its number, who made it and when,
     * how many changes it holds and in which languages.
     *
     * @return array<string, mixed>
     */
    private function batchRow(SiteTextBatch $batch, string $language): array
    {
        $locales = $batch->suggestions->countBy('locale')->sortKeys();

        return [
            'id' => $batch->id,
            'by' => $batch->creator?->name,
            'when' => $batch->created_at->format('j M Y'),
            'changes' => $batch->suggestions->count(),
            'live' => $batch->suggestions->where('status', SiteTextSuggestionStatus::Live)->count(),
            'languages' => $locales->map(fn (int $count, string $locale): string => "{$locale} {$count}")->values()->implode(' · '),
            'showUrl' => self::getUrl(array_filter(['tab' => 'accepted', 'batch' => $batch->id, 'language' => $language === '' ? null : $language])),
        ];
    }

    /** @return list<array<string, string>> every language a suggestion can be in, English first */
    private static function languageOptions(): array
    {
        $options = [['value' => '', 'label' => 'All languages', 'trigger' => 'All'], ['value' => TranslationCatalogInspector::REFERENCE_LOCALE, 'label' => 'English']];

        foreach (TranslationCenterPage::targets() as $code => $target) {
            $options[] = ['value' => $code, 'label' => "{$target['label']} — {$target['native']}"];
        }

        return $options;
    }

    /** A suggestion's id as the browser sent it, or null for anything else. */
    private static function idOf(mixed $id): ?int
    {
        return is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : null;
    }

    /** @param  callable(DecideSiteTextSuggestionAction, User): mixed  $decision */
    private function decide(mixed $id, callable $decision, string $done): void
    {
        $actor = auth()->user();

        try {
            if (! $actor instanceof User) {
                throw CannotSuggestSiteTextChangeException::becauseUserIsNotAllowed();
            }

            $decision(app(DecideSiteTextSuggestionAction::class), $actor);
        } catch (CannotSuggestSiteTextChangeException $exception) {
            // A text that will not do is said beside the edit it came from; a plain Accept's is a toast.
            if ($exception->isAboutTheText() && $this->editing !== null && $this->editing === self::idOf($id)) {
                $this->addError('edited', $exception->getMessage());

                return;
            }

            if (in_array($exception->reason, [CannotSuggestSiteTextChangeException::REASON_NO_REASON, CannotSuggestSiteTextChangeException::REASON_REASON_TOO_LONG], true)) {
                $this->addError('reason', $exception->getMessage());

                return;
            }

            $this->dispatch('rg-admin-toast', message: $exception->getMessage(), tone: 'error');
            $this->cancel();

            return;
        }

        $this->cancel();
        $this->dispatch('rg-admin-toast', message: $done, tone: 'success');
    }

    /** Whatever a link or a forged update put here, read as something the page offers. */
    private function normalize(): void
    {
        $this->tab = is_string($this->tab) && array_key_exists($this->tab, self::TABS) ? $this->tab : 'waiting';
        $this->language = is_string($this->language) && in_array($this->language, array_column(self::languageOptions(), 'value'), true) ? $this->language : '';
        $this->pageNumber = ListPageNumber::from($this->pageNumber);
        $this->batch = $this->tab === 'accepted' && (is_int($this->batch) || (is_string($this->batch) && ctype_digit($this->batch))) ? (string) $this->batch : '';
    }
}
