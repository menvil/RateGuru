<?php

namespace App\Filament\Pages;

use App\Actions\Translations\DiscardProjectTranslationGenerationAction;
use App\Actions\Translations\GenerateProjectTranslationSuggestionAction;
use App\Actions\Translations\ReadProjectTranslationGenerationAction;
use App\Actions\Translations\SaveProjectTranslationGenerationAction;
use App\Actions\Translations\StartProjectTranslationGenerationAction;
use App\Actions\Translations\UpdateProjectTranslationAction;
use App\Exceptions\Translations\CannotGenerateTranslationsException;
use App\Exceptions\Translations\CannotSaveTranslationException;
use App\Exceptions\Translations\CannotSuggestTranslationException;
use App\Filament\Support\AdminNavigationGroup;
use App\Filament\Support\TranslationSourceEditor;
use App\Models\ProjectTranslationSource;
use App\Models\User;
use App\Queries\Translations\ProjectTranslationSourcesQuery;
use App\Support\Engagement\EngagementOnSite;
use App\Support\Locale\LocaleManager;
use App\Support\TranslationEngine\Data\TranslationItem;
use App\Support\TranslationEngine\Exceptions\InvalidTranslationRequestException;
use App\Support\Translations\EnglishChange;
use App\Support\Translations\Generation\ProjectTranslationSourceFingerprint;
use App\Support\Translations\ProjectContentSection;
use App\Support\Translations\ProjectTranslationCatalog;
use App\Support\Translations\ProjectTranslationCompleteness;
use App\Support\Translations\ProjectTranslationReport;
use App\Support\Translations\ProjectTranslationRequestFactory;
use App\Support\Translations\ProjectTranslationUnit;
use App\Support\Translations\SiteTextCatalog;
use App\Support\Translations\TranslatableField;
use Closure;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Js;
use Illuminate\Support\Str;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * Where this project's own content is translated: one target language at a
 * time, every translatable field of the project in one list — English
 * reference beside the translation — saved one field at a time.
 *
 * What is listed is ProjectTranslationCatalog's, the same units Languages
 * counts, so a missing translation Languages reports is one this page can
 * fill. Each translation is written where the content already keeps it,
 * beside the English its own editor edits; this page is the only editor of a
 * translation, and there is no second copy to keep in step.
 *
 * Drawn entirely in Admin v2. The target language is the page's one piece of
 * server state, in the URL (`?locale=`): choosing another reads that
 * language's translations afresh. Every unit of it comes with the page once,
 * as data — its text and limits, never its markup — and the browser draws the
 * rows from it, DRAWN_AT_ONCE at a time as the list is scrolled to them.
 * Everything else is the browser's, over every unit — the search, the
 * section, Missing only / Needs update / All (kept in the URL with
 * replaceState), and the drafts typed or suggested here, which exist only in
 * the browser until they are saved.
 * Typing sends nothing; Save sends one unit id, the language and the text;
 * AI translate, Suggest alternative and Regenerate send one unit id, the
 * language and the stored text the row shows, and get a suggestion back,
 * which is a draft like any other; Generate missing asks for suggestions for
 * every missing and every outdated translation of the language, made in the
 * background and kept on the server, which the page restores and polls for;
 * and the context drawer asks for one unit's details when it opens. None of
 * them re-renders the page, so drafts in other rows stay as they are.
 *
 * A translation is outdated when it was made from English the unit no longer
 * has (ProjectTranslationSourceFingerprint::isOutdated()). Its row says so and
 * shows the English it was made from; the translation stays stored, and what
 * visitors see, until the row is saved — as it is, or changed — which makes
 * it current.
 *
 * Every method checks what the browser sends against the catalog and the
 * installed languages now; UpdateProjectTranslationAction is the final
 * safeguard for a write.
 *
 * The application's own text — menus, buttons, emails — is Translation
 * Center's second list (SiteTextsPage), behind a tab beside this one: it is
 * read from the release's files, so it is shown there, not edited here.
 *
 * @phpstan-type TargetLanguage array{code: string, label: string, native: string, flag: string, direction: 'ltr'|'rtl', enabled: bool}
 */
