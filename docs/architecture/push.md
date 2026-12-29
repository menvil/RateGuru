# Web push

The site can send notifications to people who allow them: at most one a day,
in the evening of each person's own time, in their language. A person allows
them in the browser. On an iPhone they allow them in the site installed on
the Home Screen. Growth → Notifications sets whom they reach. Nothing is sent
on any installation until an administrator makes the keys and chooses who
gets them.

This page covers the sending and the pushes' texts. It also covers what a
browser's permission is kept as, and what the site learns back. Asking
people, the daily choice of a push, the duel pushes and installing the site
as an app build on it.

## The mode

`push_settings`, one row (`PushSetting::current()`), holds `mode`:

- **Off.** Nothing is asked, no browser can subscribe, and nothing is sent
  but an administrator's own test. Anything else that comes up in the outbox
  is cancelled.
- **Test.** Only an active administrator's devices subscribe and are sent
  anything. Anything queued for someone else is cancelled when it comes up.
  This is how to try it on the real site, and behind staging's Basic Auth,
  before anyone else gets a thing.
- **On.** Everyone who subscribed.

No mode but Off can be chosen before the keys exist.

## Texts

Each kind of push a person can be sent has its texts in `push_messages`, one
row per kind (`PushKind::messages()`, listed in priority order):

1. overtaken;
2. new duel;
3. rematch;
4. votes waiting;
5. come back;
6. top posts (the feed's Top, of all time), which is off until an administrator switches it on.

A row holds a title of up to 60 characters and a text of up to 160, in
English, with the translations beside them. Placeholders in braces are filled
when a push is sent:

- `{game}` — the game's title;
- `{rival}` — the rival's name, or for "overtaken" the member who passed them;
- `{score}` — the last fight's score;
- `{board}` — for "overtaken", the leaderboard's name in the device's language;
- `{place}` — for "overtaken", their place on it now.

A language a row has no text for is sent in English (`PushMessage::textIn`).

- **English.** Growth → Notifications, Messages edits each kind's English and
  whether it is sent at all (`SavePushMessageAction`, under the row's
  `lock_version`). A preview shows it in any installed language, with the
  placeholders filled by examples. Each kind also shows how many languages it
  is translated into.
- **Translations.** They live in Translation Center, in the Push Notifications
  section (`ProjectContentSection::PushMessages`), beside the rest of the
  project's content, with the same AI translation, Generate missing and
  "English changed". Edit source there opens the kind's card on Messages.
- **Shipped translated.** The standard texts arrive in every installed
  language (`config/push_messages.php`). They address the reader
  politely, as the rest of the site does (`lang/README.md`, "How the texts
  speak"). This is the one piece of project
  content the repository ships translated, on purpose: a push reaches people
  in their own language before anyone has opened Translation Center.
  `RepositoryProjectContentLanguageTest` holds every shipped language to the
  English text's placeholders and to the length limits.
- **How they reach a project.** The migration that makes the rows writes them
  with every language. After that, the deploy's translation backfill
  (`rateguru:translations:backfill`) takes over:
  - **A kind a later release adds** gets its row as shipped, English and every
    language. This is the one piece of content the backfill makes.
  - **A language a later release adds** reaches existing rows. The backfill
    writes a language only where the row has none, the row's English is still
    exactly the shipped one, and the repository has never lent that language
    to that field before (`lent_locales`).
  - **The project's own changes are never overwritten**, including a
    translation it removed.
  - **A release that changes a shipped text** changes it for new
    installations only, unless a migration of that release brings it to
    every row that still reads as shipped before; a project keeps its own.
- **Adding a kind once pushes are live.** The backfill writes the new kind's
  row before the release's `current` switches, and the release running then
  reads the rows as `PushKind`. A kind is therefore added in two releases:
  the first teaches every reader the kind, and the second ships its texts.
  "Live" means deployed anywhere — staging, whatever branch or commit it
  runs, counts as much as production. The kinds that shipped with web push
  itself, "overtaken" included, came with their readers in one release: when
  "overtaken" was added, neither staging nor production had ever run a build
  with web push in it, so no running reader could meet its row.

## Keys

A push service takes a message for a browser only if it is signed with the
key that browser subscribed with (VAPID, RFC 8292).

- `CreatePushKeysAction` makes the site's P-256 key pair.
- The public key, as the raw point in URL-safe Base64, is what every browser
  subscribes with.
- The private key is kept as PEM in `vapid_private_key`, encrypted with the
  application key. It is hidden from the row's array and JSON forms and read
  only by the sender.
- Once any subscription is active the keys are never made again: every
  subscription belongs to the public key it was made with.

Restoring the database without the old `APP_KEY` loses the private key.
Nothing is sent while it can't be read (`push.keys.unreadable` is logged),
and the page says so. New keys can be made then, and every subscription made
with the old ones ends (`keys_replaced`): each browser has to subscribe
again. "Subscribe this browser" drops a browser's subscription made with
other keys and makes a new one.

## Subscriptions

`push_subscriptions` keeps one row for each browser or installed app that
allowed notifications (`SavePushSubscriptionAction`).

- **The address.** `endpoint` is the push service's address for the browser.
  Its path or query is the token that reaches the device, so it is stored
  encrypted and found by `endpoint_hash`. The `auth` secret is encrypted too.
  Neither appears in a log, nor in an array or JSON form of the row.
- **Only known push services.** An address is accepted only at a host listed
  in `config/push.php` `services` (`PushServiceHosts`):
  - Google for Chrome, Opera, Samsung Internet, Brave and Edge on Android;
  - Mozilla for Firefox;
  - Apple for Safari on macOS and iOS;
  - Microsoft for Edge on Windows.

  The address must be https on port 443, with no user name, and its host must
  be a name rather than an IP. The browser's key must be a point on P-256 and
  the auth secret 16 bytes (`PushSubscriptionInput`).
- **The address alone is not enough.** When a browser subscribes again, the
  keys it sends must be the ones kept. Someone who learnt an address can
  neither swap in their own key nor tie it to their account.
- **The site's keys of now.** The page hands over the public key the browser
  subscribed with; one other than the site's own now — a page opened before
  new keys were made — is refused, and the page asks for a reload.
- **What is kept with it:**
  - the language the site was shown in;
  - the browser's time zone, any name PHP knows (old ones included, as Chrome
    still says `Asia/Calcutta`), otherwise `default_timezone`;
  - the system and browser, from the User-Agent (`PushDevice`);
  - whether it was made in an installed app.
- **Limits.** An account keeps ten active subscriptions. A device tied to it
  past that — subscribed, seen or signed in on — retires the one seen
  longest ago, never itself (`TiePushDeviceToMemberAction`, which also gives
  it the member's choices, all in one transaction). Ties, renewals, seen and
  a member's choice changes take the member's row lock first, then the
  devices', so two devices tied or brought back at once both count, the
  choices copied are the member's of now, and nothing deadlocks. A member's
  choices reach their devices a renewal could still bring back too.
- **Ending.** A subscription the push service says no longer exists, or that
  its person turned off, is kept with `gone_at` and the reason. It is never
  sent to again unless the browser subscribes anew — untied, when nobody is
  signed in, since whoever was has signed out — or, for one its push
  service ended, its worker tells a renewal it couldn't tell before (see
  "Service worker"). A sign-out unties those too, and new keys end them with
  the active ones.

Administrators subscribe their own browsers from Growth → Notifications
("Subscribe this browser").

### From the site

Guests and members subscribe from the site's own pages (`resources/js/push.js`,
in the head of the pages that offer notifications or the app and of the
Notifications page; elsewhere `app.js` brings it in for a browser with
notifications on or running as the installed app, which say every day that
they were seen and opened). `window.rgPush` asks the browser — from the click
itself, as Safari requires — subscribes with the site's key and sends the
subscription to `POST /push/subscriptions` (`PushSubscriptionController`).

