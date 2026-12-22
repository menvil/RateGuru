<?php

use App\Actions\Languages\KeepEditionsInSearchAction;
use App\Models\EditionInSearch;
use App\Models\Post;
use App\Models\SiteTextReview;
use App\Models\User;
use App\Support\Locale\LanguagePrefix;
use App\Support\Seo\EditionOffering;
use App\Support\Seo\Indexing;
use App\Support\Seo\SearchableEditions;
use App\Support\Translations\SiteText;
use App\Support\Translations\SiteTextCatalog;
use App\Support\Urls\PostUrl;
use App\Support\Urls\SiteUrl;
use Carbon\CarbonImmutable;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;

/**
 * Language editions in search (docs/architecture/language-editions.md,
 * "Search"): an edition goes to search engines only when its language is
 * fully translated — the application's catalogs, the project's content none
 * of it missing or outdated, the site texts none left behind their English.
 * One that is not is served, but left out of the index and followed.
 *
 * Roles, not languages: the edition fully translated, and one that is not.
 */
beforeEach(function () {
    app()['env'] = 'production';
    [$this->edition, $this->untranslated] = twoTranslatedLocales();
    offerLocales([$this->edition, $this->untranslated]);
    allowLanguageEditions();
    fullyTranslateInto([$this->edition]);
});

/**
 * The canonical link, the alternates and the share card's link a page names.
 *
 * @return array{canonical: list<string>, alternates: array<string, string>, og: ?string}
 */
function addressesNamedBy(string $html): array
{
    preg_match_all('/<link rel="canonical" href="([^"]+)">/', $html, $canonical);
    preg_match_all('/<link rel="alternate" hreflang="([^"]+)" href="([^"]+)">/', $html, $alternates);
    preg_match('/<meta property="og:url" content="([^"]+)">/', $html, $og);

    return ['canonical' => $canonical[1], 'alternates' => array_combine($alternates[1], $alternates[2]), 'og' => $og[1] ?? null];
}

/** A profile worth a search result (Indexing::profileIsIndexable()). */
function indexableProfile(): User
{
    $owner = User::factory()->create(['created_at' => now()->subDays(30), 'trust_level' => 1]);
    Post::factory()->published()->create(['user_id' => $owner->id]);

    return $owner;
}

// Which editions go to search ------------------------------------------------------------------------------------------

it('offers search engines the edition of a language fully translated, and no other', function () {
    expect(app(SearchableEditions::class)->codes())->toBe([$this->edition]);

    expect($this->get("/{$this->edition}/about")->assertOk()->headers->get(Indexing::HEADER))->toBeNull()
        ->and($this->get("/{$this->untranslated}/about")->assertOk()->headers->get(Indexing::HEADER))->toBe('noindex, follow')
        ->and($this->get('/about')->assertOk()->headers->get(Indexing::HEADER))->toBeNull();
});

it('takes an edition out of search while a text of the project\'s has no translation in its language', function () {
    untranslatedCategory();
    app(SearchableEditions::class)->forget();

    expect(app(SearchableEditions::class)->codes())->toBe([])
        ->and($this->get("/{$this->edition}/about")->headers->get(Indexing::HEADER))->toBe('noindex, follow');
});

it('takes an edition out of search while a translation was made from English its text no longer has', function () {
    outdatedCategory($this->edition);
    app(SearchableEditions::class)->forget();

    expect(app(SearchableEditions::class)->codes())->toBe([]);
});

it('takes an edition out of search while a site text checked once was left as it was when its English moved on', function () {
    $line = collect(app(SiteTextCatalog::class)->texts($this->edition))->first(fn (SiteText $text): bool => ! $text->isMissing());
    $check = SiteTextReview::query()->create(['locale' => $this->edition, 'key' => $line->key, 'english' => 'What the English said before', 'translation' => $line->translation, 'reviewed_at' => now()]);
    app(SearchableEditions::class)->forget();

    expect(app(SearchableEditions::class)->codes())->toBe([]);

    // Translated again with the English: up to date, if not checked since.
    $check->update(['translation' => 'What the language said before']);
    app(SearchableEditions::class)->forget();

    expect(app(SearchableEditions::class)->codes())->toBe([$this->edition]);
});

