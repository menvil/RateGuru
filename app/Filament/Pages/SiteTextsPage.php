<?php

namespace App\Filament\Pages;

use App\Actions\Translations\AskAboutSiteTextAction;
use App\Actions\Translations\DecideSiteTextSuggestionAction;
use App\Actions\Translations\DraftSiteTextTranslationAction;
use App\Actions\Translations\MarkSiteTextReviewedAction;
use App\Actions\Translations\ReopenSiteTextReviewAction;
use App\Actions\Translations\SaveSiteTextNoteAction;
use App\Actions\Translations\SuggestSiteTextChangeAction;
use App\Enums\SiteTextSuggestionKind;
use App\Enums\SiteTextSuggestionStatus;
use App\Exceptions\Translations\CannotReviewSiteTextException;
use App\Exceptions\Translations\CannotSuggestSiteTextChangeException;
use App\Models\SiteTextNote;
use App\Models\SiteTextReview;
use App\Models\SiteTextSuggestion;
use App\Models\User;
use App\Queries\Translations\SiteTextNotesQuery;
use App\Queries\Translations\SiteTextReviewsQuery;
use App\Queries\Translations\SiteTextSuggestionsQuery;
use App\Support\Locale\PluralForms;
use App\Support\Translations\EnglishChange;
use App\Support\Translations\ProjectTranslationCatalog;
use App\Support\Translations\ProjectTranslationUnit;
use App\Support\Translations\SiteText;
use App\Support\Translations\SiteTextCatalog;
use App\Support\Translations\SiteTextMailPreview;
use App\Support\Translations\SiteTextReviewStatus;
use App\Support\Translations\SiteTextUsages;
use App\Support\Translations\TranslationCatalogInspector;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;

/**
 * Translation Center's second list: the application's own text — menus,
 * buttons, emails, errors — one target language at a time, English beside
 * the language's text (SiteTextCatalog). Project content is the first list
 * (TranslationCenterPage); the two share the navigation item, the target
 * language and the tabs between them.
 *
 * These lines are read from the release's files and change only with a
 * release, so nothing here writes them: the page shows what visitors of each
 * language read now, where each line appears and what every other language
 * says, so it can be checked — and a line checked is marked so (Looks right,
 * MarkSiteTextReviewedAction), on the English and the text it was checked on.
 * A release that changes either since shows the line as changed since review,
 * with what changed (SiteTextReviewStatus).
 *
 * The target language is the page's one piece of server state, in the URL
 * (`?locale=`), as on the first list. Every line of it comes with the page
 * once, as data — its text, never its markup — and the browser draws a page
 * of PER_PAGE rows at a time from it: the search, the area, Not reviewed /
 * Changed / All and the page are the browser's, over every line, kept in the
 * URL with replaceState. The context drawer asks for one line's details
 * when it opens, and Looks right sends one line's key, language and the
 * fingerprint of the text it showed, the row then updated from the answer.
 *
 * @phpstan-import-type TargetLanguage from TranslationCenterPage
 */
final class SiteTextsPage extends Page
{
    /** How long a search kept in the URL may be. */
    public const QUERY_LIMIT = TranslationCenterPage::QUERY_LIMIT;

    /** Not reviewed / Changed / Reviewed / All, as the URL carries them; All is the default. */
    public const MODES = ['all', SiteTextReviewStatus::UNREVIEWED, SiteTextReviewStatus::CHANGED, SiteTextReviewStatus::REVIEWED];

    /** How many lines the list draws at once; the rest wait on their own pages, searched all the same. */
    public const PER_PAGE = 25;

    protected string $view = 'filament.pages.site-texts';

    // A screen drawn in Admin v2 brings its own header band and gutter.
    protected Width|string|null $maxContentWidth = 'rg-admin-main';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = 'Translation Center';

    protected static ?string $slug = 'translation-center/site-texts';

    /** The target language, as on Translation Center's first list; anything else opens the default one. */
    #[Url(keep: true)]
    public mixed $locale = null;

    /**
     * How many items the first list shows, for its tab: counted once, when the
     * page opens, as it reads all the project's content — never again on each
     * language chosen, which does not change it.
     */
    #[Locked]
    public int $projectItems = 0;

