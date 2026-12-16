# Engagement — operator guide

Engagement is the admin section for what brings members back: XP and levels,
medals, streaks, quests, leaderboards, titles and challenges. It is for active
administrators (`manage-engagement`). Its screens are added one at a time; a
navigation item appears only once its screen works.

How it works underneath is in `docs/architecture/engagement.md`. In short,
every rule reads one journal of facts — "voted on a post", "game completed",
"duel won" — and never looks at votes or games directly.

## Levels and XP

Engagement → **Levels and XP** (`/admin/engagement/levels`) sets what each
action is worth in XP and the levels XP climbs. XP measures taking part and
only grows. Its total sets the member's site level.

The top of the page shows how many members have XP and the median level: the
level of the member in the middle when everyone is lined up by level.

The page has four tabs. Change anything on any tab, then press **Save** in the
top bar. Everything is saved together. The top bar counts the unsaved changes,
and **Discard** puts back what is saved. If Save refuses a value, the field
says what to enter, and a note above the tabs names the tabs that need a fix.

A change applies from now on. XP already given stays as it is, and saving
never counts anyone's XP again. For example, raising a vote from 1 XP to 2
gives 2 XP for the next vote; the votes before keep their 1.

- **Actions on the site**: each action's XP, and its daily limit — how many of
  them give XP in one of the member's own days. A limit of 0 means no limit.
  Signing up, confirming the email and completing the profile say **Once**:
  they give XP once in an account's life.
- **Games**: what a finished game is worth, the same in every game. A game
  turns a play into one score, from 0 to 100% of the best possible. The member
  gets the XP for **Finished the game**, plus **Full score** as a share of the
  score: with a full score of 30, a 70% game gives 21. **Perfect game** is
  added when every round is right, and **Beat your own best** when the score is
  better than the member's best in that game. **Replaying a version already
  finished** gives that share of the XP, because the member knows the answers.
  **Daily cap from games and duels** is the most XP games and duels give a
  member in a day; 0 means no cap. Past the cap, games are still recorded.
- **Duels**: the XP for a duel won and for a duel lost with every round
  played. A duel left early gives nothing. For now every win gives the same:
  the opponent's strength will count once duels keep a rating for each player.
  Duel XP counts towards the same daily cap as games.
- **Site levels**: each level's name and the XP it starts at, with how many
  members are at it now. Level 1 always starts at 0, so every member has a
  level. Each level has to start above the one before. A name is the English
  reference, up to 40 characters; other languages are Translation
  Center's, in its **Levels** section — the section itself, and the level
  names in it, offered once Engagement is on the site. A member's
  level is looked at again the next time they get XP, and a level once reached
  stays: moving a level higher never takes it away from anyone.

## On the site

Nothing of Engagement is shown to members until **Project settings → Show
Engagement on the site** is switched on. Engagement records and counts all the
while. Once it is on:

