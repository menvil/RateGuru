<?php

use App\Support\Locale\PluralForms;
use App\Support\Translations\SiteText;
use App\Support\Translations\SiteTextCatalog;
use App\Support\Translations\SiteTextUsages;
use App\Support\Translations\TranslationCatalogInspector;

/**
 * The site's own text as Translation Center lists it (SiteTextCatalog), the
 * names of a line's plural forms (PluralForms), and where the code names a
 * line (SiteTextUsages) — read here from scratch catalogs and a scratch copy
 * of an application, so what they read is exactly what each test wrote.
 */

/** A scratch lang/ directory holding the catalogs given, by language and catalog. */
function scratchSiteTextLang(array $catalogs): string
{
    $dir = makeScratchDir('site-text-lang');

    foreach ($catalogs as $locale => $files) {
        @mkdir("{$dir}/{$locale}", 0o755, true);

        foreach ($files as $catalog => $lines) {
            file_put_contents("{$dir}/{$locale}/{$catalog}.php", '<?php return '.var_export($lines, true).';');
        }
    }

    return $dir;
}

afterEach(function () {
    foreach ($this->scratch ?? [] as $dir) {
        removeScratchDir($dir);
    }
});

it('lists every line of the catalogs every language translates, English beside the language\'s, in file order', function () {
    $this->scratch[] = $lang = scratchSiteTextLang([
        'en' => [
            'ui' => ['nav' => ['hot' => 'Hot', 'new' => 'New'], 'votes' => ':count vote|:count votes'],
            'mail' => ['subject' => 'Hello'],
            'admin' => ['title' => 'Only in English'],
        ],
        'bg' => [
            'ui' => ['nav' => ['hot' => 'Популярни'], 'votes' => ':count глас|:count гласа'],
            'mail' => ['subject' => 'Hello'],
        ],
    ]);

    $texts = (new SiteTextCatalog(new TranslationCatalogInspector($lang)))->texts('bg');

    expect(array_map(fn (SiteText $text): array => [$text->key, $text->english, $text->translation], $texts))->toBe([
        ['mail.subject', 'Hello', 'Hello'],
        ['ui.nav.hot', 'Hot', 'Популярни'],
        ['ui.nav.new', 'New', null],
        ['ui.votes', ':count vote|:count votes', ':count глас|:count гласа'],
    ])
        ->and($texts[0]->isSameAsEnglish())->toBeTrue()
        ->and($texts[1]->isSameAsEnglish())->toBeFalse();
});

it('finds one line by its key, and nothing for anything that is not one', function () {
    $this->scratch[] = $lang = scratchSiteTextLang([
        'en' => ['ui' => ['nav' => ['hot' => 'Hot']], 'admin' => ['title' => 'Only in English']],
        'bg' => ['ui' => ['nav' => ['hot' => 'Популярни']]],
    ]);
    $catalog = new SiteTextCatalog(new TranslationCatalogInspector($lang));

    expect($catalog->find('ui.nav.hot', 'bg')?->translation)->toBe('Популярни')
        ->and($catalog->find('ui.nav', 'bg'))->toBeNull()
        ->and($catalog->find('ui.nav.cold', 'bg'))->toBeNull()
        ->and($catalog->find('admin.title', 'bg'))->toBeNull()
        ->and($catalog->find('nothing', 'bg'))->toBeNull()
        ->and($catalog->find(['ui.nav.hot'], 'bg'))->toBeNull()
        ->and($catalog->find('ui.nav.hot', 'de')?->translation)->toBeNull();
});

it('reads a line with a number form by form, its range prefixes left out, and its placeholders from the English', function () {
    $text = new SiteText('ui.votes', 'ui', '{0} No votes|[1,*] :count votes by :name', '{0} Няма|[1,*] :count гласа от :name');

    expect($text->isPlural())->toBeTrue()
        ->and($text->englishForms())->toBe(['No votes', ':count votes by :name'])
        ->and($text->translationForms())->toBe(['Няма', ':count гласа от :name'])
        ->and($text->placeholders())->toBe([':count', ':name']);

    $plain = new SiteText('ui.nav.hot', 'ui', 'Hot', null);

    expect($plain->isPlural())->toBeFalse()
        ->and($plain->englishForms())->toBe(['Hot'])
        ->and($plain->translationForms())->toBe([]);
});

it('names each plural form by the numbers that choose it, the language\'s own rule and borrowed ones alike', function () {
    $forms = new PluralForms;

    expect($forms->count('en'))->toBe(2)
        ->and($forms->names('en', 2))->toBe(['1', '0, 2, 3…'])
        ->and($forms->count('uk'))->toBe(3)
        ->and($forms->names('uk', 3))->toBe(['1, 21, 31…', '2, 3, 4…', '0, 5, 6…'])
        ->and($forms->count('ja'))->toBe(1)
        ->and($forms->count('ar'))->toBe(6)
        // Montenegrin takes Serbian's rule, as the site does.
        ->and($forms->names('cnr', 3))->toBe($forms->names('sr', 3))
        ->and($forms->names('uk', 1))->toBe(['Any number'])
        ->and($forms->names('en', 3)[2])->toBe('Never used');
});

it('finds the files that write a key out whole, and none for a key the code puts together', function () {
    $this->scratch[] = $lang = scratchSiteTextLang([
        'en' => ['ui' => ['nav' => ['hot' => 'Hot', 'new' => 'New', 'top' => 'Top']], 'mail' => ['subject' => 'Hello']],
    ]);
    $this->scratch[] = $root = makeScratchDir('site-text-app', ['/app/Http', '/resources/views/feed', '/lang', '/vendor']);

    file_put_contents("{$root}/app/Http/Menu.php", "<?php return [__('ui.nav.hot'), __(\"ui.nav.{\$item}\")];");
    file_put_contents("{$root}/resources/views/feed/menu.blade.php", "{{ __('ui.nav.hot') }} @lang(\"mail.subject\") {{ __('ui.nav.top') }}");
    file_put_contents("{$root}/app/Http/notes.txt", "__('ui.nav.new')");
    // Outside the code read: a catalog's own file, and a package.
    file_put_contents("{$root}/lang/x.php", "<?php 'ui.nav.new';");
    file_put_contents("{$root}/vendor/x.php", "<?php 'ui.nav.new';");

    $usages = new SiteTextUsages(new SiteTextCatalog(new TranslationCatalogInspector($lang)), $root);

    expect($usages->of('ui.nav.hot'))->toBe(['app/Http/Menu.php', 'resources/views/feed/menu.blade.php'])
        ->and($usages->of('ui.nav.top'))->toBe(['resources/views/feed/menu.blade.php'])
        ->and($usages->of('mail.subject'))->toBe(['resources/views/feed/menu.blade.php'])
        ->and($usages->of('ui.nav.new'))->toBe([]);
});
