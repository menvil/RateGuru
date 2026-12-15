<?php

namespace App\Filament\Pages;

use App\Support\Locale\PluralForms;
use App\Support\Translations\ProjectTranslationCatalog;
use App\Support\Translations\ProjectTranslationUnit;
use App\Support\Translations\SiteText;
use App\Support\Translations\SiteTextCatalog;
use App\Support\Translations\SiteTextUsages;
use App\Support\Translations\TranslationCatalogInspector;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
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
 * Read only. These lines are read from the release's files and change only
 * with a release, so nothing here writes them: the page shows what visitors
 * of each language read now, where each line appears and what every other
 * language says, so it can be checked.
 *
 * The target language is the page's one piece of server state, in the URL
 * (`?locale=`), as on the first list; the search and the area are the
 * browser's, over the lines already on the page, kept in the URL with
 * replaceState. The context drawer asks for one line's details when it opens.
 *
 * @phpstan-import-type TargetLanguage from TranslationCenterPage
 */
final class SiteTextsPage extends Page
{
    /** How long a search kept in the URL may be. */
    public const QUERY_LIMIT = TranslationCenterPage::QUERY_LIMIT;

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
        $rows = [];

        foreach ($texts as $index => $text) {
            $rows[] = self::row($text, $index, $target, $forms);
        }

        return [
            'target' => $target,
            'options' => self::targetOptions($targets, count($texts)),
            'rows' => $rows,
            'stats' => [
                'total' => count($rows),
                'plural' => count(array_filter($texts, fn (SiteText $text): bool => $text->isPlural())),
                'same' => count(array_filter($texts, fn (SiteText $text): bool => $text->isSameAsEnglish())),
                'missing' => count(array_filter($texts, fn (SiteText $text): bool => $text->isMissing())),
            ],
            'areas' => self::areaOptions($catalog, $texts),
            'filters' => self::requestedFilters($catalog),
            'tabs' => self::tabs($locale, $this->projectItems, count($rows)),
            // The browser searches the texts the rows draw, so they are not sent twice.
            'client' => [
                'locale' => $locale,
                'areas' => $catalog->catalogs(),
                'queryLimit' => self::QUERY_LIMIT,
                'texts' => array_map(fn (array $row): array => ['key' => $row['key'], 'dom' => $row['dom'], 'area' => $row['catalog']], $rows),
            ],
        ];
    }

    /**
     * One line as its row draws it.
     *
     * @param  TargetLanguage  $target
     * @return array<string, mixed>
     */
    private static function row(SiteText $text, int $index, array $target, PluralForms $forms): array
    {
        $english = $text->englishForms();
        $translation = $text->translationForms();

        return [
            'key' => $text->key,
            'dom' => "rg-admin-site-text-{$index}",
            'catalog' => $text->catalog,
            'area' => SiteTextCatalog::areaLabel($text->catalog),
            'plural' => $text->isPlural(),
            'placeholders' => $text->placeholders(),
            'english' => self::forms($english, $forms->names(TranslationCatalogInspector::REFERENCE_LOCALE, $text->english), $text->isPlural()),
            'translation' => self::forms($translation, $forms->names($target['code'], (string) $text->translation), $text->isPlural()),
            'same' => $text->isSameAsEnglish(),
            'missing' => $text->isMissing(),
        ];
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
        return array_map(
            fn (string $text, int $index): array => ['name' => $plural || count($texts) > 1 ? ($names[$index] ?? null) : null, 'text' => $text, 'html' => self::marked($text)],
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
     * @return array{query: string, area: string, key: ?string}
     */
    private static function requestedFilters(SiteTextCatalog $catalog): array
    {
        $query = request()->query('q');
        $area = request()->query('area');
        $key = request()->query('key');

        return [
            'query' => is_string($query) ? Str::limit(trim($query), self::QUERY_LIMIT, '') : '',
            'area' => is_string($area) && in_array($area, $catalog->catalogs(), true) ? $area : '',
            'key' => is_string($key) ? $key : null,
        ];
    }
}
