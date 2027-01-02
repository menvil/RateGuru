<?php

use App\Models\ProjectSettings;
use Illuminate\Support\Facades\Log;

/*
 * The site's styles are written into every page rather than linked, and a
 * game's after them where a game is drawn (App\Support\Assets\InlineStyles):
 * a phone draws the page without first waiting for a file from the static
 * address. What they name from the root of the build is named at the host the
 * built files come from, where the stylesheet itself used to be. Through Vite's
 * dev server they stay links.
 */
beforeEach(function () {
    ProjectSettings::factory()->create();
    $this->site = '.site{color:red}';
    $this->game = '.game{color:blue}';
    $this->build = useBuiltFiles([
        'resources/css/app.css' => 'assets/app-1.css',
        'resources/css/game.css' => 'assets/game-1.css',
        'resources/js/app.js' => 'assets/app-1.js',
        'resources/js/games.js' => 'assets/games-1.js',
        'resources/js/push.js' => 'assets/push-1.js',
    ], ['build/assets/app-1.css' => $this->site, 'build/assets/game-1.css' => $this->game]);
});

it('writes the site’s styles into the head of every page, and links no stylesheet', function (string $address) {
    expect(pageStylesIn($this->get($address)->assertOk()->getContent()))->toBe(['styles' => [$this->site], 'sheets' => []]);
})->with([
    'the feed' => '/',
    'the about page' => '/about',
    'the sign-in page' => '/login',
]);

it('writes a game’s styles after the site’s where a game is drawn, and nowhere else', function () {
    $slug = liveGame(publishableGameDraft(1))->game->slug;

    expect(pageStylesIn($this->get('/games/'.$slug)->assertOk()->getContent()))->toBe(['styles' => [$this->site, $this->game], 'sheets' => []])
        ->and(pageStylesIn($this->get("/games/{$slug}/v1/oracle")->assertOk()->getContent()))->toBe(['styles' => [$this->site, $this->game], 'sheets' => []])
        ->and(pageStylesIn($this->get('/')->assertOk()->getContent())['styles'])->toBe([$this->site]);
});

it('names what the styles name from the root of the build at the host built files come from', function (?string $static, string $host) {
    ProjectSettings::query()->sole()->update(['static_url' => $static]);
    // Not of the build: a picture's own data, another host's file, a file of the site's, another host's from its
    // root, and words that only mention one.
    $untouched = '.a{background:url(data:image/svg+xml,%3csvg%3e)}.b{background:url(https://elsewhere.test/build/b.png)}'
        .'.c{background:url(/images/c.png)}.d{background:url(//cdn.test/build/d.png)}.f::after{content:"see /build/f"}.g::after{content:"build/g"}';
    file_put_contents($this->build['public'].'/build/assets/app-1.css', implode('', [
        '@import "/build/assets/more.css";',
        '@font-face{src:url(/build/assets/inter-1.woff2) format("woff2"),url("/build/assets/inter-2.woff2"),url( \'/build/assets/inter-3.woff2\')}',
        '.e{background:image-set("/build/assets/e.avif" type("image/avif") 1x,\'/build/assets/e.png\' 2x)}',
        $untouched,
    ]));
    $host = $host === 'the site' ? asset('') : $host;

    expect(pageStylesIn($this->get('/')->assertOk()->getContent())['styles'])->toBe([implode('', [
        "@import \"{$host}build/assets/more.css\";",
        "@font-face{src:url({$host}build/assets/inter-1.woff2) format(\"woff2\"),url(\"{$host}build/assets/inter-2.woff2\"),url( '{$host}build/assets/inter-3.woff2')}",
        ".e{background:image-set(\"{$host}build/assets/e.avif\" type(\"image/avif\") 1x,'{$host}build/assets/e.png' 2x)}",
        $untouched,
    ])]);
})->with([
    'the site' => [null, 'the site'],
    'the static address' => ['https://static.example.test', 'https://static.example.test/'],
]);

