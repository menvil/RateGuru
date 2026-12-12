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
  reference, up to 40 characters; other languages come with Translation
  Center's levels section, which is not there yet. A member's
  level is looked at again the next time they get XP, and a level once reached
  stays: moving a level higher never takes it away from anyone.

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

## A member's day

Streaks, daily limits and "today" are counted in each member's own time zone,
the one their browser names. Until a browser has named one, the member's days
are counted in the usual zone of their country, then in UTC. Analytics keeps
counting its own days in UTC; Engagement does not change them.
