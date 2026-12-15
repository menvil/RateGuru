<?php

use App\Http\Controllers\Seo\RobotsTxtController;

/*
 * robots.txt follows the environment (docs/architecture/seo.md, "robots.txt"):
 * production keeps crawlers only off addresses that are never pages, so a
 * page left out of the index can still be fetched and its noindex seen;
 * anywhere else, nothing is fetched.
 */

it('keeps crawlers off only what is never a page in production', function () {
    app()['env'] = 'production';

    $text = $this->get('/robots.txt')->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8')->getContent();

    expect(explode("\n", trim((string) $text)))->toBe(['User-agent: *', ...array_map(fn (string $path): string => 'Disallow: '.$path, RobotsTxtController::NEVER_FETCHED)])
        ->and($text)->not->toContain('Disallow: /u/')->not->toContain('Disallow: /login');
});

it('keeps crawlers off everything anywhere else', function () {
    app()['env'] = 'staging';

    expect(trim((string) $this->get('/robots.txt')->assertOk()->getContent()))->toBe("User-agent: *\nDisallow: /");
});

it('is served by the application, not a file that would answer the same everywhere', function () {
    expect(file_exists(public_path('robots.txt')))->toBeFalse();
});
