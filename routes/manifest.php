<?php

use App\Http\Controllers\Seo\RobotsTxtController;
use App\Http\Controllers\Seo\SitemapController;
use App\Http\Controllers\SiteManifestController;
use Illuminate\Support\Facades\Route;

/*
 * The web manifest, named from the project's settings, so not a static file in
 * public/. Outside the web middleware on purpose: the page asks for it with
 * its cookies (`crossorigin="use-credentials"`, for a staging host behind
 * Basic Auth), after every page a browser draws, and a session there would
 * take it for the page the person was last on.
 */

Route::get('/site.webmanifest', SiteManifestController::class)->name('site-manifest');

// What crawlers are kept off, by the environment the site runs in (RobotsTxtController): asked for by every
// crawler, which gets no session, no cookie and no visit for it either.
Route::get('/robots.txt', RobotsTxtController::class)->name('robots');

// The sitemap and its files (SitemapController): asked for by crawlers too, so outside the web middleware like robots.txt.
// A language edition offered to search has files of its own: `pages-de`, `profiles-de-1`.
Route::get('/sitemap.xml', [SitemapController::class, 'index'])->name('sitemap');
Route::get('/sitemaps/{file}.xml', [SitemapController::class, 'file'])
    ->where('file', 'pages(-[a-z]{2,3})?|games|posts-[1-9][0-9]{0,4}|profiles(-[a-z]{2,3})?-[1-9][0-9]{0,4}')
    ->name('sitemaps.file');