    public static function canAccess(): bool
    {
        return TranslationCenterPage::canAccess();
    }

    public function mount(): void
    {
        $this->updatedLocale();
        $this->projectItems = count(array_filter(app(ProjectTranslationCatalog::class)->units(), fn (ProjectTranslationUnit $unit): bool => $unit->requiresTranslation()));
    }

    public function updatedLocale(): void
    {
        $this->locale = TranslationCenterPage::target($this->locale);
    }

    /**
     * Looks right: records the check of one line in one language, as the row
     * showed it. The browser sends the key, the language and the fingerprint
     * of the text it drew, and updates the row from the answer; nothing on the
     * page is re-rendered.
     *
     * @return array{reviewed: true, review: array{state: string, stamp: ?string, by: ?string, when: ?string, note: string}}|array{reviewed: false, error: string}
     */
    #[Renderless]
    public function markReviewed(mixed $key = null, mixed $locale = null, mixed $fingerprint = null): array
    {
        $user = auth()->user();

        try {
            if (! $user instanceof User) {
                throw CannotReviewSiteTextException::becauseUserIsNotAllowed();
            }

            $review = app(MarkSiteTextReviewedAction::class)->handle($user, $key, $locale, $fingerprint);
        } catch (CannotReviewSiteTextException $exception) {
            return ['reviewed' => false, 'error' => $exception->getMessage()];
        }

        return ['reviewed' => true, 'review' => self::reviewNote(SiteTextReviewStatus::reviewed($review))];
    }

    /**
     * Review again: takes back the check of one line in one language, so it is
     * Not reviewed again; the row is updated from the answer, as after Looks
     * right.
     *
     * @return array{reopened: true, review: array{state: string, stamp: ?string, by: ?string, when: ?string, note: string}}|array{reopened: false, error: string}
     */
    #[Renderless]
    public function reviewAgain(mixed $key = null, mixed $locale = null, mixed $fingerprint = null, mixed $stamp = null): array
    {
        $user = auth()->user();

        try {
            if (! $user instanceof User) {
                throw CannotReviewSiteTextException::becauseUserIsNotAllowed();
            }

            $text = app(ReopenSiteTextReviewAction::class)->handle($user, $key, $locale, $fingerprint, $stamp);
        } catch (CannotReviewSiteTextException $exception) {
            return ['reopened' => false, 'error' => $exception->getMessage()];
        }

        return ['reopened' => true, 'review' => self::reviewNote(SiteTextReviewStatus::of($text, null))];
    }

    /**
     * Suggest change: proposes a new text for one line — its translation into
     * the language on the page, or its English — with why. The browser sends
     * the line, the language, the kind, the text form by form — or, drafted by
     * the AI, its forms joined in the language's own order — the reason, the
     * fingerprint of the text it showed and whether it started from an AI draft, and shows the suggestion from the
     * answer; nothing on the page is re-rendered, and nothing on the site
     * changes: an administrator decides, and a release brings it.
     *
     * @return array{suggested: true, mine: array<string, mixed>}|array{suggested: false, error: string, field: bool}
     */
    #[Renderless]
    public function suggestChange(mixed $key = null, mixed $locale = null, mixed $kind = null, mixed $text = null, mixed $why = null, mixed $fingerprint = null, mixed $fromAi = false): array
    {
        $user = auth()->user();

        try {
            if (! $user instanceof User) {
                throw CannotSuggestSiteTextChangeException::becauseUserIsNotAllowed();
            }

            $suggestion = app(SuggestSiteTextChangeAction::class)->handle($user, $key, $locale, $kind, $text, $why, $fingerprint, $fromAi);
        } catch (CannotSuggestSiteTextChangeException $exception) {
            return ['suggested' => false, 'error' => $exception->getMessage(), 'field' => $exception->isAboutTheText()];
        }

        return ['suggested' => true, 'mine' => self::mine($suggestion)];
    }

