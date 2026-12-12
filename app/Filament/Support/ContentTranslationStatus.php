<?php

namespace App\Filament\Support;

use App\Filament\Pages\TranslationCenterPage;
use App\Queries\Translations\OutdatedProjectTranslationsQuery;
use App\Queries\Translations\ProjectTranslationSourcesQuery;
use App\Support\Locale\LocaleManager;
use App\Support\Translations\Generation\ProjectTranslationSourceFingerprint;
use App\Support\Translations\ProjectContentSection;
use App\Support\Translations\ProjectTranslationUnit;
use App\Support\Translations\TranslatableField;

/**
 * Whether one record's English text is translated into each language the
 * project offers — the locale chips (STS-05) and the missing count a content
 * screen shows beside the English name, and the way into Translation Center
 * for it.
 *
 * Over the offered languages besides English, not every installed one: these
 * are what visitors meet, and a language prepared before it is offered is
 * counted on Languages and edited in Translation Center like any other. A
 * translation is one when TranslatableField says it is present; an English
 * entry is never read.
 *
 * @phpstan-type Chip array{code: string, label: string, native: string, flag: string, direction: 'ltr'|'rtl', value: ?string}
 */
final class ContentTranslationStatus
{
    /** How many languages a translation summary names in one group before counting the rest. */
    private const int LISTED_LANGUAGES = 3;

    /** @var array<string, array{label: string, native: string, flag: string, direction: 'ltr'|'rtl'}>|null */
    private ?array $languages = null;

    public function __construct(
        private readonly LocaleManager $locales,
        private readonly OutdatedProjectTranslationsQuery $outdated,
    ) {}

    /**
     * The offered languages besides English, in config order, each with the
     * way it is read, so its name and its text are drawn that way.
     *
     * @return array<string, array{label: string, native: string, flag: string, direction: 'ltr'|'rtl'}>
     */
    public function languages(): array
    {
        if ($this->languages !== null) {
            return $this->languages;
        }

        $languages = [];

        foreach (array_diff_key($this->locales->enabled(), [TranslatableField::REFERENCE_LOCALE => true]) as $code => $info) {
            $languages[$code] = ['label' => $info['label'], 'native' => $info['native'], 'flag' => $info['flag'], 'direction' => $this->locales->direction($code)];
        }

        return $this->languages = $languages;
    }

    /**
     * One chip per offered language: what is stored for it, or null.
     *
     * @return list<Chip>
     */
    public function chips(mixed $translations): array
    {
        $chips = [];

        foreach ($this->languages() as $code => $language) {
            $value = is_array($translations) ? ($translations[$code] ?? null) : null;

            $chips[] = [
                'code' => $code,
                'label' => $language['label'],
                'native' => $language['native'],
                'flag' => $language['flag'],
                'direction' => $language['direction'],
                'value' => TranslatableField::isPresent($value) ? $value : null,
            ];
        }

        return $chips;
    }

    /** @param  list<Chip>  $chips */
    public static function missing(array $chips): int
    {
        return count(array_filter($chips, fn (array $chip): bool => $chip['value'] === null));
    }

    /**
     * How many translations of these sections need an update — made from
     * English since changed — over the offered languages, and the way to them:
     * Translation Center's Needs update on the first of the sections that has
     * one, in the first offered language that has one there.
     *
     * @param  list<ProjectContentSection>  $sections
     * @return array{count: int, url: ?string}
     */
    public function outdated(array $sections): array
    {
        $count = 0;
        $url = null;

        // Section by section, so the way to them opens on the first section that has one — Translation Center
        // filters one section at a time.
        foreach ($sections as $section) {
            $counts = $this->outdated->countsIn([$section], array_keys($this->languages()));
            $count += array_sum($counts);

            if ($url === null && array_sum($counts) > 0 && $this->canTranslate()) {
                $url = TranslationCenterPage::getUrl([
                    'locale' => array_key_first(array_filter($counts)),
                    'section' => $section->value,
                    'mode' => 'outdated',
                ]);
            }
        }

        return ['count' => $count, 'url' => $url];
    }

    /**
     * The ids of the units among these, already read, whose translation needs
     * an update — made from English since changed — in each offered language
     * that has any, in the order given, from one read of what is recorded.
     *
     * @param  list<ProjectTranslationUnit>  $units
     * @return array<string, list<string>> by language, in the languages' order
     */
    public function outdatedUnits(array $units): array
    {
        $codes = array_keys($this->languages());
        $recorded = $units === [] || $codes === [] ? [] : app(ProjectTranslationSourcesQuery::class)->fingerprintsIn($codes, array_map(fn (ProjectTranslationUnit $unit): string => $unit->id, $units));
        $outdated = [];

        foreach ($codes as $code) {
            foreach ($units as $unit) {
                if (ProjectTranslationSourceFingerprint::isOutdated($unit, $code, $recorded[$code][$unit->id] ?? null)) {
                    $outdated[$code][] = $unit->id;
                }
            }
        }

        return $outdated;
    }

    /**
     * Those of an outdatedUnits() answer that are among these unit ids, the
     * languages left with none dropped.
     *
     * @param  array<string, list<string>>  $outdated
     * @param  list<string>  $unitIds
     * @return array<string, list<string>>
     */
    public static function outdatedAmong(array $outdated, array $unitIds): array
    {
        return array_filter(array_map(fn (array $ids): array => array_values(array_intersect($ids, $unitIds)), $outdated));
    }