it('keeps a stylesheet from ending the element it is written in', function () {
    file_put_contents($this->build['public'].'/build/assets/app-1.css', '.a::after{content:"</style><b>"}.b::after{content:"</STYLE>"}');

    expect(pageStylesIn($this->get('/')->assertOk()->getContent())['styles'])->toBe(['.a::after{content:"<\/style><b>"}.b::after{content:"<\/STYLE>"}']);
});

it('reads a built stylesheet once, whichever worker draws the page', function () {
    $this->get('/')->assertOk();

    expect(glob($this->build['compiled'].'/styles-app-1.css-*.php'))->toHaveCount(1);

    // Another worker, after the built file has gone: it has the stylesheet from the first.
    unlink($this->build['public'].'/build/assets/app-1.css');
    inlineStylesCompiledIn($this->build['compiled']);

    expect(pageStylesIn($this->get('/')->assertOk()->getContent())['styles'])->toBe([$this->site]);

    // A build whose stylesheet has changed names it otherwise, and that one is read afresh.
    useBuiltFiles(['resources/css/app.css' => 'assets/app-2.css', 'resources/js/app.js' => 'assets/app-1.js'], ['build/assets/app-2.css' => '.next{color:green}'], $this->build['compiled']);

    expect(pageStylesIn($this->get('/')->assertOk()->getContent())['styles'])->toBe(['.next{color:green}'])
        ->and(glob($this->build['compiled'].'/styles-app-*.php'))->toHaveCount(2);
});

it('reads the built file on every page where it cannot be compiled, and says so once', function () {
    inlineStylesCompiledIn($this->build['compiled'].'/missing');
    Log::spy();

    expect(pageStylesIn($this->get('/')->assertOk()->getContent())['styles'])->toBe([$this->site]);

    file_put_contents($this->build['public'].'/build/assets/app-1.css', '.again{color:green}');

    expect(pageStylesIn($this->get('/')->assertOk()->getContent())['styles'])->toBe(['.again{color:green}']);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $event): bool => $event === 'assets.inline_styles.compile_failed')->once();
});

it('leaves no half-written file behind where the compiled one cannot be put in place', function () {
    $this->get('/')->assertOk();
    $compiled = glob($this->build['compiled'].'/styles-app-1.css-*.php')[0];
    unlink($compiled);
    // A directory where the file goes: written beside it, the stylesheet cannot be moved there.
    mkdir($compiled);
    Log::spy();

    expect(pageStylesIn($this->get('/')->assertOk()->getContent())['styles'])->toBe([$this->site])
        ->and(array_values(array_diff(scandir($this->build['compiled']), ['.', '..'])))->toBe([basename($compiled)]);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $event): bool => $event === 'assets.inline_styles.compile_failed')->once();
});

it('draws the page though the log it would write fails as well', function () {
    inlineStylesCompiledIn($this->build['compiled'].'/missing');
    Log::spy();
    Log::shouldReceive('warning')->andThrow(new RuntimeException('the log is down'));

    expect(pageStylesIn($this->get('/')->assertOk()->getContent())['styles'])->toBe([$this->site]);
});

it('keeps linking the styles while Vite’s dev server runs, though a build is there', function () {
    $slug = liveGame(publishableGameDraft(1))->game->slug;

    expect(throughViteDevServer(fn (): array => pageStylesIn($this->get('/')->assertOk()->getContent())))
        ->toBe(['styles' => [], 'sheets' => ['http://vite.test/resources/css/app.css']])
        ->and(throughViteDevServer(fn (): array => pageStylesIn($this->get('/games/'.$slug)->assertOk()->getContent())))
        ->toBe(['styles' => [], 'sheets' => ['http://vite.test/resources/css/app.css', 'http://vite.test/resources/css/game.css']]);
});

it('builds the classes named in the site\'s own files, wherever one is chosen, and in no others', function () {
    $css = (string) file_get_contents(resource_path('css/app.css'));
    preg_match_all("/^@source '([^']+)';$/m", $css, $sources);

    expect($css)->toContain("@import 'tailwindcss' source(none);")
        ->and($sources[1])->toBe(['../views/**/*.blade.php', '../js/**/*.js', '../../app/**/*.php']);
});
