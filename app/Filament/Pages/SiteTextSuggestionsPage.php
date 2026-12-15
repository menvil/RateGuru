<?php

namespace App\Filament\Pages;

use App\Actions\Translations\DecideSiteTextSuggestionAction;
use App\Enums\SiteTextSuggestionKind;
use App\Enums\SiteTextSuggestionStatus;
use App\Exceptions\Translations\CannotSuggestSiteTextChangeException;
use App\Filament\Support\AdminNavigationGroup;
use App\Filament\Support\ListPageNumber;
use App\Models\SiteTextSuggestion;
use App\Models\User;
use App\Queries\Translations\SiteTextSuggestionsQuery;
use App\Support\Locale\LocaleManager;
use App\Support\Translations\SiteTextCatalog;
use App\Support\Translations\TranslationCatalogInspector;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * Suggestions: the changes translators suggest to the site's own text, for an
 * administrator to decide. Waiting lists what is to be decided — accept as
 * proposed or edited, or reject with a reason the translator reads; Accepted
 * what waits for a release, with Undo accept; History what is closed. Each
 * tab can be narrowed to one language, English included.
 *
 * Nothing decided here changes the site: these lines come with a release.
 * Every decision is DecideSiteTextSuggestionAction's, on the suggestion read
 * again under a lock.
 */
final class SiteTextSuggestionsPage extends Page
{
    /** The tabs, in order, and their labels. */
    public const TABS = ['waiting' => 'Waiting', 'accepted' => 'Accepted', 'history' => 'History'];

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

    #[Url(as: 'page', except: 1)]
    public mixed $pageNumber = 1;

    /** The suggestion being rejected, and why. */
    #[Locked]
    public ?int $rejecting = null;

    public string $reason = '';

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
        return 'Waiting for a decision';
    }

    public function mount(): void
    {
        $this->normalize();
    }

    /** A new tab or language starts again from the first page. */
    public function updated(string $property): void
    {
        if (in_array($property, ['tab', 'language'], true)) {
            $this->pageNumber = 1;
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

    public function cancel(): void
    {
        $this->editing = null;
        $this->rejecting = null;
        $this->resetErrorBag();
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $query = app(SiteTextSuggestionsQuery::class);
        $language = (string) $this->language;
        $counts = $query->counts($language);
        $catalog = app(SiteTextCatalog::class);
        $paginator = $query->paginate((string) $this->tab, $language, (int) $this->pageNumber);

        // The last page emptied while earlier ones still have some: show the last one there is.
        if ($paginator->total() > 0 && $paginator->currentPage() > $paginator->lastPage()) {
            $this->pageNumber = $paginator->lastPage();
            $paginator = $query->paginate((string) $this->tab, $language, $this->pageNumber);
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
            'rows' => array_map(fn (SiteTextSuggestion $suggestion): array => self::row($suggestion, $catalog), $paginator->items()),
        ];
    }

    /**
     * One suggestion as its row shows it, with whether the line still reads as
     * when it was suggested — a release may have changed it since.
     *
     * @return array<string, mixed>
     */
    private static function row(SiteTextSuggestion $suggestion, SiteTextCatalog $catalog): array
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
            'reason' => $suggestion->reason,
            'status' => $suggestion->status,
            'author' => $suggestion->author?->name,
            'decider' => $suggestion->decider?->name,
            'when' => $suggestion->created_at->format('j M Y'),
            'decidedWhen' => $suggestion->decided_at?->format('j M Y'),
            // Open, but a release changed the line since: accepting it closes it instead.
            'outdated' => $suggestion->status === SiteTextSuggestionStatus::Open && $suggestion->isOutdatedFor($text),
            'siteTextsUrl' => $english ? null : SiteTextsPage::getUrl(['locale' => $suggestion->locale, 'key' => $suggestion->key]),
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
    }
}