- **Who.** Everyone while the mode is On, administrators while it is Test,
  nobody while it is Off.
- **The browser.** It is kept with the subscription (`visitor_hash`, its
  visitor cookie) only while it lets the site measure. Pushes about a guest's
  own plays and votes need it. With measurement off the subscription carries
  no browser. The measurement switch notes which way it went under the
  browser's hash, for five minutes — longer than php-fpm lets a request run
  — before it forgets the browser (`MeasurementSwitchNote`). Subscribing or
  saying seen — from a page's script or the Notifications page — with the
  cookies from before it, still on its way, looks at the note once it has
  written the browser down, and forgets it again: one of the two always sees
  the other. The switch (`SwitchMeasurementAction`) and each such look hold
  the browser's switch lock, so a look made before the switch went back on
  can't forget what was written after it. Each holds it for a few
  statements; one that still can't take it after waiting longer than a lock
  left behind lasts fails rather than go on unguarded — the switch before the
  browser's cookies change. An app open is said recorded only once it is
  there: one the switch forgot by being turned off and on meanwhile is told
  again. The installed app's opens and its
  hand-over codes are guarded the same way. An account's opens are not
  forgotten with a browser's measurement, so one told with the cookies from
  before the switch is the same as one told a moment before it. On a turn of the switch the page says seen again, and trusts
  no answer to one sent before. Subscribing gives a browser without a
  visitor cookie its cookie; the daily seen never does.
