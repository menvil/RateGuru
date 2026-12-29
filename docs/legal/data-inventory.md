# Data inventory

What RateGuru collects, where it keeps it, why, for how long and who else
receives it — read from the code and configuration, as the source the Privacy
Policy, the Cookie Policy and the cookie notice are written from. Keep it in
step with the code: a change that adds, keeps longer or sends out personal
data updates this page and, where the pages say otherwise, the pages.

Production `.env` values are not in the repository; where behaviour depends on
one, the line says so.

## Switches that decide what is collected

| Switch | Default | Where |
|---|---|---|
| Record visits (`traffic_settings.capture_enabled`) | off | `database/migrations/2026_11_17_100400_create_traffic_price_sets_and_settings_tables.php` |
| Record site visits (`site_capture_enabled`) | off | `database/migrations/2026_11_18_100400_add_site_capture_enabled_to_traffic_settings_table.php` |
| Send postbacks (`postbacks_enabled`) | off | as Record visits |
| Record what visitors see and do (`presence_enabled`) | off | `database/migrations/2026_11_28_100200_add_presence_to_traffic_visits_and_settings.php` |
| Games (`feature_flags.allow_games`) | off | `app/Support/Settings/ProjectSettingsManager.php` |
| Notifications (`push_settings.mode`) | off | `database/migrations/2026_12_10_120000_create_push_tables.php` |
| Offer to install the app (`push_settings.install_mode`) | off | `database/migrations/2026_12_12_150000_add_installing_to_push_settings_and_create_app_tables.php` |
| Keep IP addresses (`feature_flags.keep_ip_addresses`) | off | as Games |
| Registration screening (`registration.screening_mode`) | `report` | `config/registration.php` |
| Cloudflare Turnstile | on with both keys set | `config/services.php` |
| Sentry | on with `SENTRY_DSN` | `config/sentry.php` |
| OpenAI language checks | on once the Translation OpenAI key is set | `app/Support/Languages/LanguageRankingSettings.php` |
| Content Studio OpenAI | off | `config/content_studio.php` |

## Accounts

- **Account** (`users`, `app/Models/User.php`): name, display name, username,
  email (and, for Gmail, the mailbox without dots and +tags), password hash
  (bcrypt), remember token, verification dates, role, status, trust level,
  locale (the page's language at sign-up), theme, Sizes and units country (the
  regional rating scales they see, or "auto"), notification and rating
  activity choices, bio, website, avatar, last seen and previous visit, and
  the time zone the member's browser names (sent by the page only when it
  differs from the one kept; Engagement counts the member's days in it). Kept
  while the account is; anonymised on deletion. Public: username, display
  name, avatar, bio, website, published posts, follow counts; votes and rating
  activity are private unless the member makes them public, saved posts always
  private (`docs/profile/profile-privacy-rules.md`).
- **Google and Facebook sign-in** (`app/Enums/SocialProvider.php`,
  `app/Support/Auth/SocialIdentityNormalizer.php`): Google `openid profile
  email`, Facebook `email` (name and email). Kept: provider, provider user ID
  and email, whether the provider vouched for it; no tokens, avatar or raw
  profile. Until unlinked or the account is deleted.
- **Google's own sign-in button and card** (`google_one_tap`, off by default;
  `resources/js/google-sign-in.js`, `app/Support/Auth/GoogleIdTokenVerifier.php`):
  while on, Google's script (`accounts.google.com/gsi/client`) loads on a page
  only once a Google sign-in button is on screen for a guest — the sign-in
  dialog and pages, a game's sign-up — or a game's lock offers Google's card.
  Google then sees the page was opened (its address, the browser, the
  network address) and shows the visitor their own Google account's name,
  email address and picture, to them alone. Signing in hands the site an ID
  token with the Google account's ID, name, email address, whether it is
  verified and the Workspace domain; it is checked and read as the sign-in
  round trip's profile is, and kept as that is. The token itself is not kept.
