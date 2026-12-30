# Growth → Experiments and Analytics

Growth → Experiments compares the versions of a game inside each of its traffic
periods. Growth → Analytics tells where visitors to the whole site come from and
what they do there: the sources and campaigns they arrive by, the pages they land
on, the posts they read, the games they play, the accounts they make and whether
those accounts come back. Every figure on both is counted by RateGuru itself from
what the site records — no analytics service, script or cookie of a third party
is involved, and nothing is sent anywhere — so the page says "Counted by
RateGuru" and never marks a figure as coming from elsewhere.

Both are built on the paid traffic tracker (docs/architecture/traffic.md): the
visits it records, their sessions and campaign tags, the accounts credited to
them. Analytics adds no table of visits of its own; it reads the tracker's.

Layers follow docs/architecture/http-and-database-boundaries.md: pure logic in
`App\Support\Analytics` (sessions, keys, periods, comparisons, cohorts,
timelines, segment rules, tracking link addresses) with no config, clock or I/O;
every write in `App\Actions\Analytics` and `App\Actions\Games\HideGameTrafficPeriodAction`;
reads in `App\Queries\Analytics`, `App\Queries\Games\ComparisonPeriodsQuery` and
`GameMetricsQuery::periodFunnel()`; the screens in `App\Filament\Pages\ExperimentsPage`
and `GrowthAnalyticsPage`, each tab a class of `App\Filament\Pages\Analytics` that
reads only when its tab is open. The rules are plain values in
`config/analytics.php`, never read from the environment.

## What is recorded

### Sessions and entry keys

Every visit belongs to a session: `traffic_visits.entry_visit_id` is the visit
the session began with (`SessionRule`, docs/architecture/traffic.md "Capture").
Where that first visit came from is written on each visit of the session as it
is recorded, in four columns:

| Column | Key | Made by |
| --- | --- | --- |
| `source_key` | `paid:{source_id}` for a paid click; `{network}:{class}` for a network the dictionary knows — `reddit:organic`, `google:paid`, `email:email`; `tag.{utm_source}` for a tag it doesn't know, `host.{domain}` for a host it doesn't know; `shared`, `direct`, `internal` | `AnalyticsSource::keyFor()` |
| `campaign_key` | `paid:{campaign_id}` for a paid source's campaign, `tag:{utm_campaign}` for a campaign named by its tag | `CampaignKey` |
| `creative_key` | a paid click's creative reference; for an unpaid session `utm_content`, else `utm_term` | `OpenTrafficVisitAction`, `RecordPaidClickAction` |
| `landing_key` | the route the session entered by, then the game and the version it showed: `games.play:12:345`, `games.result:12`, `feed`, `posts.show` | `LandingRoute` |

The network of an unpaid session is named by `utm_source` when it carries one,
else by the referrer's host — Reddit, Facebook, Instagram and X by their hosts,
subdomains and Android app ids, Google and Yandex on every country domain,
Bing, DuckDuckGo, and an email by its tag or its medium. The class comes from
`utm_medium`: `cpc`, `ppc`, `display`, `cpm` and anything starting with `paid`
are paid, `email` email, `referral` referral, anything else and no tag at all
organic. So a tagged and an untagged visit from Reddit share `reddit:organic`,
while Google's tagged ads are `google:paid`, a row of their own beside
`google:organic`. A paid click is keyed by its source, campaign and creative
whatever tags its address carries.

Because the keys are on the visit, a read groups and counts people by one
column of the visit itself and never joins the visit the session began with:
someone who came from two hosts of one network counts once for it. How a key
reads on screen — its label, medium (`paid_search`, `organic_social`,
`email` …), group (Paid, Organic, Email, Referral, Unattributed, Inside the site)
and what it was recognised by ("Tagged", "Referrer", "62% tagged · 38%
referrer", from the share of its visits that carried tags) — comes from the
dictionary when it is drawn, so a better label never needs a key rewritten.
What the dictionary learns later does not move past visits: a host recorded as
`host.{domain}` stays that key.

A landing on a game's page learns its version only once the game assigns one;
`LandingRoute::withVersion()` completes the key then. Visits recorded before the
session columns existed were each made a session of their own, their keys
worked out from what they had kept; a visit with no key at all is still
counted, as "Not recorded" or "Visits before landings were recorded", never
dropped.

### Campaign tags

The five tags of the address a session entered by — `utm_source`, `utm_medium`,
`utm_campaign`, `utm_content`, `utm_term` (`UtmTags`: trimmed, without control
characters, at most 120 characters, a network's unfilled placeholder counting as
none) — are kept on every visit of the session for as long as the visit. An
unpaid arrival with tags of its own other than the session's begins a new
session; a link inside the site carries none, so it continues the session. A
tracking link is known by its five tags alone, with no parameter of its own:
the visits of a session that came by a link's tags are the link's, including
the game started and the account made after a link to the feed.

### Site visits and tracked visits

While Record site visits (`traffic_settings.site_capture_enabled`) is on, the
feed, posts, profiles, the static pages, signing in and up, and saved posts are
recorded too, one visit a session for all the pages that show no game. Such a
visit is never tracked: the tracker counts paid clicks and game visits only
(`TrafficVisit::scopeTracked()`), so Traffic sources, a game's Analytics, the
worth and the postbacks are the same with site visits on as off. Analytics reads
every visit, tracked or not, once its page ran in a browser (`opened_at`): a
click whose page never ran is no person.

With Record site visits off, Analytics sees the game visits and the paid clicks:
a visitor who came from the feed to a game is a visit inside the site, there is
no landing on `/`, and Site engagement shows only the accounts. Experiments,
Games, Retention and Tracking links to games work in full either way. With
Record visits off nothing new is recorded at all; Experiments and Retention
still read what playing and the accounts record.

### What visitors do

The posts a browser opens and shares are counted on the visit it is on
(`RecordVisitPostAction`, `traffic_visit_posts`): one row a visit and post with
the times it was opened, the moment it was first shared, whether it was
voted on or commented on there, and the moments a guest's vote and rating
answer that wait for an account were first cast on it (`waiting_vote_at`,
`waiting_rating_at`; the waiting vote itself is deleted once it counts or its
days are over). A browser's post history is kept 90 days from
its first row — the same as a click's path and referrer — so a period reaching
further back shows no post figure at all rather than a part of one ("Post views
are kept for 90 days"). Each new vote, comment or reply and post also counts on
the visit (`traffic_visits.votes`, `comments`, `posts_created`, and the moment
of the first in `acted_at`), which lives as long as the visit. Where a post is counted opened and how a share is counted is
in docs/architecture/traffic.md, "Capture".

A visit's registration steps (docs/architecture/traffic.md, "Registration
steps") are kept on its row from the deploy that added them on: a flag each —
`auth_opened`, `register_form`, `social_started`, `signup_submitted`,
`signup_refused` — what opened the dialog (`auth_trigger`), every reason a
sign-up was refused (`signup_refusals`, a `SignupRefusal` bit each) and the
post the session landed on (`landing_post_id`). Only the registration funnel
reads them — from the rows, or where the cells are kept from sets of its own
beside them ("The cells of each day's people") — and the figures every tab
shares (`VisitorFigures`) leave them out.

### Activity, activation and retention

A member's day on the site is a row of `user_activity_days` (UTC day, a flag
each for voted, commented, posted and played, and the day of the account's
life — whole UTC days since the day it signed up, worked out in PHP by
`ActivityDay` as the row is written, never by date arithmetic in SQL). It is
written by `RecordUserActivityAction` after what the member did is in, so a
failure there is reported and never spoils it; Personas, translators and staff
record nothing, Content Studio's votes never reach it, and only a new vote counts.
Activity days are kept 400 days and go with an unconfirmed account when it is
purged.

An account is **activated** when it does one of those things on day 1 to 7
(`analytics.activation_days`) of its life — never on the day it signed up,
which is why a sign-up followed by a vote minutes later is not yet activation.
Its attribution gets `activated_at` once, and once it is confirmed its credited
visit gets the Activated mark (`TrafficEvent::Activated`), counted and never
told to a network. An account is **matured** once its days to activate are over:
it signed up before the start of today, UTC, less the activation days — on any
day up to eight days ago (`ActivityDay::maturedBefore()`). An activation rate is
read only over matured accounts; a row none of whose accounts has matured reads
"Too early".

A **qualifying return** is the same: a later day of the account's life with a
vote, comment, post or game played. Having an account, staying signed in or
receiving an email doesn't count. Retention puts confirmed new accounts of
members (never a Persona, a translator or staff) into cohorts by the week they signed up —
weeks from Monday, UTC, this one and the eight before, none before the week the
first account was recorded — and counts who came back on day 1, 7 and 30 and on
any of days 1–7 (`RetentionQuery`, `RetentionCohorts`). A cohort is measured on
a day only once that day is over for every account in it; until then its cell
is "not matured", never 0 %. An account's source is the `source_key` of the
visit it is credited to — the key of the session that visit belonged to — its
device that visit's, and its game the game of the attempt it is credited to.
History starts with the first account recorded: there is nothing to backfill.

All three are copied onto the attribution in the write that credits the
account (`credited_source_key`, `credited_device`, `credited_game_id`,
`AccountAttribution::creditedKeys()`), so Retention reads the accounts and
their days and never a visit or an attempt. A visit purged after 400 days
lets its attribution's `credited_visit_id` go and leaves the copies, so an
account keeps its source and device for as long as its attribution — read
through the visits it fell to "Direct / Unknown" and out of a device's
cohorts. The game goes only with the attempt's pointer, which the purge of an
unconfirmed account lets go when its attempts are erased; a paid click passed
to another browser before any page of it ran takes its new device to an
account already credited to it. An attribution written without them — only
by the release before them, while a deploy runs between migrating and
switching over — gets them on the next run of `analytics:refresh-visits`
(`CopyCreditedKeysAction`), and the migration that added them copied them
for every attribution before. Each account's days are joined once and folded
into its row. Measured on 37,000 accounts over 181 days, with nothing kept
from an earlier read, the cohorts of 30 or 90 days take 40 to 180
milliseconds instead of two to three and a half seconds.

## How it is read

### People, not visits

Analytics counts people; Traffic sources counts visits. A person is a browser
(`visitor_hash`, the SHA-256 of the `rg_game_visitor` cookie); every total is
`COUNT(DISTINCT visitor_hash)` and nothing stitches one person's devices
together — except Journeys, which follows a member through every browser they
signed up or signed in with (`account_browsers`). In a breakdown a person counts
in each group they came through, so the rows can add up to more than the total,
and each table says so. Votes, comments, posts and spend are counted as made.

New visitors are those not known as they came (`known` false): only they can
become a new account. So the rates are shares of different people, and every
screen names which:

| Rate | Of |
| --- | --- |
| Start rate | every visitor |
| Completion | those who started |
| Registration (accounts) and activation | new visitors |
| Every rate in Experiments | the visitors assigned to the version, whatever they did after |

A row's rate reads "—" until what it divides by reaches
`analytics.row_min_denominator` (30). The same figures behind every tab come
from `VisitorFigures`, so a step of a funnel and the tile beside it agree.

### Periods

`AnalyticsPeriod` reads the days asked for — Today, Yesterday, Last 7, 30 or
90 days, This month, Last month, All time, or a range of whole days — as every
report reads its period: network days (a paid visit's day in its source's time
zone, UTC for every unpaid one), today included. The presets and their days
are every report page's (`ReportPeriod::PRESETS`, `ReportPeriod::presetDays()`),
so Traffic sources and a game's Analytics offer the same ones. All time starts
on the first visit's network day (`AnalyticsVisitsQuery::firstDay()`, looked
up only for All time), never more than `analytics.max_range_days` back: past
that it is the last 93 days, and the days the picker shows say so. A range is
at most `analytics.max_range_days` (93) days inside the 400 days visits are
kept; one longer, backwards or out of reach reads as the default, Last 30
days. Each period is compared with the window of the same length right before
it — This month with the same days of last month, as many as it has, and Last
month with the whole month before; All time with nothing — none once that
would start before the oldest day kept. Today alone is compared with
the day before only as far into it as today has gone: that window carries a
moment (`arrivedBefore`) that `AnalyticsFilter::arrivedBefore()` stops every
read's arrivals at, so no query needs to know. It bounds arrivals only: every
figure is of the visits that arrived in a window, and a visit that arrived
before the moment counts with every step it took, before it or after — the
change says so ("vs people who arrived yesterday by this time"). Bounding
each step by the moment too would mean a time bound per column in every
read. A game's Analytics (`GameAnalyticsWindow`) cuts its window before the
same way and counts the same way: views and plays begun by then, each play
with whatever came of it later. A chart splits a period into
hours of a single day — today's not yet begun marked still to come — days up
to 31, else blocks of seven days from the first, the last as long as the days
left (`FigureChange` says the change; "No earlier data" when the window before
counted none).

