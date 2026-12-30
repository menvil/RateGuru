# Growth → Games

A game is a few rounds of choices with a result at the end, built in the admin
panel under Growth → Games and played by visitors at `/games/{slug}`. The first
mechanic is **Versus**: two pictures per round, and the player picks one. The
first game made with it is "Trust Your Taste".

The domain is built so further mechanics (swipe, quiz, rating, blitz) fit beside
Versus. Only Versus exists, and no mechanic interface is extracted until a
second mechanic needs one. Everything that is not Versus-specific — flows,
versions, traffic, attempts, results, events and metrics — does not know which
mechanic a game uses.

One deployment is one brand with its own database, so nothing here carries a
site id. The brand's name comes from Project settings and every URL from the
router.

## Layers

| Layer | Tables | Written by |
| --- | --- | --- |
| Draft | `games`, `game_content_sets`, `game_rounds`, `game_round_options`, `game_round_persona_picks`, `game_result_profiles`, `game_flows`, `game_flow_steps` | the editors' actions, under `lock_version` — renaming and restoring a set or a flow too |
| Version | `game_versions` (snapshot JSON), `game_version_assets`, `game_version_posts`, `game_version_content_sets` | `PublishGameVersionAction` only |
| Traffic | `game_traffic_periods`, `game_traffic_shares` | `ApplyGameTrafficAction`, `EndGameTrafficSplitAction`, `PublishGameVersionAction` (taking traffic over) |
| Runtime | `game_assignments`, `game_attempts`, `game_answers`, `game_duels`, `game_duel_answers`, `game_email_captures`, `game_events` | the player's actions |

Writes live in `app/Actions/Games`, reads in `app/Queries/Games`, and pure
logic — scoring, coverage, flow rules, assignment — in `app/Support/Games`,
which never reads config, the clock or translations, so its tests run without
the application.

Locks are always taken in one order: the administrator's user row, then the
game, then the content set, then the flow. Traffic locks the game; an answer
locks its attempt.

## Database checks

Three rules are kept by the database itself, alike on every engine:

| Constraint | Holds |
| --- | --- |
| `game_round_options_source_shape_check` | a post option holds no uploaded picture: `source = 'upload' OR asset_id IS NULL` |
| `game_traffic_shares_percent_check` | a share is 1 to 100 percent |
| `game_assignments_identity_check` | an assignment names exactly one of `user_id` and `visitor_hash` — a signed-in player or an anonymous browser, never both |

That an uploaded option holds no post is `SaveContentSetAction`'s to keep, not
the database's: the post purge detaches `post_id` (`ON DELETE SET NULL`), and
MariaDB refuses a `CHECK` on a column with a referential action, so no engine
checks it and all three agree.

SQLite takes a `CHECK` only with its table, so on SQLite these three tables
are written whole, in `CREATE TABLE` statements of their own, while PostgreSQL
and MariaDB add the same named constraint to the table `Schema::create` made.
That is the engine-specific exception [Database
support](database-support.md) asks to be written down: the SQLite statement
repeats the columns, keys, referential actions and enum sets by hand, so both
branches of each migration must describe one table. The shared behaviour test,
`tests/Feature/Database/GameTablesTest.php`, holds each check — with the round
options' cascade, post detach and asset restriction — on all three engines.

### Duel steps

A Duel step keeps its settings as scalars, like every step
(`DuelStepSettings`): its ladder as `persona:set` pairs in order, the boss
last; the rematch sets as ids; the gate (`before_boss`, `before_second`,
`never`) and what Not now does there (`play_unsaved`, `account_only`); the
save reminder's screens and the share buttons as names. Its texts outnumber
the step's seven text columns, so a Duel keeps them by key in `texts`, each
key's translations in `texts_translations` (`GameFlowStep::text()`,
`textTranslations()`); Translation Center lists and writes them like the
columns, and a version copies them into its snapshot by key. An empty text
is not stored: players read the site's own words. `GameFlowValidator` keeps
the Duel right after Full Result, each rival a Persona of its own on a set of
its own, and — with the facts `GameFlowFactsQuery` reads — each set the
game's, not archived, with rounds, and answered whole by its rival.
`GamePublishReadiness` holds a version with a Duel to those rules, and checks
each of its Duel sets as it checks the main set.

### What a game is measured in

`GameMechanic::scale()` declares what the way through a game of the mechanic is
counted in, a `GameScale`: only `Rounds` so far, the rounds in the order of the
snapshot (`round_index`), as many as the version has (`round_count`). Whoever
shows how far players got asks the version (`GameVersion::scale()`, from the
mechanic frozen in its snapshot), not the game, and takes from it the name of a
mark, what comparing mark by mark is called, and which mark is halfway —
null for a scale with no share of the way, as of a game without an end: its
versions are compared mark by mark alone. A new mechanic adds its scale there,
and no screen has to know of it. A scale says nothing of how a result is judged.

`GameStepsView` compares the versions with the most plays in the window, up to
three, by it: `GameMetricsQuery::reachOf()` (attempts by the rounds they
answered) and `resultsSeen()`, over the attempts each started. A difference from
the first version is coloured from 95 % confidence, by how many plays there
are rather than by how many got there (`TwoProportionTest::differ()`), so a
fall to nobody shows. `afterResult()` finds the first thing each attempt did
after its first `result_viewed` — written as the result's step is entered,
whether it is shown or asks for an account first — within 30 minutes: an event
of `AfterResult::EVENTS` of its own, or the Duel entered, or another attempt of
the game begun: by the same browser, or by the account a guest was in by then,
whose next play is an account's. Attempts that got there within the last 30
minutes are left out, as they may still do something. An `exit` to a post is
written by a step that opens the post by itself too
(`GameVersion::opensPostByItself()`), and the card says so.

