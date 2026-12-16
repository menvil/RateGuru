# Performance

How the site keeps its server time down, and how that time is measured.

## Caches at deploy

A release compiles what never changes between requests once, in its own
directory, before `current` switches to it (`infrastructure/scripts/deploy`):

- the configuration (`config:cache`);
- the routes (`route:cache`): no route depends on the environment or the
  settings, so the compiled list is the one every request would build;
- the event listeners (`event:cache`);
- the Blade views (`view:cache`);
- the admin panel's components and the Blade icon sets (`filament:optimize`).

The previous files are removed first, so a release never reads another
release's list.

## Server timing

Every response carries a `Server-Timing` header with two durations, in
milliseconds (`SendServerTiming`, the outermost global middleware):

- `app`: from the moment PHP started the request to the response;
- `db`: the part spent in database queries during it.

The browser's developer tools show the header under Timing, and a page's
script can read it from `performance.getEntriesByType('navigation')`.

The time a visitor waits for the first byte, minus `app`, is everything
outside PHP:
- the network: the distance to the server, TLS and any proxy;
- nginx's own time;
- the wait for a free PHP-FPM worker when every one is busy.

A large difference on a busy server can therefore be the worker pool, not
the distance. Comparing quiet hours with busy ones tells them apart, before
deciding between a faster server and one closer to people (a CDN).
