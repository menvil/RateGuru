<?php

use App\Actions\Translations\BatchSiteTextSuggestionsAction;
use App\Enums\SiteTextSuggestionStatus;
use App\Models\SiteTextSuggestion;
use App\Models\User;
use App\Support\Translations\LangFileEditor;
use App\Support\Translations\SiteTextBatchFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;

/**
 * rateguru:translations:apply-reviews: a batch file applied to lang/, each
 * line changed only while it reads what it read when the change was accepted,
 * and put back with --undo the same way. Run here against a scratch copy of
 * the catalogs it changes.
 */
beforeEach(function () {
    $root = catalogScratchDirectory();

    // Every installed language's catalogs, as the release has them.
    File::copyDirectory(lang_path(), $root);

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

function batchChange(string $locale, string $key, string $was, string $new, string $kind = 'translation', ?string $english = null): array
{
    [$catalog, $line] = explode('.', $key, 2);

    return ['file' => "lang/{$locale}/{$catalog}.php", 'line' => $line, 'key' => $key, 'locale' => $locale, 'kind' => $kind, 'was' => $was, 'new' => $new, 'english' => $english, 'why' => null];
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
    $hot = preg_quote(scratchLine('bg', 'ui.nav.hot'), '/');
    $before = file_get_contents(lang_path('bg/ui.php'));

    $this->artisan('rateguru:translations:apply-reviews', ['file' => $path])
        ->expectsOutputToContain('changed  lang/bg/ui.php  nav.hot')
        ->expectsOutputToContain('2 changed, 0 already so, 0 changed since and left as they are.')
        ->assertSuccessful();

    expect(scratchLine('bg', 'ui.nav.hot'))->toBe('Актуални')
        ->and(scratchLine('uk', 'ui.voting.votes_count'))->toBe(':count голос|:count голоси|:count голосів!')
        // The one string, nothing else: the "hot" of nav, not the other groups' "hot".
        ->and(file_get_contents(lang_path('bg/ui.php')))->toBe(preg_replace("/('nav' => \\[.*?'hot' => )'{$hot}'/su", "$1'Актуални'", $before, 1));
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
    // Bulgarian made to lack a line its English has.
    (new LangFileEditor)->remove(lang_path('bg/ui.php'), 'nav.top');
    $hot = scratchLine('bg', 'ui.nav.hot');
    $before = file_get_contents(lang_path('bg/ui.php'));
    $path = batchFileOf([
        batchChange('bg', 'ui.nav.hot', $hot, 'Актуални'),
        batchChange('bg', 'ui.nav.top', '', 'Върхът'),
    ]);

    $this->artisan('rateguru:translations:apply-reviews', ['file' => $path])->assertSuccessful();

    expect(scratchLine('bg', 'ui.nav.top'))->toBe('Върхът');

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

it('applies a line whose key is a number', function () {
    $path = batchFileOf([batchChange('bg', 'engagement.medals.tier.1', scratchLine('bg', 'engagement.medals.tier.1'), 'Мед')]);

    $this->artisan('rateguru:translations:apply-reviews', ['file' => $path])->assertSuccessful();

    expect(scratchLine('bg', 'engagement.medals.tier.1'))->toBe('Мед')
        ->and(scratchLine('bg', 'engagement.medals.tier.2'))->toBe('Сребро');
});

it('reports a line it could not change and goes on with the rest', function () {
    $path = batchFileOf([
        batchChange('bg', 'ui.nav.hot', scratchLine('bg', 'ui.nav.hot'), 'Актуални'),
        batchChange('uk', 'ui.nav.hot', scratchLine('uk', 'ui.nav.hot'), 'Гарячі'),
    ]);
    // Its folder closed to writing: the new file cannot be put beside it, so the line cannot be changed.
    chmod(lang_path('uk'), 0555);

    try {
        $this->artisan('rateguru:translations:apply-reviews', ['file' => $path])
            ->expectsOutputToContain('failed   lang/uk/ui.php  nav.hot')
            ->expectsOutputToContain('1 could not be changed.')
            ->assertFailed();
    } finally {
        chmod(lang_path('uk'), 0755);
    }

    expect(scratchLine('bg', 'ui.nav.hot'))->toBe('Актуални')
        ->and(scratchLine('uk', 'ui.nav.hot'))->not->toBe('Гарячі');
});

it('says a translation whose English changed since it was accepted is to be read again', function () {
    $path = batchFileOf([batchChange('bg', 'ui.nav.hot', scratchLine('bg', 'ui.nav.hot'), 'Актуални', 'translation', 'Hottest')]);

    $this->artisan('rateguru:translations:apply-reviews', ['file' => $path])
        ->expectsOutputToContain('the English of ui.nav.hot changed since its translation was accepted')
        ->assertSuccessful();
});

it('says so of a translation applied before, and of one whose English the same batch changes after it', function () {
    $english = scratchLine('en', 'ui.nav.hot');
    // Applied by an earlier run: the line reads the new text already.
    (new LangFileEditor)->write(lang_path('bg/ui.php'), 'nav.hot', 'Актуални');
    $path = batchFileOf([
        batchChange('bg', 'ui.nav.hot', 'Популярни', 'Актуални', 'translation', 'Hot, as it read then'),
        batchChange('uk', 'ui.nav.hot', scratchLine('uk', 'ui.nav.hot'), 'Гарячі!', 'translation', $english),
        batchChange('en', 'ui.nav.hot', $english, 'Hottest', 'english'),
    ]);

    $exit = Artisan::call('rateguru:translations:apply-reviews', ['file' => $path]);
    $output = Artisan::output();

    // Once for the translation applied before, once for the one made from the English the batch then changed.
    expect($exit)->toBe(0)
        ->and($output)->toContain('already  lang/bg/ui.php  nav.hot')
        ->and(substr_count($output, 'the English of ui.nav.hot changed since its translation was accepted'))->toBe(2);
});

it('refuses a change to a line the site\'s own texts do not have, an English-only catalog included', function (array $change) {
    $path = batchFileOf([$change]);

    $this->artisan('rateguru:translations:apply-reviews', ['file' => $path])
        ->expectsOutputToContain("is not a line of the site's own texts")
        ->assertFailed();

    expect(is_file(lang_path('bg/zzz.php')))->toBeFalse();
})->with([
    'a catalog there is not' => [batchChange('bg', 'zzz.made_up', '', 'Нещо')],
    'a line English lacks' => [batchChange('bg', 'ui.nav.made_up', '', 'Нещо')],
    'the admin panel\'s English' => [batchChange('en', 'admin.nav.dashboard', 'Dashboard', 'Home', 'english')],
]);

it('never applies again a change on the site already, so one reverted since stays reverted', function () {
    $hot = scratchLine('bg', 'ui.nav.hot');
    $path = batchFileOf([[...batchChange('bg', 'ui.nav.hot', $hot, 'Актуални'), 'on_site' => true]]);

    $this->artisan('rateguru:translations:apply-reviews', ['file' => $path])
        ->expectsOutputToContain('on site  lang/bg/ui.php  nav.hot: left as it is.')
        ->assertSuccessful();

    expect(scratchLine('bg', 'ui.nav.hot'))->toBe($hot);
});

it('reports a language\'s catalog that would not load and applies the rest of the batch', function () {
    file_put_contents(lang_path('bg/ui.php'), "<?php\n\nreturn [\n    'nav' => [\n");
    $path = batchFileOf([
        batchChange('bg', 'ui.nav.hot', 'Популярни', 'Актуални'),
        batchChange('uk', 'ui.nav.hot', scratchLine('uk', 'ui.nav.hot'), 'Гарячі!'),
    ]);

    $this->artisan('rateguru:translations:apply-reviews', ['file' => $path])
        ->expectsOutputToContain('changed  lang/uk/ui.php  nav.hot')
        ->assertFailed();

    expect(scratchLine('uk', 'ui.nav.hot'))->toBe('Гарячі!');
});