- **Seen.** A subscribed browser says it was seen once a day, again when the
  site is shown to it in another language, and in every new session of the
  site's — a new CSRF token, kept in the browser only as a short fingerprint
  — so a session always knows the browser's subscription and a sign-out
  unties it (`POST /push/subscriptions/seen`). The answer says whether the
  subscription was found — still at that address, under its lock; the page
  remembers having said it only then, so a renewal still on its way is said
  again on the next page. A browser that
  can't store what it said says it on every page, one at a time. This brings its language, account,
  browser, time zone and app flag up to date, and its `last_seen_at`, which
  "come back" pushes are timed by.
- **Off.** `DELETE /push/subscriptions` turns notifications off on the device.
- **Proof.** Both calls name the subscription by its address *and* its auth
  secret (`PushSubscription::identified`); knowing an address alone does
  nothing.
- **Routes.** All three sit outside the guest-viewing check and are limited
  per address (`push-subscription`).
- **Accounts.** A browser's subscriptions follow who is signed in on it
  (`LinkPushSubscriptionsOnSignIn`). On sign-up and sign-in they are tied to
  the account, and on sign-out untied, so a shared computer stops getting its
  last person's pushes.

### The Notifications page

`/notifications` (`NotificationSettingsPage`) is open to guests and outside the
guest-viewing check: notifications can always be turned off — while the mode
is Off, or Test for someone who isn't an administrator, nobody new subscribes
there, but a device that has notifications on still chooses, rests or turns
them off. The sidebar links to it for a guest, wherever notifications are
offered (`PushSetting::offeredTo`, read from the cache, so a page costs no
query).

A member has the same choices where they edit their profile
(`/profile#notifications`), under what their bell tells
(`docs/architecture/notifications.md`, "Choices"); no menu has an entry of its
own. While pushes are not offered, nothing of this device is shown there
unless it has them on.

The browser says which subscription is its own, and the page shows that
device's choices:

- the kinds it gets, among those an administrator left on — leaderboards
  only for a member while Engagement is on;
- Pause for 7 days;
- Turn off on this device.

The browser's own state comes first: a browser that can't receive
notifications, an iPhone outside its Home Screen app, notifications blocked,
or off, with Turn on notifications.

A guest's choices are the device's (`kinds_off`, `paused_until`). A member's
follow them to every device they are signed in on, all but turning one device
off.

## Asking

The site asks a person to turn notifications on with a window of its own
(`layouts/partials/push-ask.blade.php`, logic in `resources/js/push.js`).
It asks only at a good moment, never on a page's load, and the browser's
question comes only after "Notify me".

The moments (`PushAskMoment`):

- **Result** — a game's result appears on the page
  (`data-testid="game-step-full_result"`);
- **Duel** — a duel is won (`data-duel-phase="won|champion"`);
- **Votes** — the 5th vote of a session, in the feed or on a post
  (`post-voted`). The 3rd already opens the window about a guest's waiting
  votes, so this asks later;
- **Visit** — a visit on another day than the browser's first, away from a
  game's screens.

A result or a duel won counts only when it appears on the page, not when the
page came with it — a reload, a return from sign-up. The card locked behind
sign-up is no moment either: the sign-up is what is asked there.

**Never:**
- twice on one page;
- the day after it was shown and left alone;
- in the days after "Not now" (`ask_again_days`, 14 by default);
- to a browser that answered the browser's own question either way;
- to one already subscribed.

An administrator chooses the moments and the quiet days in Growth →
Notifications, Asking (`SavePushAskingAction`). The window draws only where
notifications are offered, from the cache (`PushSetting::askingFor`), so a
page that doesn't ask costs nothing.

The window has four texts (`lang/*/push.php`, `push.ask.*`), part of the
site's interface and shipped translated with the code:

- a game's (result, duel);
- the feed's (votes);
- the general one (visit);
- an iPhone's or iPad's outside the Home Screen app, where "Show me how" lists
  the two steps instead of asking.

The window is not modal: it takes no focus, is announced to screen readers,
closes with Escape, and sits above the cookie notice and an open post's panel.

What became of each ask is counted in `push_asks` by offer — this window's,
or the offer to install the site (see "Installing the app") — moment, step
and device, with nothing about who (`RecordPushAskAction`, `POST /push/asks`,
limited apart from the subscriptions and refused where the site doesn't make
that offer):

1. **Shown**, then Notify me, Not now or Show me how.
2. After Notify me, what the browser answered: **Allowed**, **Blocked** or
   **No answer**. No answer means its question closed, or was never shown
   at all — Chrome's quiet mode is one cause. A subscription that fails
   after Allow is still Allowed: the answer is the browser's.

## Installing the app

Installed, the site opens on its own, in a window without the browser's
address bar — from a phone's Home Screen, a computer's apps or a Mac's Dock.
On an iPhone or iPad that is the only way to get notifications, and an
installed app keeps a notification permission Chrome might take back from a
site in a tab.

