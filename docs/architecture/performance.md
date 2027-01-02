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

The speed counter (`traffic.js`) keeps the parts of a landing page's first
byte on its visit's `presence`, so this is counted for real visitors by
country and device. They come whole from the visit's earliest report with a
first byte, and a page the browser loaded ahead of showing it, or took from
its own cache, sends none:

| Key | What it is |
| --- | --- |
| `ttfb_ms` | the first byte, from the page's start |
| `nav_dns_ms` | finding the address (0 when the browser knew it) |
| `nav_connect_ms` | the connection, its encryption included (0 when the browser kept one) |
| `nav_tls_ms` | the encryption, part of the connection; 0 on a kept connection, absent over plain HTTP |
| `nav_wait_ms` | from the request to the first byte: the road there and back, and the server |
| `server_ms` | `app` of `Server-Timing`: the server's own part of that wait |
| `nav_protocol` | `h1`, `h2` or `h3` |

`nav_wait_ms − server_ms` is the road there and back plus what the
server did outside `app`, as the paragraphs above say: Nginx, the wait for a
free PHP-FPM worker, and PHP work after the response was made. A proxy near the visitor, such as Cloudflare's, shortens
`nav_connect_ms` most, since the connection and its encryption are then made
with it; the same keys after the change show what it gave.

## Warm web workers

A page's time goes first on reaching the database: a new connection to
PostgreSQL costs its handshake (30-40 ms on the production server), and then
reads the description of every table its queries touch, so the page's first
queries are slow too. Two things together spare a page both; either alone
spares nothing:

- **A web worker keeps its connection** from one page to the next
  (`App\Support\Database\WebWorkerConnection`, PDO's persistent connection).
  Only PHP-FPM does: a command or a queue worker holds its own for as long as
  it runs as it is.
- **Workers wait for visitors.** A production target's pool keeps two or three
  running all the time (`pm = dynamic`, rendered by
  `install-bootstrap-services`, so Prepare Host brings a change of it). A pool
  that starts one for a visitor and stops it after half a minute without any
  gives almost every visit a new worker, with a new connection. Staging keeps
  such a pool: it is rarely visited, and its memory is production's.

Nothing of one page may stay on the connection for the next. A transaction a
page leaves open, by an error or a timeout, PHP rolls back as the page ends;
the application sets nothing else on a connection — no session setting, no
advisory lock, no temporary table — and must not start to. A deploy reloads
PHP-FPM, which closes them all.

PostgreSQL closes a kept connection too, as it restarts or a database is
restored. A page that takes one is given another before it uses it
(`App\Support\Database\KeptPostgresConnector`), so its first call may be a
transaction and is still saved whole or not at all.

Measured on a copy of production's settings, a guest's feed of 12 posts,
median of 40 views: 85 ms before, 59 ms with a warm worker and its
connection, 89 ms in a new worker whether it keeps its connection or not.
Measured there too, and of no effect: more memory and more files for OPcache,
which holds the whole application as it is (a hit rate of 99.8% in
production), a larger buffer for its strings, and not checking files for
changes.

## Buttons in a list

A Blade component costs a page about as much to start as its markup does to
draw, which adds up where one is drawn a hundred times: a feed's page draws
that many answers to its rating questions. Those are plain `<button>`s in the
site's look, at sizes of their own (`App\Support\View\ButtonLook`, which
`x-ui.button` draws itself with too), so the look stays in one place. Anywhere a page draws a few
buttons, `x-ui.button` is the one to use.

The answers carry that look as one class each, `rg-answer` or
`rg-answer-compact` (`resources/css/site/rating-answers.css`), which apply
ButtonLook's secondary look at its answer sizes, class for class
(`RatingAnswerLookTest` keeps them equal). Its thirty-odd utility classes
were about 430 bytes on each of a page's 150 and more answers; the rules
cost every page about 3 KB of styles once.

## A card's weight

A page of the feed is mostly its cards, a dozen and more alike, so what one
card carries the page carries many times over. Brotli makes the repeats
almost free over the wire (a card after the first costs about 300 bytes), but
the browser still reads every byte, builds every element and starts every
Alpine binding on a phone's processor. So a card keeps to:

