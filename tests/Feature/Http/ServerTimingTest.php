<?php

use App\Http\Middleware\SendServerTiming;
use App\Models\Post;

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
