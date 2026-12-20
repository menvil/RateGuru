<?php

use App\Models\SiteTextReview;
use App\Support\Seo\Indexing;
use App\Support\Seo\SearchableEditions;
use App\Support\Translations\SiteText;
use App\Support\Translations\SiteTextCatalog;
use Illuminate\Support\Facades\DB;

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
