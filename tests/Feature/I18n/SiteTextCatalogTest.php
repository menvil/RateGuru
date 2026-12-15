<?php

use App\Support\Locale\PluralForms;
use App\Support\Translations\SiteText;
use App\Support\Translations\SiteTextCatalog;
use App\Support\Translations\SiteTextUsages;
use Illuminate\Support\Facades\Cache;

/**
 * The site's own text as Translation Center lists it (SiteTextCatalog), the
 * names of a line's plural forms (PluralForms), and where the code names a
 * line (SiteTextUsages) — read here from catalogs and a copy of an
 * application each test writes, so what they read is exactly that.
 */
afterEach(function () {
    removeCatalogScratchDirectory($this);

    if (isset($this->application)) {
        removeScratchDir($this->application);
    }
});

it('lists every line of the catalogs every language translates, English beside the language\'s, in file order', function () {
    $catalog = new SiteTextCatalog(catalogFixture([
        'en' => [
            'ui' => ['nav' => ['hot' => 'Hot', 'new' => 'New'], 'votes' => ':count vote|:count votes'],
            'mail' => ['subject' => 'Hello'],
            'admin' => ['title' => 'Only in English'],
        ],
        'bg' => [
            'ui' => ['nav' => ['hot' => 'Популярни'], 'votes' => ':count глас|:count гласа'],
            'mail' => ['subject' => 'Hello'],
        ],
    ]));

    $texts = $catalog->texts('bg');

    expect(array_map(fn (SiteText $text): array => [$text->key, $text->english, $text->translation], $texts))->toBe([
        ['mail.subject', 'Hello', 'Hello'],
        ['ui.nav.hot', 'Hot', 'Популярни'],
        ['ui.nav.new', 'New', null],
        ['ui.votes', ':count vote|:count votes', ':count глас|:count гласа'],
    ])
        ->and($texts[0]->isSameAsEnglish())->toBeTrue()
        ->and($texts[1]->isSameAsEnglish())->toBeFalse()
        ->and($texts[2]->isMissing())->toBeTrue()
        ->and($texts[2]->isSameAsEnglish())->toBeFalse()
        ->and($catalog->count())->toBe(4);
});

it('finds one line by its key, and nothing for anything that is not one', function () {
    $catalog = new SiteTextCatalog(catalogFixture([
        'en' => ['ui' => ['nav' => ['hot' => 'Hot']], 'admin' => ['title' => 'Only in English']],
        'bg' => ['ui' => ['nav' => ['hot' => 'Популярни']]],
    ]));

    expect($catalog->find('ui.nav.hot', 'bg')?->translation)->toBe('Популярни')
        ->and($catalog->find('ui.nav', 'bg'))->toBeNull()
        ->and($catalog->find('ui.nav.cold', 'bg'))->toBeNull()
        ->and($catalog->find('admin.title', 'bg'))->toBeNull()
        ->and($catalog->find('../en/ui.nav.hot', 'bg'))->toBeNull()
        ->and($catalog->find('nothing', 'bg'))->toBeNull()
        ->and($catalog->find(['ui.nav.hot'], 'bg'))->toBeNull()
        ->and($catalog->find('ui.nav.hot', 'de')?->isMissing())->toBeTrue();
});

it('reads a line with a number form by form, leaving out the conditions Laravel chooses by and nothing else', function () {
    $text = new SiteText('ui.votes', 'ui', '{0} No votes|[1,*] :count votes by :name', '{0} Няма|[1,*] :count гласа от :name');

    expect($text->isPlural())->toBeTrue()
        ->and($text->englishForms())->toBe(['No votes', ':count votes by :name'])
        ->and($text->translationForms())->toBe(['Няма', ':count гласа от :name'])
        ->and($text->placeholders())->toBe([':count', ':name'])
        // Brackets that are no condition are text, as visitors read them.
        ->and((new SiteText('ui.drafts', 'ui', '[Draft] :count post|[Draft] :count posts', null))->englishForms())->toBe(['[Draft] :count post', '[Draft] :count posts']);

    $plain = new SiteText('ui.nav.hot', 'ui', 'Hot', null);

    expect($plain->isPlural())->toBeFalse()
        ->and($plain->englishForms())->toBe(['Hot'])
        ->and($plain->translationForms())->toBe([]);
});

it('names each plural form by the numbers that show it, the language\'s own rule and a borrowed one alike', function () {
    $forms = new PluralForms;

    expect($forms->count('en'))->toBe(2)
        ->and($forms->names('en', ':count vote|:count votes'))->toBe(['1', '0, 2, 3…'])
        ->and($forms->count('uk'))->toBe(3)
        ->and($forms->names('uk', 'a|b|c'))->toBe(['1, 21, 31…', '2, 3, 4…', '0, 5, 6…'])
        ->and($forms->count('ja'))->toBe(1)
        ->and($forms->count('ar'))->toBe(6)
        // Montenegrin takes Serbian's rule, as the site does.
        ->and($forms->names('cnr', 'a|b|c'))->toBe($forms->names('sr', 'a|b|c'))
        ->and($forms->names('uk', 'a'))->toBe(['Any number']);
});