- **Verification and password reset** (`config/auth.php`): signed links valid
  a day; reset tokens hashed, valid 60 minutes, cleared once expired
  (`auth:clear-resets`, daily) and deleted on anonymisation.
- **Unconfirmed accounts** (`app/Actions/Users/PurgeUnconfirmedAccountAction.php`):
  an account that never confirmed an address and has no Google or Facebook
  identity is purged after 7 days with its posts, comments, votes, reports,
  game plays and attribution, then anonymised.
- **Deleting an account** (`app/Actions/Profile/AnonymizeUserAccountAction.php`,
  `docs/architecture/user-lifecycle.md`): name, username and email replaced;
  profile, preferences, verification, places, time zone and IPs emptied; password
  replaced; follows, saves, social accounts, browsers, notifications, sessions,
  Engagement facts and reset tokens deleted; the avatar's files purged after 7 days. Kept and
  shown as "Deleted user": posts, comments, votes, reports, post media, game
  plays (with their user), attribution (browser hash emptied), activity days
  (400 days), moderation logs. The hash of each browser only this account
  was known by is replaced everywhere it is kept — games, visits, Analytics —
  with a new random one, so the visitor cookie left in that browser no longer
  leads to the account's history; counts are unchanged. A browser another
  living account is known by too (a shared computer) keeps its hash, so that
  account keeps its own history; it is replaced once the last such account is
  deleted.
- **No self-service data export** exists.
- **Sign-up and last visit place** (`app/Actions/Users/RecordMemberPlaceAction.php`,
  `app/Support/Privacy/IpAddressHash.php`): country and city from the local IP
  database and an HMAC-SHA256 of the address under the application key, at
  sign-up and at each new visit (the latest only); the raw address only while
  Keep IP addresses is on — switching it off empties every one. To find fake
  and duplicate accounts; admins only.
- **Personas** (`docs/architecture/studio-personas.md`): accounts the operators
  run, with `@persona.invalid` addresses; nothing on the site tells them from
  members.

## Content

- **Posts** (`posts`): author, title, description, source URL, category, tags,
  ratings, language, content rating. Public once published. An author's
  delete is purged after 21 days (`config/posts.php`); posts a moderator hid
  are kept. Kept when the account is deleted.
- **Media** (`media_assets`, `config/media.php`): owner, original filename,
  type, size, dimensions, checksum, import URL. Images are re-encoded and
  videos transcoded without metadata — EXIF and GPS removed
  (`docs/architecture/media.md`). Video originals deleted 7 days after
  processing; released files 7 days after release, those of a post its author
  deleted with the post, after 21.
- **Link imports** (`config/import.php`): the server fetches the URL a member
  pastes; the URL is kept with the post.
- **Comments, votes, ratings, saves, follows**: comments public, an author's
  delete purged after 21 days; votes and ratings kept (private unless made
  public); saves and follows deleted with the account.
- **Notifications**: kept until the account is deleted — no purge.
- **Reports** (reason and free-text message) and **moderation logs**: kept
  indefinitely, staff only. No dedicated DMCA flow: copyright is a report
  reason. Once a moderator hides or rejects a post, or its author deletes it, its
  picture is queued to leave the public disk as the decision commits
  (`MediaLifecycleService::withdraw()`), kept privately — moderators still see
  it — until the post is restored or purged. Its public address answers until
  that job runs, while a video is still being processed, while another post
  still shows the picture, or, should the move fail, until the daily
  `media:withdraw-removed` moves it. Apart from that, a browser that already
  saved the picture may show it from its own cache for up to a week.
- **Contact form** (`app/Actions/Contact/SendContactMessageAction.php`): name,
  email, subject and message mailed to the admins; not stored in a table, but
  held in the queue and, should delivery fail, in `failed_jobs` — pruned after
  30 days (`queue:prune-failed`, daily).

## Visits, games and tracking