- **A member's level by their name** — in posts, the post page, the post drawer,
  comments and their profile — as a small "Lv 4" pill, "Level 4 · Connoisseur"
  when pointed at. Not for a member without XP yet, nor for one who hides it
  (their profile's settings: **Show my level**).
- **My Guru Journey** (`/account/journey`, in the member's menu): their level,
  XP and how far to the next level, their active days and games played.
- **A new level's moment**: a notice in the bell, and once, over the next page
  they open, a card saying so with the way to their journey. Never for the
  levels a member's first count gives them, nor while Engagement is off.
- **Medals**: the profile's **Medals** tab shows a member's medals by
  collection — earned in colour, not yet greyed, a hidden one not earned as a
  silhouette — and each medal has its own page. A medal earned is told at once,
  in the bell and over the next page. The medals given without a word — when
  you switch a medal on and members already earn it, or while Engagement was
  off — come together in one notice a member a few minutes later, so switching
  on many medals at launch sends each member one notice, not one per medal.
- **Your next achievements** on My Guru Journey: the medals the member is
  closest to, with how far they have come.

## Signals

Engagement → **Signals** (`/admin/engagement/signals`) lists everything
Engagement can count. A rule — a medal's condition, a quest's task, a
leaderboard's measure — is built from these. Nothing on this page can be
edited: signals come from code. A new kind of action needs a developer once,
and then it works in every rule.

Each row says:

- **Signal**: its name, and the key rules store (`vote.cast`).
- **One fact is**: what a single fact of it means. For example, a vote counts
  once per post, so taking it back and casting it again is still one.
- **Group**: the part of the site it comes from. Recognition is what other
  people do with the member's posts and comments. Engine is what Engagement
  records about itself, such as an active day.
- **Counted as**: the ways a rule can count it — how many, on how many distinct
  days or posts, days in a row, the sum or the best result, accuracy, or the
  first time.
- **Filters**: the details a rule can narrow it by, such as the game or the
  post's category.
- **Guests**: whether a guest's browser can have it before there is an
  account. Only games and duels can. The facts become the account's when
  someone signs up or signs in from that browser. If nobody does within the
  days Settings → Guest votes keeps a guest's votes, they are deleted.
- **Status**:
  - **Recorded**: the site writes its facts.
  - **Not recorded yet**: listed so rules can be planned with it; the site
    starts writing it once its action is connected.
  - **Arrives with friend duels**: challenging a friend, which comes with duels
    against people you know.
  - **Not planned · no referrals**: the invite signals. There are no referrals.

Search finds a signal by its name, key or meaning. **Group** narrows the list
to one part of the site. Both are kept in the page's address, so a link opens
the same list.

## Medals

Engagement → **Medals** (`/admin/engagement/medals`) lists every medal by
collection: its name and key, the collection, how it is given, its condition in
words (a medal in tiers lists its thresholds under it), how many members have
it now and what share of members that is, and its status. **All**, **Active**,
**Draft** and **Archived** narrow the list; search finds a medal by its name or
key, and **Collection** keeps one collection. All three are kept in the page's
address. A medal that waits for a signal the site does not record yet says so.

The site starts with the medals of the brief's five collections — Welcome,
Loyalty, Activity, Expertise and Special — as **drafts**: read each, change what
you like, and switch it on. The ones that need leaderboards, quests or
referrals come with those.

**Create medal** makes a draft — once, for ten votes, in Special — and opens it.

**Collections** opens the collections a profile groups medals by, in their
order: rename one (saved as you leave the field), move it up or down, add one,
or delete one no medal is in and no medal's condition counts. Each says how many medals are in it, and which
medal is earned by awards from it and how many it asks for — an award each,
a tier or a week's medal counting as one — in the warning colour when that is
not the number of medals in it, as when a medal was added to the collection
after. A medal in tiers climbing its awards lists each tier's threshold, in
the warning colour where the highest is past the medals in it. A medal whose
exclusion counts its awards says so. A collection's key is made from its first name and
never changes: a medal earned records it, so a collection made later under the
name of one deleted gets a key of its own.

A medal's page has two tabs, saved together from the top bar:

- **General**
  - **Name** and **Description**: the English text members read. Other
    languages are Translation Center's, in its **Medals** section, which lists
    the medals members can see — active ones, and archived ones members still
    have — so a draft's texts are translated once it is switched on. The card's footer says which offered
    languages miss which text, or have one to update since the English
    changed, with **Translate** and **Update** to Translation Center. In a
    medal in tiers, `{count}` in the description is the tier's threshold, and
    a translation keeps it.
  - **Key**: what awards name the medal by. It is fixed once a member has the
    medal, so renaming the medal never touches them.
  - **Collection**: where the medal is shown on a profile.
  - **How it is given**: **Once**; in **Tiers**, one medal that grows from
    Bronze to Diamond; or **Again** each week or month the member meets it,
    counted in their own week or month. Fixed once a member has the medal.
  - **XP for earning it** — for a medal in tiers, each tier's own, on the
    Condition tab.
  - **Hidden until earned**: members see a silhouette and no condition.
  - **Can be earned**: always, or only between two days (UTC).
  - **Status**: a **draft** is given to nobody. **Active** gives it: saving a
    medal as Active gives it in the background to the members who already earn
    it, with its XP, without telling each of them on their own. Changing the
    condition or the tiers of an active medal does the same for the members it
    now takes in; nobody loses a medal. **Archived** stays on the profiles of
    the members who have it, and nobody new earns it. A medal whose condition
    reads a signal the site does not record yet cannot be switched on.
- **Condition** (**Condition and tiers** for a medal in tiers)
  - **Given by hand only**: no condition; an administrator gives it to a
    member with a reason. Not for a medal in tiers.
  - The condition, built in the condition editor (below).
  - **Tiers**: Bronze, Silver, Gold, Platinum and Diamond, each with its
    threshold — higher than the one before — and its XP, and how many members
    have each now. A member who reaches Gold at once gets Bronze, Silver and
    Gold together, with the XP of all three.

- **Artwork**: a picture for the medal — or one for each tier of a medal in
  tiers — PNG, JPG or WebP, at least 256 × 256; one that is not square is cut
  to its centre square. A tier the medal no longer has takes its picture with
  it. It is saved as soon as
  it is chosen, and can be replaced or removed. Without one, members see the
  placeholder: a medal on a ribbon in the tier's metal. The tab shows the first
  picture at the sizes the site uses: the showcase (96), a notification (48)
  and next to a nickname (20).
- **Preview**: who would have the medal were it switched on now, as it is
  saved — each tier for a medal in tiers — and what share of members that is.
  An estimate, as the condition editor's is.

## Overview

Engagement → **Overview** (`/admin/engagement`) opens Engagement: how many
members have XP, the quests and leaderboards running, how many members show a
title, and money prizes (off — none are given yet). **Needs attention** lists
what is waiting on someone, each a link to where it is done: Engagement still
switched off for members (Project settings), medals waiting for a signal the
site does not record yet (Signals), translations of Engagement's names made from
English changed since (Translation Center's Needs update), and leaderboards
closing within two days with how many play. Beside it, the medals earned most in
the last 7 days; under them, the quests running with how many completed each in
the last 7 days.

## Quests

Engagement → **Quests** (`/admin/engagement/quests`) lists the quests of one
kind at a time — Daily, Weekly, Seasonal, Personal — with their tasks, reward,
when they are offered or to whom, how many members completed them in the last
7 days, and their status. **Create quest** in the top bar makes a draft of the
kind shown and opens it. The header counts the quests completed in the last 7
days and the members who completed one about games or duels.

A quest's page edits, saved together from the top bar:

- **Quest**: its name (the English; Translation Center has the others) and its
  status — Draft, Active (offered to members) or Archived (no longer offered;
  what members got stays).
- **When it is offered**: the kind; a daily quest's weekdays, a seasonal one's
  dates, a personal one's audience — everyone, or the members a condition
  matches, offered once they match and kept after.
- **Tasks**: built in the condition editor, every one to be done, over the
  quest's day, week or season — a personal quest's each over its own period.
  Only what a member can be asked to do is offered.
- **Reward**: XP, a medal given once or each week or month, streak freezes (up
  to the most a member holds) — each kind once.

Once members were offered a quest, its kind, schedule, audience, tasks and
reward stay as they were, and its status moves only between Active and
Archived: **Duplicate** copies it into a new draft to change. A task asks for
at least one of something — never "at most", never none.

## Challenges

Engagement → **Challenges** (`/admin/engagement/challenges`) lists every
challenge: when it runs and the days each member has, its prize, how many
joined — with a prize, the seats taken against its seats, a member out of time
or refused leaving theirs — did it, and the prizes given out or waiting, and its
status — Draft, Scheduled (live, not open yet), Live, Paused, Closed (live, past
its closing) or Finished. **Create challenge** in the top bar makes a draft and
opens it. The header counts the challenges running and the prizes waiting for a
check.

A challenge's page edits, saved together from the top bar:

- **Challenge**: its name and description (the English; Translation Center has
  the others once it is out of draft) and its status — Live (members join it
  between its dates), Paused (no one new joins; those in it go on) or Finished
  (over for everyone).
- **When and for whom**: the day it opens and the day it closes (UTC; empty for
  open), the days each member has from joining, who it is for — every member,
  members who signed up since it opened, or members with nothing done on the
  site for a number of days — and the countries of sign-up (two-letter codes;
  empty for every country). Only members with a confirmed address take part.
  A prize for another country is a challenge of its own.
- **Tasks**: built in the condition editor, every one to be done, counted from
  the moment a member joins to the moment they are due.
- **Reward**: as a quest's — XP, a medal, streak freezes — for everyone who does
  its tasks, prize or not.
- **Prize**: what it is, as members read it ("A $5 Amazon gift card"), how many
  there are, and how much the entries are overbooked: more members may join than
  there are prizes, as an airline sells seats, since not everyone does the tasks
  in time. The page says how many can be in it at once. The first members to do
  it get the prizes, checked by an administrator before they are given; those
  after get the reward.
- **Control group**: the share of the members it is for who never see it, to
  measure what it changes.
- **Rules**: what members accept as they join, saying they are 18 or older.
  Needed before any challenge goes live — and, with a prize, what the prize
  is. A challenge goes live with a reward for everyone who does it — and a
  prize for the first, where it has one: the notice a member who does it gets
  says the reward is theirs.

Once members were shown a challenge — or kept out — who it is for, its days,
tasks, reward, control group, opening and prize stay, and once one joined, its
rules: **Duplicate** copies it into a new draft. Its name, description,
closing, overbooking and status still change, its prizes only grow — those
added go first to the members who did it after the prizes had run out,
earliest first — and it never goes back to a draft; a finished one stays
finished.

**Codes**, under a challenge with a prize, loads its prize codes ahead — one a
line, a gift card's code or a link to claim it, kept encrypted — and says how
many of those loaded are left.

Engagement → **Prizes** (`/admin/engagement/prizes`) is where they are given:
the prizes waiting for a check, the oldest first, each with its member, their
challenge and country, how long it has waited, and what to weigh — the same
browser as other accounts, visits from a hosting, cloud or VPN network or from
another country than the one they signed up in while they did it, and done
within half an hour — as low, medium or high. **Give** hands them the next code
loaded on its challenge, or one typed there; they get it on their journey and
by email. A code loaded twice, or typed when it was loaded or given already, is
passed over or refused: no code goes out twice. **Refuse** asks why; the member
is told it was not given, the reason stays in the log, and the prize goes back
to the challenge — to the first member who did it once the prizes had run out,
whose prize then waits here, or else to whoever does it next. The Given and
Refused tabs are the log: who decided, when, and why.

Its **Report** shows who was shown it and who was kept out, who joined and
how many seats are taken, who is doing it, did it or ran out of time, its
prizes waiting, given and refused and the members who did it once they ran
out, and, of those whose time is up, the share who did it — with the
overbooking that share leaves room for, read as the page opens. With a
control group, it sets the share of members shown it who did its tasks in its
days against the share of those kept out who did the same anyway: measured in
the background, as it reads every sampled member's facts, and again once it is
ten minutes old, with when it was measured; until it first is, the report says
it is being measured.

## Leaderboards

Engagement → **Leaderboards** (`/admin/engagement/boards`) lists every board —
what it ranks by, its period, how many members play its running period, its
awards and status. **Create leaderboard** in the top bar makes a draft and opens it.

A board's page edits, saved together from the top bar:

- **Leaderboard**: its name (the English; Translation Center has the others)
  and its status — Draft, Active (members are ranked and its periods close) or
  Archived (no longer ranked; its closed periods stay). **Personas**: each
  period starts full of Personas, scored from their Duel targets, and members
  push them down as they play; they leave once this many members play the
  period (50 for a new board; 0 never). It still changes once the board is
  switched on.
- **What it ranks**: a game or all games; game points summed, accuracy (a game's,
  once a member answered the least rounds set in the period) or XP; the period —
  a week from Monday, a month, two dates, or all time — in UTC days, the same
  for everyone; the countries (two letters each, empty for every country).
- **Awards at close**: places 1 to N given a medal (once, or each week or
  month) when a period closes.

Under them: the running period's standings, the Personas marked, and the
periods closed with their winners. Once a board is switched on, what its scores are made of stays:
**Duplicate** copies it into a new draft to change it.

## Titles

Engagement → **Titles** (`/admin/engagement/titles`) lists every title — what
unlocks it, kept or held by one at a time (and who holds it), how many hold it
and show it, its status. **Create title** in the top bar makes a draft.

A title's page: its **name** (24 characters at most: it sits by a nickname;
Translation Center offers its translations in versions), its **status**, what
**unlocks** it — a medal or a tier of one, a level, or a place on a leaderboard
when a period closes — and its **kind**: kept once unlocked, or held by one at a
time (only by a place), passing to the next winners. Once switched on, what
unlocks it and its kind stay. Members choose the title they show on My Guru
Journey.

## Names in other languages

Medal, level and collection names are translated in Translation Center. For a
name, **AI translate** offers three versions — close to the English, free, and
short and playful — the first in the field and the others under it: one click
puts one in the field, and nothing is saved until **Save**. Terms in the
glossary (Localization → **Glossary**) keep their set form in every
suggestion. A tiered medal's description can give a form for each number,
separated by `|`, each with `{count}`: `Cast {count} vote|Cast {count} votes`.

## Streaks

Engagement → **Streaks** (`/admin/engagement/streaks`) sets what makes a
member's day count for their streak, the freezes, and the evening reminder,
saved together from the top bar. A change applies from now on: days already
counted stay.

- **An active day**: votes and rating answers, comments and replies, posts,
  games played to the result, duels played to the end — and **Only opening the
  site**, off by default: it keeps a streak without taking part. At least one
  has to be on.
- **Freezes**: a freeze keeps a streak over a missed day, used by itself when
  the member comes back. **Free each week** is given every Monday, up to **Most
  a member holds**; **One more for every week in a row** gives one each time a
  streak reaches another 7 days.
- **Reminder**: once in the evening, at the hour chosen, in the member's own
  time, to a member whose streak ends at midnight unless they act today —
  nothing counted yesterday or today would leave too few freezes — in the
  bell, while Engagement is on the site.
- **Milestones**: the Loyalty medals a streak earns, with how many members have
  each. Open one to change it.

The header shows how many members are on a streak now, the longest current
streak and the freezes used in the last 7 days.

## Condition editor

Medals — and later quests and challenges — say who earns them with a
**condition**, built in the condition editor, on a medal's Condition tab.

- **The condition in words** heads the editor and follows every change:
  “Comment kept after moderation (48 h): count at least 25, all time.” Until
  every row is complete it says “Not complete yet”, and the row says what to
  change.
- **A row** is a signal, how it is counted, a comparison and a threshold, and a
  period. Pick the signal first: the ways to count and the details to narrow by
  follow it, and the line under the row says what one fact of it is. A signal
  not recorded yet can be chosen, and counts nothing until the site records it.
  - **Whether there is one at all** has no threshold: at least once.
  - **Accuracy** is a share of the answers that came out right, judged only on
    at least the number of answers the row names (20 to start with).
  - **In one play** (games and duels) counts within a single play, the play that
    decides the row counting.
  - **Periods** are the member's own days: all time, today, this week from
    Monday, this month, the last N days, the first N days after sign-up, or
    between two dates.
  - **+ Detail** narrows a row to a category, a game, a kind of round, how a
    round came out, the days away a return counts, or a collection of medals.
- **All or Any** appears with two rows or more of what must be true.
- **Exclude members who…** adds a row of what must not be true. A member a row
  like this cannot be judged for yet — accuracy on too few answers — is left
  out too.
- A condition has 1 to 10 rows, at least one of them of what must be true.
- **For a medal in tiers**, the first row's threshold is each tier's own, set
  with the tiers, so that row counts a way a threshold can climb — never
  whether there is one at all.

Under the rows, **Matches about N members now** estimates how many members meet
the condition, reading every member's days as UTC days — one member's today
may be a day off. A chart shows how the first row's values spread among the
members who have any, to choose a threshold by. Both are recounted at most once
a minute.

## A member's day

Streaks, daily limits and "today" are counted in each member's own time zone,
the one their browser names. Until a browser has named one, the member's days
are counted in the usual zone of their country, then in UTC. Analytics keeps
counting its own days in UTC; Engagement does not change them.
