# Configurable Voting

Phase 44 replaces hardcoded public voting choices with database-backed rating groups, options, and votes.

## Data model

### `rating_groups`

Each row defines one independently configurable voting question.

Important fields:

- `key`: stable integration key such as `type` or `attribute`.
- `label` and `description`: admin-managed display copy.
- `same_in_every_language`: its own options are letters or numbers, so Translation Center asks for none of their labels.
- `is_active`: controls public availability.
- `sort_order`: controls group ordering.

The database enforces a unique key. Every active group has from 2 to 15 active options (`RatingGroup::FEWEST_OPTIONS`, `MOST_OPTIONS`); a group sets no range of its own.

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

## Regional scales

A question may show visitors from some countries answers of their own: a regional scale (`rating_scales`, `RatingScale`), such as cup sizes in US letters or distances in feet. A scale's options are stored in `rating_options` next to the question's own options. Each has a `rating_scale_id` and covers a stretch of the question's own options, from `range_from` to `range_to`. The question's own options, in their order, form a line from 0 to their count, so 2.8 is 80% of the way into the third option.

- **A vote stores the option pressed.** `rating_votes` and `post_rating_totals` point at that one option, whichever scale it belongs to. No vote is ever rewritten or moved to another scale.
- **Every view is computed when it is drawn.** `RatingScaleLine` shares a vote among the options of the scale it is shown in, by how much of the vote's stretch each option covers.
  - Example: Europe's "E" covers 6.67–8.33. In the question's own options it counts as 0.2 of the seventh, 0.6 of the eighth and 0.2 of the ninth. In its own scale it counts as one whole vote for E.
  - Whole numbers come from the largest remainder method, so a view's counts add up to its votes. Percentages come from the exact shares.
  - A single vote reads as the options that get at least a fifth of it ("≈ D or E").
- **Which scale a visitor sees** (`ViewerRatingScales`) is the switched-on scale that includes their country. The country comes from the request's address, or else from the account's last-seen country. A visitor whose country is in no scale sees the question's own options. A country can be in at most one switched-on scale of a question.
- **Changing a scale** (`SaveRatingScaleAction`) never rewrites votes; it changes only where options lie.
  - If the set of options stays the same, moving a bound moves the votes cast for those options. This corrects what an answer means.
  - If options are added or removed, an option with votes whose stretch moves is archived together with its old stretch. A new option with the same words and translations takes its place. The old votes stay where they were cast and are shared among the options that now cover that stretch.
  - A removed option with votes is archived; one without votes is deleted.
  - A scale that is turned off cannot be changed.
- **Turning a scale off or deleting it** (`SwitchRatingScaleAction`, `DeleteRatingScaleAction`).
  - When a scale is off, nobody sees its buttons and its countries are free for other scales. Its votes still count, by the stretches its options had.
  - It can be switched on again while its countries are still free.
  - A scale is never deleted if any option it has ever had has a vote or an author answer.
- **The question's own options can only be renamed while it has a scale**, switched on or off. They define the line, so adding, removing, switching off or reordering one would move every stretch.
- **`RatingGroup::options()` returns only the question's own options.** `allOptions()` adds the options of its scales, and `RatingScale::options()` returns one scale's options, archived ones included. A vote can go to any option that currently takes votes: one of the question's own, or one in a switched-on scale.
- **Translations.** A regional option is translated in Translation Center, listed under its scale, while visitors can see it. Options marked `same_in_every_language` (letters or numbers) need no translation, whether they belong to the question itself or to a scale.
- **On the site.** Every place that draws a question shows the visitor's scale and reads every answer into it: the feed's cards (`RatingVotingStateLoader`), the post page and panel (`RatingVoting`), the upload form's author answer and the answers the site takes (`AnswersRatingQuestions`, `CreatePostAction`).
  - A question with a scale says whose sizes it shows, "Sizes and units: Germany · Change". Change opens the Sizes and units dialog (`SizesAndUnits`).
  - A visitor whose own answer was given in another scale sees no button picked, and "Your answer ≈ D or E" under the results.
  - The feed's filter by an author's answer finds answers given in any scale that give the option picked at least a fifth (`RatingScaleLine::READING_SHARE`).
- **Sizes and units** (`ScaleCountryPreference`) is Automatically or any country, chosen in the dialog or in the settings page's card.
  - It is kept in the `rg_scale_country` cookie and, for a member, in `users.scale_country`, as the content mode is.
  - Signing in brings the account's choice to the browser, or the browser's choice to an account without one (`SyncScaleCountryOnSignIn`).
- **Applying a project preset** archives the questions' own options and turns every scale off. The scales keep their options, so their votes still count.
  - A question whose answers the preset replaces loses the scales nobody answered in, since their stretches lie over the old answers.
  - If anyone answered in such a scale, the preset is refused, even when forced. Otherwise those answers would be read as the preset's.
- **A guest's taste match** (`WaitingVotesQuery::tasteMatch()`) reads each question's answers in the scale of the option the guest chose.

## Runtime configuration

`RatingConfigurationManager` returns the active groups and their active options in configured sort order. Each group also comes with every regional scale and every option that scale has ever had. The manager checks that each active group has from 2 to 15 active options.

`RatingVoteDistribution` returns each option's count and percentage for a post and group, from the stored totals. Votes cast in a regional scale are shared among the question's own options. Groups with no votes return zero counts and percentages.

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
- change group labels, descriptions, state, and sort order;
- create and edit options;
- change option labels, descriptions, state, and sort order;
- see option and vote counts;
- archive options while retaining vote history;
- delete only unvoted options, while the group keeps the 2 active options it needs.

The admin UI keeps an active group's own options from 2 to 15 through group validation and prospective active-option checks. A regional scale has 2 to 15 options of its own.

### Regional scales in the admin

A question's page has a **Regional scales** card (`RatingScalesEditor`).

- **The table** lists every scale with its countries, number of options, votes, translation status and whether it is on. A last row, "Everyone else", stands for the question's own options.
- **The drawer** adds or edits a scale. It sets the name, the countries (a country already in another switched-on scale says which one), the number of options and their labels, and "Same in every language".
  - The bounds sit on a ruler over the question's own options. Each handle moves by a tenth of an option, dragged or with the arrow keys.
  - Each option shows the stretch it covers and how one vote for it is shared among the question's own options.
  - When the scale has votes and keeps the same options, the drawer shows before Save how those votes would move.
  - A scale someone answered in can be turned off but not removed.
- **The scale map** shows every switched-on scale over the same line. Picking an option shows how one vote for it counts in every other scale.
- **Results** show the question's votes over every post, read in any switched-on scale: exact shares, the whole numbers the site shows, and each option's share.
- **Locked own options.** While the question has a scale, its own options can only be renamed: the page refuses to add, remove, switch or reorder them, and says why.

## Deletion and archive rules

`DeleteRatingOptionAction` blocks physical deletion when votes exist. This prevents the option foreign key from cascading away historical votes.

`ArchiveRatingOptionAction` sets `is_active` to false and records `archived_at`. Archiving and deleting an active option are both blocked when the change would leave the group fewer than 2 active options.

Never reuse an archived option ID for a different meaning. Create a new option instead.