**The manifest** (`SiteManifestController`) names the app `id` and `scope`
`/` and starts it on the feed with `source=app`. It is never cached, and the
page asks for it with its credentials, so an address behind a password
installs too. It is served without a session (`routes/manifest.php`): asked
for after every page, it would otherwise pass for the page the person was
last on, where a form's errors lead back to.

**The offer** (`layouts/partials/app-install.blade.php`, `rgAppInstall` in
`resources/js/push.js`) comes at the asking window's good moments, and only
one of the two shows on a page — the asking window first. It is offered:

- only where an administrator turned it on — Off, Test (administrators'
  devices) or On — and on the kinds of device chosen: Android, iPhone and
  iPad, computers (Growth → Notifications, Asking; `SaveAppInstallingAction`,
  `PushSetting::installingFor`, read from the same cache as the asking
  window), and with at least one moment chosen: without one the offer could
  never show, and Chrome's own Install is left alone;
- never in the app itself, never to someone who has it, never in the quiet
  days after Not now, nor the day after it was shown and left;
- on an iPhone the asking window already asks about, never: it asks to add
  the site there itself.

What it shows depends on the browser. Chrome and Edge have their own
Install: where the page offers it, the site keeps it from
`beforeinstallprompt` and opens it from the offer's Install; elsewhere the
browser shows its own as it likes. Safari on an iPhone or iPad shows how to
add the site to the Home Screen, and Safari 26 or later on a Mac — Sonoma or
later, which Add to Dock needs — how to add it to the Dock. A
browser with none of these is never offered. Its steps are counted in
`push_asks` with the asking window's: shown, Install, Not now, Show me how,
then installed or cancelled.

**Who has it.** The installed app says once a day that it opened
(`POST /app/opens`, `RecordAppOpenAction`) and on which kind of device, as
its script tells it — the server can't, an iPad reading as a Mac. That
writes one row in `app_opens` per person per day per kind of device — the
account's, under its lock so an account being deleted gets none, else the
browser's — and nothing for a browser that doesn't let the site measure,
the account's included. One sent with the cookies from before the browser
turned measurement off leaves nothing: the browser's is forgotten again
under the switch's lock, and the account's — which the switch leaves alone —
is written only under that lock, after a look at the switch's note. A
browser with no visitor token has no note: a member's report already on its
way as such a browser turns measurement off still writes the day's open. The
answer says whether the site has the day's open and whether the browser
lets it measure: the script keeps the day only once the site has it, and
tells it again on the next page, or, with measurement off, once it is turned
back on. Any turn of the switch starts the day over, and an answer to a
report sent before it is not trusted. A person with an open on this kind of
device in the last 90 days has the app here (`AppInstallQuery`, `GET /app/installed`): an app
on a computer is no app on a phone. The offer asks before it shows, and stays
quiet for the quiet days when the answer is yes. The opens also count how
much the app is used.

**The hand-over.** An iPhone's Home Screen app starts with cookies of its
own: without help it would be a new browser, its games and waiting votes
left in Safari. So while Safari shows how to add the site, the page asks for
a hand-over code (`POST /app/handover`, `IssueAppHandoverAction`):

- the code is 128 random bits; `app_handovers` keeps only its hash, with what
  it carries encrypted;
- it carries the browser's own visitor token, its measurement and cookie
  notice choices and its language — never the session or a sign-in;
- it lives 30 minutes and is taken once;
- it is made only for a browser on an Apple device, and remembers the kind —
  a phone, or a tablet: an iPad's Safari calls itself a Mac, and its Home
  Screen app may say either;
- a change of the browser's measurement switch takes it back, since the
  choice it carries is no longer the browser's (`RevokeAppHandoverAction`):
  every code carrying the browser's visitor token — `app_handovers` knows it
  by the token's hash — and every code the session asked for. A code made
  after the switch, by a request that read the cookies from before it, reads
  the switch's note (see "Subscriptions") and goes if it carries the other
  choice. The page asks for the code before it records the step, since a
  request beside it would save the session without it. A code with no
  visitor token links the app to nothing in Safari; at worst its app starts
  with the choices of a moment before.
- the cookie notice is carried as it was when the code was made: seen after
  that, it shows once more in the app.

The session keeps its codes for their half hour, so every page the browser
draws meanwhile names the manifest with the latest, and the page that asked swaps its own
link at once; the manifest puts the code in the app's start address. On the
app's first start, the start address draws a page (`ReceiveAppHandover`)
that hands the code in (`POST /app/handover/take`,
`RedeemAppHandoverAction`) only when it runs as the installed app —
`navigator.standalone`, or the standalone display mode. A browser tab goes
on to the same address without it. Handed in, the code sets those cookies
and the app goes on to its start address. A code is taken only:

- on the start address (`source=app`), from the site's own page;
- when that page runs as the installed app;
- in a browser with no visitor token of its own;
- on a start the browser made by itself — `Sec-Fetch-Site` none, or not sent;
- on the kind of Apple device it was made on.

The code is a bearer secret for its half hour: it is never shown — it lives
in the manifest's link, and the app's start address is left at once — so
passing it on takes reading the page's source. A site can't plant it, nor
can a link passed on — it opens in a browser tab, which hands nothing in —
nor a browser that has a token of its own, a computer or another kind of
phone; another iPhone's Home Screen app it was deliberately started with,
within the half hour, could. What it gives is a guest's place, never a sign-in. A code that is
spent, out of time, unknown or for another kind of device only goes on
without it; signing in brings an account along anyway. Measurement off on
either side — in Safari, or in the app before it held a token — gives the
token for the app's session alone. Whether Safari reads the swapped manifest is for a
real iPhone to show.

## The daily push

`push:plan` runs every ten minutes (`PlanDailyPushesAction`) and queues each
person's push for the day.

- **A person** is an account (`u:{id}`), else a browser (`b:{visitor_hash}`),
  else a device that is neither (`s:{id}`). Their devices are their active
  subscriptions.
- **The slot.** Their slot is 19:00 (`config/push.php` `send_at`) in the time
  zone of their device seen last. It is open from an hour before until two
  after (`DailySlot`), so a scheduler that was down at 19:00 still sends in
  the evening, never in the night. The push is due at the hour, or at once
  when the slot opened late; it expires four hours after the hour, however
  late it was queued.
- **Who.** A guest's devices, and a member's while the account is in good
  standing: a limited, banned or closed account gets no pushes.
- **One a day.** A person whose devices had a push on that day of theirs, or
  one due within the last 18 hours, gets none. The 18 hours cover someone
  who moves across time zones. The database keeps it too: a device has one
  daily push a day (`subscription_id`, `local_day` unique), so overlapping
  runs queue nothing twice.
- **History is the devices'.** What a person was sent is what their devices
  were sent, so a device that moves from a guest to an account, or back,
  brings it along. A push that reached nobody — cancelled, dropped, failed —
  doesn't count. One that ended before it was ever tried gives its day back
  to the next one planned that evening; one that was tried keeps it, so a
  push the service refused is never sent again that evening.
  Pushes are inserted a thousand at a time, inside every database's limit on
  a statement's parameters.
- **What goes** (`DailyPushChooser`): the first kind due, in priority order,
  among the kinds an administrator left on that at least one device still
  wants. A device stops wanting a kind when the kind is turned off, while it
  rests, and after five pushes in a row left unopened, so the browser never
  takes the permission back. A visit to the site starts that run again.
  - **Overtaken** — a member someone passed on a leaderboard
    (`OvertakesQuery::since`), while Engagement is on the site. It counts a
    pass made since the start of their yesterday that they weren't told of:
    the latest one, by whoever and on whichever board. A pass is told once,
    by its board, its passer and its day (the push's subject), so a rival who
    passes again another day is news again.
    - **What they were told** is read by the account (`DailyPushFactsQuery::told`),
      on any device, a replaced one too, never by a device another account
      shares.
    - **No pass is lost.** Passes are read from fifteen minutes before the
      last one was planned. A pass made in the hour between the planning and
      the push, or written by the boards' hourly count while that planning
      ran, is told the next evening.
    - **Only passes that still hold** are counted: a member who won their
      place back is told nothing.
    - **Its link** opens the board's page.
  - **New duel** — a "Tell players" campaign that may tell them is running
    (see "Duel pushes").
  - **Rematch** — a fight they lost the day before, its rival still there to
    beat (see "Duel pushes").
  - **Votes waiting** — a guest's (or an unconfirmed account's) votes still
    wait for an account, on posts anyone can see. It goes once the newest
    vote is a day old, and only if they haven't been told since it was cast;
    never while guest votes are switched off.
  - **Come back** — not seen for 3 days, then once more at 7 and at least 4
    days after the first, then never; nobody away 30 days or more is asked.
    Each evening counts once, however many of the person's devices it went
    to: pushes due within twelve hours of each other are one evening's.
    Seen means on any of their devices, or — a member — in their account.
  - **Top posts** — every day it is switched on, which it isn't by
    default.
- **Fan-out.** The chosen kind is queued for each device that wants it, in
  that device's language.
- **Checked again at the hour** (`SendQueuedPushesAction`). A push is
  cancelled if an administrator switched its kind off — or, for "votes
  waiting", guest votes, and for "overtaken", Engagement, or the pass no
  longer holding — its board archived or in a new period, the passer no
  longer ahead or ranked, the device no longer its member's
  (`OvertakesQuery::standing`), whose texts are written again then with the
  member's place as it stands — if its person's account is no longer in good
  standing, if they turned the kind off or rest, if their unopened run reached
  five, or — for "come back" — if they came back since it was queued: on the
  device it is for, on any other of their devices, or in their account.

