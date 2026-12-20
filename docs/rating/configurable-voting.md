# Configurable Voting

Phase 44 replaces hardcoded public voting choices with database-backed rating groups, options, and votes.

## Data model

### `rating_groups`

Each row defines one independently configurable voting question.

Important fields:

- `key`: stable integration key such as `type` or `attribute`.
- `label` and `description`: admin-managed display copy.
- `min_options` and `max_options`: allowed active option range.
- `is_active`: controls public availability.
- `sort_order`: controls group ordering.

The database enforces a unique key and `min_options <= max_options`.

### `rating_options`

Each row belongs to a rating group.

Important fields:

- `key`: stable key unique within its group.
- `label` and `description`: admin-managed display copy.
- `is_active`: controls whether the option can receive new votes.
- `sort_order`: controls option ordering.
- `archived_at`: records explicit archival without losing identity.

Votes point to an option ID, never to its label. Labels and ordering can therefore change without rewriting vote history.

### `rating_votes`

Each row stores a user's selected option for a post and group.

The unique constraint on `user_id`, `post_id`, and `rating_group_id` enforces one vote per user, post, and group. Selecting another option in the same group replaces the existing row through `VoteRatingOptionAction`.

The action also verifies that:

- the user may vote;
- the post is public and voteable;
- the user is not voting on their own post;
- the group and option are active;
- the option belongs to the selected group.

### `post_rating_totals`

Each row stores how many answers one option of a group has on one post: the post's `rating_votes` counted (`PostRatingTotal`). It is keyed by `post_id`, `rating_group_id` and `rating_option_id`, so the key serves a page's posts read at once (`post_id IN (…)`). An option nobody chose has no row. Unlike `rating_votes`' keys, its foreign keys cascade: the rows are derived, and go with the post or option they count (see "Stored totals" below).

## Stored totals

The cards never count the votes: a page of the feed would otherwise read every vote of its posts, and that grows with the votes. They read `post_rating_totals` instead, and the totals are kept exact rather than added to:

- **Written again, never incremented.** `RefreshPostRatingTotalsAction` deletes the rows of a post and group, or of whole posts, and inserts the votes counted into them with one `INSERT … SELECT` (`RatingVoteCountsQuery::counted()`). A total is always the votes as they are, so it cannot drift from them.
- **In the write's transaction, under the post's lock.** Every write of an answer locks the post's row before it writes (`docs/architecture/user-lifecycle.md`, "Lock ordering and stale actors"), so no other answer to the post comes between the count and the rows written:
  - `VoteRatingOptionAction` — a member's answer, a changed one, an answer that waited for the account (`answerUnlessAnswered`, `docs/architecture/guest-votes.md`) and a Content Studio Persona's: the post and group answered, when the answer changed;
  - `PurgeUnconfirmedAccountAction` — every post the account answered, counted again without its answers; it locks those posts with the others it touched, in one pass in ascending id;
  - `PostGraphDeletionService` — a post's totals go with its rating votes.
- **Factories and seeders** write them as the site does: `RatingVoteFactory` after each vote, the demo seeders after their bulk writes.

Votes are never written anywhere else; a new place that writes them writes the totals again in the same transaction.

**Readers.** `RatingVoteCountsQuery::forPostsAndGroups()` reads a page's totals in one query, for the feed, profiles and saved posts (`RatingVotingStateLoader`) and for a guest's taste match (`WaitingVotesQuery`); `RatingVoteDistribution` reads one group's options with their totals beside them, for the post page and the drawer. A member's own answers are still read from `rating_votes`: theirs, never a count. The admin's vote counts of a group and its options over every post (Rating groups) count the votes themselves: rarely read, and the same answer the deletion rules ask.

**Filled and checked.** A data migration filled the totals with the answers given before they were kept, a thousand posts at a time. `php artisan ratings:rebuild-totals` counts every post's answers again and writes again the totals that differ, each post asked again under its lock; `--check` only lists the posts that differ and fails, writing nothing; `--post-id=` takes one post. It runs every hour, at ten past, and logs a warning when it finds a difference: none is expected but the answers a release from before the totals took — the one still serving while a deploy filled them, or one rolled back to — which it puts right within the hour. The totals' foreign keys cascade for the same release: it deletes a post's votes and then the post, knowing nothing of this table.

## Runtime configuration

`RatingConfigurationManager` returns active groups and active options in configured sort order. It validates that each active group has between its configured minimum and maximum number of active options.

`RatingVoteDistribution` returns each option's count and percentage for a post and group, from the stored totals. Zero-vote groups return zero counts and percentages.

## Public components

`RatingVoting` is the generic Livewire component. It receives a post and `groupKey`, renders configured options, records votes through `VoteRatingOptionAction`, and displays the selected option and distribution. The post page and the post panel render one instance per group.

Public post cards load all active groups in configured order and draw each with the same options (`x-voting.rating-options`), without a component of their own: an answer goes to their list's one voting (`CardVoting`), which records it as `RatingVoting` does (`AnswersRatingQuestions`) and draws the question anew (docs/architecture/performance.md, "One voting per list"). The feed, profile and saved-post pages preload distributions in bulk. No group key is hardcoded in the card, so a newly activated group appears without a new Livewire wrapper or Blade branch.

## Default configuration

`DefaultRatingConfigurationSeeder` creates idempotent defaults:

- Type: `type_a`, `type_b`.
- Attribute: `attribute_a`, `attribute_b`, `attribute_c`.

These are rating groups and their answer options. They are independent from the
optional standalone category assigned to a post and from the post's many tags.

The author's category selection is optional and is stored independently from tags and rating votes. Tags are also optional and may contain multiple values.

## Admin management

The Filament Rating Groups resource is admin-only. Moderators and regular users cannot change global voting configuration.

Admins can:

- create and edit groups;
- change group labels, descriptions, ranges, state, and sort order;
- create and edit options;
- change option labels, descriptions, state, and sort order;
- see option and vote counts;
- archive options while retaining vote history;
- delete only unvoted options when the minimum active count remains satisfied.

The admin UI enforces 2-10 options through group validation and prospective active-option checks.

## Deletion and archive rules

`DeleteRatingOptionAction` blocks physical deletion when votes exist. This prevents the option foreign key from cascading away historical votes.

`ArchiveRatingOptionAction` sets `is_active` to false and records `archived_at`. Archiving and deleting an active option are both blocked when the change would reduce the group below `min_options`.

Never reuse an archived option ID for a different meaning. Create a new option instead.