// Staying in search ----------------------------------------------------------------------------------------------------

it('enters an edition into search once its language is fully translated, and keeps it there', function () {
    expect(EditionInSearch::query()->pluck('locale')->all())->toBe([]);

    expect(app(SearchableEditions::class)->codes())->toBe([$this->edition])
        ->and(EditionInSearch::query()->pluck('locale')->all())->toBe([$this->edition]);

    // A language short of fully translated never enters, however long it waits.
    $this->travel(30)->days();
    app(SearchableEditions::class)->forget();

    expect(app(SearchableEditions::class)->codes())->toBe([$this->edition]);
});

it('keeps an edition in search through a gap in its translations shorter than the grace period', function () {
    app(SearchableEditions::class)->codes();
    $category = untranslatedCategory();
    app(SearchableEditions::class)->forget();

    expect(app(SearchableEditions::class)->codes())->toBe([$this->edition])
        ->and($this->get("/{$this->edition}/about")->headers->get(Indexing::HEADER))->toBeNull()
        ->and(addressesNamedBy($this->get("/{$this->edition}/about")->getContent())['canonical'])->toBe([url("/{$this->edition}/about")]);

    $this->travel(config('locales.editions.search_grace_days') - 1)->days();
    app(SearchableEditions::class)->forget();

    expect(app(SearchableEditions::class)->codes())->toBe([$this->edition]);

    // Translated again in time: the gap is forgotten, and the grace starts afresh at the next one.
    $category->update(['name_translations' => [$this->edition => 'Kategorie']]);
    app(SearchableEditions::class)->forget();

    expect(app(SearchableEditions::class)->codes())->toBe([$this->edition])
        ->and(EditionInSearch::query()->sole()->failing_since)->toBeNull();
});

it('takes an edition out of search once its language has been short of fully translated for the grace period', function () {
    app(SearchableEditions::class)->codes();
    untranslatedCategory();
    app(SearchableEditions::class)->forget();
    app(SearchableEditions::class)->codes();

    $this->travel(config('locales.editions.search_grace_days'))->days();
    app(SearchableEditions::class)->forget();

    expect(app(SearchableEditions::class)->codes())->toBe([])
        ->and(EditionInSearch::query()->count())->toBe(0)
        ->and($this->get("/{$this->edition}/about")->headers->get(Indexing::HEADER))->toBe('noindex, follow');
});

it('takes the grace period from the configuration', function () {
    config(['locales.editions.search_grace_days' => 1]);
    app(SearchableEditions::class)->codes();
    untranslatedCategory();
    app(SearchableEditions::class)->forget();
    app(SearchableEditions::class)->codes();

    $this->travel(1)->days();
    app(SearchableEditions::class)->forget();

    expect(app(SearchableEditions::class)->codes())->toBe([]);
});

it('takes an edition out of search at the first reading that finds it short, with no grace period', function () {
    config(['locales.editions.search_grace_days' => 0]);
    app(SearchableEditions::class)->codes();
    untranslatedCategory();
    app(SearchableEditions::class)->forget();

    expect(app(SearchableEditions::class)->codes())->toBe([])
        ->and(EditionInSearch::query()->count())->toBe(0);
});

it('takes an edition out of search at once when its language is no longer offered', function () {
    app(SearchableEditions::class)->codes();
    offerLocales([$this->untranslated]);
    app(SearchableEditions::class)->forget();

    expect(app(SearchableEditions::class)->codes())->toBe([])
        ->and(EditionInSearch::query()->count())->toBe(0);
});

