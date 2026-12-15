<?php

use App\Actions\Translations\BatchSiteTextSuggestionsAction;
use App\Enums\SiteTextSuggestionStatus;
use App\Models\SiteTextSuggestion;
use App\Models\User;
use App\Support\Translations\SiteTextBatchFile;

/**
 * rateguru:translations:apply-reviews: a batch file applied to lang/, each
 * line changed only while it reads what it read when the change was accepted,
 * and put back with --undo the same way. Run here against a scratch copy of
 * the catalogs it changes.
 */
beforeEach(function () {
    $root = catalogScratchDirectory();

    foreach (['bg', 'en', 'uk'] as $locale) {
        mkdir("{$root}/{$locale}");
        copy(lang_path("{$locale}/ui.php"), "{$root}/{$locale}/ui.php");
    }

    $this->originalLangPath = lang_path();
    app()->useLangPath($root);
});

afterEach(function () {
    app()->useLangPath($this->originalLangPath);
    removeCatalogScratchDirectory($this);
});

/** A batch file of the changes given, in the scratch directory; its path. */
function batchFileOf(array $changes): string
{
    $path = lang_path('batch.json');
    file_put_contents($path, json_encode(['format' => SiteTextBatchFile::FORMAT, 'batch' => 1, 'made' => '2026-12-15', 'instructions' => [], 'changes' => $changes], JSON_UNESCAPED_UNICODE));

    return $path;
}

function batchChange(string $locale, string $key, string $was, string $new, string $kind = 'translation'): array
{
    [$catalog, $line] = explode('.', $key, 2);

    return ['file' => "lang/{$locale}/{$catalog}.php", 'line' => $line, 'key' => $key, 'locale' => $locale, 'kind' => $kind, 'was' => $was, 'new' => $new, 'why' => null];
}

/** What a scratch catalog says for a line now, read from the file afresh. */
function scratchLine(string $locale, string $key): mixed
{
    [$catalog, $line] = explode('.', $key, 2);

    return data_get(require lang_path("{$locale}/{$catalog}.php"), $line);
}

it('applies a batch downloaded from Suggestions to lang/', function () {
    $admin = User::factory()->admin()->create();
    SiteTextSuggestion::factory()->create(['status' => SiteTextSuggestionStatus::Accepted, 'current' => scratchLine('bg', 'ui.nav.hot'), 'accepted' => 'Актуални']);
    SiteTextSuggestion::factory()->create(['status' => SiteTextSuggestionStatus::Accepted, 'locale' => 'uk', 'key' => 'ui.voting.votes_count', 'current' => scratchLine('uk', 'ui.voting.votes_count'), 'accepted' => ':count голос|:count голоси|:count голосів!']);
    $batch = app(BatchSiteTextSuggestionsAction::class)->create($admin);
    $path = lang_path('batch.json');
    file_put_contents($path, app(SiteTextBatchFile::class)->json($batch));
    $before = file_get_contents(lang_path('bg/ui.php'));

    $this->artisan('rateguru:translations:apply-reviews', ['file' => $path])
        ->expectsOutputToContain('changed  lang/bg/ui.php  nav.hot')
        ->expectsOutputToContain('2 changed, 0 already so, 0 changed since and left as they are.')
        ->assertSuccessful();

    expect(scratchLine('bg', 'ui.nav.hot'))->toBe('Актуални')
        ->and(scratchLine('uk', 'ui.voting.votes_count'))->toBe(':count голос|:count голоси|:count голосів!')
        // The one string, nothing else: the "hot" of nav, not the other groups' "hot".
        ->and(file_get_contents(lang_path('bg/ui.php')))->toBe(preg_replace("/('nav' => \\[.*?'hot' => )'Популярни'/su", "$1'Актуални'", $before, 1));
});

it('leaves a line that reads the new text already, and reports one changed since without touching it', function () {
    $path = batchFileOf([
        batchChange('bg', 'ui.nav.hot', 'Горещи', scratchLine('bg', 'ui.nav.hot')),
        batchChange('bg', 'ui.nav.top', 'Something else', 'Върхът'),
        batchChange('uk', 'ui.nav.hot', scratchLine('uk', 'ui.nav.hot'), 'Гарячі'),
    ]);
    $top = scratchLine('bg', 'ui.nav.top');

    $this->artisan('rateguru:translations:apply-reviews', ['file' => $path])
        ->expectsOutputToContain('already  lang/bg/ui.php  nav.hot')
        ->expectsOutputToContain('changed  lang/bg/ui.php  nav.top: it reads "'.$top.'", not "Something else". Left as it is.')
        ->expectsOutputToContain('1 changed, 1 already so, 1 changed since and left as they are.')
        ->assertFailed();

    // The rest is applied all the same.
    expect(scratchLine('bg', 'ui.nav.top'))->toBe($top)
        ->and(scratchLine('uk', 'ui.nav.hot'))->toBe('Гарячі');
});