### Duels in Analytics

A version with a Duel shows its ladder beside its rounds and results
(`GameMetricsQuery::ladder()`): from the attempts' events, the people of each
step — `result_viewed`, the Duel entered (`step_viewed` with `step_type`
`duel`), `duel_started` per rival's place, `gate_viewed`, `gate_dismissed`,
`ladder_completed`, `save_prompt_clicked` by screen — the fights lost and
rematches played, and the confirmed accounts credited to an attempt that had
entered the Duel before they signed up. The gate's steps show where the
version has a gate, and the guests' steps for guests only. Read live for the
version in focus, as its rounds are.

### Duels at play

A Duel's fights belong to the attempt (`game_duels`, each with its rival's
place, Persona, frozen set and target; `game_duel_answers`, one per round), so
they go to an account with the attempt when a guest signs up, and a new
attempt climbs the ladder again. A Duel is entered only by accepting its
challenge on the result (`MoveGameAttemptAction` with `acceptDuel`); going on
from the result without it passes the Duel by. Where a player stands —
the ladder, the gate, a fight, a win, a loss, the ladder beaten — is never
stored: `DuelLadderState` works it out from the fights, so a reload or a
return from a sign-in lands where the fights say. `StartDuelAction` starts the
next rival up the ladder, or a rematch after a loss on a set the rival
answered that the attempt hasn't fought it on, while the rival has rematches
left; the server alone picks the rival and the set. A guest at the gate goes
on only while the gate lets them fight without an account; otherwise the
server refuses the fight. `RecordDuelAnswerAction` scores a pick as
`RecordGameAnswerAction` does — the fight's row locked, only the round it
stands on, a repeat harmless, the outcome from the frozen set — and the last
pick ends the fight: won when the player matched as many rounds as the
target or more.

The page plays it in `PlayGame` (`PlaysDuel`), so the attempt is checked
as this visitor's the one way every step is: `acceptDuel` from the result,
`fight` and `rematch`, a pick through the same `choose` the game's round
sends — answered for the fight under way while the attempt stands on the
Duel — and `continue` on from it. `DuelPlayView` draws the screen the fights
lead to: the challenge set into the result, the ladder, a fight drawn as a
game round is (`GamePlayView::roundOf()`, the rival's pick shown with the
reveal), the fight's score with each pair as both played it after a loss,
the gate, and the ladder beaten. Each rival is drawn as a player is — the
@name frozen with the version and its picture — the last one named the
boss. A guest's way on to a gated rival opens the gate first (`gate_viewed`);
"Not now" starts the fight where the gate lets them, and the server refuses
it where it doesn't. The texts are the step's own where the administrator
wrote them, with `{rival}`, `{target}`, `{count}` and `{wins}` put in.
Otherwise they are the site's `games.duel.*` lines with their plural forms
(`DuelTexts`): when a text is left empty, or is still in the site's own
words (`DuelDefaultTexts`).

A new Duel step starts in those words: in English from
`GameFlowStepType::defaultTexts()`, and in every other language when
`SaveGameFlowAction` first saves it. That save also records the English the
translations were made from (`RecordProjectTranslationSourceAction::madeWith`),
so changing the English shows them outdated in Translation Center.

A release that rewords those lines leaves every text still in the old words
reading as the administrator's: said as written, in the old wording and in the
plural form for three. So a migration of that release brings the new words to
each step, and to the Duel step of each published version, wherever a text
still holds the old ones — a version froze such a text to be said in the
site's line — and leaves the administrator's own, as the pushes' shipped texts
are brought (docs/architecture/push.md, "Texts").

A preview plays the Duel too (`PreviewsDuel`): its fights live in the page's
locked state, judged against the frozen sets by the same rules
(`DuelLadderState`) and drawn from an unsaved attempt (`PreviewAttempt`),
and nothing is recorded. A draft's preview freezes the Duel's sets as saved,
the way Publish would.

## Scoring

A Versus round is **crowd** or **objective**.

- **Crowd.** The point goes to the post the site liked more: its share of
  upvotes, `up / (up + down)`, from the posts' own counters, persona votes
  included. The comparison is exact (`upA·nB` against `upB·nA`, no floats). A
  round is publishable only when both posts are published with a ready picture,
  differ, have at least `crowd_min_votes` votes each (10 by default), and their
  shares differ: by at least `crowd_min_gap` percentage points where the
  administrator asks for a gap (none by default, so only a tie has no pick).
  Both limits are set per content set. A gap is a product rule, not a
  significance test, and the editor says so.
- **Objective.** One option is marked correct. A round with an uploaded picture
  is always objective. Votes play no part.
- **Unscored.** A round can count for nothing. It is part of the progress and
  of drop-off, but not of the score, and is never coloured right or wrong.

A content set's Personas each choose A or B in its rounds
(`game_round_persona_picks`, one choice per Persona per round, saved with the
set by `SaveContentSetAction` and copied with it). A choice is not a vote: it
never changes a post's counters or the crowd's pick. A Persona's matches on a
set are counted like a player's, against the round's answer as the draft
decides it; `PersonaPicksFiller` makes choices for a strength asked for, and
spreads the strengths of Personas added together from none right to all
right.

`matches` is the number of scored rounds answered right; the score is
`matches × points_per_round`. Result profiles cover match counts, not points:
every count from 0 to the number of scored rounds belongs to exactly one
profile. The editor shows the equivalent points.