final class TranslationCenterPage extends Page
{
    /** All / Missing only / Needs update, as the URL carries them; All is the default. */
    public const MODES = ['all', 'missing', 'outdated'];

    /** How long a search kept in the URL may be. */
    public const QUERY_LIMIT = 100;

    /**
     * How many rows the list draws at once: the first ones as the page opens,
     * then as many again each time the list is scrolled near its end. The
     * rest are searched, filtered and counted all the same.
     */
    public const DRAWN_AT_ONCE = 50;

    protected string $view = 'filament.pages.translation-center';

    // A screen drawn in Admin v2 brings its own header band and 28px gutter, so
    // it takes the whole main column rather than Filament's padded content
    // width. A string here is the class Filament puts on its <main>.
    protected Width|string|null $maxContentWidth = 'rg-admin-main';

    protected static string|UnitEnum|null $navigationGroup = AdminNavigationGroup::LOCALIZATION;

    protected static ?string $navigationLabel = 'Translation Center';

    protected static ?string $title = 'Translation Center';

    protected static ?string $slug = 'translation-center';

    protected static ?int $navigationSort = 20;

    /**
     * The target language, always in the query string so a link or a reload
     * opens the same one. Typed loosely on purpose: whatever a link or a
     * forged update puts here is read back as a target language, never as an
     * error. Replaced rather than pushed: Back leaves the page, where the
     * browser asks before drafts are lost, instead of switching the language
     * under them.
     */
    #[Url(keep: true)]
    public mixed $locale = null;

    /** An administrator or a translator (TranslationPolicy); never a moderator. */
    public static function canAccess(): bool
    {
        return Gate::allows('translate-content');
    }

    /**
     * Where a unit's English is changed, for whoever may open that editor:
     * an administrator; a translator, who translates the English and never
     * rewrites it, is given none.
     */
    private static function sourceUrl(ProjectTranslationUnit $unit): ?string
    {
        return TranslationSourceEditor::canOpen($unit) ? TranslationSourceEditor::url($unit) : null;
    }

    /** The navigation item stays this one on the second list, the site's own text (SiteTextsPage). */
    public static function getNavigationItemActiveRoutePattern(): array
    {
        return [self::getRouteName(), SiteTextsPage::getRouteName()];
    }

    public function mount(): void
    {
        $this->updatedLocale();
    }

    /** Anything that is not a target language opens the default one. */
    public function updatedLocale(): void
    {
        $this->locale = self::target($this->locale);
    }

    /**
     * Saves one draft. The unit, the language and the text are all the
     * browser sends, with the fingerprint of the English the row was drawn
     * with; the action finds the unit again and checks all three. A text is
     * saved only while the unit still has that English — saving records the
     * translation as made from it — and refused once it has changed, so the
     * page is reloaded first. A text sent with no fingerprint, or with one
     * that is not a string, is refused the same way: nothing says which
     * English it was made from. Removing a translation needs no such check.
     * Nothing on the page is re-rendered: the browser updates the row from
     * what this returns.
     *
     * @return array{saved: true, value: string}|array{saved: false, error: string, field: bool}
     */
    #[Renderless]
    public function save(mixed $unit = null, mixed $locale = null, mixed $text = null, mixed $fingerprint = null): array
    {
        $user = auth()->user();

        try {
            if (! $user instanceof User) {
                throw CannotSaveTranslationException::becauseUserIsNotAllowed();
            }

            // Checked in the guard, once the unit is found, so an unknown unit or language keeps its own refusal.
            $saved = is_string($text) && trim($text) !== ''
                ? app(UpdateProjectTranslationAction::class)->handleGuarded($user, $unit, $locale, $text, function (ProjectTranslationUnit $locked) use ($fingerprint): void {
                    if (! is_string($fingerprint) || ! hash_equals(ProjectTranslationSourceFingerprint::of($locked), $fingerprint)) {
                        throw CannotSaveTranslationException::becauseTheEnglishChanged();
                    }
                })
                : app(UpdateProjectTranslationAction::class)->handle($user, $unit, $locale, $text);
        } catch (CannotSaveTranslationException $exception) {
            return ['saved' => false, 'error' => $exception->getMessage(), 'field' => $exception->isAboutTheText()];
        }

        // A background suggestion for this unit is overtaken by what was saved: a reload must not offer it again.
        app(DiscardProjectTranslationGenerationAction::class)->supersede($user, (string) $locale, $saved->id);

        return ['saved' => true, 'value' => $saved->translation((string) $locale) ?? ''];
    }

