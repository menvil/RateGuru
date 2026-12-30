# HTTP and database boundaries

This document records the validation and persistence rules enforced by custom
PHPStan rules under `tools/phpstan`. PHPStan is the authoritative general
architecture check; focused Pest tests remain only for endpoint contracts and
behavior that static analysis cannot prove.

## HTTP validation

Every HTTP controller action that accepts user input must type-hint a dedicated
`FormRequest`. Controllers consume only `validated()` or `safe()` data.

Inline calls to `validate()`, `validateWithBag()`, `Validator::make()`, or
`validator()` are not allowed in controllers. Livewire and Filament keep their
framework-native validation lifecycle and are outside this rule.

Authorization remains in policies. A `FormRequest::authorize()` method may
delegate to a policy, but must not introduce a second authorization rule.

Model and resource abilities are defined in their model policy. Global
abilities that do not belong to one model are defined as named gates backed by
a focused policy class. Controllers, Form Requests, Livewire components, and
Filament pages may call Gate or policy abilities, but must not inspect RateGuru
roles or capabilities directly. Actions may repeat the same ability check as a
defence-in-depth boundary; they must delegate to the policy instead of
reimplementing the rule.

## Presentation writes

Controllers, Form Requests, Livewire components, and Filament classes may
validate input, invoke an Action, and shape their response or local UI state.
They must not persist Eloquent models directly. Model, Eloquent Builder, and
relationship mutations such as `save()`, `update()`, `delete()`, `create()`,
and `updateOrCreate()` belong in `app/Actions`.

This restriction is type-aware. Framework state APIs such as Filament
`$form->fill()` are not Eloquent calls and remain allowed.

HTTP controllers also do not own Eloquent reads. Route-model instances may be
passed to a Query Object, Action, or response, but query construction,
relationship loading, aggregates, and pagination belong in `app/Queries`.

Query Objects and policies are read-only. Eloquent mutations, row locks, and
transactions in either namespace are rejected. Atomic mutations and their
locks belong in Actions; policies may only decide authorization.

## Eloquent first

Application reads and writes should use Eloquent models, relationships, scopes,
and dedicated classes under `app/Queries`. `Model::query()` is Eloquent and is
the preferred explicit query entry point.

`DB::transaction()` remains allowed for atomic application work. Direct Query
Builder access and direct SQL execution are rejected by the architecture guard.

There are currently no reviewed low-level Query Builder exceptions.

## Raw expressions

Raw expressions are allowed only when Eloquent has no equivalent that preserves
the same efficient database operation. User-controlled values must always be
passed as bindings.

The reviewed boundaries are:

- `AnalyticsContentQuery` for Analytics → Site engagement, which counts the
  posts a period's visits opened: conditional `COUNT(DISTINCT CASE WHEN … THEN
  visitor_hash END)` and sums over the rows each visit keeps of its posts — in
  all, per source, and per post, only the posts opened at all (`HAVING`), the
  most opened first — and the different browsers of the accounts whose session
  first opened each post, through a `NOT EXISTS` on an earlier post of the
  session.
- `RegistrationFunnelQuery` for Analytics → Site engagement's registration
  funnel, which counts people rather than visits: each person's registration
  steps over a period's rows summed up first (`MAX(CASE WHEN … THEN 1 ELSE 0
  END)` grouped by the browser's number), then the people of each step among
  those of the steps before it (`SUM(CASE WHEN …)`), the people under each
  opener of the dialog (`COUNT(DISTINCT …)`), and under each reason a sign-up
  was refused (`(signup_refusals & ?) <> 0`, a bound bit each). Where the cells
  of each day's people fit the read, the same figures as the size of the
  intersections and unions of the period's roaring bitmaps — the people who
  landed `rb_or_agg` of the cells', each step's `rb_or_agg` of the day's
  registration steps (`rb_and`, `rb_or`, `rb_cardinality`,
  `rb_and_cardinality`), each reason's of the masks holding its bit
  (`FILTER (WHERE (signup_refusals & ?) <> 0)`) — PostgreSQL with the
  roaringbitmap extension only.
- `FunnelQuery` for Analytics → Funnels, which counts the people who took the
  steps an administrator picked, one after another and in time, from the
  moments of each step (`analytics_moments`): the next moment of every step
  after each row by windows over a person's moments (`MIN(CASE WHEN … END) OVER
  (…)`, by rows from the last step back to the second, by `RANGE` over the
  first second of a day for coming back, `LAG` for votes on several posts) —
  each step's a query of one `WITH`, read through `fromRaw`, as an older SQLite
  can't parse six steps nested in one another —, each person's best attempt
  (`ROW_NUMBER()`), then the people of each step (`SUM(CASE WHEN …)`) and the
  median seconds between two (`AVG` over the middle ranks), a tie of a split
  settled by its values, the one without last; and of the attempts that got to
  the end at one moment the last begun (`ROW_NUMBER()` again).
- `PeriodGoalQuery` for how many of the visitors a traffic period gave each
  version reached a goal: a distinct count of its assignments by version
  (`COUNT(DISTINCT …)`) over the plays `FunnelQuery` says ended in it, told by
  their visit and the second they began, which each engine writes its own way.
- `FunnelPeopleQuery` for the people of a step in Analytics → Funnels: over
  `FunnelQuery`'s one row a person, how many of each source, device, country
  and landing page together got to every step and how many of them went no
  further (`SUM(CASE WHEN …)`, grouped by the four), in one read.
- `FunnelGamesQuery` for the game a step of a funnel starts, unfolded: the
  moments `FunnelQuery`'s people got to the step, sorted once together with
  the moments of the games (`UNION ALL`), the time each start has carried to
  the rounds and the result after it (`MAX(…) OVER (PARTITION BY … ORDER BY
  …)`), then the rounds each person answered in a version, a bit each in two
  numbers (`SUM(DISTINCT CASE WHEN … THEN 1 << … END)`), and the one version
  each counts in (`ROW_NUMBER()`), in one read.
- `FunnelSpendQuery` for what the paid clicks of who enters a funnel cost: the
  whole and the part of it that is an estimate (`SUM(CASE WHEN …)`), in one
  statement.
- `AnalyticsVisitsQuery` for Growth → Analytics, which counts people rather
  than visits: conditional `COUNT(DISTINCT CASE WHEN … THEN visitor_hash END)`
  and sums over a period's visits — in all, per dimension of the visit with
  the people past the top groups, or too few to list, counted together and
  those of no value counted apart or left out when asked, per value asked for,
  per group of a dimension's columns among values of its first — the five
  campaign tags of the sessions of some campaigns, which tell tracking links
  apart — per pair of two dimensions' values, per day, or per hour or block of days
  between bound boundaries — ordered by the people of each group; the values of a dimension ordered by their people, for the page's
  filters; the people who came back, through an `EXISTS` on an earlier visit of
  the browser; the sums of what the paid clicks cost, their pages run or not,
  per dimension or nested dimensions; the first day each value came on, as
  `MIN(network_day)`; and the result shares of the attempts played on the visits.
  Where the cells of each day's people (`analytics_cells`) fit a read — its
  whole days, every column it filters or splits by in one level — the same
  figures, splits and lists come from them instead: each step's people as
  `rb_cardinality(rb_or_agg(…))` over the cells' roaring bitmaps, the sums
  summed, and the people who came back as a `WITH RECURSIVE` fold of the
  period's days through `fromRaw` (PostgreSQL with the roaringbitmap
  extension only).
- `AnalyticsCellsQuery` for what those cells are written from — and each
  post's people of a day by device (`analytics_post_cells`) — a day's rows of
  `analytics_visits`: one `SELECT` with `GROUPING SETS` over every level, each
  step's people `rb_build_agg(pid) FILTER (WHERE …)`, the sums beside them
  and the paid clicks' own, and the next browser numbers by
  `ROW_NUMBER()`; and the people of the day's registration steps, one
  `SELECT` with `GROUPING SETS` for the day whole, by opener and by the mask
  of the reasons refused (`analytics_funnel_cells`), and of each post landed
  on (`analytics_landing_post_cells`) — inserted by
  `RefreshAnalyticsCellsAction` through `insertUsing`, never `DB::statement`.
- `AnalyticsGameCellsQuery` for the people of a game's days
  (`analytics_game_cells`): a UTC day's views and attempts of every game,
  whole or up to a bound moment, each person's attempts summed up first and
  then each step's people `rb_build_agg(pid) FILTER (WHERE …)` beside the
  accounts they signed in and the attempts' sums, and the next browser numbers
  by `ROW_NUMBER()` — inserted by `RefreshAnalyticsGameCellsAction` through
  `insertUsing`; in `GameMetricsQuery`'s place, a window's visitors and the
  people behind its attempts and their events as
  `rb_cardinality(rb_or_agg(…))` over the cells beside the views and attempts
  of every stretch they don't cover, the people who played again as a fold of
  the cells (`rb_or_agg` over the cells before, as a window function); and the
  numbers no cell holds (`NOT rb_contains`) for the purge (PostgreSQL with the
  roaringbitmap extension only).
- `CommentListQuery` for arithmetic comment ranking, the viewer's language first (one `CASE` of bound values), and each thread's replies numbered by one `ROW_NUMBER()` window, so the first few of every thread are read in one query.
- `ComparisonPeriodsQuery` for literal LIKE searches over the titles, internal
  names and slugs of the games whose traffic periods Growth → Experiments lists.
- `EngagementConditionPreviewQuery` for what a condition row counts for every member at once in the condition
  editor's preview: one `COUNT`, `COUNT(DISTINCT local_day)`, `SUM` or `MAX` grouped by member, chosen from a fixed
  list.
- `EngagementLevelMembersQuery` for how many members with XP are at each site level: a `COUNT` aggregate
  grouped by level.
- `EngagementMedalAwardsQuery` for how many members have each medal, or each tier of one: a `COUNT(DISTINCT user_id)`
  grouped by medal or tier.
- `FeedQuery` for arithmetic vote ordering, the viewer's language first (one `CASE` of bound values) and literal LIKE searches.
- `GameMetricsQuery` for a game's figures: conditional and distinct counts of
  its attempts, answers, emails and events, per version, flow or content set,
  per device, country or country group of the recorded visits behind them, or
  per traffic period and version from the visitors each period assigned — the
  result screens among them read with an `EXISTS` on the attempt's events;
  the rounds several versions' attempts answered, those that got to their result, and
  what each did first after it, the least id of its events within 30 minutes
  joined by `UNION ALL` to the plays the same person began next;
  and the visitors, the people behind the attempts and those who started more
  than one, counted over rows grouped by person first rather than by a
  distinct count of every row; and of the attempts sent
  to a post, the people who saw a sign-in form or signed up there within 30
  minutes of the attempt's way on, and of those, whose account is confirmed —
  the moment 30 minutes on, with the minutes bound, written per engine
  (`minutesAfter()`); and, per traffic period and version, the sums of the
  hours of its assignments once counted (`analytics_period_hours`) beside the
  assignments of the hours since and of those changed, joined by `UNION ALL`
  in one read.
- `GamePostPickerQuery` for literal LIKE searches over the titles and author usernames of the posts a game round may show.
- `GamesQuery` for literal LIKE searches over game titles, internal names and slugs.
- `MatchedUsersQuery` for literal LIKE searches.
- `MediaAuditIssuesQuery` for a literal LIKE search over issue paths, and the
  most severe issues first, ranked with a `CASE` over their severity.
- `ModerationCommentsQuery` for literal LIKE searches over comment text, author
  usernames and post titles.
- `ModerationPostsQuery` for literal LIKE searches over post titles and author
  usernames.
- `ModerationReportsQuery` for literal LIKE searches over reported content,
  reporters, reasons and messages, and for how many open reports point to each
  listed report's target: a correlated `COUNT` subquery.
- `ModerationUsersQuery` for literal LIKE searches over usernames, names and
  email addresses, and for the reports on each listed person's posts and
  comments: a correlated `COUNT` subquery.
- `PersonasQuery` for literal LIKE searches over Persona usernames, names and
  display names. A search that is a language code (`ru`) also finds the
  Personas that write that language, and the Language filter narrows to them:
  both match the languages a Persona writes in with `whereJsonContains`, which
  every engine supports, never raw SQL.
- `PushStatsQuery` for Growth → Notifications, Stats: grouped counts of
  subscriptions, of the asking and install windows' steps, of each kind of
  push by how far it got, and of the installed app's opens and people.
- `RatingVoteCountsQuery` for each option's answers on a post counted from
  the votes: a `COUNT(*)` grouped by post, question and option, inserted into
  `post_rating_totals` by `RefreshPostRatingTotalsAction` through
  `insertUsing` in the transaction of the write that changed them, and
  compared with the stored totals by `ratings:rebuild-totals`
  ([configurable voting](../rating/configurable-voting.md), "Stored
  totals"). The cards read the stored totals, never this count.
- `RetentionQuery` for Analytics → Retention, which follows new accounts in
  weekly cohorts: per source and game, conditional sums of the confirmed
  accounts that signed up between each week's bound boundaries, of those of
  them that came back on day 1, day 7, day 30 and any of days 1–7 — whether
  one did read from its days of activity, joined once and folded per account
  by a conditional `MAX` over bound day numbers — of those inside the period,
  and of the period's, over one read of the accounts, the source, device and
  game copied onto each attribution as it was credited so that no visit is
  read, never a row per account and never arithmetic on dates.
- `StudioPlansQuery` for literal LIKE searches over publication plan titles and
  over their authors' usernames, display names and names.
- `StudioActionsQuery` for literal LIKE searches over the Action queue: the
  publication's title and its Persona's username, display name and name.
- `StudioSamplesQuery` for literal LIKE searches over the text of Content
  Studio's writing samples, and for how many samples the sample library holds
  in each language: a `COUNT` aggregate grouped by language.
- `TrackingLinksQuery` for literal LIKE searches over tracking links' names,
  sources, campaigns, contents and terms.
- `TrafficChanceSampleQuery` for the chances of an account: conditional counts
  of the matured visits that reached each step and of those that became
  accounts, per game, source, channel, device, country and rounds answered.
- `GoalPostbacksQuery` for the Postbacks card of a goal: a `COUNT(*)` of the
  clicks that brought it, and of those from before postbacks are kept, grouped
  by source, campaign, the rule that sent it and what became of the postback of
  each.
- `TrafficGoalSampleQuery` for the chances of a goal with a price: the same
  visits counted the same way, with those that brought the goal — each time it
  is reached credited to the last visit it was reached from, by
  `ROW_NUMBER()` over the attempts of `FunnelQuery` that ended at one moment,
  and only the times that share nothing they counted, walked by a recursive read;
  and, of a few people named, which of their visits did and when first, of the
  times since the last one recorded of each.
- `TrafficReachQuery` for how many of the impressions a network billed reached
  RateGuru: the network's impressions and amount per day, campaign, site and
  zone, and conditional counts of the visits of the same slices that came,
  opened the page and started the game, both streamed in order of source and
  day and matched one source's day at a time.
- `TrafficReportQuery` for the traffic reports: conditional sums and counts of
  a period's visits per level of the tree, site or zone, campaign, stage and a
  game's versions, ordered by the accounts they brought; and their sign-ups —
  confirmed, never confirmed or still waiting against a bound cutoff, and how
  soon confirmed — per dimension, only groups with a sign-up, the most first.
  A game's figures over whole UTC days sum the sums of its days
  (`analytics_game_days`) again, the part days at the ends read from the rows
  the same way, the parts joined by `UNION ALL` in one read.
- `AnalyticsGameDaysQuery` for what those sums are written from: a network
  day's rows of games' visits that arrived on one UTC day, grouped by every
  key a game's figures read and by the moment of a sign-up not confirmed (a
  `CASE`), each sum the very SQL `TrafficReportQuery` reads a game's visits
  with; and those summed again with every country together — inserted by
  `RefreshAnalyticsGameDaysAction` through `insertUsing`.
- `TrafficSegmentsQuery` for a paid source's segments on Analytics →
  Campaigns: which segment each of the source's clicks is in, each segment's
  conditions bound once in a `CASE`, then the people of the whole source, of
  each segment and of none as conditional `COUNT(DISTINCT CASE WHEN … THEN
  visitor_hash END)` and sums over those flags in one read; and the people a
  draft's conditions catch, through a bound `WHERE`. Every column comes from
  `SegmentParameter` or `AnalyticsDimension`.
- `TrafficSpendQuery` for reconciling spend: the sums of the visits' prices and
  counted spend and of the day's figures by origin, and the spend no visit took.
- `TranslationAiUsageQuery` for Translation AI usage: sums conditional on a
  call's status, and the UTC hour or day a call falls in, written per engine;
  and, per provider and model, the calls inside a period counted beside the
  latest `completed_at` of all its calls.
- `AnalyticsVisitsQuery` and `AnalyticsContentQuery` again, for what each
  visit's row keeps of the attempts started on it and, credited with an
  account, of the post its session opened first: the sums of its attempts,
  share clicks and shared results over the rows or the cells, and the
  different browsers of the accounts per first post — `COUNT(DISTINCT
  visitor_key)` over the credited rows, or the size of the union of the
  roaring bitmaps `AnalyticsCellsQuery` builds of a day's credited visits by
  device and first post (`analytics_first_post_cells`, `rb_build_agg(pid)`).
- `AnalyticsRollupQuery` for the first days `traffic:purge-expired` moves
  browsers on to: the earliest network day of each browser's rows whose page
  ran, a `MIN(network_day)` grouped by browser, one row a browser.
- `VoteTypeCountsQuery` for a post's or a comment's up and down votes, counted
  in one grouped pass after a vote sets its stored counters.

Literal LIKE searches use `LikePattern` and an explicit SQL `ESCAPE` clause so
user-supplied `%` and `_` characters are not interpreted as wildcards.

Adding another raw boundary requires updating the executable registry,
documenting the reason here, and adding a behavior test.

The PHPStan allowlist is exact and class-based. Directory-wide exclusions are
not accepted. A new exception must therefore update
`tools/phpstan/architecture.neon`, this reviewed-boundaries list, and a semantic
test for the query result. Those semantics are certified against the
[SQLite runtime contract](database-support.md); cross-engine migration smoke
jobs do not expand that guarantee.

## Static enforcement

PHPStan rejects the following patterns before merge:

- inline `Request::validate()`, `Validator` facade, or `validator()` calls in
  HTTP controllers;
- access to unvalidated request input in HTTP controllers, regardless of the
  request variable name;
- direct RateGuru role/capability checks such as `isAdmin()`, `isModerator()`,
  or `canCreateContent()` in controllers, Form Requests, Livewire components,
  and Filament classes;
- direct Eloquent persistence from those presentation classes;
- controller-owned Eloquent reads and pagination;
- writes, locks, or transactions inside Query Objects and policies;
- direct database facade access outside the exact infrastructure allowlist;
- `DB::transaction()` anywhere in the presentation layer;
- raw Eloquent or Query Builder methods outside the exact reviewed allowlist.

The rules use resolved PHP types, class names, and namespaces. Calls such as
`Auth::guard()->validate()`, `$client->get()`, `Model::query()`, relationship
queries, Filament `$form->fill()`, framework-native Livewire validation, and
`DB::transaction()` inside Actions or Services are intentionally allowed.
Every rule has fixture tests covering both violations and false-positive cases.

## Stable pagination

Every paginated query must finish with a unique deterministic ordering column,
normally the model primary key. Sorting only by timestamps or aggregate scores
is insufficient because multiple rows may share the same value.

Eloquent pagination may only be created by a Query Object registered in
`architecture.paginationBoundaries`. Every entry identifies the owning class
and method, its unique final order, and behavior tests that request consecutive
pages with tied sort values and assert that rows neither move nor overlap.

## Review enforcement

The `Architecture & static analysis (PHPStan)` CI check is the executable
contract. Its custom rules are covered by violation and false-positive fixtures.
The pull request template requires an explicit architecture review, and
`.coderabbit.yaml` gives CodeRabbit the same path-specific boundaries as a
supplemental reviewer. Neither the checklist nor AI review replaces the CI
check.

RateGuru has no PHPStan baseline: the previous 226 suppressed findings were
resolved and `phpstan-baseline.neon` was removed. CI publishes a suppression
inventory in the workflow summary, PR comment, and downloadable JSON artifact;
all counters must stay at zero. Reintroducing any suppression fails the baseline
guard, and `rateguru.*` architecture identifiers are never suppressible.