Publishing freezes everything the answer depends on into the version's
snapshot: for a crowd round both posts' votes, the limits and the preferred
side; for an objective round the correct option. Nothing is recalculated from
live votes while people play, and an attempt keeps its score, matches, maximum
and profile, so a result never changes after the fact.

The answer never reaches the browser before the pick, and the snapshot is never
part of Livewire state. Only an answer to the next round is accepted
(`round_index = rounds_answered`, the attempt row locked), and
`unique(attempt_id, round_index)` makes a repeated answer harmless. The page
sends the round on screen with each pick: a pick from a stale tab, made on a
round the attempt has already passed, records nothing and shows where the
attempt stands.

## Versions

A version is a content set and a flow frozen together. Its number rises
monotonically per game (`games.last_version_number` under the game's lock, plus
`unique(game_id, number)`), and numbers are never reused. The snapshot
(`snapshot_schema = 3`) holds the game's texts, scoring, rounds, profiles, flow
steps, the flow's goal, every translation, the Personas' answers in the main
set's rounds, and — for a flow with a Duel — the sets its ladder and rematches
play, each frozen as the main set is (rounds with the crowd's votes and answers
as they stood, profiles, Personas' answers), and the ladder: each rival's
Persona, its name then, its set and its target, what it matched on that set as
frozen. It is read through `GameVersionSnapshot`, which reads the schemas
before it too, 1 and 2 without Personas or a Duel, and schema 4, which adds
what a goal of Analytics → Funnels counts and is written only of a flow with
one: a release that knows no such goal reads every other version, and none of
these. Retired before going back to one, they get no new player, but a play
under way and a result shared from one still can't be opened there, so once
such a version has been played go back only to a release that reads schema 4,
or forward. Nothing is lost meanwhile: a release that reads it shows them
again. Schema 1 is a version published before goals existed, whose goal the
migration that added them wrote into `game_versions.goal` by the rule it
records. Publish locks a Duel's sets after the main set, in the order of their
ids; the game's lock already keeps any other writer out. The posts and pictures
a Duel's sets show are kept alive with the main set's. A published version is
immutable: the model refuses any change but its status. Versions are retired,
never deleted; a retired one can be restored. A set or flow that a version used
is only ever archived. `game_version_content_sets` records every set a version
froze and as what (`GameSetRole`: its main game, a rival's set with the rival's
place, a rematch set): the Content tab's Usage reads it, it keeps a set any
version froze from being deleted, and the changes banner on a set a version
plays only in its Duel compares that version's frozen copy of it
(`VersionChanges::duelSet()`).

`game_version_posts` lists the posts a version shows (no foreign key: a post's
own deletion rules apply). If one of them is hidden or deleted, the version
can't be played: a started attempt says so at its next round, assignment skips
the version and shares its traffic out among the playable ones, and Versions
and Traffic warn about it. An audience whose everyone's shares name no other
version is left with no game; when both are, the live game has stopped.
`GamesLosingPostsQuery` works out what a post takes with it, or took: the
versions, the pair or the Duel that shows it, and whom it stops the game for.
So nobody learns of it from the players:

- whoever hides a post is told first: in the confirmation of Posts and
  Reports, and on the site's own Hide control, which asks again when the game
  would stop for someone;
- Library marks the game with the pair to replace and a link to the content
  set it was published from, and a live game that stopped for everyone reads
  Stopped there and in its editor;
- `games:tell-of-stopped`, every ten minutes, mails the administrators once of
  a game that stopped for an audience or for everyone
  (`games.stopped_told_at`), whatever took the post away: a moderator, its
  author, or an account closed with its posts. Once the game plays again, the
  next stop is told anew.

Versions says when the chosen set or flow — or anything in them, a translation
included — changed after the newest version published from them.

## Goals

Every flow has a goal (`GameFlowGoal`): what a play of it is for — an account
confirmed (sign-up or log-in), only a new account, an email, a share, the post
it sends the visitor to opened, voted on or rated, three votes in the feed,
the next game started, a page followed, the feed followed, a replay, or the
game finished. `game_flows.goal` is null while the flow follows its steps:
`FlowGoalRules::defaultFor()` then picks what the steps are evidently there
for. The snapshot always carries the goal in force, and so does
`game_versions.goal`; changing it is an edit of the draft that counts from the
next version published.

`FlowGoalRules::stepFor()` names the step that reaches a goal. An account is
reached where the flow asks for one — first a Result Preview asking before the
result, then Registration, or sign-up on Full Result — or on the site after a
step that sends the visitor there, where voting or commenting asks for an
account. `GameFlowValidator` refuses a goal the flow
cannot reach (“The goal “…” needs …”), and the editor offers the step that
would.

The moments of a play the traffic tracker counts (`GameMilestone`) are
recorded by `GameMilestoneRecorder` inside the transaction of the action that
reached them: started, halfway (the round `ceil(N/2)`), completed, email,
shared, replayed (on the attempt the visitor came back from), next game
started (on the attempt whose Next Game step sent them, within 30 minutes),
page, feed and post opened, and the votes below. Each raises
`App\Events\Games\GameMilestoneReached` synchronously; when it is the goal,
`markGoal()` sets `game_attempts.goal_reached_at` with an `UPDATE … WHERE
goal_reached_at IS NULL` — at most once per attempt, the one place that does —
and records `goal_reached`.

A flow can have a goal of Analytics → Funnels instead (`FlowGoal` is either:
`GameFlowGoal`, or `ListedGoal` for one of the list), in
`game_flows.goal_id` beside `goal`, never both. The editor offers those marked
as goals and not archived, and the site's own but the ones the game counts
itself (`BuiltInGoal::ofFlow()`). Such a goal is asked from the start of this
game on, whatever it begins with elsewhere (`FunnelDefinition::fromGame()`);
one that can't be — its steps in any order, or the goal of a game itself among
them — says why, and nothing with it is published. `FlowGoalRules::missing()`
says what the flow lacks for what the goal asks of the play itself (an email, a
way on, a Duel with so many rivals, a step of the flow), and publishing refuses a
round past the last of the set; what it asks of the visitor on the site
afterwards no flow keeps them from. The version keeps the goal's name and what
it counted (`flow.listed_goal` in the snapshot, `game_versions.goal_id` for
SQL), so a goal changed, archived or deleted since changes no published
version; a rename alone is nothing to publish again.

No moment of the play reaches such a goal. `MarkFlowGoalsReachedAction` finds
who did in `analytics:refresh-visits`, right after the moments were written
(`docs/architecture/analytics.md`), and calls the same `markGoal()`: each time a
goal is reached counts for one play of the game, the last begun of those it can
have followed, whichever version that was. A time that shares anything it
counted with one that counts already — two of its three votes — is none, and
what counted for a play counts for no other, though two people turned out to be
one since. A play is known in the moments by its visit and the second it began,
so one begun on no recorded visit reaches nothing. `goal_reached_at` is when it
was found, a minute or two after: what counts attempts reads those changed since
it last did. `goal_done_at` is when it was reached, which the click, its
conversion and the postback's window go by. One found more than 7 days after it
was reached isn't marked. A version out of traffic is asked for 97 days more,
the longest a goal can take and a week.

A source can have a postback for the goal of whatever game its clicks played and
one for this very goal (`docs/architecture/traffic.md`, "Postbacks of a goal").
Each is a conversion of its own and is sent as it says, so a network with both
on is told twice of one click, as it is with a postback for the account beside
one for a goal that is the account.

## Ways on

Four exit steps send the visitor on: Next Game, Go to Feed (with a sort), Go to
Post and Go to Page; and Full Result can do it itself (`onward`: next step, a
post or the feed), when sign-up and sharing are not shown on it and the steps
after it never are. Go to Post opens a post the administrator linked, the post
of the option the visitor picked in the last round with one (else a fresh
one), or the newest published post outside the game that is not theirs and
they have not voted on (`GameOnwardQuery`). Go to Page opens a category or a
tag of the feed, a page of this site (the feed, a post, a profile, a game or a
static page, checked against the router), or another https site with
`{click_id}`, `{game}` and `{result}` filled in, optionally in a tab of its
own.

`PlayGame::leave('step')` hands the attempt to `LeaveGameAction`, which takes
the step from the attempt as stored — never from the page — under a lock,
decides the address, and the first time writes `onward_kind`, `onward_post_id`
and `onward_at`, `exit`, and the moment: `post_opened`, `page` or `feed`. A
post that is not published sends the visitor to the feed and counts nothing.
A post can open by itself after 3 seconds, once: coming back to the game never
sends the visitor away again. The preview only says where it would go.

The post page is the site's own: `vote=1` and `ask=k1,k2` only highlight the
vote and the rating groups. What the visitor does there is credited by
`CreditGameSiteActivityAction`, called by the voting components once a vote is
in, to the play that sent them within 30 minutes — theirs, or their browser's
before they signed in — read back from the votes themselves: `post_voted` (a
vote on that post), `post_rated` (an answer to a group the step asked for),
`feed_voted` (three votes after leaving for the feed), each once. A guest's
vote or answer waiting for an account credits nothing when cast; it is
credited when it counts — the account confirmed, or a confirmed member signing
in in that browser — by when it was cast (docs/architecture/guest-votes.md). A failure is reported and never spoils the
vote.

A sign-in or sign-up form shown — the site's dialog, or the sign-in and
sign-up pages — sends the traffic signal `signup_form` (`POST /visit/signal`,
`RecordVisitSignalAction`), which also calls
`CreditGameSiteActivityAction::signInFormShown()` with the browser's hash from
the games' own visitor cookie, so it works whether or not Record visits is on.
The dialog opened on a post's page names that post (`post`, read from the
page's `data-rg-post`); any other page names none. The form is credited as
`post_sign_in_form`, once, to the latest guest attempt of that browser whose
`onward_kind` is `post`, whose `onward_post_id` is the post named and whose
`onward_at` is within the last 30 minutes — so a form on the feed, on another
post or on the sign-in and sign-up pages is credited to none. It reaches no
milestone, and a failure is reported while the signal still answers 204.

## Traffic

Each audience — anonymous visitors and logged-in players — has its own shares
between active versions, whole percentages adding up to 100, or no traffic at
all. Applying shares starts a new period, unless the current one has assigned
nobody yet, in which case it is updated. A live game cannot be left without
playable traffic in both audiences. Apply carries the shares the page was
drawn with and, under the game's lock, refuses as stale when they have changed
since — after a publish that took a version's traffic over, say.

A visitor is assigned deterministically: `hash(game, period, identity) mod 100`
over the playable versions in number order. The assignment
(`game_assignments`, one open row per visitor through `active_key` and a unique
index, inserted in a savepoint) lasts as long as its version keeps a share in
any open period of the audience — the general split's or a split for a source —
and stays playable. A started attempt always finishes on its own version.

The page itself stores nothing: the first Livewire request (`wire:init`)
assigns and records the `view`, so a client that runs no script is neither
assigned nor counted.

### Splits for a source

A period has a scope (`TrafficScope`): everyone — the general split, with
`source_id` and `campaign_id` empty — or the paid clicks of one traffic source
(`source_id`), or of one of its campaigns (`campaign_id` too). A game has one
open period per audience and scope: `open_scope` holds `everyone`,
`source:{id}` or `campaign:{id}` while the period is open and is cleared when
it ends, under the unique index `game_traffic_periods_open_scope_unique`
(game, audience, open scope) — NULLs repeat, so ended periods do too, on every
engine. Sources and campaigns are never deleted, so both references restrict.

Splits are for anonymous visitors only. The arrival's scope is the paid click
that brought the visitor to this game: the click `CaptureTrafficArrival`
recorded before the page was drawn, named by the page's arrival token
(`PlayGame` reads it once, at mount, for both the drawn version and the
assignment `init` makes), or the visit `StartGameAttemptAction` starts the
attempt under — in either case only when the click's game is this game. A
signed-in player, an unpaid arrival and a visitor whose click went to another
game get the general split. While Record visits is off no click is recorded,
so splits give nobody anything.

`GameTrafficQuery::assignable()` picks the open period that covers the arrival
most closely and has a playable share — the campaign's split, then the
source's, then the general one — and the versions with a playable share in any
open period of the audience, which a visitor already given one keeps. So a
visitor who comes back from another source keeps their version; only the
visitors a split gave a version are in its period (`game_assignments.period_id`),
so comparisons never mix; and a version taken out of a split moves only the
visitors who have it nowhere else. A split none of whose versions can be played
sends its clicks on to the next split that covers them. Without splits this is
the general period alone, as before.

A split is applied like the general split (`ApplyGameTrafficAction` with a
scope: the same share rules and stale check, at least one share and one
playable version, anonymous visitors only), and ended by
`EndGameTrafficSplitAction`: the split's period ends and stays in the history,
even one nobody was sent through — never deleted, as a visitor being assigned
at that moment may already be writing into it. A version
published to take another's place takes its share in every split too. Each
split is its own comparison period: Growth → Experiments, Analytics →
Experiments, the game's Traffic history and its Analytics periods name it by
its source and campaign (`TrafficPeriodScopesQuery`), and a general period
that ran beside a split reads as “Everyone else”. Value, postbacks and Traffic
sources stay per game.

### Test links

A game's Preview offers, for a published version still active, a test link
(`VersionTestLink`): the game's public page with `v`, signed
(`URL::temporarySignedRoute`) for seven days. Only `v` and `expires` are
checked against the signature, so a parameter a channel adds on the way —
`fbclid`, `utm_*` — leaves the link working; another spelling PHP reads as
one of them (`%76`, ` v`, `v[]`) would replace its value, so it is checked
too and breaks the link. `PlayGamePageController`, the
action of `games.play`, draws the version through the admin preview's
component (`PreviewGame`) for a valid link to an active version of that game
while the game is live or paused — never a draft, which nobody plays yet —
as whoever holds it, a signed-in player or an
anonymous visitor, in the site's language, under the preview's banner.
Nothing is recorded: `CaptureTrafficArrival` leaves the request alone (no
click, arrival token or cookie), and the preview assigns nobody and keeps its
picks in its own locked state — no attempt, answer, email, event, milestone or
conversion; its result's share links go straight to each provider, never
through the share counter. A link unsigned, tampered with or expired, or to a version archived
or of another game, is the game's ordinary page.

## Visitors and attempts

A signed-in visitor is known by their account. A guest is known by a random
token in the encrypted, HttpOnly, first-party cookie `rg_game_visitor`
(SameSite=Lax, one year); only the token's SHA-256 is stored. The privacy page
is the project's own content, so the operator guide (`docs/admin/games.md`)
reminds the administrator to mention it.

An attempt is created on Start. The session keeps the ids of its latest
attempts (`games.attempts`, up to 20) and every Livewire call checks that the
attempt it acts on is one of them or the signed-in player's — a locked property
alone proves nothing. A refresh resumes at the next round or the step it stood
on; a stale tab cannot move an attempt backwards.

An attempt is `started` or `completed`; one started more than a day ago with no
activity since is "abandoned", a derived state. It is not resumed then — except
the one a rematch push's signed link let back in, for an hour, after proving
the attempt is this browser's (`GameSessionAttempts::grantResume`,
docs/architecture/push.md, "Duel pushes"). A paused game lets started
attempts finish but starts none; an archived game is over, and its result
pages say so.