it('says what it would do with --check, and changes nothing', function () {
    $path = batchFileOf([batchChange('bg', 'ui.nav.hot', scratchLine('bg', 'ui.nav.hot'), 'Актуални')]);
    $before = file_get_contents(lang_path('bg/ui.php'));

    $this->artisan('rateguru:translations:apply-reviews', ['file' => $path, '--check' => true])
        ->expectsOutputToContain('would change  lang/bg/ui.php  nav.hot')
        ->expectsOutputToContain('1 to change')
        ->assertSuccessful();

    expect(file_get_contents(lang_path('bg/ui.php')))->toBe($before);
});

it('adds a line the language lacks, and --undo takes it out again and puts back what it changed', function () {
    $hot = scratchLine('bg', 'ui.nav.hot');
    $before = file_get_contents(lang_path('bg/ui.php'));
    $path = batchFileOf([
        batchChange('bg', 'ui.nav.hot', $hot, 'Актуални'),
        batchChange('bg', 'ui.nav.brand_new_line', '', 'Съвсем нов'),
    ]);

    $this->artisan('rateguru:translations:apply-reviews', ['file' => $path])->assertSuccessful();

    expect(scratchLine('bg', 'ui.nav.brand_new_line'))->toBe('Съвсем нов');

    $this->artisan('rateguru:translations:apply-reviews', ['file' => $path, '--undo' => true])
        ->expectsOutputToContain('2 put back')
        ->assertSuccessful();

    expect(file_get_contents(lang_path('bg/ui.php')))->toBe($before);
});

it('reminds that an English change is translated again and confirmed', function () {
    $path = batchFileOf([batchChange('en', 'ui.nav.hot', scratchLine('en', 'ui.nav.hot'), 'Trending', 'english')]);

    $this->artisan('rateguru:translations:apply-reviews', ['file' => $path])
        ->expectsOutputToContain('php artisan rateguru:translations:confirm-english')
        ->assertSuccessful();

    expect(scratchLine('en', 'ui.nav.hot'))->toBe('Trending');
});

it('refuses a file that is not a batch, or a change that is not a line of an installed language\'s catalog', function (array $change) {
    $path = batchFileOf([$change]);
    $before = file_get_contents(lang_path('bg/ui.php'));

    $this->artisan('rateguru:translations:apply-reviews', ['file' => $path])
        ->expectsOutputToContain('is not a line of a catalog of an installed language')
        ->assertFailed();

    expect(file_get_contents(lang_path('bg/ui.php')))->toBe($before);
})->with([
    'a path outside lang/' => [['file' => 'lang/bg/../../.env', 'line' => 'nav.hot', 'key' => 'ui.nav.hot', 'locale' => 'bg', 'kind' => 'translation', 'was' => 'a', 'new' => 'b']],
    'a file that is not the key\'s' => [['file' => 'lang/bg/auth.php', 'line' => 'nav.hot', 'key' => 'ui.nav.hot', 'locale' => 'bg', 'kind' => 'translation', 'was' => 'a', 'new' => 'b']],
    'a language not installed' => [['file' => 'lang/xx/ui.php', 'line' => 'nav.hot', 'key' => 'ui.nav.hot', 'locale' => 'xx', 'kind' => 'translation', 'was' => 'a', 'new' => 'b']],
    'English as a translation' => [['file' => 'lang/en/ui.php', 'line' => 'nav.hot', 'key' => 'ui.nav.hot', 'locale' => 'en', 'kind' => 'translation', 'was' => 'a', 'new' => 'b']],
    'nothing to make it read' => [['file' => 'lang/bg/ui.php', 'line' => 'nav.hot', 'key' => 'ui.nav.hot', 'locale' => 'bg', 'kind' => 'translation', 'was' => 'a', 'new' => '']],
]);

it('refuses a file in another format', function () {
    $path = lang_path('batch.json');
    file_put_contents($path, json_encode(['format' => 'something/2', 'changes' => []]));

    $this->artisan('rateguru:translations:apply-reviews', ['file' => $path])
        ->expectsOutputToContain('is not a batch file in the rateguru-translation-review/1 format')
        ->assertFailed();
});