it('takes a withdrawn edition out of search at once, to enter again only through a full reading', function () {
    expect(app(SearchableEditions::class)->codes())->toBe([$this->edition]);

    // Withdrawn: out at once, without a reading.
    offerLocales([$this->untranslated]);

    expect(EditionInSearch::query()->count())->toBe(0);

    // Offered again, the reading made before still fresh in the cache: read afresh, and short of translated now.
    untranslatedCategory();
    offerLocales([$this->edition, $this->untranslated]);

    expect(app(SearchableEditions::class)->codes())->toBe([])
        ->and(EditionInSearch::query()->count())->toBe(0)
        ->and($this->get("/{$this->edition}/about")->headers->get(Indexing::HEADER))->toBe('noindex, follow');
});

it('takes every edition out of search when the last language besides English is withdrawn', function () {
    app(SearchableEditions::class)->codes();

    offerLocales([]);
    app(SearchableEditions::class)->warm();

    expect(EditionInSearch::query()->count())->toBe(0);
});

it('keeps the editions in search while the switch is off', function () {
    app(SearchableEditions::class)->codes();
    allowLanguageEditions(false);
    app(SearchableEditions::class)->warm();

    expect(EditionInSearch::query()->pluck('locale')->all())->toBe([$this->edition]);
});

it('lets no reading of an earlier offering take out of search an edition a newer one entered', function () {
    $third = translatedLocales()[2];
    // A reading of today's languages begins, and takes its time over every catalog...
    $earlier = app(EditionOffering::class)->current();

    // ...while a third language is offered, and the new offering's reading enters it.
    offerLocales([$this->edition, $this->untranslated, $third]);
    fullyTranslateInto([$this->edition, $third]);

    expect(app(SearchableEditions::class)->codes())->toBe([$this->edition, $third]);

    // The earlier reading writes last: the third language is none of its own, and it stays.
    app(KeepEditionsInSearchAction::class)->handle([$this->edition, $this->untranslated], [$this->edition], CarbonImmutable::now(), $earlier);

    expect(EditionInSearch::query()->orderBy('locale')->pluck('locale')->all())->toEqualCanonicalizing([$this->edition, $third]);
});

it('writes the editions in search one reading at a time', function () {
    $writing = Cache::lock('seo:editions-in-search:writing', 60);
    expect($writing->get())->toBeTrue();

    // Another reading writing: this one waits its turn, and writes nothing past it.
    expect(app(KeepEditionsInSearchAction::class)->handle([$this->edition], [$this->edition], CarbonImmutable::now(), app(EditionOffering::class)->current()))->toBe([])
        ->and(EditionInSearch::query()->count())->toBe(0);

    $writing->release();

    expect(app(KeepEditionsInSearchAction::class)->handle([$this->edition], [$this->edition], CarbonImmutable::now(), app(EditionOffering::class)->current()))->toBe([$this->edition]);
});

it('finishes a withdrawal that waited too long for its turn at the next reading, the last edition\'s too', function () {
    app(SearchableEditions::class)->codes();
    $writing = Cache::lock('seo:editions-in-search:writing', 60);
    expect($writing->get())->toBeTrue();

    // Withdrawn while another reading writes: this withdrawal waits its turn too long, and the edition stays for now.
    offerLocales([]);

    expect(EditionInSearch::query()->count())->toBe(1);

    $writing->release();
    app(SearchableEditions::class)->forget();

    expect(app(SearchableEditions::class)->codes())->toBe([])
        ->and(EditionInSearch::query()->count())->toBe(0);
});

it('lets no withdrawal of an earlier offering take out of search an edition a newer one entered', function () {
    $third = translatedLocales()[2];
    $earlier = app(EditionOffering::class)->current();
    offerLocales([$this->edition, $this->untranslated, $third]);
    fullyTranslateInto([$this->edition, $third]);
    app(SearchableEditions::class)->codes();

    // A withdrawal worked out in the earlier offering, of a language the newer one offers, comes last.
    app(KeepEditionsInSearchAction::class)->withdraw([$this->edition], $earlier);

    expect(EditionInSearch::query()->pluck('locale')->all())->toEqualCanonicalizing([$this->edition, $third]);
});