### What a tab reads

A visit is wide — every moment of every step, its worth, its settling — and
the people of a period are counted by sorting every visit of it, so Analytics
reads its own narrow rows of the visits instead (`analytics_visits`, one per
visit, the same id, gone with it): the browser as a number, the first 64 bits
of its hash read as a signed integer (`AnalyticsVisitRow::key()`, worked out in
PHP so every engine stores the same); each step a flag rather than the moment;
the account's sign-up only once it confirmed, what decides whether its days to
activate are over; the sums; and every column a split or a filter names. A
second table keeps the first network day each browser's page ran
(`analytics_people`), so whether a visitor of a period had come before it is a
look-up, not a search of every earlier visit. Measured on 4.5 million visits
over 90 days (50,000 a day), with nothing kept from an earlier read: every tab
of 30 days together in about a minute instead of three, of 90 days in under two
instead of seven; the figures of 30 days in about a second instead of eight,
and a game's figures narrowed to a device in under half a minute instead of a
minute and a half.

`analytics:refresh-visits` alone writes them (`RefreshAnalyticsVisitsAction`),
every minute for up to 45 seconds:

- the network days whose visits still change by themselves — from the day
  before the earliest day any time zone is on to the latest one
  (`AnalyticsRollupWindow`) — today's UTC day and later every minute, the
  earlier ones every fifth: each visit is made into its row and compared with
  the one written before, and only a row that changed, or is new, is written,
  so a day read again costs reading it, about two seconds for 50,000 visits;
- the older days something changed — a late mark, a visit opened or counted on
  days after it came, spend shared out again, a click id that came back — each
  writer telling `MarkAnalyticsDayAction`, which keeps the day with a token
  rewritten on every change, so a change made while the day is read leaves it
  marked for the next run;
- until every day has been, the days not filled yet, the earliest first, from
  the first visit's.

Once a night it reads the last `analytics.rollup.recheck_days` (60) days again,
a check that nothing was missed. No index of the rows leads with the browser:
a planner would walk it for the people's order instead of sorting, reading the
table at random.

