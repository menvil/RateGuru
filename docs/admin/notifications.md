# Growth → Notifications — operator guide

The site can send people one notification a day at most, at 19:00 in their
own time, and can offer to be installed as an app. Nothing is sent and nothing
is offered until you turn it on. How it works inside is in
`docs/architecture/push.md`.

## Turning notifications on

1. **Growth → Notifications → Setup → Keys: Create keys.** The site signs its
   notifications with these keys. Once a browser has subscribed with them,
   they can't be replaced without every subscriber losing notifications, so
   the button disappears.
2. **Who gets notifications: Test.** Only administrators' devices are sent
   anything, and only administrators are asked. Under **My devices**, choose
   **Subscribe this browser**, then **Send a test to my devices**. Do this on
   a phone too: on an iPhone, first add the site to the Home Screen (Safari →
   Share → Add to Home Screen), open it from there, sign in and subscribe.
3. **Who gets notifications: On.** Everyone is asked at the good moments you
   choose, and the daily notification goes to everyone subscribed.

**Off** stops everything again, except tests.

## What is sent

One notification a day per person — per account, or per browser for a guest
— at 19:00 in the time zone of their device seen last. If several kinds are
due the same day, the first in this order goes:

1. **New duel** — after you press **Tell players about a new duel** on a
   game's Versions tab (below).
2. **Rematch** — the evening after someone lost a duel fight, while the rival
   has rematches left. It opens their game where they left it.
3. **Votes waiting** — a guest's votes still wait for an account, a day after
   the newest.
4. **What's new** — not seen for 3 days; once more at 7; then never.
5. **Top of the day** — off by default.

Someone who leaves five notifications in a row unopened gets no more until
they come back to the site, so their browser never takes the permission
back.

**Messages** holds each kind's English title and text, a switch for each, and
a preview in any language. The translations are in **Translation Center →
Push Notifications**; the shipped ones come translated into every language.

## Telling players about a new duel

On a game's **Versions** tab, the newest version in traffic shows **Tell
players about a new duel** when its Duel brings a rival players weren't told
about. Choose who hears about it:

- **Lost a fight in this game** — the likeliest to come back;
- **Played this game**;
- **Everyone with notifications on**.

Each of them is told once, at their 19:00, during the next three days —
unless they already played the version, a later one, or met the rival. Only
the audiences — guests, members — the version holds **all** the traffic of
are told: anyone else might be given another version. Give the version 100 %
of an audience in **Traffic** first if the card says so. A newer version's
campaign ends the one before. Each version can be told about once.

## When the site asks

**Asking → When to ask.** The site's own small window asks people to turn
notifications on, only at good moments:

- a game's result appearing;
- a duel won;
- the 5th vote of a visit;
- a visit on another day, away from a game.

The browser's own question comes only after **Notify me**. Someone who chose
**Not now** isn't asked again for the days you set (14 by default). Someone
who answered the browser's question, either way, is never asked again by the
site.

## Offering the app

**Asking → Installing the app.** Off, Test (administrators only) or On, and
the kinds of device it is offered on. At the same good moments — never beside
the notifications window — the site offers:

- Chrome's and Edge's own **Install**, on Android and computers;
- how to add the site to the Home Screen, in Safari on an iPhone or iPad;
- how to add it to the Dock, in Safari on a Mac.

It is never offered in the app itself, nor to someone who has it.

On an iPhone the app starts as a new browser: the page gives it a one-time
code, so it carries on as the same guest, with their games and waiting
votes. If that doesn't work on some device, signing in brings the account
along anyway.

## People's own settings

A member finds them in **Notifications** where they edit their profile, under
what the bell tells them; a guest, on the **Notifications** page linked from the
sidebar. There someone chooses which kinds they get, pauses for 7 days, or turns
notifications off on that device. Every notification opens the site; turning
it off in the browser works as well.

## What it brings

**Stats** counts over 7, 30 or 90 days:

- the devices subscribed now;
- what became of the asking window and the install offer at each moment —
  the share that said yes, the share the browser then allowed or installed,
  and how often the browser gave no answer to Notify me (its question closed,
  or was never shown — Chrome's quiet mode is one cause);
- each kind of notification: sent, shown, opened;
- how many people opened the installed app.

What people did next is in **Analytics**: a visit a notification opened
shows as the source **Notifications** when its first page comes within two
minutes of the open — when a rematch link sends the member to sign in
first, within twelve minutes of that redirect. A start of the installed app
at its own address that begins a new visit shows as **Installed app**; one
within a visit still going on continues it, under that visit's source.
While a notification's mark still waits for its page, the app's start
counts as **Notifications** too. A page that comes later, or an app start
at another address, counts as any other arrival — Direct when nothing else
says where it came from.

## The privacy and cookies pages

**Privacy** and **Cookies** (Project settings → Static pages) say what
notifications and the installed app keep, why, who else receives it, for how
long, and what they leave in the browser. The release that brings this guide
adds those lines to the project's English pages on deploy, next to the lines
they extend. Where a page was rewritten and the line is no longer there, the
new text is left out, and so is all of it on a page it would grow past the
20,000 characters Project settings saves — shorten that page first. The
deploy's output says so, and so does the
application log as a `legal_pages.notifications_text_missing` warning: by
default `storage/logs/laravel.log`, and with production's daily log
(`LOG_STACK=daily`) `storage/logs/laravel-YYYY-MM-DD.log`, kept 14 days. Each
warning names the page and the line, says whether to **add after** it or
**replace** it, and carries the text; the same text is in
`config/static-pages.php`, the pages as shipped. Make that change to the
English page in Project settings. A **replace** is the account-deletion
line: its text is the whole shipped line with words added inside it (the
devices' subscriptions and the installed app's opens), so add those words to
the project's own line rather than pasting over it. Then translate the page
again in Translation Center: a page the deploy left alone keeps its
translations, which then lack the text — once the English is saved,
Translation Center shows them as outdated.

Each page the deploy did change loses its translations, and Translation
Center then shows them as missing.

Before switching notifications **On**, read both pages. Check that every
line below is there:

- **Privacy**, under *What we collect*: *Notifications* and *The installed
  app*. Under *Why*: sending the notifications you turned on. Under *Who else
  receives it*: *Push services*. Under *How long*: *Notifications* and *The
  installed app*. Under *Deleting your account*: subscriptions and the app's
  opens.
- **Cookies**, under *Storage in your browser*: the `rg.push.*` and
  `rg.app.*` keys, the service worker and its renewal cache `rg-push`. After
  the cookie table: the
  one-time code that gives the app Safari adds its cookies.

What is kept, in short:

- per device that turned notifications on: the address its push service
  gave and its auth secret, encrypted, and its public key as it is, for
  encrypting notifications; the language,
  time zone and kind of device and browser; the account, for someone signed
  in; the browser's visitor cookie, only while it lets the site measure; what
  it chose to get. This is kept while notifications are on, and for 400 days
  after they are turned off or stop working;
- per notification: what it said and when it was due, sent, shown and opened,
  for 400 days;
- counts of the asking and install windows (how often they were shown,
  accepted or dismissed), by kind of device and browser only, nothing about
  who, for 400 days;
- one line a day for each kind of device that the installed app opened, by
  the account or by the browser, only while the browser lets the site
  measure, for 400 days;
- a hand-over code, as a hash, for a day after it ran out, and the code
  itself in the asking browser's session — until it has run out and a
  later page of the site drops it, or the session ends.

Nothing is sent to anyone but the browser's own push service (Google's,
Mozilla's, Apple's or Microsoft's), and then encrypted so that only the
browser can read it.