    /**
     * AI translate and Suggest alternative: the translation engine's draft of
     * one line in the page's language, form by form, with what to call each
     * form. The browser puts it in the line's form, where the translator reads
     * it before sending it as their suggestion; nothing is stored here.
     *
     * @return array{drafted: true, forms: list<string>, names: list<string>, by: string}|array{drafted: false, error: string}
     */
    #[Renderless]
    public function aiDraft(mixed $key = null, mixed $locale = null, mixed $fingerprint = null): array
    {
        $user = auth()->user();

        try {
            if (! $user instanceof User) {
                throw CannotSuggestSiteTextChangeException::becauseUserIsNotAllowed();
            }

            $draft = app(DraftSiteTextTranslationAction::class)->handle($user, $key, $locale, $fingerprint);
        } catch (CannotSuggestSiteTextChangeException $exception) {
            return ['drafted' => false, 'error' => $exception->getMessage()];
        }

        return [
            'drafted' => true,
            'forms' => $draft->forms,
            'names' => $draft->names === [] ? ['Any number'] : $draft->names,
            'by' => implode(' · ', array_filter([$draft->provider, $draft->model])),
        ];
    }

    /**
     * Ask: a question about one line, without proposing text, for an
     * administrator to answer; shown in the row from the answer, as a
     * suggestion is.
     *
     * @return array{asked: true, mine: array<string, mixed>}|array{asked: false, error: string, field: bool}
     */
    #[Renderless]
    public function askQuestion(mixed $key = null, mixed $locale = null, mixed $question = null, mixed $fingerprint = null): array
    {
        $user = auth()->user();

        try {
            if (! $user instanceof User) {
                throw CannotSuggestSiteTextChangeException::becauseUserIsNotAllowed();
            }

            $asked = app(AskAboutSiteTextAction::class)->handle($user, $key, $locale, $question, $fingerprint);
        } catch (CannotSuggestSiteTextChangeException $exception) {
            return ['asked' => false, 'error' => $exception->getMessage(), 'field' => $exception->isAboutTheText()];
        }

        return ['asked' => true, 'mine' => self::mine($asked)];
    }

    /**
     * The note for translators on a line, written in the drawer by an
     * administrator; an empty one takes it away.
     *
     * @return array{saved: true, note: ?array{text: string, by: ?string, when: string}}|array{saved: false, error: string}
     */
    #[Renderless]
    public function saveNote(mixed $key = null, mixed $note = null, mixed $was = null): array
    {
        $user = auth()->user();

        try {
            if (! $user instanceof User) {
                throw CannotSuggestSiteTextChangeException::becauseUserIsNotAllowed();
            }

            $saved = app(SaveSiteTextNoteAction::class)->handle($user, $key, $note, is_string($was) ? $was : '');
        } catch (CannotSuggestSiteTextChangeException $exception) {
            return ['saved' => false, 'error' => $exception->getMessage()];
        }

        return ['saved' => true, 'note' => $saved === null ? null : self::noteView($saved)];
    }

    /**
     * Withdraw: its author takes a suggestion back while it waits; the answer
     * says what of theirs the row shows now, in the page's language — an
     * earlier suggestion, decided, shows again.
     *
     * @return array{withdrawn: bool, error?: string, mine?: list<array<string, mixed>>|null}
     */
    #[Renderless]
    public function withdrawSuggestion(mixed $id = null, mixed $locale = null): array
    {
        $user = auth()->user();

        try {
            if (! $user instanceof User) {
                throw CannotSuggestSiteTextChangeException::becauseUserIsNotAllowed();
            }

            $withdrawn = app(DecideSiteTextSuggestionAction::class)->withdraw($user, $id);
        } catch (CannotSuggestSiteTextChangeException $exception) {
            return ['withdrawn' => false, 'error' => $exception->getMessage()];
        }

        $locale = is_string($locale) && array_key_exists($locale, TranslationCenterPage::targets()) ? $locale : null;
        $mine = $locale === null ? [] : (app(SiteTextSuggestionsQuery::class)->latestOf($user, $locale)[$withdrawn->key] ?? []);

        return ['withdrawn' => true, 'mine' => $locale === null ? null : array_map(self::mine(...), $mine)];
    }