Full Result can carry the sign-up itself for an anonymous visitor: the email
first, or a provider, or logging in instead; then a name and one password,
shown on request and sent as its own confirmation. The email is asked about
first, as on the site's sign-in screen (`POST /sign-in/email`): an address
with an account and a password goes on to that password instead, posted to
`POST /login` with the same `embedded` surface and back to the game, and an
account made through Google or Facebook to that provider, or the way to set
a password. It is the site's own
registration — `POST /register` with the `embedded` surface of
`AuthSurfaceContext`, which comes back to the game like the modal does but
with the modal shut and a failure's errors in the form on the page.

Result Preview can carry the same sign-up before the result (`ask_signup`),
drawn short — Google, Facebook, then Continue with email opening the form in
place — under a prompt, with Not now to the result while the step offers it
(`not_now`). `GameFlowRunner` skips such a preview for a signed-in visitor, so a
guest who signs up or in on it comes back to the page past it, on the result;
`MoveGameAttemptAction` lets no anonymous visitor past one without it
(`account_needed`). It holds the flow, not the result: the result's own page
(`/games/{slug}/r/{attempt}`) is as it always was.

Full Result can keep the result from a guest itself (`guest_result` hidden).
`GamePlayView` then draws no result for them (`locked`): the step's
`locked_title` with the score under it while `lock_shows_score` is on —
without one, the score, or the site's "Your result is ready" — a lock, naming
the profile while `lock_shows_profile` is on, the `locked_prompt` over the sign-up drawn
short, and under `locked_more` what the step offers (`GameResultOffer`:
`offer_duel`, `offer_post`, `offer_feed`, `offer_replay`, in `offer_order`) —
only what can be offered there: the Duel's challenge while a Duel follows,
a post while there is one, a replay while the game is live. The post and the
feed are the way on's own blocks, taken through `LeaveGameAction` with that
offer (`takeOffer`), so a vote there counts for the attempt as a way on does;
the challenge is accepted as on the result. `offer_result` adds Not now:
`RevealGameResultAction` sets `game_attempts.result_revealed_at` and records
`result_revealed`, and the attempt's result is the guest's from then on.
`MoveGameAttemptAction` lets no guest past the lock otherwise. A signed-in
visitor, the guest who signs up on it included, sees the result as always:
the card shows the score and the profile whenever it is drawn. A step saved
before the lock had its own switches reads `lock_shows_score` from its
`show_score` (`FlowStepDraft::lockShowsScore()`, `GameFlowStepSettings`), so
its lock stays as it was; `show_score` and `show_profile` are read nowhere
else any more.
`google_card` marks the lock for Google's sign-in card (`locked.googleCard`,
only for a guest and while `GoogleSignInButton` is on): google-sign-in.js asks
Google to offer it, and a sign-in through it comes back to the game page as
any sign-up on the lock does.

