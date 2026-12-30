# Traffic sources

Growth → Traffic sources tells where visitors come from, what they cost and
what they bring: paid clicks from ad networks and placements, unpaid visits by
channel, the accounts they become, the worth of every step of a game, the
postbacks that tell networks about it, and the sites and zones worth blocking.
It is written to be dark until the administrator switches it on:
`traffic_settings.capture_enabled`, `site_capture_enabled` and
`postbacks_enabled` are false on a new installation, and while they are,
nothing is recorded, no visitor cookie is issued for the tracker, and nothing
is sent to any network.

The same visits are what Growth → Analytics counts people from — every visit,
the tracker's own and the rest of the site's — and it adds no table of visits of
its own. Growth → Experiments reads none of them: only a game's assignments and
attempts and the accounts the tracker credits to them (`account_attributions`),
so it works the same with visits recorded or not (docs/architecture/analytics.md).

Layers follow docs/architecture/http-and-database-boundaries.md: pure logic in
`App\Support\Traffic\{Capture,Links,Presets,Postbacks,Worth,Spend,Reports,Blocking,Money}`
with no config, clock or I/O; HTTP in `App\Services\Traffic\{Postbacks,Connectors}`;
every write in `App\Actions\Traffic\*`; reads in `App\Queries\Traffic\*`.
Background work runs as scheduled commands, never on the one shared queue
worker. Money is US dollars only, as exact decimals (`TrafficMoney`).

## Capture

