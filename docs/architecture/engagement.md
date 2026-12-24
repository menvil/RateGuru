# Engagement

Engagement gives members reasons to come back and take part: XP and levels,
medals, streaks, quests, leaderboards, titles and challenges. All of it rests
on one journal of facts. Each meaningful thing a member does — or that
happens to them — is written to the journal once, and every rule only reads
the journal. Nothing in Engagement looks at votes, comments or games
directly.

This page describes the foundation: the signals, the journal, what the site
records, the history brought in, the member's own days and a guest's facts. The parts built on it are
added below as they arrive.

## Signals

A signal is a kind of fact: "voted on a post", "game completed", "duel won".
They are listed in code, in `App\Enums\EngagementSignal`. An administrator
builds a rule from signals without a release, while a new kind of action
needs a developer once: a signal in the enum and the line that records it.

Each signal says:

- **its group** (`EngagementSignalGroup`): the part of the site it comes
  from: Account, Content, Recognition (what others do with the member's
  things), Games, Duels, Invites, Engine (facts Engagement records about
  itself);
- **how a condition may count it** (`EngagementCount`): how many, on how
  many distinct days, posts, games or categories, the longest run of days,
  the sum or best of the values, the share that came out right, or whether
  there is one at all;
- **the details its facts carry** (`EngagementFilter`), so a condition can
  count only some of them: the post's category, the game, the kind of round
  and how it came out, a tag of the picture, the days the member was away;
- **whether a guest's browser can have it** (`guestsToo()`): only games and
  duels;
- **whether the site records it yet** (`EngagementSignalStatus`). A signal is
  listed before anything records it, so rules can be planned with it.
  Challenging a friend to a duel arrives with duels against friends, and the
  invite signals wait for referrals, which are not planned.

A signal's value (`vote.cast`) is the key facts and rules store. It is never
renamed once facts carry it.

## The journal

`engagement_facts` holds one row per fact:

| Column | What |
|---|---|
| `owner` | `u:` and the account's id, or `b:` and a guest browser's hash |
| `user_id` | the account, when it is one |
| `signal` | the signal's key |
| `subject` | what it is about: `post:12`, `attempt:7:round:3`, or empty for a fact a person has once |
| `occurred_at` | when it happened, UTC |
| `local_day` | the day it happened on in the person's own time zone |
| `value` | a number it carries, such as a game's points |
| `filters` | the details it carries, `filter => value` |

`RecordEngagementFactAction` writes it.

- **One fact of a signal for a subject.** The pair is unique per owner and the
  write is an insert that ignores a duplicate. Recording the same thing again
  writes nothing: a vote taken back and cast again, a job run twice, two
  requests racing.
- **Undoing an action deletes no fact.** A medal is a memory, and the XP of a
  vote taken back is neither returned nor given again.
- **Only members.** A Persona, a translator or a member of staff records nothing, as with
  the activity days Analytics keeps (`RecordUserActivityAction`), nor does a
  deleted account: its facts went with it. The account is read again, under a
  shared lock, as the fact is written: a deletion through another copy of it
  is seen, and one under way waits and then deletes the fact with the rest.
- **After the commit.** The screens call `record()` or `recordForGuest()`
  beside what the person did. The fact is written once that commits —
  never for something rolled back — and a failure is reported, never in the
  person's way. `forMember()` and `forGuest()` write at once, for jobs and
  tests.
- **Strict about details.** A detail the signal does not carry, or a guest
  fact of a signal only an account has, is a programming error and throws;
  through `record()` it is reported.

## What the site records

`App\Support\Engagement\SiteFacts` names the facts each of the site's own
actions gives. A screen or an action calls one line beside the activity day
Analytics records, and the shape of every fact lives in that one class.

| What the member does | Their facts | The author's |
|---|---|---|
| Signs up | `account.registered`; with Google or Facebook, `account.email_confirmed` and `account.social_linked` too | — |
| Confirms an address | `account.email_confirmed`, once whatever address | — |
| Links Google or Facebook | `account.social_linked`, once a provider | — |
| A new vote on a post | `vote.cast`, once a post, with its category | `my_post.voted`, once a voter |
| A first answer to a rating question | `rating.answered`, once a question | — |
| A reply to someone else's comment | `comment.replied`, once a comment replied to | `my_comment.replied`, once a replier |
| An upvote on a comment, a down vote turned up included | — | `my_comment.upvoted`, once a voter |
| A post goes live — at once, approved, its video ready, or restored | `post.published`, once a post | — |
| Saves a post | `post.saved`, once a post | — |
| Follows someone | `author.followed` | `follower.gained` |
| A report a moderator upholds | `report.upheld`, once a report | — |
| Opens a page of the site, signed in | `site.opened`, once a day of their own (`TrackMemberVisit`), the first page after their midnight included | — |
| Starts a game | `game.started`, with the game | — |
| Answers a round | `round.answered`, once a round, with the game, the kind of round (`objective` or `crowd`) and, for a scored round, how it came out (`right` or `wrong`; against the crowd is a crowd round that came out wrong) | — |
| Plays a game through | `game.completed`, carrying the score as a share of the best possible (0 to 100, whatever the game counts), and `game.points`, carrying the points; `game.perfect` too when every scored round came out right | — |
| Shares their own finished game's result | `game.result_shared`, once a play; nothing for sharing someone else's result | — |
| Fights a duel to its end | `duel.won` or `duel.lost`, once a duel; `duel.ladder_completed` with the ladder's last win | — |

- **Replies count once each way.** A back-and-forth between two members gives
  each one reply fact and one recognition, however long it runs, as votes and
  follows count once a voter.
- **A moderator's decision taken back takes its fact with it.** A report
  reopened loses its `report.upheld`, and gets it again if it is upheld again.
  This is a correction. A member undoing what they did — a vote taken back —
  keeps its fact.
- **An account the owner of its address takes back** loses its creator's facts
  (see "Privacy and the account's life") and is the owner's from then on:
  `account.registered` is recorded for them again.
- **Never in the way.** Whatever a fact needs to read — a post's author, a
  comment's parent, the member playing — is read once what the member did
  commits, outside its transaction, inside the same guard as the write. A read
  that fails is reported and never spoils the transaction or refuses what the
  member did.