Signing up or signing in claims the guest's attempts of the last day
(`Registered` and `Login` listeners, `ClaimGuestGameAttemptsAction`): under a
lock on the user row, with `canSignIn()` checked again, only attempts of this
session with no user yet. `Registered` records `registered`, `Login`
`signed_in`. A failure is reported, never thrown at the visitor.

Email capture stores the address and a separate marketing consent, unticked by
default, with the consent wording the guest saw. Nothing is ever sent. Only a
guest's attempt takes an email — one an account has claimed refuses it — and a
required email step holds only the visitors who still see it: a guest who
signs in on it goes on. Deleting an account deletes the emails its attempts
left.

## Events and metrics

`game_events` is append-only, written by `GameEventRecorder` in the same
transaction as the change it records: `view`, `assigned`, `step_viewed`,
`started`, `round_answered`, `halfway`, `completed`, `result_viewed`,
`email_captured`, `registration_cta_clicked`, `account_attributed`,
`share_clicked`, `replay`, `exit`, `post_opened`, `post_voted`, `post_rated`,
`feed_voted`, `goal_reached`, `account_confirmed`, `post_sign_in_form`, and a
Duel's `duel_started` and `duel_finished` (the rival's place in `round_index`;
`rival` or `rematch`, `won` or `lost` in `provider` — every reader of those
columns filters by type), `ladder_completed`, `gate_viewed`, `gate_dismissed` and
`save_prompt_clicked` (the screen of the save block clicked in `provider`),
and `title_shared` — a title a Duel's fight won, shared, by where to, never
counted as the result's `share_clicked`. Each row carries the game, version, attempt, assignment, audience
and the user or the visitor's hash — ids and codes, never anything typed.
An attempt's event carries the attempt's own game and the moment it was
recorded, never earlier than the attempt's start: `GameMetricsQuery` reads an
attempt's events by that game and from the window's start, so whatever writes
events — an import or a backfill too — keeps to both. Whatever changes what a
period's funnel counts of an assignment — a play started from it, completed,
a result seen (`GameEventRecorder` tells of `result_viewed` itself), an email
left, the goal reached, an account credited to one of its plays confirmed or
activated, or a row of any of them deleted — tells the funnel in the same
transaction (`MarkAnalyticsPeriodHourAction`; docs/architecture/analytics.md,
"The hours of a period's assignments"), an import or a backfill too. Every
change to an attempt after it began that a game's people count — completed,
its goal reached, taken by an account, an account credited to it confirmed,
shared, sent on, a sign-up begun — comes with its event, recorded now
(`completed`, `goal_reached`, `account_attributed`, `account_confirmed` and the
events the funnel counts people by): `GameEventRecorder` tells the people of
the attempt's day of it once the day has closed (`MarkAnalyticsGameCellsAction`;
docs/architecture/analytics.md, "The people of a game's days"), and a game's
figures find an open day's attempts changed since it was counted by those
events, and by the moments the attempt keeps of them (`completed_at`,
`goal_reached_at`, `account_outcome_at`), which stay when an event goes. So
whatever changes those columns of an attempt records the event
with the change, at the same moment or after it — an import or a backfill too
— and whatever deletes views, attempts or their events tells the people of
their days first.
`step_viewed` (`result_viewed` for Full Result) names each step after the game
an attempt enters, the one its last pick moves it on to included: its type,
and its key in the version's flow (`step_key`, none in events recorded before
it was kept).
`share_clicked` names where the result went, and is recorded on the attempt
whose result it is — for a provider only once the provider's address has been
built, for a copied link only once the clipboard took it (where it refuses,
the page shows the link to copy by hand); `registration_cta_clicked` names
how signing up began: `email` or a provider on the sign-up set into Full
Result or Result Preview, or `register` / `login` for the site's dialog; `exit` names where the
visitor was actually sent.