- **One Alpine state for the card** (`rgPostCard`, `resources/js/post-card.js`):
  its menu, its delete dialog, its vote message and whether it is the post
  open in the drawer, with the page's events it hears added and removed as
  listeners in its data rather than written as an `x-on:….window` attribute
  per event, each for its own post. Its votes are `rgCardVoting`'s, as before.
- **One binding and one listener per question**, not three per answer: the
  answers' row is a `<fieldset role="none">`, disabled while an answer is on
  its way, and the pressed button carries its answer as its `value`.
- **One class for the answers' look** (above).
- **Icons on one line**, without an `xmlns` (`x-ui.icon`).

Measured locally on a feed of 12 posts with production's two questions (2
and 11 answers), whose cards were as large as production's:

| | before | after |
|---|---|---|
| guest, a card's HTML | 29.8 KB | 18.0 KB |
| guest, the page's HTML / brotli | 608 / 43.8 KB | 468 / 43.5 KB |
| member, a card's HTML | 36.6 KB | 24.7 KB |
| member, the page's HTML / brotli / gzip | 697 / 45.1 / 91.7 KB | 555 / 44.8 / 55.3 KB |
| guest, Alpine bindings on the page | 1,111 | 619 |
| guest, the page's DOM nodes | 6,101 | 5,647 |

Over brotli the page hardly changes: its cards were almost all repeats
already, and the answers' rules add about 0.4 KB of styles. Gzip, which
looks back only 32 KB, finds the repeats once a card is smaller than that.
What the browser does with the page fell: in Chromium at a quarter of the
CPU, Alpine's start took 5 to 20% less across four runs of 11 to 13 loads
each, before and after in turn. The server draws the 12 cards in about 15%
less time; the page's whole time did not move beyond the noise.

## Styles in the page

A public page carries its styles in a `<style>` of its head, not a link:
`@inlineStyles('resources/css/app.css')` in both layouts, and
`@inlineStyles('resources/css/game.css')` where a game is drawn, pushed once
onto `page-styles` (`App\Support\Assets\InlineStyles`). A linked stylesheet
blocks the first paint until it has arrived. On a phone on a slow network, most
of that wait is opening a new connection to the static address before the file
can even be asked for. In the page, the styles come with the HTML. Each page is
then about 17 KB larger over the wire (brotli), and a browser no longer keeps
the styles between pages. That is the price of the first paint. The scripts stay
files of their own.

- **Whole files.** Every page carries all of `app.css`, whatever it draws, so
  every page has the same element (`<style data-site-styles>`) and Livewire's
  `wire:navigate`, which compares a head's elements as written, keeps the one
  it has. The files under `resources/css/site/` are for reading the code, not
  for loading. A game's styles come in with the page that draws one, even
  through `wire:navigate`. After a release that changed a stylesheet, a page
  brought in that way adds the new element beside the old, as it added a new
  link before: Livewire reloads only for a tracked file whose address is the
  same with another query string, which a built file's name never is.
- **Read once.** The first page that needs a stylesheet reads the built file
  named by Vite's manifest and writes it as PHP beside Blade's compiled views
  (`view.compiled`, the shared `storage/framework/views`), which the site's own
  account writes. From then on OPcache keeps it in memory for every worker, so
  a Livewire update that draws a game's push again costs next to nothing. The
  compiled file is named after the built one, whose name changes with its
  content, so releases with the same file share it. `view:clear`, which
  `view:cache` runs at every deploy, empties it with the views. Where it cannot
  be written, every page reads the built file again (slower, never wrong), and
  a warning is logged once an hour.
- **Addresses.** A font is named from the build's root, `url(/build/assets/…)`,
  which a linked stylesheet resolved against its own host. In the page, each
  request puts the host its built files come from in front of such an address,
  in `url()` or quoted as `image-set()` and `@import` give one (`BuiltFiles`:
  the static address, or the site), so the fonts still come from the static
  address. Other addresses are left as they are.
- **Only classes the site names.** Tailwind builds the classes it finds in the
  files `app.css` lists — the views, the scripts, `app/` — and looks nowhere
  else (`source(none)`). Left to itself it reads the whole repository: words in
  the documents and the servers' configuration had become about 6 KB of rules
  every page carried, and a build differed with what lay in the working copy.
- **Size.** `tests/Browser/BuiltPageStylesTest.php` keeps what a page writes in
  under 200 KB, measured on a real build. The site's styles are about 97 KB,
  a game's about 23 KB more.
