# Growth → Games — operator guide

Games are short interactive pieces visitors play at `/games/{slug}`: a few
rounds of choices, then a result they can share. The first mechanic is Versus —
two pictures per round, and the player picks one.

## Before anything is public

Games stay invisible until **Project settings → Feature flags → Allow games** is on.
Prepare and preview a game first; switch games on when it is live.

## Setting up a game

1. **Growth → Games**, then open the game. The admin panel does not make new
   games: the library lists the ones there are. A game starts as a Draft with
   one content set, "Standard", and one flow, "Result First".
2. **General.** Public title, internal name, address (slug), description (up
   to 240 characters) and a cover picture; beside them an example round shows
   what the mechanic asks of a player. The address is locked once the game is
   first published.
3. **Content → Rounds.** The game's content sets run down the left, with a
   search over their names; click one to open it. Under the list are the
   open set's name, Copy set, New set, and Delete or Archive. A bar across the
   top switches between the set's four parts: Rounds, Results, Personas and
   Usage. On Rounds, the set's rounds stand in a column beside the sets. Each
   round is a question with two options:
   - from a **post** — the round's point goes to the post the site's voters
     liked more. Both posts need at least 10 votes, and their upvote shares
     must differ — by any amount, or by at least the gap you set for the
     content set in Results (both settable per content set). Persona votes
     count like everyone's. The editor says when a pair is too close or has
     too few votes, and offers to pick another post or to mark a correct
     answer instead;
   - from an **upload** — then you mark which option is correct.
   A round can be **unscored**: it is played but counts for nothing. Drag a
   round in the list to change its place, or use Move up and Move down in its
   menu.
   Beside the round, **Live preview** plays it on the screen players see on a
   phone, with your changes before you save them. On a narrower screen it
   opens from **Preview round**.
4. **Content → Results.** Points per round and the result profiles. Every
   number of matches, from none to all scored rounds, must belong to exactly
   one profile; "Fit ranges" spreads them again after rounds change.
5. **Content → Personas.** Content Studio Personas who answer the set: each
   picks A or B in every round. They are the rivals of a duel, and the results
   players are compared with. **Add Personas** adds the ones you tick, or a
   number of active ones at random; Personas added together get strengths
   spread from none right to all right, so the set holds strong and weak
   ones. A Persona's strength is how many scored rounds it matches: the
   correct option, or the crowd's pick as the votes stand now. Click a choice
   to switch it; choose a strength in a Persona's row to make its choices
   again to match that many rounds. A round added later gets a choice for
   every Persona at random, a copied round the choices of the round it copies.
   Up to 60 Personas per set; they are saved with the set and copied with it.
   Players meet them as rivals once a version with a Duel is published, and
   the main set's Personas count among the players a result is compared
   with: the result card says "Better than N% of players" once a version has
   ten results to compare with — its Personas and everyone who played the
   game on the same main set — and the player is ahead of more than half.
   **Content → Usage** says, read only, where the set plays — each version
   that froze it and as what: the main game, a rival on its Duel's ladder, or
   a rematch — and whether that version takes traffic, then where it could
   play as it stands and what it lacks. A set any version froze, as anything,
   can only be archived.