    /**
     * The email a line of mail text belongs to, in the language given, the
     * line marked: asked for when the drawer's Preview the email is pressed,
     * as drawing an email is more than the drawer needs to open. Null for a
     * key, a language or a line that has none.
     *
     * @return array{subject: array{0: string, 1: string, 2: string}, html: string, marked: bool, unmarked: ?string}|null
     */
    #[Renderless]
    public function mailPreview(mixed $key = null, mixed $locale = null): ?array
    {
        $target = TranslationCenterPage::targets()[is_string($locale) ? $locale : ''] ?? null;
        $text = $target === null ? null : app(SiteTextCatalog::class)->find($key, $target['code']);

        return $text === null ? null : app(SiteTextMailPreview::class)->render($text, $target['code']);
    }

    /**
     * What the context drawer shows for one line, read when it opens: where
     * the code names it, its English and its text in the target language form
     * by form, what it has to keep, and what every other language says. Null
     * for a key or a language that is not one now.
     *
     * @return array<string, mixed>|null
     */
    #[Renderless]
    public function context(mixed $key = null, mixed $locale = null): ?array
    {
        $targets = TranslationCenterPage::targets();
        $target = $targets[is_string($locale) ? $locale : ''] ?? null;
        $catalog = app(SiteTextCatalog::class);
        $text = $target === null ? null : $catalog->find($key, $target['code']);

        if ($target === null || $text === null) {
            return null;
        }

        $usages = app(SiteTextUsages::class)->of($text->key);
        $forms = app(PluralForms::class);
        $others = [];

        foreach ($targets as $code => $language) {
            $other = $code === $target['code'] ? null : $catalog->find($text->key, $code);

            if ($other !== null && $other->translation !== null) {
                $others[] = [
                    'code' => $code,
                    'dir' => $language['direction'],
                    'flag' => $language['flag'],
                    'label' => "{$language['label']} — {$language['native']}",
                    'search' => mb_strtolower("{$code} {$language['label']} {$language['native']} {$other->translation}"),
                    // Shown as the target language is: escaped, each :placeholder isolated left to right.
                    'html' => implode(' | ', array_map(self::marked(...), $other->translationForms())),
                ];
            }
        }

        return [
            'key' => $text->key,
            'area' => SiteTextCatalog::areaLabel($text->catalog),
            'areaText' => SiteTextCatalog::areaDescription($text->catalog),
            'usages' => $usages,
            'usageNote' => $usages !== [] ? null : (in_array($text->catalog, SiteTextCatalog::READ_BY_LARAVEL, true)
                ? 'Laravel reads this line itself, so no file of the site names it.'
                : 'No file writes this key out whole: the code may put it together from parts, or nothing reads it any more. Search the code for its last part.'),
            'target' => "{$target['label']} — {$target['native']} · {$target['code']}",
            'targetCode' => $target['code'],
            'dir' => $target['direction'],
            'english' => self::forms($text->englishForms(), $forms->names(TranslationCatalogInspector::REFERENCE_LOCALE, $text->english), $text->isPlural()),
            'translation' => self::forms($text->translationForms(), $forms->names($target['code'], (string) $text->translation), $text->isPlural()),
            'plural' => $text->isPlural(),
            'formCounts' => $text->isPlural()
                ? 'English '.count($text->englishForms()).' · '.$target['label'].' '.($text->isMissing() ? 'missing' : count($text->translationForms()).' of '.$forms->count($target['code']))
                : null,
            'placeholders' => $text->placeholders(),
            'others' => $others,
            'sameAsEnglish' => $text->isSameAsEnglish(),
            'missing' => $text->isMissing(),
            'review' => self::reviewNote(SiteTextReviewStatus::of($text, app(SiteTextReviewsQuery::class)->find($target['code'], $text->key))),
            // The text the check above is about, for the browser to tell it from the text its row shows.
            'fingerprint' => $text->fingerprint(),
            'mail' => app(SiteTextMailPreview::class)->supports($text->key),
            'note' => ($note = app(SiteTextNotesQuery::class)->find($text->key)) === null ? null : self::noteView($note),
            'canEditNote' => Gate::allows('manage-project-settings'),
        ];
    }

