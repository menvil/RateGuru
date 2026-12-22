# Comment Lifecycle

The contract: **removing one comment must never destroy or silently hide
other users' surviving replies.** Two distinct removal operations exist and
stay distinguishable in storage, behavior, UI and audit semantics:

| | Author delete | Moderation hide |
| --- | --- | --- |
| Who | comment owner only (`CommentPolicy::delete`) | moderator/admin |
| Storage | SoftDeletes (`deleted_at`) | `status = Hidden`, `deleted_at` stays null |
| Reversible | never | yes, via `RestoreCommentAction` |
| Moderation log | none — not a moderation act | HideComment / RestoreComment logs |
| Body retained | internally at least the author-retention window (21 days = earliest cleanup eligibility; structural anchors, open reports and retained/hidden parent posts keep it longer) | in DB for moderation/audit |

There is deliberately **no admin delete**: moderation acts through
hide/restore (plus the Admin-only Finalize removal), and the Filament
comments table exposes no delete or purge action. Physical cleanup exists
since PR-G but only through the sanctioned retention path — see
"Physical cleanup (PR-G)" below; PR-C FKs still refuse any other physical
deletion of referenced comments.

## Structural tombstones

A removed comment is publicly absent — unless it anchors surviving public
replies, in which case the root renders as a neutral **structural
tombstone** that preserves the thread:

- author-deleted parent → `[comment deleted]` (`ui.comments.tombstone_deleted`)
- moderator-hidden parent → `[comment removed by moderator]` (`ui.comments.tombstone_hidden`)

A tombstone exposes nothing: no body, author identity, avatar, profile
link, votes, and no report/reply/delete/hide/vote actions — enforced both
in `CommentItem` (flags forced off) and in the backend (`canReceiveVotes()`
/ `canReceiveReports()` are trashed-aware; `AddCommentAction`,
`VoteCommentAction` and `ReportContentAction` revalidate the comment under
lock; `ReportModal` resolves only Visible comments; `CommentPolicy` refuses
hide/restore on trashed rows).

Replies are one level deep (unchanged product rule), so replies never need
their own tombstones: a removed leaf simply disappears.

A Persona's comment from an approved Content Studio plan is written through
the same `AddCommentAction`, every check and lock as for a member — hidden or
deleted targets refuse it the same way — with one trusted addition only
Content Studio's executor passes: the comment's planned date as its
`created_at` and `updated_at` ([studio-plans.md](studio-plans.md), "Running a
plan"). `CannotCommentException` names why a comment was refused
(`isRateLimited()`, `isPostUnavailable()`, `isReplyTargetUnavailable()`, …)
and, for the commenting limit, when the next is allowed; a member sees the
same message as before.

## Queries and counts

`CommentListQuery` distinguishes two numbers:

- **`countVisible`** — the public comment count (`posts.comments_count`):
  visible, non-author-deleted comments. A structural tombstone is *not* a
  comment here: deleted parent + 2 live replies ⇒ count 2.
- **`countRenderableTopLevel`** — what the thread view paginates: visible
  roots **plus** structural tombstone roots with at least one surviving
  public reply. Deleted parent + 1 live reply ⇒ 1 renderable root.

The root query uses `withTrashed()` for exactly this one purpose; replies
are read through the normal SoftDeletes scope plus a Visible filter, so
hidden/deleted replies never load, and are never counted in a thread's
`visible_replies_count` — what its "Show more replies" is worked out from
(`docs/architecture/performance.md`, "Replies on demand"). Sorting is unchanged:
tombstone roots keep their stored counters and thread position (`top`/`hot`
still order by the root's own vote counters — no reply-aggregate ranking).
While language ranking is on, the roots in the viewer's language and the
viewer's own come first, each group in that order; a comment's language is
written with it and corrected by OpenAI's check later
([language-ranking.md](language-ranking.md)).

## Race matrix (all row-locked)

- **Hide, then author delete** — allowed; author deletion is the final
  public state and `RestoreCommentAction` can never resurrect it (policy
  and in-transaction re-read both refuse trashed rows).
- **Author delete, then hide** — silent no-op: the locked re-read inside
  `HideCommentAction` sees no live target; no moderation state or log.
- **Delete racing reply creation** — `AddCommentAction` re-reads the parent
  under `lockForUpdate()` and revalidates same-post/top-level/Visible/not
  deleted immediately before insert; the losing side gets the existing
  reply-target-unavailable error.
- **Hide/delete racing a vote or report** — `VoteCommentAction` and
  `ReportContentAction` lock Actor -> parent Post -> Comment and
  revalidate everything on the authoritative rows immediately before the
  write, so a stale Visible instance cannot land a vote or report on a
  freshly tombstoned row. A Visible comment alone is not enough: the
  parent post must itself be a live public surface — comments beneath an
  author-deleted or Hidden post accept no new votes, reports or author
  deletion (moderation hide/restore/finalize keep working under any
  parent state; existing reports remain evidence per the moderation
  retention contract).
- **Double delete** — idempotent: no error, no double counter decrement.
- **Double hide** — pre-existing idempotency retained: single log.

## Account deletion is NOT comment deletion

PR-B regression, pinned by tests: a Deleted User's live comment keeps its
body and renders under the "Deleted user" author label. Only the author
identity is tombstoned — never the comment. Conversely a deleted comment
by a living user hides content but not identity elsewhere.

The one exception is the removal of an account that never confirmed its
address ([user-lifecycle.md](user-lifecycle.md), "Unconfirmed accounts"):
its comments are deleted, leaves first, and one that other people answered
stays as the `[comment deleted]` tombstone with its text emptied, so their
replies keep their place.

## Admin table

Author-deleted rows stay reviewable (withTrashed) as audit history, labeled
via a derived state column (Visible / Hidden by moderation / Deleted by
author) with an "Author deleted" filter — and expose no actions at all.

## Physical cleanup (PR-G)

Standalone comment cleanup is resolved
([moderation-content-lifecycle.md](moderation-content-lifecycle.md)):
purely author-deleted leaves purge after `content_lifecycle.comments.author_delete_retention_days`
(21) via the daily `comments:purge-deleted`; structural roots with
any child row are retained (`StructuralAnchor`); a comment author-deleted
while still Hidden is moderation evidence and never enters ordinary
cleanup (Admin may finalize it into moderation retention); comment cleanup
pauses entirely while the parent post is author-retained (PR-E restore
recovers the exact graph) or moderation-hidden. Whole-graph removal
remains the post purge boundary (`PostGraphDeletionService`), and the
comment leaf boundary is `CommentPhysicalDeletionService`.