6. **Flow.** The screens around the game, in order: landing, intro,
   instructions, the game, result preview, email capture, full result,
   registration, share, and the next game or the feed. Each step can be shown
   to everyone, only to anonymous visitors or only to logged-in players. Full
   Result can ask anonymous visitors to sign up right there — the email, then
   a name and a password, or Google or Facebook where they are switched on —
   or leave sign-up to a Registration step after it. Result Preview can ask
   before the result instead: with **Sign-up before the result** on, Google,
   Facebook and Continue with email stand under the lock, and the **Not now
   link** — “Not now — show my result” — opens the result without an
   account; switched off, there is no such link and the result waits for an
   account. Logged-in players skip that step
   and see their result at once. Two versions, one with the result waiting
   and one without, can share the traffic to see which brings more accounts.
   The wait is a step of the flow, not a lock on the result: a player who
   looks for their result's own page still finds the profile there.

   Full Result itself can keep the result from anonymous visitors: **Result
   for anonymous visitors → Hidden until they sign up**. What they see
   before signing up is yours to choose: **Score before sign-up** shows their
   numbers, **Title before sign-up** names the profile they earned in the
   locked card — its picture and description wait for the account — and your
   **Headline** ("Your result is ready", say) leads, the numbers under it;
   left empty, the numbers are the headline, or "Your result is ready" with no
   score before sign-up. Once the result is theirs — signed up, logged in or
   Not now chosen — the card shows it all. Then a lock where the card would be, the sign-up drawn short, and under **Not now?** what you offer
   meanwhile — the Duel's challenge (only while a Duel follows the step), a
   post to rate, the feed, Play again — each switched on or off, moved up or
   down, with its own settings under it (which post and what is asked there
   under the post, which feed under the feed; a Way on to a post or the feed
   uses the same and points there), and last **Not now — show my
   result**, which shows them the result and keeps it theirs on that play.
   Without it, and with nothing offered, the result waits for an account.
   **Google's sign-in card** lets Google offer its card by itself as the
   lock shows, at the foot of a phone's screen or the top right of a
   computer's, to a visitor signed in to Google: one tap makes the account and
   opens the result. A visitor who closes it is not offered it again for a
   while, and longer each time. It works only while Project settings → Sign
   in with Google without leaving the page is on, which also puts Google's
   own button in the sign-up.
   Signing up or logging in opens the card in place, their name on it;
   logged-in players always see their result. The result card shows the
   score and the profile whenever it is drawn — to everyone where the result
   is shown to all — its headline and texts yours to word. Next Game
   is skipped for visitors the chosen game gives no version to. A flow may end
   on Share, which then offers the way to the feed.

   **Goal of this flow**, over the steps, is the one thing a play counts as
   having achieved: the game's analytics, the comparison of versions and a
   Flow goal reached postback all count it. Left on **Follow the steps** it is
   what the steps lead to. **Change** lists the goals in groups: **In the
   game** are those the game counts itself, at the moment they are reached;
   **Your goals** and **On the whole site** are the goals of Growth →
   Analytics → Funnels, asked from the start of this game on. The card then
   shows the steps it asks for. Each goal says whether this flow reaches it
   and, if not, which step to add. A goal from Funnels is found in the
   recorded visits a minute or two later and counts for the last play begun
   before it was reached, on the site as in the game: so a game can be judged
   by votes, comments, a medal or a return a week later. Its price and its own
   postbacks stay in Traffic sources and work without any game. A published
   version keeps its goal as it was: change the goal, in the flow or in
   Funnels, and it counts from the next version you publish.

   **Duel** comes right after Full Result: a ladder of rivals, each a Persona
   on a content set of its own, the last one the boss. **Add rival** takes the
   next free set with Personas who answered it (Content → Personas) and its
   weakest Persona; change a rival's set or Persona in its row, move it up or
   down, or remove it. Each row shows the rival's target: how many of the
   set's rounds it matches, which a player needs to equal or beat. Then the
   rematches after a loss (0 to 2) and the sets they are played on, where a
   guest is asked for an account (before the boss, before the second rival,
   or never) and what Not now does (fight on without saving, or go on only
   with an account), the screens a guest is reminded to save on, the share
   buttons a fight's title is shared with — after each fight the player sees
   the title they won on its set, from that set's result profiles — and the
   texts. A new Duel step starts with the site's own words in English, and in
   every other language in Translation Center, where any of them can be fixed.
   While a text is still in those words, players read the site's line, its
   number in the right plural form ("1 rival", "3 rivals"). A text you change
   is shown as you wrote it. Its translations then show as outdated in
   Translation Center, ready for Translation AI. A text left empty also shows
   the site's own words. A text may say {percent}, the share of players the
   game's result beats; where that can't be said yet, players read the site's
   own words instead. In a version with a Duel, the result's sign-up becomes the same save
   block the Duel shows — Google, Facebook, and Email, which opens the email
   form — and the result shows it only while Result is among the screens a
   guest is reminded to save on. Players take the Duel up from the result's
   challenge card — the first rival, its target and **Accept the
   challenge** — and climb the ladder fight by fight: each fight is a round
   of pairs like the game's, the rival's pick shown with each reveal; a win
   leads on to the next rival, a loss shows each pair as both played it and
   offers a rematch while one is left, and beating the boss ends the
   ladder. **Continue** on any of these screens goes on to the flow's next
   step.
