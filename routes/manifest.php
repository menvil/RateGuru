<?php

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