    /**
     * Generate missing: suggestions for every missing and every outdated
     * translation of the language, made in the background. The language is
     * all the browser sends — never which units; the action reads them from
     * the catalog, plans, stores and queues, and returns without waiting for
     * a provider.
     *
     * @return array{started: true, generation: array<string, mixed>}|array{started: false, error: string, reason: string}
     */
    #[Renderless]
    public function startGeneration(mixed $locale = null): array
    {
        return $this->generation(fn (User $user): array => [
            'started' => true,
            'generation' => app(StartProjectTranslationGenerationAction::class)->handle($user, $locale),
        ], fn (array $refusal): array => ['started' => false, ...$refusal]);
    }

    /**
     * The actor's background generation for the language — to restore its
     * suggestions and follow its progress — or null. An unchanged version
     * answers with the counts alone, so polling a long batch stays light.
     *
     * @return array{read: true, generation: array<string, mixed>|null}|array{read: false, error: string, reason: string}
     */
    #[Renderless]
    public function generationStatus(mixed $locale = null, mixed $version = null): array
    {
        return $this->generation(function (User $user) use ($locale, $version): array {
            $generation = app(ReadProjectTranslationGenerationAction::class)->handle($user, $locale);

            if ($generation !== null && $version === $generation['version']) {
                unset($generation['items']);
                $generation['unchanged'] = true;
            }

            return ['read' => true, 'generation' => $generation];
        }, fn (array $refusal): array => ['read' => false, ...$refusal]);
    }

    /**
     * Saves one untouched background suggestion, read from the server — the
     * browser sends which, never the text.
     *
     * @return array<string, mixed>
     */
    #[Renderless]
    public function saveGenerated(mixed $locale = null, mixed $batch = null, mixed $unit = null): array
    {
        if (! is_string($unit)) {
            $refusal = CannotGenerateTranslationsException::becauseTheSuggestionIsNotReady();

            return ['saved' => false, 'error' => $refusal->getMessage(), 'reason' => $refusal->reason];
        }

        return $this->generation(fn (User $user): array => self::savedAnswer(
            app(SaveProjectTranslationGenerationAction::class)->handle($user, $locale, $batch, $unit),
        ), fn (array $refusal): array => ['saved' => false, ...$refusal]);
    }

    /**
     * Save all generated: the background suggestions the page shows untouched,
     * named by unit — never one it has not shown — each saved on its own.
     *
     * @return array<string, mixed>
     */
    #[Renderless]
    public function saveAllGenerated(mixed $locale = null, mixed $batch = null, mixed $units = []): array
    {
        return $this->generation(fn (User $user): array => self::savedAnswer(
            app(SaveProjectTranslationGenerationAction::class)->handle($user, $locale, $batch, null, $units),
        ), fn (array $refusal): array => ['saved' => false, ...$refusal]);
    }

    /**
     * A save's answer to the browser: `saved` says the save went through, as
     * a refusal's `saved: false` says it did not, and `count` how many
     * translations it saved — none, when every row was skipped. The action
     * calls its count `saved`, which would otherwise read as a refusal.
     *
     * @param  array{results: list<array<string, mixed>>, saved: int, skipped: int, generation: mixed}  $outcome
     * @return array<string, mixed>
     */
    private static function savedAnswer(array $outcome): array
    {
        return [...$outcome, 'saved' => true, 'count' => $outcome['saved']];
    }