it('reads which offering it is in once for a reading, its key and its writes alike', function () {
    // The reading made, and a page after it: only a write reads the offering again, to see whether a newer one began.
    app(SearchableEditions::class)->codes();
    app()->forgetScopedInstances();
    $read = 0;
    Event::listen([CacheHit::class, CacheMissed::class], function (CacheHit|CacheMissed $event) use (&$read): void {
        $read += $event->key === 'seo:editions-in-search:offering' ? 1 : 0;
    });

    expect(app(SearchableEditions::class)->codes())->toBe([$this->edition])
        ->and($read)->toBe(1);
});

it('goes by the editions the last reading left in search while another page works a missing reading out, reading nothing itself', function () {
    expect(app(SearchableEditions::class)->codes())->toBe([$this->edition]);

    app(SearchableEditions::class)->forget();
    $working = Cache::lock('seo:editions-in-search:'.Cache::get('seo:editions-in-search:offering').':'.implode(',', [$this->edition, $this->untranslated]).':working-out', 120);
    expect($working->get())->toBeTrue();
    $read = [];
    DB::listen(function ($query) use (&$read): void {
        $read[] = $query->sql;
    });

    expect(app(SearchableEditions::class)->codes())->toBe([$this->edition])
        ->and(collect($read)->filter(fn (string $sql): bool => str_contains($sql, 'site_text_reviews') || str_contains($sql, 'project_translation_sources'))->all())->toBe([]);

    // With no reading ever made, no edition is in search until one is.
    EditionInSearch::query()->delete();
    app(SearchableEditions::class)->forget();

    expect(app(SearchableEditions::class)->codes())->toBe([]);

    $working->release();
    app(SearchableEditions::class)->forget();

    expect(app(SearchableEditions::class)->codes())->toBe([$this->edition]);
});

it('writes a reading\'s editions in search in one statement, however many there are', function () {
    $languages = array_slice(translatedLocales(), 0, 3);
    offerLocales($languages);
    fullyTranslateInto($languages);
    $writes = function (Closure $reading): int {
        $written = 0;
        DB::listen(function ($query) use (&$written): void {
            $written += preg_match('/^\s*(insert|update|delete)\b.*editions_in_search/is', $query->sql) === 1 ? 1 : 0;
        });
        $reading();

        return $written;
    };

    expect($writes(fn () => app(SearchableEditions::class)->codes()))->toBe(1)
        ->and(app(SearchableEditions::class)->codes())->toBe($languages);

    // All three short of translated at once: one statement marks them.
    untranslatedCategory();
    app(SearchableEditions::class)->forget();

    expect($writes(fn () => app(SearchableEditions::class)->codes()))->toBe(1)
        ->and(EditionInSearch::query()->whereNotNull('failing_since')->count())->toBe(3);

    // Nothing changed: nothing written.
    app(SearchableEditions::class)->forget();

    expect($writes(fn () => app(SearchableEditions::class)->codes()))->toBe(0);
});

it('offers no edition while the switch is off, and reads nothing to tell', function () {
    allowLanguageEditions(false);
    $read = [];
    DB::listen(function ($query) use (&$read): void {
        $read[] = $query->sql;
    });

    expect(app(SearchableEditions::class)->codes())->toBe([])
        ->and(collect($read)->filter(fn (string $sql): bool => str_contains($sql, 'site_text_reviews') || str_contains($sql, 'project_translation_sources'))->all())->toBe([]);
});

it('works out which editions are translated once, then reads it from the cache on every page', function () {
    $this->get("/{$this->edition}/about")->assertOk();
    app()->forgetScopedInstances();

    $read = [];
    DB::listen(function ($query) use (&$read): void {
        $read[] = $query->sql;
    });

    $this->get("/{$this->edition}/about")->assertOk();
    $this->get("/{$this->untranslated}/about")->assertOk();

    expect(collect($read)->filter(fn (string $sql): bool => str_contains($sql, 'site_text_reviews') || str_contains($sql, 'project_translation_sources'))->all())->toBe([]);
});