- **No stylesheet of a game's own.** A game draws a fraction of the site's
  rules, so one holding only those was built and timed: the page's 30 KB
  (brotli) became 24. On a phone with 9 Mbit/s and 80 ms the first paint came at
  the same moment; with 1.6 Mbit/s and 150 ms it came about 60 ms sooner. Both
  pages take the same two rounds of a new connection. In return, every view a
  game may draw would have to be listed, and one left out would lose its look.
- **The dev server.** While Vite's hot file is there the styles stay links,
  which Vite swaps as their sources change. The administration links its own
  theme, as before.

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

## A page reads its data once

What a page has already read, the components it draws are handed rather than
reading it again:

- **The post page and the post panel** hand their post to its vote buttons
  (`livewire:posts.post-voting` with `:post`), for their first drawing; after
  a vote, the buttons read the post as it is now.
- **A profile's stats** take the total of the open tab's list (its posts, or
  its saved posts) for that count, instead of counting the same posts again.
- **The post page** draws the post the route read (`PostShow`,
  `PublishedPostDetailsQuery::loadedOnto()`), loading onto it what the page
  draws, rather than reading the same row again; a later Livewire request of
  the page reads the post as it is then.
- **A profile's cards** are all its member's, so their author is the member
  the page read (`UserPublicPostsQuery`): their avatar and level are loaded
  onto that member once, for the cards and the header alike. A Livewire
  request of the profile, which reads the member again without their follow
  counts, counts both in one read (`ProfileStats`).
- **The post page and the panel read every rating question's answers at
  once** — the stored counts, in each viewer's scale, and the viewer's own
  answers — as a list does for its cards (`RatingVotingStateLoader`), and hand
  each question its own (`livewire:voting.rating-voting` with `:states`): the
  page costs the same with one question as with three. A question draws from
  it on its first drawing only; a vote, and every later request, reads its
  answers as they are then. The page reads them on its first request, the
  panel when a post comes into it: any other request of theirs leaves the
  questions as drawn, so reads nothing for them.
- **A tab without cards** — a profile's activity or medals, an empty list —
  reads no rating questions (`ProfilePage`).

## Each thing a page reads, once

Measured warm (the settings and the menus cached by a page before), on a site
with posts with pictures, comments and votes, two rating questions — one with
a regional scale — and a member with a level, a medal and three
notifications. `PageQueryCountsTest` holds the pages' numbers; Engagement
on, then off. The Livewire request is a profile's tab changed, as Livewire's
test harness makes it; `ProfilePageQueriesTest` holds its follow counts and
the questions a tab without cards leaves unread.

| Page | Guest, before | Guest, after | Member, before | Member, after |
|---|---|---|---|---|
| Home (12 cards) | 15 / 14 | 15 / 14 | 19 / 17 | 19 / 17 |
| An author's profile (12 cards) | 17 / 15 | 14 / 13 | 22 / 19 | 19 / 17 |
| The member's own profile, no posts | — | — | 11 / 9 | 7 / 5 |
| A post with comments | 24 / 22 | 21 / 19 | 31 / 28 | 27 / 24 |
| A profile's tab changed (a Livewire request) | — | — | 10 / 9 | 5 / 4 |

By the number of rating questions, the first with a regional scale and the
member's answer to each (`PageQueryCountsTest`, warm, no comments):

| Page | 1 | 2 | 3 questions |
|---|---|---|---|
| The post page, a guest: before | 13 | 14 | 15 |
| The post page, a guest: after | 12 | 12 | 12 |
| The post page, a member: before | 17 | 19 | 21 |
| The post page, a member: after | 16 | 16 | 16 |
| The panel opening a post, a guest: before | 13 | 14 | 15 |
| The panel opening a post, a guest: after | 12 | 12 | 12 |
| The panel opening a post, a member: before | 16 | 18 | 20 |
| The panel opening a post, a member: after | 15 | 15 | 15 |

What a page still reads twice, and why it stays:

- **Two `media_assets` and two `media_variants` reads** on a list: the
  posts' pictures and their authors' avatars, two relations of different
  rows.
- **The post's author and the commenters** (`users`, their avatars and
  levels): different people, read by the post and by its comments.
- **The comments' two counts** (`CommentListQuery`): all of them, and the top
  level ones the list pages through.