    /**
     * Discards one background suggestion on the server, so a reload does not
     * bring it back — or, for a unit of null and nothing else, every ready
     * one. A unit that names no ready suggestion is refused as it is, never
     * read as every one.
     *
     * @return array{discarded: true, generation: array<string, mixed>|null}|array{discarded: false, error: string, reason: string}
     */
    #[Renderless]
    public function discardGenerated(mixed $locale = null, mixed $batch = null, mixed $unit = null): array
    {
        return $this->generation(fn (User $user): array => [
            'discarded' => true,
            'generation' => app(DiscardProjectTranslationGenerationAction::class)->handle($user, $locale, $batch, $unit),
        ], fn (array $refusal): array => ['discarded' => false, ...$refusal]);
    }

    /**
     * Runs a background generation operation as the signed-in administrator,
     * answering a refusal — or a store that cannot be reached — with a safe
     * message and its reason, as the operation says no, never an error page.
     *
     * @template TAnswer of array<string, mixed>
     *
     * @param  Closure(User): TAnswer  $operation
     * @param  Closure(array{error: string, reason: string}): TAnswer  $refused
     * @return TAnswer
     */
    private function generation(Closure $operation, Closure $refused): array
    {
        $user = auth()->user();

        try {
            if (! $user instanceof User) {
                throw CannotGenerateTranslationsException::becauseUserIsNotAllowed();
            }

            return $operation($user);
        } catch (CannotGenerateTranslationsException $exception) {
            return $refused(['error' => $exception->getMessage(), 'reason' => $exception->reason]);
        }
    }

    /**
     * A machine translation of one unit, as a draft for the browser: for a
     * missing translation, or as an alternative to a saved one. The browser
     * sends the unit, the language and the stored text it shows — compared
     * with what is stored now, never sent for translation; the action finds
     * the unit again and builds everything sent from the catalog. Nothing is
     * stored, and nothing on the page is re-rendered: the browser puts the
     * text in the row's field as an unsaved AI suggestion.
     *
     * A creative name comes with its versions, `text` the first; the browser offers the others beside the field.
     *
     * @return array{generated: true, unit: string, locale: string, text: string, variants: list<string>, provider: string, model: string, generatedAt: string}|array{generated: false, error: string}
     */
    #[Renderless]
    public function suggest(mixed $unit = null, mixed $locale = null, mixed $stored = ''): array
    {
        $user = auth()->user();

        try {
            if (! $user instanceof User) {
                throw CannotSuggestTranslationException::becauseUserIsNotAllowed();
            }

            $suggestion = app(GenerateProjectTranslationSuggestionAction::class)->handle($user, $unit, $locale, $stored);
        } catch (CannotSuggestTranslationException $exception) {
            return ['generated' => false, 'error' => $exception->getMessage()];
        }

        return [
            'generated' => true,
            'unit' => $suggestion->unitId,
            'locale' => $suggestion->locale,
            'text' => $suggestion->text,
            'variants' => $suggestion->variants,
            'provider' => $suggestion->provider,
            'model' => $suggestion->model,
            'generatedAt' => $suggestion->generatedAt->format(DATE_ATOM),
        ];
    }