## Duel pushes

Two of the daily push's kinds are about a game's Duel
(`DuelPushFactsQuery`). A person's attempts are their account's and their
browsers' — the same browser hash the games keep.

**New duel.** A game's Versions tab offers "Tell players about a new duel"
(`TellPlayersAboutDuelAction`, gate `manage-push-notifications`) for the
game's newest active version in traffic:

- only when its Duel brings a rival players weren't told about
  (`NewDuelRivals`): a persona new to the ladder, or one fought on rounds of
  posts it wasn't fought on before — a round counts by its pictures, so a
  post swapped into a round makes it new and a round renumbered with the same
  pictures doesn't. "Before" is the last version told about,
  or — nothing told yet — the game's first version, so a quick fix published
  over an untold version still tells about its rival;
- only to the audiences — guests, members — the version holds all the
  traffic of, in their period and in every split a traffic source has of
  them: anyone else might be given another version;
- for an audience the administrator picks: those who lost a fight in the
  game, those who played it, or everyone with notifications on;
- once a version (`push_campaigns.version_id` unique), and only while
  notifications and the New duel push are on — the action checks all of it
  itself. A campaign runs three days; one on a newer version ends the one
  before. The tab shows the running one, and offers a newer version's rival
  over it, saying that telling about it ends the running one.

While a campaign runs, each person in its audience is told once, at their
evening slot — on whichever of their devices, one removed since too — unless they already played its version or a later one, or met
its rival on its set — and only while the version is active and still holds
all the traffic of the person's audience: a version rolled back from an
audience tells it nothing more. The push is in their language: `{game}` translated,
`{rival}` the rival's handle. It opens the game: the duel is a step of it,
and a newcomer starts at the beginning.

**Rematch.** The evening after someone lost a fight, they are offered a
rematch when:

- that fight is still the last of their latest attempt of the game — the
  latest across their account and their browsers;
- the attempt stands on the Duel;
- the game is live and the version not archived;
- the rival has rematches left (`DuelLadderState`).

Each loss is offered once (`subject` `rematch:{fight}`), so a rematch lost
again is offered again while the rival has rematches left. `{rival}` and
`{score}` are filled in. A loss played as a guest goes only to the devices of
that browser, the one place its link resumes it; a member's, to all their
devices.

Both are checked again at the hour, for the person as their device is now:
a guest who signed in on it since is a member, with their account's games. A
campaign that ended, its game paused, its version archived or no longer given
all of the person's audience, its version or rival met by the person
meanwhile, or the campaign told to that person on another evening already,
cancels a new-duel push; a rematch played or no longer on offer —
the game no longer live, the version archived — or the game started again
since, cancels a rematch push.

The push opens a signed link (`GET /push/rematch/{attempt}`, `push.rematch`,
seven days). It resumes the lost attempt only while the rematch is still on
offer — the loss still the attempt's last fight, the rival left with
rematches — and only in the browser it belongs to: the guest's by their visitor cookie,
or the signed-in member's. A member's attempt in a signed-out browser goes
through sign-in first, back to the link. The session then remembers the
attempt, and may resume it for an hour however long ago it was played
(`GameSessionAttempts::grantResume`) — ahead of a newer attempt, unless that
one was started after the link was followed; of two such links, the one
followed last. Anyone else's browser, and a link out of time, reach the game
as any visit does — their own game still going goes on, the lost attempt
isn't let back in: the controller checks the signature itself, as the push
that opens it outlives the link, so a late tap still reaches the game rather
than an error.

## Sending

`push_deliveries` is the outbox: one push for one subscription. Its title,
text and the site's own path it opens are fixed in the subscription's
language when it is queued.

`push:send` runs every minute, in a process of its own rather than on the one
queue worker. For up to 45 seconds it calls `SendQueuedPushesAction` batch
after batch:

1. **Claim.** A batch of due pushes is claimed under a lock and each row is
   checked again:
   - a push past `expires_at` is dropped as Out of time, never sent late;
   - one whose subscription is gone is marked so;
   - one the Test mode keeps from someone is cancelled;
   - the rest are marked as being sent.

   A claim not written back within two minutes is taken up again, so
   delivery is at least once.
2. **Encrypt.** The text goes to the browser as RFC 8291 says, in the
   aes128gcm coding of RFC 8188 (`WebPushEncryption`). A one-off key pair and
   salt are used for every message, so the push service sees only
   ciphertext. The RFC's own example is checked byte for byte in the tests.
3. **Sign.** One VAPID token per push service per batch (`VapidToken`, ES256
   with `firebase/php-jwt`). It is good for 12 hours and names the mail
   sender as the contact.