- **The bell, once opened**: the unread count, the unread notices and the read
  ones that fill the rest.

Settings, the viewer's role, the language and the visitor's country are read
once a request or come from the cache: none of them is read again by a page.

## The content before the dialogs

The layout writes the page's own content straight after the header, and what
opens over it — the sign-in dialog, the phone's menu, the sliding post panel —
after that, though each is drawn closed. A browser reads the page in the order
it is written and asks for the first picture when it reaches it. With the
dialogs in front, a post's picture came after 34 KB of the compressed page; now
it comes after 27 KB, and a game's first two after 25 KB rather than 30 KB. A
server starts a new connection with about 14 KB and doubles it with each round
trip, so that is one round trip less before the picture is asked for.

A dialog's place in the page says nothing of its layer: each has a z-index of
its own.

## One dialog per page

A list of posts draws each card's own controls, not a copy of every dialog they
open. The page carries one of each, in the layout, and a card opens it for its
post. Share, the full-screen picture and the sliding post panel are only on the
pages that list posts as cards (`AppLayoutData::ROUTES_WITH_POST_CARDS`); a game,
a post's own page and a static page draw none of them:

- **Share** — `livewire:posts.post-share-dialog`, opened by `open-share`
  (`postId`).
- **The full-screen picture** — `livewire:posts.post-viewer`, opened by
  `open-post-viewer` (`postId`).
- **Report** — `livewire:reports.report-modal` with `variant: dialog`, for
  members, opened by `open-report` (`type`, `id`) from any report button
  (`x-reports.report-button`): a card's, the post panel's, the post page's, a
  comment's. A profile keeps its own form.

Each dialog shows the moment it is asked for and fills in when the post is
loaded (`PublishedPostDetailsQuery`); the viewer shows the card's title at
once, so the room it measures below the header is right. The page numbers each
opening and the dialog shows its post only once the server has answered that
opening (`answered`): a request that fails — for another post, or for the same
one opened again — leaves the placeholder, never what an earlier opening
showed. A post that is not
public, or any post for a guest while guests may not view the site, leaves the
dialog empty: the post's id is the browser's to send, so each dialog keeps the
guest-viewing rule itself. Each takes the focus and gives it back on
close; the menu a report is chosen from closes as its dialog opens, handing
the focus to its own button first.

A card draws its moderation menu only for those who may moderate it, rather
than a component that shows nothing to everyone else.

On a feed of 12 posts this took the page's HTML from 466 to 268 KB for a
guest and from 705 to 372 KB for a member, and a member's Livewire components
on it from 45 to 24.

## The header's switchers

The theme's and the content mode's switchers are on every page twice, in the
header and in the drawer, and each was a Livewire component: four of the nine
a guest's post page started with. They are plain page controls now
(`x-theme-switcher`, `x-content-mode-switcher`, `resources/js/switchers.js`).

- **The theme** was the page's own business already: the button turns it, and
  every button follows the event the page tells of it by. Only a member's
  choice is sent, to be kept on the account (`POST /account/theme`); a
  guest's stays in the browser, and the press asks nothing of the server.
- **The content mode** is sent to be kept (`POST /content-mode`: the cookie,
  and a member's account), and then told to the page (`content-mode-changed`)
  as before, for the other switchers and the feed to follow.
- Choices are sent one after another, so the last one made is the last one
  kept; one that failed is said as any failed request is.

A guest's post page went from 9 components to 5 and from 134 KB to 131, and
is drawn about 2 ms sooner.

## One voting per list

A post card draws its own voting — its arrows and each of its rating
questions — rather than a Livewire component for each: on a feed of 12 posts
with 2 questions those were 36 components, each carrying its own snapshot and
started in the browser on its own.

- **The card draws it** with Blade, from what its list already read for the
  whole page (`PostCardViewerState`, `RatingVotingStateLoader`), in the markup
  the post's own components draw (`livewire.voting.partials.card-arrows` and
  `card-question`, sharing `livewire.posts.partials.vote-rail` and
  `x-voting.rating-options`). A card drawn alone, outside a list, reads its
  viewer's vote and answers itself (`PostCard`), but only for the rating
  questions it is handed (`:rating-groups`): without them it draws none. Its
  buttons send their votes to a list's voting, so the page needs a
  `livewire:voting.card-voting` too; without one they do nothing.