    /**
     * What the context drawer shows for one unit, read when it opens — the
     * unit's row only, never every language of every unit up front. Null for
     * a unit or language that is not one now.
     *
     * @return array<string, mixed>|null
     */
    #[Renderless]
    public function context(mixed $unit = null, mixed $locale = null): ?array
    {
        $target = self::targets()[is_string($locale) ? $locale : ''] ?? null;
        $found = app(ProjectTranslationCatalog::class)->find($unit);

        if ($target === null || $found === null || ! $found->requiresTranslation()) {
            return null;
        }

        $others = [];

        foreach (self::targets() as $code => $language) {
            $text = $found->translation($code);

            if ($code !== $target['code'] && $text !== null) {
                $others[] = ['code' => $code, 'dir' => $language['direction'], 'flag' => $language['flag'], 'label' => "{$language['label']} — {$language['native']}", 'text' => $text];
            }
        }

        return [
            'id' => $found->id,
            'subtitle' => self::name($found),
            'section' => $found->section->label(),
            'entity' => $found->label,
            'field' => $found->fieldName(),
            'key' => $found->qualifiedKey(),
            'reference' => $found->reference,
            'target' => "{$target['label']} — {$target['native']} · {$target['code']}",
            'targetEnabled' => $target['enabled'],
            'usage' => $found->usage,
            'max' => number_format($found->maxLength).' characters',
            'format' => $found->multiline ? 'Multiline' : 'Single line',
            'placeholders' => $found->placeholders(),
            'sourceUrl' => self::sourceUrl($found),
            'others' => $others,
            'ai' => self::aiPreview($found, $target),
        ];
    }

    /**
     * What AI translate sends for this unit, read from the very request the
     * suggestion action builds (ProjectTranslationRequestFactory) — so the
     * drawer cannot describe one request while another is sent. Provider-
     * neutral content only: what the text is, its limits and the context it
     * travels with, never a provider, a model, a credential or a raw request.
     * Null when the unit could not be sent at all.
     *
     * @param  TargetLanguage  $target
     * @return array<string, mixed>|null
     */
    private static function aiPreview(ProjectTranslationUnit $unit, array $target): ?array
    {
        try {
            $request = app(ProjectTranslationRequestFactory::class)->forSuggestion($unit, $target['code']);
        } catch (InvalidTranslationRequestException) {
            return null;
        }

        $item = $request->items[0];
        $languages = app(LocaleManager::class);
        $supplied = [];

        foreach ($item->existingTranslations as $code => $text) {
            $supplied[] = ['code' => $code, 'dir' => $languages->direction($code), 'flag' => $languages->flag($code), 'label' => "{$languages->label($code)} — {$languages->nativeLabel($code)}", 'text' => $text];
        }

        $stored = count(array_filter(
            array_keys(self::targets()),
            fn (string $code): bool => $code !== $target['code'] && $unit->translation($code) !== null,
        ));

        return [
            'target' => "{$target['label']} — {$target['native']} · {$request->targetLocale}",
            'source' => "{$languages->label((string) $item->sourceLocale)} · {$item->sourceLocale}",
            'sourceText' => $item->sourceText,
            'contentType' => $item->contentType,
            // A creative name's versions share the unit's context; each adds what it asks for.
            'context' => $unit->isCreativeName() ? ProjectTranslationRequestFactory::context($unit) : $item->context,
            'versions' => $unit->isCreativeName() ? array_map(fn (TranslationItem $each): string => trim(mb_substr((string) $each->context, mb_strlen(ProjectTranslationRequestFactory::context($unit)))), $request->items) : [],
            'max' => $item->maxLength !== null ? number_format($item->maxLength).' characters' : 'No limit',
            'format' => $item->multiline ? 'Multiline' : 'Single line',
            'placeholders' => $item->placeholders,
            'others' => $supplied,
            'omitted' => $stored - count($supplied),
            'glossary' => array_map(fn (string $term, string $form): string => "{$term} → {$form}", array_keys($request->glossary), $request->glossary),
        ];
    }

    /**
     * Every installed language but English — the reference everything is
     * translated from — in config order: enabled or not, since a language can
     * be prepared before it is offered.
     *
     * @return array<string, TargetLanguage>
     */
    public static function targets(): array
    {
        $locales = app(LocaleManager::class);
        $enabled = $locales->enabledCodes();
        $targets = [];

        foreach ($locales->supported() as $code => $info) {
            if ($code !== TranslatableField::REFERENCE_LOCALE) {
                $targets[$code] = [
                    'code' => $code,
                    'label' => $info['label'],
                    'native' => $info['native'],
                    'flag' => $info['flag'],
                    // Its field, and its text wherever it is shown, are written and read this way.
                    'direction' => $locales->direction($code),
                    'enabled' => in_array($code, $enabled, true),
                ];
            }
        }

        return $targets;
    }