The same rows serve the posts of Site engagement (`AnalyticsContentQuery`, the
sessions joined by `entry_visit_id`) and a game's Analytics — its traffic figures
(`TrafficReportQuery`'s game reads, by `game_id` and arrival) and the plays
and visitors a device or country narrows to (`GameMetricsQuery`, which is why
a tracked visit's row keeps its browser hash and when it was last seen).

`AnalyticsVisitsQuery` and the others read these rows only once they are filled as far back
as the visits go, while they were brought up to date within
`analytics.rollup.stale_minutes` (30) and while `analytics.rollup.read` allows
it (`AnalyticsRollupGate`, decided once a request); otherwise it reads the
visits themselves, slower but never behind. The same conditions on the same
days and arrivals give the same figures either way, and its tests read every
call both ways and compare them.

#### The cells of each day's people

Counting a period's people still sorts every row of it. Where the database
can keep them — PostgreSQL with the `roaringbitmap` extension (installed and
created by the host's bootstrap scripts, and by CI) — Analytics also keeps each
network day's people at nine levels of detail (`AnalyticsCellLevel`), every one
by device: device alone; landing; the five campaign tags; country; city and
country; source; source and campaign; source, campaign and creative; and
source, campaign, creative and game. A cell (`analytics_cells`) holds, for every step, the set of its
people as a roaring bitmap of short browser numbers (`analytics_pids`, given in
turn and never given again), and the visits' sums — and every paid click's,
its page run or not, so a cell of clicks none of whose pages ran has no set of
visitors and is read only for what the figures leave out; the accounts of the same
cells are kept apart by the UTC day each signed up on
(`analytics_cell_accounts`), what decides whether an account's days to
activate are over. A period's people are the size of the union of its days'
sets, so no row is read again: the figures of 90 days in tens of
milliseconds.

`RefreshAnalyticsCellsAction` writes a day's cells again from its rows
whenever `RefreshAnalyticsDayAction` changed a row of the day, when the day has
none yet, whenever the day was marked as changed — a mark can be a deletion,
which changes no row — and on the nightly recheck, in the same transaction as
the day's rows, so a write that fails leaves the day to be written whole again; until every day has
cells the refresh fills them in turn after the rows (`cells_through`,
`cells_filled_at`). `AnalyticsVisitsQuery` reads them for `figures()`, `by()`,
`top()`, days and blocks of days of `series()`, `of()`, `among()`, `pairs()`,
`quality()`, `returning()`, `spend()` and `firstDays()` — and
`AnalyticsContentQuery` its posts' figures, from what each visit did with posts
kept on its row (`post_rows`, `post_views`, `post_viewed`, `post_voted`,
`post_shares`, read again whenever a visit's row of a post changes, the day
marked when the visit is days old), and the posts opened most from each post's
people a day and device (`analytics_post_cells`) while no source, campaign or
other column narrows the read, else from the rows of the visits' posts — when every column the
read filters or splits by is in one level and it counts whole days
(`AnalyticsFilter::countsWholeDays()`), taking the coarsest such level. The
people who came back are a fold of the period's days — once by the days so
far, twice by those already seen once (`WITH RECURSIVE`, `rb_or` and `rb_and`
a day) — joined to the people of every day before the period, whatever the
filter. A split no level holds — a game's version, a source with a country or
a landing — and hours read the rows. Only while the rows are read, once the cells are filled, and
while `analytics.rollup.cells` allows it (`AnalyticsRollupGate::readsCells()`);
without the extension nothing is written and every read takes the rows. The
query tests read every call from the visits, from the rows and, where they are
kept, from the cells, and compare them.

Measured on 5.2 million visits (3.3 million browsers) with nothing kept from
an earlier read, every tab of 90 days together: 286 seconds from the rows,
45 from the cells where they fit — the Overview 64 seconds to 2–3, Site
engagement 22 to under 1, Campaigns 84 to under 1, Tracking links 10 to 2,
Geo 27 to 1–2; what is left is mostly the games' own reads. Writing 181 days
of cells at every level takes about a minute; they take 300 MB (12 MB of
accounts), the numbers of 3.3 million browsers 300 MB.

What a visit's landing page measured and what its signs say
(`VisitQuality`, docs/architecture/traffic.md "Presence") are on its row too:
`measured` (its page reported), `seen`, `engaged`, `datacenter`, `automated`
and `human_like`, worked out by `AnalyticsVisitRow` from `measured_at`,
`seen_at`, `engaged_at`, `bot_flags` and `quality_flags`. The cells sum them
over the visits whose page ran: `measured_visits`; of those, `seen_visits`,
`automated_visits` and `human_like_visits`; and `datacenter_visits` of every
one. Read straight from the visits, the same tests come from
`TrafficReportQuery::automatedTest()` and `humanLikeTest()`. `quality()` adds
them to what the figures leave out, and every split carries each group's
measured and human-like visits (`measured`, `humanLike`): the Overview's
sources table shows **Human-like** as a share of each source's visits whose
page reported, unpaid sources too, “—” where none did; Data notes add
**Opened in the background, never seen** and **Automated browsers**, of the
visits whose page reported, where any did, and **From datacenters** where any
came. The shares of measured visits — seen, automated, human-like — leave
visits recorded before pages measured out: nothing was measured on them. The
rows written before these columns came had `datacenter` and `automated` false
whatever the visits' bot flags said, so a second migration marks every day
already read as changed and the refresh reads those days again, a few dozen a
minute, Analytics reading the rows meanwhile; the datacenter share stays one
of every visit whose page ran, those visits included. The first migration
drops the figures the tabs kept, read before the rows had them.

What was played on a visit is on its row too — the attempts started on it,
the clicks on their results' share buttons and the attempts with such a click
(`attempts`, `share_clicks`, `shared_results`; an attempt is started on one
visit at most, so they add up to the different attempts) — and summed by the
cells, so the Overview's attempts and the result shares of the Overview and
Site engagement (`attempts()`, `resultShares()`) read an attempt or an event
only while the visits are read. A visit's day is marked when an attempt starts
on it or a share is clicked on one of its attempts (`StartGameAttemptAction`,
`GameEventRecorder`), and when its attempts or their share clicks go
(`games:purge-expired`, an unconfirmed account's purge). A visit credited with
an account keeps the post its session opened first (`session_post_id`, read
from every visit sharing its entry; none when the session opened none), and
the cells keep each day's accounts by device and that post
(`analytics_first_post_cells`), so Site engagement's accounts per first post
and those whose session opened no post (`firstPostAccounts()`,
`unattributedAccounts()`) read no session while the rows are read — a source
or a campaign chosen reads them from the credited visits' rows instead: a post
first opened on any visit of a session marks the days of the session's
credited visits (`RecordVisitPostAction`), and so does the purge of posts after
90 days. Measured on the same 5.2 million visits, nothing kept from an earlier
read: the Overview of 30 days 5–6 seconds to about half a second, of 90 days 3
to under 1, Site engagement of 30 days 3.5–7 to about a third of a second.

The registration funnel (`RegistrationFunnelQuery`) reads the cells too, while
`AnalyticsRollupGate::readsFunnelCells()` allows it
(`analytics.rollup.funnel_cells`). Each cell keeps the people the funnel counts
— its new visitors whose page ran, no crawler's (`landed`). What they did
counts on every visit of the period, whatever the visit — another day's, a
known one, one whose page never ran, one the filter leaves out, never a
crawler's — so each day also keeps, apart from any level, the people of its
visits no crawler made who took each step (`analytics_funnel_cells`: a set each
of `auth_opened`, `register_form`, `signup_submitted`, `social_started`,
`signed_up`, `account`, `activated`, `post_viewed`, `voted` and
`signup_refused`) for the day whole; by what opened the dialog
(`auth_trigger`) it keeps only who opened it, and by the mask of the reasons a
sign-up was refused (`signup_refusals`) only who was refused — all the funnel
reads there; and the people the funnel counts who landed on a post's
own page, by device, landing and post (`analytics_landing_post_cells`), what
no level is split by. A browser is given its number on the day a visit of it
took such a step, its page run or not, so a sign-up sent the day before the
landing is in that day's set. A period's people who landed are the union of
its days' sets in the cells of the coarsest level holding every column the
filter and the landing name — for one post, those of the post's own cells, the
filter naming no more than the device and the landing — and a step's people
the intersection of theirs with the union of the period's sets of each thing
it asks for: started signing up is the dialog opened and, of the registration
form's email sent and a provider gone on to, either (`rb_and`, `rb_or`). An
opener's people are counted the same way; a reason's from the union of every
mask holding its bit; the posts landed on most from the union of each post's
cells. A filter or a landing neither holds — a source or a campaign with a
landing, a country with a post — a period cut short, and the posts landed on
from a source read the rows. The days written before the steps were kept have
none of them:
once the cells are filled the refresh writes every day's cells again, the
earliest first, until each has them (`funnel_cells_through`,
`funnel_cells_filled_at`), the funnel reading the rows meanwhile; while the
cells are filled for the first time the steps go with them. A code-only
rollback is survived the same way: every run here stamps the moment it
brought the rows up to date twice, as `refreshed_at`, which every release's
refresh stamps, and as `funnel_refreshed_at`. The release before stamps only
the first, so from its first run the funnel reads the rows, and the next run
here, finding the two apart, writes every day's cells again — the people who
landed, which the release before left out, and the steps and the posts landed
on, which it left stale or past their 90 days — before the funnel reads them.
Measured on
450,000 visits over 45 days (10,000 a day, 306,000 in the last 30), nothing
kept from an earlier read: the funnel of 30 days 0.8 seconds to 8
milliseconds, of all 45 days 1.1 seconds to 10, landed on a post or the feed
0.4–0.5 seconds to 6–9 milliseconds, from one source 0.3 seconds to 14
milliseconds, the posts landed on most 80 milliseconds to 4; a source with a
post still reads the rows, 0.2–0.4 seconds. The sets take about 0.2 MB a day
(for 46 days, 5.8 MB of people who landed in the cells, 0.7 MB of steps and
2 MB of posts landed on); writing a day's cells again takes about a fifth of a
second, a sixth of it the funnel's, and every day's cells were written again
with the steps in one run of the refresh.

#### The sums of a game's days

A game's figures — its traffic by type, source, version and device, its
campaigns, sign-ups and countries (`TrafficReportQuery`'s game reads, on the
Games tab and a game's own Analytics and Value) — are sums, so Analytics also
keeps them a day at a time (`analytics_game_days`): the sums of the visits that
share a network day, a UTC day of arrival and one set of keys — channel,
source, campaign, version, device, country, signed in or not — with the first
of them to arrive. A sign-up not confirmed keeps its moment as a key, so whether
its window to confirm has closed is still a matter of when it is read; how
soon each confirmed one confirmed is counted as it is written, the thresholds
being constants. By country, and with every country together for a read that
names none. Every engine, no extension.

`RefreshAnalyticsGameDaysAction` writes a network day's sums again with its
rows, under the same rule as the cells — for every UTC day its visits arrived
on, a network day in another time zone running into the days on either side —
and the refresh fills the days without in turn (`game_days_through`,
`game_days_filled_at`). A game's figures read their whole UTC days from the sums
and the part days at the ends of a stretch — today so far, a window that
starts at a moment — from the rows, the same SQL, joined in one read
(`ArrivalWindow`); only while the rows are read, once the sums are filled, and
while `analytics.rollup.game_days` allows it
(`AnalyticsRollupGate::readsGameDays()`). Measured on 2.4 million visits of
one game, the four reads of a 90-day Games tab take about 60 milliseconds
instead of 15 seconds.

#### The people of a game's days

What a game's sums leave is its people: the visitors, the people behind its
attempts and what those attempts went on to — every one a count of different
people over every view or attempt of the window (`GameMetricsQuery`), which
the Games tab and a game's own Analytics read for the window, the window
before it and each version. Where the cells of each day's people are kept,
Analytics keeps these too, a UTC day at a time (`analytics_game_cells`): per
game, audience and version, the people who saw it, who started an attempt
that day, finished one of those attempts, reached the goal or started two or
more, and those whose attempts were shared, began signing up, went on to a
post, the feed, a page or the next game, or voted or rated there — each a
roaring bitmap — the accounts those attempts signed in, and the attempts'
sums: started, completed, goal reached, with a confirmed account credited,
shared, and with nobody to tell them apart by. A period's people are the
size of the union of its days' sets; the people who played again are a fold
of the days and versions in turn, each one's people with two attempts or
more and those it shares with the ones before it (`rb_or_agg` over them, as a
window).

A person is told apart exactly as `GameMetricsQuery` tells them apart: a
guest by the hash of the browser's game cookie (`visitor_hash` of the view or
attempt), a player by the account (`user_id`). A player is in a set by the
account's own id — dense, never given to another account (a sequence never
goes back), and within a set's 32 bits for the first two billion accounts. A
guest's browser gets a number of its own (`analytics_game_pids`, by the whole
hash): given in turn the first time a count sees the browser, never changed,
never given again — the highest is never let go, the next counts on from it
— and let go once no cell holds it. Neither number the site already had would
do. The browser numbers of the visits' cells (`analytics_pids`) are given only
to a browser with a recorded visit whose page ran — with Record visits off, or
a play whose visit was not recorded, a guest of a game has none — they are
keyed by 64 bits of the hash, so two browsers sharing those would be one
person, and they go once the browser's visits are purged, after 400 days,
while the sets of its plays are kept as long as the attempts. A browser's
first assignment is no better: a game with no open period records a `view`
with no assignment and no version, a replay can start from none, the purge of
an unconfirmed account deletes assignments, and a browser's first is a search
no index serves.

`analytics:refresh-visits` counts them, a step of its own before the visits —
one that fails is reported and the visits are still brought up to date
(`RefreshAnalyticsGameCellsAction`): the days marked as changed; then every
day once it is over and an hour more has passed (`GameCellDays`: a play begun
late in a day mostly finishes then) and ten minutes since, longer than a
change takes to be kept, counted whole, the earliest first — on deploy, every
day of what was played before — passing over days nothing was played on
(`game_cells_through`); then the days after it — today, and yesterday for its
first hour — up to a moment ten minutes ago, every five minutes, at once when
one of them was marked (`game_cells_moment`): a new count beside the earlier
ones, which go once ten minutes older than it — never the one just before it,
however long the refresh had stopped — so a read that learned the earlier
moment still finds its cells after the next count. A count after that can
take them: while the refresh keeps up, only four minutes or more after the
next one; once the refresh had stopped for ten minutes or more, as soon as
its next run, a minute later. A read still going then finds none of the open
days' cells, and its figures come out short rather than read from the events
and attempts — but a read is one of a game's figures (`GameMetricsQuery`), a
query or two, well under a second at the sizes measured below. At night the last
`analytics.rollup.recheck_days` days are counted again. Each count is read first and inserted after, under a lock
on the state's row the purge of the numbers takes too. Measured on 718,000
views and 398,000 attempts of 30 days, the days take about half a second each,
an open day's count up to its moment about as long.

A game's figures take the days counted whole and the open days up to their
moment from the cells, and whatever they don't cover from the events and
attempts themselves, the same SQL, in one read (`AnalyticsGameCellsQuery`,
`GameCellWindow`): the part days at the ends, a day marked as changed, the
time since the moment; and of the open days' attempts begun before it, what
came of them since — found by the event every such change is recorded with
(`completed`, `goal_reached`, `account_attributed` and what the funnel counts
an attempt's events by), an account confirmed since by when it was, and an
attempt completed, its goal reached or taken by an account since by the
moment it keeps of it, which stays when the event goes (the purge of an
unconfirmed account takes the events it recorded on a guest's play it never
took). A
person read live is looked up by their browser's number; one whose browser
has none yet is in no cell, and counted on their own. So a game's figures
are the same as reading every view and attempt, at any moment, however long
ago the refresh last ran — but for a read still going when the count it
learned is taken, above. Once a day has closed, every writer of what they
count of it tells it in the change's own transaction
(`MarkAnalyticsGameCellsAction`): `GameEventRecorder` for the events that
come with every change after an attempt began, whichever action records them
— an attempt completed, its goal reached, taken by an account, an account
credited to it confirmed, shared, sent on, a sign-up begun — and, whatever the
day, the deletions no moment tells: the views and the attempts' events
`games:purge-expired` deletes, and the attempts, views and events of an
unconfirmed account purged. An account taking a guest's play leaves it the
guest's, counted by the browser; deleting an account deletes only the emails
of its plays, which the cells don't count. The figures of a device or a
country, a window within a day that is over (no cell fits it: Today's window
before), more than 31 days marked at once, and open days counted longer ago
than `analytics.rollup.stale_minutes` read every view and attempt; so does
everything while the cells of each day's people aren't read, before the game
cells are filled, or while `analytics.rollup.game_cells` is off. Its tests
read every figure both ways on every engine, and compare them.

Measured on the same 5.2 million visits, the Games tab — with its option lists,
nothing kept from an earlier read — of 30 days about a quarter of a second
instead of two (four on a first run), of 90 days a quarter to a third of a
second instead of two; a game's own Analytics of 30 or 90 days about a fifth
of a second instead of nearly two. A first read with nothing in memory takes
about a second. The numbers of 685,000 guests take 163 MB, the cells of 30
days under 2 MB.

Everything else that keeps a tab quick is deliberate and kept together:

- the session's keys and tags are columns of each visit, so no read joins the
  visit a session began with;
- hours and blocks of days are conditional counts between bound boundaries,
  never date arithmetic or a branch per engine;
- a period is at most 93 days;
- asking for the page reads no visit: the open tab is read once the page is in
  a browser (`wire:init`), and only the open tab, its Source filter's options
  with it;
- every tab reads a bounded number of queries however many sources, campaigns,
  links, segments, posts or visitors there are, each checked by a test;
- the tabs slow to read on a busy site — every tab but Journeys, and Funnels,
  which keeps each funnel's figures by itself
  (`GrowthAnalyticsPage::READ_CACHED`) — and the Source and Campaign options are
  kept for everyone who may open the page for `analytics.read_cache_minutes`
  (10) minutes once read (`AnalyticsReadCache`), keyed by the tab and what in
  the address its figures depend on (a filter the tab ignores is left out), and
  read ahead of the administrators for the views likeliest to be opened (below);
  the page says "Figures read HH:MM UTC" and offers Refresh, and saving,
  deleting or restoring a segment, or saving a tracking link, drops everything
  kept, so it is read afresh.

Other thresholds, each a product rule in `config/analytics.php`: a city needs
20 visitors for a row of its own, the rest of its country counted together; the
Overview lists the ten sources the most people came from and the rest as "Other
referrals" ("Other sources" when tagged visits are among them); a chart marks
at most six things — a version published, a paid campaign's first click, a
comparison started; a segment needs 100 new visitors before its rate is shown
and its source ten accounts before it gets a verdict; a creative needs 500
visitors before it can be named a campaign's best.

#### The moments of each step

The rows and the cells say whether a person took a step on a day, never in what
order or how long after another. `analytics_moments` keeps that: one narrow row
for each step a person took (`AnalyticsStep`) — who, which step, on what (a
post, a game, a medal), which kind of it (what opened the sign-in dialog, which
round of a game), the second it happened, the day it counts on, the visit it is
counted with, the session it was done in, and of a game's step the version. The
same step on the same thing, in the same second and on the same visit, is one
row. It is worked out from what was recorded, wherever that is kept, and is
written again when written wrong or lost — but for the session of a paid
click's steps once the posts that showed it going on are past their days
(below). The Funnels tab counts from it ("Counting a funnel" below).

- **Steps of a visit** (`VisitSteps`): that it arrived, once its page ran and
  unless a crawler made it — as a visitor is counted everywhere —, and whether
  from a notification (`push:` and its kind) or in the installed app (`app`);
  each registration step; each post opened (since its first view) or shared; a
  guest's vote or rating answer that waits for an account, kept since the
  deploy that began to record its moment.
- **Coming back while a paid click holds the browser.** No visit is recorded of
  it, so the click has a step of its own (`came_back`) on each later UTC day
  the visitor came back on after a silence as long as ends a session: at the
  beginning of a stay kept beside it (`traffic_visit_stays`,
  `RecordHeldBrowserStayAction`, "Capture" in docs/architecture/traffic.md),
  or — before those were kept, and in a play gone on with in a tab left open —
  at the first thing the click recorded. What is done in its play on another
  visit, or a goal reached by confirming the account, is none, and a silence of
  the click's is none while the browser was busy with another click of its or
  with the play of another visit. Once the click's
  posts are past the days they are kept, its returns stay as written.
  Everywhere else a later visit is the return.
- **Steps of a game**, of the visit the play began on
  (`game_attempts.traffic_visit_id`), each from its event: the game seen, a
  play started, each round answered (its number, from 1), the play finished,
  its result seen, any other step of the flow come to, an email left, the
  goal reached (which), the result shared (where to), played again, left for
  the feed, a post, a page or the next game — a play with no result yet left
  (`game_quit`) told from one that had one (`game_left`) —, a duel started and
  finished (the
  rival's place, and `won` or `lost`) and the ladder finished. A step of the
  flow is told by its key (`game_events.step_key`), or by its type where the
  key was not recorded yet (`type:email_capture`). A game is seen as its own
  page opens; one a paid click or a shared result came before, as it is
  played. A play no visit was recorded of has none, as its visitor is none of
  Analytics'.
- **Steps of a member** (`AnalyticsMomentsQuery::members()`), by the UTC day
  they were done on: signed up, confirmed, activated, published a first post
  and first came back, from the account's attribution; each vote, rating
  answer, comment and published post, from the votes, answers, comments and
  posts themselves — the first three on the days the member's activity names,
  a post when its author ever had a day of it — so a Persona or a member of
  staff has none, nor does a vote or a comment from before those days were
  recorded. A vote taken back is none once its day is read again; a comment
  deleted since still is. A guest's vote counted once they signed up keeps
  the moment the guest cast it, and is a member's step of that day only when
  the member voted that day — and none beside the guest's own of that day on
  the same post, unless cast after they signed in or confirmed the new account:
  it is one vote. Once the
  guest's is past the days a visit's posts are kept, the member's says it. A
  guest who signs in to an account they had, in a session of its own, was
  another person by the number that session has, and the vote is a step of
  each. Each medal, with its tier, at the moment it was
  given — but for one taken back, or given for what came before the medal was
  switched on, whose moment says nothing —, and each day of a streak, by how
  many in a row it made, those a freeze kept counted, at the moment it was
  counted. A guest's days counted as they sign up have moments of days gone by
  that nothing marks: the nightly reading of the last 60 days writes those.

**One person.** Until an account is known, the person is the browser, by the
number the rows know it by. A member has one number
(`account_attributions.person_key`, given the first time it is asked for and
kept, `NumberMembersAction`): that of the browser they signed up in, so what
it did before is theirs, or one of their own when another account signed up
in that browser first; a member no sign-up is recorded of has one made of
their id. A visit is a member's when its browser had signed up or signed in
with their account by the time the visit's session was last seen
(`IdentifyVisitorsAction`) — so the whole visit a member signs in on, on any
device, and every later one, but not what a guest did on that device before.
Of two accounts on one browser, the one linked to it last by then: a browser
keeps the first sign-in of each, so the first of two people to come back to
it is taken for the second.

**One session.** What an unpaid visit recorded was done in its session, and
counts on its network day — but for a sign-in, which goes on a visit up to a
day old, and one more than `analytics.session_minutes` (30) after that visit
was last seen has no session. A paid click keeps what its browser does for days
while no other visit of it is recorded: what came after a silence that long,
and all after it, has no session either — its visitor's stays, kept since the
deploy that began to, count as no silence. Of no session known, a step counts on
its own UTC day. Once a click's posts are past the days they are kept, its
other steps stay as they were written: with a post gone, a silence would show
that was none. A member's step was recorded without a visit, so it is put on
the session their other moments then were in, on whatever device, the latest of
several, while no such silence lies between — a visit the site records itself
is seen again on every page, which counts as no silence, as do the stays kept
beside a paid click —, looked for from the start of the day before; after one it has no session, and is counted with the
paid click that held their browser then, or with none. What is done in a play
gone on with after the visit it began on ended — a duel a week later — is
counted with that visit, as Analytics counts a share of it, but in the session,
and on the day, of the visit its browser — or, signed in, any browser of the
member's — was then on, found the same way (`ofPlaysGoneOnWith()`: nothing
marks the older day). It says nothing of whose the visit is: that stays by what
was done in its own session. What the account itself reached is counted with
the visit it is credited to, as everywhere, or with none.

`RefreshAnalyticsMomentsAction` writes them on the days
`analytics:refresh-visits` reads, after the rows and once those count as
brought up to date: a failure is reported, and nothing a tab reads waits on
it. A day is worked out whole and compared with what is written, and only the
difference is written, so a day read again writes nothing. Until every day has
them, the days without are filled, the earliest first, from the first
visit's (`moments_through`, `moments_filled_at`): after a failure from the day
that failed, and from the first again when a release that writes none ran in
between (a code-only rollback, `moments_refreshed_at`), since it took the
marks of the days that changed with it, or one that knows other steps
(`moments_of`): a new step is filled from what was recorded before it. A day read again by itself takes the
members of the days beside it along once anything of its visits changed.

Right after, where what a visit is worth counts by goals, the goals with a price
those steps reached are recorded of the visits that brought them
(`RecordGoalsReachedAction`, `docs/architecture/traffic.md`, "Worth by goals"),
after them the goals networks are told of (`TellGoalsReachedAction`, there too,
"Postbacks of a goal"), and last the plays marked that reached a goal of the
list their flow has (`MarkFlowGoalsReachedAction`, `docs/architecture/games.md`,
"Goals"), its own place kept in `flow_goals_marked_to`.

When an account goes (`ForgetMemberMomentsAction`), what its visits recorded
is given to whoever each visit is without it — the browser's new number, or
the other account of a shared one. What the account did goes with one never
confirmed; of a deleted one it stays under a number no browser leads to, but
for its medals and its streak, which go as the rest of its Engagement does, and
names only visits left under that same number and the one the account stays
credited to. An account can go while its day is read: what is written is
written with the accounts it is of held, and only if they are still what they
were when read — else the day is read again. One deleted during a code-only
rollback, by a release that knows no numbers, gets the number of its id
before the days are written again (`NumberMembersAction::forgetNumbersOfDeleted()`).

Measured on a day of 50,000 visits and 1,500 members who voted 30,000 times:
3.3 moments a visit, 200 bytes each with the indexes; a day read again with
nothing changed takes a little over half as long as its rows, which come first.
With one visit in five playing ten rounds and two duels: 7.3 moments a visit,
77 MB a day, written the first time in about a minute, and read again with
nothing changed in about nine seconds next to five for the rows. The events of
the games themselves take twice as much each and are kept as long.

#### Counting a funnel

A funnel is two to six steps, in order or in any order, the time a person has
for all of them, and who enters (`FunnelDefinition`, saved as `toArray()` gives
it). It is a question about moments the site already keeps, so one just made
reads the past as well. `FunnelQuery` counts it; whatever can't be counted is
refused as it is made (`InvalidFunnelException`, with the step it is about).

- **Who enters**: whoever took the first step on a day of the period, on a
  visit of the audience — paid or not, a source, a campaign, a device, a
  country, where it landed, a browser never seen before (`FunnelAudience`).
  What comes after counts on any visit, and may come after the period ends.
- **Attempts**: every time a person took the first step is an attempt, followed
  for the time the funnel gives, to the second. A person counts once, by the
  attempt that got furthest, the earliest of several.
- **In order**, a step counts at its first moment after the one before it,
  never the same moment; steps of one second count in the funnel's order, one
  that can be several of them for the earliest it is needed for. A game played
  again starts in the second that is asked for: that start comes after what the
  play before ended with. A step not taken ends the attempt, whatever came
  later.
- **In any order**, the first step counts wherever it is among the others, and
  the steps from it on that were all done within the time of each other.
- **Within one visit**, all of it is of one session (above), read to the end of
  the second day after the period: one that goes on longer without the pause
  that ends a session is no person's. A moment of no session known is of none.
  It is over once nothing of the funnel was done in it for as long as ends a
  session.
- **Coming back** is a session begun on a later calendar day (UTC, whatever day
  a paid click counts on) than the step before it (`from_day`, `to_day`: "the
  next day" is 1 to 1), or a return while a paid click held the browser, in a
  funnel in order alone. The first day they came back from `from_day` on is the
  one looked at: past `to_day`, the attempt ends there.
- **Votes on several posts** count at the last of them, each post once, at the
  first vote on it ever kept, before the period or not — or, within one visit,
  at the first in that visit — from the second step on, as an attempt begins at
  one moment.
- **What a share is taken of**: the attempts whose time is over
  (`FunnelFigures::$settled`), told by the first step's moment in any order
  too, whether all is done by then or not: counting whoever is done sooner
  would make the share better than it is. Whoever may still get there is told
  apart (`$open`), so a funnel of the last days doesn't look worse than it is.
- **Time between steps** is the median, of steps in order alone.

It is one pass of windows over the moments of the funnel's steps, read by their
days and sorted by person once: the later a row, the later the next moment of
every step after it, so the first of the rows ahead has the earliest of each,
and each step is one pass from the last back to the second. What a figure is
split by is read with the moments, never joined to the attempts afterwards, and
the people of an audience are not looked up first: PostgreSQL guesses the
number of either as a few and looks each up on its own, minutes instead of
seconds. `FunnelQueryTest` counts journeys made up at random one person at a
time as well, and the figures must be the same. Nothing is read until the
moments are of every day (`AnalyticsRollupGate::readsMoments()`).

Measured on 5.5 million moments of a million people over 90 days, with
production's planner settings, nothing kept from an earlier read: a period of
95,000 people in 0.1 to 3 seconds, of 400,000 in 1 to 8, of the whole million
in 3 to 19 — the most for six steps within one visit —, split by source in
about the same; two to three times that on a machine busy with other work.

**The people of a step** (`FunnelPeopleQuery`) are the same rows the figures
are summed from (`FunnelQuery::people()`), so as many are listed as are
counted. They are those who stopped after the step — did it, not the next one,
and have no attempt that still has time — or everyone who got to it
(`FunnelCrowd`). So who got to a step are those who got to the next, those who
stopped and those who may still go on, as the funnel's own screen has them.
The share who didn't go on is the screen's too: of those whose time was over
once. Where a visit begins an attempt, some of them have come back since and may
still go on: they are of that share and not listed, and the drawer says how
many.

- **Who they are** (`split()`): by source, device, country and kind of page
  landed on, how many got to each step and how many went no further, in one
  read for every step and both crowds, so moving between them reads nothing.
- **Which people** (`crowd()`): the latest first, no more than 100,000 — of
  each only the moment their attempt began with and when they did the last
  step (in any order, the first one, which dates such an attempt), twelve
  bytes, so the whole list is kept and any page of it is opened without
  counting again. More than that says so; a source, a country, a device or a
  day narrows it.
- **A page** (`page()`) reads its 50 people alone: the ID their journey opens
  by, the visit their attempt began on, when it began and when they did the last
  step. A list is kept as long as the figures are: whoever has been forgotten
  since, or whose moments a refresh wrote anew — a guest who turned out to be a
  member — is left out of the page. A deleted account is counted and listed,
  with neither its ID nor its browser's; one of the site's own is named, and
  their journey opens by the browser's ID alone.
- **One person** (`find()`), by the `visitor_…` or `user_…` ID, when they are
  among them: the funnel counted for their numbers alone. A deleted account's
  ID finds nobody.

Of a million people, who they are takes as long as the figures, and so does the
list; a page of it, the first or the last, a few hundredths of a second, and one
person as long as a page.

**The game a step starts, unfolded** (`FunnelGamesQuery`) is about the same
people again: those who got to the step (`FunnelQuery::arrivals()`), each in
the one version of a game they started there — of several, the one they got
furthest in, the first of as far —, so the versions add up to the step. Of each
version, how many got to each of its marks (`GameVersion::scale()`) and to the
result (`PlaysInside`). A start counts while the funnel would count it: from
the moment they got to the step until their attempt was over, within the one
visit where that is the time they have; a round and a result only after a start
of the same version, and each by its own moment, never told by a later one: a
play begun before, in another tab, can be gone on with. Of two games begun in
one second either can be the one that got there. So of a step narrowed to a
version, in order, a mark has as many people as a funnel with that round as its
next step would; of any version it can have fewer, each person counting in one
of them alone, and of a funnel in any order too, which takes a round from
before the start as well. The moments of the step's people and of the games are
sorted once, together: about as long as the funnel's own figures, for 30 days
one to two seconds on the site measured above.

The people of a step are shown in a drawer over the funnel's screen (`FunnelPeople`), a
component of its own: drawn at once, then who they are, then the list, each
kept as the figures are, so another tab, page or value counts only what it has
not counted yet. What is looked at in it — the step, who, what they are told
apart by, what the list is narrowed to and its page — is `FunnelPeopleChoice`,
in the page's address as `people`: the drawer tells the page after each change,
without asking it for anything. Once the screen's figures are asked for afresh,
nothing of the drawer's kept from before then counts (`FunnelReadings`). An ID
is looked for among everyone of the step, whatever the list is narrowed to; what
that shows, like the list, is what the visit was, and only a journey opened is
written to the log. A journey opened from there is looked up on the
Journeys tab, written to the log as asked for from a funnel, with the funnel
and the choice left in the address. The tab then says what became of whose
journey it is — looked for among the people again (`find()`), since an address
can name anybody — and leads back to the same page of them. Looking up somebody
else drops the funnel.

#### Saved funnels and goals

A funnel is saved under a name no other has (`funnels`, `SaveFunnelAction`):
what it counts, as `FunnelDefinition` stores it, and whether it is a goal — a
goal is a funnel marked as one, its last step what is reached. At most 200.

- **The site's own goals** (`BuiltInGoal`, 18 rows the migrations write) are of
  the whole site, from any arrival, or of a game, from its start. Nobody
  changes, archives or deletes them; one is copied to make another. What one
  counts changes with a migration alone.
- **Deleting** only marks a funnel, so Undo (`RestoreFunnelAction`) brings it
  back as it was; not while another has taken its name. A goal campaigns are
  judged by is neither deleted nor made a plain funnel (docs/architecture/traffic.md,
  "Campaigns by goal"). **Archiving** takes it
  off wherever funnels and goals are picked, its figures still read, until
  `UnarchiveFunnelAction` offers it again.
- **A name** is compared as it looks: in any case, with one space between
  words. Whatever takes one, or adds a funnel, waits its turn on one row of the
  site's own goals, so two administrators never save the same name at once.
- **Changes** are made at the version the editor was drawn from
  (`lock_version`), on the administrator's locked row, and each is a line of
  the funnel's history (`funnel_events`).

**The Funnels tab** is there while `analytics.funnels.enabled` is on, as it is
unless it is switched off; what is saved stays saved. It reads
nothing itself (`FunnelsTab`): the list and the editor are Livewire components
of their own, so nothing typed or counted there reads the page again. The page
keeps in its address which list is shown, which funnel is open and what is
looked at in it, and whose editor is open (`BuildsFunnels`).

- **The list** (`FunnelList`) is drawn at once and its figures come after it:
  what is kept already with it, the rest a few at a time, each request asking
  for the next — the period's own first, then those they are compared with. One
  that can't be counted leaves the others theirs. A click on the list itself
  waits for the funnel being counted then; the page and the editor don't.
  Another period, or goals alone, draws another list in its place (its key
  names them), so a count asked for before never puts the old one back.
- **One funnel** (`FunnelScreen`) is its own component too, and everything
  looked at in it — the period before, a split of who entered, another funnel
  beside it, of whose traffic and how both are drawn — the page's state, given
  to it: another choice draws another screen in its place, so none waits for a
  count or is put back by one. What it shows is read as the list's figures are,
  one figure a request, in the order the screen is read. What it says of them
  is `FunnelReport`'s: a share is of those whose time is over alone; **where
  most are lost** is the step from which the largest share of them went
  on no further; a step recorded only since a day inside the period says so, and
  from one not recorded yet as the period before began nothing is compared.
- **A game unfolded** (`inside` in the address: the step, and the version
  looked at where it isn't the one most started) stands under its step
  (`UnfoldedGame`), read after the screen's own figures and kept as they are.
  While another funnel stands beside this one nothing is unfolded.
- **A split** (`FunnelQuery::by()`) puts each person under what the visit
  they entered on was — its device, country, source, campaign or landing page —
  so the groups add up to everyone who entered. The first twenty are kept, the
  rest counted together: by their own figures, or — of more values than are
  read, as campaign tags can have — as everyone but those shown. Traffic
  sources splits a goal the same way, by paid source and campaign together
  (`byPaidCampaign()`).
- **A game's own analytics** lists the funnels with a step in the game
  (`GameFunnels`): of those saved and not archived, the ones narrowed to it
  first, then those of any game, with the figures of the page's days read as
  the list's are (`ReadsFunnelFigures`) — of more days than Analytics reads at a
  time (`analytics.max_range_days`), of the latest, which the card says. It leads to a funnel's screen and, by
  `build=game-{id}`, to the editor with the game's start, a round, its result
  and a sign-up begun. Nothing of the game's own figures comes from a funnel.
- **What each step cost** is there for a funnel only paid visits enter. It is
  what the clicks of its audience cost on the period's days
  (`FunnelSpendQuery`), whether their page ran or not, by how many got to the
  step: of a funnel that begins further on than the landing, the clicks that
  never got there too. What a network reported that no click took is no person's and left out.
- **Another funnel** is counted beside it with both of the same traffic, all,
  paid or unpaid, in place of each one's own; everything else either lets in
  stays. Steps are matched by their place.
- **The figures** (`FunnelReadings`) are kept as a slow tab's are, below, but
  one funnel at a time, by what it counts and the days counted: the editor's
  preview, the list and the screen, or two funnels that count the same, read
  them once, and the same days are never taken for the ones another period
  compares them with. A split and the spend are kept beside them. Nothing is
  kept while the moments can't be read.
- **The words** a funnel is said in (`FunnelWords`) take the names of today
  (`FunnelNamesQuery`), read once for the whole list; whatever is no longer
  there is called by its number.
- **The editor** (`FunnelEditor`) holds each step as a form does — every field
  as text (`FunnelStepDraft`) — by a key that stays with it as steps are moved.
  What is wrong with a step is `FunnelDefinition`'s own refusal, said beside
  it; a definition without one is counted under the form (`FunnelPreview`), a
  component of its own for each, so counting never holds up the building. What
  a funnel names already is offered whatever became of it (`FunnelChoices`).
  Closing it with something changed asks first.
- **From another tab** (`openAsFunnel()`) a new one starts with the steps of a
  card, or the way from a campaign to an account (`FunnelStart`), of the people
  the tab is narrowed to: `build=as-{start}` in the address and the audience in
  `for`, read back as a saved one is. The registration card's other pages take
  in a game's, which a funnel's don't, and the editor says so.
- **A goal over Overview's sources** (`SourceGoals`) is a component under the
  table, which stays the tab's own: it counts the goal chosen by source, of the
  page's days and device alone as the table is (`FunnelReadings::sources()`),
  and hands the figures to the column's cells in the browser. The goal is the
  page's state and no part of what Overview is kept by, so choosing one reads
  nothing of the tab again.

#### The figures kept, and read ahead

What a tab slow to read shows, and what the filters offer, is kept once for
everyone who may open the page (`manage-traffic-sources`), not once per
administrator: nothing a tab, the shell (`AnalyticsView`) or a query under them
returns depends on who reads it. None asks for the account, the session or a
policy, with two exceptions, both kept apart: a tracking link's details lead to
its game, and Games' traffic periods to their results in Experiments, only for
someone who may manage games, so on Games and with details open that
permission is part of the key (`GrowthAnalyticsPage::readState()`) — Games'
link to Record visits asks for `manage-traffic-sources`, which everyone who may
open the page has; and every
address in the figures — Open Tracking, a game's or a link's page — starts with
the site's address the page was asked at, so that is part of every key too. The
period an administrator last chose (`ReportPeriodMemory`, in their session) only
decides which period the page opens on, and the period is part of the key.
What is kept holds plain values only: the cache gives back no object
(`cache.serializable_classes` is false), so Retention's rows leave out the
share each sentence is phrased from, and a test checks every tab for objects.

Figures being read are read once: a request asking for the same key while
another reads it — a second administrator, or the read ahead — waits for it, at
most `AnalyticsReadCache::WAIT_SECONDS` (30), and reads the figures itself only
when none were kept by then (a cache lock per key, held at most 120 seconds, as
long as a request may take). Refresh never waits, reads now, and keeps what it
read for everyone. Figures are as of the moment their read began — the time the
page says — and a read that ends after one begun later, such as a read ahead
still reading when an administrator pressed Refresh, keeps nothing over the
later one's figures. The store is the target's `CACHE_STORE` — the host's Redis
on a deployed target (the environment contract's Cache / Redis section), the
file store on a developer's machine; Redis, database and file locks all hold
across processes.

`analytics:warm-figures` reads them ahead, every five minutes
(`AnalyticsWarmFiguresCommand::EVERY_MINUTES`, in the background, never two runs
at once): each tab slow to read, with the options, for the views likeliest to
be opened. Those are the page's default period with no filter, at each site's
address an administrator opened it at, then each administrator's latest period,
the latest first, at most `analytics.read_ahead.views` (4) views; every view's
Overview is read before any view's next tab. Each view is read signed in as the
administrator who last opened it — the schedule signs nobody in, and a tab read
as nobody would leave out what its readers may open — and a view whose
administrator may no longer open the page is not read. It builds the page as `mount()` and `load()` settle it for such a view
(`GrowthAnalyticsPage::readAhead()`), so it keeps the figures under the very
keys the page asks for, and builds every address as a request to that site's
address would. Opening the page, or choosing a period, notes the view
(`AnalyticsReadCache::opened()`, one cache entry of every administrator's latest
view). Figures still kept a minute past the next run are not read again, so
what an administrator just read is left alone and everything read ahead is read
again before it lapses: the figures of a view read ahead are at most five
minutes old. After the tabs come the funnels whose screens were opened last
(`AnalyticsReadCache::openedFunnel()`, at most `analytics.read_ahead.funnels`,
3): each one's figures alone, over the same views. A run reads nothing once no
administrator opened the page for `analytics.read_ahead.idle_hours` (24), nor
while the tabs read the visits themselves (`AnalyticsRollupGate::reads()`
false): every read would then be the slowest there is. It starts no read after `--seconds` (240), so a run ends
before the next is due, and logs each run (`analytics.figures.read_ahead`: the
views, the figures read and found kept, the failures, the milliseconds).
Measured on 5.2 million visits over 181 days, a run reading the default 30 days
cold takes about 21 seconds and keeps 11 entries (the nine tabs and the two
options), the default and 90 days together about 75 seconds and 21 entries
(Experiments, of no period, once); opening every tab after it takes about a
tenth of a second in all, instead of the 21 to 27 seconds the first
administrator to open a cold view waited.

### Filters

`AnalyticsFilter` holds the period, a device or either, a source key and a
campaign key — both together when both are chosen, never one silently winning —
and the path a breakdown has opened, every column of it named by
`AnalyticsDimension`. The Campaign filter lists the campaigns of the chosen
source; choosing a source a chosen campaign doesn't belong to drops the
campaign. Some parts of the page read fewer of the filters, and each says so:

| Part | Reads |
| --- | --- |
| Overview's sources table, Referral performance and Data notes; Site engagement's Compare sources; Campaigns' Paid sources and a paid source's segments | the period and the device |
| Games, Retention | the period and the device; "The source and campaign filters don’t apply on this tab." while one is chosen |
| Experiments, Landings' comparison | none: a comparison reads the visitors each version was assigned |
| Journeys | none: a journey is one visitor's or member's, whatever the period |
| Funnels | the period: each funnel says itself who enters it |

Overview's sources table, still counting every source, lights the one the page
is narrowed to: the source chosen, or the paid source of a paid campaign chosen
(`AnalyticsView::campaignSource()`). It asks `AnalyticsVisitsQuery::by()` to
keep that source, so one past the ten biggest takes the last place, and is
titled "All traffic sources" while a source or a campaign is chosen. A campaign
named by its tag belongs to no one source, and lights none.

### Raw SQL

Each read that Eloquent cannot express without loading millions of rows is a
registered boundary in `tools/phpstan/architecture.neon`, with its reason in
docs/architecture/http-and-database-boundaries.md and a behaviour test:

- `AnalyticsVisitsQuery` — the people of the period's visits, in all, per
  dimension with the rest counted together, per bucket, and who came back,
  from Analytics' own rows of the visits or from the visits themselves, and
  where they fit from the cells of each day's people (`rb_or_agg`);
- `AnalyticsCellsQuery` — a day's cells, every level in one `GROUPING SETS`
  pass, each step's people `rb_build_agg` of the browsers' numbers, and the
  day's registration steps in another — the day whole, by opener and by the
  reasons refused — for `RefreshAnalyticsCellsAction` to insert;
- `RegistrationFunnelQuery` — the registration funnel: each person's steps
  summed up first, then the people of each step (`SUM(CASE WHEN …)`), of each
  opener and of each reason, from the rows; or, where the cells fit, the size
  of the intersections and unions of the period's sets (`rb_and`, `rb_or`,
  `rb_or_agg`, `rb_and_cardinality`);
- `FunnelQuery` — a funnel an administrator built, counted from the moments of
  each step: the next moment of every step after each row by windows, each
  person's best attempt, then the people of each step and the median time
  between two;
- `AnalyticsContentQuery` — the posts the period's visits opened, and the
  accounts whose session opened each first;
- `TrafficSegmentsQuery` — a paid source's segments, each click's segment
  worked out once and every segment counted in one read;
- `RetentionQuery` — weekly cohorts as conditional sums over one read of the
  accounts, each account's days joined once and folded by a conditional
  `MAX`;
- `TrackingLinksQuery` and `ComparisonPeriodsQuery` — literal searches with
  `ESCAPE`;
- `GameMetricsQuery::periodFunnel()` — how far the visitors each period sent to
  each version got: once counted, the sums of the hours of its assignments
  (`analytics_period_hours`) beside the assignments of the hours since and of
  those changed, joined by `UNION ALL` in one read;
- `AnalyticsGameCellsQuery` — the people of a game's days, each step's people
  `rb_build_agg` of their numbers per day, game, audience and version; and in
  `GameMetricsQuery`'s place, a window's people as `rb_cardinality(rb_or_agg(…))`
  over the cells beside the views and attempts read live, the people who
  played again as a fold of the cells (`rb_or_agg` as a window function).

`JourneyQuery`, `LandingExperiencesQuery`, `AnalyticsMarkersQuery` and
`AnalyticsRollupQuery` are Eloquent alone. Everywhere every value is bound, every grouping column comes
from `AnalyticsDimension` or `SegmentParameter`, and there is neither date
arithmetic nor a branch per engine, so each read means the same on PostgreSQL,
SQLite and MariaDB — the cells alone are PostgreSQL's, with the rows read
everywhere else.

## Experiments

A traffic period is an experiment: each Apply on a game's Traffic tab starts one
(docs/architecture/games.md, "Traffic"), and a period that shares its visitors
between two versions or more compares them. Nothing is set up on Experiments;
there is no experiment of its own to start, pause or stop.

`GameMetricsQuery::periodFunnel()` reads, per period and version, the visitors
the period assigned (`game_assignments.period_id`) and how far each got —
started, completed, saw a result, left an email, reached the flow's goal — and
the confirmed accounts credited to those attempts, of them the matured and the
activated. A visitor assigned again in a later period stays this one's here.
`PeriodComparison` turns that into the comparison, one rule for Growth →
Experiments, Analytics → Experiments, the Landings card and the badge on a
game's Analytics periods:

- every rate is a share of the visitors assigned (intent to treat);
- the reference is the version with the largest share, the lower number among
  equals; every other version differs from it by percentage points (Growth →
  Experiments) and relatively (Analytics → Experiments);
- the primary metric is the confirmed accounts for anonymous visitors and,
  since logged-in players make none, the players who reached the goal;
- the data badge is One version, No visitors yet, Too early until every version
  has `TwoProportionTest::MIN_ACCOUNTS` (10) of the primary metric, then Enough
  data;
- how sure a difference is comes from `TwoProportionTest` (pooled
  two-proportion z-test, 10 conversions on each side): Strong evidence from
  95 %, Ahead or Behind, not sure yet, from 80 % (whichever side leads), else No
  clear difference;
- a rate that can't be read says why: Not in this flow (the version never asks
  for an email), Already signed up (registrations and activation of logged-in
  players), Needs 7 days (no account has matured), No visitors yet.

`ComparisonVerdict` says what the period shows so far: a winner only on strong
evidence on the primary metric (the reference itself when every other version
is strongly behind), Paused while the game of an open period is paused, no
winner yet while it runs, and for an ended period that the versions didn't
clearly differ or that there was too little to tell. `SampleRatioCheck` checks
the assignments against the shares (chi-square, untested below five expected
visitors a version) and flags a split that looks off below p < 0.001.

**By any goal.** Under a period's table `PeriodGoals` compares its versions by a
goal of Analytics → Funnels, whichever the flow has. `FunnelDefinition::fromGame()`
asks the goal of the game's players: a landing, the game seen and the start of
any game or of any version of this one become the start of this one, whatever
else the goal begins with comes after it, and what is asked of a play of any
game is asked of this one until the player goes on to another. `PeriodGoalQuery`
takes the starts `FunnelQuery` says ended in the goal and the period's plays, each
by the visit it was begun on and the second it began — which is what its start
was recorded as — and counts the period's assignments whose plays are among both,
each once: so the rate is of the same visitors as every other figure of the
period, a play after its end among them. Each time the goal was reached counts
for one play, the last begun before it (`FunnelQuery::finishedLast()`), as it
does for one visit in Traffic sources: what one play brought is never another's,
though both were on one visit or in two periods. `PeriodComparison` tells the difference and how sure it is by the
same rule. The two are brought together by a union grouped by visit and second,
no join: no engine can tell how many plays end in the goal, and one that expects
a few looks each up on its own. The starts are read a day beyond the plays on
both sides, as a paid visit's day is its network's, and as many days after as the
goal gives, for a later play to take what is its own. A play begun on no recorded
visit has no moments and reaches nothing. `PeriodGoalQuery::untold()` refuses, with the reason,
a period longer than `analytics.max_range_days` and one that began before what
the goal counts is kept from (`traffic.retention_days.visit_details` of what is
done with posts, `games.retention_days.events` of plays): guests' votes go sooner
than members', so what is left would favour whichever version signs up more.
The count is made once a goal is chosen, after the page is drawn, and kept as
the tabs' figures are (`PeriodGoalReadings`, `AnalyticsReadCache`) by what the
goal counts; the page keeps the goal in its address.

Delete period hides an ended period (`game_traffic_periods.hidden_at`,
`HideGameTrafficPeriodAction`): Experiments stops listing it and offering it in
the period switcher, its own address shows it with "Hidden from Experiments",
and Undo puts it back. A period still open can't be hidden. Nothing of it goes —
its shares, assignments and attempts stay, a game's own tabs and Landings still
read it — and who hid or showed it is a log line (`games.period.hidden`,
`games.period.shown`). The navigation counts the comparisons running now: open,
not hidden periods of games not archived with two versions or more.

### Splits and test links

A split for a source (docs/architecture/games.md, "Splits for a source") is a
period with a scope: anonymous visitors from one paid source, or one of its
campaigns, get shares of their own, the closest split winning. Each split is
its own comparison period, named by its scope (`TrafficPeriodScopesQuery`:
"Trust Your Taste · Anonymous visitors · ExoClick tests"), and a general period
that ran beside one reads "Everyone else". Only the visitors a split gave a
version are in its period: a visitor keeps their version when they come back
from another source, and stays in the period that first assigned them, so
comparisons never mix. Splits need a recorded click, so with Record visits off
they assign nobody. Value, postbacks and Traffic sources stay per game.

A test link to a version (docs/architecture/games.md, "Test links") plays it
through the preview and records nothing — no click, cookie, assignment,
attempt or event — so it never reaches Experiments or Analytics.

### The hours of a period's assignments

A period's funnel counts every assignment the period ever made, and a period
runs as long as its shares stay — weeks of a busy site's visitors. Every
assignment is of one period, one version and one UTC hour, so the funnel is
also kept an hour of assignments at a time (`analytics_period_hours`): of the
assignments a period made to a version in the hour, how many there were and
how many of them started, completed, saw a result, left an email and reached
the goal, and their attempts and the completed among them; beside them, the
confirmed accounts credited to their attempts by the UTC day each signed up
on, with the activated among them (`analytics_period_hour_accounts`) — the
day decides whether an account has matured, the cut always being a midnight.
Every engine, no extension.

An hour stays open while it or the hour after it is the current one
(`PeriodFunnelHours`): what the plays of its assignments start, finish and
lead to mostly happens then, and nothing tells of it. Once it is closed, every
writer of what the funnel counts of one of its assignments marks the hour in
the change's own transaction (`MarkAnalyticsPeriodHourAction`, the token new
on every change): a play started from an assignment hours or days old, an
attempt completed, a result seen (whichever action records it), an email
left, the goal reached, an account credited to one of its plays confirmed or
activated, and the results seen and emails `games:purge-expired` deletes, the
plays and assignments of an unconfirmed account removed — with the results it
saw on a guest's play it went on with — and the emails of an account deleted. `analytics:refresh-visits` counts them first every minute
(`RefreshAnalyticsPeriodHoursAction`): the hours marked, each unmarked once
counted unless it changed again meanwhile; then every hour closed ten minutes
since — longer than a change takes to be kept — the earliest first, from the
first assignment's (on deploy, every hour of the assignments already made),
passing over hours nobody was assigned in (`period_hours_through`); and at
night the hours of the last `analytics.rollup.recheck_days` days again, a
check that nothing was missed. An hour is read first and written after, so
counting never holds a lock on what playing writes — under the lock on the
state's row the people of the games' days are counted under too, taken before
the hour is read: a run started by hand beside the scheduler's counts an hour
only once the other is done with it, so it never writes what it read before
the other's count over it, nor adds its sums to the other's.

`GameMetricsQuery::periodFunnel()` takes the hours counted from their sums,
and the hours since — two or three — and the hours marked from the
assignments themselves, the same SQL, in one read (the marked hours read
first): the same figures as reading every assignment, at any moment, however
long ago the refresh last ran, so nothing waits on it and no staleness
decides. A cut inside a day, and more than 100 hours marked at once, read
every assignment; so does everything while `analytics.rollup.period_hours` is
off or no hour is counted yet. Measured on 696,000 assignments of 30 days
(24,000 a day): the funnel of a period of 500,000 assignments in tens of
milliseconds instead of two to three seconds — Landings' comparison and
Experiments read one period, the Games tab up to 20 — and every hour of them
counted in six seconds.

## Segments and tracking links

A segment (`traffic_segments`) is an administrator's slice of a paid source's
clicks by the parameters they carry — site, zone, campaign, creative, device,
country — each condition "is any of" or "is not any of" its values, every one
met (`SegmentRules`: at most 8 conditions of 25 values; a source holds up to 20
segments). A campaign is typed by its id in the network and kept as the id of
one of the source's own campaigns. Its verdict compares its accounts per new
visitor with its source's: Too little data below 100 new visitors or 10
accounts on the source, Strong from 125 % of the source's rate, Block candidate
at 50 % or less, Average between. Saving holds to `lock_version`; deleting only
marks the row, so Undo can bring it back (`SaveTrafficSegmentAction`,
`DeleteTrafficSegmentAction`, `RestoreTrafficSegmentAction`). Blocking stays on
Traffic sources → Report.

A tracking link (`tracking_links`, "TL-{id}") is a tagged address to a game, a
page of the site or a path of its own (`TrackingLinkUrl`: the path's own
parameters kept, any `utm_` ones replaced). Its five tags are unique across
links — `utm_content` and `utm_term` stored as `''` when empty — so the visits of
one set of tags are one link's; another link with the same tags is refused
("Another link already uses these tags: TL-12"). Once a visit came through a
link only its name can change, so what it counted stays its own; edits hold to
`lock_version` (`SaveTrackingLinkAction`). A link can be made before any visit,
and its figures are those of the sessions that came by its tags, as Campaigns
counts them.

## Journeys

A visitor is looked up as `visitor_` and the first hex digits of its visitor
hash — at least eight; a range of hashes, so every engine's index serves it,
and a list to choose from when browsers share the digits. A member is `user_`
and the account's id, their journey every browser they signed up or signed in
with. `JourneyQuery` reads the latest steps of each kind (`JourneyTimeline`
shows at most 200): visits with their page and referrer while the details are
kept, the posts each session opened, versions assigned with the period's
shares, attempts, sign-up and share buttons pressed, the moment an email was
left — never the address — and the account's sign-up, confirmation, activation
and returns. Beside them, the first, converting and last non-direct touch.

A session's posts are one step at the first opened; what its member voted,
commented and made is another, at the moment the visit kept for the first
(`acted_at`). A visit from before that moment was kept says only how many, so
the step is drawn at the earliest it can have been, and says so. A guest can
neither vote nor comment, so that is when the browser came to be signed in
during the session: its first sign-in, or the sign-up when the account was
signed up in that browser (the sign-up's `visitor_hash`), or the sign-up
anywhere when the browser has no sign-in of its own. Otherwise it is the first
post the session opened, or the session's start. If a later visit of the same
session did keep its moment, that moment isn't taken for the first, and the
step is never drawn later than it. A sign-up Google or Facebook confirmed within a minute is one step
with its confirmation.

Every lookup is written down (`LogJourneyLookupAction`, `analytics.journey.lookup`:
who looked, the ID, and whether it was typed, picked, opened from the people of
a funnel's step or from an address) — once an ID is complete, never what was typed on the way to one.

## Access

Experiments is an active administrator's who may manage games (`manage-games`);
Analytics one's who may manage traffic sources (`manage-traffic-sources`). The
navigation item, every page and every Livewire request ask, and so does every
action. A moderator sees neither.

## Data kept

| What | Kept |
| --- | --- |
| Visits, with their session's keys and tags and their counts of votes, comments and posts | 400 days (`traffic:purge-expired`) |
| The posts a visit opened and shared, and when a guest's vote on each was cast (`traffic_visit_posts`) | 90 days from the first |
| The times the visitor of a paid click was on the site while it held their browser (`traffic_visit_stays`) | as long as the click's visit |
| Members' activity days (`user_activity_days`) | 400 days; an unconfirmed account's go with it |
| Segments, a deleted one only marked | for ever |
| Tracking links, never deleted | for ever |
| Hidden periods | for ever, as every period |
| Analytics' own rows of the visits (`analytics_visits`) | as long as their visit |
| The moment of each step (`analytics_moments`) | as long as the visit it is counted with, and 400 days from its own when on none; of a post opened, shared or voted on as a guest, 90 days, as the row it is read from; what an account never confirmed did goes with it |
| The number Analytics knows a member by (`account_attributions.person_key`) | as the attribution; another once the account is deleted, which leads to no browser |
| Each browser's first day (`analytics_people`) | 400 days from that day, as the visits; then moved on to the earliest day of its visits left, and gone with the last of them (`traffic:purge-expired`) |
| The cells of each day's people, their accounts and each post's people (`analytics_cells`, `analytics_cell_accounts`, `analytics_post_cells`) | until every visit of the day is gone (`traffic:purge-expired`); a day the cutoff runs through is written again from the visits left |
| A browser's number (`analytics_pids`) | until no row of Analytics names it, but the highest, which the next number counts on from |
| The sums of each day's games' visits (`analytics_game_days`) | as the cells |
| A tab's figures and the filter options, for everyone who may open the page (cache) | 10 minutes (`analytics.read_cache_minutes`), or until Refresh, a segment saved, deleted or restored, or a tracking link saved |
| The view each administrator last opened or chose — the period and the site's address (cache) | 24 hours from their latest (`analytics.read_ahead.idle_hours`) |
| Which funnels' screens were opened, and when each last was (cache) | 24 hours from the latest (`analytics.read_ahead.idle_hours`), no more than 5 of them |
| Who stopped or got to the end of a funnel, by an attempt's number and time alone (cache) | 10 minutes (`analytics.read_cache_minutes`) |
| The accounts of each day by the post their session opened first (`analytics_first_post_cells`) | as the cells |
| The people of each day's registration steps (`analytics_funnel_cells`) | as the cells; who viewed a post as long as the posts each visit opened, 90 days (`traffic.retention_days.visit_details`), the day then written again without them |
| The people who landed on each post (`analytics_landing_post_cells`) | as the cells, but a post only while the visits keep the post their session landed on, 90 days (`traffic.retention_days.visit_details`): `traffic:purge-expired` then lets it go and marks the day, written again without it |
| The hours of each period's assignments and their accounts (`analytics_period_hours`, `analytics_period_hour_accounts`) | as their assignments, kept for ever; an hour something of which is purged or removed is counted again |
| The people of each game's days and the accounts their attempts signed in (`analytics_game_cells`) | as what they count: a day's visitors until its views go (`games:purge-expired`, 400 days), the day counted again without them; its attempts' people as long as the attempts; a count of an open day up to a moment until it is ten minutes older than the newest and not the one just before it |
| A guest's number in a game's people (`analytics_game_pids`) | until no cell holds it, but the highest, which the next number counts on from (`games:purge-expired`) |
| A day of a game's people changed since it was counted (`analytics_dirty_game_days`) | until it is counted again |
| What Retention reads of the visit and attempt an account is credited to — its source key, device and game (`account_attributions.credited_source_key`, `credited_device`, `credited_game_id`) | as the attribution, the source key and device past the purge of the visit; the game until the attempt's pointer is let go |

The privacy page is the owner's to update before Record site visits is switched
on (docs/admin/traffic-sources.md, "Privacy page").