// Canonical and alternates --------------------------------------------------------------------------------------------

it('names an offered edition\'s feed, static page and profile as their own canonical, and links every offered language', function (Closure $path) {
    $path = $path();
    $plain = url($path);
    $edition = app(LanguagePrefix::class)->swap($plain, $this->edition);
    $alternates = ['en' => $plain, $this->edition => $edition, 'x-default' => $plain];

    $atEdition = addressesNamedBy($this->get($edition)->assertOk()->getContent());
    $atPlain = addressesNamedBy($this->get($plain)->assertOk()->getContent());

    expect($atEdition['canonical'])->toBe([$edition])
        ->and($atEdition['alternates'])->toBe($alternates)
        ->and($atEdition['og'])->toBe($plain)
        ->and($atPlain['canonical'])->toBe([$plain])
        ->and($atPlain['alternates'])->toBe($alternates)
        ->and($atPlain['og'])->toBe($plain);
})->with([
    'the feed' => fn () => '/',
    'a later page of the feed' => function () {
        config()->set('feed.default_per_page', 1);
        Post::factory()->published()->count(2)->create();

        return '/?page=2';
    },
    'a static page' => fn () => '/about',
    'a profile' => fn () => '/u/'.indexableProfile()->username,
]);

it('names a page and its languages under the path the site is installed at', function () {
    // The site installed under /community, as the web server hands its requests over.
    $installed = ['SCRIPT_NAME' => '/community/index.php', 'PHP_SELF' => '/community/index.php', 'SCRIPT_FILENAME' => public_path('index.php')];
    $site = rtrim((string) config('app.url'), '/').'/community';
    $alternates = ['en' => "{$site}/about", $this->edition => "{$site}/{$this->edition}/about", 'x-default' => "{$site}/about"];

    $atEdition = addressesNamedBy(sentAsTheServerHandsItOver("/community/{$this->edition}/about", $installed)->assertOk()->getContent());
    $atPlain = addressesNamedBy(sentAsTheServerHandsItOver('/community/about', $installed)->assertOk()->getContent());

    expect($atEdition['canonical'])->toBe(["{$site}/{$this->edition}/about"])
        ->and($atEdition['alternates'])->toBe($alternates)
        ->and($atEdition['og'])->toBe("{$site}/about")
        ->and($atPlain['canonical'])->toBe(["{$site}/about"])
        ->and($atPlain['alternates'])->toBe($alternates);

    // The language switcher takes a reader of the edition to the plain page under the same folder.
    URL::forceRootUrl($site);

    expect(app(LanguagePrefix::class)->afterChoosing("{$site}/{$this->edition}/about?x=1", 'en'))->toBe("{$site}/about?x=1");
});

it('names the plain address from an edition not offered, and links no language', function () {
    $named = addressesNamedBy($this->get("/{$this->untranslated}/about")->assertOk()->getContent());

    expect($named['canonical'])->toBe([url('/about')])
        ->and($named['alternates'])->toBe([])
        ->and($named['og'])->toBe(url('/about'));
});

it('links no language from a page left out of the index', function (string $path) {
    expect(addressesNamedBy($this->get("/{$this->edition}{$path}")->assertOk()->getContent())['alternates'])->toBe([]);
})->with([
    'the feed with a choice in it' => ['?sort=top'],
    'signing in' => ['/login'],
]);