    /**
     * The target language a request names, or the one the page opens on: the
     * first enabled target, else the first installed one, else none at all.
     */
    public static function target(mixed $locale): ?string
    {
        $targets = self::targets();

        if (is_string($locale) && array_key_exists($locale, $targets)) {
            return $locale;
        }

        foreach ($targets as $code => $target) {
            if ($target['enabled']) {
                return $code;
            }
        }

        return array_key_first($targets);
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $targets = self::targets();
        $locale = self::target($this->locale);

        if ($locale === null) {
            return ['target' => null];
        }

        $units = app(ProjectTranslationCatalog::class)->units();
        $reports = app(ProjectTranslationCompleteness::class)->reportsFor($units, array_keys($targets));
        $report = $reports[$locale];
        $rows = $this->rows($units, $locale, app(ProjectTranslationSourcesQuery::class)->forLocale($locale));
        $games = $this->gameOptions($rows);
        $filters = self::requestedFilters();
        // A game the page lists no text of reads as every game, as the browser reads it.
        $filters['game'] = in_array($filters['game'], array_column($games, 'value'), true) ? $filters['game'] : '';

        return [
            'target' => $targets[$locale],
            'options' => $this->targetOptions($targets, $reports, $locale),
            'stats' => [
                'total' => $report->required,
                'translated' => $report->translated,
                'missing' => count($report->missing),
                'outdated' => count(array_filter($rows, fn (array $row): bool => $row['outdated'])),
                'percentage' => $report->percentage(),
            ],
            'sections' => $this->sectionOptions($rows),
            'games' => $games,
            'rows' => $rows,
            // Every row, for the browser to search and to draw: the unit's text and limits, never its markup.
            'units' => array_map(self::unit(...), $rows),
            // Edit source is drawn only for whoever may open an editor of the English: never for a translator.
            'editsSources' => in_array(true, array_map(fn (array $row): bool => $row['sourceUrl'] !== null, $rows), true),
            'filters' => $filters,
            'tabs' => SiteTextsPage::tabs($locale, count($rows), app(SiteTextCatalog::class)->count()),
            'client' => [
                'locale' => $locale,
                'label' => $targets[$locale]['label'],
                'targets' => array_map(fn (array $target): string => $target['label'], $targets),
                'sections' => array_map(fn (ProjectContentSection $section): string => $section->value, self::sections()),
                'sectionLabels' => array_combine(
                    array_map(fn (ProjectContentSection $section): string => $section->value, ProjectContentSection::cases()),
                    array_map(fn (ProjectContentSection $section): string => $section->label(), ProjectContentSection::cases()),
                ),
                'games' => array_values(array_filter(array_column($games, 'value'), fn (string $game): bool => $game !== '')),
                'modes' => self::MODES,
                'queryLimit' => self::QUERY_LIMIT,
                'drawnAtOnce' => self::DRAWN_AT_ONCE,
                // The administrator's background generation for this language, read once with the page.
                'generation' => $this->initialGeneration($locale),
            ],
        ];
    }

