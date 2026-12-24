# Live updates

A signed-in member's open page is told of something the moment it happens,
with no reload. Today that is one thing: a new notice on the bell
(`docs/architecture/notifications.md`). It is
switched on in Project settings → Features (`live_updates`), and off on every
installation until then.

The server has one Laravel Reverb for all its sites, installed apart from
their releases, so a deployment never breaks a connection. What it is, its
limits and how it is installed: `infrastructure/runbooks/live-updates.md`.
This page is the site's side.

## The rule everything follows

**The connection is a help, never a need.** What a page is told it would find
out anyway: from its own checks, or as the next page. So telling it is never
in the way of what happened — the notice, the comment, the job — and a service
that is down costs a member nothing but the moment.

## The path of a notice

1. A notice is written to a member's list (`database` channel), whatever sent
   it. `TellBellOnNotificationSent` hears of it. A notice of the
   administration's own work (`SiteTextReviewNotice`) is the admin panel's and
   is left alone. So is every notice while the switch is off.
2. `TellUnreadNoticesAction::afterwards()` waits for the end of the work in
   hand: the answer sent, the job or the command done. Nobody waits for it, a
   notice a transaction took back is not counted, and several notices at once
   are one message.
3. `LiveUpdates::tellMember()` publishes the event `unread-notices` to the
   member's own channel, `private-members.{id}.{mark}`. The mark follows the
   account's session generation: after a new password or a new owner the
   channel is another one, and whoever listened before hears nothing more.
4. The page (`resources/js/live-updates.js`) turns the number on the badge. The
   bell's list, if it is open, is drawn again; if not, when it is next opened.

A notice read — in the bell, or by the moment that shows it — goes the same
way, so the member's other pages follow.

**The message is the count, when it was counted and a mark of the unread
notices the bell lists, and nothing else.** The mark (`newest`) changes also
when one of them says more than before, the count staying: an open list is then
drawn again. Two messages, or a message and an answer of the site, may arrive
in either order: the page keeps the one counted last. The moment is taken
before the count, so whatever had happened by then is in it. The words of a notice depend on
the language the page is read in and on what the bell shows; the page asks the
site for them when the list is opened. `BellNoticesQuery` is the one count for
the badge, the message and the page's own checks.

## A service in trouble

A message goes to `127.0.0.1` and takes a second at most
(`config/live_updates.php`). One that fails is logged once
(`live_updates.publish_failed`, without the address, which signs the request),
and then nothing is published for 30 seconds: a notice to a thousand followers
must not wait out a thousand timeouts.

## What the page does

- It loads the client only where the page names its settings (the
  `rg-live-updates` meta): signed in, and switched on. Not before the page has
  nothing better to do.
- It keeps one connection from page to page.
- **To listen, it asks the site** (`POST /live/authorize`), which signs the
  member's own channel and no other. After the service restarts, pages ask over
  15 seconds rather than all at once.
- **As soon as it listens, it asks for the count** (`GET /live/unread`): what
  happened while it did not is in the answer. Then every 5 minutes, only while
  somebody looks at it. That finds what no message told: one lost while the
  site had stopped publishing, or a notice taken away — an expired reminder, a
  medal taken back — which is not worth a message of its own.
- **Not listening for 10 seconds,** it asks every 30 seconds instead. It starts
  up to 15 seconds later than that, each page at a time of its own: a service
  that stops leaves every open page at the same moment.
- **On the way to another page,** a notice may arrive after that page was drawn.
  The bell says when its number was counted, and the later one is shown.
- **Nobody looks at it for 5 minutes:** it lets the connection go, and takes
  it up again when somebody does. It also lets go on the way to another page,
  which keeps the browser's Back and Forward instant.
- **Turned away** — the service is full, or does not know the site — it goes on
  asking the site, and tries to connect again in 5 to 10 minutes.
- **Signed out, switched off, or somebody else signed in on this browser,** it
  asks for nothing more. The answer names whose count it is.

Neither request counts as a visit of the member: the page asks by itself, and
they may be away from it. Drawing the bell's open list again is a request like
any other and does count, so it happens only for news — another number, or
another mark, which `GET /live/unread` answers with too — and only while the
page is looked at.

## Keys

`LiveUpdateKeys` derives the site's key and secret from its `APP_KEY`, exactly
as the service's installer does (`infrastructure/live-updates/host/render-sites.php`),
so nobody creates or copies one. After an `APP_KEY` changes, Prepare Host has
to run for the service to know the site again.

## How it is doing

`LiveUpdatesProbe::read()` asks the service how many of the site's pages are
connected. It never throws, keeps nothing and judges nothing. A
`LiveUpdatesReading` says whether the switch is on, the number, how long the
answer took, and — with no number — why: `refused`, `timeout`, `keys` or
`unexpected`.

## Telling a page something else

`LiveUpdates` knows nothing of notices. Something new adds an Action that calls
`tellMember()` with an event of its own, and a listener in
`live-updates.js`. Keep to what makes the bell safe:

- small messages: the service takes up to 10 KB;
- the page can find out the same from the site, and does each time it connects
  and now and then, because a message to a page that is not connected is lost;
- nothing in a message that the member may not read;
- Laravel's broadcaster and Echo only, nothing of Reverb's own, so another
  service can take its place.

## On your own machine

Nothing listens at the service's address there, so with the switch on, a page
asks the site every 30 seconds. `tests/Browser/LiveBellBrowserTest.php` runs
the real thing: `composer install --working-dir=infrastructure/live-updates`,
and it starts a Reverb of its own.