- **The list carries one voting**, `livewire:voting.card-voting`, in the feed,
  a profile and the saved posts. It keeps nothing: a card calls it with its
  post and the choice (`vote`, `answer`), it casts the vote as the post's own
  buttons do (`CastsPostVotes`, `AnswersRatingQuestions`, around
  `VotePostAction` and `VoteRatingOptionAction`, the votes that wait for an
  account included), and answers with the card's part drawn anew. Its calls
  draw nothing of the component (`Renderless`). Votes and answers queue on it,
  one request after another: a guest's first vote gives the browser the
  visitor cookie its waiting votes are kept under, and the next must carry
  it, or two first votes sent at once would each be given an owner of its
  own. A second card's vote waits for the first's reply, its buttons disabled
  meanwhile; redrawing a part casts nothing and runs beside them (`Async`).
  A vote is one request, carrying its post alone.
- **The card keeps the rest** (`card-voting.js`, part of the card's `x-data`):
  while a vote or an answer is on its way, its buttons are disabled; the part
  drawn anew is morphed into place, so the button pressed keeps the focus. The
  list's own redrawing leaves the voting alone (`wire:ignore`), as it left the
  components alone.
- **The copies stay one.** The voting tells the page what it did by the events
  the post's own components send: `post-voted` (the page's scripts —
  `push.js` counts a visit's votes by it), `post-vote-error` (the card's
  message line), `post-voted.{post}` and `rating-voted.{post}.{question}`.
  The open panel and the post page keep those components (`PostVoting`,
  `RatingVoting`), which hear a card's vote by them; a card hears the panel's
  by the same events and asks for that part as it is now (`arrows`,
  `question`). A card's own vote's event comes back from the list's voting
  while it still waits for that vote's answer, and it lets it pass; any other
  vote heard meanwhile — the panel's at the same moment — may have been saved
  after that answer was read, so the card asks for the part again once the
  answer is in.
- **Replies in any order.** A redraw is a request of its own, so its reply
  can come back after a vote's sent later: a card numbers its calls for each part
  (its arrows, each question) and drops a reply older than one already drawn.

On a feed of 12 posts with 2 questions this took a member's Livewire
components from 48 to 13 and a guest's from 45 to 10, and the page's HTML
from 480 to 420 KB for a member and from 394 to 334 KB for a guest. The
page's Alpine components stay as many: the card's own carries its votes.

## One voting for a post's comments

Every comment and reply carried a Livewire component for its two arrows and
its score, each with a snapshot of its own and started in the browser on its
own. Now the section that draws the comments takes their votes.

- **The comment draws its buttons** with Blade
  (`livewire.comments.partials.voting`), from what the section already read
  for the whole page: the scores with the comments, the viewer's votes in one
  query (`CommentsSection::viewerVotes()`).
- **One listener for them all.** The section's root hears a press on any vote
  button and its script (`votePressed()`, `resources/js/comment-threads.js`)
  sends it to `CommentsSection::voteOnComment()`, which takes a vote on the
  post's own comments alone, casts it as before (`CastsCommentVotes`, around
  `VoteCommentAction`), and answers with that comment's buttons drawn anew —
  as the vote left them, or with why it was refused. The section is not drawn
  again (`Renderless`).
- **In the page**, a comment's buttons are off while its vote is on its way,
  and a second press meanwhile sends nothing; the answer is morphed into
  place, wherever the section has drawn that comment by then, and the button
  pressed keeps the focus.

On a post with five threads, one of them of 200 replies, measured on the same
machine one after the other (the median of seven drawings, three for the
thread):

| | before | after |
|---|---|---|
| guest, the section's Livewire components | 18 | 2 |
| guest, the section's HTML | 102 KB | 76 KB |
| guest, time to draw the section | 38 ms | 25 ms |
| guest, "Show 197 more replies" | 1,106 KB, 326 ms | 813 KB, 199 ms |
| moderator, the section's HTML | 156 KB | 130 KB |
| moderator, "Show 197 more replies" | 1,730 KB, 384 ms | 1,436 KB, 246 ms |

## The endless feed

The feed goes on by itself as the visitor nears its end, unless Project
settings split it into numbered pages (`endless_feed`, on by default): the
home page, the SFW feed, a language edition's, Following, a search and a
filtered feed alike. A profile and Saved posts keep their pages.