A version with a Duel asks a guest for an account on its result as it will
on the Duel's screens: with the save block, the sign-up set into the page
drawn shorter (`DuelSaveBlock` names its screen). Google and Facebook go
straight to the provider; Email opens the email-first form in place. The
result shows it only while the Duel's save reminder includes the result, and
the funnel's "sign-up form shown" follows the same rule. A Registration step
keeps its own form. A provider chosen or an email sent counts
`registration_cta_clicked` with the way and `save_prompt_clicked` with the
screen, only the screen the page drew the block on.

`GameMetricsQuery` reads the figures back (a registered raw-SQL boundary) —
the visitors, the people behind the attempts, the accounts they signed in and
what their events tell, from the people of the game's days where those are
kept and read (PostgreSQL with the roaringbitmap extension;
docs/architecture/analytics.md, "The people of a game's days"), the same
figures:

| Figure | Definition |
| --- | --- |
| Visitors / players | distinct people with a `view` in the window — guests by hash, players by account |
| Started | people who started an attempt in the window, each once however often they played |
| Completed | people who finished one of those attempts, however late |
| Completion | completed attempts over started ones — plays, a replay one more |
| Email capture | people who left an email on one of those attempts, over the people who finished a version whose flow asks for one |
| Sign-up begun | people with a `registration_cta_clicked` on one of those attempts, and how many began each way |
| New accounts | confirmed accounts credited to an attempt in the window (`account_attributions`): signed up within 7 days of finishing it, on any page of the site, then confirmed — an email or Google or Facebook. An account never confirmed never counts |
| Shared | attempts in the window whose result was shared; in the funnel, the people who shared |
| Played again | people with more than one attempt in the window |
| Ways on | people one of those attempts sent on to a post (`post_opened`), the feed, a page or the next game (an `exit` whose `step_type` is the attempt's own `onward_kind`, so the link to the feed every screen has counts for nothing), and the people credited with `post_voted`, `post_rated` or `feed_voted` |
| From the post to an account | of the attempts sent to a post: people who saw the sign-in form within 30 minutes of `onward_at` — a `post_sign_in_form`, or `signup_form_at` on the attempt's own recorded visit (`traffic_visit_id`) between `onward_at` and 30 minutes on, which paid visits had before the event existed — only on attempts whose `onward_at` is before the game's first `post_sign_in_form` (one bound `MIN` read per game; on every attempt while it has none), since any sign-up dialog sets that mark, the feed's too — or a sign-up there, which takes the form; people with an account credited to the attempt (`account_attributions.credited_attempt_id`) whose `signup_place` is `post` and `signed_up_at` within those 30 minutes; and of those, the people whose account is confirmed |

Narrowed to a device or country (a `VisitFilter` in the scope), or split by
them, the figures read the recorded visits, since the game's tables keep no
device or country: an attempt counts when the visit it started on
(`game_attempts.traffic_visit_id`) is one the filter admits, and a visitor
when they have such a visit of the game — a guest by the browser's hash, a
player by an account the browser signed up or in on (`account_browsers`) or
by the visit a play of theirs came on. A play with no recorded visit is left
out, and a visitor who came from two places counts in each. A country group
is the current price set's: the countries it names, or for the last group
every country the others don't name and an unknown one. A visit counts in a
window while it arrived before the window ends and was last seen after it
begins; no visit is seen on past the longest attribution window a source can
have (30 days), so only arrivals from a day more than that before the window
are read — a click id that came back later counts in the window it began in.
The visits are Analytics' own rows of them (`analytics_visits`, which keep a
tracked visit's browser hash and when it was last seen) once those are filled
and up to date (docs/architecture/analytics.md, "What a tab reads").

The funnel counts people at every step, and each step's rate names the step it
is a share of — not always the one above it: Sign-up begun and New accounts
are shares of the people who completed, Email captured of those who finished a
version that asks for an email (each person once, however many such versions
they finished), and Played again of the players who started. The Completed
figure counts people as well; for logged-in players its note counts the plays
behind it, and how many of them were completed. The ways on come before
Sign-up begun (after Shared result for logged-in players), a row only for those
the versions in view offer the audience (`GameVersion::waysOn()`). A guest who
signs in on the way is led on as a player while their attempt stays a guest's,
so a way on offered only to logged-in players gets a row for anonymous
visitors too, and a rating such a step asks for counts with them. Went on to
the post, to the feed, to a page and to the next game are shares of the people
who completed; Voted on the post and Rated the post — only where a step sending
to a post asks for ratings (`GameVersion::asksForPostRatings()`) — of the
people sent to the post, and Voted in the feed of those sent to the feed. While
another version in view sends to a post without asking, Rated the post is of
the people asked to rate instead: those the versions that ask sent to a post,
each person once however many of them sent them (`GameMetricsQuery::sentToPost()`).
For anonymous visitors only, Saw the sign-in form there, Signed up there and
Confirmed that account come between Went on to the post and Voted on the post,
each a share of the row above it. Adding 30 minutes to `onward_at` is the one
expression each engine writes its own way (`GameMetricsQuery::minutesAfter()`);
the rest of the query is the same on all three.

Goal reached counts the attempts of the window that reached their flow's goal,
however late — an account confirmed within 7 days on any page of the site
included. The Value tab shows what each step of a play is worth to the paid
traffic tracker (docs/architecture/traffic.md, "Worth") — to look at: a step is
set by hand on Traffic sources → Value, where its pencil leads — and Analytics
compares the two best versions on paid traffic by accounts per new visitor
(TwoProportionTest): too early with fewer than 10 accounts on either, a leader
from 95 % confidence. Outside paid traffic, versions are compared only inside
one traffic period: Growth → Experiments reads each period's visitors by the
version they were assigned (`GameMetricsQuery::periodFunnel()`,
`PeriodComparison`), and the badge on a period here follows the same rule
(docs/architecture/analytics.md, "Experiments"). A period hidden from
Experiments (`hidden_at`) is still listed here.

## Retention

`games:purge-expired`, daily: game events after `games.retention_days.events`
(400) and emails after `games.retention_days.email_captures` (365), in small
batches, each telling a period's funnel the hours of the assignments whose
results seen and emails it deletes, and the people of the games' days the
days of the views it deletes and of the attempts whose shares, sign-ups begun
and ways on go; then the numbers of the guests' browsers no cell of those
people holds any more are let go, never the highest. Attempts, answers and
results stay. The retention lives in `config/games.php` without environment
variables.

## Switches and access

Public routes sit inside the guest-viewing check and behind
`EnsureGamesAreEnabled` — the `allow_games` flag in Project settings, off by
default — which guards every Livewire request of the player as well. The admin
pages and the preview (`/games/{game}/preview`) need `manage-games`
(administrators with the privileged panel). The preview plays a draft or a
version as any kind of visitor in any language and records nothing — on the
game's public page too, for a valid test link (“Test links”); `start`
takes the landing, a round, a result for a number of matches or any step of
the flow, `framed` leaves out its banner inside an editor's device frame, and
`shape` frames every pair landscape, square or portrait.

The game page is `layouts.app` in its focused mode: no header, navigation,
search or post panel — the game draws its own bar, the site's name and Skip to
the feed — while the sign-in dialog and the toasts stay. A pair's frames follow
its pictures: 4:3 when both are wide, 3:4 when both are upright, square for a
mixed pair; a wide pair stacks on a phone. The round fills the screen and
never scrolls: the space for the verdict and Next pair is kept from the start,
and the pictures shrink, keeping their shape, into what the question leaves.
Every other step is one column, up to 480 wide, the result a share card beside
what to do with it.

The result card says "Better than N% of players" where it is worth saying
(`GameResultPercentileQuery`): against the version's Personas on its main
set, as frozen with it, and every player who completed the game on that same
main set in any version with the same number of scoring rounds — an account with the
player role, or a guest's browser no account has signed in on — each once at
their best, the player among them; with ten results or more, and the player
ahead of more than half, never all. It is counted without reading each
person's attempts — the beaten are everyone less those who reached the
result — read only where it is said, kept for ten minutes per version and
result, and hidden where the result hides its score. A Duel's texts can say
it as `{percent}`; without a share to say, they show the site's own words.

The share card names the player by their @username while their account is in
good standing (`PlayerHandle`), and the site by its domain otherwise. A
player's result is shared as their own page, `/games/{slug}/r/{attempt}` —
the attempt's public id, so nobody can put a name on a result they did not
earn — and a guest's as the profile's page, `/games/{slug}/v{n}/{profile}`.
Once the account is banned, limited or deleted, the player's page opens the
profile's instead. Every played result's provider links go through its
attempt's address, `/games/{slug}/r/{attempt}/share/{provider}`, so the share
is counted on the attempt; a guest's still shares the profile's page.

A fight of a Duel won or lost wins the player a title: the profile of the
fight's set for their matches, shown with the buttons the Duel step chose and
shared as the title's own page, `/games/{slug}/v{n}/d/{set}/{profile}` — one
of the version's frozen Duel sets, by its id — its providers through
`/games/{slug}/v{n}/d/{set}/{profile}/share/{provider}`, counted on the way
(`GameResultQuery::findDuel()`) as `title_shared`. A preview, or a draft,
shares straight to the provider. The result and a title say and link their
shares the same way (`GameShare`).

Content's live preview plays the round on screen before it is saved. Each
draw of the tab hands the draft to `GamePreviewDrafts`, in the cache for 30
minutes under a stamp made from the draft itself and the administrator's id;
the preview frame's address carries the stamp, and the preview builds the set
in memory from that draft (`DraftContentSet`) instead of reading the saved
one. Pictures chosen for options but stored only on Save go with the draft as
their temporary preview addresses and show in their places. The Flow tab's step
preview hands its unsaved steps over the same way (`flow_draft`, `DraftFlow`);
a step the chosen visitor never sees gives way to the next one they do. A stamp from someone else, or one that has expired, plays the set as
saved. Nothing of the draft is written to the database.

## Translations

The player's interface is `lang/*/games.php`. A game's content is the project's
own: title and description, rounds, options, results and flow step texts are
`{field}` plus `{field}_translations` columns, and Translation Center lists
them for games that are not archived (`docs/i18n/project-translation-lifecycle.md`).
Players read the translations frozen into their version.

The editors write English only and keep each row's id, so a translation stays
on its text, and one made from English since changed reads as outdated in
Translation Center (`docs/architecture/translation-engine.md`). Publishing
freezes translations as they are stored, outdated ones included, so Versions
warns first: `VersionTranslationCoverageQuery` counts, per language the project
offers besides English, the texts the version would freeze
(`ProjectTranslationCatalog::unitsOfVersion()`, the same list
`VersionSnapshotBuilder` freezes) that are missing or outdated, and the notice
links to Translation Center narrowed to the game (`?game=`). It is never a
readiness line: a missing translation falls back to English, and a version that
must replace an unplayable one can't wait for translations.
