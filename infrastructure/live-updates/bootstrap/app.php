<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

/*
 * The live-updates service: Laravel Reverb and nothing else, one process for
 * the whole host. It is not the site, and lives outside the site's releases,
 * so a deployment of the site neither replaces nor restarts it.
 *
 * It writes only to its state directory, never to its own code: the caches
 * Laravel would write beside the code go there too.
 */

$state = $_SERVER['LIVE_UPDATES_STATE'] ?? '/var/lib/rateguru-live-updates';

foreach (['SERVICES', 'PACKAGES', 'CONFIG', 'ROUTES', 'EVENTS'] as $cache) {
    $_ENV['APP_'.$cache.'_CACHE'] = $_SERVER['APP_'.$cache.'_CACHE'] = $state.'/cache/'.strtolower($cache).'.php';
}

return Application::configure(basePath: dirname(__DIR__))
    ->withMiddleware(fn (Middleware $middleware) => null)
    ->withExceptions(fn (Exceptions $exceptions) => null)
    ->create()
    ->useStoragePath($state);