- **`rg_game_visitor`** (`config/games.php`): a random token in an encrypted,
  HttpOnly, SameSite=Lax first-party cookie for a year; only its SHA-256 is
  stored. Set on a game page or a game share link while Games is on —
  whatever the traffic switches say — and, while Record visits is on, on a
  paid click, a game arrival, signing up or in, and, with Record site visits,
  on the site's own pages. It links visits, game plays and, once the browser
  signs in, the account (`account_browsers`). A visitor who turns
  measurement off on the Cookies page keeps it for the session alone — the
  one they hold is given back with no expiry at once — and the site's own
  pages record no visit of theirs; a paid click and a game's plays still
  count (`App\Support\Privacy\MeasurementChoice`).
- **Visits** (`traffic_visits`, 400 days; `config/traffic.php`): channel,
  source, campaign, site, zone, creative, referring host, a hash of the
  network's click ID, the browser hash, device, country, region, city,
  network (ASN), game and version, bot signs, each step's time, sign-up steps
  (never form values), UTM tags, counts of votes, comments and posts, spend
  and worth, and what the landing page measured (seen, used, measured, its
  signs). No user ID, no IP address.
- **Visit details** (`traffic_visit_details`, 90 days): the network's click ID,
  up to 20 other query parameters, landing path, referring host, the IP's
  HMAC, OS and browser family (not the User-Agent), first language, and the
  landing page's facts.
- **What a landing page measures** (`resources/js/traffic.js`,
  `app/Support/Traffic/Capture/PresenceFacts.php`; only with Record what
  visitors see and do): whether and how long the page was on screen, its load
  time, the first genuine input and how many, scripted or hidden input,
  WebDriver, automation marks, a frame, BotD's verdict (bundled, calls no
  one), the graphics class (never the renderer), time zone, first two
  languages, `navigator.platform`, screen and window sizes, pixel ratio,
  touch points, cores, memory, plugin count; and how fast the page came — its
  first byte and paints, what its largest paint was and the host of its file,
  that file's timings, and its slowest response to input, with the tag and
  `data-testid` of the element it was on (never its text). Nothing stored in
  the browser. To tell people from bots, and to see how fast the site is for
  its visitors.
- **Other tracking tables**: posts a browser opened, and when a guest's vote
  on each was cast (90 days); the times a visitor who came by an ad was
  on the site while the ad's click held their browser, each from when to when
  (with the visit, 400 days); postbacks
  (90 days); account attribution and account browsers (no purge; the hash
  emptied, the browsers deleted, with the account); member activity days
  (400 days, members only); Analytics' own copies (`docs/architecture/analytics.md`,
  "Data kept"). Every Journeys lookup by an admin is logged.
- **Games** (`config/games.php`): assignments, attempts, answers — no purge;
  events 400 days; emails left in a game 365 days, with the consent wording
  shown — nothing is ever sent to them. A member's result page shows their
  username.
- **Engagement facts** (`engagement_facts`, `docs/architecture/engagement.md`):
  each thing a member did, or that happened to them, that Engagement counts —
  the kind of thing, when, the member's own day, what it was about (a post,
  a game, a comment), a number and a few details (category, game, kind of
  round, outcome). Recorded whatever the Engagement switch says, so XP and
  medals can count history once they are on. A guest's game and duel facts
  are kept under the browser hash and become the account's that signs up or
  in from that browser. Those no account takes within the days Settings →
  Guest votes keeps a guest's waiting votes (7 by default) are deleted
  (`engagement:purge-guest-facts`, daily). The XP each fact gave
  (`engagement_xp_entries`) goes with the fact, and a member's XP total and
  level (`engagement_profiles`) with the account — and whether the member
  shows their level by their name (`users.show_level`), a preference of theirs, and
  their streak (`engagement_streaks`), the quests they were offered and completed
  (`engagement_quest_offers`), the challenges they were shown or kept out of, joined — with when they accepted its
  rules and said they are 18 or older — did or ran out of time on, the prize they were given, and who decided it,
  when and why one was refused (`engagement_challenge_entries`) — the code given them kept encrypted, without them,
  so it is never given twice (`engagement_challenge_codes`) — their leaderboard scores and places and who passed
  whom (`engagement_board_scores`, `engagement_board_places`, `engagement_board_overtakes`), the titles they
  hold and the one they show (`engagement_title_holders`, `users.shown_title_id`) — as do the medals it was
  given (`engagement_medal_awards`, with who gave or took one back by hand and
  why). When each medal was given and each day of a streak was counted is copied for
  Analytics (`analytics_moments`, 400 days) and goes with them. An account's are kept
  while the account is, and deleted when it is deleted or purged unconfirmed;
  a guest browser's go when the browser's hash is replaced.
