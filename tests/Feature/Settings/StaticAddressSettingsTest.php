<?php

use App\Filament\Pages\ProjectSettingsPage;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Support\Assets\StaticAddressProbe;
use App\Support\Settings\ProjectSettingsManager;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

/*
 * Settings → Media: the address the pages' scripts, styles and fonts are served from (docs/architecture/static-files.md),
 * asked for one of each before it is saved, since every page moves to it at once.
 */

/** public/ with one built file of each kind, and the manifest that names them. */
beforeEach(function () {
    $this->files = ['build/assets/app-1.js' => 'run()', 'build/assets/app-1.css' => '@font-face{src:url(/build/assets/inter-1.woff2)}body{}', 'build/assets/inter-1.woff2' => 'a font'];
    $this->public = useBuiltFiles([
        'resources/js/app.js' => 'assets/app-1.js',
        'resources/css/app.css' => 'assets/app-1.css',
        'resources/css/filament/admin/theme.css' => 'assets/theme-1.css',
        'resources/js/admin/admin.js' => 'assets/admin-1.js',
        'resources/js/admin/pages/project-settings.js' => 'assets/project-settings-1.js',
        'resources/js/push.js' => 'assets/push-1.js',
        'resources/js/games.js' => 'assets/games-1.js',
    ], $this->files)['public'];
    // An older chunk the release before had as well: it would tell nothing.
    file_put_contents($this->public.'/build/assets/a-chunk-0.js', 'unchanged()');
    Http::preventStrayRequests();
});

/**
 * The static address answering with the files of public/, each as what it is, but for what is changed of a kind.
 *
 * @param  array<string, array{status?: int, body?: string, headers?: array<string, string|null>}>  $changes
 */
function staticHostAnswers(string $public, array $changes = []): void
{
    $types = ['js' => 'application/javascript', 'css' => 'text/css; charset=utf-8', 'woff2' => 'font/woff2'];

    Http::fake(['static.example.test/*' => function (Request $request) use ($public, $changes, $types) {
        $path = ltrim((string) parse_url($request->url(), PHP_URL_PATH), '/');
        $changes = $changes[pathinfo($path, PATHINFO_EXTENSION)] ?? [];

        return Http::response(
            $changes['body'] ?? (string) file_get_contents("{$public}/{$path}"),
            $changes['status'] ?? 200,
            array_filter(['Content-Type' => $types[pathinfo($path, PATHINFO_EXTENSION)], 'Access-Control-Allow-Origin' => '*', ...($changes['headers'] ?? [])], fn (?string $value): bool => $value !== null),
        );
    }]);
}

it('loads scripts and styles from the site itself until an administrator names another address', function () {
    ProjectSettings::factory()->create();

    $this->get(route('feed'))->assertOk()
        ->assertSee('src="'.asset('build/assets/app-1.js').'"', escape: false)
        // The styles are in the page, and name their fonts on the site.
        ->assertSee('<style data-site-styles>@font-face{src:url('.asset('build/assets/inter-1.woff2').')}body{}</style>', escape: false)
        ->assertDontSee('crossorigin="anonymous"', escape: false);
});

it('loads them from the static address, over one connection, and the administration’s from the site', function () {
    ProjectSettings::factory()->create(['static_url' => 'https://static.example.test']);

    $this->get(route('feed'))->assertOk()
        ->assertSee('<link rel="preconnect" href="https://static.example.test" crossorigin>', escape: false)
        ->assertSee('src="https://static.example.test/build/assets/app-1.js"', escape: false)
        // The styles are in the page, and name their fonts at the static address, as they did while linked from there.
        ->assertSee('<style data-site-styles>@font-face{src:url(https://static.example.test/build/assets/inter-1.woff2)}body{}</style>', escape: false)
        ->assertDontSee(asset('build/assets'), escape: false)
        // Only what Vite built is there.
        ->assertSee(asset('favicon.svg'), escape: false);

    $this->get(route('login'))->assertOk()->assertSee('src="https://static.example.test/build/assets/app-1.js"', escape: false);

    $this->actingAs(User::factory()->admin()->create())->get(ProjectSettingsPage::getUrl())->assertOk()
        ->assertSee(asset('build/assets/theme-1.css'), escape: false)
        ->assertSee(asset('build/assets/admin-1.js'), escape: false)
        ->assertSee(asset('build/assets/project-settings-1.js'), escape: false)
        ->assertDontSee('static.example.test/build', escape: false);
});