`CaptureTrafficArrival` (web middleware, GET only) records a paid click before
any route's own middleware can send the visitor elsewhere: a landing page — a
game page, or one of the site's own pages listed below — whose address carries
`rg_src` with a source's key. Never any other page: a password-reset link, a
confirmation link or a provider's answer carries what is nobody's to keep. Without `rg_src`, a game page or a game's result
page carries its unpaid arrival in an encrypted token: the channel it was
reached through, the referrer's host, the page's route and path. While Record
site visits (`site_capture_enabled`) is on too, so do the site's own pages —
the feed and the SFW feed, a post, a profile, the static pages, signing in and
up, saved posts (`CaptureTrafficArrival::SITE_ROUTES`) — when asked for as a page; one that
turns out to be none, a redirect or an error, takes back the cookie it gave.
The administration, a game's preview, a game page opened by a valid test link
to one of its versions (`VersionTestLink`, docs/architecture/games.md "Test
links"), share redirects and the health check are never among them, and any
other page reads nothing at all. Nor is a post its author deleted: its page
answers `410 Gone` (docs/architecture/seo.md), and a click on a link to it,
paid or not, records no traffic — no paid click, no arrival token, no
presence — as when such a post was not found at all. A signed-in member's own
activity on that request goes on as on any page: the visit is counted
(`TrackMemberVisit`), and the return check (`RecordAccountReturn`) looks at the
Gone answer as at any other, since the router turns the abort into a response
before it reaches the middleware. "Check
a link" says so too (`CaptureTrafficArrival::takesPaidClickAt()`), and takes an
address whose post is not there — deleted, never written, not a number, or
past a key's range — as no page. Both switches come
from one read of the cache (`TrafficSetting::captureFlags()`), which every
save of the row stores afresh once it is committed
(`refreshCaptureFlags()`), so with recording off such a page asks the
database nothing. A page that finds nothing cached reads the row and keeps
what it read only where nothing is yet (the store's own atomic `add`), so a
save committed meanwhile is never overwritten by that older read; refreshes
take one cache lock across their read and write, so neither is a later
save's by an earlier refresh. Only a game's result page reached from outside the site is a shared
result; the feed reached with no referrer is `direct`, from a search engine
`search`, from another site `referral` and from the site's own pages
`internal`. One network click ID is one visit (`traffic_visits` unique on
source and click hash); a token the network left unfilled counts as no value; a
click with an unknown campaign creates the campaign, an archived one comes
back. Unpaid
visits are created only by the page's first script call (`OpenTrafficVisitAction`
through an encrypted arrival token or the game's `wire:init`), so a crawler that
runs no script leaves no row. A page that is no game hands its token back from
`resources/js/traffic.js` once the page is shown, and again for each page a
`wire:navigate` move brings in, every token once; `POST /visit/signal` takes 60
signals a minute from a browser, by its cookie, and 120 from an address without
one (the `traffic-signal` limiter). The visitor's browser is the
`rg_game_visitor` cookie's SHA-256 — the same as the games use.

Every visit belongs to a session: `traffic_visits.entry_visit_id` is the visit
the session began with, and where that one came from — its source
(`source_key`, `App\Support\Analytics\AnalyticsSource`: `paid:{source_id}`, a
known network and the class of its traffic, an unknown host, `shared`,
`direct`, `internal`), campaign (`campaign_key`), creative (`creative_key`) and
landing page (`landing_key`, `LandingRoute`: route, game, version) — is copied
on each of its visits as it is recorded, so a read groups and counts people by
a column of the visit itself. A paid click always begins a session of its own.
An unpaid arrival continues the session of the browser's last unpaid visit
when it moves inside the site or opens a page with no referrer, while that
visit was seen less than `analytics.session_minutes` ago (`SessionRule`): the
same visit again on the same game, a new visit of the session otherwise.
Another site's referrer, a search or a result page reached from outside the
site or with no referrer begins a new session, while a result page reached
from the site's own pages continues it; a page the session entered by,
reached again from the same place — a reload — is the same visit. Every page
of the site that shows no game is one visit of its session, the session's
pages without a game sharing it, so a session leaves at most one such visit
(an arrival from another site, a search or with campaign tags of its own
begins a new session, and with it a new one); a game
reached from the feed is a visit inside the site, entered by the feed. While a
paid click holds the browser, such a page records
no visit and leaves the click as it was — it neither opens it nor keeps it from
settling. That the visitor was there is kept beside the click
(`traffic_visit_stays`, `RecordHeldBrowserStayAction`): a row a stay, from the
first page or post opened to the last thing done — a page, a post opened over
one, a vote, a share — with no silence of `analytics.session_minutes` between.
So is the ad's own address opened again. Only Analytics reads it. Channels are found as before. A signed-in member of staff or Persona leaves no unpaid
visit, while paid clicks are recorded for everyone: the owner
checks the networks' links. The page's path, route and referrer host travel in
the arrival token, since the call that hands it back is made from another
address, and the visit's details keep the page's own path. How the keys are
made, read and labelled is in docs/architecture/analytics.md, "Sessions and
entry keys".

The campaign tags of the address a session entered by — `utm_source`,
`utm_medium`, `utm_campaign`, `utm_content`, `utm_term`
(`App\Support\Analytics\UtmTags`: trimmed, without control characters, at most
120 characters, a network's unfilled placeholder counting as none) — travel in
the arrival token too, cut to one length when they would make it longer than
is read back, and are kept on each visit of the session for as long as the
visit (`traffic_visits.utm_*`). They name the session's source with the
referrer: `utm_source` names the network, `utm_medium` the class of its
traffic, so a tagged and an untagged visit from Reddit share `reddit:organic`
while `google` tagged `cpc` is `google:paid`. `utm_campaign` is the campaign
(`tag:{utm_campaign}`), `utm_content`, else `utm_term`, the creative. An
unpaid arrival with tags of its own other than the session's begins a new
session, and a page reached again from the same place counts as a reload only
with the same tags. A paid click keeps the tags its address carries too, while
its keys stay those of its source, campaign and creative.

The posts a browser opens and shares go on the visit it is on
(`RecordVisitPostAction`): the paid click holding it, else the visit it was
seen on last within `analytics.session_minutes`; with neither, while visits
aren't recorded, or for a crawler, nothing is written. A visit to the rest of
the site that one of them goes on is seen again, so its session lasts while
the visitor reads in the feed without loading a page; a paid click or a game
visit is seen only by its pages, as before. One row a visit and post
(`traffic_visit_posts`) counts the times it was opened, the moment it was first
shared and whether it was voted on or commented on there. A post is opened
through its own page — its id travels in the arrival token and counts when the
page's script hands it back, or, on a page given no token while Record site
visits is off, as the page is drawn — the feed's detail column in the split view
(`FeedPage::selectPost()`) and every overlay (`PostDrawer::setSelectedPost()`),
once a request however many of them answer one click. A share through
Facebook, X, Telegram, WhatsApp, Reddit or Pinterest is counted by the site's
own redirect (`SharePostController`); by email, a copied link or the system's
share sheet by the script's `post_shared` signal, which names a published post
or is refused. A post shares once on a visit, however often.

## Accounts

A new account records, as it signs up, what it will be credited to
(`RecordAccountSignupAction`): the last game its browser finished within 7 days
that no other account took, and the paid click holding the browser — within its
source's window, 2 days for PopAds, 7 by default — else its latest unpaid
visit to a game of those 7 days, else its latest unpaid visit, so the feed or
the sign-up page visited after a game never takes the account from it. The
same write copies what Analytics → Retention groups and filters the account
by from what it credits — the visit's source key and device, the attempt's
game (`credited_source_key`, `credited_device`, `credited_game_id`,
`AccountAttribution::creditedKeys()`) — so Retention never reads a visit; a
click passed to another browser before any page of it ran takes its new
device to an account already credited to it. A
sign-in and a sign-up form shown go, the same way, to the visit of the day the
tracker counts before any visit to the rest of the site
(`VisitorVisitQuery::latestTrackedFirst()`). A click whose window had closed is
told the account came late. The account counts
once confirmed (`ConfirmAccountAttributionAction`): an email confirmed, a claim
with a confirmed address, signing up through Google or Facebook, or linking one
later. Unconfirmed accounts are purged after 7 days and never count. Signing in
to an existing account marks the visit known — unless it brought an account or
was a known visitor's already as it came — and reaches the goal "Account
confirmed". A first post within 30 days and a return on another day are the
account's bonuses.

A member who votes on a post or answers a rating question for the first time,
comments or replies, posts, or starts a game while signed in has that day
recorded (`RecordUserActivityAction`, `user_activity_days`): one row a UTC day
with a flag for each, and the day of the account's life — whole UTC days since
the day it signed up. Personas and staff record nothing, and Content Studio's
votes never reach it. Doing something on day 1 to 7 (`analytics.activation_days`)
activates a new account once: its attribution gets `activated_at`, and once the
account is confirmed its credited visit gets the Activated mark — counted, never
told to a network. The day it signed up never activates it. Each new vote,
comment or reply and post also counts on the visit of the browser it came from,
found as for a post opened (`traffic_visits.votes`, `comments`,
`posts_created`), the first of them keeps its moment there (`acted_at`), and a
vote or a comment marks that visit's row of the post.

### Registration steps

Between the sign-in dialog and an account a visit records the steps the
registration funnel counts, each once, from the deploy that added them on —
nothing is filled in for the visits before. `RecordRegistrationStepAction` puts
them on the visit the browser is on — the paid click holding it, else the
visit it was seen on last within the session (`analytics.session_minutes`) —
while visits are recorded and the visit is no crawler's; a game's own form
goes on the game's visit. The first moment of each step stays, and the first
opener of the dialog and the first provider gone on to with it:

- `auth_opened_at` and `auth_trigger` — the sign-in dialog opened, or a page or
  a game showed a sign-in or sign-up form of its own, and what opened it first
  (`AuthTrigger`: the header's sign-up or log-in, an upload, a vote, a rating or
  a comment vote by a guest, a game, a game's own form, the standalone pages);
- `register_form_at` — the registration form shown: on the site's sign-in
  screen, once the email turns out to have no account;
- `social_started_at` and `social_provider` — Continue with Google or Facebook
  pressed, a sign-up or a sign-in alike: only the provider's answer tells which;
- `signup_submitted_at` — the email sign-up form sent, whatever came of it;
- `signup_refused_at` and `signup_refusals` — a sign-up refused, and every
  reason the visit met as a bit of `SignupRefusal`: an address already taken,
  any other mistake in the form, the challenge failed, stopped as a likely bot,
  a limit reached, something else. Only a real refusal counts: report mode
  refuses nothing. Never a value the form held.

They are counted only: no step of worth (`TrafficStep::ofEvent()`), no
conversion and no postback, and they never revalue a visit or keep a paid
click from settling.

A session landing on a post's own page keeps that post on each of its visits
(`landing_post_id`, from the arrival's `post`, a paid click's too), beside the
route its landing already keeps (`landing_key`), for the funnel's landing
filter.

## Presets

`config/traffic_presets.php` holds the networks and "Other ad network" as data:
link tokens, the postback address and how to read the answer, time zone, window,
cost unit and connector; and under "connectors", what there is to know of each
network's API (below). A new source copies its preset (`SourceDefaults`); only
labels are read live. `PresetSchema` checks the whole file in a test. A new
network starts as a preset checked with a test postback; an API connector is
separate code added later ("Adding a network").

## Worth

The tracker counts paid clicks and game visits only — the tracked visits
(`TrafficVisit::scopeTracked()`: `game_id` or `source_id` set). An unpaid visit
to the rest of the site is worth nothing whatever it reaches — its value is set
to 0 without working anything out (`OpenTrafficVisitAction`,
`MarkTrafficVisitAction`) — never enters the chances or the nightly
revaluation, and no read of Traffic sources or of a game's Analytics counts it
(`TrafficReportQuery`, `TrafficLogsQuery` and `GameMetricsQuery`'s visit reads
all go through the scope): those figures, the worth and the postbacks are the same with
Record site visits on as off. Growth → Analytics alone reads every visit,
tracked or not.

`traffic:work-out-worth` works out nightly, from the matured visits of the last
120 days (`TrafficChanceSampleQuery`), the chance that a new visitor who reached a
step ends up a confirmed account, for every slice of game, source or channel,
device and country group, each shrunk towards the slice above while it has fewer
than 30 accounts: `p = (x + 30) / (n + 30 / p0)`. A step is worth that chance
times what an account is worth — its price plus its bonuses by how often they
happen, times its country group's share (`StepWorth`). A sign-in to an account
the visitor already had is an outcome priced on its own: the sign-in price
times the group's share is what the visit is worth so far, and nothing more is
expected of it; it never enters the chances and is never told to a network, the
visitor being a known one. Other known visitors are worth nothing; a value set
by hand (`traffic_step_values`, Traffic sources → Value → Values set by hand,
`StepValuesByHand`; a game's Value tab shows it and leads there with
`?hand=<game>.<step>`) counts always or while the data is thin — never for the
account or a sign-in, which are priced above it: for the whole site, an account
also per paid source. Prices and country groups are immutable sets: every visit keeps the set it arrived
under, so a price change never recounts the past.

A paid source — an ad network or a banner or link — can have an account price
of its own (`traffic_price_sets.source_account_prices`, source id → price),
because an account from one network can be worth more to the site than from
another. It lives in the set like every other price: saving it adds a set,
saving the site's prices or the country groups carries it over, a blank takes
it away, and a visit keeps the set it arrived under — so a later price for its
source never moves what the visit is worth, and postbacks already sent keep
their value. An account from such a source is worth its own price in place of
the site's, with the bonuses and the group's share on top as ever
(`WorthPrices::forSource`); unpaid traffic always counts the site's price, and
the chances never change — they are probabilities, not prices. The same price
reaches everything that values an account: a step's worth and a visit's
(`StepWorth`, `VisitValue`, `TrafficVisitWorth`), the nightly revaluation,
settling and `{value}`/`{value_total}`, a game's Value tab for that source,
and Traffic sources → Value. Where every source counts at once — a game's
Value tab on All sources, what a new visitor is worth site-wide — the sources'
own prices are mixed in by how many of the slice's confirmed accounts in the
last run came from each, the rest at the site's price (`WorthPrices::mixed`,
`TrafficWorthQuery::pricesFor`), and the tab says so. A visit's worth so far and
still to come (`VisitValue`) is kept on the visit and brought up to date
nightly. The starting set prices an account $0.50, a first post $1 more, a
return $0.20 more and a sign-in $0, and counts Tier 1 at 100 %, Tier 2 at 60 %
and every other country — a visit whose country isn't known among them — at
30 %.

### Worth by goals

A step can also be worth what the goals with a price make it: the chance of
each goal from the step times its price, added up, at the country group's share
(`GoalWorth`). Traffic sources → Value shows both, step by step
(`StepWorthComparison`, `GoalWorthQuery`), and which of the two is in force: the
one above until an administrator switches it. It is there only while
`analytics.funnels.enabled` is on.

- **The switch** (`SaveTrafficPricesAction::countBy()`,
  `traffic_price_sets.by_goals`, off to begin with). It is a part of the prices,
  so switching adds a set like any change of a price: every visit goes on being
  counted as when it came, the history of the prices says who switched and when,
  and switching back is the same step the other way. Every other save carries it
  over — but a price saved by a release from before the switch, while a rollback
  runs one: that set counts by accounts, and the switch is to be made again. By
  goals only once each goal with a price was counted as it is now
  (`SliceWorthQuery::uncounted()`); one with nothing to count it from yet is
  named in the question, being worth nothing until there is. Whatever values something in force asks
  `SliceWorthQuery` for the way its set counts, and gets a `SliceWorth`: a visit
  and its postbacks by the visit's own set (`TrafficVisitWorth`), a game's pages
  and Value by the current one. With `analytics.funnels.enabled` off, or no run
  with the goals' chances left, everything counts by accounts whatever its set
  says.
- **A step.** A value set by hand counts as above, always or while the chance of
  an account leans on the slice above; a sign-in keeps its own price; a known
  visitor is worth nothing.
- **A visit** (`GoalVisitValue`). So far: an account with its first post and its
  return by the visit's own marks, as above, and the price of any other goal it
  brought. Still to come: of the goals it hasn't brought and still has time
  for, before an account the best of the steps it reached, each chance less the
  part the visit's age has used up — taken from how soon accounts are confirmed,
  for every goal: nothing else is known of how soon they come — and nothing once
  the visit is closed; after an account, what an account leads on to. So a goal
  of three months a visit brings after it is closed is counted when it comes, and
  expected no longer until then. A settled visit tells its network the best step
  it reached with the goals it brought in full, and never less than those. Every
  night the visits with an account or a goal they brought are gone over for as
  long as any goal can take, so what funnels switched off for a while took from
  them is given back; Analytics is told of a day it no longer reads each night
  only when what a visit brought changed or nothing more is expected of it.
- **What a visit brought** (`RecordGoalsReachedAction`, `traffic_visit_goals`).
  `analytics:refresh-visits` looks, right after it wrote the moments, at everyone
  who took a step since the last time (`analytics_rollup_states.goals_recorded_to`)
  and records each goal with a price they reached for one visit, credited as the
  chances are, once and for good, with the first time it was reached; the visit's
  worth follows at once. Only of visits whose own set counts by goals and gives
  that goal a price. Its price taken off, a goal can be deleted; what it brought is
  still worth what the visit's set says. Where two times can share what they
  counted, as two threes of votes can, only those begun since the last recorded
  of that person are looked at, so votes no longer kept never make others count
  twice. While a goal fails, the others are recorded and the same moments are
  looked through again, for half an hour (`goals_record_tries`); then it goes on
  without them.
- **The chances it is made of** are counted for every goal a set in use gives a
  price (`PricedGoalsQuery::inUse()`): one that lost its price goes on being
  counted for the visits that came while it had one. A run a goal can't be counted
  for has that goal's chances of the run before.

- **Prices** (`PricedGoalsQuery`). Three goals take the prices a set always has
  (`BuiltInGoal::price()`): Account confirmed the account's, a source's own
  included, Published a post and Came back within a week the two bonuses. Any other
  goal can have one in `traffic_price_sets.goal_prices` (goal id → price), kept
  and carried over as a source's own price is. A sign-in stays outside: it is
  no goal. A goal with a price can't be deleted or made a plain funnel until
  the price is taken off (`GoalUsesQuery`); archived, it goes on counting.
- **Chances** (`WorkOutGoalChancesAction`, `traffic_goal_chances`). They are
  worked out right after those of an account, for the same run, from the same
  matured visits, over the same slices and with the same shrinking
  (`TrafficGoalSampleQuery`, `ChanceCalculator`). What a visit brought is read
  from the moments: every attempt at the goal that got to its end
  (`FunnelQuery::finished()`) counts for one visit, the last of a new visitor's
  an attempt ending then began on, matured or not: given to an earlier one until
  the later had matured, it would count for both in turn. Where two times a
  person got there can share what they did — three votes, or steps in any order — only those that share
  nothing count, walked in the order they ended
  (`TrafficGoalSampleQuery::timesApart()`), so nothing brought is counted twice.
  It rather counts too little there: an attempt takes the first votes after it
  began, so of two votes on one visit and four on the next only the first three
  count, for the first visit. Steps in any order count for the visit of the
  first step the attempt came to, from its earliest moment on. A
  visit is asked only for a goal it had the whole time for, and only from the
  day every way to do each step of the goal was recorded and is still kept — a
  guest's vote goes after 90 days, a member's stays; a return under a paid click
  is seen whole since the stays under it are kept
  (`FunnelQuery::recordedWholeSince()`). Of a goal with a step nobody took yet
  there is no chance, nor of one whose time limit outlasts what is kept of its
  steps (`isOutOfReach()`), which the page says.
- **When.** Nightly with the rest, and within five minutes of a change of the
  goals with a price or of what one of them counts
  (`traffic:work-out-worth --when-changed`); a new price alone moves no chance.
  While the moments aren't up to date the goals wait and the last chances stay.
  The open visits that count by goals are then brought up to date by them.
  Each goal is written with the version of it that was counted
  (`traffic_chance_runs.goals`); one that fails leaves the others theirs, is
  tried three times and then left until the next night (`goals_failed`). A new
  run is read once each of its goals was asked for, and only the last three
  runs keep theirs.

The two differ, with the same prices, for four reasons: an account counts for
the visit whose source's window it came in above, and here for the last visit
within the goal's week; the bonuses are one rate for every account above, and
here each a chance of its own from the very step; a goal is counted from those
of the visits above that had its whole time, so from fewer and older ones; and a
goal beside the three has no part in the worth above at all.

## Conversions

`MarkTrafficVisitAction` is the one writer of what a visit reached, under a lock
on the visit and inside the transaction of whatever reached it — a game
milestone through `GameMilestoneReached`, an account through the attribution
actions. The first time only: the mark, the visit's worth again, and for a paid
click and an event a network can be told of, a `traffic_conversions` row with
the step's worth at that moment and a postback waiting for each rule on for it,
unless `PostbackPlanner` gives the reason not (known visitor, source not active,
no click ID, window or click ID past, no rule, or a settled visit that didn't
get as far as its rules ask). While Send postbacks
(`traffic_settings.postbacks_enabled`) is off, the conversion is still written
but no postback is queued for it, and switching postbacks on later does not
send it. While a paid visit can still settle, every mark
but settling counts as the visit seen (`last_seen_at`), and so does every round
answered; a late mark — an account, a return, a first post — leaves it alone.

## Settling

A network that learns from one conversion per click is told of a visit once it
came to rest: its account confirmed, 30 minutes without a new step, or 24 hours
after the click, whichever comes first (`config/traffic.php`, `settle`). The
account settles it in the same transaction; `traffic:settle-visits` settles the
rest every minute, at the moment each came to rest, and leaves alone a visit
older than twice the settle hours. A settled visit is worth the best step it
reached — the account's worth once it has one, a sign-in's once its visitor
signed in, though a known visitor's is never told — which is also what
`{value_total}` says. A Visit settled rule can ask for a visit that got at least
to a step (started, halfway, finished, the flow's goal, an account; a step
higher up the list, an account above all, meets it too): a network
that counts conversions rather than bidding on value learns nothing when every
visit is one. A network can't change a conversion it was told of, so a later
account is told to it only by a rule of its own on another goal.

## Postbacks

`traffic:send-postbacks` sends the queue every minute from the table itself: a
batch claimed under a lock, sent eight at a time outside any transaction, each
answer written back only if the claim still stands; retries after 1, 5 and 30
minutes, 2 and 9 hours. A network's answer is read by the source's response
rules (ExoClick answers 200 to everything). Addresses go out as safely as an
import (`UrlImportValidator::validateFor`): http or https on 80 or 443, every DNS
answer public, the connection pinned to the checked IP, no redirects, no proxy,
16 KB of answer at most. The click ID is filled in only at sending, so the log
never keeps it in the address.

### Postbacks of a goal

A rule can be of a goal of Analytics → Funnels instead of a mark of the visit
(`TrafficEvent::FunnelGoal`, `traffic_postback_rules.goal_id`): of the goal
reached whole, or of a step on the way of one whose steps are in order
(`goal_step`, `GoalPostback`), for every campaign of the source or for one
(`campaign_id`). Its steps, their order and the time are the goal's own, so
nothing in code says what it is made of.

`TellGoalsReachedAction` looks for them in `analytics:refresh-visits`, right
after the goals visits brought are recorded and in the same way
(`LooksThroughNewSteps`, a place of its own in `goals_told_to`): the goals of
everyone who took a step since the last time, credited to a visit as the
chances are, so a network hears of one a minute or two after it was reached.
Each is one `traffic_conversions` row per visit and goal (`goal_key`, the goal
again, 0 for a visit's own event: a unique index takes two nulls for
different), and `PostbackPlanner` says as of any other whether it is sent. A
goal can take longer than the network keeps the click: then it is counted and
not sent, and the editor says so before the rule is saved. One that ends in a
confirmed account has the seven days after the window an account has.

A game's flow can have such a goal too (`docs/architecture/games.md`, "Goals"):
then a rule on Flow goal reached tells of it as of any goal of a flow, by the
visit the play came on, worth the goal's own price, or without one what the
visit is worth by then (`TrafficConversion::$goal` is `funnel:` and its ID, its
`step` null). A rule of that event and one of the goal itself are two postbacks.

- **What a click is told of once**: no two rules that are on can be of one
  goal and the same clicks, nor the site's own Account goal beside a rule of
  "New account confirmed". A click told at a step on the way isn't told again
  at the end. A time told of for one click isn't told of for another of the same
  person, should the first no longer count — its visitor signed in to an account
  they had, and is known since.
- **From when on** (`told_since`): from the moment the rule is switched on,
  turned to another goal, step or campaign, or its goal is saved with other
  steps. What was reached before is never told, nor what is found over seven
  days after it was reached. The place kept is forgotten while no rule is on.
- **`{value}`**: the goal's price in the visit's own set, or what the visit is
  worth so far where it has none or is told at a step on the way. `{event}` is
  `funnel_goal`; `{goal_code}` tells one goal from another.
- **The goal's own fate** (`ChangesFunnels`): one with a rule, on or off, can't
  be deleted or made no goal. Archived, its rules are switched off, and stay so
  when it is restored. A step a rule is sent at can't be taken from it. A source
  is saved with its goals held, so neither can overtake the other.

- **Where it is seen** (`GoalPostbacksQuery`): the goal's own screen has a
  Postbacks card (`GoalPostbacks`), the clicks that got there in the page's days
  by what became of each (`GoalPostbackOutcome`), read from `traffic_conversions`
  and `traffic_postbacks` and never counted anew. A click is under the rule that
  sent it (`rule_id`), or the one that would, had it been sent; those told of by
  a rule since removed or given to another campaign have a row of their own.
  Conversions outlive their postbacks, so of one older than those are kept
  (`traffic.retention_days.postbacks`) the card says so rather than "not sent". Campaigns by goal says of each campaign
  whether its network is told of its goal. Both lead to the source's editor by
  `tell`, a goal's ID or a goal's and a campaign's ("12-34"), which begins a rule
  that is off unless those clicks have one.

A release from before this knows neither the event nor the columns: before
going back to one, take such rules off and roll the migrations back, which
removes their conversions and postbacks too.

## Spend

A click is taken to cost what its campaign, else its source, counts
(`ClickSpend`). A day's figures — from the API, a file, a typed total or a
placement's fixed price — are counted from one origin, a typed total first, and
`traffic:allocate-spend` shares them over the visits they cover, narrowest figure
first, so the visits add up to the figures exactly (`SpendAllocator`). A day is
the network's day, in the source's reporting time zone, which cannot change once
visits came through it.

## Connectors

`App\Services\Traffic\Connectors`: a class for each network's API, or for the
software several networks run on — checking its key, reading spend and campaigns
and editing block lists through the interfaces it implements: `EditsBlockLists`
extends `ReadsBlockLists`, whose `blockLevels()` and `blockLists()` read
campaigns' lists and never write one; the sync's read of the lists is given a
`ReadsBlockLists` alone; `ReplacesBlockLists` is for a network that takes a list
only whole and can't be asked for it just before ("Lists sent whole").
`ConnectorRegistry` is the one place that names a
connector's class. Everything else there is to know of a network's API is in
its entry of `config/traffic_presets.php`, "connectors", read as a
`ConnectorDescription`:

- `name` and `promise` — what the editor says of it;
- `verified` — whether its spend matched the network's own report on a real
  account. An unverified connector reads, and blocks when an administrator
  asks, never by the rule alone. PopAds is checked — its days' impressions and
  spend, by campaign, matched its own report in UTC to the cent; every other
  waits for a key;
- `credentials` — what the administrator types to connect it, a field each,
  all of them secret: kept under their keys in
  `traffic_api_connections.credentials` (`encrypted:array`, hidden, redacted
  from logs), never drawn back. A backup restored without the same `APP_KEY`
  makes them unreadable, and the connection asks for them again;
- `reports_in` — the time zone the network counts its days in, which its
  sources file their visits by;
- `sync_every_minutes` — how often it is asked, 5 where not said;
- `days_a_turn` — how many days' spend it is asked for each time, for a network
  that gives few reports an hour ("Sync"); every day due where not said;
- `block_lists_every_minutes` — how often it may be called about one campaign's
  block list, for a network that counts such calls ("Lists sent whole");
- `key_lives_days` — how long a key works, for a network whose keys end.
  Counted from when it was typed in (`connected_at`), since the network doesn't
  tell when it was made: the last day it can work, not the day it stops. From
  30 days before, the source's editor and the Sources list say so.

A connector that `ReadsCampaigns` lists what its network says of a campaign
(`campaignDetails()`: `TrafficCampaignDetail` — name, format, countries,
devices, bid, daily budget), and `campaigns()` gives back nothing else.
`ConnectorRegistry::reportedBy()` answers it for a source's connection, nothing
without one that works: those the campaign's panel shows as the network gave
them and `SaveTrafficCampaignAction` never writes; the rest is typed in, and the
sync leaves it alone. In a `NetworkCampaign` and in `traffic_campaigns`, null is
what the network didn't say, and an empty list of countries or devices is every
one of them — so a campaign opened to all takes the place of the few it was
narrowed to. A campaign read before the two were told apart keeps null, shown as
every country and device, until its next turn.

No connector ever changes a bid or a budget, starts or pauses a campaign, or
moves money; a balance is only read, to prove a key or tell its currency. A call
that fails becomes a `TrafficConnectorFailure` and nothing
else: never the network's words, nor the address, which may carry the key.

What several networks need is shared, and a connector takes the parts it needs:

- `CallsNetworkApi` — the client, its time limits, a failure's reason, the
  pause a network's limits ask for between calls (`pauseBetweenCalls()`, and
  `pace()` for a kind of call limited apart), and a 403 that is of what was asked
  and not of the key (`outsideTheReport()`);
- `SignsInForASession` — a key exchanged for a session, kept beside the key,
  signed in for again before it ends and once more on a 401;
- `StrictAnswer` — rows, amounts, counts and IDs taken only where the answer
  says them. A row without its cost, or an answer that is no report, fails the
  read and leaves the figures already kept, never a guess and never 0;
- `SpendDayReport::campaignByCampaign()` — a day from a network whose report
  takes one breakdown a call: a call a campaign, each held to what the day says
  the campaign cost, and what its rows don't account for kept as the campaign's
  own, shared out over the clicks no row names; `ofAccount()`, a day read in one
  report of the whole account, held to its own total to the cent (`addsUp()`) and
  refused without one; and `outOfReach()`, for a day
  further back than the network's reports go, whose stored figures then stand;
- `KeepsCampaignBlockLists` — reading and changing a campaign's list, whether
  the network replaces it whole, takes an entry at a time or keeps it in a list
  campaigns point to: read first, only what changes sent, judged by the list
  read back. Its reading alone is `ReadsCampaignBlockLists`. A network that says a site is blocked only beside the site's
  statistics gives back which sites it spoke of (`CampaignBlockList::$named`):
  of any other its answer says nothing, so a change of it is sent whatever the
  list read, and stands as the network took it.

### ExoClick and TrafficFactory

Both run on EXADS and serve the same API file
(`https://api.exoclick.com/v2/docs/swagger.json`), so `ExadsConnector` serves
both; the registry gives each its address. The API token signs in for a session.
A row of `POST /statistics/a/global` holds its figures at the top and what it is
grouped by under `group_by`, an object each (`group_by.campaign_id.id`); one that
doesn't say its day, campaign, zone or site fails the read. ExoClick's rows name
a site by its domain (`site_hostname`) — the only name the report can group by
and the only one it blocks a site by — so its preset passes `{src_hostname}`,
the domain, and not `{site_id}`: the visit's site, the spend's and the block's
are one value. A source whose link passes another token than its preset has the
sync keep its spend by campaign and zone alone, which both name the same; a site
known by its ID is refused when it is blocked, never sent. TrafficFactory's
public settings (`GET /v2/network/settings`) have domains switched off: spend by
zone, and only zones blocked.

Zones are blocked by rewriting the campaign's (`PUT /campaigns/{id}`): objects
(`{"id": …}`), those already there sent back with their price and sub IDs, and
`zone_targeting` with the campaign's own `network_selection` and
`partner_networks`, which the API takes only together. `type` 0 blocks the zones
listed, 1 allows only those (`Unsupported`), 2 takes every zone — so none is
blocked, and the last zone let go puts the campaign back to it. A campaign that
takes every zone and still keeps some with prices is left alone. Sites are added
to and taken off `/campaigns/{id}/blocked/sites` by domain. A campaign blocks up
to 4,000 zones and 2,000 domains; the API takes 150 calls a minute, 25 of them
for statistics.

A campaign's bid and budget are not read: the API file gives them without a
unit, and its own examples and limits read as cents in one place and dollars in
another. What an administrator types for them stays.

### Adnium and AdZumo

AdZumo runs on Adnium's software: its API reference (`adzumo.readme.io`) is
Adnium's (`adnium.readme.io/reference`) but for the host, so `AdniumConnector`
serves both. The key goes in the address as `token`, the postback's too — it is
the same key — and a refusal comes with HTTP 200, `{"error":1,"message":…}`.
AdZumo takes calls only from the addresses listed beside its key.

Statistics by site hold no day, so each day is asked for alone, all of the
account's campaigns at once, and held to the statistics by date: two calls a
day. The statistics by zone are left out: the reference shows the answer by site
in their place, so how a row names its zone isn't known — neither spend nor a
block is by zone, though the click carries it. Nor does the reference show what a
campaign's read answers with: its name, targeting, bid and budget are typed in.

No call lists the sites a campaign excludes: `is_excluded` stands beside a
site's statistics, read over the last 30 days. A site that sent nothing in them
is not spoken of — an excluded one sends nothing, so it drops out a month later,
and a new campaign has none — and is kept as it stands ("What the network's
panel blocked"). A campaign's white or black list, which the panel keeps apart
from the sites it excludes, can't be read either. Sites change a call each.

Neither network writes how often its API may be called: a turn comes every 15
minutes, two calls a second at most.

### PopCash

`PopCashConnector` is built from the API's file (`swagger.yaml` at
`https://docs-api.popcash.net/`), which leaves three things out. It shows a
report's rows by day alone, so that one by campaign says it under `campaign`
and one by website under `website`, each by its number, is the likeliest
reading: any other fails the read with `UnexpectedResponse`, and the class is
where to put it right. It doesn't say that a day is asked for as a start and
an end the same: were the end left out, every day would come empty, which the
first comparison with PopCash's panel shows. Nor does it say what to do with a
report it answers as queued (`isQueued`): the turn fails as one the network was
late for, and the next asks again. The days are GMT, as PopCash says of its
reports (`https://medium.com/popcash/popcash-account-reports-744b4db79d13`).

A key it refuses is told in words (`errors.message`), with a 400 in practice
and a 404 by the file; a campaign refused without a word of the key is taken
for one it doesn't know. The API names no currency, and PopCash prices
everything in dollars.

A campaign's websites are one list, to exclude (`type` 1) or to allow (2,
`Unsupported`). Blocking adds to it (`append`); taking one off writes the rest
without `append`, since no call takes one off, and is judged by the list read
back. The account's blacklist (`/global-blacklist`), which covers every
campaign, is neither read nor written: a site on it alone isn't known here as
blocked. Its limits are by the hour, most of them for each campaign: 60 reports
of one campaign is the least, and a turn asks for one a day it reads, five at
most, so PopCash is asked every 15 minutes.

### TrafficStars

Its report takes one breakdown a call: a call for a day's campaigns, then one
for each that cost something. That one is by ad spot, not by site: a visit
brings both, a spot is one site's, so a site's spend is right through its
spots, while by site every spot of it would get an even share. The day's rows,
and the paid impressions, are therefore by spot (a "zone") with no site named.
The campaigns are asked for without naming any, so that an ID made up in a
click can't get the day refused; what the account's other campaigns cost is
left out.

Both sites and spots are blocked, by number. The API's `exclude` puts them on
a RON campaign's blacklist but takes them from a whitelist, and a whitelist it
empties pauses the campaign: only a RON campaign that lists no site and no spot
to allow is ever changed (`Unsupported`). Sent together, sites are refused
together at worst; then each goes in a call of its own, since a new campaign is
sent every block there is and one may be of a site long gone.

Neither the time zone of its days nor a limit on its calls is documented. A day
is taken for one in UTC, as the API writes its times. For twenty campaigns that
all cost something a turn is 44 calls, 107 with three older days to read and 40
more when the block lists are, half a second apart; it is asked every 15
minutes.

### Kadam

A day's spend is one call, a page of 500 rows at a time: the report builder's
`POST /custom-reports/data` by campaign and site, in UTC because it is asked for
so. `/stats/extended` isn't used: what it answers isn't in the API file, and an
account may not have it. The report's `traffic_macros`, the `macrosId` the block
list takes and the link's `{site_id}` are one number. The report is of the
whole account, checked against its own total and kept for RateGuru's campaigns:
an ID made up in a click can't get it refused.

A refusal comes with HTTP 200, `success` false and `code` 0, a wrong token told
by its words alone; the file doesn't say how a campaign it doesn't have is
refused, so any refusal to read one by its ID leaves that campaign out, and
only a token refused stops the turn. A campaign's countries are those of its
bids. One bid for all of them is read; other bids for other countries, or a
CPA Target campaign's cost of a conversion, are none to show.

Sites are blocked by adding to the campaign's blacklist (`sites`, mode 0), one
with a whitelist (mode 1) left alone. The limit on calls isn't published: for
twenty campaigns a turn is 23 calls, 26 with three older days to read and 20
more when the block lists are, a second apart; it is asked every 10 minutes.

### JuicyAds

Its API (`https://api.juicyads.com/docs/v1.txt`) knows popunder campaigns alone,
changes nothing and has no list of blocked sites. What a campaign cost comes by
day or by site, never by both, so a day is read campaign by campaign
(`SpendDayReport::campaignByCampaign()`): what the day cost, then, where it cost
something, its sites. A visit's site is `{dynamicSITE}`, the report's `site_id`.

A campaign the API doesn't list — a banner's, one made up in a click — is never
asked for: it would be a page not found. A banner campaign in a source whose
spend comes from this API would have no figure, and its clicks would cost
nothing on every day popunders cost something: banners need a source of their
own, as the preset says, where a click costs what `{dynamicBID}` brings.

The API documents no limit and no time zone; its days are taken for US Eastern
ones, in which JuicyAds runs its servers. For twenty campaigns a turn is one call
for their list and up to two for each on each day read — 81, 201 with three
older days — a quarter of a second apart, every 30 minutes, its figures being up
to 30 minutes late.

### TrafficHaus

The advertiser's part of its API (`https://admin.traffichaus.com/api.php`) says
what a campaign cost by day and nothing of a site, a zone or the campaign
itself; it can pause, resume and create campaigns, which is never asked of it.
Its documentation shows no answer, so not one field of a row is known. Asked for
one campaign and one day at a time, a row needn't name either, and all that is
left to guess is the word for its cost: `cost`, as TrafficHaus' panel calls it.
When the first real key brings another, `TrafficHausConnector::costs()` is where
to put it right; until then the key is refused as it is typed in, if the account
spent anything that month, and no day is ever stored as one without spend.

Neither the tokens of its links nor a postback address is published: the preset
leaves them empty. A campaign with its ID typed into its own link is enough for
its spend, which is shared out evenly over its visits ("Spend"), a click
carrying no price. Its days are Pacific ones. A turn is a call for each campaign
and day — 40 for twenty campaigns, 100 with three older days — a quarter of a
second apart, once an hour, no limit being documented.

### TrafficJunky

Two versions of its API run side by side, each asked for what it says: the
first (`https://api.trafficjunky.com/docs/api-docs.json`) what a campaign cost,
the second (`docs/v2/api-v2-docs.json`) what a campaign is, and that its amounts
are dollars. The first's report adds up the days asked for and names no site
and no spot, so a day is asked for alone and its figure is the campaign's: it
is shared out over the campaign's visits by the price each click carried
("Spend"). The preset passes `{BidValue}` for it, the bid for a thousand
impressions, which is as near as TrafficJunky comes to what a click cost. What
a site or a spot cost, and so whether it is losing, is an estimate there.

Nothing is blocked: a campaign has only the `sources` it buys, a list to allow,
and buys every one when it names none. Its bid is a price for each of them and
each country, so it is typed in. Campaigns are read from the list of them, never
by ID: by the file, one the account doesn't have is a 403, as a refused token
is. The time zone of a day isn't documented; it is taken for Eastern, in
which campaigns are scheduled. A turn is nine calls for up to a hundred
campaigns of each type — five days, two types of campaigns, the names of formats
and platforms — every 15 minutes, its figures being up to an hour late.

### Adsterra

A placement is a "zone" here: the one place the report counts by, and the one a
campaign's blacklist holds. The link brings the publisher's site as well
(`##ZONE_ID##`), but no figure and no block goes by it. A day is one report of the whole account, by campaign and
placement, in GMT; it is whole once every row it counts came and the statistics
were last brought up to date (`dbLastUpdateTime`) after the day ended. The
report's `spent` may be rounded a row, so it isn't held to a sum.

A campaign has a price for each country it is shown in. One price for all of
them is its bid; other prices for other countries are none to show.

Blacklist and whitelist are two lists of a campaign, and a campaign that has a
whitelist is left alone (`Unsupported`). A placement is a number, or 32 letters
and digits on campaigns that buy resold traffic; a campaign takes one kind, and
one wrong placement gets a call refused whole, so each kind goes in a call of its
own. For twenty campaigns a turn is 3 calls, 6 with three older days to read and
40 more when the block lists are; the API takes 1,200 a minute.

### Mondiad

What Mondiad calls a zone is a website, and its SubIDs are that website's ad
zones: `[zoneid]` is a visit's site here and `[subid]` its zone. The report
takes one breakdown a call, so a day is a call for the campaigns and one for
each that cost something, by zone ID, the coarser of the two: SubIDs are many
times more rows, and `[bid]` in the link shares a site's spend out over its
visits by what each cost.

A day with nothing in it is answered with HTTP 404 and "No results found…", as
are campaigns the account doesn't have. Only those words are taken for it: any
other 404 fails the read.

A campaign keeps a list of zone IDs and one of SubIDs, each with a mode, and
either is blocked by sending it whole (`POST /advertising/campaign/update`) with
its mode and nothing more. The API's text says an update changes only the fields
sent; its schema calls a dozen others required, which is for a real key to
settle. A list whose mode is `whitelist` is left alone. Zones a campaign takes
from an audience made in the panel aren't told by the API.

No limit on calls is published. For twenty campaigns that all cost something a
turn is 45 calls, 110 with three older days to read and 40 more when the block
lists are, a new session every 45 seconds among them, half a second apart; it is
asked every 15 minutes.

### ReachEffect

It runs on GoAdServer, an ad server sold to networks under their own names, so
the class is named after it (`GoAdServerConnector`): each network of it has the
same API at its panel's address, known by keys that start with `gas_live_` and
by `/api/public/openapi.json` there. Another is a case, a line in the registry
and its entries in the presets.

`{subid}`, the source, is a site here and `{spaceid}`, the ad zone, a zone; the
report groups by both at once, so a day is one call a thousand rows. An answer
names the time zone its days are counted in, and the network publishes it
nowhere: the connector holds each answer to `reports_in`, a guess, and refuses
the account when it connects if the two don't start their days together. Then
`reports_in` and the preset's `reporting_timezone` are to be set to the zone the
network's panel shows. A date the API doesn't take is answered with the last
seven days, so the days it answers for are checked as well.

What a campaign blocks is in filters: one lists some campaigns, or reaches every
one of an ad type, or every one there is. Read, a campaign blocks what every
filter switched on that reaches it holds. Written, only a filter that lists that
campaign alone: a campaign without one gets a new one, always with its ad type
and its own ID, for without either it would block everywhere. A source blocked by
a filter other campaigns share can't be unblocked for one, and its block says
so. A campaign with a filter of what to allow is left alone (`Unsupported`).

A key takes 60 calls a minute. For twenty campaigns a turn is 3 calls, 6 with
three older days to read, and some 80 more when the block lists of both levels
are, 1.1 seconds apart; it is asked every 10 minutes.

### AdOperator

It names one place, the subid, a site here. One report gives a day by campaign
and subid, a thousand rows a call, and is asked for in a set order: by itself it
comes in the order of the day alone, which holds nothing from page to page.

A campaign has one list of subids, to allow or to block, and adding to the one it
doesn't have takes from the other: the list to allow is read before the list to
block, and a campaign that has it is left alone (`Unsupported`). Subids are added
with `PATCH`, and taken off by sending the list whole, since there is no call for
that.

An account that has spent less than $3,000 has "limited or restricted API
access", as the help puts it, and a method closed to it answers 403, as a token
refused does. The report answers for the token, being read first in each turn; a
403 beside it fails only the campaigns' details, or the block lists
(`Rejected`), and the spend goes on.

`old_id` stands beside a campaign's ID; the report, the link's `{campaign}` and
the campaign's address are taken for its ID alike. No limit on calls is
published: for twenty campaigns a turn is 22 calls, 25 with three older days to
read and 40 more when the block lists are, half a second apart; it is asked every
15 minutes.

### Clickadu

Clickadu's help pages say little of its API; the panel's own API page reads two
files that need no key
(`adv.clickadu.com/api/swagger/clickadu/swagger-v2.json` and `swagger.json`),
and `ClickaduConnector` is written from them. It calls `ssp.clickadu.com`, the
address they keep for whatever is no browser.

Statistics take one grouping a call — several need an option the network
switches on for an account — so a day is a call for its campaigns and one for
the zones of each that cost something. They are asked for in UTC; the panel
shows EST until UTC is chosen there, and a campaign's schedule goes by EST
whatever is chosen. While they are rebuilt the answer is `UpdatingState`, asked for again
twice, five seconds apart. A campaign on a test run is asked for with the test's
expenses, as the panel does: should its zones not add up to it, the day stays
open.

Campaigns are read from the list of the account's own, never one by one: one of
another advertiser's — an ID made up in a click — is answered with 403, as a
missing key is. A campaign may bid apart for groups of countries: it then shows
no bid.

`targeting.zone` is either a list of zones to block or of zones to allow
(`isExcluded`); the first is replaced whole by `PUT …/blocked/zone/`, which
clears it with an empty list and answers 304 where nothing changed.

The files count calls by the second, two or three of a kind; a help page of 2022
says 200 an hour. Twenty campaigns that spend take 43 calls a turn, 106 while
older days are read, and 20 more every six hours for the lists: a turn comes
every hour, within either.

### HilltopAds

HilltopAds' help centre describes the calls of its API and shows no answer; it
turns automated readers away, so it was read from copies of 2024 to 2026 in the
Internet Archive. What answers hold comes from elsewhere: `{"status", "errors",
"result"}` from the refusal the network gives without a key, and the balance
with its currency and the statistics' names (`revenue`, `impressions`,
`clicks`, `campaignTitle`, each group's rows by what it is grouped by) from two
open-source clients that say they checked them on real accounts. `revenue` is
what the campaign cost. That a black list is a plain list of IDs is a guess. Each
is read as that and nothing else.

The help spells its parameters two ways (`Date` and `campaignID` in the tables,
`date` and `campaignId` in the examples), and one of those clients found `date`
ignored and yesterday answered in its place: both are sent, and a day is read by
date first, which has to answer for the day asked for. Rows by zone don't say
their campaign, so each that cost something is asked for alone.

`{{zoneid}}` is, by the help's list of tokens, the ID of the traffic source, and
the black list takes the IDs of traffic sources. The network's newer connector
for AI agents names zones and sources apart: should they turn out to be two IDs,
blocks come back refused. A black list may take an hour to change, so
a block stands by the network's answer to the call and isn't read back, and a
zone the list doesn't hold is one it says nothing of (`CampaignBlockList::$named`):
an unblock is sent all the same, and none is taken for let back in in the panel.
One zone the network doesn't know may refuse the call for the others:
they are then sent by halves, until it is alone.

No limit of calls is written: twenty campaigns that spend take 45 calls a turn,
111 while older days are read, and 20 more every six hours for the lists, a call
a second, every 30 minutes.

### Push.House

Written from Push.House's API file (`api.push.house/openapi.json`), its second
version. Statistics take one grouping a call and show a row by date alone, so a
day is one call by date for all the campaigns, whose answer is documented, and a
call a campaign by site, held to it. That a row by site names it `subacc`, as the
grouping does, is a guess: another name fails the read. The panel counts days in
UTC+3 until another time zone is chosen there; they are asked for in UTC.

A campaign's price and its daily limit are given without a unit — the network
sells by the click and by the thousand impressions — so neither is read.

A campaign blocks sites by the audience it points to (`audienceId`), which may
be shared: its sites are a list to block (`black`) or to allow (`white`, never
touched), written back whole with its addresses and retargeting as they were
read. A campaign without an audience blocks nothing and takes no block
(`TrafficConnectorFailure::NoList`): attaching it one is a change of the
campaign, left to the administrator. The account's own black list, on the
panel's profile page, isn't in the API.

No limit of calls is written: twenty campaigns that spend take 43 calls a turn,
106 while older days are read, and 40 more every six hours for the lists, a call
a second, every 30 minutes.

### Youtarget

Written from Youtarget's API file (`advert-cabinet.youtarget.com/api/v2/docs.json`,
in Russian) and its help. A report takes any groupings at once: a day is one
call, of the whole account, held to the report's own total. It asks for no
campaigns by name: what the network says to one of somebody else's — an ID made
up in a click — isn't written. `currency_num` and `timezone` are always sent:
left out, amounts are roubles and days of UTC+3. An account in roubles or euros
would be converted at each day's rate; it is refused instead, by the
`currency_id` of its campaigns, since nothing else says it. A zone's ID is
`source:slot`; `{zone_id}` brings the same in the link.