4. **Send** (`PushDeliverer`), as safely as a postback goes out:
   - only to a known push service, https on 443;
   - to a host whose DNS answers are all public, looked up once per host for
     the run (`UrlImportValidator` under `OutboundUrlPolicy::push()`), every
     push to it pinned to the same IP. A name that can't be looked up is
     tried again like a timeout, so a resolver hiccup never fails a push;
   - on a connection pinned to the IP checked, with no redirect and no proxy;
   - 3 seconds to connect and 8 in all, fifty at a time, never inside a
     transaction.

   The headers say:
   - `TTL`: what is left of the push's time in whole seconds, at most four
     hours, so a push meant for the evening never reaches a phone in the
     night;
   - `Urgency: normal`;
   - `Topic`: the kind, so a newer push of a kind replaces an older one still
     waiting at the service.
5. **Answer.** What the push service said is written back only if the claim
   still stands:
   - **2xx:** Sent — also for a push ended while it was out, by a renewal
     or by a claim after its own went stale: what reached the phone stays in
     its history.
   - **404 or 410:** the subscription is no more; the push and the
     subscription are marked gone.
   - **429, a 5xx, a timeout or a broken connection:** tried again after 1, 5
     and 15 minutes, or after what `Retry-After` asks if that is longer. It
     stops at four tries, or sooner when the next try would come too late.
   - **Anything else:** Failed.

   Every try is logged as `push.delivery.attempt` with its id, outcome and
   status, never with an address.

What a push carries for the service worker (`PushPayload`) is JSON of at
most 3,800 bytes, inside the 3,993 a 4,096-byte body leaves
(`WebPushEncryption::MAX_PLAINTEXT`):

- the title and text;
- `lang` and `dir`, for languages written right to left;
- the tag;
- two signed addresses of the site's own.

A text too long for the record is cut; the addresses never are.

An administrator's test (`SendPushTestAction`) queues a push for each of
their own active devices and sends it through the same steps at once,
whatever the mode. It allows five a minute.

## Service worker

`public/sw.js` is served by nginx as a plain file, outside the asset build,
so it is never cached forever. Its scope is the whole site.

- **No fetch handler and no cache.** Every page, Livewire request and asset
  goes to the network exactly as it would without it.
- **A push always shows a notification.** If its data can't be read it shows
  a generic title, because Safari takes the permission back from a site whose
  pushes show nothing. Only then does it say "shown".
- **Opening a push** goes through the push's own open address.
- **A subscription the browser replaced on its own** (`pushsubscriptionchange`,
  a push service renewing it) is told to `POST /push/subscriptions/renew`
  (`routes/push.php`, no session or CSRF token — a worker has neither). The old
  subscription's address and auth secret stand for both.
  - The device keeps its row with the new address and keys: its id — what a
    session remembers — account, choices, and pushes queued or being sent
    stay. A push that was on its way to the old address and finds it gone is
    tried again at the new one; the old address ends a subscription only
    while the subscription still has it.
  - When the page had already subscribed the new address with the same keys,
    that row is the device: it takes the old one's choices and every push —
    queued, being sent or sent; never onto another member's row, where a
    member's pushes stay with their account, and the ones queued or being
    sent end as gone there and then. A day both rows have a push for keeps
    the one further on its way — gone out, over going, over one tried
    before, queued again or ended; that over queued; queued over one that
    ended before it was ever tried; the new row's when they are even — and
    the other gives up the day: ended if it was still queued or going, else
    kept for the device's history. One ended while being sent is never
    queued again, but if its push service then says it took it, it is
    written down as sent. Then every push moves, so one still being sent is
    tried again at the new address. A push the planner queues for the new
    row meanwhile meets the move at the one-a-day index; on PostgreSQL one
    of the two may be stopped, and the renewal is tried again — and the old
    one ends as replaced, pointing at it (`replaced_by_id`), so a session
    that remembers the old one finds the new one on sign-in and sign-out.
    The link holds only while that renewal is what ended the row: a row
    brought back into use loses it.
  - Opening a push resets the unopened run of the row its device has now, in
    the same transaction: the push's row, or — when a renewal ended it — the
    row that replaced it, however many renewals on and never in a circle,
    each locked after the one before. A push still moving after three tries
    is reset right after. Sign-in and sign-out follow the same links from
    every row the session remembers, and tying a device to a member follows
    them under its locks, so a renewal at the moment of signing in ties the
    row that took the old one's place.
  - An address known by other keys is never taken over.
  - Until the site answers, each renewal is kept in the worker's cache, in
    order, and told again — on the next push, when a new version of the
    worker takes over, and when a page asks it to with its seen — one run at
    a time. Told in order, a renewal the site already took changes nothing
    and the next goes on from it, so the site ends at the browser's newest
    address even when an earlier answer was lost. A network error, 429 or a
    server error is tried again; any other answer settles that renewal.
  - A renewal still being told when its push service already said the old
    address was gone is taken all the same, and the subscription works again
    (`PushSubscription::renewable`); one its person turned off, or made with
    keys since replaced, never.
  - A push's answer is decided under the subscription's lock, taken before
    the push's, as a renewal takes them: a Gone from an address renewed
    meanwhile is tried again at the new one.
  - Two reports of the same renewal at once take turns: the second finds the
    row renewed and changes nothing. One whose rows kept changing under it
    — their member tied elsewhere three times over — writes nothing and
    answers 503 with Retry-After, so the worker keeps it.
  - The page's row keeps choices of its own — a member's, or ones made there,
    all on again included (`choices_set_at`) — and takes the old one's
    otherwise.

