# Engagement — operator guide

Engagement is the admin section for what brings members back: XP and levels,
medals, streaks, quests, leaderboards, titles and challenges. It is for active
administrators (`manage-engagement`). Its screens are added one at a time; a
navigation item appears only once its screen works.

How it works underneath is in `docs/architecture/engagement.md`. In short,
every rule reads one journal of facts — "voted on a post", "game completed",
"duel won" — and never looks at votes or games directly.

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
