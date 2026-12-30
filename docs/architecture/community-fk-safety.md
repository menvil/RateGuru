# Community FK Safety

The database schema no longer encodes a hidden deletion policy: `ON DELETE
CASCADE` is reserved for true implementation-owned children, and every
community/history reference restricts instead. A low-level
`DELETE FROM users/posts/comments` is refused by the FK graph whenever
authored content, votes, reports or a reply subtree reference the target.

**The contract:**

> CASCADE is allowed only for implementation-owned children, never for
> authored / community / history data. Physical deletion of community
> models happens only inside explicit, sanctioned lifecycle services.

The sanctioned boundaries today: account anonymization
(`AnonymizeUserAccountAction` — never deletes the users row at all) and
three physical deletion services, each guarded by the forceDelete
allowlist test — `PostGraphDeletionService` (the only post
`forceDelete()`: whole-graph, bottom-up, strictly leaves-first through
the reply tree), `CommentPhysicalDeletionService` (the only standalone
comment `forceDelete()`: leaf + votes + processed reports) and
`MediaLifecycleService` (media rows after the media grace). The semantic
services — `PostRetentionPurgeService`, `ModerationContentPurgeService`,
`CommentRetentionPurgeService` — decide WHETHER a graph/leaf may be
deleted (retention, evidence holds, structural anchors); the physical
services only decide HOW to delete an already-approved target safely.

## FK deletion-policy matrix