## Receipts

- **Shown.** `POST /push/receipts/{delivery}/shown` (`routes/push.php`) is
  signed with the push's own address and limited per address
  (`push-receipt`).
  - It is outside the web middleware: no session, no cookie, no CSRF token.
  - It is not counted as a visit, because a push arriving is not its person
    coming back.
  - The worker sends it once the notification is up, with same-origin
    credentials only so that Basic Auth on staging lets it in; no cookie is
    read there. The first receipt counts, and a repeat changes nothing.
- **Opened.** `GET /push/open/{delivery}` is signed and good for 30 days
  after the push's time. It sits in the web middleware but outside the
  guest-viewing check, so a push always opens.
  - It counts the open, and an open counts as shown too, since iOS often
    doesn't say.
  - It ends the subscription's run of pushes left unopened.
  - It keeps in the session (`push.opened`) which push brought its person, so
    what they do next can be credited to it.
  - It then leads on to the push's path, only ever a path of this site.

## Statistics

**Their own channels.** A visit a notification opened, or the installed app
started, is a channel of its own in Traffic and Analytics
(`TrafficChannel::Push`, `TrafficChannel::App`; sources `push` —
Notifications — and `app` — Installed app — in `AnalyticsSource`), never
Direct:

- **Push.** Opening a push leaves a mark in the session (`push.opened`, with
  the push's kind). The first site page within two minutes takes it once
  (`CaptureTrafficArrival`), its origin the kind.
- **App.** The installed app starts on the feed with `source=app`. Like
  campaign tags, the address says so of itself: a link could claim it, and
  only the feed reads it. Started again within a session, it continues that
  session, as a bookmark would.

The mark is spent only on a page: a redirect on the way — the guest-viewing
check, a sign-in — keeps it for the page after, and a member sent to sign in
by a rematch link has ten minutes more.

So what people did after a notification or the app — played, voted, signed
up — is read in Analytics like any source's.

**Growth → Notifications → Stats** (`PushStatsQuery`) counts over 7, 30 or
90 days (`?days=`):

- **Subscribed now** — devices with notifications on: members' and guests',
  in the installed app, by device and by language;
- **the asking window and the install offer** — each step by moment, with
  the share of those shown who said yes (the main button, or Show me how),
  the share of Notify me or Install the browser then allowed or installed,
  and, for notifications, the share of Notify me the browser never answered;
- **pushes** by kind — sent, shown, opened, opened of sent, waiting, and
  those that didn't go;
- **the installed app** — the people who opened it and the days they did,
  by kind of device.

Grouped counts, a handful of queries whatever the numbers, read only on that
tab.

## Privacy and accounts

- **Sentry and Nightwatch.** An outgoing request to a push service is
  recorded by its host alone (`PushServiceHosts::redacted`, used by both
  `SentryPrivacy` and `NightwatchPrivacy`).
- **Deleting an account** (`AnonymizeUserAccountAction`) deletes its
  subscriptions, the pushes they were sent and the installed app's opens
  under the account. A guest subscription made in the same browser is kept,
  its browser dropped; the app's opens in that browser are re-hashed with
  every other table's (`ForgetAccountBrowsersAction`).
- **Measurement turned off** drops the browser from its subscriptions and
  deletes the app's opens in it (`ForgetPushBrowserAction`).
- **Hand-over codes** stay out of Sentry and Nightwatch: neither records a
  request's query or body. The web server's access log keeps every
  address with its query, a code's too; one found there is spent or out of
  time within its half hour, and gives a guest's place at most.
- **Purging an unconfirmed account** (`PurgeUnconfirmedAccountAction`) keeps
  a subscription as the browser it is and drops only its tie to the account.

## Retention

`push:purge` runs daily (`PurgePushRecordsAction`). It deletes the counts of
asks (`push_asks`), the pushes sent (`push_deliveries`) and the app's daily
opens (`app_opens`) after 400 days, a subscription 400 days after it ended,
and hand-over codes (`app_handovers`) a day after they ran out. Stats and the
daily push read far less than that. The privacy policy states these periods.
