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

**Notifications** in the user menu and the sidebar is open to guests too.
On it, someone chooses which kinds they get, pauses for 7 days, or turns
notifications off on that device. Every notification opens the site; turning
it off in the browser works as well.

## What it brings

**Stats** counts over 7, 30 or 90 days:

- the devices subscribed now;
- what became of the asking window and the install offer at each moment —
  the share that said yes, and how often Chrome's quiet mode swallowed the
  browser's question;
- each kind of notification: sent, shown, opened;
- how many people opened the installed app.

What people did next is in **Analytics**: a visit a notification opened
shows as the source **Notifications**, and one the installed app started as
**Installed app**, never as Direct.

## For the privacy page

Turning notifications on stores, per device, until it is turned off or stops
working:

- the address the browser's push service gave the site, encrypted;
- the browser's public key for encrypting notifications;
- the language, time zone and kind of device;
- the account, for someone signed in;
- the browser's visitor cookie, only while it lets the site measure;
- what it chose to get, and the notifications sent to it, when, and whether
  they were shown and opened.

Counts of the asking and install windows — how often they were shown,
accepted or dismissed — are kept without anything about who, for 400 days.
The installed app records one line a day that it was opened, by the account
or the browser, kept 400 days; not at all for a browser that turned
measurement off.

Nothing is sent to anyone but the browser's own push service: Google's,
Mozilla's, Apple's or Microsoft's. Update the privacy page before switching
notifications On.
