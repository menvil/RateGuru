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
release's list. The compiled Blade views are the exception to "its own
directory": they live in the shared `storage/framework/views`, and
`view:cache` empties that directory before it compiles. A compiled view is
named after its source's path, which differs per release, so no release reads
another's; the release still being served just compiles its views again on
their first use until `current` switches.

The deploy script that does this is the one Prepare Host installed on the
server, not the one in the release. A server not yet prepared from a version
with these steps still deploys that version, just without them: the caches
are a speed-up the release does not depend on, so the deployment protocol
(`infrastructure/runbooks/prepare-host.md`, "Deployment protocol
compatibility") is not raised for them. Preparing the host before the deploy,
as a release does, is what brings them.

## Server timing

Every response carries a `Server-Timing` header with two durations, in
milliseconds (`SendServerTiming`, the outermost global middleware):

- `app`: from the moment PHP started the request to the response;
- `db`: the part spent in database queries during it.

The browser's developer tools show the header under Timing, and a page's
script can read it from `performance.getEntriesByType('navigation')`.

The time a visitor waits for the first byte, minus `app`, is mostly what
happens outside PHP:
- the network: the distance to the server, TLS and any proxy;
- nginx's own time;
- the wait for a free PHP-FPM worker when every one is busy.

It also holds any PHP work after the response is made, while PHP sends it:
a streamed response, such as a withdrawn file read through
`WithdrawnMediaController`, is read only then, and its first byte waits for
it when output is buffered.

A large difference on a busy server can therefore be the worker pool, not
the distance. Comparing quiet hours with busy ones tells them apart, before
deciding between a faster server and one closer to people (a CDN).

## Compression

Every text response — pages, stylesheets, scripts, JSON, SVG — is
compressed by nginx. A browser that accepts brotli (`Accept-Encoding: br`,
which every current browser sends over HTTPS) gets brotli; every other one
gets gzip. Brotli at the same level makes text responses smaller than gzip,
so a page and its assets arrive sooner on a slow connection.

Both are switched on for the same types and from the same size (1 KB): gzip
in each site's own configuration, brotli once for every site on the host.
Pictures, video and fonts are compressed formats already and are left alone.
Nothing is pre-compressed at build time; nginx compresses each response as it
sends it.

**Where brotli is built.** Ubuntu 22.04, which the server runs, ships no
brotli module for its nginx, and the server has no compiler. The module is
built on GitHub, by the shared action every host preparation and recovery
uses (`.github/actions/prepare-rateguru-host`, step "Build the Nginx brotli
modules"): in an Ubuntu 22.04 container, from sources pinned in
`infrastructure/config/nginx-brotli.json`, for exactly the nginx version that
Ubuntu's package runs. The build proves the package's own nginx loads the
module and answers brotli before anything leaves the container. The same pins
always build the same bytes, and the build is stopped if it takes too long; a
failed or stopped build only means that preparation brings no new modules.

**How it is installed.** The modules travel with the rest of the
infrastructure bundle, and `infrastructure/scripts/install-nginx-brotli`
installs them during Prepare Host, right after the sites' nginx
configuration. Each build is installed under its own file names, so a reload
really switches nginx to it. It tests nginx with brotli in place and takes
brotli back out if nginx refuses it; it reloads nginx only for a change.

**When nginx changes.** A module only loads into the nginx version it was
built for, and brotli is only switched on while the two match. Ubuntu's
updates for 22.04 keep its nginx at one version, so they never undo it. A
brotli that does not fit the nginx on the server — a build for another
version, or a half-finished install — is taken out by Prepare Host before
anything tests nginx, and the site keeps serving gzip. An nginx from outside
Ubuntu's archive is refused by Prepare Host as a whole, brotli or not; the
operator puts Ubuntu's nginx back, and brotli fits again.

**How to see its state.** Verify staging/production infrastructure has an
"Nginx compression" group whose line reads `brotli enabled` or
`brotli disabled (reason)`. From any machine,
`curl -sI -H 'Accept-Encoding: br' https://<site>/` shows
`Content-Encoding: br` while it is enabled. The operator detail is in
`infrastructure/runbooks/bootstrap-host.md`, "Nginx brotli".

## The upload form and the bell on demand

Every member's header carries the upload form and the notification bell. The
header's copies start shut and are filled the first time they are opened:

- **The upload form** (`UploadPostForm`, `:opened="false"`) draws a placeholder
  and asks the database nothing — not its categories, not every tag with its
  count of posts — until the header's Upload opens it (`upload-modal-opened`).
- **The bell** (`NotificationBell`, `:list-shown="false"`) counts the unread
  for its badge, and asks for its list the first time it is opened
  (`showList`).

A form or bell drawn anywhere else is drawn whole, as before. On a member's
feed of 12 posts this took 4 queries — the all-tags count among them — and
22 KB of HTML off every page.
