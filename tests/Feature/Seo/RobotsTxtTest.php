<?php

use App\Http\Controllers\Seo\RobotsTxtController;
use App\Support\Seo\Indexing;
use Filament\Facades\Filament;

/*
 * robots.txt follows the environment (docs/architecture/seo.md, "robots.txt"):
 * production keeps crawlers only off addresses that are never pages, so a
 * page left out of the index can still be fetched and its noindex seen;
 * anywhere else, nothing is fetched.
 */

it('keeps crawlers off only what is never a page in production', function () {
    app()['env'] = 'production';

    $text = $this->get('/robots.txt')->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8')->getContent();

    // And where the pages to index are listed.
    expect(explode("\n", trim((string) $text)))->toBe(['User-agent: *', ...array_map(fn (string $path): string => 'Disallow: '.$path, RobotsTxtController::NEVER_FETCHED), '', 'Sitemap: '.route('sitemap')])
        ->and($text)->not->toContain('Disallow: /u/')->not->toContain('Disallow: /login');
});

it('keeps crawlers off everything anywhere else', function () {
    app()['env'] = 'staging';

    expect(trim((string) $this->get('/robots.txt')->assertOk()->getContent()))->toBe("User-agent: *\nDisallow: /");
});

it('is served by the application, not a file that would answer the same everywhere', function () {
    expect(file_exists(public_path('robots.txt')))->toBeFalse();
});

it('keeps crawlers off the admin\'s root as well as its pages', function () {
    app()['env'] = 'production';
    $admin = '/'.Filament::getPanel('admin')->getPath();

    expect((string) $this->get('/robots.txt')->getContent())->toContain("Disallow: {$admin}\n")
        ->and(str_starts_with($admin.'/users', $admin))->toBeTrue();
});

it('leaves the files outside the web middleware out of the index anywhere but production, with no session', function (string $path) {
    app()['env'] = 'staging';

    $response = $this->get($path)->assertOk();

    expect($response->headers->get(Indexing::HEADER))->toBe('noindex, nofollow')
        ->and($response->headers->getCookies())->toBe([]);

    app()['env'] = 'production';

    expect($this->get($path)->headers->has(Indexing::HEADER))->toBeFalse();
})->with(['/robots.txt', '/site.webmanifest', '/sitemap.xml']);
