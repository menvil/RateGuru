<?php

use App\Http\Middleware\SendServerTiming;
use App\Models\Post;
use Illuminate\Contracts\Http\Kernel;

/*
 * Every response says how long the server and its database took
 * (docs/architecture/performance.md, "Server timing"), the site's pages, the
 * files it serves outside the web middleware and the admin alike.
 */

it('tells how long the server and its database took', function (string $path) {
    Post::factory()->published()->create();

    $timing = (string) $this->get($path)->headers->get(SendServerTiming::HEADER);

    expect($timing)->toMatch('/^app;dur=\d+\.\d, db;dur=\d+\.\d$/');

    preg_match('/app;dur=([\d.]+), db;dur=([\d.]+)/', $timing, $durations);

    expect((float) $durations[1])->toBeGreaterThanOrEqual((float) $durations[2]);
})->with(['the feed' => '/', 'the web manifest' => '/site.webmanifest', 'a missing page' => '/no-such-page']);

it('counts the database\'s part of a page that reads it', function () {
    Post::factory()->published()->create();

    preg_match('/db;dur=([\d.]+)/', (string) $this->get('/')->headers->get(SendServerTiming::HEADER), $database);

    expect((float) $database[1])->toBeGreaterThan(0.0);
});

it('runs ahead of the framework\'s and the site\'s own middleware, so it counts them too', function () {
    $global = app(Kernel::class)->getGlobalMiddleware();
    $ours = array_search(SendServerTiming::class, $global, true);
    $others = array_keys(array_filter($global, fn (string $middleware): bool => $middleware !== SendServerTiming::class
        && (str_starts_with($middleware, 'Illuminate\\') || str_starts_with($middleware, 'App\\'))));

    expect($ours)->toBeInt()
        ->and($others)->not->toBeEmpty()
        ->and(min($others))->toBeGreaterThan($ours);
});