- **The first page is the page it always was**: a page of posts
  (`FEED_DEFAULT_PER_PAGE`, 12) and the numbered links to the others. The
  links stay in it out of sight, for crawlers to follow to every post, and are
  the way on without the script. A link to a later page opens that page, by
  pages: only the feed's beginning goes on by itself.
- **What comes next is only added.** `PostFeed::more()` answers with the next
  posts' cards, and the page puts them after the last (`rgEndlessFeed`,
  `resources/js/endless-feed.js`), about two phone screens before the visitor
  reaches it. Nothing on the page is drawn again, so an open menu, a vote on
  its way and the place on the page stay. It is asked for nothing it does not
  show: no count, and one query for each thing the cards are drawn from.
- **Each post once.** The component keeps the posts it has shown, and what
  comes next is the first of the feed not among them
  (`FeedQuery::following()`), not a page counted from its beginning: a post
  deleted, voted up or down meanwhile shifts nothing. One published after the
  feed was opened belongs above its beginning, and waits for it to be opened
  again. Strong posts in other languages keep their places
  (`docs/architecture/language-ranking.md`).
- **A change to a post is made on its card.** A post deleted or hidden is
  taken off the page, and a new count of comments put on its card, by the
  events that tell of them; a hidden one put back comes with the feed's next
  posts. The feed is drawn again, from its beginning, for a post just uploaded,
  which is there, and when its last post is gone. An upload wins over what
  comes in the same request (the page sends calls asked for while an answer
  was on its way together): a post deleted or a count of comments does not keep
  the feed from being drawn again, and the next posts asked for after it are
  none. The handlers for those are `Renderless`, and Livewire skips the render
  only when every call of a request is. Of the next posts asked for before it,
  the page puts none: it puts only a card among the posts shown and not on the
  page already, and every post the feed shows then is on it.
- **When asking fails**, a button stays at the end to ask again, and only a
  press of it the server refuses too is told of: whoever scrolls past a deploy sees no
  error over the feed. Leaving the
  feed for another page and coming back finds it as long as it was.
- **Only the cards near the screen are drawn.** However far the visitor
  scrolls, forty cards on each side of the screen are on the page as they
  were drawn (`resources/js/feed-window.js`). A card farther away gives its
  place to an empty box of its height, which keeps a copy of the card in a
  `<template>`: the browser neither styles, lays out nor paints it, and no
  script listens on it, so a click costs as much at the feed's five hundredth
  post as at its fiftieth. Nothing on the screen moves. Coming near again, the
  card is put back from its copy with its votes, its answers and its Save as
  the visitor left them: Livewire is first asked to write the Save button's
  state onto its element, as it does before `wire:navigate` keeps a page for
  Back. The copies are in the page, so Back finds every card. A count of
  comments told meanwhile goes into the copy, and a deleted post's box
  leaves. A card the visitor is busy with stays drawn: the keyboard has the
  focus in it (a press leaves the focus on its button too, and holds
  nothing), it has a vote or a request on its way, a menu or a dialog open,
  or its post open in the panel. Cards are kept out once the visitor stops
  scrolling for a moment, so that the time goes to the cards they come to. A
  card held drawn is looked at again a second later.
- **A card put back costs next to nothing until it is reached.** Its copy
  rests (below) at the height the card had, so the browser lays it out only
  as it nears the screen. And it is not started — neither its Alpine state
  nor its Livewire components — until it is on the screen and the screen
  has been still for a moment (120 ms), or at once when the visitor presses
  in it, clicks it, moves the focus into it or types there: each of those
  comes before what the card's own listeners answer. Until then it shows its
  copy, which is what it shows started. A redraw of the feed starts the
  cards it keeps before Livewire changes them. The window reads the page
  once a frame, before it changes anything, and the next look waits for the
  browser to have drawn the next frame: a page of hundreds of boxes takes a
  phone milliseconds to lay out however little changed, and a look that read
  it after a change paid for that layout again.