- **Postbacks to ad networks** (`app/Support/Traffic/Postbacks/PostbackTemplate.php`;
  only with Send postbacks and a rule): a server-side GET to the network
  saying which of its clicks reached which step (a confirmed account among
  them), with the click ID, value, device, game and the click's own
  parameters. No IP, email or user ID. Never for a known visitor.
- **Ad networks' APIs**, each network with a connector
  (`config/traffic_presets.php`, "connectors"): the account's key, and spend,
  impressions, campaigns and block lists. No visitor data.

## Notifications and the installed app

`docs/architecture/push.md`. While notifications are Off nothing is
subscribed, no one is asked about notifications, and nothing is sent but an
administrator's test to their own devices, though pushes already on their way
when it is switched Off still go and a browser may still renew a subscription
it holds. While installing is Off no one is offered the app, and while both
are Off no hand-over code is made either. Subscriptions made before stay
until their keeping below ends, and the installed app's daily opens are
counted whenever measurement is on, whatever the switches.

- **A browser's notifications** (`push_subscriptions`, only once the visitor
  turned them on in the browser's own question): the push service's address
  (encrypted, with its hash), the browser's public key and its auth secret
  (encrypted) to encrypt each push, the member it is tied to while signed
  in, the browser hash while measurement is on, the language, time zone, kind of device and
  browser, whether it is the installed app, the kinds turned off and a pause,
  the run of pushes left unopened, and when it was last seen and last sent
  to. Kept while it works; ended when the visitor turns it off, the push
  service says it is gone or the browser replaces it, and deleted 400 days
  after it ended (`push:purge`) — at once with the account.
- **Pushes** (`push_deliveries`, 400 days): the subscription, the person they
  were for (member ID or browser hash), their day, kind, title, text, the
  path they open, language, status, tries, the push service's answer and
  when they were queued, sent, shown and opened. Deleted with the account.
- **Asking** (`push_asks`, 400 days): each step of the site's window and of
  the offer to install — shown, accepted, the browser's answer — with the
  moment, kind of device and browser family. No member or browser.
- **The installed app's opens** (`app_opens`, 400 days): the day, the member
  ID or browser hash and the kind of device — one row a day for each kind. None is
  recorded while measurement is off, a member's included. Turning it off
  deletes the browser's opens; a member's stay with the account and are
  deleted or re-hashed with it as the other tables are.
- **Hand-over codes** (`app_handovers`): on an iPhone, iPad or Mac, a
  one-time code the page asks for while Safari shows how to add the site,
  its hash kept with the browser's visitor token, measurement and cookie
  notice choices and language, encrypted, the token's hash and the kind of
  device. The code itself stays in the asking browser's session — until it
  has run out and a later page drops it, or the session ends — so its pages
  can name it in the manifest link; being in that address, it is also in
  the nginx access log like any URL. It lives 30
  minutes, works once in the Home Screen app's first start, and is deleted
  a day after it ran out — or at once when the browser's measurement switch
  changes. It never hands over the session or a sign-in.
- **The measurement switch's note** (cache, five minutes): which way the
  Cookies page switch last went, under the browser hash, so a request sent
  with the cookies from before it can't write the browser back into
  subscriptions, app opens or hand-over codes.