    /**
     * Translation Center's Needs update on the first unit that needs one, in
     * the first offered language that has one; none while none does.
     *
     * @param  array<string, list<string>>  $outdated  as outdatedUnits() gives them
     */
    public function updateUrl(ProjectContentSection $section, array $outdated): ?string
    {
        $locale = array_key_first($outdated);

        return $locale === null ? null : TranslationCenterPage::getUrl(['locale' => $locale, 'section' => $section->value, 'mode' => 'outdated', 'unit' => $outdated[$locale][0]]);
    }

    /**
     * “Translations: Русский and Deutsch complete · Български missing the
     * description · to update in Українська.” — the offered languages that
     * have every unit current, each that misses some (naming the one it misses
     * or counting them), and those with a translation made from English since
     * changed. One line however many languages are offered: past
     * LISTED_LANGUAGES, the languages missing some or to update are named
     * three at most and the rest counted, and the complete ones only counted.
     *
     * @param  array<string, list<array{code: string, native: string, value: ?string}>>  $units
     * @param  callable(string): string  $name
     * @param  array<string, list<string>>  $outdated  the units to update in each language (ContentTranslationStatus::outdatedUnits())
     */
    public function summary(array $units, callable $name, array $outdated = []): string
    {
        if ($this->languages() === []) {
            return 'English is the only language visitors are offered.';
        }

        if ($units === []) {
            return 'Nothing to translate yet.';
        }

        $complete = [];
        $missing = [];
        $toUpdate = [];

        foreach ($this->languages() as $code => $language) {
            $absent = array_keys(array_filter($units, fn (array $chips): bool => collect($chips)->firstWhere('code', $code)['value'] === null));

            if (isset($outdated[$code])) {
                $toUpdate[] = $language['native'];
            }

            if ($absent !== []) {
                $missing[$language['native']] = count($absent) === 1 ? 'the '.$name($absent[0]) : (string) count($absent);
            } elseif (! isset($outdated[$code])) {
                $complete[] = $language['native'];
            }
        }

        $parts = array_filter([
            match (true) {
                $complete === [] => null,
                count($complete) > self::LISTED_LANGUAGES => count($complete).' languages complete',
                default => self::inWords($complete).' complete',
            },
            ...(count($missing) > self::LISTED_LANGUAGES
                ? ['missing in '.self::inWords(array_keys($missing))]
                : array_map(fn (string $language, string $what): string => "{$language} missing {$what}", array_keys($missing), $missing)),
            $toUpdate === [] ? null : 'to update in '.self::inWords($toUpdate),
        ]);

        return 'Translations: '.implode(' · ', $parts).'.';
    }

    /**
     * “A”, “A and B”, “A, B and C” — or past LISTED_LANGUAGES, “A, B, C and 17 more”; nothing for none.
     *
     * @param  list<string>  $names
     */
    public static function inWords(array $names): string
    {
        if ($names === []) {
            return '';
        }

        $named = array_slice($names, 0, self::LISTED_LANGUAGES);
        $more = count($names) - count($named);

        if ($more > 0) {
            return implode(', ', $named)." and {$more} more";
        }

        return count($named) === 1 ? $named[0] : implode(', ', array_slice($named, 0, -1)).' and '.end($named);
    }

    /** Whether the signed-in user may open Translation Center at all. */
    public function canTranslate(): bool
    {
        return TranslationCenterPage::canAccess();
    }

    /**
     * Translation Center on one record's text: in the first offered language
     * one of its fields is missing from — the first such field — or its first
     * field in the first offered language when none is missing, its section
     * chosen. Translation Center finds the unit for itself and shows it
     * whatever its other filters say.
     *
     * @param  array<string, list<Chip>>  $fields  each translated field's chips, in the order to look at them
     */
    public function translateUrl(ProjectContentSection $section, int $recordId, array $fields): string
    {
        $units = [];

        foreach ($fields as $field => $chips) {
            $units["{$section->value}:{$recordId}:{$field}"] = $chips;
        }

        return $this->translateUnitsUrl($section, $units);
    }

    /**
     * Translation Center on the first of these units missing from the first
     * offered language that misses one, or on the first unit when none is.
     *
     * @param  array<string, list<Chip>>  $units  each unit's chips, by unit id, in the order to look at them
     */
    public function translateUnitsUrl(ProjectContentSection $section, array $units): string
    {
        $codes = array_keys($this->languages());
        $unit = array_key_first($units);
        $locale = $codes[0] ?? null;

        foreach ($codes as $code) {
            foreach ($units as $id => $chips) {
                $chip = collect($chips)->firstWhere('code', $code);

                if ($chip !== null && $chip['value'] === null) {
                    [$locale, $unit] = [$code, $id];
                    break 2;
                }
            }
        }

        return TranslationCenterPage::getUrl(array_filter([
            'locale' => $locale,
            'section' => $section->value,
            'unit' => $unit,
        ]));
    }

    /** Translation Center on a whole section, as the header band's link opens it. */
    public static function sectionUrl(ProjectContentSection $section): string
    {
        return TranslationCenterPage::getUrl(['section' => $section->value]);
    }
}
