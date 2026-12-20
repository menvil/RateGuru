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

## Runtime configuration

`RatingConfigurationManager` returns active groups and active options in configured sort order. It validates that each active group has between its configured minimum and maximum number of active options.

`RatingVoteDistribution` uses aggregate queries to return each option's count and percentage for a post and group. Zero-vote groups return zero counts and percentages.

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