it('saves an address that gives this site’s own files, and empties it again', function () {
    ProjectSettings::factory()->create();
    $this->actingAs(User::factory()->admin()->create());
    staticHostAnswers($this->public);

    $page = Livewire::test(ProjectSettingsPage::class, ['tab' => 'media'])
        ->set('data.static_url', ' HTTPS://Static.example.test/ ')
        ->dispatch('save-project-settings')
        ->assertHasNoErrors()
        ->assertSet('data.static_url', 'https://static.example.test');
    expect(ProjectSettings::query()->sole()->static_url)->toBe('https://static.example.test')
        ->and(Http::recorded()->map(fn (array $asked): string => $asked[0]->url())->all())->toEqualCanonicalizing(array_map(fn (string $path): string => "https://static.example.test/{$path}", array_keys($this->files)));

    // One saved already is not asked again, and an empty one is the site's own.
    $page->set('data.site_name', 'Another name')->dispatch('save-project-settings')->assertHasNoErrors();
    Http::assertSentCount(3);
    $page->set('data.static_url', '')->dispatch('save-project-settings')->assertHasNoErrors();
    expect(ProjectSettings::query()->sole()->static_url)->toBeNull()
        ->and(app(ProjectSettingsManager::class)->current()->staticUrl())->toBeNull();
});

it('refuses an address that does not give them as a browser would use them', function (array $changes, string $problem) {
    ProjectSettings::factory()->create();
    $this->actingAs(User::factory()->admin()->create());
    staticHostAnswers($this->public, $changes);

    Livewire::test(ProjectSettingsPage::class, ['tab' => 'media'])
        ->set('data.static_url', 'https://static.example.test')
        ->dispatch('save-project-settings')
        ->assertHasErrors(['data.static_url'])
        ->assertSee($problem);

    expect(ProjectSettings::query()->sole()->static_url)->toBeNull();
})->with([
    'no such file' => [['js' => ['status' => 404]], 'not with this site’s files: HTTP 404 for build/assets/app-1.js'],
    'another release’s' => [['js' => ['body' => 'another release']], 'gives another file for build/assets/app-1.js'],
    'a style that says it is text' => [['css' => ['headers' => ['Content-Type' => 'text/plain']]], 'gives build/assets/app-1.css as text/plain'],
    'fonts no page may use' => [['woff2' => ['headers' => ['Access-Control-Allow-Origin' => null]]], 'does not let the site’s pages use its files'],
]);

it('says when nothing answers, when what is typed is no host, and when this release has no built files', function () {
    ProjectSettings::factory()->create();
    $this->actingAs(User::factory()->admin()->create());
    Http::fake(fn () => throw new ConnectionException('cURL error 60: certificate'));

    Livewire::test(ProjectSettingsPage::class, ['tab' => 'media'])
        ->set('data.static_url', 'https://static.example.test')
        ->dispatch('save-project-settings')
        ->assertSee('Nothing answers at this address over HTTPS')
        ->set('data.static_url', 'https://static.example.test/build')
        ->dispatch('save-project-settings')
        ->assertSee('a host with nothing after it, as https://static.example.com');

    array_map(unlink(...), glob("{$this->public}/build/assets/*"));
    expect(app(StaticAddressProbe::class)->problem('https://static.example.test'))->toContain('this release has no built files');
});

it('has scripts name the ones they load later by where they came from themselves', function () {
    // Vite's own way of naming them is from the site's root, which would load each a second time, from the site.
    expect((string) file_get_contents(base_path('vite.config.js')))->toContain("hostType === 'js' ? { relative: true } : undefined");
});