it('names a post by the edition of its language while that edition is offered, the plain address otherwise, and links no language', function () {
    $own = Post::factory()->published()->create(['language' => $this->edition]);
    $untranslated = Post::factory()->published()->create(['language' => $this->untranslated]);
    $english = Post::factory()->published()->create(['language' => 'en']);
    $unknown = Post::factory()->published()->create(['language' => null]);

    foreach (["/posts/{$own->id}", "/{$this->edition}/posts/{$own->id}", "/{$this->untranslated}/posts/{$own->id}"] as $address) {
        $named = addressesNamedBy($this->get($address)->assertOk()->getContent());

        expect($named['canonical'])->toBe([url("/{$this->edition}/posts/{$own->id}")], $address)
            ->and($named['alternates'])->toBe([])
            ->and($named['og'])->toBe(url("/posts/{$own->id}"));
    }

    $this->get("/{$this->edition}/posts/{$own->id}")->assertSee('value="'.url("/posts/{$own->id}").'"', false);

    foreach ([$untranslated, $english, $unknown] as $post) {
        expect(addressesNamedBy($this->get("/{$this->edition}/posts/{$post->id}")->assertOk()->getContent())['canonical'])->toBe([url("/posts/{$post->id}")]);
    }
});

it('names a game by its plain address from every edition, and links no language', function () {
    $slug = liveGame(publishableGameDraft())->game->slug;

    $named = addressesNamedBy($this->get("/{$this->edition}/games/{$slug}")->assertOk()->getContent());

    expect($named['canonical'])->toBe([url("/games/{$slug}")])
        ->and($named['alternates'])->toBe([])
        ->and($named['og'])->toBe(url("/games/{$slug}"));
});

it('names every page as before while the switch is off', function () {
    $post = Post::factory()->published()->create(['language' => $this->edition]);
    allowLanguageEditions(false);

    foreach (['/' => url('/'), '/about' => url('/about'), "/posts/{$post->id}" => url("/posts/{$post->id}")] as $address => $canonical) {
        $named = addressesNamedBy($this->get($address)->assertOk()->getContent());

        expect($named['canonical'])->toBe([$canonical])
            ->and($named['alternates'])->toBe([])
            ->and($named['og'])->toBe($canonical);
    }
});

// The sitemap ---------------------------------------------------------------------------------------------------------

it('lists files of their own for each edition offered, and none for one that is not', function () {
    indexableProfile();

    expect(sitemapLocations($this->get('/sitemap.xml')->assertOk()->getContent()))->toBe([
        url('/sitemaps/pages.xml'),
        url('/sitemaps/posts-1.xml'),
        url('/sitemaps/profiles-1.xml'),
        url("/sitemaps/pages-{$this->edition}.xml"),
        url("/sitemaps/profiles-{$this->edition}-1.xml"),
    ]);

    $this->get("/sitemaps/pages-{$this->untranslated}.xml")->assertNotFound();
    $this->get("/sitemaps/profiles-{$this->untranslated}-1.xml")->assertNotFound();
    $this->get("/sitemaps/posts-{$this->edition}-1.xml")->assertNotFound();
});

it('lists an offered edition\'s home page, static pages and profiles at its addresses', function () {
    $owner = indexableProfile();

    expect(sitemapLocations($this->get("/sitemaps/pages-{$this->edition}.xml")->assertOk()->getContent()))
        ->toContain(url("/{$this->edition}"), url("/{$this->edition}/about"), url("/{$this->edition}/privacy"))
        ->not->toContain(url('/about'))
        ->and(sitemapLocations($this->get("/sitemaps/profiles-{$this->edition}-1.xml")->assertOk()->getContent()))
        ->toBe([url("/{$this->edition}/u/{$owner->username}")]);
});

it('lists each post once, at the address it names', function () {
    $own = Post::factory()->published()->create(['language' => $this->edition]);
    $untranslated = Post::factory()->published()->create(['language' => $this->untranslated]);

    expect(sitemapLocations($this->get('/sitemaps/posts-1.xml')->assertOk()->getContent()))
        ->toContain(url("/{$this->edition}/posts/{$own->id}"), url("/posts/{$untranslated->id}"))
        ->not->toContain(url("/posts/{$own->id}"));
});