- **New duel campaigns** (`push_campaigns`): the game, version, rival and
  audience an administrator chose, and who chose it. No visitor data.

## Security

- **Registration screening** (`app/Actions/Auth/ScreenRegistrationAction.php`):
  a honeypot, the time the form took, sign-ups per network (HMAC of the
  address, in the cache), disposable domains, duplicate Gmail spellings,
  Turnstile. Findings logged with the raw IP, User-Agent and referrer — never
  the name or email.
- **Cloudflare Turnstile** (`resources/js/turnstile.js`,
  `app/Support/Auth/TurnstileVerifier.php`): Cloudflare's script on the email
  sign-up forms and the contact form only; the server checks the token without
  sending the IP.
- **Contact form screening** (`app/Actions/Contact/ScreenContactMessageAction.php`):
  a honeypot, the time the form took, Turnstile. Refusals logged like a
  sign-up's — never the name, the email or the message.
- **Rate limits** (`config/rate_limits.php`): keys hashed, short-lived, in the
  cache.
- **Logs and other stores holding addresses**:
  - security log (`config/logging.php`): raw IP, User-Agent, referrer — daily
    files, 30 days;
  - application log: designed without personal data; rotation depends on
    `LOG_STACK` (unset in the production template);
  - sessions (`config/session.php`, driver `database` unless set otherwise):
    session ID, user, raw IP and full User-Agent for the session's life;
  - nginx access log: IP, URL, referrer, User-Agent — rotation set on the host,
    not in the repository;
  - Postfix log: recipient addresses — likewise.

## Cookies and browser storage

| Name | Purpose | Lifetime | Party |
|---|---|---|---|
| `rateguru-session` (by `APP_NAME`) | the session | 120 minutes | first, HttpOnly, Lax |
| `XSRF-TOKEN` | the forms' CSRF token | as the session | first, readable by scripts |
| `remember_web_…` | "Remember me" on a password sign-in | about 400 days | first, HttpOnly |
| `locale` | a language the visitor chose | 1 year | first, HttpOnly, encrypted |
| `rg_game_visitor` | game versions, visits and attribution (above) | 1 year; the session once measurement is off | first, HttpOnly, encrypted |
| `rg_cookie_notice` | the home page's note about cookies was closed | 1 year | first, written by the page's script |
| `rg_measurement` | measurement turned off on the Cookies page | 1 year | first, HttpOnly, encrypted |
| `rg_scale_country` | the country whose sizes and units the questions show, or "auto", as chosen in Sizes and units | 1 year | first, HttpOnly, encrypted |
| localStorage `rg.push.seen` | the day the browser last told the site its notifications still work | persistent | first, only with notifications on |
| localStorage `rg.push.first-day`, `rg.push.quiet-until`, `rg.install.quiet-until` | the first visit's day, and until when the notifications window and the offer to install stay quiet after being closed | persistent | first, only while the site asks or offers |
| sessionStorage `rg.push.votes` | votes cast in the tab, for the moment to ask or offer | until the tab closes | first, only while the site asks or offers |
| localStorage `rg.app.installed`, `rg.app.opened` | the site is installed as an app here, and the day the app last said it was opened | persistent | first, once the site is installed here |
| Service worker `/sw.js` and its cache `rg-push` | shows notifications; the cache holds only a subscription renewal waiting to be told to the site, never a page | as the browser keeps them | first, registered when notifications are turned on |
| localStorage `rateguru.theme.preference` | light, dark or system theme | persistent | first |
| localStorage `filament:*` | the admin panel's own layout (staff) | persistent | first |
| Cloudflare Turnstile | on the sign-up forms and the contact form, when configured | Cloudflare's | third |
| `g_state` | Google's sign-in script: its card was closed, so it waits before offering it again | up to about 4 weeks | first, written by Google's script, only with Google's own button on |
| Google's cookies | Google's sign-in script, to know whether the browser is signed in to Google | Google's | third, only with Google's own button on |