    /**
     * One row as the browser draws it and searches it: what the unit is, its
     * English, its limits and the language's stored text. An outdated one
     * brings what changed in its English drawn, as Site texts' changed lines
     * do, and the English it was made from when that is worth reading whole.
     * What the search looks in besides — the content's name, its field, its
     * key and its id — the browser puts together from these.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function unit(array $row): array
    {
        $change = $row['change'];

        return [
            'id' => $row['id'],
            'dom' => $row['dom'],
            'name' => $row['name'],
            'section' => $row['sectionValue'],
            'game' => $row['game'],
            'entity' => $row['entity'],
            'field' => $row['field'],
            'key' => $row['key'],
            'reference' => $row['reference'],
            'max' => $row['max'],
            'multiline' => $row['multiline'],
            'placeholders' => $row['placeholders'],
            'stored' => $row['stored'],
            'outdated' => $row['outdated'],
            'fingerprint' => $row['fingerprint'],
            'sourceUrl' => $row['sourceUrl'],
            'change' => $change === null ? null : view('filament.pages.translation-center.english-change', ['change' => $change])->render(),
            // The old English in full, behind its own disclosure: for a long text, or one whose words did not change.
            'previous' => $change !== null && ($change->long || $change->changed === 0) ? $row['translatedFrom'] : null,
        ];
    }

    /**
     * One row per unit that needs a translation, in the catalog's order, with
     * the target language's stored text and whether it is outdated, with the
     * English it was made from — what the figures count and what the browser
     * draws, filters and edits (unit()).
     *
     * @param  list<ProjectTranslationUnit>  $units
     * @param  array<string, ProjectTranslationSource>  $sources  what each stored translation of the language was made from, by unit id
     * @return list<array<string, mixed>>
     */
    private function rows(array $units, string $locale, array $sources): array
    {
        $rows = [];

        foreach (array_values(array_filter($units, fn (ProjectTranslationUnit $unit): bool => $unit->requiresTranslation())) as $index => $unit) {
            $source = $sources[$unit->id] ?? null;
            $outdated = ProjectTranslationSourceFingerprint::isOutdated($unit, $locale, $source?->fingerprint);

            $rows[] = [
                'id' => $unit->id,
                'dom' => "rg-admin-tr-{$index}",
                'section' => $unit->section->label(),
                'sectionValue' => $unit->section->value,
                // The game a game's text belongs to, as the game filter names it; empty for anything else.
                'game' => (string) ($unit->gameId() ?? ''),
                'entity' => $unit->label,
                'field' => $unit->fieldLabel(),
                'name' => self::name($unit),
                'key' => $unit->qualifiedKey(),
                'reference' => $unit->reference,
                'max' => $unit->maxLength,
                'multiline' => $unit->multiline,
                'placeholders' => $unit->placeholders(),
                'stored' => $unit->translation($locale) ?? '',
                // Made from English the unit no longer has: that English, shown beside the current one.
                'outdated' => $outdated,
                'translatedFrom' => $outdated ? $source?->reference : null,
                // What changed between that English and today's, sentence by sentence, to update the translation by.
                'change' => $outdated && $source !== null ? EnglishChange::between((string) $source->reference, $unit->reference) : null,
                // Which English the row shows, to tell a background suggestion made from other English.
                'fingerprint' => ProjectTranslationSourceFingerprint::of($unit),
                'sourceUrl' => self::sourceUrl($unit),
            ];
        }

        return $rows;
    }