A campaign's places are countries, regions and cities under one `code`, and a
region's may read as a country's (California's is `CA`): `POST /geos` says which
are countries, and a campaign for anything narrower shows none.

Zones are blocked by the black lists ("filters") linked to a campaign, which add
up; other campaigns may be linked to the same. Zones turned off among a
campaign's coefficients are a list of status `selective_coeffs`. All of them are
read. A block goes to a list of the campaign's own, "Campaign 555: blocked by
RateGuru", made and linked with its first block, so no list of the
administrator's is ever added to. An unblock takes the zone off whichever list
holds it, one that is shared too. A list can't be left empty: it is unlinked
instead, and taken up again by its name with the next block. The coefficients
alone aren't used to block: the network refuses to change them on a campaign it
optimises.

No limit of calls is written: twenty campaigns take 25 calls a turn, 28 while
older days are read, and 60 more every six hours for the lists, two a second at
most, every 15 minutes.

### AdMaven

A sub-source is named with its source before it (`85712_59193`; a direct
source's own is `123456_-1`), so a day's report by campaign and sub-source, one
call, holds both: a source is a site here, a sub-source a zone, each named as
the link's `{:source_id}` and `{:sub_source_id}` name it. A second call says
what each campaign cost, which the rows are held to. Its `redirects` — the page
opened for a visitor — are kept as impressions, since every one is paid for and
meant to arrive.

A campaign's list of sources is one to block or one to allow by `include`,
which the API takes for true when it isn't sent: a block sent without it would
leave the campaign running on that one source. It is always sent false, and a
list to allow is never touched. Several sent in one call and refused are sent
again by halves (`byHalvesWhereRefused()`), since the API doesn't say whether
one it doesn't know gets the others refused. The account's own blocked lists
(Profile → Global Blocked list) are left to its panel.

Its days are UTC ones and its reports go back to the first day of last month:
an older day isn't asked for. The API takes 600 calls a minute, and its figures
change once an hour. For twenty campaigns a turn is five calls, 11 with three
older days to read and 40 more when the block lists are, at most five a second,
every 15 minutes.

### Adexium

A source has one code: six characters for the site, and after them its
placement (`EQL839159017`). The link's only token, `[SOURCE_ID]`, brings the
whole of it, so a placement is what counts as a site here, in the spend and in
the block list, which takes both kinds. A six-character code in the report is a
whole source's figure, which no click names: it is the campaign's, shared out
over its clicks by their price. Its documentation says in one place that the
report by source gives both kinds of codes and shows a short one in another. If
the first real report holds short codes alone, `splitBy=placement` is the split
to try, in `AdexiumConnector::statistics()`.

Statistics take one split a call, and one for several campaigns is refused if
any isn't the account's, so each campaign's day is a call of its own. A
campaign's list blocks or allows (`mode`); RateGuru never sends `switchMode`,
which would turn one into the other. A call to block that names a code Adexium
doesn't know saves nothing, and goes again by halves. A key without the right to
a call is told from a campaign of another account by the words of the 403.

It answers about two requests a second. For twenty campaigns a turn is 60 calls,
120 with three older days to read and 20 more when the block lists are, 0.6
seconds apart, every 15 minutes.

### EvaDav

What EvaDav calls a zone is a publisher (`s123`) and what it calls a source is
one of that publisher's (`s123_abc`). They are a site and a zone here, and the
link's `{ZONE_ID}` and `{SOURCE_ID}` bring them so. The report by source, asked
for each campaign that cost something, says both. Sources alone are blocked: its
panel adds them from its own statistics by source, and nothing says a
publisher's number would do.

A campaign blocks by the audiences it names (`audiencesBL`), each a list any
other campaign may name too. RateGuru reads them all, and adds to one of its
own for that campaign ("tits.guru: blocked in campaign 123"), which it makes and
has the campaign name beside the others with its first block; the audiences read
are sent back as they were. So a list shared with a campaign RateGuru doesn't
know of never blocks there what was blocked here. A source unblocked comes off
whichever of the lists holds it, a shared one for all its campaigns. An own
audience taken from the campaign in the panel isn't put back with what it held:
the next block makes another. One made just before a call failed is left behind,
named by no campaign.

A popunder campaign's price is said to be `cpm` while its examples and least
bids are for a single view: a campaign's bid is typed in. Neither the time zone
of a day nor the limit on calls is documented; a day is taken for one in UTC.
For twenty campaigns that all cost something a turn is 43 calls, 106 with three
older days to read and 40 more when the block lists are, half a second apart,
every 15 minutes.

### RichAds

A site is a string of 32 characters everywhere: in the link's `[SITE_ID]`, in
the report and in the list of blocked sites. A day is asked for by campaign,
then each campaign that cost something by day and site: with those two
breakdowns the answer is a list of rows, with one alone it would be an object of
them. It holds 10,000 sites at most, the ones that cost least left out, which
shows as a day that doesn't add up to what the campaign cost, and stays open.

A campaign's blocked sites are written whole (`PUT …/sources/blocklist`), and
the answer is the list as it now is. One ID of another length, or given twice,
gets the whole list refused, so neither is ever sent. A campaign with a target
CPA has its sites chosen by RichAds and refuses every change (`Rejected`). In
the panel a publisher's ID can be on the list too: it is read as any site.

A campaign's country comes by three letters, which ICU turns into two. A
popunder's price token is left out of the preset, since RichAds' help calls it
the price of a click and its FAQ the price of a thousand.

Neither the time zone of a day nor the limit on calls is documented; a day is
taken for one in UTC. For twenty campaigns that all cost something a turn is 43
calls, 106 with three older days to read and 20 more when the block lists are,
half a second apart, every 15 minutes.

### BidVertiser

Its API (`https://api.swaggerhub.com/apis/BidVertiser/Advertisers/2.5-oas3`)
gives one report of a type an hour for each campaign, and none by day. What
every campaign cost is one report, so a turn asks for it once, for one day
(`days_a_turn` 1), and comes every 65 minutes: today and yesterday are each
read every other hour, every third while older days are read. A turn is two
calls, whatever the number of campaigns, and one more a campaign when the block
lists are read; the token takes 1,150 an hour, 115 once the account is out of
money.

The report by source is left alone. It comes a hundred sources a page, each
page a report of its own, and leaves out those with fewer than ten visits unless
asked otherwise. The preset passes `{BV_BID}`, the bid each visit is charged by,
and the day is shared out over the campaign's visits by it ("Spend"): what a
source cost is right but where it has a bid of its own in BidVertiser's panel.

Blocked sources, sites here, are a list replaced whole, and "targeting calls are
limited to 1 call per hour per campaign". The file doesn't say if a read counts,
so it is counted: a list is read, and written an hour later ("Lists sent
whole"). A write is answered with the list as it then is, so none is read after
it, and the next change within the two hours is written from that answer. Nor is
it said how the sources of a list are separated: the file's other lists are by
commas, while the panel's own box takes one a line. A list is taken for one by
commas or not understood, and then never written over: the source's Blocking
pane says whose couldn't be read. A campaign's white list is another list, which
RateGuru neither reads nor changes. The campaign's own Auto Optimization adds to
the same black list, so what it adds between the read and the write is lost
until it adds it again.

A refusal comes with HTTP 200 (`BDV_API.ERROR`), and by the file with a 403 for
anything: a key is told from a limit by the words. The time zone of a day isn't
documented; it is taken for GMT, in which campaigns are scheduled.

### TrafficShop

A site has two names there: the report counts it by a number (`siteId`), the
black lists hold its domain. The report can be by `referrerDomain` too, but that
is the page the visitor came from, hidden by some and forgotten after 30 days,
and not said to be the site's own. So the link brings both, `{site_id}` as a
"zone" and `{domain}` as the site: spend is filed by the number, which is one
domain's, and a domain's spend is that of its visits. A day is one call, a
thousand rows a page, of the whole account, checked against its own total and
kept for RateGuru's campaigns, in the Amsterdam time TrafficShop counts in.

Domains are blocked by black lists with a name of their own, attached to
campaigns in the panel: the API makes lists, adds to them and takes off them,
but no call attaches one. What a campaign blocks is what all its lists hold; a
domain added goes on the first of them, one taken off comes off each. A list
shared by several campaigns changes for all of them. A campaign without a list
blocks nothing, and a block sent to it fails (`TrafficConnectorFailure::NoList`)
rather than make a list that nothing would use; one with a white list is left
alone (`Unsupported`).

How a campaign it doesn't have is refused is documented as "4xx": any refusal to
read one by its ID leaves that campaign out. No limit on calls is documented:
for twenty campaigns a turn is 22 calls, 25 with three older days to read, and
when the block lists are, 20 more and one or more for each list, half a second
apart; it is asked every 15 minutes.

### EroAdvertising

Its API takes 100 calls an hour for a key from one address, so it is asked every
hour for one day's spend (`days_a_turn` 1): a report of what each campaign cost,
then one for each that cost something, by ad space (a "zone"). For twenty
campaigns that all cost something a turn is 21 calls, up to 8 for the lists of
campaigns, and one when the block lists are read; a block sent to all of them
is 20 more, and 40 when something is also taken off.

Almost every call wants the type of ad (`adtype`), which a campaign's ID doesn't
tell: the campaigns are listed by type, one call each, until those looked for
are found. A type without campaigns is answered with an error, so any refusal
there but of the hash, or of a call too many, is a type without campaigns.
Whether two types may give one ID to two campaigns isn't documented; such a day
is refused.

Ad spaces are blocked by filters (`adspaceblockfilters`), which are the
account's, a type of ad's, or name campaigns. The first two are neither read nor
written: a space on them alone isn't known here as blocked. RateGuru adds to
the filter that names the campaign alone, and makes it, titled with the site's
name and the campaign's ID, where there is none. What is let go comes off every
filter that names the campaign, so off a filter that names others too, for them
as well. What was added is judged by the filter the call answers with, to spare
a call; what was taken off, by the filters read again.

Refusals come with HTTP 200, in three shapes: a line of text, as its API answers
today, an object with a `message`, as its page says, and `error` in place of
`errors` for a call too many. A wrong hash and a call too many are documented;
the refusal of an address it wasn't told of isn't, so whatever is refused while
the hash is typed in is taken for that. The time zone of a day isn't documented
and is taken for Amsterdam's, the network being Dutch by origin: compare the
first closed day with its panel.

### MyBid

A report takes one breakdown, or one mix of three, by country, source and
campaign (`country_source_campaign`): a day is one call with it, its countries
added up. What MyBid calls a source is a site here. The report is asked for by
campaign, and how it answers for one the account doesn't have isn't documented,
so the account's campaigns are listed first, once a turn, and only those asked
for: a campaign gone from that list has no figures any more. A report whose rows
don't add up to its own total isn't whole, and its day isn't closed: whether a
long one is cut short isn't documented.

An answer says how it went in its `code`, whatever the HTTP status: 204 is
nothing found. A change of several campaigns (`/campaigns/multiupdate`) answers
with a sentence alone, and is judged by the list read back. That call is used
for one campaign at a time, because it adds or takes off entries where the
campaign's own replaces the list; a black list sent by it clears a white list,
so a campaign with one is left alone (`Unsupported`). An entry with a dash is one
spot of a source, or a range of them, by different places of the documentation:
it is neither shown nor touched.

A bid is read for the formats sold by the click alone (popunder, in-page push,
push): the API doesn't say which campaigns are bought by the thousand. A key
lives one to six months, as chosen when it is made, and the answer doesn't say
which: `key_lives_days` is the six, and the credential's help asks for them. The
time zone of a day is taken for UTC, by which hourly budgets and schedules go.
No limit is documented: for twenty campaigns a turn is 23 calls, 26 with three
older days to read and 20 more when the block lists are, half a second apart; it
is asked every 15 minutes.

Its tokens are written `{%campaign_id%}`, whose `%ca` reads as an encoded
letter: the check of a link (`LinkInspector`) keeps a value that decodes to no
text as it was pasted.

### RollerAds

What it calls a feed is a site here, `{feedId}`, and its zone a zone. The report
takes one of a few fixed breakdowns, `campaign-zone` the finest that names the
campaign: a day is one call for the whole account, its rows by zone with no feed
named. A click brings both, so a feed's spend is its zones'. The rows don't say
their day.

A campaign keeps what it allows and what it blocks, zones under
`targetings.zone` and feeds under `targetings.account`, and one that lists
anything to allow is left alone (`Unsupported`). `POST /campaigns/{id}/zone`
takes `allow` and `deny`, without saying whether they take the place of the
campaign's lists or are put beside them. The whole list is sent, which blocks
the same either way; were it put beside, a zone let go would stay blocked, and
the list read back says so.

A token it doesn't know is answered with HTTP 200 and `is_logged_in` false. How
a campaign the account doesn't have is refused isn't documented: campaigns' own
details are read only for those in the account's list, and a 403 to one asked by
its ID, which a click may have made up, is taken for the campaign's and never for
the token's. For twenty campaigns a turn is 24 calls, 27 with three older days to
read and 40 more when the block lists of both levels are, a quarter of a second
apart; it is asked every 10 minutes, and the API takes 300 calls a minute, 45 of
them for statistics.

### Galaksion

Its API file (in the page at `https://ssp2-api.galaksion.com/api/v1/doc`) calls a
report's rows objects and no more. That one holds `campaignId`, `zone`, `money`,
`clicks` and `impressions`, and that a day is asked for with its hours and an
order, is from the client of a tracker that ran on a live account
(`github.com/fenjo26/Orbitra.link`, `GalaxionEngine.php`, October 2026): any other
row fails the read with `UnexpectedResponse`. Nothing says which time zone its
days are in. UTC is a guess, and the first comparison with its panel's hours
settles it: `reports_in` and the preset's `reporting_timezone` are then to be set
to the panel's.

A campaign's zones are one list, to exclude or to allow (`Unsupported`), and it
is written by an edit of the campaign (`PATCH /advertiser/campaigns/{id}`). An
edit changes the fields sent, by its name and by that client, which sent the
name and the zones alone; the file wants the ID and the ISPs as well. So the zones
go with those, and with whatever else narrows the campaign and the edit takes,
as it was read; what is empty is left out. That client also found that the whole
targeting sent back is refused on CPA campaigns: such a refusal is `Rejected`,
and changes nothing.

A GET without a JSON content type is refused with a 400. A campaign's countries
are those of its rates in force; one rate for all of them is its bid. Reports are
limited to 70 an hour, and campaigns by a number it doesn't write. For twenty
campaigns a turn is 22 calls, 2 of them reports, 25 and 5 with three older days
to read and 20 more when the block lists are, two seconds apart; it is asked
every 15 minutes.

### PropellerAds

Its API file (`https://ssp-api.propellerads.com/v5/docs/adv/specs.yaml`, an index
of files beside it) says that a row's fields depend on what the report is grouped
by, and lists none of those. That a zone is `zone_id`, and that `money` is what a
row cost, is from the clients of trackers that ran on live accounts
(`github.com/fenjo26/Orbitra.link`, `PropellerAdsEngine.php`, October 2026). A row
has `spent` as well, without VAT, which the file's examples round to a tenth of a
cent, more than many a zone costs a day; `money` has six decimals. Whether VAT is
in it isn't said: on an account that pays VAT the first day compared with the
panel shows it. The rows are held to the report's own total. The panel shows days
in EST unless it is asked for others, and the API too: it is asked for UTC ones.

Up to a hundred campaigns come in one call, and their rates in another, whose
countries are taken for those they are shown in. A campaign's format is a number
whose meaning isn't documented, and its devices would take a call each: both are
typed in.

Zones are added with `PATCH` and taken off by sending the list whole (`PUT`),
since there is no call for that; 5,000 at most. A campaign with zones to allow is
left alone (`Unsupported`). Its subzones have a list of their own, and the report
isn't asked for them: a zone forbidden takes them with it. A campaign archived
there answers a change with 403, as a refused token is answered: beside the
report it is the campaign's alone (`outsideTheReport()`). The file names no way a
campaign the account doesn't have is refused, only a 400 for an ID it doesn't
take: read by its ID, one refused with 400, 403 or 404 has no list.

It takes so many calls a minute without saying how many. For twenty campaigns a
turn is 4 calls, 7 with three older days to read and 40 more when the block lists
are, half a second apart; it is asked every 10 minutes.

### Adcash

It has two APIs, each with a token of its own: the reporting one says what a day
cost, the client one what a campaign is and which zones it excludes. Either token
opens a session of 15 minutes, kept beside it under the name of its API, so that
both go through `SignsInForASession`. The full reference
(`adcash.myadcash.com/docs/client-api`) is closed without an account: the class
is built from the help (`https://support.adcash.com/en/categories/50-client-api`
and `/articles/38-advertiser-reporting-api-v-2`), and does nothing the help
doesn't show.

A report takes two breakdowns at most, so a day is asked for alone, by campaign
and zone. The answer says its days, its time zone and its currency, and is
refused when one of them is another: an account in euros is `Currency` at any
time, not only as it is connected. `[mzone]` is the zone the report counts by and
a campaign excludes; `[zone]` adds the system and the browser, which Adcash calls
a source. The help doesn't show a row by zone, nor the most rows a page may have:
a hundred are asked for at a time.

What a campaign is targeted by is a list of rules, those of zones `type_id` 41.
One to include zones leaves the campaign alone (`Unsupported`); one to exclude
them in a single country, which Adcash's own rules may make, isn't a block of the
campaign and isn't read as one. Zones are excluded with `POST` and let back with
`DELETE`. Adcash keeps them in a zone list it makes by itself, "Client API…".

For twenty campaigns a turn is 44 calls — 2 sign-ins, a report for each day, 2 for
each campaign — with 3 more for older days, 20 more when the block lists are read,
and one for each hundred rows a day has beyond the first. A token takes 60 calls a
minute: they are 1.1 seconds apart, and it is asked every 15 minutes.

### ClickAdilla and Onclicka

One software under two brands: both panels load the same script, and Onclicka's
API host is an alias of ClickAdilla's servers. The API file (`docs/api.json`) is
shown in the panel to those signed in and names ClickAdilla's address alone, so
that Onclicka's answers the same is inferred, which its first key settles.
`ClickAdillaConnector` serves both; the registry gives each its address.

Statistics take one breakdown a call: a call for a day's campaigns, then one for
the sites of each that cost something. The report calls a site by its domain, and
`[DOMAIN]` in the link is the domain of the page that sent the click: the two are
taken to be written alike, which the first compared day shows. `[SPOT_ID]`, the
place on the site, is a visit's zone, and no figure goes by it.

Spots are blocked, and sites by no call. `POST /campaigns/{id}/targets/spot` takes
spots and whether they are to block or to allow (`accept`), is answered with
nothing, and no call shows what a campaign has: its lists are replaced unread, to
block, once an administrator lets RateGuru do it ("Lists sent whole"). The panel
keeps a campaign's spots as one list with one `accept`, set as a whole, and has
another call of its own that adds; so this one is taken to replace, which the
file doesn't say. The panel blocks no spots on a campaign with a list to allow, on
a flat deal, or of a format without them; the API tells none of the three. A spot
has two numbers: the panel shows, and `[SPOT_ID]` is taken to bring, its
`tds_id`; the call takes its `id`, asked for by the other (`POST
/spots/collection`), as the panel does before it blocks. A spot that isn't known
there is left out, or found by halves where it gets the rest refused; one that was
known when it was blocked and no longer is fails the change instead, since left
out of the list it would be let back in with nobody told. The list
goes in the address, which a server takes some three hundred spots long: past
that the block says the list is full (HTTP 414).

No limit on calls is published. For twenty campaigns that all cost something a
turn is 44 calls, 107 with three older days to read, a second apart; it is asked
every 15 minutes.

### TwinRed

Its API file, too, is shown to those signed in (`control.twinred.com/docs/api`).
The report takes several dimensions at once and tells no total, so a day is two
calls: by campaign and site, and by campaign alone to hold the sites to.

It has four words for where a click came from: `source_id`, `source`,
`source_site` and `domain`; the link has `{source}`, `{sourceName}`,
`{sourceSite}` and `{domain}`. Whether `{source}` brings the first or the second
isn't said — the first, going by how both name a campaign. So a site is
`source_site`, which only `{sourceSite}` can bring, and `{source}` is a visit's
zone, with no figure of its own. The API has nothing of the sites a campaign
allows or blocks, so none is blocked.

`{cost}` is explained in TwinRed's panel alone, so the link leaves it out: a
site's spend is shared out evenly over its visits. The days are taken for UTC
ones, as its panel's reports are. For twenty campaigns a turn is 5 calls, 11 with
three older days to read, and one for a new session every hour, half a second
apart; it is asked every 10 minutes.

### AdsCompass

Its API file ("ADMY API v3", after the panel's maker) opens in the panel once
signed in, and says little of what it names. The rest is from the script of the
panel's own page (`https://platform.adscompass.com`), which shows the same
fields: `balance` in a report is the spending and `price` the revenue of the
conversions, which taken for the cost would look right enough; the kinds of
lists; the numbers of formats, devices and ways of paying; the link's tokens, in
the form of a creative. The postback's domain is filled in by the panel;
`clickco.net` is the one a tracker's guide names
(`https://cpvlab.pro/docs/integrations/adscompass-integration.html`).

A day is a report of every campaign of the account, held to its own total, then
one by source, a site here, for each campaign that cost something. A day is asked
for as a start and an end the same. The file names no time zone of a report: the
panel counts and writes its days in UTC, and so they are taken.

What a campaign blocks is in lists it has, "optimization lists", each of them a
text of a source a line written whole, and "smart" ones, which take and drop
single sources. One setting, `optlist_source_id_type`, says whether all of them
are to allow, which leaves the campaign alone (`Unsupported`), or to block; that
it goes for the smart ones too is how the panel has it, with one switch over
both. No call says which campaigns have a list. RateGuru reads them all and
changes only a smart one of its own for each campaign ("tits.guru: blocked in
campaign 123"), made with its first block and never cleared by itself
(`period_clean` 0, a smart list's other values being the days it is cleared
after): what another list blocks can't be let go from here, and its block says
so. It is given to the campaign by an edit of the fields that differ alone: the
panel changes a price that way, so what isn't sent stays as it was. A list of its
own taken from the campaign in the panel isn't put back: the next block makes
another. A list made just before a call failed is left behind, with no campaign.

The panel has a setting to send a campaign's creatives back to moderation when
its filters change. Whether it is on, whose it is to switch, and whether a list
given to a campaign counts for such a change is for a real account to show; that
a source put on a list the campaign has already doesn't is only likely. The one
edit a campaign gets is its own list, with its first block; every later one is on
the list. A list of that name the campaign has already is taken for its own, so
one made in the panel before the campaign starts spares it the edit.

A POST reads there and a PUT changes; `PUT /campaigns/{id}/balance/…`, which
moves money, is never called. Neither how a refusal looks nor the limit on calls
is documented. For twenty campaigns that all cost something a turn is 43 calls,
106 with three older days to read and 40 more when the block lists are, half a
second apart, every 15 minutes.

### Clickaine

Written from the API file Clickaine's panel shows to an account, and from the
panel's own script, which calls the same addresses: the file shows what a report
adds up to and never a row. A day is one report by campaign and source, 300 rows
a call, held to `overallTotal`, which is of every row while `total` is of those
shown. The panel groups by one thing and a time at most; that `campaign,source`
answers with `campaignID` and `pageHostID` on each row is taken from the rows of
each apart. A source is the host an ad was shown on: `{hostId}` in the link,
`pageHostID` in the report, `hosts` in a filter, and a site here. It has a row
for each publisher it was bought from, added up. The file spells the time zone
`timeZone` and the script `timezone`: UTC is sent under both names.

What a campaign blocks is in its own rules, which no call changes, and in
filters (`targets`) that any number of campaigns may name: read, all of them.
Written, only a filter that no other campaign of the account names. A block goes
to one of those that allows nothing, else to a new one, made with a name of its
own ("RateGuru campaign 555 …"), found by that name since making it doesn't say
its number, and named by the campaign beside the filters it names already. What
a shared filter blocks can't be let go for one campaign, and its block says so. A
campaign that lists sources to allow, by itself or in a filter, is left alone
(`Unsupported`). A filter made just before a call failed is left behind, named by
no campaign. The panel keeps the sources of a mainstream campaign in a list
apart: one whose own rules allow the category `mainstream` alone is read and
blocked by `mainstreamHostIDs`, any other by `hosts`.

No limit of calls is written: twenty campaigns take four calls a turn, seven
while older days are read, and one more for each 300 rows a day has beyond the
first; and every six hours two for each filter a campaign names, 40 where each
has one. They are two a second at most, every 15 minutes.

### Yeesshh and EZmob

Both run on AdKernel, an ad server sold to networks under their own names, so
the class is named after it (`AdKernelConnector`): each network of it has the
same API under its panel for advertisers, its help at `api/help` there. Another
is a case, a line in the registry and its entries in the presets. The key is a
user token, not the account's password.

A publisher's feed is a site here, and a zone is a feed's SubID written with the
feed before it, `1011.abc`, as a campaign's blocklist has it: two feeds may have
the same SubID. The link says it with two tokens joined,
`{pubfeed}.{subid}`, which count as one (`LinkTokenDetector`). `{original_subid}`
isn't the report's `pubsubid`, by EZmob's words "not limited". Traffic a feed
gave no SubID of is the feed's own figure.

One report gives a day by campaign, feed and SubID (`AdvertiserReports`): a
popunder is bought from feeds and counted by its click, by EZmob's guide to its
reports. The other one (`CpmAdvertiserReports`) is of ad zones, which banners and
video are bought in: it names no feed, and isn't said to hold what the first one
does or not to, so the two are never added up. A campaign bought there has no
figure here. The help shows no report's answer. An empty one was seen on
Yeesshh's server; what a row calls its campaign and its feed is an open-source
client's word.

The two helps are of different ages. Yeesshh's, of December 2026, is of version
6: a campaign has `feed_block_list` and `feed_allow_list` beside the older
`feedlist` with its mode, ALLOW or BLOCK. EZmob's, printed in July 2025, is of
version 4: `feedlist` alone, its mode WHITELIST or BLACKLIST. Each is asked by
its own version, and which lists a campaign has is read from the answer:
Yeesshh's server gives every one of them to version 4 as well. Both
lists block where there are two; a block goes to `feed_block_list`, and a line is
taken off `feedlist` only once the other doesn't hold it, since the two may be one
list. A list of what to allow leaves the campaign alone (`Unsupported`). A line
`.abc`, a SubID of any feed, blocks no one place: it is neither shown nor
touched. What an offer switches off by itself, and the account's own blocklist
for every campaign, aren't read.

Days are Pacific ones: EZmob's panel counts by them, and Yeesshh's agreement does.
The report is asked for them (`time_zone`), which EZmob's print doesn't name:
Yeesshh's server takes it in version 4 too, and refuses a filter or a zone it
doesn't know with a 400, never passes over it.

No limit of calls is written: twenty campaigns take three calls a turn, six while
older days are read, and 40 more every six hours for the lists, two a second at
most, every 15 minutes.

### TrafficHunt

Its nine Swagger files open without a login
(`https://adv.traffichunt.com/apiv3/v3/swagger-ui.html`). They name the fields
and leave out what most are of; the panel's own script, which calls the same
addresses, is where the rest is from. The API answers only the addresses its
manager put on a list.

There is no key: `POST /auth/stat/login` takes the account's login and the MD5
of its password. The sign-in puts the MD5 in the password's place in the
connection's credentials before it calls anything, so the password itself is
never stored. The MD5 is worth as much: whoever has it signs in as the owner, to
the campaigns, the money and the profile, so it is kept as every secret is. Once
the password is changed there, it is refused.

A report's `revenue` is the network's, which is what the advertiser paid: the
panel shows it as "Spend ($)", and works out the CPM and the CPC from it. `cost`
and `paidCost` are of what publishers get out of it, the latter being what their
own report asks for, and `requestsCost` isn't explained: taken for the spend,
each would look right enough. A day is one report of every campaign of the
account by ad space, asked for with the groupings the panel asks for together,
since the file doesn't say which column a grouping fills. It comes whole, with
no pages, and is held to its own total. `onHold`, a report the network holds
back, is a network that can't answer yet: its rows are not read, and no day is
passed over.

An ad space is a site here: `aid` in the report, `[source_id]` in the link ("the
AdSpace ID", by the panel's list of macros), `id` in what a campaign excludes.
The panel's reports call by the same words, "Source ID", the feed that sold the
ad space where one did, and the ad space its subsource: should the link bring
the feed's number for such traffic, its clicks match no row, which the first
compared day shows. A row that names a feed and no ad space is the campaign's
own. A SubID is reported on too, and blocked only by saving the campaign whole,
which is never done: it isn't read.

The link names the campaign with `[camp_id]`: TrafficHunt's site calls it "a
unique identifier for your ad campaign"
(`https://www.traffichunt.com/how-to-use-macros-for-optimizing-your-traffichunt-ad-campaigns/`),
and the panel's list of macros leaves it out. Should it come unfilled, the click
counts as one of no campaign, which "Check a link" shows, and the campaign's ID is
typed into its own link instead.

To exclude an ad space takes it out of the campaign, and to let it go puts it
back in, by the file's own words. On a campaign for all zones (`RON`) that is
all there is to it: it buys every ad space it doesn't exclude. One for target
zones (`PerSite`) buys the ad spaces it lists, and letting go of one it never
listed, blocked there for another campaign's sake, would start to buy it: such a
campaign is left alone both ways (`Unsupported`), and so is a block of
RateGuru's on one switched to target zones since. `POST /campaign/{id}/exclude`
isn't used: its `enabled` is described as the ad space being on in the campaign,
and in the panel's script is its being on the blacklist.

`[cpc]` brings a price with a comma in its example, `0,003`, which a click is
read with as with a point. Days are taken for UTC ones: the panel has a
campaign's hours in UTC, and the file's own examples of a period begin at
midnight there. Dollars: the panel opens every account in them, invoices alone
may be in euros, and a sign-in that names another currency is refused.

Neither the life of a session nor a limit of calls is written. One is used for
half an hour, or until a 401. For twenty campaigns a turn is 22 calls, 25 with
three older days to read, 20 more when the blacklists are, and a sign-in every
other turn, half a second apart, every 15 minutes.

### PopAds

A campaign's details are under `campaign` of `GET /apiv2/campaign/details/{id}`,
whose `data` is always null; an answer without it is refused. Its devices are
typed in: PopAds gives form factors as numbers without documenting their names,
and none for a campaign narrowed to phones by its operating systems.

PopAds replaces a campaign's website list whole and refuses one to exclude
without a site (a validation error, which PopAds sends with HTTP 500): the last
site taken off turns the campaign's targeting off (`mode=none`) instead, and a
list shared through `global` targeting that would be left empty is left alone
(`TrafficConnectorFailure::SharedList`). A campaign with its targeting off
excludes nothing, whatever sites PopAds still keeps saved for it: a block
added there is the only site the list then excludes — the saved ones are
never excluded again — and taking one off writes nothing. An error PopAds explains in an
`errors` list is a refusal (`Rejected`), whatever its status — never an API
that is down. A list read without its sites, or with an entry that is no
site ID (`UnexpectedResponse`: never a blank read as every site taken off),
or a campaign listing what to allow rather than what to block
(`Unsupported`), is never rewritten; the answer to a change is judged by the
site IDs it holds, any other entry left out, so a change that went is never
taken for one that didn't; reading
the lists alone leaves such a campaign out, as it does one the network
doesn't know. A change is judged site by site, or zone by zone, from the
list the campaign reads back ("Blocking").

## Sync

`traffic:sync-networks` is the one process that calls networks' APIs: waiting
blocks first, then each connection due — every five minutes, or as often as the
network's description says (`sync_every_minutes`) — today and yesterday's spend in the network's day, a day closed once its figures came
whole, up to 30 days back after connecting, three older days a turn. A network
asked for fewer days a turn (`days_a_turn`) is asked for today, yesterday and one
older day in turns (`day_turn`), which only a day read moves on: a turn that came
late or failed skips none. The same turn reads the campaigns' own details,
only for campaigns RateGuru saw a click of, so a new campaign is named within
minutes of its first click; and every six hours (`block_lists_read_at`) each
running campaign's block list, read and never written
(`ReadTrafficBlockListsAction`, "Blocking"), but for a campaign its network
was called about too lately to be called again, whose list was seen then. A list that can't be read — an
answer of a shape RateGuru doesn't know, the API down for that call — changes
nothing and fails nothing but itself: the other campaigns' lists are read and
recorded all the same (`BlockListsRead`), but for those after an API that is
down, slow or busy, which wait for the next read rather than cost a call each
that would fail the same way. The first such failure is reported and kept on
the connection — why (`block_lists_error`, a `TrafficConnectorFailure`) and
whose list, by the network's campaign ID (`block_lists_error_campaign`, which
the connector names on the `ConnectorException`) — until the next read reads
the list again and clears it once it goes through; the source's Blocking pane says "Couldn't
read EU popunder's block list at 17 Nov 12:00: …" until then, while the API
stays connected — disconnected, nothing reads it again. A key refused
there fails the connection as anywhere else. Each turn then queues
RateGuru's own blocks for the running campaigns they are missing from
(`QueueMissingTrafficBlocksAction`, "Blocking"), so a campaign that has just
had its first click is sent them within minutes. The same figures again
change nothing: a day is
shared out over its visits again only when the network's figures for it
changed. A connection is taken by one run before it is read, for half an
hour, so a network slower than the schedule's lock is never read by two at
once. Failures wait longer each time, never less than the network's own
interval; a refused key, an account not in dollars or five failures running need the administrator.
Campaigns' details that can't be read — an answer the site doesn't understand —
cost only themselves: the spend is kept, the blocks go on, and the source's
editor says why (`last_error` on a connection still connected). So it does when
an unverified connector's network names no spend for yesterday though 20 clicks
or more came (`NoSpend`): the day isn't closed on its own, only by a later one
that is, since a day asked for in a way the network takes for another comes back
just as empty. A day a network says cost something and gives no row of keeps the
figures it had.

A connector that `ReadsImpressionsByCountry` (PopAds) is asked for the same
days by country, after the turn's spend is stored, into
`traffic_spend_day_countries`, and for three older days a turn from the first
day the API reported (`country_cursor`). That table is never counted as spend.
A failed or unreadable country report keeps the figures already there and
leaves the cursor, and does not count as a failure of the connection.

## Blocking

Sites and zones are blocked by hand — marked here, their IDs copied for the
network's list, and called marked, never blocked, on every screen — or queued for
the API and applied per campaign. Sites & zones says which of the two becomes of
the ticked rows before Block is pressed (`TrafficSourcesView::blockGoes()`). A click the network
still sends an hour after a block is counted. `BlockJudge` calls a site bots,
losing (judged only once 30 accounts are measured) or off to a weak start by
its last 30 days, a pure function of the site's figures, its source's
figures over the same window and the thresholds that apply:

- **Bots**: at least `block_bot_clicks` clicks, and fewer opened the page than
  `block_open_below` % *and* than `block_open_below_average` % of the source's
  own average over the same rows the judge reads — the lower share is the
  line — or fewer than `block_open_floor` % whatever the average: the line is
  `max(floor, min(absolute, relative × average))`. Pop traffic opens the page
  far less often than a banner, so the same absolute share would call a whole
  pop source bots: averaging 40 %, its sites are bots under 20 %. The floor
  (5 % to start; 0 turns it off) catches what a share of the average can't: a
  source that is nearly all bots averages too little to hold its sites to
  anything, and a source with a single site can never fall below a share of
  itself — yet a site that opens the page that rarely never pays back on pop
  prices, bots or not. A floor above the absolute share lifts the line above
  it too. A source with no clicks to average is held to the higher of the
  absolute share and the floor; one none of whose clicks opened the page
  holds its sites to the floor alone, and with the floor off none is bots by
  this rule. `BlockJudge::openBelowFromFloor()` and `openBelowFromAverage()`
  say which of the three the line came from, so the badge's tip and the
  source's Blocking pane name it.
- **Losing**: ROI below `block_roi_below` % once the site has cost enough:
  `block_target_multiple` × the target price of an account of the campaign
  its clicks came through (a site in several campaigns takes its source's),
  else of its source (`target_cpa`), else `block_min_spend` spent or
  `block_min_clicks` clicks. Only once the worth stands on 30 accounts, and
  not before `block_grace_days` days after the site's first click in the
  rule's 30 days (`MIN(arrived_at)`; the rule reads it in the same pass as
  its figures): accounts confirm within 7 days, and the worth already counts
  what the steps reached are expected to bring. A site first clicked on the
  window's first day waits for no days — the window can't see further back,
  so it was most likely there before it opened, and counting from there
  would keep a long-losing site waiting for ever once the days come near
  30. A site that would be losing inside those days is `waiting` — Below
  the line in Sites & zones, a "Judged from …" badge, never blocked. The
  report judges its period's figures but takes each site's and zone's first
  click from the rule's own 30 days (`TrafficReportQuery::firstClicks()`,
  one grouped read a render), so a short period never shows a long-running
  site as new.
- **Weak start**: whenever the money doesn't judge the site — below its
  spend to judge (`block_min_spend` or `block_min_clicks`, or its target
  multiple) or while the worth isn't measured — at least
  `block_start_clicks` clicks and, of those who opened the page, the game
  started below `block_start_percent` % as often as on the source. Bots and
  a weak start wait for neither the days nor the target; once a target is
  reached and the worth is known, the money's verdict takes the place of a
  weak start. Pop traffic brings few accounts, so the worth can stay
  unmeasured for months while a site costs far more than its gate: it is
  held to its start all that time rather than left too early to judge.

`BlockRule` holds the thresholds: the general ones on `traffic_settings`, and
a network source's own — the same column names on `traffic_sources`, null
keeping the general one — merged per source (`BlockRule::effective()`), with
one set of validation rules for both editors. The rule, Sites & zones, the
report's tree, Worth blocking and Campaigns' counts judge each site by its own
source's thresholds and target, row by row in a view of every source; each
badge's tip names the values that applied, the source's average among them.
`traffic:block-losers` queues bots and losing ones by itself
every five minutes for an active source set to, with a verified API that
blocks its level: only those with a click in the last 3 days, the most spent
first, within the source's daily cap (a UTC day), never one blocked or queued
already, nor one an administrator unblocked in the last 30 days — in RateGuru,
or by taking it off every campaign's list in the network's own panel, as a
read of the lists saw it (below). An administrator can still block it again.
`traffic:sync-networks` applies them within a minute. A run with no such
source reads no figures. `TrafficBlocksQuery` reads what the rule and a
source's Blocking pane share: the source's blocks counted by level, maker and
network state in one query, the rule's blocks today, the sites and zones
unblocked lately (`unblockedLately()`: an administrator's `unblock` entries in
`traffic_block_events`, and the `gone` entries of `network_panel` a read wrote
for what was taken off every list) and the accounts the worth stands on; and
the running campaigns RateGuru's own blocks are still to be sent to
(`missingFromCampaigns()`, below). The rule's blocks today are summed from its own `queued` entries in
`traffic_block_events`, which an unblock leaves in place, so a block taken off
again never frees room under the cap the same day. Sites & zones lists a block
in force that sent no click in the period too, with no figures, while the
filters go no narrower than the source, so its Blocked segment matches the
pane. Its Select all ticks every row that matches, however many; Block and
Push again split the ticks by source and level, and each group into batches
of `BlockTrafficRefsAction::MOST_REFS` (200), the most the action takes at a
time, each batch its own transaction and line of the log. When the rule last
ran is kept in the cache (`TrafficSetting::blockRuleRanAt()`), not on the settings row, whose saves are
held to their `lock_version`.

### Where a block stands on the network

A block sent through the API is for every running campaign of its source, or
the one it names. `ApplyTrafficBlocksAction` sends a campaign one change with
all its sites or zones and judges each of them on its own by the list the
campaign reads back; where each stands on each campaign's list is kept in
`traffic_block_listings` (`TrafficBlockListing`: `listed`, and `error` — the
`TrafficConnectorFailure` a campaign refused it with, `taken_off` once taken
off in the network's panel, or, on a list still holding it, why taking it off
failed). A call the network refused changed nothing: a list that held a site
holds it still. One that failed only because the network was slow, down or
busy (`TrafficConnectorFailure::passes()`: `timeout`, `unavailable`,
`rate_limited`) may have landed all the same — the write gone through, its
answer or the read back lost — so the listing it leaves may be on the list
(`TrafficBlockListing::mayBeListed()`). `BlockStanding::of()` turns the listings into the block's
`network_state`, so applying and reading judge alike:

- `applied` — on every campaign's list it is for;
- `partial` — on some, not all: "Partly blocked · N of M campaigns", its tip
  naming each campaign it isn't on and why. It is neither applied nor failed
  in the Blocking pane, which counts it on its own (`partial`);
- `failed` — on none, with the reason (`no_campaign` when the source had none
  to send it to);
- `taken_off` — on none, a list having held it before: taken off in the
  network's panel.

A block found in the network's panel (below) is `applied` while any list
holds it, never `partial`: RateGuru never sent it to the others.
`network_error` keeps the reason to show: why taking it off failed where a
list still holds it, else why a campaign refused it. Unblocking takes a block
off the campaigns whose lists hold it, or may — an add that failed only
because the network was slow, down or busy; while none of its listings is
known, as for a block from before listings were kept, every running campaign
it is for, or the one it names, ended or not — and deletes it once no list
holds it; where one refused, it stays, `partial` or `applied`, its badge
saying the unblock failed. A block whose listings show no list that holds it
or may — every campaign refused it — goes at once.
The batch's outcome — listings, states and its line of the log — is written
in one transaction on the source locked, then its blocks, the order every
writer of blocks takes them in (`LocksTrafficRecords`), so an unblock, a push
or a read of the lists waits for it, or it for them. The network is called
before that transaction, so a block may be unblocked, blocked again or pushed
again meanwhile. Every write that queues a block — blocking again, Push
again, an unblock, a mark for the campaigns missing it — counts one more
request (`traffic_blocks.request_version`), and the batch settles a block
only while it is still the request the batch read. One unblocked and blocked
again while the network was being called is `pending` as the batch read it,
yet a request of its own: it stays `pending` for the next batch, which sends
it everywhere it is for, the campaign that refused it included. Only a block
off every list is deleted whichever unblock asked for it — nothing was sent
for it in between. **Push again** (`BlockTrafficRefsAction::push()`)
sends ticked blocks back to `pending`, to every campaign they are for, and
an administrator blocking again through the API does the same for a
`failed`, `partial` or `taken_off` block, whoever made it — the rule never
sends a block again; a block marked by
hand, or found in the panel, pushed again becomes RateGuru's own (`api`).

RateGuru's own blocks sent through the API (`api` and `auto`; never one marked
by hand or found in the panel) are meant for every running campaign they are
for, so a campaign that comes later doesn't leave them partly blocked. Each
sync turn, after the campaigns and their lists are read,
`QueueMissingTrafficBlocksAction` asks `TrafficBlocksQuery::missingFromCampaigns()`
— one query — which running campaigns each `applied`, `partial` or `failed`
block lacks: no listing there (a campaign that came after it, its first click
or one back from the archive), or one not on the list with nothing said
against it (a list read without it). A listing that failed only because the
network was slow, down or busy (`timeout`, `unavailable`, `rate_limited`) is
one of those once a read of that campaign's own list finds the block isn't
there: the read clears the failure, the add didn't land. So a passing failure
is tried again once a read of the lists, never in a loop — and never while
that campaign's list can't be read, when the add may have landed and an
unblock still takes the block off there (`mayBeListed()`). Never one whose listing
records a refusal or any other failure, nor one taken off there in the panel (`taken_off`,
the owner's doing); never a block `taken_off` every list, one whose unblock
failed on a list still holding it — an administrator wants it off — nor one
whose listings aren't known yet, which waits for the read to know them, but
for one sent while the source had no campaign (`no_campaign`). On the source
locked, then the blocks, it marks each such listing `pending`
(`TrafficBlockListing::PENDING`), sets the block `pending` and logs one
`queued` line of `system` a level, which the rule's cap doesn't count.
`ApplyTrafficBlocksAction` then sends a block with marked listings to those
running campaigns alone — a call a campaign, with only what it lacks — keeps
where it stands on the others, a refusal and the `partial` that goes with it
included, and judges the batch's line by the campaigns it sent to. No mark
outlives the batch: one for a campaign that ended meanwhile, or on a block
unblocked since, goes with it, and `BlockStanding` never takes one for a
refusal. A batch whose blocks were marked only for campaigns archived before
it went sends nothing and logs nothing: they are back where they stood. A
batch that went part of the way is logged with `partial` beside `ok`, its note
counting the campaigns that took all of it. A click through a campaign whose
listing says it doesn't hold the block is no blocked click
(`RecordBlockedHitAction`).

### What the network's panel blocked

Every six hours the sync reads each running campaign's block list at every
level its API blocks (`ReadsBlockLists::blockLists()`, a second between
PopAds campaigns) and records it in one transaction on the source locked,
writing nothing to the network. A block that changed while its lists were
read — sent, sent again or unblocked meanwhile, by another sync whose lock
ran out or by an administrator, or deleted and blocked again: its id, state
and `request_version` are no longer those the read began with — stands newer
than the lists read and is
left to the next read, and a site of a block deleted meanwhile is never
taken for one blocked in the panel:

- a site or zone on a list that RateGuru has no block for was blocked in the
  network's own panel: it becomes a block of method `panel`, `applied`, with
  a listing for each list holding it — none for a campaign that never did,
  so a click through one, or one naming no campaign, isn't counted as still
  sent. It counts as blocked
  everywhere a block does — the Blocked segment, Worth blocking, the rule,
  which leaves it alone — and its badge says "Blocked on PopAds", "Blocked in
  the PopAds panel, not by RateGuru", with how many campaigns' lists hold it
  (counted with the blocks on each render, never loaded). Once no list holds
  it, it was taken off there, and goes, whatever an unblock that failed left
  it as;
- RateGuru's own block keeps where it stands on each list it is for: a list
  holding it has it (a campaign that came after the block and doesn't is sent
  it, above), one that held it and holds it no longer had it taken off in the
  panel — marked `taken_off`, never put back, which would undo what an
  administrator did there. A campaign that ended without taking
  it is no longer one it is for: its listing goes, so a refusal there never
  keeps a block `partial` — but not one taken off there in the panel, the
  owner's doing, kept so that neither that campaign, back from the archive,
  nor another one for its going, is sent the block; nor one the network may
  hold it on all the same (`mayBeListed()`), kept so an unblock takes it
  off there. A block from before listings were kept starts from
  what it said — an unblock that failed, on the lists holding it, a refusal
  on those that don't;
- a block only marked here, or on its way to or off the lists, is left to its
  own way;
- a block on a list whose network spoke only of the sites its statistics hold
  (`BlockListsRead::$named`), and not of this one, stays as it stands: its
  traffic stopped, which is what the block is for. It was taken off there only
  once the network says so.

RateGuru takes nothing off a list that it did not put there, but where it
replaces lists it can't read ("Lists sent whole"), and for a block an
administrator unblocks: a `panel` block unblocked comes off the lists that
hold it, as any other. A PopAds list shared through `global` targeting is
read for each campaign that shares it, and left alone when it would be left
empty, as before. The log says what a read found (`found`) and what it saw
taken off (`gone`), lines of `network_panel` (`TrafficActor::NetworkPanel`)
naming every site or zone each is about in `refs`, 200 a line: taken off
every list it was on — a block found in the panel gone, or RateGuru's own now
`taken_off` — which the block rule leaves to the owner for 30 days, as it
does a site an administrator unblocked, "Taken off in the panel" in Logs →
Blocks; or taken off some lists only (`partial`), "Taken off some lists in
the panel", still blocked on the others. Every network's campaigns are read the
same way, for whichever of the two it blocks: sites, zones or both — but for one
whose lists no call shows.

### Lists sent whole

A network that takes a campaign's list only whole, and can't be asked for it just
before, is a `ReplacesBlockLists`: `ApplyTrafficBlocksAction` sends its campaigns
through `ReplaceCampaignBlockListAction`, which makes the list out of what it is
known to hold, with what is to go on and without what is to come off. A site or
zone the network can't have on a list (`listable()`) is refused without being
sent, and a change of nothing else sends nothing. There are two such kinds, told
apart by whether the connector is a `ReadsBlockLists` too:

- **no call shows the list** (ClickAdilla, Onclicka). A write puts RateGuru's list
  in the place of whatever the panel has, a list to allow among it, so none is
  written until an administrator says so: a switch in the source's Blocking pane,
  `traffic_api_connections.may_replace_block_lists`, off to begin with and off
  again once the API is disconnected or connected to another account, whose lists
  the word wasn't given for. Until then `canBlockViaApi()` says no, and blocks are
  marked by hand. It is asked for again before each campaign is called, so one
  taken back meanwhile stops the rest. What the list is known to hold is what the
  listings say (`wasSent()`): RateGuru's blocks, one whose sending may have gone
  through among them. Blocks marked by hand go along with the first that is sent and
  become RateGuru's own, since they are on the panel's list as far as the
  administrator said, and would come off it. The answer that the call went
  through is what a block stands on. No six-hourly read comes by, so nothing is
  ever found blocked, or taken off, in the panel; and a block a campaign missed
  only because the network was slow, down or busy waits for no read of the list,
  but goes again at the next turn of the sync (`missingFromCampaigns()`): the same
  list sent twice is the same list.
- **a call shows it, once in a while** (BidVertiser: `block_lists_every_minutes`,
  a read counted as a write is). The list is kept on the campaign as the network
  last showed it (`traffic_campaigns.block_list_seen`, `block_list_seen_at`), by a
  read or in its answer to a write, and a change is written from that and from
  nothing else: what the panel has that RateGuru never recorded stays. Not from
  one shown more than two such whiles ago, nor once a write was answered with
  anything but a refusal or the list, since it may have gone through: that one is
  read at the campaign's turn, and written at the next
  (`TrafficCampaign::blockListWritableAt()`). So a change waits two whiles at most
  while the network answers, and only what the panel's list was given in that time
  can be lost, which the source's Blocking pane says.

A list written from what was known before bears no other run beside it: each would
send it without what the other added. `traffic:sync-networks` overlaps itself once
a run is slower than its schedule's lock, so one run at a time has a connection's
lists, from reading the blocks to writing where they stand
(`ReplaceCampaignBlockListAction::lock()`, the cache's), and asks before each
campaign whether it still has. The six-hourly read takes the same, or it could keep
a list from before a change as the one shown last. Whoever can't have it leaves
the blocks, or the read, for the next turn. Networks that are read, changed and
read back take none.

Before a list goes, each block it adds is written down as maybe on it
(`traffic_block_listings.maybe_listed`), apart from why it isn't known to be and
from being on its way there (`pending`): an answer clears it, and so does a refusal
or a read of the list without it. So a lost answer, a run that dies, or an outcome
that couldn't be written leaves a block an unblock still takes off there; one no
listing says this of was never sent, and an unblock of it calls nobody.

A network may take only so many calls a turn to say what it can have on a list
(ClickAdilla's spots, forty): those it wasn't asked of are neither sent nor
refused, and go again at the next turn of the sync.

Where calls are counted, a source's campaigns come up each in its turn. A block
goes to those whose turn it is and stays `pending`, or `removing`, for the
others: a listing's `request_version` says which request of the block its
campaign answered, so none is sent the same twice and a refusal isn't asked for
again. A network slow, down, busy or asked too often leaves the block waiting for
the campaign's next turn, its listing saying it may be on the list. The batch's
line of the log is about the campaigns called, and says when others are still to
come; and it isn't `ok` when the network's answer leaves out something it was sent
with again, which it names. A list that can't be read, or a campaign the network
doesn't know, is never written: the block says why there and is done with it.

## Adding a network

A network with a connector is, and is nowhere else named:

1. a case of `TrafficConnector`, with its label;
2. a class in `App\Services\Traffic\Connectors` implementing
   `TrafficNetworkConnector` and the interfaces for what its API can do, made of
   the shared parts — one that reads campaigns lists in `campaignDetails()` what
   its API says of them, and its panel asks for the rest — and its line in `ConnectorRegistry` — a network that runs
   on software already spoken to is only that line;
3. its entries in `config/traffic_presets.php`: the preset, and under
   "connectors" its description, `verified` false;
4. a test file of its own, answering as the network's own documentation says it
   answers.

`PresetSchema` and `DescribedConnectorsTest` hold it to the rest: described
whole, its class there, its levels answered, nothing read of a campaign that it
doesn't list, a refused key told as refused, a
page that is no JSON refused, no secret in an exception or a log. Its screens,
sync and blocking follow from the description. The preset's site and zone tokens
must bring what the network's report and block lists call a site and a zone, or
no spend finds its clicks and no block its site. It turns `verified` once its
spend matched the network's own report on a real account.

## Reports

`TrafficReportQuery` reads every figure straight from the visits of a period of
network days — the visits the tracker counts, conditional sums only, every
value bound, every column named by `TrafficDimension`. `TwoProportionTest` compares a game's two best
versions on paid traffic.

Sign-ups are read from the visits too (`SignupFigures`), since a purged
unconfirmed account takes its attribution and its plays with it: signed up,
confirmed, never confirmed — signed up at or before
`UnconfirmedAccountsQuery::cutoff()`, bound — and still waiting after it, and
how long after the sign-up the confirmation came, from the two `*_after_seconds`
columns. How accounts come and Sign-ups and confirmation share one definition:
the card's total is the summary's sum, its paid part How accounts come's. A
game's Analytics tab counts its anonymous sign-ups the same way from the game's
visits.

### Campaigns by goal

At the foot of Campaigns, while `analytics.funnels.enabled` is on: how many of
the people each campaign brought reached a goal, a funnel marked as one
(docs/architecture/analytics.md, "Saved funnels and goals"). The tab's other
tables read visits and stay as they are; this one is a Livewire component of its
own (`CampaignGoals`), so nothing on the page waits for it.

- **Whose goal.** `traffic_campaigns.goal_id`, or none for the confirmed
  account (`BuiltInGoal::Account`). `SaveTrafficCampaignAction` takes one that is
  offered, or the one the campaign has already, under a shared lock of its row
  held until the campaign is saved; the change is a line of the campaign's
  history. Deleting a funnel or making it no goal locks the same row and refuses
  while a campaign has it (`GoalUsesQuery`); archiving doesn't, and an archived
  goal goes on counting for the campaigns that have it.
- **Which rows.** The campaigns the table above lists (`CampaignsInStageQuery`),
  and of every stage together the banners and links, by source; those with
  neither a visit nor a price in the period are only counted in the note.
- **What is counted.** `FunnelQuery::byPaidCampaign()`: the goal of paid traffic
  alone, everyone under the source and the campaign of the visit they entered
  on, in one statement for all campaigns. The page's filters are added to who
  enters the goal (`FunnelAudience::within()`), a game's as a landing on it; a
  goal of people the filters leave out is not counted, and the table says so, of
  the campaigns' own goals as well. Somebody who came by several clicks is in the
  row of the one that got them furthest; while that one still has time, the
  share counts what those before it came to, as it does in the funnel itself.
- **What one cost.** All the campaign cost under the same filters by how many
  reached the goal, with what no visit took of it (`TrafficSpendQuery::waiting()`):
  a day billed to a campaign nobody came by, a banner's price on the days nobody
  came. None of that while only a game's, a device's or a country's visits are
  kept, since it has none; the campaigns' and the banners' tables above count
  the same.
- **When.** The visits and spend are read first, as they are now, so they are
  those of the tables above. Then comes each goal the table needs, one a request,
  kept for 10 minutes for whoever asks next (`CampaignGoalReadings`) by what it
  counts and not by its name. A goal only some campaigns have is held in the
  page for those alone, or 300 campaigns with goals of their own would outgrow a
  Livewire request. No goal is counted over more than `analytics.max_range_days`,
  nor while the moments can't be read.

## Reach

`TrafficReachQuery` sets the impressions a network billed beside the visits
that reached RateGuru — Report → On the way here, the reach columns and the
Low reach hint of Sites & zones, Spend → Day by day. The impressions are
`traffic_spend_days.reported_impressions` as the sync (PopAds'
`report_advertiser` by campaign and website) or a file stores them, whatever
the source's spend mode: whether a figure counts toward spend (`counted`,
`matched_visits`) plays no part in the figures, since a source priced by the
cost in each click never counts its API's figures. Only rows carrying
impressions and no clicks count — `reported_clicks` null or 0: where a network
counts clicks beside its impressions an impression may be a view rather than
a visit, never meant to arrive. ExoClick's connector fills clicks whenever its
API returns them, so its campaigns, popunders included, are left out. A
source's day is read from one origin, the first
in the spend order with impressions — a file before the API; a typed total and
a fixed price carry none — so nothing counts twice, chosen over all the day's
campaigns, so a campaign's slices are the ones the whole source counts.

Visits are matched much as `SpendAllocator` shares spend out: per source and
network day, the narrowest figure first — a zone's, a site's, a campaign's,
the source's — takes the visits of its campaign, site and zone that no
narrower figure took, each visit once. Of figures equally narrow, one naming
its campaign, then its site, goes before one for any, so a zone's figure of
any campaign never takes the visits a zone's figure of their own campaign
the same day would. `SpendAllocator` still breaks that tie by figure id
alone, so where two figures equally narrow match the same visits, a visit's
spend and its reach can follow different figures. Visits of a slice the
network did not report count on neither side. Two grouped reads — the figures
by slice, and the visits by source, day, campaign, site and zone with
conditional counts of those that opened the page and started the game — are
streamed with `cursor()`, both ordered by source and network day, and matched
one source's day at a time: a visit group is looked up only under the slices
that day's figures name. `TrafficReachQuery::tally()` folds the slices as they come into
`ReachTally` — by source and campaign the sum, the open days and each site or
zone over its closed days and the others; by source each day and the closed
days together — so the page never holds a list of every slice: what it keeps
grows with the sites reported, not with every day of each.

On one country (`tally(country:)`) the figures are that country's rows of
`traffic_spend_day_countries` and the visits are those located there, matched
the same way. A day whose first origin is a file or a typed total is left out,
since only the API reports countries. The Low reach hint is not judged on a
country: a block takes the whole site.

Sums are kept raw (`ReachFigures`): one slice's visits can outrun its
impressions when the network's clock and RateGuru's cut a day differently, and
the total keeps that. Only what is shown is held to sense: never reached is
`max(0, impressions − reached)` of the sum, reach at most 100 %. What never
arrived cost about the network's amount × never reached ÷ impressions
(`ReachFigures::lostAmount()`), an estimate: no report of a day says what each
impression was billed at.

A day is closed once it is over in the source's reporting time zone and, for
the API's figures, once the sync closed it (`spend_closed_through`) while the
source is connected; a source no longer connected gets no newer figures. The
report counts open days too and names them. The hint reads closed days only:
a site — or a zone, where the network reports zones — with at least
`traffic.reach.min_impressions` impressions and a share reached below
`traffic.reach.below_percent_of_source` % of its source's over the same days
and all its campaigns (`ReachFigures::fallsShortOf()`, compared in whole
numbers, so a share on the line is not below it). It is a state of the report,
`low_reach` — Worth blocking counts it — and never a `BlockJudge` verdict, so
`traffic:block-losers` never acts on it. It takes the place of `early` and
`watch`, never of a verdict (`bots`, `losing`, `weak_start`) nor of `waiting`,
which the rule will judge losing anyway; and of `profit` only where no closed
figure of the site is `counted` — its visits' spend came from the cost in each
click, not from a network amount that already pays for the impressions that
never arrived — or where the site has no visit at all, profitable on a spend
of nothing. Filtered by what a network never
splits its impressions by — device, country, city, game, version — the
report leaves the impressions out.

A site or zone with impressions but no visit at all has no row in
`TrafficReportQuery::zones()`, which reads the visits. Sites & zones, Worth
blocking and the campaigns' "to block" read their places through
`TrafficSourcesView::places()`, which adds every such place the hint picks
out — at least `traffic.reach.min_impressions` impressions over its closed
days, none reached — with no figures, no first click, and the campaign of the
network's figures when there is one (`ReachTally::placeNames()`, which also
names a zone's site). Judged with no figures the rule says `early`, or
`profit` once `block_min_spend` is 0 and worth is measured, and the hint
takes the place of both, so such a row is always `low_reach`. A source whose
closed days reached nothing at all — a tracking link without the site macro,
say — gives `fallsShortOf()` no share to compare with, so none of its places
is added. A zone is added only to the list by zone, and a site only where no
visit carried it, as a site or under one of its zones.
`SiteZoneList::clears()` keeps an unblocked `low_reach` row past the clicks
threshold, since impressions, not clicks, judge it.

Each row of `zones()` also counts its visits with any bot flag and with each
(`BotSignals`; `bot_flags <> 0` and `(bot_flags & ?) <> 0`), read from the
visits only — Analytics' rows of them keep no flags, so the game sums that
share `metrics()` never ask. `repeatAddresses()` adds, in one more grouped
read joined to the visits' details, how many of a place's visits have an
address hash and how many share theirs with another visit of the same place
(`ReportFigures::withAddresses()`); details are kept 90 days, so the share is
of the visits that still have one. Sites & zones shows both as **Flagged** and
**Repeat address**, sortable (`SiteZoneList::SORTS`), and `BotSignals::words()`
names the flags in Logs → Clicks and in a journey's visit step.

`presenceMetrics()` adds, from the visits alone, how many pages reported
what they measured (`measured_at`, set by `RecordVisitPresenceAction` at the
first report, seen or not), how many were seen and used (`seen_at`,
`engaged_at`), driven (`VisitQuality::AUTOMATION_*`), with any
sign that counts only together (`VisitQuality::SOFT_*`) and looking like a
person's (`VisitQuality::isHumanLike()`: seen and used, no hard sign, at most
one soft one — the soft signs counted one `CASE` each, so no engine needs a
bit count). `zones()` and `summary()` read them; `ReportFigures::presenceRate()`
gives seen, used and human-like as shares of the visits whose page reported —
none where none did, so a visit recorded before pages measured, or whose
report never came, counts on neither side — and the signs (driven, mismatch,
datacenter), read off the request as much as off a report, as shares of every
visit. Sites & zones shows them under **Columns → Quality** (`?cols=quality`;
`SiteZoneList::PRESENCE_SHARES` sort and filter; a row with no share there is
on neither side of a filter), “—” where a row has nothing to take a share of.
`TrafficReachQuery` counts measured, seen and used visits per slice too, and
On the way here shows seen and used, of those whose page reported, between
Opened and Started wherever a page reported. `PresenceFactsView::lines()` reads a visit's
`traffic_visit_details.presence` as label–value lines, whether it looks like
a person's (`VisitQuality::isHumanLike()`) first; Logs → Clicks and a
journey's visit step (`JourneyQuery` reads the details' `presence`) fold them
under the visit's signs (`traffic-sources/visit-facts.blade.php`).

`BotSignals::DATACENTER` (32) is set from the address's network, not the
request: `RequestSignals` asks `NetworkLookup` (docs/architecture/geo.md,
"Network lists") and flags a hosting, cloud or VPN network; a relay — iCloud
Private Relay — is not flagged. The visit keeps the network's ASN
(`traffic_visits.asn`, null without the networks' database); a click a
second browser takes over takes its ASN too. `flagMetrics()` counts the flag
as `datacenters`.

`BotSignals::NOT_A_PAGE` (64) is what only the request for the page itself
shows (`BotSignals::ofPage()`): a Sec-Fetch-Mode other than `navigate` or a
Sec-Fetch-Dest other than `document` — a script's fetch, an image, a frame;
a `wire:navigate` move fetches its page too, so a same-origin request with
`X-Livewire-Navigate` is one. A paid click reads it from its own request
(`RequestSignals::readPage()`);
an unpaid page carries it in its token (`page_flags`), and the visit its
script's call records takes it. A browser that sends neither header says
nothing; a Chromium one that leaves out Sec-Fetch-Mode, which it sends with
every request to a secure site, is marked No browser headers, as one without
its hints is. `BotSignals::HINTS_MISMATCH` (128) is Client Hints that say
another browser than the User-Agent: hints from a browser that sends none
(Safari, Firefox, anything on iOS), another major version of Chromium,
another system (a phone asking for the desktop site sends a Linux
User-Agent with its Android hints, and a Googlebook — an Android laptop — a
ChromeOS one, which are no contradiction), or a phone's
User-Agent whose hints say it is no phone, or the other way round — as a
real Chrome whose User-Agent a script set gives away. `flagMetrics()` counts
them as `not_pages` and `hint_mismatches`.

### Presence

While `traffic_settings.presence_enabled` is on (with `capture_enabled`;
`TrafficSetting::captureFlags()['presence']`), a page drawn for an arrival —
the layout's or the game player's token (`TrafficArrival::arrived()`) —
prints `<meta name="rg-presence" content="1">`, and `resources/js/traffic.js`
measures its visitor: visible at start, milliseconds to first visible,
to loaded (the window's first page only: `loadEventEnd` from its start) and
visible in all, the first trusted (`isTrusted`) pointer, touch, key or wheel
input and its time after first visible, untrusted and hidden-time inputs, and
once a few browser facts (time zone and offset, languages, platform, screen
and window — inner and outer — pixel ratio, touch points, cores, memory, plugins, webdriver,
automation marks, a frame, the WebGL class `hw`/`software`/`none` — never the
renderer string — and BotD's verdict; BotD 2.0.0 is bundled as a lazy chunk
and loaded with `monitoring: false`, so it calls no one), and its speed as
Chrome counts it for PageSpeed (`rgSpeedFields()`): on the window's first page
the first byte (`responseStart`), the first contentful paint and the largest
(`largest-contentful-paint`, buffered), both only from before the page was
first hidden, as Chrome counts them — a popunder painted behind the window
says only how long until it was seen — its element read as the entry comes
(`image`, `video`,
`background`, `text`), the host of its file (`site`, `media`, `static` or
`other`, against the `data-media` and `data-static` hosts the meta carries),
the file's `startTime` and `responseEnd`, and, only where the host sends
`Timing-Allow-Origin` (`responseStart > 0`), its connection time
(`connectEnd − domainLookupStart`), the host's answer (`responseStart −
requestStart`) and whether the browser had it (`transferSize` 0) — all from
the page's start; and on every page measured, its INP as Chrome counts it
(`event` entries from 16 ms, by `interactionId`: the longest of the page's
interactions but for one in fifty, the uses counted by
`performance.interactionCount` or from the ids): its duration, input delay,
processing (across the press's events drawn in the same frame, a `pointerup`
and its `click`) and presentation, its kind (`pointer` or `key`), and its
target read as the entry comes — the tag and the nearest `data-testid`, never
text. An interaction counts for the page measured when it began, from that
page's start on, and every later event of it (the `keyup` of a key held
across a move) goes where its first did. The click that made a
`wire:navigate` move counts for neither page: its entry comes once the page
before has sent its last report, and a late report of that page could land on
a newer visit. A first hide is taken from the browser's `visibility-state`
history where it keeps one. It reports as
`signal=presence` on `/visit/signal` 3 s after first visible, 0.5 s after the
first input, at 15 s, and on hide or `pagehide` (by `sendBeacon` with
`_token`, or the ordinary request when the browser will not queue the
beacon), only when something changed, and past four reports only for
something first seen (on screen, first input, BotD's verdict) or a later
largest paint or slower interaction than any sent, eight at most;
no timer reports while the tab is hidden but the 15 s one. A page a
`wire:navigate` move brings in is measured on its own — its own token, count
and timers, its times counted from its own start — once the page it replaced
has reported what it had; input on it never marks the page before. A finger's
`pointerdown` counts as a touch. BotD runs once a window, its verdict going with
each page measured after it. Untrusted keys aren't counted (password
managers type that way). Scripted input is dropped from a visit again once
a report of its page carries the visitor's own input. The switches are
cached under a key named by the switches it holds, so a release that adds
one reads a key of its own and nothing cached is ever thrown away.

`VisitSignalRequest` takes the fields as short strings (`PRESENCE_FIELDS`);
`PresenceFacts` caps and words them again; `RecordVisitPresenceAction` puts
them on the visit the token names (a paid click, the same browser's), else
the browser's visit seen last within 30 minutes, and not before the page's
token was made (`VisitorVisitQuery::lastSeen()`, `ArrivalToken::issuedAt()`)
— a game page's, whose player took the token, or a site page's; never an
older paid click that only still holds the browser, and never an earlier
visit for a report that comes before its page's opening touched its own, as
one sent when a page is left at once can: that report is dropped):
`seen_at` and `engaged_at` once, at the first report saying so; `quality_flags
|=` `PresenceChecks::flags()` (webdriver, automation, frame, time zone vs the
address's country — `DateTimeZone::listIdentifiers(PER_COUNTRY)`, an equal
offset accepted — touch, screen by outer window size so page zoom never
counts, software graphics, platform vs User-Agent, hidden input, and scripted
input only where no trusted input came); and the facts on `traffic_visit_details.presence`,
a later report merged over the first (`PresenceFacts::over()`: the largest
paint and the slowest interaction each whole, from the report with the larger,
whatever order the reports came in). A crawler's
report is no one's. These columns are not events (`TrafficEvent`) and send no
postback; the report columns and a block reason built on them come later.

The list keeps, past its clicks threshold and search, only the rows whose share
in one column (`SiteZoneList::SHARES`, the share each column shows under its
figure) is above or below a percent (`SiteZoneList::sharePasses()`, rounded
to a hundredth of a percent as the columns show it, strictly); a row with nothing
to take the share of is on neither side. "Find in Sites & zones" clears the
share filter with the clicks threshold, so the row it looks up shows, and
only the list reads `repeatAddresses()` — `places()` skips it for the rule's
counts (`withAddresses`). The page keeps the column, the side and the percent in its
address (`share`, `than`, `pct`).

The same filter takes what a step cost (`SiteZoneList::COSTS`: `cps`, `cpf` —
spend over `started`, over `completed`; `ReportFigures::costPerStart()`,
`costPerFinish()`), its threshold in dollars rounded to four decimals
(`pct` keeps it; the page clamps it to 0–10,000 rather than 0–100, and empties
it when the column changes kind, `updatingShareColumn()`). `SiteZoneList::cost()`
is infinite for a row that spent and never reached the step — above every
amount, below none, sorted past every finite cost by its spend — and null for
one that spent nothing and never reached it, on neither side and sorted last.
The field's placeholder and note give `averageCost()` over the rows past the
clicks threshold, before the filter. `clearFilters()` resets the search, the
threshold, the share or cost and the segment, and keeps the ticks.

`block_start_clicks` defaults to 1,000 (a migration moved a settings row still
on the first default of 60): a few hundred pop clicks bring a start or two,
too few for a share of the source's.

## Retention

`traffic:purge-expired`, daily: visits, conversions, spend figures, the block
log and members' activity days after 400 days, click details, the posts of a
visit, the post a session landed on (`landing_post_id`, emptied on the visit
kept, its day read again) and postbacks after 90, all but the last 30 runs of
chances. Sources, campaigns, prices and
attributions stay — an attribution whose credited visit is purged keeps the
source key and device copied from it, so Retention keeps the account's
source and device. A purged unconfirmed account takes its attribution, browsers
and activity days with it (docs/architecture/user-lifecycle.md).

## Privacy

The visitor cookie now links an ad click to the account made from it, and is
issued on sign-up and sign-in too while visits are recorded — and, while
Record site visits is on, on every page of the site it records. No consent is
asked for it, so Record site visits ships off and switching it on is the
owner's decision. No IP address is kept: only a keyed hash on the click's
details, for 90 days. A visit keeps its session's source, campaign, creative,
landing and campaign tags for as long as the visit, 400 days, and, where the
worth counts by goals, which goals with a price it brought and when
(`traffic_visit_goals`) — of a goal narrowed to one post, then, that the browser
opened or voted on that post, longer than its other posts are kept: give a price
to such a goal only where that is meant; an account's
attribution keeps the source key and the device of the visit it is credited
to — a network and its class or a paid source, mobile or desktop — for as
long as the attribution. The posts a
browser opened and shared on a visit are kept 90 days from the first of them
(`traffic_visit_posts`, `traffic.retention_days.visit_details`) — what a
browser read is personal history to keep short, as the path and referrer of a
click are — and a period reaching further back shows no post
figure at all; the visit's counts of votes, comments and posts live as long as
the visit. The site's privacy page is the owner's to update, with a sentence
for each switch in docs/admin/traffic-sources.md, "Privacy page".