it('names the forms as Laravel chooses them: a condition first, then the rule, then the first form for what is left', function () {
    $forms = new PluralForms;

    expect($forms->names('en', '{0} No votes|[1,*] :count votes'))->toBe(['0', '1, 2, 3…'])
        // A condition wins over the rule — 21 is not the first form in Ukrainian here — and
        // 0, which neither condition takes, falls back to the first form.
        ->and($forms->names('uk', '{1} ONE|[2,*] MANY'))->toBe(['0, 1', '2, 3, 4…'])
        // A line short of a form shows which numbers fall back to the first, as visitors read them.
        ->and($forms->names('uk', 'ONE|FEW'))->toBe(['0, 1, 5…', '2, 3, 4…'])
        // A form no number reaches says so.
        ->and($forms->names('en', 'a|b|c'))->toBe(['1', '0, 2, 3…', 'Never used'])
        // A form its condition gives a number past the usual ones is used, at that number.
        ->and($forms->names('en', 'one|other|{1000} milestone'))->toBe(['1', '0, 2, 3…', '1000'])
        // Conditions that overlap: the exact one wins at 1000, the interval from 1001 on.
        ->and($forms->names('en', 'one|other|{1000} exact|[1000,*] large'))->toBe(['1', '0, 2, 3…', '1000', '1001, 1002, 1003…'])
        // An interval over every number tried by the rule: its forms show past it.
        ->and($forms->names('uk', '[0,1000] first|second|third'))->toBe(['0, 1, 2…', '1002, 1003, 1004…', '1005, 1006, 1007…'])
        // Slovenian's first forms come back once every 100 numbers: three of them, and more after.
        ->and($forms->names('sl', 'a|b|c|d'))->toBe(['1, 101, 201…', '2, 102, 202…', '3, 4, 103…', '0, 5, 6…'])
        ->and($forms->names('sl', 'a|{203} b|c|d')[0])->toBe('1, 101, 201…');
});

it('finds the files that write a key out whole, and none for a key the code puts together', function () {
    $catalog = new SiteTextCatalog(catalogFixture([
        'en' => ['ui' => ['nav' => ['hot' => 'Hot', 'new' => 'New', 'top' => 'Top']], 'mail' => ['subject' => 'Hello']],
    ]));
    $this->application = $root = makeScratchDir('site-text-app', ['/app/Http', '/resources/views/feed', '/bootstrap/cache', '/lang', '/vendor']);

    file_put_contents("{$root}/app/Http/Menu.php", "<?php return [__('ui.nav.hot'), __(\"ui.nav.{\$item}\")];");
    file_put_contents("{$root}/resources/views/feed/menu.blade.php", "{{ __('ui.nav.hot') }} @lang(\"mail.subject\") {{ __('ui.nav.top') }}");
    file_put_contents("{$root}/app/Http/notes.txt", "__('ui.nav.new')");
    // Not the code read: the deploy's caches, a catalog's own file, and a package.
    file_put_contents("{$root}/bootstrap/cache/config.php", "<?php return ['share' => 'ui.nav.new'];");
    file_put_contents("{$root}/lang/x.php", "<?php 'ui.nav.new';");
    file_put_contents("{$root}/vendor/x.php", "<?php 'ui.nav.new';");

    $usages = new SiteTextUsages($catalog, $root);

    expect($usages->of('ui.nav.hot'))->toBe(['app/Http/Menu.php', 'resources/views/feed/menu.blade.php'])
        ->and($usages->of('ui.nav.top'))->toBe(['resources/views/feed/menu.blade.php'])
        ->and($usages->of('mail.subject'))->toBe(['resources/views/feed/menu.blade.php'])
        ->and($usages->of('ui.nav.new'))->toBe([]);
});

it('reads a deployed release\'s code once, keeping the answer under its commit, and a working copy every time', function () {
    Cache::flush();

    config(['deployment.commit' => null]);
    app(SiteTextUsages::class)->of('mail.verify.action');

    expect(Cache::has('site-text-usages:'))->toBeFalse();

    config(['deployment.commit' => 'abc1234']);
    $answer = app(SiteTextUsages::class)->of('mail.verify.action');

    expect(Cache::get('site-text-usages:abc1234'))->toBeArray()
        ->and(Cache::get('site-text-usages:abc1234')['mail.verify.action'] ?? null)->toBe($answer)
        ->and($answer)->not->toBeEmpty();

    // Another release is read afresh, never given this one's answer.
    Cache::put('site-text-usages:abc1234', ['mail.verify.action' => ['stale.php']], 60);

    expect(app(SiteTextUsages::class)->of('mail.verify.action'))->toBe(['stale.php']);

    config(['deployment.commit' => 'def5678']);

    expect(app(SiteTextUsages::class)->of('mail.verify.action'))->toBe($answer);
});