- **The cards drawn off the screen rest.** The same script sets
  `content-visibility: auto` on each card drawn more than two cards off the
  screen, at the height it has, so nothing moves: the browser styles, lays
  out and paints only those near the screen, while every card is still found
  in the page, read out and reached by Tab. Never on the cards on the screen
  or next to it, nor on one the visitor is busy with: resting, a card holds
  what is drawn inside it within its own bounds — its delete confirmation
  would cover the card alone — and is as tall as its style says until the
  browser draws it. That is why it is not a style sheet rule on every card.
  When the feed is laid out at another width (a phone turned, a post opened
  beside it), the resting cards are drawn once at the new width, in the next
  frame, and rest again at the heights they have there; the copies in the
  boxes are woken too, to come back drawn in full at the new width.

The size of the feed hardly matters: measured on a copy with production's
PHP settings, a page took 57 ms with 114 posts, 56 ms with 1,000 and 68 ms
with 10,000. What grew was the page itself, by about 100 elements a card,
until only the cards near the screen were drawn. On an emulated phone (412
px wide, its processor four times slower, headless Chromium) scrolled to 500
real posts, a guest's page then held 6,300 elements instead of 40,000 and
19 MB of script memory instead of 87, a member's 8,300 instead of 56,000 and
23 MB instead of 114, with 77 Livewire components instead of 518. An upvote
answered the tap (as INP counts it) in a median 24 ms instead of 168 for a
guest, 48 instead of 128 for a member; going back up by 60 cards and down
again kept frames at 65–74 ms (95th percentile) instead of 100–105. A run
through all 500 at once — from the top to the end at 36,000 px a second —
took 250–320 ms frames (95th percentile) while every card put back was laid
out and started at once, with empty boxes on most frames, against 125 ms
before the window. With the cards put back resting and started only once
reached, it keeps them at 89–98 ms for a guest and 75–95 for a member, with
no frame showing an empty box, and 60 cards up and down again at 43–49 ms.
After that run the page holds 8–10 MB of script memory instead of 20–30.

## The upload form and the bell on demand

Every member's header carries the upload form and the notification bell. The
header's copies start shut and are filled the first time they are opened:

- **The upload form** (`UploadPostForm`, `:opened="false"`) draws a placeholder
  and asks the database nothing — not its categories, not every tag with its
  count of posts — until the header's Upload opens it (`upload-modal-opened`).
- **The bell** (`NotificationBell`, `:list-shown="false"`) counts the unread
  for its badge, and asks for its list the first time it is opened
  (`showList`). A notice that comes later turns the badge with no request
  (`docs/architecture/live-updates.md`).

A form or bell drawn anywhere else is drawn whole, as before. On a member's
feed of 12 posts this took 4 queries — the all-tags count among them — and
22 KB of HTML off every page.

## Replies on demand

A post's comments come a page of threads at a time ("View more", five more),
and each thread used to bring every one of its replies with it: a post with
one long thread drew all of them the moment it was opened.

- **A thread shows its first replies** (`CommentListQuery::FIRST_REPLIES`, 3),
  oldest first as before, and a "Show N more replies" for the rest. They are
  read for every thread on the page in one query, each numbered within its
  thread by a `ROW_NUMBER()` window (`reply_position`); how many each has in
  all is counted by a window beside it in the same read
  (`visible_replies_count`), so neither grows with the number of threads, and
  a reply hidden between two reads cannot leave a button with nothing behind
  it. Only visible replies are read and
  counted: a hidden or author-deleted one is neither shown nor waiting.