- **What the site learns over time.** Some facts come from the site as it
  stands rather than from one action:

  | Fact | When | How |
  |---|---|---|
  | `account.profile_completed` | a profile saved with an avatar, a display name and a few words, once | `UpdateUserProfileAction` |
  | `account.returned` | a new visit after 14 days away or more, once a visit, filtered by the longest of 14, 30 and 60 days it reached, the days away as its value — a condition on "at least N days" reads the value | `TouchMemberVisitAction` |
  | `comment.kept` | a top-level comment visible 48 hours on — neither removed nor deleted then; one a moderator hid and restored counts, the moderator having had their say — on a post still published, dated when the 48 hours ran out | `engagement:record-kept-comments`, hourly, from where the last run stopped, a week back at most |
  | `my_post.hot` | a post on the first page of Hot — a page of the published posts by hot score, before any viewer's languages or content mode — that has gathered as much as a feed's hit needs (`FeedQuery::gathered()`), the first time | `engagement:record-hot-posts`, run once the hourly recount of hot scores has finished, even one that could not recount a post |
  | `my_post.in_game` | a member's post whose picture a published game version uses, once a post and game | `PublishGameVersionAction` |
  | `account.anniversary` | the member's own date is the date they signed up on, a year or more before — 29 February kept on 28 February in other years — once a year, the year as its value | `engagement:record-anniversaries`, daily at noon UTC: every member's own date contains that moment once |

  A Persona's comments and posts give nothing, as everywhere else.
- **Games and duels are a guest's too.** A guest's game, round, share and duel
  facts are recorded under their browser and become the account's when it
  signs up or in there (see "Guests"). Only a member's game makes a day active.
  A round's tags are not carried yet.
- **The active day.** A vote, an answer, a comment, a reply, a post or a game
  started also makes the member's day active (`day.active`, once a day of their own). These
  are the same actions Analytics counts as coming back (`UserActivity`), but
  recorded on their own: Analytics' day is UTC and counts a waiting vote when it
  counts, while Engagement's is the member's and dates it when it was cast. The
  day is worked out as the fact is written, from the account as it is then, so
  the day it is about and the day it is dated on are the same one.
- **Waiting votes keep their moment.** A vote that waited for the account is
  dated when it was cast once it counts (`CountWaitingVotesAction`), so it
  counts on the day it happened.
- **A top-level comment is not a fact of its own.** It counts once it has
  stayed up through moderation (`comment.kept`, below).
- **What a Persona, a translator or staff does gives nobody a fact.** The facts are recorded
  where members act — the screens, and the actions only members reach — so
  Content Studio's votes, comments and replies, run as Personas through the
  same actions, record nothing. An author is recognised for what members do
  with their posts. A member's post approved by a moderator is the member's
  `post.published`.

## The history

`php artisan engagement:backfill` (`BackfillEngagementFactsAction`) brings in what members did before Engagement:
the facts the site would have recorded had it been there all along, each dated when it happened, on the member's
own day. Run it once before XP, medals or streaks are switched on, so they count what came before them.

- **What it reads:** accounts (signed up, confirmed, a profile completed — dated when its avatar came — and every
  anniversary passed, 29 February kept on 28 February), Google and Facebook links, votes and the authors'
  recognition, rating answers, every comment and reply posted (deleted since or not, dated when it was posted),
  replies, comments kept 48 hours, comment upvotes, every post sent (dated when it was sent) and those published,
  saves, follows, upheld reports, members' games and every round answered, duels, and members' pictures
  in published game versions. Active days come from every vote, answer, comment, post and game a member made, and
  from the days Analytics kept, each on the member's own day.
- **Members only, as the site writes:** each batch reads its members again under a shared lock and writes in the
  same transaction, so an account deleted while the history is read takes nothing back. The rows read are
  narrowed to members in the query, not after it.
- **What it cannot read:** whatever the site never kept — the days a member opened the site without doing
  anything, the returns after days away, the posts once on the first page of Hot, and a guest's games.
- **Once:** it writes in batches and ignores a fact already there, so it can run again — after a failure, or
  to pick up what came since — and adds only what is new. `--source=votes` reads one part.
- **Only what members did:** recognition for what a Persona, a translator or staff did is skipped too. It sends no
  notification.

## XP and levels

XP measures taking part and only grows: a member is given it for their facts, and its total sets their level on
the site's ladder (`EvaluateEngagementAction`).

- **Rules** (`engagement_xp_rules`): a signal's XP, how many of the member's day give it (`daily_limit`), and
  whether it is given once in an account's life (`once`). The starting rules: signed up 25 and email confirmed 25
  once, profile completed 20 once, a vote 1 (30 a day), a comment kept 5 (5 a day), a post published 20 (3 a day),
  an active day 10 (1 a day), a perfect game 15, a duel won 20, a duel lost 5.
- **Groups** (`engagement_xp_groups`) cap a day's XP together: games and duels at 300 a day; the site's actions
  are not capped beyond their rules.
- **A finished game** (`game.completed`) is worth 10 for finishing and up to 30 for the score — as much of it as
  the score is a share of the best possible — plus 10 for a new best in the game, and a quarter of all that when the
  member had finished that version before (the rule's `options`: `finished`, `best`, `replay_percent`). A perfect
  game played again gets the same share. "Before" reads the member's own earlier finished games, a guest's claimed
  with their facts included, whoever the attempts belong to now.
- **Entries** (`engagement_xp_entries`): every fact of a signal with a rule is looked at once, oldest first, and
  gets an entry with the XP it was given — zero past its limit, its cap, or what is given once. Facts of other
  signals are never looked at. The total is the sum of the entries, kept as
  one row in `engagement_profiles` with the level.
- **Levels** (`engagement_ladders`, `engagement_ladder_steps`): the site's ladder, from Newbie at 0 to Supreme Guru
  at 50,000. The level is the highest step the total has reached; a level once reached stays, as its fact does
  (`level.reached`), even if a fact taken back lowers the total.
- **When:** a member's new fact queues `EvaluateEngagementJob` once it commits — one waiting per member, however
  many facts come meanwhile — and so does a guest's facts claimed. The history brought in is looked at with
  `engagement:evaluate`. One run a member at a time (a cache lock, not a lock on their row, so their own requests
  are never held up), so two runs never give the same day's limit twice. A fact a decision takes back — a report
  reopened, an account taken back by the owner of its address — takes its XP with it, and the total is counted
  again.
- **Only members:** a Persona, a translator, staff or a deleted account gets none. Deleting an account deletes its profile; its
  entries go with its facts.
- **Edited** in Engagement → Levels and XP (`SaveEngagementXpSettingsAction`): a rule's XP and daily limit, a
  finished game's options, the games' daily cap, and the site's level names and thresholds. Only the values changed
  are written. A change applies from now on: entries already written keep their XP, and a level is looked at again
  only when the member is next given XP.

## On the site

Members see Engagement only while the project's `allow_engagement` flag is on (`EngagementOnSite`, Project
settings → Show Engagement on the site), off on every installation until an administrator switches it on.