| child table.column | references | before | now | reason |
| --- | --- | --- | --- | --- |
| posts.user_id | users | CASCADE | **RESTRICT** | authored content survives its author |
| comments.post_id | posts | CASCADE | **RESTRICT** | thread survives until explicit post purge |
| comments.user_id | users | CASCADE | **RESTRICT** | authored content survives its author |
| comments.parent_id | comments | CASCADE | **RESTRICT** | reply subtree must never vanish implicitly (PR-D) |
| post_votes.post_id | posts | CASCADE | **RESTRICT** | vote history / stable aggregates |
| post_votes.user_id | users | CASCADE | **RESTRICT** | votes survive account deletion (PR-B policy) |
| comment_votes.comment_id | comments | CASCADE | **RESTRICT** | explicit comment purge decides (PR-D) |
| comment_votes.user_id | users | CASCADE | **RESTRICT** | votes survive account deletion |
| rating_votes.post_id | posts | CASCADE | **RESTRICT** | rating history |
| rating_votes.user_id | users | CASCADE | **RESTRICT** | votes survive account deletion |
| rating_votes.rating_group_id | rating_groups | CASCADE | **RESTRICT** | config deletion must not erase history |
| rating_votes.(option,group) | rating_options | CASCADE | **RESTRICT** | same |
| post_rating_totals.post_id | posts | — | CASCADE | implementation-owned: the stored totals of a post's answers, derived from its rating votes. `PostGraphDeletionService` deletes them with the votes; the key cascades for a delete that knows nothing of them, as a release from before them after a rollback |
| post_rating_totals.rating_group_id / (option,group) | rating_groups / rating_options | — | CASCADE | implementation-owned, as above: an option counted on a post has votes and is archived, never deleted, so only an option without votes takes its (stale) totals with it. Indexed by `post_rating_totals_option_index` |
| post_author_answers.post_id | posts | CASCADE | **RESTRICT** | authored content of the post |
| post_author_answers.rating_group_id | rating_groups | CASCADE | **RESTRICT** | config deletion must not erase answers |
| post_author_answers.(option,group) | rating_options | CASCADE | **RESTRICT** | same |
| post_saves.post_id | posts | CASCADE | **RESTRICT** | explicit lifecycle decides |
| post_saves.user_id | users | CASCADE | **RESTRICT** | PR-B deletes saves explicitly |
| follows.follower_id / author_id | users | CASCADE | **RESTRICT** | PR-B deletes follows explicitly |
| reports.reporter_id | users | CASCADE | **RESTRICT** | moderation evidence survives |
| reports.resolved_by | users | SET NULL | **RESTRICT** | keep attribution (actor is a tombstone, never deleted) |
| moderation_logs.moderator_id | users | SET NULL | **RESTRICT** | keep attribution |
| media_assets.owner_user_id | users | SET NULL | **RESTRICT** | keep attribution |
| site_text_reviews.reviewed_by | users | — | **RESTRICT** | a site text's check keeps naming whoever made it (a tombstone once deleted) |
| site_text_suggestions.author_id / decided_by | users | — | **RESTRICT** | a suggestion keeps naming who made and who decided it, until it is deleted 12 months after it closed — unless Undo accept may still open it again |
| site_text_suggestions.superseded_by | site_text_suggestions | — | SET NULL | a suggestion closed when another was accepted points at it, so Undo accept opens it again |
| site_text_batches.created_by | users | — | **RESTRICT** | a batch keeps naming who made it |
| site_text_notes.updated_by | users | — | **RESTRICT** | a line's note keeps naming who wrote it |
| site_text_suggestions.batch_id | site_text_batches | — | **RESTRICT** | a change is taken out of its batch by clearing its batch_id; a batch is deleted only once nothing is left in it |
| post_tag.post_id / tag_id | posts / tags | CASCADE | CASCADE | pure pivot edge, implementation-owned |
| rating_options.rating_group_id | rating_groups | CASCADE | CASCADE | config owned by group; history protected one level down |
| media_variants.media_asset_id | media_assets | CASCADE | CASCADE | derived artifacts, implementation-owned |
| media_audit_issues.media_audit_run_id | media_audit_runs | CASCADE | CASCADE | diagnostics, implementation-owned |
| posts.category_id | categories | RESTRICT | RESTRICT | unchanged |
| posts.image_asset_id | media_assets | SET NULL | SET NULL | protective detach when media purge removes the asset |
| users.avatar_asset_id | media_assets | SET NULL | SET NULL | same |
| studio_plans.author_user_id / created_by_user_id | users | — | **RESTRICT** | a plan keeps its author and creator; accounts become tombstones |
| studio_plans.image_asset_id | media_assets | — | **RESTRICT** | only the media lifecycle removes an asset, never one a plan still holds |
| studio_plans.category_id | categories | — | SET NULL | an incomplete Draft may lose a deleted category; checked again on approval. An approved or running plan keeps it: `DeleteCategoryAction` refuses (`awaited_by_studio_plans`) |
| studio_plans.target_post_id | posts | — | SET NULL | protective detach: a boost never holds a post back from its purge; it is then refused by its checks or cancelled when it runs. That only a boost names a post is the actions' to keep (MariaDB refuses a CHECK on a column with a referential action). Indexed by `studio_plans_target_post_status_index` |
| studio_plan_discussion_nodes.reply_to_comment_id | comments | — | CASCADE | a boost's prepared reply to a comment purged has nothing to answer and goes with it, never turned into a comment on the post. Indexed by `studio_discussion_nodes_reply_to_comment_index` |
| game_round_options.post_id | posts | — | SET NULL | protective detach: a draft round never holds a post back from its purge; the round then asks for another post. A published version keeps its own copy of the reference in its snapshot |
| game_version_posts.post_id | posts | — | no FK | history only: which posts a published version showed, read to find versions a post leaving the site made unplayable |
| games / game_* `*_asset_id`, game_version_assets.media_asset_id | media_assets | — | **RESTRICT** | only the media lifecycle removes an asset, never one a game, round, profile or published version still holds (`MediaReferenceChecker`) |
| games / game_* user references (created_by, updated_by, published_by, started_by, attempts, assignments, events) | users | — | **RESTRICT** | accounts become tombstones and are never deleted |
| traffic_* user references (created_by, updated_by, connected_by, archived_by, actor, entered_by, uploaded_by, blocked_by, set_by), account_attributions.user_id, account_browsers.user_id | users | — | **RESTRICT** | accounts become tombstones; an unconfirmed account's purge deletes its attribution and browsers, the anonymisation of an account its browsers (`docs/architecture/user-lifecycle.md`) |
| traffic_conversions.attempt_id, account_attributions.credited_attempt_id | game_attempts | — | **RESTRICT** | the purge of an unconfirmed account lets these pointers go before it deletes the account's attempts |
| account_attributions.credited_visit_id / expired_visit_id | traffic_visits | — | SET NULL | protective detach: a visit past its retention leaves the account's attribution without it — keeping the source key and device copied from it (`credited_source_key`, `credited_device`) |
| account_attributions.credited_game_id | games | — | no FK | a copy, not a pointer: the game of the credited attempt, which Retention reads, set and let go with `credited_attempt_id`; games are archived, never deleted |
| user_activity_days.user_id | users | — | **RESTRICT** | accounts become tombstones; an unconfirmed account's purge deletes its activity days, `traffic:purge-expired` those older than 400 days (`docs/architecture/user-lifecycle.md`). Indexed by `user_activity_days_user_day_unique`, which it leads |
| game_traffic_periods.source_id / campaign_id | traffic_sources / traffic_campaigns | — | **RESTRICT** | a split for a source keeps naming what it was for: sources are never deleted and campaigns are archived. Indexed by `game_traffic_periods_source_index` and `game_traffic_periods_campaign_index` |
| traffic_segments.source_id | traffic_sources | — | **RESTRICT** | a segment is a slice of its source's traffic, and sources are never deleted; a deleted segment is only marked, for Undo. Indexed by `traffic_segments_source_index`; its creator and last editor (`traffic_segments_created_by_index`, `traffic_segments_updated_by_index`) restrict as every traffic_* user reference does |
| funnel_events.funnel_id | funnels | — | CASCADE | a line of a funnel's history says nothing without it. A funnel is only ever marked deleted, for Undo; it, its creator, its last editor and who made each change (`funnels_created_by_index`, `funnels_updated_by_index`, `funnel_events_actor_index`) restrict as every administrator's reference does |
| traffic_campaigns.goal_id | funnels | — | **RESTRICT** | the goal a campaign is judged by: a goal in use is archived, and a funnel is only ever marked deleted. Indexed by `traffic_campaigns_goal_index` |
| traffic_visit_goals.goal_id | funnels | — | **RESTRICT** | a goal with a price a visit brought, worth what the visit's own set of prices gives it: a funnel is only ever marked deleted. Indexed by `traffic_visit_goals_goal_index` |
| traffic_postback_rules.goal_id | funnels | — | **RESTRICT** | the goal a network is told of: a goal with a postback, on or off, is kept until that is removed, and a funnel is only ever marked deleted. Indexed by `traffic_postback_rules_goal_index` |
| traffic_postback_rules.campaign_id | traffic_campaigns | — | **RESTRICT** | the one campaign a goal's postback is for: campaigns are archived, never deleted. Indexed by `traffic_postback_rules_campaign_index` |
| traffic_conversions.goal_id | funnels | — | **RESTRICT** | the goal a click brought, told to its network or not; the log names it after the funnel is marked deleted too. Indexed by `traffic_conversions_goal_index` |
| tracking_links.game_id | games | — | **RESTRICT** | a link to a game keeps naming the game it leads to: games are archived, never deleted. Indexed by `tracking_links_game_index`; its creator and last editor (`tracking_links_created_by_index`, `tracking_links_updated_by_index`) restrict as every traffic_* user reference does |
| game_attempts.traffic_visit_id, game_attempts.onward_post_id | traffic_visits / posts | — | no FK | pointers only: a visit is purged on its own schedule, a post by its own deletion rules |
| traffic_visit_posts.post_id | posts | — | no FK | history only: the posts a visit opened, shared, voted on or commented on, kept 90 days (`traffic:purge-expired`); a post leaves by its own deletion rules |
| traffic_* children (api connection, postback rules, campaign stages, events and prices, visit details, the posts of a visit, the goals it brought, the stays kept beside a paid click, conversions, postbacks and their attempts, chances, spend days of an import) | their traffic parent | — | CASCADE | implementation-owned rows that mean nothing without their parent |
| content_language_checks.post_id / comment_id | posts / comments | — | CASCADE | implementation-owned rows: the check of a text's language means nothing without the text and goes with the post or comment it checked, whichever service deletes it. Indexed by `content_language_checks_post_unique` and `content_language_checks_comment_unique` |
| waiting_votes.user_id | users | — | **RESTRICT** | an unconfirmed account's votes waiting for it: its purge and the anonymisation of an account delete them; indexed by `waiting_votes_user_index` (`docs/architecture/guest-votes.md`) |
| waiting_votes.post_id / rating_group_id / rating_option_id | posts / rating_groups / rating_options | — | no FK | pointers only: a vote for a post or an option gone is let go when the votes count, and every waiting vote is deleted within days (`votes:purge-waiting`) |
| sessions.user_id | — | no FK | no FK | framework table, cleaned explicitly by PR-B |
| notifications.notifiable | — | morph, no FK | morph, no FK | cleaned explicitly by PR-B |