- **One thread at a time.** Its button asks for that thread whole
  (`CommentsSection::showAllReplies()`, kept in `wholeThreads`), and the
  answer is that thread's replies alone: the method is renderless, draws the
  thread's list as the section draws it (`livewire.comments.partials.replies`,
  with Livewire's morph markers, as an island is drawn), and the section's
  script puts it into the list (`rgCommentsSection`,
  `resources/js/comment-threads.js`), as the endless feed puts its next cards
  after the last. A reply already on the page stays the element it was, and the
  answer's new replies go around it in the thread's order, so the list is what
  the section would have drawn. Every other thread, an
  open menu and a reply being written are not touched, and drawing the section
  again later (a new order, "View more", a reply posted) finds the thread
  whole and every element where it would draw it. The thread is read on its
  own (`CommentListQuery::wholeThread()`), not with the page, and the viewer's
  votes for its comments alone: the answer costs the same however many
  threads the page lists. Any thread the section can list answers
  (`placeOf()`), not only those among the first it lists now, as comments
  posted or voted on since the page was drawn move threads down, and the
  button the viewer sees must still answer. The button leaves the page with
  its thread whole, so the focus goes to the first reply it brought (each
  comment's `article` takes the focus from script, `tabindex="-1"`), unless
  the viewer moved it elsewhere while the answer was on its way. A thread
  whose every reply went meanwhile loses its list, as the section draws it.

  Of the other ways to draw one thread alone: a component per thread would
  not be drawn again with the section (Livewire keeps a child as it is), so a
  reply posted or a comment hidden from the section would not reach it, and
  the section's actions on its replies would have to move into it; a Livewire
  island is compiled into a view of its own, where the loop's thread is not in
  scope, and every island would ride in the section's memo.
- **Replies that must be seen** are shown wherever they fall in their thread
  (`keptReplies`), after its button: the viewer's own just posted, and the one
  a link to the page points at (`#comment-{id}`, the admin panel's links).
  The fragment never reaches the server, so the section's script asks for
  that reply (`revealComment()`) when the page was drawn without it, and
  scrolls to it.
- **A link to a thread past those listed** — past "View more", or one the
  order puts further down — lists the threads up to and including it, in the
  order the section is in (`CommentListQuery::placeOf()`, which reads the
  listed order's ids alone), and the page scrolls to it; a reply under such a
  thread is then kept as above. A thread further down than the most the
  section ever lists (`MOST_ROOTS`, 200) is not listed for a link, and neither
  is its reply shown: the link shows nothing and scrolls nowhere.
- **Both lists are bounded**, as every id in them is bound into the replies'
  query. A thread is shown whole only while it is among the threads the
  section can list, a reply kept only while its thread is listed and the reply
  is not shown already; past `MOST_WHOLE_THREADS` (as many as the section
  lists, `MOST_ROOTS`) and `MOST_KEPT_REPLIES` (50) the entry added longest
  ago goes.
- **A comment's menu** — report, hide, delete — is drawn into the page only
  while it is open (`x-if`); the reply form already was only for the comment
  being answered.

Measured on the playground with Playwright, on a post with five short threads
(two replies each) and one of 200 replies, the long one among the five threads
a post opens with (desktop, the median of five openings for the times):

| | before | after |
|---|---|---|
| guest, elements the drawer adds | 5,117 | 627 |
| guest, Livewire components it adds | 219 | 22 |
| guest, the drawer's response | 1,382 KB | 177 KB |
| guest, "View more" response | 633 KB | 78 KB |
| guest, time to open the drawer | 584 ms | 323 ms |
| guest, the post page's elements / HTML | 5,553 / 1,436 KB | 1,063 / 284 KB |
| moderator, elements the drawer adds | 7,322 | 815 |
| moderator, the drawer's response | 2,120 KB | 248 KB |
| moderator, "View more" response | 1,371 KB | 148 KB |
| moderator, time to open the drawer | 2,022 ms | 153 ms |

Showing the long thread whole then adds about 4,500 elements for a guest,
once, for whoever asks for it. Its button's response, measured the same way
(five runs each, on the same machine one after the other):

| "Show 197 more replies" | the section drawn again | the thread alone |
|---|---|---|
| guest, response | 1,311 KB | 1,239 KB |
| moderator, response | 2,059 KB | 1,927 KB |
| guest, time to show them | 1,498 ms | 589 ms |
| moderator, time to show them | 4,647 ms | 801 ms |

The answer sheds the rest of the section, but the thread itself is almost
all of it: each of its 197 replies was then about 5.7 KB of HTML, a fifth of
it the snapshot of a voting component of its own, since gone ("One voting for
a post's comments", above), and the three it had shown come back as well.
What would make it smaller still is the thread brought a page at a time; that
is not done. The times fell more than the size: the page
no longer compares the whole section with the answer before it adds the
thread, and the server draws one thread. Times move with the machine's load;
the sizes do not.

What the replies' query still costs: the window numbers every visible reply
of the listed threads, those it then leaves out included, so a page with a
thread of thousands of replies still reads all of them from the database to
send three. The index `comments_parent_status_created_index` (parent, status,
time, id) hands them over in the window's order, hidden replies skipped
there and no sort left to do, but the rows read still grow with the threads'
length, not with what is shown. Bounding them would take a lateral join (`LATERAL`
on PostgreSQL, absent from MariaDB before 11 and from SQLite) or a query per
thread; neither has been needed at the threads' lengths seen so far.