No analytics or advertising scripts, social SDKs or embeds — Google's sign-in
script aside, while Google's own button is on and only where it is shown;
fonts are bundled.
Measurement is on by default with a way out, not asked for first: a small
note on the home page only — never on a game — says the site measures
visits, and the Cookies page has the switch.

## Third parties

- **Sentry** (with a DSN): errors with the internal user ID, request ID,
  route and locale; `send_default_pii` off; the request being served without
  its query string, fragment or body (`SentryPrivacy`,
  `max_request_body_size: never`).
- **Mail**: the site's own Postfix delivers straight to each recipient's
  server; no email service provider.
- **OpenAI** (`store: false`): post titles, descriptions and comment bodies,
  stripped of links, addresses, handles, tags and digits, for language checks
  (on by default once the key is set, up to 3,000 a day); the project's own
  texts for translation; and, only when an admin asks, Content Studio drafts
  and photos.
- **Google, Facebook** (sign-in; Google's sign-in script while its own button
  is on), **Cloudflare** (Turnstile), **ad networks** (postbacks, APIs) as
  above.
- **Push services** — Google (Firebase Cloud Messaging), Mozilla, Apple and
  Microsoft, whichever the visitor's browser uses — only for a browser that
  turned notifications on: each push goes to the address the browser gave,
  encrypted end to end (RFC 8291), so the service sees when and to which
  browser, never the text.
- **Downloads only**, no visitor data sent: the IP databases (npm, jsDelivr,
  DB-IP), the network lists (GitHub, Apple), the disposable-domain list.
- **Backblaze B2** (backups): the database, uploaded media and `.env`; 30 days
  on the host, 90 days off it.
- No CDN, no inbound webhooks.

## Pages

`/about`, `/privacy`, `/cookies`, `/terms`, `/guidelines`, `/copyright` and
`/contact` (`app/Http/Controllers/StaticPageController.php`) show Markdown
from Project settings → Static pages, any HTML stripped
(`app/Support/Pages/PageMarkdown.php`), translated in Translation Center. The
repository's English (`config/static-pages.php`) is written from this page. What the privacy page must say before a switch goes on is
in `docs/admin/project-settings.md` ("Before keeping IP addresses"),
`docs/admin/traffic-sources.md` ("Privacy page"), `docs/admin/games.md`
("Privacy") and `docs/admin/analytics.md`.

## Age and adult content

No age gate, date of birth or terms acceptance at sign-up; no RTA label.
Content ratings exist but no classifier runs and no SFW mode shows them yet.
Members with a confirmed email publish without pre-moderation; Personas'
posts always wait.

## Decisions and open points

Production (checked 2026-11-29): sessions in the database (`SESSION_DRIVER`),
daily application logs kept 14 days (`LOG_STACK=daily`), Redis cache, SMTP
mail; nginx logs rotated daily, 14 kept; Sentry, Turnstile and the OpenAI
translation key set.

Settled with the owner, and how the pages say it:

1. Addresses are kept in server logs (14 days), the security log (30 days)
   and an active session — the privacy page says so, never that no address
   is kept.
2. `rg_game_visitor` is set for every game visitor while Games is on: the
   cookie page lists it.
3. Data with no retention period of its own (game plays, attribution,
   notifications, reports, moderation logs, votes) is kept by a criterion the
   pages name: as long as the account, or as long as moderation and claims
   need.
4. OpenAI and other AI services are named; their use stays.
5. Accounts the team runs are disclosed in the terms, not labelled.
6. No self-service data export: a request on the contact page, answered
   within a month.
7. Sign-up asks for confirmation of being 18 and acceptance of the terms and
   privacy policy.

Still open:

1. Who runs the site — its legal name and place — for the privacy page and
   the terms, and the law that governs them.
2. A lawyer's review of the pages, above all for visitors in the EU.
3. What Cloudflare Turnstile sets in the browser is not visible in the code.
4. Postfix log retention on the host is not known here.