- **The level by the name** (`x-user.level`): the member's level number, its name in the reader's language
  (`SiteLevels`, from `engagement_ladder_steps.name_translations`, Translation Center's Levels section — the section
  and its names offered while Engagement is on; Medals' stay whatever the switch says), for a member with XP who
  shows it (`users.show_level`, on by default). Lists load the authors' profiles only while it is on.
- **My Guru Journey** (`/account/journey`, `GuruJourneyPage`): level, XP and the way to the next, active days and
  games played, from the member's own facts. Not found while Engagement is off.
- **A new level** (`LevelReachedNotification`): told once, of the highest level a count reaches — written with the
  level, in its transaction, so a run that cannot write it reaches the level again — never for the levels a first
  count gives (the member had no profile before), nor for those a batch of history reaches (no fact of it from the
  last day: a backfill's, however many batches it takes), nor while Engagement is off. The site shows the highest
  unread one over the next page alone (`EngagementMoment`, which shows a medal's too; not on a game's own page),
  claiming it as the page is shown (`ClaimEngagementMomentAction`: its notices held in the order of their ids and
  read in one write, so two claims at once wait for each other and none is lost half claimed) — never as a page is
  fetched ahead of a click, never on two devices at once, never again from history — and drawing the bell again on
  every device that counted it unread; one below the member's level now is let go without a word. The bell leaves
  Engagement's notices out while it is off.
- **Medals on the site** (`SiteMedals`): a member's showcase, the profile's Medals tab — collection by collection
  (their names Translation Center's, in its Medal Collections section, listed while Engagement is on), the medals
  they have in colour at their highest tier, those they have not greyed, a hidden one not earned a silhouette, and how
  rare each is; a medal's page (`/medals/{key}`, `MedalPage`) — how it is earned, each tier's threshold in place of
  `{count}`, how rare, when the viewer earned it, who earned it recently (active members) — there for a medal switched
  on, a hidden or archived one only for who has it, a draft for nobody; and on the journey, the medals a member is
  closest to, by the first row of their condition (held five minutes a member, each read again as it is now). An
  archived medal stays on its holders' profiles; a draft is on none.
- **A medal earned** (`MedalEarnedNotification`) is told at once, after it commits, while Engagement is on — the
  moment shows it, its picture and the highest tier one count gave. The medals given without a word — for what a member had already done when
  a medal was switched on, or while Engagement was off — are told together (`MedalsSummaryNotification`,
  `engagement:tell-medal-summaries` every ten minutes): one notice a member for all of theirs not told yet, once the
  newest is five minutes old, so a run of medals switched on one after another, or the launch itself, is one notice.
  A summary names its medals, a medal's tiers or weeks one of them, and is written with the awards marked told; it
  leads, in the bell, to where the member's medals are under the name they have now. While a medal's history is being
  read, a member its rule reaches first is given it as quietly — one run at a time, a run asked for again never handed
  back to the one it replaced. Several summaries not read are one moment, each medal once however many of them name
  it. A medal taken back takes its notice with it — that week's or month's alone, for a medal given again each one —
  and leaves every summary once the member has none of it, a summary left with none going too; a moment never says
  one, nor a medal back to a draft. The bell leaves every Engagement notice out while it is off.
- **Members only:** the journey, its menu link, the moment and Show my level are a member's
  (`EngagementOnSite::isForMember()`); staff and a Persona have no level. Lists read the authors' levels through one
  scope (`withAuthorLevels()` on posts and comments), and the site's levels once a request (`SiteLevels`, scoped).

## Conditions

Medals, quests, challenges and leaderboards decide by one kind of condition (`EngagementCondition`), kept as one
JSON shape:

```json
{"match": "all", "rows": [{"signal": "comment.kept", "count": "count", "op": "gte", "value": 25,
  "period": {"type": "all"}, "filters": {"category": "3"}}]}
```

- **A row** (`ConditionRow`) is a signal counted one of the ways it may be (`EngagementSignal::counts()`) — how
  many, on how many distinct days, posts, games or categories, the longest run of days, the sum or the best of its
  values, the share that came out right, or whether there is one at all — compared `at least`, `exactly` or
  `at most` to a threshold, over a period, narrowed by the details its facts carry. A signal is never counted a way
  it cannot be, nor filtered by a detail it does not carry: a condition that asks is refused as it is read.
- **Periods** (`ConditionPeriod`) are the member's own days: all time, today, this week (Monday on), this month,
  the last N days, the first N days after signing up, or a season between two dates.
- **Accuracy** — the share of a game's rounds that came out right — is judged only on at least the number of facts
  the row names (`sample`): 85% of 100 rounds is not met by 9 of 10.
- **One play at a time** (`per_play`): a game's signals can be counted within one play, the play that decides the
  row counting — the most for "at least", the fewest for "at most", one that matches for "exactly". Ten times
  against the crowd in one game is a crowd round that came out wrong, ten times in one play. Every play of the row's
  kind counts — its game and days, and its other details but the outcome — one none of whose rounds came out so
  counting none: "no wrong answer in a game" is met by a game played all right, and never without a game played.
- **All or any** (`match`), and rows of what must not be true (`not`): a condition is met when all its other rows
  are, or any one, and none of these — one that cannot be judged yet holds the condition back. A condition has 1 to
  10 rows, one of what must be true at least.
- **Days in a row** is the longest run of the member's days in the period: a medal remembers a run once reached.
  The run going on now is the streaks' own (see Streaks, when they come).
- **Whether there is one at all** is 0 or 1: "at least once" or "never".
- **In words:** `describe()` says a condition as an administrator reads it, as the editor shows it.
- **Checking** (`EngagementConditionQuery`): each row reads the member's facts of its signal over its days, narrowed
  by its details in the database — a count, whether there is one, distinct days, a sum or a best are counted there,
  the rest from the facts — and what each row counts is its progress towards its threshold. Checking whether a
  condition is met reads no further than decides it.
- **Editing:** the admin builds a condition in the condition editor (`EngagementConditionEditor`, see
  docs/admin/engagement.md); its preview (`EngagementConditionPreviewQuery`) counts every member at once — a grouped
  `COUNT`, `SUM` or `MAX` where one figure will do, the facts a few hundred members at a time otherwise — reading
  each member's days as UTC days.

## Medals

A medal is a memory: a condition on the member's facts (see Conditions), given when it is met and kept, whatever
happens after, unless an administrator takes it back by hand.

- **Kinds** (`engagement_medals.type`): given **once**; in **tiers** (`engagement_medal_tiers`), each reached at its
  own threshold of the condition's first row of what must be true, at least it, lowest first — a tier not reached
  leaves the ones above it, and a medal in tiers needs all its rows; or **again** each week (`2026-w50`) or month
  (`2026-12`) of the member's own.
- **Kept valid:** a medal is saved only with a key a fact can name it by (a-z, 0-9, `_`, `-`; never changed once
  given, and never a number alone, which an address would read as an id), a kind and period the engine knows, and a
  condition it can read whose collections there are. One that cannot be read all the same — an older or hand-edited
  row — is reported, and the member's other medals still looked at, and the signals the others read still counted.
- **Availability:** only an active medal is given, and one with a window (`available_from`, `available_to`) only
  within it. A hidden medal is given as any other; it is the showcase that hides it until earned.
- **Collections** (`engagement_collections`) group medals for a profile; the collection is the detail
  `medal.earned` carries, so a condition can count the medals of one.
- **Awards** (`engagement_medal_awards`): one row a member and medal, tier or period, saying how it came —
  `rule`, `history` or `manual` — who gave it by hand and why, when the member was told, and when, by whom and why
  it was taken back. Each award is a fact, `medal.earned`, whose value is the medal's XP (a tier's own where it has
  one), written with the award — neither is there without the other — so the XP rule for it gives that, in an XP
  group of its own, `medals`, never capped and never taking from the day's actions. An award is given with the member
  and the medal held as they are now: never to an account deleted meanwhile, only a tier or period the medal has,
  and — by its condition — only while the medal is as the member was judged against.
- **When:** a member's new fact of a signal an active medal reads queues the same job as XP
  (`EvaluateEngagementJob`); once their facts are all looked at for XP, their medals are checked
  (`AwardMedalsAction`): what they have is read once, and only what they do not have yet is checked.
- **From history:** switching a medal on (`ManageMedalsAction::activate()`) gives it in the background to the
  members whose facts already earn it (`AwardMedalFromHistoryJob`, a few hundred members a run) — every member, where
  one with no fact of its signals meets it; after that, a member is looked at as a fact of theirs comes — marked
  `history` and not told one by one. A run asked for again stops the one before at its next batch — even one whose
  batch comes after the newer run is over, as the run last asked for is kept once it is.
- **Given by hand only:** a medal with no condition is never given by the engine nor from history; an
  administrator gives it. Not a medal in tiers, which climbs a condition.
- **Texts:** a medal's name and description are English; their translations (`name_translations`,
  `description_translations`) are Translation Center's, in its Medals section (`ProjectContentSection::
  EngagementMedals`), which lists the medals members can see — active ones, and archived ones members still have,
  never a draft. Saving a translation writes only the texts: the engine's checks and caches are not touched.
- **Pictures:** a medal's (`art_asset_id`) or each tier's own, a `medal` media asset in `media/medals`
  (`SetMedalArtAction`), drawn at 192 and 96; none draws the placeholder.
- **Starting set:** the site starts with the brief's five collections and the medals in them it can already count,
  as drafts, for an administrator to read and switch on. The ones that need leaderboards, quests or referrals come
  with those.
- **Editing** (`SaveEngagementMedalAction`, from Engagement → Medals): a medal members have keeps its key and how it
  is given, and so does one a title, a quest, a challenge or a leaderboard gives by its key, before anyone has it.
  Every save of an active one gives it from history in the background, so a save that changed nothing asks again where
  asking failed before — a save whose run the cache could not keep stays saved and says to save again, no run sent and
  none taken as under way; nobody loses a medal. One whose condition reads a signal not recorded yet stays a draft.
- **By hand:** an administrator can give a member a medal, or a tier of one — a repeated one in the member's own
  week or month — and take one back, each with why, five characters at least. Never to staff, a Persona or a
  deleted account. Taken back, its fact goes and its XP with it, and its condition never gives it again.
- An account deleted, never confirmed, or taken back by the owner of its address from whoever created it loses
  what it gathered for Engagement — facts, XP and level, medals (`ForgetAccountEngagementAction`).

## Quests

A quest asks a member to do something specific, offered in advance, for a reward.

- **Kinds and schedule** (`engagement_quests.kind`): **daily** on the weekdays chosen, **weekly** each week from
  Monday, **seasonal** every day between two dates — all by the member's own days — and **personal**, offered to a
  member once its audience (a condition; none for everyone) matches them, and once only.
- **Tasks** are a condition in the format medals use, every row to be done — at least once or more, never "at
  most" or none — no row of what must not be; each row a
  signal a member can be asked to do (`QuestTasks::SIGNALS`), counted over the quest's day, week or season — a
  personal quest's rows each over their own period. Members read each task from `engagement.quest_tasks.*`, its
  threshold beside it as progress, never in the words.
- **Rewards** (`QuestRewards`): XP, a medal given once or each week or month (never one in tiers; switched on and
  not hidden when chosen, and given only while it is switched on — the medal a quest gives already stays on its
  saves, whatever became of it), streak freezes up to the most a member holds — each kind once.
- **Offers** (`engagement_quest_offers`): a quest offered to a member for a period — the day, the week's Monday, the
  season's first day, `once` — and when they completed it. A personal quest is offered when its audience matches as
  the member's facts are evaluated, or when it is shown to them on their journey, and stays offered: doing its tasks
  may well change who matches ("Try the games" is for members who have played none). A member who did a personal
  quest's tasks before it was ever offered to them — its audience no longer matching by then — is not offered it:
  it is there to steer a member to what they have not done.
- **Completing** (`CompleteQuestsAction`, in `EvaluateEngagementJob` after XP and medals): each active quest of the
  member's period whose tasks are met is completed once — the offer's `completed_at` set under a guard, the member
  held — with a `quest.completed` fact carrying the quest's XP (its own uncapped XP group, `from_value`), written in
  the completion's transaction, the medal and the freezes, and a notice in the bell (`QuestCompletedNotification`)
  while members see Engagement. The member's day just over is judged too for half an hour past their midnight
  (`LATE_MINUTES`), so a fact of its last moments looked at late completes its quest. A fact of a signal an active
  quest reads queues the evaluation. A quest's key is short enough for its facts to name it.
- **A quest members were offered** — active or archived — keeps its kind, schedule, audience, tasks and reward; its
  name changes, and its status between active and archived, never back to a draft. Duplicate copies it into a new draft to change the rest.
- **On the journey** (`SiteQuests`): today's, this week's, the season's and the member's own quests, each with its
  name in their language, its reward, each task's progress, and how long until new ones (their own midnight or
  Monday) or until a season ends, in their language (Carbon's; Montenegrin as `sr_Latn_ME`).
- Quest names are translated in Translation Center (Quests) while members see Engagement, active quests only.
- Four starter quests come as drafts: Daily set, Weekly set, Try the games, Confirm your email.
- Deleting an account deletes its offers.

## Challenges

A challenge is a campaign a member joins, with a set number of days to do its tasks in, for a reward everyone who
does them gets and, for the first ones, a prize: a gift card's code.

- **Who it is for** (`ChallengeAudience`): a member whose address is confirmed — never staff, a Persona or a
  deleted account — who signed up in one of its countries (`users.signup_country`; none named for every country),
  and one of those it is for: every member, those who signed up since it opened, or those with no active day in a
  number of days before today.
- **Shown, or kept out** (`OfferChallengesAction`, `engagement_challenge_entries`): the first time a challenge
  taking entries is for a member, they are entered — shown it, or kept out in its control group, a share of the
  members it is for (`control`, up to half) decided from the challenge's and the member's ids, the same answer every
  time — so a challenge is measured against the members it was for who never saw it.
- **Joining** (`JoinChallengeAction`): while it is live and between its dates (`opens_at`, `closes_at`), shown to
  the member — still a member with a confirmed address — and with its rules accepted and their age said
  (`consented_at`). They are due its days from then
  (`due_at`). The challenge is held while its seats are counted, so two members joining at once never take its last
  seat both.
- **Seats and overbooking**: a challenge with a prize takes as many entries as its prizes and as many more as it is
  overbooked by (`overbooking`, a share up to 300 %), as an airline sells seats: not everyone does the tasks in
  time. A seat is held by a member doing its tasks, or who did them with their prize given or waiting; one out of
  time, refused, or done once the prizes ran out frees theirs. Once every prize is given out it takes no more
  entries. A challenge without a prize has no limit.
- **Tasks** are a condition in the format medals use. A row may count what the member did in the challenge — from
  the moment they joined to the moment they are due, never earlier the day they joined (`ConditionPeriod::JOINED`,
  by `occurred_at`): a period only a challenge's tasks are parsed with, which every other condition refuses, and a
  preview counts over all time — or any other period, the first days after signing up among them.
- **Completing** (`CompleteChallengesAction`, in `EvaluateEngagementJob` after quests — a fact of a signal a live or
  paused challenge's tasks read is looked at for the member as one worth XP is): each challenge a member is
  doing — live or paused, until half an hour after they are due — whose tasks are met is completed once, under a
  guard, the member held, with a `challenge.completed` fact named by the challenge's id carrying its XP (its own
  uncapped XP group, `from_value`), its medal (`FROM_CHALLENGE`) and its streak freezes (`QuestRewards`,
  `GiveEngagementRewardsAction`, as a quest's). A failure there is reported and keeps neither titles nor
  leaderboard scores from the member's facts. A medal a challenge gives keeps its key while it does. The challenge is held while
  its prizes are counted: while one is left the member's prize waits for an administrator (`review`); once they
  have all gone they did it once the prizes ran out (`missed`), the reward theirs all the same.
- **Out of time and finished** (`SettleChallengesAction`, `engagement:challenges` every quarter of an hour): a
  member still doing a challenge's tasks half an hour after they are due is looked at once more — completed where
  they did them in their days after all, the look at their facts having waited on the queue — and is otherwise out of
  time (`expired_at`), as is one still doing a finished challenge's tasks; a live challenge past its closing with
  nobody left doing its tasks is finished. Paused takes no
  entries but still counts the tasks of those who joined; finished counts nothing more.
- **On the journey** (`SiteChallenges`, `GuruJourneyPage`): the challenges taking entries a member is shown, and
  those they joined — still doing, or done or out of time in the last 14 days — each a card with its name,
  description, prize and the prizes left, its reward, its tasks' progress in the member's days in it, the days each
  member has or the time left, and where their prize stands: waiting for a check, given, refused, or gone before
  they finished. Due, it says time is up once a fact of their last moments is no longer looked at, half an hour on —
  or as soon as it is settled either way. Join opens its rules with a box to tick — 18 or older, and the rules accepted — and the page says
  why a member could not join. Its texts are in the member's language: the challenge's own through Translation
  Center, the rest from `engagement.challenges.*`.
- **Done** (`ChallengeCompletedNotification`): told in the bell once it commits, while members see Engagement — its
  reward theirs, and their prize waiting for a check or gone before they finished. The bell leaves it out while
  Engagement is off, as every Engagement notice.
- **Prizes** (`DecideChallengePrizeAction`, Engagement → Prizes): each prize waiting is checked by an
  administrator, with what to weigh beside it (`ChallengeRiskQuery`: browsers other accounts signed in with too —
  `account_browsers` — visits from a hosting, cloud or VPN network and from countries other than the one of sign-up
  while they did it — `traffic_visits`, `BotSignals::DATACENTER` — and done in under half an hour; low, medium or
  high), and given or refused, once, under the entry's lock, by whom and when kept on it (`decided_at`,
  `decided_by_user_id`, `decision_reason`). Given, it takes the code typed, or the oldest of those loaded ahead
  (`engagement_challenge_codes`, encrypted, `AddChallengeCodesAction`, a few hundred a write) by a write that holds
  only while it is still left, so two given at once take two; every code has a keyed fingerprint under a unique
  index, so the same code is never loaded, nor given, twice — told by its fingerprint under the app key now and under
  every key before it (`app.previous_keys`), so a change of key forgets none, and a code typed for two members at
  once goes to the first. Given only to a member: the prize of an account that is a member's no more is refused, to
  pass it on. The member is told by email with the code, in their
  language — even while Engagement is off — and in the bell while it is on (`ChallengePrizeGivenNotification`,
  queued once it commits; the code escaped, in a block of its own, never read as Markdown); the code shows on their
  journey, theirs alone, to copy — selected to copy by hand where there is no clipboard — while the prize waits or
  is recent, however long ago the challenge was done. Refused, the member is told in the bell while Engagement is on
  (`ChallengePrizeRefusedNotification`); the reason stays the administrators'. The prize goes back to the challenge
  (`PassChallengePrizeOnAction`, the challenge held as it is while its prizes are counted, so a member completing
  it meanwhile never finds it gone): to the first member who did it once the prizes had run out — their prize waits
  for a check now, and they are told — and otherwise to whoever does it next. A code keeps the moment it was given
  when its account is deleted, so it is never given twice.
- Deleting an account deletes its entries; a prize of theirs waiting for a check goes back to its challenge, passed
  on as a refused one is.

## Leaderboards

A board (`engagement_boards`) ranks members by one measure over a period.

- **Measures** (`BoardScoreQuery`): a game's points (the `game.points` facts' values), a game's accuracy — the share
  of `round.answered` facts that came out right, in hundredths of a percent, once a member answered the board's least
  number of rounds — or XP (their XP entries, by their facts' time); of one game, or the whole site.
- **Periods are UTC days**, the same for everyone on a board: a week from Monday (`2026-w50`), a month (`2026-12`), a
  season between two dates (named by its first day), or all time, which never closes
  (`EngagementBoard::currentPeriod()`, `bounds()`).
- **Who**: members of the board's countries (`signup_country`, else `visit_country`; none for every country), and the
  Personas filling it (below). A board ranks — places at a close, shows on its page, names in the overtaken push — by
  one rule (`EngagementBoard::ranked()`): active members and Personas with a handle; a member sanctioned since is not
  named as a past winner.
- **Scores** (`engagement_board_scores`) are read again as a member's facts are evaluated
  (`UpdateBoardScoresAction`, in `EvaluateEngagementJob` after quests) — an active member's, where something the board
  counts came since the score was kept, read under the row's lock so two runs keep the later count — for the running
  period and, until it closes (two hours at most), the one just over, so a fact of its last moments still counts. A
  member no longer of a board's countries holds no score on it. A guest's facts claimed are dated as written then. A
  fact of a signal an active board reads queues the evaluation. A place is one more than the active members' scores
  above it.
- **Overtakes** (`engagement_board_overtakes`): when a score rises on the running period, every member whose score
  was at or above the old one and below the new is recorded as passed by them — the nearest 1,000 at most, a pair
  once a day; a member's place in the push is counted in the database, never the board read whole. The
  "overtaken" push reads them through `OvertakesQuery::since()`: on active boards' running periods, by someone still
  ahead, between active members only, with the member's place now and the board's address once it has a page.
- **Closing** (`engagement:boards`, hourly, `CloseBoardsAction`): a period of an active board is closed half an hour
  past its end, once — its record kept (`engagement_board_periods`, with how many members it placed), active members'
  places fixed (`engagement_board_places`, written a few hundred at a time), ties sharing a place (1, 2, 2, 4), its
  scores let go. An archived board closes nothing more: what it had not closed is let go. A board's key is short
  enough for its facts to name it. Then the first 100 places are told
  as facts dated at the period's last moment: `board.placed` (its value the place, filtered by board) and `board.top`
  for each of 1st, top 3, top 10 and top 100 a place is within (filtered by board and top) — what medals' conditions
  count; and the board's awards give places 1 to N a medal (given once, or each week or month — the period's own, by
  its UTC days). Each fact and medal is written once, and a period is marked told (`told_at`) when all were, so a run
  that stopped part of the way is taken up again; a board that fails is reported and the others still close.
  Overtakes of a period are let go 7 days after it closed, and on a running period — all time, a long season — after
  14 days.
- **On the site** (`SiteBoards`, while members see Engagement): `/boards` (`boards.index`) lists the boards running
  now — the game, the period and how long it has left, how many play, the viewer's place — and `/boards/{key}`
  (`boards.show`) a board's first 50 places, active members and the Personas filling it, ties sharing a place, the
  viewer's own row marked or their place under the list, and the winners of the six periods closed before. My Guru
  Journey links to the list.
  Board names are translated in Translation Center (Leaderboards) while members see Engagement, active boards only.
- **A board switched on** keeps what its scores are made of — its game, measure, least rounds, period and countries —
  and moves only between active and archived; its name and awards change. Duplicate copies it into a new draft.
- **Personas fill a board** until as many members play a period as its `personas_until` (50 for a new board; 0 never),
  so a period starts full of them and members push them down (`FillBoardsWithPersonasAction`, hourly in
  `engagement:boards` before periods close). A board of countries is filled too: Personas have none.
  - Their scores come from their Duel targets (`PersonaBoardScores`). A Persona on a rung of a live game's Duel ladder
    plays that game as well as it matched on its rung's set — 7 of 10, 70 % of every game.
  - It has one game played as a period starts, and plays on at the pace of its habits: five games a week for a regular
    one, two for an occasional one, its games falling on its own days of each period. They are counted from when its
    game went live, where that is later.
  - Points are its games so far, each its share of the game's best score. Accuracy is its right answers among all the
    rounds it played, as a member's is, once its games answered the least rounds. XP is what the rules give its
    finished games, the first in full and the rest a replay's share. A board of every game counts the average of its
    games.
  - Their scores sit with the members', marked as theirs (`engagement_board_scores.persona`), and
    `EngagementBoard::ranked()` takes Personas too. So a member's place counts the Personas above, on the page, at a
    close and in the overtaken push.
  - A close places them, and a Persona can be a period's winner, but no fact, medal or title is ever theirs. A period's
    record counts members only, and a member passing one records nothing.
  - The period just over keeps their scores as they stood at its end, from the first hour's run after it. An account no
    longer a Persona's leaves the boards it filled at the next run.
- Deleting an account deletes its scores, places and overtakes, either side.

## Titles

A title is status, not points — no XP, no money — a word by a member's nickname (`engagement_titles`).

- **Unlocked by** (`unlock`): a medal, or a tier of one or higher; reaching a site level; or a place on a leaderboard
  at a close, that place or better. A medal's and a level's are given as a member's facts are evaluated
  (`GiveTitlesAction`, in `EvaluateEngagementJob` after quests); a place's when the board's period is told
  (`CloseBoardsAction`).
- **Kept or held** (`kind`): kept once unlocked, or held by one at a time — only a place unlocks such a title — which
  passes to the next period's winners: whoever held it and is not among them loses it (`lost_at`) and it leaves their
  name. Unlocked again, a lost title is held again. Members only: a Persona filling a board holds its place, never a
  title, and a holder title no member won that period stays with whoever held it. Archived, a holder title is held by
  nobody, so switched on again it goes to the next winners.
- **Holders** (`engagement_title_holders`) and the one a member **chose to show** (`users.shown_title_id`,
  `ChooseTitleAction`, on My Guru Journey: one they hold, active, or none). It is drawn beside their level wherever a
  name carries one (`x-user.level`), read with it (`Post`/`Comment::scopeWithAuthorLevels()`, the board's standings);
  an archived title is shown by nobody.
- A title unlocked is told in the bell (`TitleUnlockedNotification`) while members see Engagement — given with the
  member held as they are now, so an account deleted meanwhile gets none. A medal taken back takes back the titles it
  unlocked, where the member no longer has it at their tier. A medal a title, a quest or a leaderboard names keeps its
  key; a place's title needs a board whose periods close, not archived. Titles that cannot be given at a close are
  reported, and the period is told all the same.
- Titles are creative names in Translation Center (Titles): AI offers three versions; active titles only, while
  members see Engagement.
- A title switched on keeps what unlocks it and its kind — never checked again, so a medal archived since does not stop
  it being renamed or archived — and its name and status change. Switched on, a medal's or a level's title is given at
  once, without a word each, to the members who already meet it (`toThoseWhoMeet()`). A holder title follows the latest
  period closed: an earlier one told late gives its places, not the title. Deleting an account deletes its titles and
  the one it showed.

## Names and plural forms

- Medal, level and collection names are creative names in Translation Center: AI offers each in three versions to
  choose from, the glossary's terms kept (docs/architecture/translation-engine.md). A change to the English marks
  every translation of it outdated, as for any text.
- A tiered medal's description may give a form for each number, separated by `|` as Laravel's plural lines are —
  `Cast {count} vote|Cast {count} votes` — in English or any language, `{count}` in every form, as one form stands
  for many numbers in many languages: the site picks the form for the tier's threshold by the reader's language and
  the site's own plural rules (`SiteMedals::counted()`, `PluralSelector`: Montenegrin as Serbian), then fills in
  `{count}`.

## Streaks

A member's streak is the days in a row — their own days — on which they did at least one thing the streak counts.

- **What counts** (`StreakSettings`, Engagement → Streaks): votes and rating answers, comments and replies
  (`comment.posted`), posts sent (`post.submitted`), games finished, duels played to the end — and, if switched on,
  only opening the site. A change applies from the moment it is saved; days already counted stay.
- **A streak day** (`streak.day`): the first counted action of a member's day writes it, as the fact is written, in
  its transaction (`StreakTracker`); `engagement_streaks` keeps the days in a row, the best, the last day counted and
  the freezes held.
- **Freezes**: the days missed since the last are kept by freezes, used by themselves when the member comes back —
  a `day.frozen` fact each, and a streak day too, so "days in a row" counts them as active. With too few, the streak
  starts again; its best stays. The week's freezes are given once a week (`engagement:streaks --freezes`, run every
  day: its first run of the week gives them, a run missed is made up the next day, and a run again that week gives
  none — `freezes_week`, marked only on a streak given them or holding the most already, so one begun during the run
  is given its week by the next), one more for every week kept in a row if switched on — each week a member coming
  back over freezes reaches — never past the most a member holds, nor taken away above it.
- **A day counted late** — an action looked at after one of a later day, or a guest's day claimed before the
  account's last: a day a freeze kept turns into one they acted on, the freeze given back and its `day.frozen` gone;
  a day with no streak day joins the runs either side of it, a freeze given for each week the joined run reaches
  that neither did alone, and becomes the streak going on where it joins the last run.
- **The evening reminder** (`engagement:streaks`, every quarter of an hour): at the hour the rules say, in the
  member's own time, to a member whose streak ends at midnight unless they act today — the days missed by then one
  more than the freezes they hold, however many they hold — once that day, and not once they acted or were given
  freezes since it was read, in the bell (`StreakAtRiskNotification`, written in the transaction that marks the day
  told, with the day), while members see Engagement. Once the member's midnight has passed it leaves the bell — each
  run first takes out the reminders whose day is over on their member's own day, whether reminders are on or not,
  never one told for today: it said what is no longer so. It names what would keep the streak, by the rules as they
  are that evening, as things to do (`engagement.journey.streak_do.*`): the row keeps which acts, and they are named
  in the language the bell is read in.
- **Brought in**: each day of the history (`engagement:backfill`) on which the member did something the rules count
  now — a comment or a post on the day it was sent, a day the site was only opened where opening it counts — is a
  streak day too, and a guest's counted days are counted for the account that claims them as its own actions are
  (`StreakTracker::countDays()`): after its last day kept over the days between by its freezes, before it counted
  late. A member's streak row is made from all their streak days so far the first time they act — a day older than
  the history's last then counted late in its place — and read again from them all (`StreakTracker::rebuild()`)
  when a history brings in days after it was made: the batch's members held first, in one pass ascending — alone,
  where it reads a streak again — before a fact is written, as their own action holds them before writing its fact,
  and the row held while the history's days are written, so a streak
  running in the history goes on, and a day a freeze kept that the history shows they acted on is theirs, the freeze
  given back (`StreakTracker::thaw()`); the history gives no other freezes, as a row made from it gives none. Engagement → Streaks counts the streaks standing on each member's own day, as the journey does
  (`StandingStreaksQuery`).
- **With no rules saved**, a day counts for votes, comments, posts, games and duels, as at first.
- **Milestones** are Loyalty medals whose condition counts `streak.day` days in a row, in any of its rows — a medal in
  tiers climbing that row (`EngagementMedal::tierRow()`) by its tiers' days (`StreakMilestonesQuery`); the journey
  shows the streak as it stands, its best, the freezes left once the days missed since take theirs, and what counts —
  what the reminder, which leads there, asks the member to do.
- Deleting an account deletes its streak.

## Days

Streaks, daily limits and "today" are counted in the member's own day
(`App\Support\Engagement\EngagementDay`): midnight where they are, not in UTC.

- **The zone** is the one the member's browser names (`users.timezone`). A
  signed-in page carries the zone kept for the member
  (`<meta name="rg-timezone">`, `layouts/app.blade.php`), and
  `resources/js/timezone.js` posts the browser's own (`Intl`) to
  `POST /account/timezone` only when it differs, once per page. The older
  names browsers still send are accepted. A name shaped like a zone that this
  server's list does not know yet — a zone newer than its copy — is kept
  too, so the page stops sending it, and the member's days are counted as if
  there were none until the server knows it. Anything else is refused.
  Changing it does not touch the account's `updated_at`, and a deleted
  account takes none, however late the request arrives. While a zone is on
  its way it is not sent again; once that request is done, taken or not, a
  later page that still differs sends it again — one carrying a zone another
  device set meanwhile included.
- **Before a browser has said**, the member's days are counted in the usual
  zone of the country they visit from, then the one they signed up in. A
  country with several zones uses the one most of its people live in. Only
  if both are unknown is UTC used.
- **A fact keeps the day it was recorded on.** A later change of zone does not
  move it, just as the XP rules apply from the moment they are saved.
- Analytics keeps counting its activity days in UTC (`user_activity_days`).
  This does not change them.

## Guests

A guest who plays a game or a duel and signs up later, on another visit,
should not lose what they did.

- **Kept under the browser.** A guest's game and duel facts are recorded under
  their browser, by the hash of the visitor cookie (`GameVisitorResolver`),
  dated in UTC.
- **Claimed on sign-up or sign-in.** When somebody signs up or signs in from
  that browser (`ClaimGuestEngagementFactsOnSignIn`, on `Registered` and
  `Login`), the browser's facts become the account's
  (`ClaimGuestEngagementFactsAction`). This happens whenever they were
  gathered, while the browser kept them, not only within the same visit.
  - Each fact is dated again on the account's own day.
  - Where the account already has a fact of the same signal for the same
    subject, the earlier of the two stays.
  - The claim locks the account's row, so an account deleted meanwhile takes
    nothing, then the browser's facts, and works from that one list. A purge,
    or the browser forgotten with a deleted account, either deletes them first
    — and the account keeps what it had — or waits for the claim.
  - The facts are written as the account's and then deleted from the browser,
    rather than moved, so a fact of the account's recorded meanwhile in another
    tab is kept instead of failing the claim.
  - It runs after the sign-in has recorded where the account is
    (`RecordMemberPlaceOnSignIn`), so a new account's facts are dated in the
    zone of the country it signed up in.
  - The game's own attempt follows the games' rules: it becomes the
    account's only within the visit (`ClaimGameAttemptsOnSignIn`). The fact is
    the account's either way.
  - A failure is reported and never stops the sign-in. The facts wait for the
    next one.
- **Unlike a waiting vote, a fact goes to an unconfirmed account at once.** A
  vote waits for confirmation because it changes what everyone sees. A fact
  changes nothing anybody else sees, and an account that never confirms is
  purged with its facts.
- **Kept as long as a guest's votes are.** Facts no account takes within the
  days Settings → Guest votes keeps a guest's waiting votes (7 by default)
  are deleted by `engagement:purge-guest-facts` (daily). It works in small
  batches by primary key, so a backlog never holds one long lock.

## Privacy and the account's life

The journal is in `docs/legal/data-inventory.md`.

- **Deleting an account** (`AnonymizeUserAccountAction`) deletes its facts
  and empties its time zone. Its XP and medals are about the person, not
  community contribution.
- **Purging an account that never confirmed** (`PurgeUnconfirmedAccountAction`)
  deletes its facts.
- **An account taken back by the owner of its address** — a password reset by
  someone not signed in to it, or a provider that proves the address — loses
  the facts and the time zone its creator's browser gave it, as it loses the
  votes its creator left waiting (`docs/architecture/guest-votes.md`).
- **A browser whose hash is replaced** once the last account known by it is
  deleted (`ForgetAccountBrowsersAction`) loses the guest facts kept under
  it. Otherwise the next account signing in there would take them.