    /**
     * The administrator's background generation for the language as the page
     * opens — one read — or null when there is none or the store cannot be
     * reached, which never keeps the page from opening.
     *
     * @return array<string, mixed>|null
     */
    private function initialGeneration(string $locale): ?array
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return null;
        }

        try {
            return app(ReadProjectTranslationGenerationAction::class)->handle($user, $locale);
        } catch (CannotGenerateTranslationsException) {
            return null;
        }
    }

    /**
     * The target language combobox: every target, its state and how much of
     * the project it translates, from the units this request already read.
     * The figures of the language being translated follow its saves.
     *
     * @param  array<string, TargetLanguage>  $targets
     * @param  array<string, ProjectTranslationReport>  $reports
     * @return list<array<string, mixed>>
     */
    private function targetOptions(array $targets, array $reports, string $locale): array
    {
        return array_values(array_map(function (array $target) use ($reports, $locale): array {
            $state = $target['code'].' · '.($target['enabled'] ? 'enabled' : 'disabled').' · ';
            $report = $reports[$target['code']];

            return [
                'value' => $target['code'],
                'label' => "{$target['label']} — {$target['native']}",
                'leading' => $target['flag'],
                'meta' => $state.number_format(count($report->missing)).' missing',
                'trailing' => $report->percentage().'%',
                'trailingTone' => $report->isComplete() ? 'success' : null,
                'badge' => $target['enabled']
                    ? ['label' => 'Enabled', 'tone' => 'success', 'dot' => true]
                    : ['label' => 'Disabled', 'tone' => 'neutral', 'dot' => false],
                'search' => "{$target['label']} {$target['native']} {$target['code']}",
                'live' => $target['code'] === $locale
                    ? ['meta' => Js::from($state).' + figure(missing) + \' missing\'', 'trailing' => "percentage + '%'", 'complete' => 'percentage === 100']
                    : null,
            ];
        }, $targets));
    }

    /**
     * The game filter: every game, then each game whose texts the page lists,
     * by its title in the catalog's order, with how many of its texts are
     * missing — counted again in the browser as translations are saved. Just
     * the first when no game's text is listed.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function gameOptions(array $rows): array
    {
        $options = [['value' => '', 'label' => 'All games', 'trigger' => 'All']];
        $titles = [];

        foreach ($rows as $row) {
            if ($row['sectionValue'] === ProjectContentSection::Games->value && $row['game'] !== '') {
                $titles[$row['game']] ??= (string) $row['entity'];
            }
        }

        foreach ($titles as $game => $title) {
            $missing = count(array_filter($rows, fn (array $row): bool => $row['game'] === (string) $game && $row['stored'] === ''));

            $options[] = [
                'value' => (string) $game,
                'label' => $title,
                'count' => "{$missing} missing",
                'liveCount' => "missingInGame('{$game}') + ' missing'",
            ];
        }

        return $options;
    }

    /**
     * The section filter: all sections, then each section in its own order
     * with how many of its units are missing — counted again in the browser as
     * translations are saved.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function sectionOptions(array $rows): array
    {
        $options = [['value' => '', 'label' => 'All sections', 'trigger' => 'All']];

        foreach (self::sections() as $section) {
            $missing = count(array_filter($rows, fn (array $row): bool => $row['sectionValue'] === $section->value && $row['stored'] === ''));

            $options[] = [
                'value' => $section->value,
                'label' => $section->label(),
                'count' => "{$missing} missing",
                'liveCount' => "missingIn('{$section->value}') + ' missing'",
            ];
        }

        return $options;
    }

    /**
     * The sections offered: Engagement's only while members see Engagement, as their texts are listed then alone.
     *
     * @return list<ProjectContentSection>
     */
    private static function sections(): array
    {
        $on = app(EngagementOnSite::class)->isOn();

        return array_values(array_filter(ProjectContentSection::cases(), fn (ProjectContentSection $section): bool => $on || ! $section->isEngagement()));
    }

    /**
     * The filters the page was opened with, so its first response draws them
     * before the browser takes over: a Livewire round trip has no query string
     * of its own, and the browser keeps the URL current from then on.
     *
     * @return array{query: string, section: string, game: string, mode: string}
     */
    private static function requestedFilters(): array
    {
        $query = request()->query('q');
        $section = request()->query('section');
        $game = request()->query('game');
        $mode = request()->query('mode');

        return [
            'query' => is_string($query) ? Str::limit(trim($query), self::QUERY_LIMIT, '') : '',
            // A section not offered now — Engagement's while it is off — is All.
            'section' => is_string($section) && in_array(ProjectContentSection::tryFrom($section), self::sections(), true) ? $section : '',
            'game' => is_string($game) && ctype_digit($game) ? $game : '',
            'mode' => in_array($mode, self::MODES, true) ? $mode : 'all',
        ];
    }

    /** What a unit is called: “Food · Name”, or a setting by its name alone. */
    private static function name(ProjectTranslationUnit $unit): string
    {
        return $unit->label.($unit->fieldLabel() !== null ? ' · '.$unit->fieldLabel() : '');
    }
}