it('keeps an edition\'s files through a gap in its translations, and takes them out at once when it leaves search', function () {
    expect(sitemapLocations($this->get('/sitemap.xml')->getContent()))->toContain(url("/sitemaps/pages-{$this->edition}.xml"));

    untranslatedCategory();
    app(SearchableEditions::class)->forget();

    expect(sitemapLocations($this->get('/sitemap.xml')->getContent()))->toContain(url("/sitemaps/pages-{$this->edition}.xml"));

    $this->travel(config('locales.editions.search_grace_days'))->days();
    app(SearchableEditions::class)->forget();

    expect(sitemapLocations($this->get('/sitemap.xml')->getContent()))->not->toContain(url("/sitemaps/pages-{$this->edition}.xml"));
    $this->get("/sitemaps/pages-{$this->edition}.xml")->assertNotFound();
});
it('finds no sitemap file of an edition not in search, keeping nothing of it, the switch off or the code unknown', function (Closure $setUp, string $file) {
    $setUp($this);
    $file = str_replace(['{edition}', '{untranslated}'], [$this->edition, $this->untranslated], $file);
    Event::fake([CacheMissed::class, KeyWritten::class]);

    $this->get("/sitemaps/{$file}.xml")->assertNotFound();

    Event::assertNotDispatched(CacheMissed::class, fn (CacheMissed $event): bool => str_starts_with($event->key, 'seo:sitemap'));
    Event::assertNotDispatched(KeyWritten::class, fn (KeyWritten $event): bool => str_starts_with($event->key, 'seo:sitemap'));
})->with([
    'editions off' => [fn ($test) => allowLanguageEditions(false), 'pages-{edition}'],
    'editions off, a profiles file' => [fn ($test) => allowLanguageEditions(false), 'profiles-{edition}-1'],
    'an edition not in search' => [fn ($test) => null, 'pages-{untranslated}'],
    'a code that is no language' => [fn ($test) => null, 'pages-zz'],
    'a code that is no language, a profiles file' => [fn ($test) => null, 'profiles-zz-1'],
]);

it('lists the sitemap as before while the switch is off', function () {
    $post = Post::factory()->published()->create(['language' => $this->edition]);
    allowLanguageEditions(false);

    expect(sitemapLocations($this->get('/sitemap.xml')->assertOk()->getContent()))->toBe([url('/sitemaps/pages.xml'), url('/sitemaps/posts-1.xml')])
        ->and(sitemapLocations($this->get('/sitemaps/posts-1.xml')->assertOk()->getContent()))->toBe([url("/posts/{$post->id}")]);
    $this->get("/sitemaps/pages-{$this->edition}.xml")->assertNotFound();
});

it('names the site\'s own address once, under the path it is installed at, whatever host was asked', function () {
    config(['app.url' => 'https://example.test/community']);
    // A request to the site installed under /community, as the web server hands it over: its root carries the folder.
    URL::forceRootUrl('https://other.example/community');
    $post = Post::factory()->published()->create(['language' => $this->edition]);

    expect(SiteUrl::route('pages.about'))->toBe('https://example.test/community/about')
        ->and(SiteUrl::route('feed'))->toBe('https://example.test/community')
        ->and(SiteUrl::route('pages.about', edition: $this->edition))->toBe("https://example.test/community/{$this->edition}/about")
        ->and(app(PostUrl::class)->canonical($post))->toBe("https://example.test/community/{$this->edition}/posts/{$post->id}")
        ->and(app(PostUrl::class)->shareable($post))->toBe("https://example.test/community/posts/{$post->id}");
});

it('lists an edition\'s pages at the site\'s own address, whatever host the crawler asked', function () {
    config(['app.url' => 'https://site.example']);

    expect(sitemapLocations($this->get("http://other.example/sitemaps/pages-{$this->edition}.xml")->assertOk()->getContent()))
        ->each->toStartWith("https://site.example/{$this->edition}");
});
