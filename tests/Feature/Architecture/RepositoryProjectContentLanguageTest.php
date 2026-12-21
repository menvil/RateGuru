<?php

use App\Enums\PushKind;
use App\Support\Translations\ProjectContentSection;
use App\Support\Translations\ProjectTranslationCatalog;
use App\Support\Translations\RepositoryTranslation;
use App\Support\Translations\RepositoryTranslations;

/**
 * The project content the repository ships — the presets' settings,
 * categories, rating groups, options and tags, and the static page defaults —
 * is English alone.
 *
 * A project translates its own content, in Translation Center, the same way
 * whichever language and whichever content: what a preset seeded and what an
 * administrator created alike. So no language is half-shipped in the
 * repository and half-made in a project, and adding a language never means
 * translating presets. TranslationParityTest holds the application catalogs,
 * which only a release can translate, to every installed language instead.
 *
 * The pushes' standard texts are the one exception, on purpose
 * (docs/architecture/push.md, "Texts"): a push reaches people in their own
 * language before anyone has opened Translation Center, so they ship in
 * every installed language — and are held to every one of them below.
 */
function repositoryTranslations(): RepositoryTranslations
{
    return app(RepositoryTranslations::class);
}

it('ships every preset and static page in English alone', function () {
    $problems = repositoryTranslations()->translated();

    expect($problems)->toBe([], "repository content in a language besides English:\n".implode("\n", $problems));
});

it('reads every kind of content the presets and static pages ship', function () {
    $sections = collect([...array_merge(...array_values(repositoryTranslations()->presets())), ...repositoryTranslations()->staticPages()])
        ->map(fn (RepositoryTranslation $entry): ProjectContentSection => $entry->section)
        ->unique()
        ->values()
        ->all();

    expect($sections)->toEqualCanonicalizing(ProjectContentSection::shippedByRepository())
        ->and(array_keys(repositoryTranslations()->presets()))->toBe(array_keys(config('project_presets')))
        ->and(count(repositoryTranslations()->staticPages()))->toBe(count(config('static-pages.defaults')));
});

it('ships the content of each static page and no title, which is application text', function () {
    foreach (config('static-pages.defaults') as $page => $languages) {
        expect(array_keys($languages['en']))->toBe(['content'], "config/static-pages.php ships more than the content of the {$page} page")
            ->and(trans("ui.page_titles.{$page}", [], 'en'))->not->toBe("ui.page_titles.{$page}", "lang/en/ui.php has no title for the {$page} page");
    }
});

it('names each value shipped in another language', function () {
    $other = unsupportedLocale();
    shipRepositoryContentTranslatedInto([$other]);

    expect(repositoryTranslations()->translated())
        ->toContain("project_presets.nature.settings.site_name has [{$other}] text")
        ->toContain("project_presets.nature.categories[landscape].name has [{$other}] text")
        ->toContain("project_presets.nature.rating_groups[photographer_type].label has [{$other}] text")
        ->toContain("project_presets.nature.rating_groups[photographer_type].options[professional].label has [{$other}] text")
        ->toContain("project_presets.nature.tags[sunrise].name has [{$other}] text")
        ->toContain("static-pages.defaults.about.content has [{$other}] text")
        // A blank value says nothing in any language.
        ->not->toContain("project_presets.generic.settings.site_description has [{$other}] text");
});

it('takes a plain-string value as English alone', function () {
    config(['project_presets' => ['custom' => ['settings' => ['site_name' => 'CustomGuru']]], 'static-pages.defaults' => []]);

    expect(repositoryTranslations()->translated())->toBe([]);
});

it('ships the pushes\' standard texts in every installed language, each keeping the English text\'s placeholders', function () {
    $locales = array_keys(config('locales.supported'));
    $entries = repositoryTranslations()->pushMessages();

    expect(collect($entries)->map(fn (RepositoryTranslation $entry): string => $entry->identity['kind'])->unique()->values()->all())
        ->toBe(array_map(fn (PushKind $kind): string => $kind->value, PushKind::messages()));

    foreach ($entries as $entry) {
        $limit = ProjectTranslationCatalog::FIELDS['push_messages'][$entry->field][0];
        preg_match_all('/\{[a-z_]+\}/', (string) $entry->reference(), $placeholders);

        foreach ($locales as $locale) {
            $text = $entry->value($locale);

            expect($text)->not->toBeNull("{$entry->source} has no [{$locale}] text")
                ->and(mb_strlen((string) $text))->toBeLessThanOrEqual($limit, "{$entry->source} [{$locale}] is longer than {$limit}");

            preg_match_all('/\{[a-z_]+\}/', (string) $text, $found);

            expect(collect($found[0])->sort()->values()->all())->toBe(collect($placeholders[0])->sort()->values()->all(), "{$entry->source} [{$locale}] changes the placeholders");
        }
    }
});