    /**
     * Translation Center's tabs: the project's own content, then the site's
     * text, each with how many lines it lists, in the language being shown.
     *
     * @return list<array{id: string, label: string, count: string, href: string}>
     */
    public static function tabs(string $locale, int $projectItems, int $siteTexts): array
    {
        return [
            ['id' => 'project', 'label' => 'Project content', 'count' => number_format($projectItems), 'href' => TranslationCenterPage::getUrl(['locale' => $locale])],
            ['id' => 'site', 'label' => 'Site texts', 'count' => number_format($siteTexts), 'href' => self::getUrl(['locale' => $locale])],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $targets = TranslationCenterPage::targets();
        $locale = TranslationCenterPage::target($this->locale);

        if ($locale === null) {
            return ['target' => null];
        }

        $target = $targets[$locale];
        $catalog = app(SiteTextCatalog::class);
        $texts = $catalog->texts($locale);
        $forms = app(PluralForms::class);
        $reviews = app(SiteTextReviewsQuery::class)->forLocale($locale);
        $suggestions = app(SiteTextSuggestionsQuery::class);
        // What waits on each line, anyone's, is for whoever decides it, beside the link to where they do.
        $decides = SiteTextSuggestionsPage::canAccess();
        $waiting = $decides ? $suggestions->waitingOn($locale) : [];
        $viewer = auth()->user();
        $mine = $viewer instanceof User ? $suggestions->latestOf($viewer, $locale) : [];
        $notes = app(SiteTextNotesQuery::class)->all();
        $lines = [];

        foreach ($texts as $text) {
            $lines[] = [
                ...self::line($text, $target, $forms, SiteTextReviewStatus::of($text, $reviews[$text->key] ?? null)),
                'waiting' => $waiting[$text->key] ?? 0,
                'mine' => array_map(self::mine(...), $mine[$text->key] ?? []),
                'lineNote' => $notes[$text->key]->note ?? null,
            ];
        }

        $states = array_count_values(array_column($lines, 'state'));

        return [
            'target' => $target,
            'options' => self::targetOptions($targets, count($texts)),
            // Every line, for the browser to search and to draw a page of: the text itself, never its markup.
            'lines' => $lines,
            'stats' => [
                'total' => count($lines),
                'same' => count(array_filter($texts, fn (SiteText $text): bool => $text->isSameAsEnglish())),
                'missing' => count(array_filter($texts, fn (SiteText $text): bool => $text->isMissing())),
                'reviewed' => $states[SiteTextReviewStatus::REVIEWED] ?? 0,
                'unreviewed' => $states[SiteTextReviewStatus::UNREVIEWED] ?? 0,
                'changed' => $states[SiteTextReviewStatus::CHANGED] ?? 0,
            ],
            'areas' => self::areaOptions($catalog, $texts),
            'filters' => self::requestedFilters($catalog),
            'tabs' => self::tabs($locale, $this->projectItems, count($lines)),
            'client' => [
                'locale' => $locale,
                'label' => $target['label'],
                'direction' => $target['direction'],
                'areas' => $catalog->catalogs(),
                'areaLabels' => array_combine($catalog->catalogs(), array_map(SiteTextCatalog::areaLabel(...), $catalog->catalogs())),
                'queryLimit' => self::QUERY_LIMIT,
                'modes' => self::MODES,
                'perPage' => self::PER_PAGE,
                // The forms a new translation of a line with a number takes, named, for a line the language lacks.
                'formNames' => $forms->names($locale, implode('|', array_fill(0, $forms->count($locale), 'x'))),
                'suggestionsUrl' => $decides ? SiteTextSuggestionsPage::getUrl(['language' => $locale]) : null,
            ],
        ];
    }

    /**
     * One line as the browser draws its row: its text form by form, never as
     * markup — the browser escapes it and marks its placeholders as marked()
     * does — with its check, and, once a release changed it since, what
     * changed. The few lines that changed since their check bring that change
     * drawn, as Project content draws it.
     *
     * @param  TargetLanguage  $target
     * @return array<string, mixed>
     */
    private static function line(SiteText $text, array $target, PluralForms $forms, SiteTextReviewStatus $status): array
    {
        $checked = $status->review;
        $change = $status->englishChanged && $checked !== null ? EnglishChange::between($checked->english, $text->english) : null;

        return [
            'key' => $text->key,
            'area' => $text->catalog,
            'plural' => $text->isPlural(),
            'placeholders' => $text->placeholders(),
            'english' => self::named($text->englishForms(), $forms->names(TranslationCatalogInspector::REFERENCE_LOCALE, $text->english), $text->isPlural()),
            'translation' => self::named($text->translationForms(), $forms->names($target['code'], (string) $text->translation), $text->isPlural()),
            'same' => $text->isSameAsEnglish(),
            'missing' => $text->isMissing(),
            'fingerprint' => $text->fingerprint(),
            ...self::reviewNote($status),
            // What a release changed since the line was checked: the English sentence by sentence, the language's text whole.
            'change' => $change === null ? null : view('filament.pages.translation-center.english-change', ['change' => $change])->render(),
            'checked' => $status->translationChanged && $checked !== null
                ? self::named((new SiteText($text->key, $text->catalog, $text->english, $checked->translation))->translationForms(), $forms->names($target['code'], $checked->translation), $text->isPlural())
                : null,
        ];
    }

    /**
     * The viewer's own latest suggestion of one kind on a line, as the row says it: what
     * was proposed, whether it waits, was accepted — as accepted, which may be
     * an administrator's edit — or not, and why not.
     *
     * @return array{id: int, kind: string, proposed: string, note: string, open: bool, answer?: ?string}
     */
    private static function mine(SiteTextSuggestion $suggestion): array
    {
        $english = $suggestion->kind === SiteTextSuggestionKind::English;

        if ($suggestion->kind === SiteTextSuggestionKind::Question) {
            // The question first, then the answer under it once there is one.
            return [
                'id' => $suggestion->id,
                'kind' => $suggestion->kind->value,
                'proposed' => (string) $suggestion->why,
                'answer' => $suggestion->answer,
                'open' => $suggestion->status === SiteTextSuggestionStatus::Open,
                'note' => 'Your question · '.($suggestion->status === SiteTextSuggestionStatus::Answered ? 'answered' : 'waiting for an answer'),
            ];
        }

        return [
            'id' => $suggestion->id,
            'kind' => $suggestion->kind->value,
            // Form by form, as the row draws the line: without the conditions it chooses them by.
            'proposed' => implode(' | ', array_map(PluralForms::text(...), explode('|', $suggestion->accepted ?? $suggestion->proposed))),
            'open' => $suggestion->status === SiteTextSuggestionStatus::Open,
            'note' => ($english ? 'Your English suggestion' : 'Your suggestion').' · '.match ($suggestion->status) {
                SiteTextSuggestionStatus::Open => 'waiting for an administrator',
                SiteTextSuggestionStatus::Accepted => 'accepted, it comes with a release',
                SiteTextSuggestionStatus::Rejected => 'not accepted: '.$suggestion->reason,
                SiteTextSuggestionStatus::Outdated => 'closed: a release changed the line first',
                SiteTextSuggestionStatus::Superseded => 'closed: another suggestion was accepted',
                SiteTextSuggestionStatus::Withdrawn => 'withdrawn',
                SiteTextSuggestionStatus::Live => 'on the site',
                SiteTextSuggestionStatus::Answered => 'answered: '.$suggestion->answer,
            },
        ];
    }

    /** @return array{text: string, by: ?string, when: string} a line's note for translators, and who wrote it when */
    private static function noteView(SiteTextNote $note): array
    {
        return ['text' => $note->note, 'by' => $note->author?->name, 'when' => $note->updated_at->format('j M Y')];
    }

    /**
     * A line's check as the row and the drawer say it: its state, who made it
     * and when, and a note that reads on its own.
     *
     * @return array{state: string, stamp: ?string, by: ?string, when: ?string, note: string}
     */
    private static function reviewNote(SiteTextReviewStatus $status): array
    {
        $review = $status->review !== null ? self::reviewer($status->review) : ['by' => null, 'when' => null];
        $who = $review['by'] ?? 'someone';

        return [
            'state' => $status->state,
            // Which check the row shows, so Review again takes back that one and no other.
            'stamp' => $status->review?->stamp(),
            ...$review,
            'note' => match ($status->state) {
                SiteTextReviewStatus::REVIEWED => "Checked by {$who} · {$review['when']}",
                SiteTextReviewStatus::CHANGED => match (true) {
                    $status->englishChanged && $status->translationChanged => "The English and this text changed since {$who} checked it",
                    $status->englishChanged => "The English changed since {$who} checked it",
                    default => "This text changed since {$who} checked it",
                },
                SiteTextReviewStatus::MISSING => 'Visitors read the English text',
                default => 'Nobody has checked it yet',
            },
        ];
    }

    /** @return array{by: ?string, when: string} who checked a line, by name — none once that account is gone — and on which day */
    private static function reviewer(SiteTextReview $review): array
    {
        return ['by' => $review->reviewer?->name, 'when' => $review->reviewed_at->format('j M Y')];
    }

    /**
     * A line's forms, each with the numbers it is chosen for — a line with a
     * number written in one form named too, as shown for any number; a line
     * without a number is one form with no name.
     *
     * @param  list<string>  $texts
     * @param  list<string>  $names
     * @return list<array{name: ?string, text: string, html: string}>
     */
    private static function forms(array $texts, array $names, bool $plural): array
    {
        return array_map(fn (array $form): array => [...$form, 'html' => self::marked($form['text'])], self::named($texts, $names, $plural));
    }

    /**
     * A line's forms as forms() names them, the text alone: what a row is
     * drawn from in the browser.
     *
     * @param  list<string>  $texts
     * @param  list<string>  $names
     * @return list<array{name: ?string, text: string}>
     */
    private static function named(array $texts, array $names, bool $plural): array
    {
        return array_map(
            fn (string $text, int $index): array => ['name' => $plural || count($texts) > 1 ? ($names[$index] ?? null) : null, 'text' => $text],
            $texts,
            array_keys($texts),
        );
    }

    /**
     * A text as HTML with its :placeholders marked and isolated left to right:
     * escaped first, so nothing in the text is ever read as markup, then each
     * placeholder — letters, digits and underscores only, which escaping
     * leaves as they are — wrapped.
     */
    public static function marked(string $text): string
    {
        return (string) preg_replace('/:[a-zA-Z_][a-zA-Z0-9_]*/', '<bdi dir="ltr" class="rg-admin-site-text__placeholder">$0</bdi>', e($text));
    }

    /**
     * The target language combobox: every target, enabled or not, since every
     * installed language ships all of these lines.
     *
     * @param  array<string, TargetLanguage>  $targets
     * @return list<array<string, mixed>>
     */
    private static function targetOptions(array $targets, int $texts): array
    {
        return array_values(array_map(fn (array $target): array => [
            'value' => $target['code'],
            'label' => "{$target['label']} — {$target['native']}",
            'leading' => $target['flag'],
            'meta' => $target['code'].' · '.($target['enabled'] ? 'enabled' : 'disabled').' · '.number_format($texts).' texts',
            'badge' => $target['enabled']
                ? ['label' => 'Enabled', 'tone' => 'success', 'dot' => true]
                : ['label' => 'Disabled', 'tone' => 'neutral', 'dot' => false],
            'search' => "{$target['label']} {$target['native']} {$target['code']}",
        ], $targets));
    }

    /**
     * The area filter: all areas, then each catalog with how many lines it has.
     *
     * @param  list<SiteText>  $texts
     * @return list<array<string, string>>
     */
    private static function areaOptions(SiteTextCatalog $catalog, array $texts): array
    {
        $options = [['value' => '', 'label' => 'All areas', 'trigger' => 'All']];
        $counts = array_count_values(array_map(fn (SiteText $text): string => $text->catalog, $texts));

        foreach ($catalog->catalogs() as $name) {
            $options[] = [
                'value' => $name,
                'label' => SiteTextCatalog::areaLabel($name),
                'count' => number_format($counts[$name] ?? 0).' '.Str::plural('text', $counts[$name] ?? 0),
            ];
        }

        return $options;
    }

    /**
     * The filters the page was opened with, so its first response draws them
     * before the browser takes over.
     *
     * @return array{query: string, area: string, mode: string}
     */
    private static function requestedFilters(SiteTextCatalog $catalog): array
    {
        $query = request()->query('q');
        $area = request()->query('area');
        $mode = request()->query('mode');

        return [
            'query' => is_string($query) ? Str::limit(trim($query), self::QUERY_LIMIT, '') : '',
            'area' => is_string($area) && in_array($area, $catalog->catalogs(), true) ? $area : '',
            'mode' => in_array($mode, self::MODES, true) ? $mode : 'all',
        ];
    }
}