7. **Preview.** Play the draft or any version as an anonymous visitor or a
   logged-in player, in any language, from the landing, from a given round,
   or straight to a result — and on through a Duel: its challenge, each
   fight, the gate and the boss, the Duel's sets as saved. Nothing is
   recorded. With a published version
   still active chosen, **Copy test link** copies a link to the game's page
   that plays that version for whoever opens it, signed in or not, for seven
   days while the game is live or paused — never while it is a draft — and
   records nothing; once it expires, or the version is archived, it opens the
   ordinary game page.

Games are not created in the admin: each arrives with the release that adds
it, as a draft in Growth → Games — the first is **Trust Your Taste** (Versus),
with an empty Standard content set and a Result First flow. Fill it, publish a
version, give it traffic and set it live.

## Publishing and traffic

- **Saving and publishing.** Saving changes the draft only; players keep
  playing the published version. While a tab holds saved changes they don't
  see, a notice under the tabs names them — "2 changes since V2: Full Result ·
  Way-on title, Round 2 · Question"; past three, the first three and how many
  more, with every change listed behind "All n changes" — and opens Versions
  ready to publish them. It compares what a new version would freeze with the
  version players play, so a save that changed nothing they meet — a setting
  the step's other choices hide, a text saved again as it was — shows no
  notice. A flow saves from the top bar or from Save flow at the foot of the
  selected step's settings. If another administrator saved in between,
  renaming or restoring a set or flow asks you to reload, like Save does.
- **Versions.** Pick a content set and a flow, read the checks, and publish.
  A version is frozen: today's votes, texts, results and translations stay as
  they were, whatever changes in the draft afterwards. Publishing gives the
  new version no traffic unless you ask it to take over another version's
  share.
- **Traffic.** Share each audience — anonymous visitors and logged-in
  players — between versions in whole percentages adding up to 100, and apply.
  Every change starts a new period; compare versions only inside one period —
  Growth → Experiments does, and each period's **Results** opens it there.
  Visitors keep their version while it keeps a share; a started game always
  finishes on the version it started on. If the shares changed after you
  opened Traffic — someone published and took a version's traffic over —
  Apply changes nothing and shows the shares in effect now.
- **Splits for a source.** Under the general split, **Split for a source**
  gives anonymous visitors from one paid source — an ad network or a banner of
  Traffic sources — or from one of its campaigns shares of their own: choose
  the source, a campaign or every campaign, share the versions as above and
  save. The closest split wins: the campaign's, then the source's, then the
  general one, which then reads as "Everyone else". Logged-in players and
  unpaid visitors always get the general split, and the ad link stays one per
  game. A visitor keeps their version when they come back from another source.
  Each split is its own period in Experiments and Analytics, named by its
  source and campaign; **Edit** changes it, **End** sends its clicks back to
  the general split and keeps the split in the history as an ended period.
  Splits need Traffic sources → **Record visits** on: only a recorded click
  knows its source.
- **Status.** Go live once a version has traffic. Pause stops new games but
  lets started ones finish. Archive ends the game; its shared result pages say
  it has ended.

If a post a version shows is hidden or deleted, that version can no longer be
played: its share goes to the others and Library, Versions and Traffic warn
about it. Publish a new version without the post.

## Translating

The player's buttons and messages are translated with each release. A game's
own texts — title, description, questions, captions, results and flow screens —
are translated in **Translation Center**, like the rest of the project's
content. Players see a translation once a version is published after it.

- **Translate before you publish.** A version keeps the translations it was
  published with: one made afterwards, or a fix to one, reaches players only
  with the next version. Where a translation is missing, players read English.
- **When you change an English text,** its translations stay as they were and
  Translation Center marks them **Needs update** (English changed). Players of
  that language read the old wording until the translation is updated and a
  new version published.
- **Versions warns before publishing** when a text of the version isn't
  translated, or needs an update, in a language the site offers: a line per
  language, such as "Russian: 3 missing · 1 needs an update". Each figure opens
  Translation Center on just this game's texts. It is a warning only: you can
  still publish, for example to replace a version that stopped working.

## Analytics