Composite FKs on `rating_votes`/`post_author_answers` additionally pin the
chosen option to its group; both restrict so configuration cannot be
deleted out from under recorded history — archive rating groups/options
instead of deleting them once votes exist.

## Why the SQLite/MariaDB branches changed too

Several older migrations drop and re-create FKs inside driver-specific
branches: the MariaDB down-paths of `add_indexes_to_posts_table`,
`add_unique_index_to_post_votes_table`, `add_indices_to_post_saves_table`
and `add_unique_user_reportable_index_to_reports_table`, plus the raw-SQL
SQLite `rebuild_comment_votes_type_constraint`. Those re-creations now use
the same RESTRICT policy so a rollback/re-run can never silently
reintroduce a cascade.

## STAGING RESET REQUIRED

The FK policy was changed **in the original create-migrations** (this
project is staging-only, no production data): editing an already-executed
migration does not alter an existing staging database. After merging,
recreate staging:

```shell
php artisan migrate:fresh --seed --force
```

**The automatic deploy will not do this for you.** The deploy pipeline runs
a plain `php artisan migrate --force` (infrastructure/scripts/deploy),
which re-runs nothing that already executed — until the manual reset above
is performed, an existing staging database keeps the old cascading FKs.

Verified clean on PostgreSQL, MariaDB and SQLite.

## Tests

`tests/Feature/Database/CommunityFkSafetyTest.php` — DB-level integration
suite (runs on all three engines): hard-deleting a user with posts /
comments / votes / reports / follows / saves is rejected and the graph
survives; hard-deleting a post with any community child is rejected;
hard-deleting a parent comment or a voted comment is rejected; deleting
rating config referenced by history is rejected; the deliberate cascades
(pivot, options-of-unused-group, media variants) and protective SET NULLs
still work; a user nothing references remains deletable by deliberate
maintenance SQL; and `forceDelete()` stays confined to sanctioned purge
services. PR-B's rich anonymization scenario is unchanged and keeps
passing against the new constraints.

## Physical deletion boundaries (PR-G)

RESTRICT FKs stay untouched. Physical deletion happens only through the
sanctioned boundaries — `PostGraphDeletionService` (whole post graph,
used by both author retention and finalized moderation purges),
`CommentPhysicalDeletionService` (standalone leaf comments) and
`MediaLifecycleService` (media rows) — enforced by the forceDelete
allowlist test. FKs are never weakened to simplify cleanup.