The Analytics tab shows, per audience and over today, yesterday, the last 7,
30 or 90 days, this month, last month, all time or a range of days picked on
the period picker's calendar (click the first day, then the last) — the same
presets as Traffic sources and Growth → Analytics: visitors, starts,
completion, emails, new accounts and sign-ins (or, for logged-in players,
shares and repeat players), the funnel, how many attempts reached each round,
which results players got, how versions compare step by step, what players did
after the result — and, for a version with a Duel, its ladder step by
step: of the people shown the result, how many took the challenge, fought
each rival, met the gate and went on without saving (where the gate allows it), confirmed an account
from the Duel and beat the boss, with the rematches after losses and the save
block's clicks by screen — the figures broken down by version, flow, content
set, device, country or country group, and the traffic periods. Each figure is
compared with as many days right before the period — yesterday with the day
before, this month with last month as far into it as this month has gone,
last month with the whole month before, and today with the day before up to
the same time, since the rest of today hasn't come yet; all time has nothing
to compare with. Cut short at the same time — today's day before, or as far
into last month as this month has gone — the earlier days count the visitors
who opened the game and the plays begun by then ("compared with 17 Nov 2026,
visits and plays begun by the same time"), with whatever came of those plays
later: a play begun at 9:00 and finished at 15:00 counts as completed against
today at noon. The period, the version, the audience, the device and the
country are kept in the page's address, so a link opens the same view; a range
that ends after today, runs backwards or reaches further back than the 400
days visits are kept opens the last 30 days instead. An address that names no
period opens the period you last chose on any game's Analytics. Library shows
each game's plays, completion and sign-ups of the last 30 days.

The game's own records know no device or country: those come from the visits
Traffic sources recorded. With a **Device** or **Country** chosen — a country,
or a country group of Value → Country groups, the last group holding every
other country and the visits whose country isn't known — every card but
Traffic periods counts only what came on such a visit: a play by the visit it
started on, a visitor by their visits of the game (a logged-in player by a
browser they signed up or in on, or by the visit a play of theirs came on).
Plays with no recorded visit — before Record visits was switched on, say —
drop out, and the page says so.
The Traffic sources card's own device switch is there only while the page is
of every device.

Each traffic period shows how many visitors it sent to a version and whether
its versions can be compared yet: **One version** when only one had a share,
**No visitors yet** while nobody has been sent to a version, **Too early**
until every version has 10 confirmed accounts (logged-in players
make none, so their goals reached count instead) — the bar the comparison of
versions on paid traffic uses — and **Enough data** after. Each period is read
whole, as Growth → Experiments reads it: all of its visitors, whatever the
days, device and country chosen for the rest of the page, and the card says
so. A split for a source is listed by its source and campaign, and the general
split beside one as "Everyone else". **Results** opens the period in Growth →
Experiments, where its versions are compared metric by metric
(docs/admin/experiments.md); the same link is on each period of the Traffic
tab. A period deleted there stays listed here.

With two versions or more played in the period, **The game, step by step** sets
up to three of them — those with the most plays — beside each other: of the
plays each began, how many got halfway, to the last round and to the result —
also where a guest is asked for an account before it opens.
**Share of the way** compares versions of different lengths fairly: halfway is
round 3 of 5 in one and round 4 of 7 in another, and the row names them.
**Every round** goes round by round instead, and says **No such step** where a
version has no such round. Under each share is how many plays that is and how
far it is from the first version's, in percentage points; it is coloured only
once it is unlikely to be chance. As everywhere here, versions are a fair
comparison only inside one traffic period: choose its days.

**After the result** tells the first thing each play did once it got to its
result: went to a post, to the feed, to a page or to the next game, played
again, shared, took the Duel, began to sign up, left an email — or **Left**,
having done none of these for half an hour. Every play counts once, so the
rows add up to 100 %; results of the last half hour aren't counted yet. Where
a version opens the post by itself, the row says so: nobody has to press
anything there. It is of the version chosen above, or of the same versions as
the card before it. **Rounds reached** of one version ends with those who got
to the result. Results are kept for 400 days: of plays longer ago only the
rounds are known, and the cards say so.

**Funnels and goals with this game** lists the funnels built on Growth →
Analytics → Funnels that have a step of this game, or of any game: how many
entered in the days chosen above and how many got to the end — of the latest 93
of them where more are chosen, which the note under the list says. They belong
there, not to the game, and the figures above need none; the version, group,
device and country chosen above don't apply to them. Click a name to open the
funnel, or **New funnel with this game** to follow people beyond the game: to a
sign-up, a post or a return.

The same analytics, with a chooser of the games not archived, is Growth →
Analytics → **Games** (docs/admin/analytics.md), read for the period and device
chosen there. Growth → Analytics also follows a game's visitors from the page
their session began on (Landings), the campaign that brought them (Campaigns)
and whether their accounts come back (Retention).

The funnel counts people: someone who played three times started once. Each
step's rate says what it is a share of — Played again, for instance, is of the
players who started, not of those who shared. **Completed** above it counts
people too; for logged-in players its note also says how many plays were
finished, replays included. Email captured is of the people who finished a
version that asks for an email, each once however many such versions they
finished. Between the finished players and the new accounts,
**Sign-up begun** shows who started signing up from the game and how — email,
Google, Facebook, the site's sign-up dialog or Log in.

Where a flow sends players on from the game, the funnel follows them, just
before **Sign-up begun** (for logged-in players, after **Shared result**), with
a row only for the ways on the versions shown offer: **Went on to the post**,
then **Voted on the post** and — where the step asks for ratings — **Rated the
post**, both of the people sent to the post (a rating, while another version
shown sends to a post without asking, of the people the versions that ask sent
there); **Went on to the feed**, then
**Voted in the feed** (three votes); **Went on to a page**; **Went on to the
next game**. Each way on is of the people who completed. A vote or a rating
counts when it comes within 30 minutes of leaving the game. A guest's vote
waiting for an account (Settings → Guest votes) counts only later, once they
have a confirmed account — the new one confirmed, or one they sign in to in
that browser: a click alone may be a bot's. It counts then, with its worth
and postback, but the 30 minutes are judged by when the vote was cast. Only the flow's own way on counts, never the link to the feed at the
top of every screen. A guest who signs in on the way still counts with the
guests, so a way on shown only to logged-in players also gets a row for
anonymous visitors.

For anonymous visitors sent to a post, three rows between **Went on to the
post** and **Voted on the post** follow the way from the post to an account,
each a share of the row above it:

* **Saw the sign-in form there** — the sign-in or sign-up dialog opened on
  that post within 30 minutes of going on to it: on a vote, or for the votes
  waiting for an account. It
  counts for the latest play of that browser that went on to that post within
  those 30 minutes; a dialog opened on the feed or on another post, and the
  sign-in and sign-up pages, count for none. It's counted whether or not
  **Record visits** is on. Plays from before this row existed count by their
  recorded visit, if it was marked as having seen a sign-up form within 30
  minutes of going on, so paid traffic already shows it. That mark is set
  wherever on the site the dialog opened, since the visit doesn't keep where,
  so it counts only for plays that went on before the game's first sign-in
  form recorded on a post; from then on only the dialog on the post counts.
  The figures of plays from before that first form may include a dialog
  opened elsewhere — on the feed or another page — within the 30 minutes.
  Someone who signed up on the post counts as well, since signing up takes the
  form.
* **Signed up there** — made a new account starting from that post within 30
  minutes, credited to the play.
* **Confirmed that account** — confirmed the email, or signed up with Google
  or Facebook, within 7 days. An account never confirmed is removed after 7
  days, so it drops out of **Signed up there** as well.

The logged-in funnel has none of these rows: players already have an account.

Under the funnel, **Sign-ups** shows for anonymous visitors how many signed up,
how many confirmed, how many never confirmed and how many are still inside the
7 days they have to. An account never confirmed is removed with everything it
did, so the game's own figures lose it; these come from the game's visits that
Traffic sources recorded instead, confirmed counted from the same visits, and
can differ from **Account confirmed**, which counts accounts by the play they
are credited to. While Traffic sources → Sources → **Record visits** is off
there is nothing to count from: the card shows dashes and says where to switch
it on.

## Privacy

- To keep a guest on the same version, the site sets a first-party cookie,
  `rg_game_visitor`, for a year. It holds a random token; only a hash of it is
  stored. **Mention it on your privacy page** (Project settings → Static pages).
- Email capture stores the address and, separately, whether the visitor agreed
  to marketing — unticked by default. Nothing is sent from a game. The step's
  default wording says just that — the email is kept with the result, and news
  goes only to whoever ticks the box — so keep any wording you write to the
  same promise.
- Game events are deleted after 400 days and captured emails after 365.
  Deleting an account deletes the emails its games left.
