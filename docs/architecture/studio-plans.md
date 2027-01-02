# Content Studio publication plans

A publication plan (`StudioPlan`, table `studio_plans`) is one future post,
prepared in Content Studio and published as a Persona once it is approved. It
is not a post: until then nothing of it is on the site, no `posts` row exists
for it, and it is not a queued job or a blob of JSON either — it is an ordinary
row in the main database, so the usual backups and restores carry it. The
decisions behind it are recorded in `docs/architecture/content-studio-phase-0.md`
(D7, E2, E10).

## What a plan holds

| Column | Contract |
| --- | --- |
| `status` | `StudioPlanStatus`, `draft` by default |
| `kind` | `StudioPlanKind`: `publication` (default, a post of its own) or `boost` (comments for a post already published — see "Comments for a published post") |
| `target_post_id` | a boost's post; none for a publication; set to null when that post is purged |
| `author_user_id` | the Persona the post is to be published as; nullable, restricted |
| `created_by_user_id` | the administrator who made the plan; restricted |
| `approved_by_user_id`, `approved_at` | who approved it and when, in UTC; nullable, written only by its approval; the account restricted |
| `image_asset_id` | the photo, video or animated GIF, a `post_image` MediaAsset; nullable, restricted |
| `title`, `description`, `source_url` | the post's texts, each nullable |
| `category_id` | nullable; set to null if the category itself is deleted — a Draft's only: an approved or running plan's category cannot be deleted |
| `tag_ids`, `author_answer_option_ids` | JSON lists of ids: whole numbers, once each, ascending |
| `publication_mode` | `StudioPlanPublicationMode`: `now` (default) or `at_date` |
| `publish_at` | the date for `at_date`, past or future; none for `now` |
| `language` | the post's language, a site locale code; the project's default until given another |
| `lock_version` | starts at 1 and rises with every save |

The `language` column is the post's language, a site locale code — the
project's default (`config('locales.default')`) for every plan until it is
given another: its titles, its description and its comments are written in
it, and its author, commenters and prepared voters are drawn from its
cohort in tiers — the Personas whose own, first-listed language it is, then
those that write it besides — and from the others only once the cohort is
exhausted (`docs/architecture/studio-personas.md`, "How a Persona is
used"). The photo's analysis and the title and description options
written with it are kept beside the plan, each in a table of its own (see
"Photo analysis" and "Post text suggestions" below), never in a column of the
plan, and so are the discussion
it prepares (see "The discussion" below), the votes it prepares (see "The
votes" below) and the actions approval writes (see "Approval" below). The post a plan becomes is its
`create_post` action's result (`result_type`, `result_id`), not a column of the
plan.

## Statuses

`Draft` → `Approved` → `Running` → `Completed`, or `Cancelled`. A plan is made,
edited and deleted only as a Draft; approval moves it on to Approved, after
which no editor's write — a save, a photo, a deletion — touches it. Its first
action claimed, it is Running; once none of its actions is left to run or to
decide, it is Completed when its post was published and Cancelled when it never
will be (see "Running a plan" below). A held or failed action keeps it Running,
waiting for an administrator, who may also stop what is left of an Approved or
Running plan in the Action queue — settling it the same way (see "The Action
queue" below).

## A Draft may be incomplete

A Draft is saved as incomplete as the editor leaves it — no author, photo,
title, category or date at all. Whatever it does hold is checked by
`StudioPlanValidationRules`, keyed as the editor's fields, against the bounds
the post it becomes keeps (`PostContentRules`, which the public upload form
uses too): a title of 3 to 120 characters, a description of up to 2,000, a
full web address of up to 2,048, up to 10 tags, at most one author answer per
rating group, a date a post's timestamps can hold on every database. Whatever
it names exists: the author is a Persona that is not deleted, and the
category, tags and rating options are there. Whether they are still active,
and the plan complete, is asked when it is approved.

The author is a Persona and nothing else — never a member, a moderator, an
administrator or a deleted account. A Limited, Banned or Shadowbanned Persona
may still be a Draft's author: saving a Draft publishes nothing, and whether
the author can publish is asked on approval. A Draft keeps its author through
a sanction or a deletion of the account; such a Draft is saved again only once
its author is changed or cleared.

## Writes

Only an active administrator writes plans (`manage-studio-plans`,
`StudioPlanPolicy`) — a gate of its own, apart from `manage-personas`. Every
write goes through one of the actions in `app/Actions/Studio` and nothing else:

| Action | Does |
| --- | --- |
| `CreateStudioPlanAction` | a new Draft at version 1, its creator the administrator |
| `UpdateStudioPlanAction` | replaces what `StudioPlanData` holds; never the photo, and no date its discussion or votes would run past (see "The discussion" and "The votes") |
| `SetStudioPlanLanguageAction` | saves a publication's language alone, the moment it is chosen on the Post step (see "The editor") |
| `SetStudioPlanImageAction` | uploads or replaces the photo |
| `SetStudioPlanVideoAction` | gives the Draft a video or animated GIF, uploaded or by link, through the media queue a member's video takes (see `docs/architecture/media.md`) |
| `RemoveStudioPlanImageAction` | takes the photo off |
| `DeleteStudioPlanDraftAction` | deletes the Draft's row outright, its discussion and votes with it |
| `SaveStudioDiscussionTreeAction` | saves the Draft's whole discussion (see "The discussion") |
| `SaveStudioVotesAction` | saves every vote the Draft prepares (see "The votes") |
| `RequestStudioDiscussionGenerationAction` | asks for a discussion, or a part of it, to be written (see "Discussion generation") |
| `EndOutdatedStudioThreadsAction` | ends the generations on their way in another language, or from another analysis, than the Draft has now |
| `ApplyStudioDiscussionGenerationAction` | takes a generation's proposal into the Draft's discussion |
| `ApproveStudioPlanAction` | approves a complete Draft and writes the action that will publish it |
| `ExecuteStudioAction` | runs one sent action — today the post — once (see "Running a plan") |
| `DispatchDueStudioActionsAction` | sends the actions that are due, and again those lost |

`StudioPlanData` holds what an editor may set and nothing more: the author,
texts, language, category, tags, author answers, mode and date. The language is
one the site is installed with (`StudioPlanValidationRules::languages()`,
`config/locales.php`), and the project's default for a draft that names none
(`StudioLanguage::default()`, which is `LocaleManager::default()`). The status, the creator,
the photo and the version are the server's to write; the model leaves them out
of mass assignment too.

Each action asks once on the caller's copy, then, in its transaction, locks
the `users` rows in ascending id order — the administrator's, and the chosen
author's — then the plan (`LocksStudioPlanDraft`), and asks everything again
on the locked rows: the administrator may still manage plans, the author is
still a Persona that is not deleted, and the plan is still there, still a
Draft, and still at the version the editor was drawn from. A save from an
older version is refused (`CannotManageStudioPlanException::isStale()`) rather
than written over a newer one; a plan deleted meanwhile is `isGone()`, which is
also what a second delete of the same plan says, releasing nothing again.

## Approval

Approving a plan is an administrator's trusted permission for its Persona to
publish it (`docs/architecture/content-studio-phase-0.md`, D3): the plan is
complete and current, and nothing about it changes any more. It is given on
the plan's Publication step, with Review and confirm, through
`ApproveStudioPlanAction` (see "The Publication step" below).

### The preflight

`StudioPlanApprovalPreflight::problems()` says whether a plan is ready to
publish and, when it is not, every reason why, each a stable
`StudioPlanApprovalProblem` code with the editor's field it is about, the
`StudioPlanApprovalRejection` it adds up to, and what to do. It only reads: no
row is written, no post made, no job sent, no rate limit spent, no paid service
called — the screen that offers an approval can ask it, and the approval asks it
again on the locked rows. A Draft's own rules (`StudioPlanValidationRules`) give
the bounds and whether what the plan names exists; on top of them:

| Field | A plan to approve has | Codes |
| --- | --- | --- |
| author | a Persona, not deleted, `Active`, able to create content | `author_missing`, `author_not_persona`, `author_deleted`, `author_restricted` |
| title | 3 to 120 characters | `title_missing`, `title_too_short`, `title_too_long` |
| description, source | within a post's bounds when there are any | `description_too_long`, `source_url_invalid` |
| photo | a `post_image`, `ready`, not deleted, no post's — counting a deleted post that may be restored. Its owner is the uploading administrator and is never compared with the author, and it is not copied or normalized again | `photo_missing`, `photo_deleted`, `photo_wrong_kind`, `photo_not_ready`, `photo_in_use` |
| category | none, or an active one | `category_inactive` |
| tags | tags that exist, each once, ten at most | `tag_missing`, `tag_repeated`, `too_many_tags` |
| author's answers | answers among the active options of the active rating questions as `RatingConfigurationManager` has them now, one per question | `answer_missing`, `answer_inactive`, `answer_group_repeated` |
| date | for `at_date`, a date from 1970 to 2038 — past or future alike; `now` needs none | `publish_at_missing`, `publish_at_out_of_range` |
| discussion | none, or one the executor can publish as it is: the discussion's own rules (`StudioDiscussionValidationRules::validated()`) — at most 40 comments, two levels, every reply under a comment of this plan and no earlier than it, texts of a comment's length, moments from the post to 30 days after it — every comment within the dates a post may carry (`fitsPostDates()`), and every Persona of it a Persona, not deleted, `Active` and able to comment (`canComment()`). A discussion written for an earlier title is an editor's warning, never a refusal | `discussion_too_large`, `discussion_shape_invalid`, `discussion_text_invalid`, `discussion_timing_invalid`, `discussion_date_out_of_range`, `discussion_persona_deleted`, `discussion_persona_not_persona`, `discussion_persona_restricted` |
| votes | none, or votes the executor can cast as they are (`StudioVoteValidationRules::readinessProblems()`, the codes of `readinessErrors()`): at most 1,000; each of its kind's own shape — up or down on the post or a comment, an option and no way for a rating question — a vote named by its id this plan's; its Persona a Persona, not deleted, `Active` and able to vote (`canVote()`); never on the post as its author, nor on a comment it writes; once per target; a comment voted on one of this plan's discussion — whose action the approval writes — and no later than the vote, or for a boost one already under its post the post still shows, never its voter's own, and — once the start is a date — no later than the vote; no vote before the post, more than 30 days after it, or past the dates a post may carry; an option an active one of an active rating question, its own; for a boost, its post's author as the target post's (`StudioPlan::postAuthorId()`), and no vote on the post or on a comment under it, nor answer to a question, by a Persona that already voted on it or answered that question on the site (`StudioBoostCastVotes`), nor by one another approved or running plan of the post still has waiting, held, sent or running on that same target (`StudioBoostCastVotes::scheduled()`) | `votes_too_many`, `vote_shape_invalid`, `vote_persona_deleted`, `vote_persona_not_persona`, `vote_persona_restricted`, `vote_own_content`, `vote_repeated`, `vote_direction_invalid`, `vote_comment_missing`, `vote_timing_invalid`, `vote_date_out_of_range`, `vote_option_unavailable`, `vote_already_cast`, `vote_already_scheduled` |

### Approving

`ApproveStudioPlanAction::handle($admin, $plan, $expectedLockVersion)` asks
`manage-studio-plans`, reads the author the plan names and the Personas its
discussion and its prepared votes name, and in one transaction locks the
administrator's, the author's and each of those Personas' `users` rows, each
once, in ascending id order — the order a sanction of any of them, and a save of
the votes, takes — then the plan. A plan found naming another author, or a
discussion or votes naming other Personas, once it is locked was changed
meanwhile and is refused as stale: no user is ever locked after the plan. On the
locked rows it asks again that the administrator may still manage plans, the
plan is still there, still a Draft and still at the version the administrator
saw, and that the preflight finds nothing — every Persona of the discussion
still able to comment, and every voter able to vote, included. Then, in that same transaction, the
plan becomes `Approved` with `approved_by_user_id`, `approved_at` and a new
version, and every action that publishes it is written. Either all of it is
written or none of it is.

A refusal writes nothing and throws `CannotApproveStudioPlanException` with one
`StudioPlanApprovalRejection` — `access_denied`, `plan_gone`, `not_draft`,
`stale_version`, or, from the preflight, `author_unavailable`, `incomplete_plan`,
`invalid_media`, `invalid_taxonomy`, `invalid_publication_date`, `target_unavailable` (a boost's post),
`invalid_discussion` or `invalid_votes` — and the
preflight's problems. An approved plan is no Draft, so a second approval, by
anyone, is `not_draft` and writes no second action. Two administrators
approving one Draft at once take turns on the Persona's row and then the
plan's; an approval racing a save, a new photo or a deletion of the Draft takes
turns on the plan's row, the later one refused; an approval racing a sanction
of the author, a Persona of the discussion or a voter takes turns on the
Persona's row — whichever is first, the approval never approves a Persona the
sanction has already reached; and an approval racing a save of the votes takes
turns on the plan's row, the later one refused, so it approves only the votes it
saw. A category
deactivated, an answer changed or a photo replaced before the approval is
found by it.

### The action it writes

`studio_plan_actions` (`StudioAction`) is Content Studio's business queue: one
row per scheduled domain write of an approved plan, kept in the main database
(`docs/architecture/content-studio-phase-0.md`, E2–E6). What approval writes is
worked out by one class, `StudioPlanSchedule`, from the plan as it is: the
approval writes exactly its set, and the Publication step's Action plan shows
exactly its set before anything is written — never a second reckoning that could
drift from the first. Approval writes the
plan's root action, `create_post` — its Persona as the actor, no parent, an
empty payload: the approved plan, which nothing writes any more, is what it
publishes — `pending`, untried (`attempts` 0); then the discussion's actions
under it: one `create_comment` for every comment of the prepared discussion, its parent the
`create_post`, and one `create_reply` for every reply, its parent the
`create_comment` of the comment it answers — the parent taken from the
discussion's own tree, never from a comment's text or order:

```text
create_post
├── create_comment (C1)
│   ├── create_reply (C2)
│   └── create_reply (C3)
└── create_comment (C4)
```

Each is its comment's Persona's, `pending`, untried, its payload what it
publishes as the plan held it when approved: `discussion_node_id` — the
prepared comment it publishes, which its votes' actions are found by — and the
trimmed `body`; nothing a screen sent.

Then one action for every prepared vote, by the vote's Persona, `pending` and
untried: `vote_post` and `vote_rating` under the `create_post`, and
`vote_comment` under the action of the comment or reply it is on — found by the
comment's id, never its text, its place or its time — so the tree grows:

```text
create_post
├── vote_post
├── vote_rating
├── create_comment (C1)
│   ├── vote_comment (C1)
│   └── create_reply (C2)
│       └── vote_comment (C2)
└── create_comment (C3)
    └── vote_comment (C3)
```

A vote's payload keeps only what was approved, never a post, a comment or a
user a run would act on — those the run takes from what the action it depends
on wrote, and from its actor:

| Action | Payload |
| --- | --- |
| `vote_post` | `vote_type` (`up` or `down`), `studio_plan_vote_id` |
| `vote_comment` | `vote_type`, `discussion_node_id`, `studio_plan_vote_id` |
| `vote_rating` | `rating_group_id`, `rating_option_id`, `studio_plan_vote_id` |

The votes' actions are written after the discussion's, by their moment, then
their place among votes of one moment (`sort_order`), then the prepared vote's
id; the dispatcher sends what is due by `run_after`, then id, and never an
action before the one it depends on is done. A prepared vote no action of the
plan could be written under — a comment the approval writes nothing for —
takes the whole approval back. The other states are the executor's (see
"Running a plan" below). The row is deleted with its plan, and only a Draft,
which has none, is deleted.

Two moments are kept, both in UTC to the second, read from one moment of
approval:

| Plan | `occurs_at` — the post's own date | `run_after` — when it may run |
| --- | --- | --- |
| `now` | the moment of approval | the moment of approval |
| `at_date`, a past date | that date | the moment of approval |
| `at_date`, a future date | that date | that date |

`occurs_at` is the date the post will carry as its own; running late never
changes it — a post meant for now that runs a minute late is still that
moment's, not a historical one. `run_after` keeps a future post back until its
date.

Each comment and reply of the discussion happens its `offset_seconds` after the
post, and may run from then, or from the approval when that is later:

```text
comment.occurs_at = post.occurs_at + offset_seconds
comment.run_after = max(approved_at, comment.occurs_at)
```

A post on 10 June 2025 approved in October 2026 has its comments dated 10 June
2025, minutes after it, all due at once; a future post's comments each wait for
their own moment. Whatever its own time, a comment is never sent before the
action it depends on is done (see "Running a plan"). Each vote likewise:

```text
vote.occurs_at = post.occurs_at + vote.offset_seconds
vote.run_after = max(approved_at, vote.occurs_at)
```

### When it runs

A `pending` row is a passive record until the executor is switched on: no queue,
worker or command acts on it, nothing is sent to Redis, no post is made, and
nothing notifies anybody. Once it is on, it is sent when its `run_after` comes
and what it depends on is done: at once when that is already so — the dispatcher
is woken the moment the approval commits — and otherwise by the run that finds
it due (see "Running a plan" below).

### Logs

`DomainLogger` events `studio_plan.approved` (the plan, the administrator, the
Persona), `studio.action.created` (also the action, its type, its state,
`occurs_at` and `run_after`), both written only once the outermost transaction
has committed, so a rolled-back approval is never logged as one, and
`studio_plan.approval_rejected` (the plan, the administrator, the
Persona, the rejection's code and the problems' codes), and
`studio_plan.language.set` (the plan, the administrator, the language and the
version it left). Never the plan's texts or its photo.

## The discussion

A Draft may prepare the discussion its post is to get: comments on the post
and replies to them, each to be written later by a Persona at a moment of its
own. Saving it makes no comment, post, action or job, calls no paid service and
changes nothing on screen; approving the plan writes an action for each of its
comments, and the executor publishes them (see "Approval" and "Running a
plan").

### What a discussion holds

Each comment is a row of `studio_plan_discussion_nodes` (`StudioDiscussionNode`,
`StudioPlan::discussionNodes()`), never a JSON column of the plan and never a
`comments` row:

| Column | Contract |
| --- | --- |
| `studio_plan_id` | the plan; cascades — the discussion goes with its Draft |
| `parent_id` | the comment a reply answers, of the same plan; none for a comment on the post; cascades — a comment takes its replies with it |
| `reply_to_comment_id` | a boost's reply to a comment already under its post, read live; never with `parent_id`; cascades — a comment purged takes the replies prepared to it |
| `persona_user_id` | the Persona who is to write it; restricted — accounts become tombstones, never deleted |
| `body` | its text, trimmed, 1 to 1,000 characters — a comment's own bound (`AddCommentAction::MAX_BODY_LENGTH`) |
| `sort_order` | its place among its siblings, 0 to 65,535; places may be equal, the id then keeping the order |
| `offset_seconds` | how long after the post it comes: 0 to 30 days |

Indexes serve a plan's discussion in order (`studio_plan_id`, `parent_id`,
`sort_order`, `id`), a comment's replies (`parent_id`) and a Persona's prepared
comments (`persona_user_id`). Nothing is mass assignable: rows are written only
by `SaveStudioDiscussionTreeAction`.

### Two levels

A discussion has exactly two levels, as the site has (`comment-lifecycle.md`;
`content-studio-phase-0.md`, D6): comments on the post, and replies to a
comment. A reply never answers another reply, nor itself, so no loop can form;
a conversation is several replies to one comment, each addressing whom it
answers in its text. At most 40 comments and replies in all; none is a
discussion too.

### Times

A comment's moment is kept relative to the post — `offset_seconds` after it —
never as a date of its own, so a new date for the post moves the whole
discussion with it, unchanged. No comment comes before the post, nor later than
30 days after it, and no reply before the comment it answers; equal moments
are allowed.

On a plan with a date, no comment may fall past the latest date a post may
carry (`StudioPlanValidationRules::LATEST_PUBLISH_AT`), whichever changes: a
save of the discussion is held to the plan's date, and a save of the plan
(`UpdateStudioPlanAction`) — a new date, or a switch from `now` to `at_date` —
to its saved discussion. On the locked plan it reads the discussion's latest
`offset_seconds` and refuses a date that would carry it past the bound, as a
`ValidationException` on `publishAt`, changing nothing: not the plan, not its
version, not the discussion. The offsets are never moved to make a date fit.
Both checks go through one predicate,
`StudioDiscussionValidationRules::fitsPostDates()`. A plan published at once, or
with no date chosen yet, always fits.

The offsets become each comment's own `occurs_at` and `run_after` only when
the plan is approved (see "The action it writes").

### Ids

Every comment keeps its id through every edit: a later step names one comment
by its id — to write it again, to delete it, to publish it as an action of its
own — never by its text. A save names a comment saved before by its `id`; a
new comment has none, and may have a `key` instead, a name that holds within
that one save, so a new reply can answer a new comment of the same save
(`parentKey`) as an older one answers by `parentId`. The result
(`SavedStudioDiscussion`) gives every comment with its id, and the id each key
was given. An id is never taken on trust: one that is not this plan's refuses
the whole save.

### Saving

`SaveStudioDiscussionTreeAction::handle($admin, $plan, StudioDiscussionData,
$expectedLockVersion)` saves the whole discussion at once: every comment and
reply it is to have, added, changed and deleted together, or not at all. A
comment saved before and left out is deleted, and its replies with it — logged
as `studio.discussion.deleted_branch`; a reply left out takes nothing else
with it. A reply that names a comment the same save leaves out refuses the save
rather than being left dangling. Nothing outside the discussion is touched: no
comment, post or action is deleted — only the votes prepared on the comments
the save deletes, which go with them (see "The votes").

The rules (`StudioDiscussionValidationRules`) are one set for whoever writes
the discussion — an administrator by hand now, the AI generator later — keyed
as the editor's fields (`nodes.3.body`):

- `validated()`, needing no lock: the count, each comment's Persona (one that
  is not deleted), text, place and moment, the two levels, and that a reply
  names a comment of this same discussion;
- `validateAgainst()`, on the rows as they are now: an id is this plan's; each
  Persona is still one and not deleted — a Limited, Shadowbanned or Banned one
  may stay in a Draft, as a plan's author may, since whether it can write is
  asked before anything is published; and a dated post's discussion stays
  inside the dates a post may carry.

The save checks the discussion first, then in one transaction locks the
administrator's and every named Persona's `users` rows in ascending id order,
then the plan (`LocksStudioPlanDraft`) — never a user after the plan — and asks
everything again on them: the administrator may still manage plans, the plan is
still a Draft at the version the editor was drawn from, and
`validateAgainst()` passes — and so does
`StudioVoteValidationRules::validateDiscussion()`: a comment kept keeps the
votes prepared on it — moved, it takes them with it, each at its time after
the comment, so long as they still end within thirty days of the post and the
dates it may carry (`nodes.*.offsetSeconds`) — and is not given to a Persona
voting on it (`nodes.*.personaUserId`); a change that would break either is
refused, never a vote taken away. A save drawn from a version somebody else replaced
is refused, `isStale()`, rather than written over theirs; a plan past its Draft
is `isNotDraft()`. The comments on the post are written first, then the
replies, then the deletions; a write a model event cancels fails the whole save
as an exception would. The save raises the plan's version, like any other
write to it.

A save and a sanction or a deletion of a Persona it names lock that Persona's
row in the same order, so they take turns rather than deadlocking: saved first,
the comment stays and the deletion follows; deleted first, the save is refused.
A save of the discussion and a new date for the post take turns on the plan's
row: the later one, drawn from the version the first replaced, is refused, so
neither can carry a comment past the dates a post may carry.

### The editor

The editor's Discussion step (`StudioPlanDiscussionEditor`, a Livewire
component on the plan's editor page) is where an administrator sees, edits and
generates a Draft's discussion, laid out and working as the prototype's. It is
drawn once with the page and hidden on the other steps, so its settings and a
generation it waits for survive every step; a new publication has none until
its Draft exists, and says so. Drawn while the photo's analysis was not yet
complete, it looks again when the step comes on screen — the plan's editor
says so, `StudioPlanDiscussionEditor::SHOWN_EVENT`, to it alone — and every
few seconds on the step while the analysis runs, so Generate tree comes on by
itself once the analysis is complete, never waiting for a save to notice it.

It holds no draft of its own: it draws the discussion as saved, each comment
on the post by its time with its replies under it, labelled C1, C2, … in that
order, and writes every change to the plan the moment it is made, through
`SaveStudioDiscussionTreeAction` and nothing else — as the Post step writes
the photo. A comment is written, answered (comments on the post only) or
edited in a dialog: its Persona, the comment it replies to, its text and its
moment after the post in minutes, hours or days; Save writes it, and what the
action refuses stays by its field. Delete asks first — a comment's replies go
with it — and the tree's Timing tab, drawn by the Comment votes editor,
changes a comment's moment in place (`studio-discussion-offset`); a comment
moved takes its votes with it, each at its time after the comment. Each
comment's place among its siblings follows its time. A deletion, and a comment written again,
can be undone from the toast that follows, and only that: the comments deleted
come back as new ones, under their comment when it is still there; the comment
written again gets its text back. Nothing else of the discussion changes, and
the next write here — or a Reload — leaves nothing to undo, so Undo never puts
anything back over a later change.

New choices are of active Personas only (`UserStatus::Active`, through
`PersonasQuery`): the Personas a generated thread is given — picked by the
code, the post language's tiers first ("Discussion generation"), never
checked by hand — and those a comment's dialog offers, the Personas whose
own language the post's is listed first, then those that write it besides,
each newest first, then the others — a new
comment starting with one of them before there is a tree. A comment already written by a
Limited, Shadowbanned or Banned Persona still shows it, its dialog keeps it
as the author, and Regenerate writes it again by that author. What a Draft
may store is unchanged: `SaveStudioDiscussionTreeAction` still takes any
living Persona.

The plan keeps one `lock_version` for every write, so each write on the page —
the post's Save draft, a photo, and every change here — tells the other editor
the version it was written from and the one it left
(`studio-plan-version-moved`). Since that comes through the browser, the other
takes the new version only when the write was made from the version it holds,
one step on, the plan is at that version now — or past it, a later write
already made by the time the move is heard of, as two quick saves of the
page's are: that one is said on its own, and one that is somebody else's is
found as a conflict when this editor writes — and what it holds of the plan is
still what the plan has: the post editor compares its fingerprint of the
post's texts and settings, never re-reading the fields, which may be typed and
unsaved; the Discussion step compares a fingerprint of the discussion as it
last read or wrote it. Any other move is somebody else's save, and the next
write there is refused until Reload. A Reload of either editor is said to the
other (`studio-plan-reloaded`): the post editor's Reload, or Discard, draws the
discussion again too; the Discussion step's Reload hands the post editor the
version it drew, taken while the post is as that editor drew it — what is typed
staying as typed — and otherwise leaving the post editor asking for its own.
The two vote editors on the page take part the same way (see "One version,
four editors" and "The Comment votes editor" below). The Discussion step draws
itself again for the post's own write — its title and photo are what Generate
waits for — but not for a save of either votes editor: the tree reads each
comment's votes from the comment votes editor's store.

A whole tree keeps the fingerprint of the post's final title and description
it was written for (`source_text_fingerprint` in its parameters,
`StudioDiscussionContext::textFingerprint()`: each text trimmed, an empty one
as none). While the discussion has comments and the whole tree taken in last
was written for other texts than the plan holds now, the step says so — the
discussion was generated for an earlier title or description — with
Regenerate, which asks before replacing the tree, and Keep as is, which records
the texts it is kept for on that generation (`kept_text_fingerprint`,
`KeepStudioDiscussionAction`) without changing the plan or its version, until
they change again. A tree asked for before generations kept their texts says
nothing. So does a tree written in another language than the post's now
(`language` in its parameters, `writtenInOtherLanguage()`), in warning colour,
so it is never taken for the post's own thread: the same notice names both
languages, and Keep as is records the language too (`kept_language`). A tree
nobody changed since it was taken in (`StudioPlanThreadQuery::untouched()`) is
said to give way to the thread the Post step writes in the post's language,
which replaces it unasked once it is ready; one changed by hand is said to stay,
so nothing done by hand is lost. A thread on its way in the language before,
ended as the post is written again in its own, settles here as no failure.

A comment whose text the generation's checks still turned down after asking
again (“The answer” in "Discussion generation") is marked Needs a look, found
by `StudioFlaggedCommentsQuery` from what was taken in — never kept apart: the
slots the whole tree taken in last flagged (`result.flagged`), found by the
comment each slot became (`node_ids`, kept with the generation when it is taken
in) — or, for a tree taken in before that was kept, by their Persona and text, a
proposal never having one Persona say the same text twice; and each comment
written again since, by its id, flagged or not by its own generation. A comment
whose text changed since — edited by hand, or written again and passing — is no
longer marked.

A generation on its way is read again every few seconds also while the step is
hidden: the thread Generate post asks for from the Post step (see "The
editor") is taken in there, the discussion's editor saying it asked
(`StudioPlanDiscussionEditor::ASKED_EVENT`) so the Post step shows it on its
way.

Generation is asked for there, and only there, on an explicit request, never
while the post has unsaved changes — a generation is written from what is
saved — or another is on its way. Generate tree clicked with the post changed
saves it first: the plan's editor saves the draft and then tells the
discussion editor to generate (`StudioPlanDiscussionEditor::GENERATE_EVENT`);
a save refused generates nothing. On a new publication's page, whose save
opens the plan's editor, the editor opens on the same step and generates
there, told once through the session (`CreateStudioPlan::RESUME`), with the
Discussion settings as they were set: Total comments and the Mood — Random,
or one pinned — are kept in the session for the plan
(`StudioPlanDiscussionEditor::SETTINGS_SESSION`), so the editor opened again —
by that save, or by a reload — draws them as last set, and only with none
kept as the last whole tree was asked. Generate tree writes a whole thread of
that many comments in that mood, the Personas picked by the code, by the
post's language, only as the tree is generated ("Discussion generation");
Regenerate writes one saved comment or reply again on its slot. A whole tree that would replace comments asks first,
and only that question's answer starts it: `confirmGenerate()` does nothing
unless Generate asked. What the page waits for is always the generation the
request returned, read from that generation alone — its mode and the comment
it names — never from the button pressed: when another tab or administrator
has one on its way, or one finished and not taken in yet, that one is
returned, the page shows it for what it is — the whole tree in placeholders,
or that comment written again — and says it was asked for earlier, so nothing
new was asked for. While a generation this page asked for, or found on its way
when it opened, is queued or running, the component is read again every few
seconds, and the moment it is ready it is taken in through
`ApplyStudioDiscussionGenerationAction`, at the version this page holds — the
proposal's own checks still apply, so one written from a post or discussion
that changed since is refused and said, nothing saved being written over. A
proposal that finished while no page was waiting for it — the page closed or
reloaded — is taken in when the step opens or reloads, once, through the same
action, if the plan could still take it in
(`ApplyStudioDiscussionGenerationAction::fits()`); one it can no longer take
in stays as history. A whole tree replaces the discussion, with no Undo; a
comment written again changes its text alone, and Undo gives that text back.
None planned empties the discussion with no request at all. Nothing on the
step publishes anything.

### Approving it

A plan with a prepared discussion is approved like any other once the
preflight finds the discussion publishable as it is (see "The preflight"), and
the approval writes an action for every comment and reply with the post's. A
plan whose discussion is emptied is approved with its post alone.

### Logs

`DomainLogger` events, written only once the outermost transaction has
committed: `studio.discussion.saved` (the plan, the administrator, the number
of comments on the post and of replies, the new version) and
`studio.discussion.deleted_branch` (the comment deleted and how many replies
went with it); and `studio.discussion.rejected` (the plan, the administrator, a
code — `access_denied`, `plan_gone`, `not_draft`, `stale_version` or
`invalid_discussion` — and the fields that failed). Never a comment's text nor
anything of a Persona.

### Publishing it

The executor publishes the comments and replies themselves, each once what it
answers is done (see "Running a plan"); the Publication step shows each as an
action of the plan before approval and as it runs afterwards (see "The
Publication step"). The votes on them are prepared apart, on the same step
(see "The Comment votes editor").

## The votes

A Draft may prepare the votes its post is to get — on the post, on the comments
of its prepared discussion, and for its rating questions — each to be cast
later by a Persona at a moment of its own, through the very vote a member casts
(`VotePostAction`, `VoteCommentAction`, `VoteRatingOptionAction`), never a vote
of a kind of its own. A prepared vote is an intention only: saving it makes no
`post_votes`, `comment_votes` or `rating_votes` row, no action and no job,
calls no paid service and changes nothing on screen. Nothing casts one yet;
the votes on the post and its rating questions are prepared on the Post
step's Votes tab (see "The Post votes editor" below), and the votes on the
comments and replies on the Discussion step (see "The Comment votes editor"
below).

### What a vote holds

Each vote is a row of `studio_plan_votes` (`StudioPlanVote`,
`StudioPlan::votes()`): one Persona's intention to vote on one target one way.
It holds no `post_id` — a publication's post does not exist yet, a boost's is
the plan's own `target_post_id` — and a `comment_id` only for a boost's vote
on a comment already under its post:

| Column | Contract |
| --- | --- |
| `studio_plan_id` | the plan; cascades — the votes go with their Draft |
| `persona_user_id` | the Persona who is to vote; restricted — accounts become tombstones, never deleted, so a vote is never given to another Persona |
| `type` | `vote_post`, `vote_comment` or `vote_rating` — the three votes of `StudioActionType` |
| `vote_type` | `up` or `down` (`VoteType`) on the post or a comment; none for a rating question |
| `discussion_node_id` | the prepared comment or reply a `vote_comment` is on, of the same plan — `(discussion_node_id, studio_plan_id)` references the comment's `(id, studio_plan_id)`, so not even the database lets it reach another plan's comment; cascades — the vote goes with its comment |
| `comment_id` | for a boost, the comment or reply already under its post a `vote_comment` is on instead — a member's or a Persona's, read live, never copied; cascades — a prepared vote on a comment purged has nothing left to vote on, and a member's purge is never held back by a plan (see "Deletions" below) |
| `rating_group_id`, `rating_option_id` | the rating question and the option a `vote_rating` chooses, as ids only — see "Deletions" below |
| `target_key` | what it is a vote on: `post`, `comment:{discussion_node_id}`, `posted:{comment_id}` or `rating:{rating_group_id}` |
| `offset_seconds` | how long after the post it is cast: 0 to 30 days |
| `sort_order` | its place among votes of one moment, 0 to 65,535; places may be equal, the id then keeping the order |

The database holds each kind to its own fields on every engine — a `CHECK`
with the table, an `enum` for each closed set: a vote on the post names no
comment and no option and is keyed `post`; a vote on a comment names its
comment — the plan's own, keyed `comment:…`, or one already under a boost's
post, keyed `posted:…`, never both — and no option; a rating vote names its
question and option, goes neither up nor down, and is keyed `rating:…` — and
the moment and the place to their bounds. SQLite takes a `CHECK` only with its
table, so there the migration writes the table whole. Indexes serve a plan's
votes in the order they are cast (`studio_plan_id`, `offset_seconds`,
`sort_order`, `id`), a comment's votes — the plan's own, and one already
under the post — and a Persona's prepared votes. Nothing
is mass assignable: rows are written only by `SaveStudioVotesAction`.

### Three kinds

| Kind | Needs | Never |
| --- | --- | --- |
| `vote_post` | a Persona, `up` or `down`, a moment | the post's own author (`StudioPlan.author_user_id`) |
| `vote_comment` | a Persona, `up` or `down`, a comment or reply of this plan's discussion, a moment no earlier than the comment's — or, for a boost, a comment or reply already under its post that the post still shows, a moment that, once the start is a date, is no earlier than that comment's `created_at` | the comment's own Persona — its own writer, for a comment already there — and, for one already there, a Persona that voted on it on the site already (`vote_already_cast`), or that another approved or running plan of the post is still to vote on it with (`vote_already_scheduled`) |
| `vote_rating` | a Persona, an option, a moment; the question is the option's own | the post's own author; an option of another question than the one named; a second option of one question |

A field of another kind is refused, never ignored. Which real comment a
`vote_comment` of the plan's own comment is on is the result of that comment's
`create_comment` or `create_reply` once the plan runs; nothing in a Draft
names it. A vote on a comment already under a boost's post names it by id
from the start (`commentId`), and a save naming both that and a comment of
the plan's own is refused.

### One vote per target

A Persona votes on each target once, whichever way: up and down on one target
are not two votes. `target_key` names the target alone — never the direction or
the option — and `(studio_plan_id, persona_user_id, target_key)` is unique, an
index whose columns are never null, so it holds alike on PostgreSQL, SQLite and
MariaDB. The key is never a caller's: `StudioPlanVote` computes it from the
target every time a row is saved (`targetKeyFor()`), whatever was set.

### Times

A vote's moment is kept relative to the post, as a comment's is, so a new date
for the post moves every vote with it, unchanged. No vote comes before the
post, nor later than 30 days after it, and no vote on a comment before the
comment. On a plan with a date, no vote may fall past the latest date a post
may carry, whichever changes: a save of the votes is held to the plan's date,
and a save of the plan (`UpdateStudioPlanAction`) to its saved votes
(`StudioVoteValidationRules::validatePlanDate()`, on the locked plan, through
`StudioDiscussionValidationRules::fitsPostDates()`), refused on `publishAt`
with nothing changed. A comment moved later than a vote on it is refused by
the discussion's save (see "Saving" under "The discussion"). Nothing is ever
moved to make it fit.

### Deletions

- **The Draft** — its votes go with it.
- **A comment** — a comment deleted from the discussion takes the votes on it
  with it, and a comment with replies takes the votes on its replies too; the
  votes on other comments, on the post and for the rating questions stay. That
  is the discussion's own save, an operation on the Draft itself.
- **A comment already under a boost's post** — hidden by a moderator or
  deleted by its author, it is still there, and a vote saved on it is kept as
  it is by every save that keeps it — never moved to another — until the votes
  are to be cast: then the preflight refuses it (`vote_comment_missing`), and
  a new vote on it is refused at once. The Comment votes editor no longer
  draws a comment the post does not show, so the next time it makes the
  comments' votes again it leaves that vote out, as it does one on a comment
  the discussion no longer has. Purged, it takes the votes prepared on
  it with it (`ON DELETE CASCADE`, as a prepared reply to it goes). An
  approved plan's action keeps the comment's id in its payload, and is
  cancelled when it runs and finds the comment gone (`comment_unavailable`).
- **A rating option or question** — the rating configuration stays its own to
  change: the ids carry no foreign key, so archiving, deactivating or deleting
  an option is never refused or changed by a prepared vote, and the vote is
  never moved to another option. It keeps naming the option it chose, to be
  found by the checks before it is cast.
- **A Persona** — accounts are never deleted, only made tombstones; a Limited,
  Shadowbanned, Banned or deleted Persona keeps its votes, never given to
  another Persona. Whether it can still vote is asked before its votes are
  cast.
- **The post's author** — a new author leaves the votes as they are; a vote it
  would now cast on its own post is found by the next save of the votes and
  by the checks before they are cast.

### Saving

`SaveStudioVotesAction::handle($admin, $plan, StudioVotesData,
$expectedLockVersion)` saves every vote the Draft prepares at once — added,
changed and deleted together, or not at all — and returns `SavedStudioVotes`:
every vote, in the order they are cast, the plan's new version, and the id each
new vote's `key` was given. A vote saved before is named by its `id` and keeps
it through every edit, of its way, moment, place, option, Persona or target; a
new one has none. A vote left out is deleted. An id that is not this plan's
refuses the whole save.

The rules (`StudioVoteValidationRules`) are one set for whoever writes the
votes, keyed as the editor's fields (`votes.2.voteType`):

- `validated()`, needing no row: at most 1,000 votes; each of the three kinds,
  with the fields of its kind and none of another's; whole numbers for the
  moment and the place, within their bounds — a fraction is refused, never cut
  off; each id and key once;
- `validatedAgainst()`, on the rows as they are now: an id is this plan's; each
  Persona is still one and not deleted; no vote on the Persona's own post or
  comment; a comment voted on is this plan's and comes no later than the vote;
  an option newly chosen is an active option of an active rating question
  (`RatingConfigurationManager`), of the question named if one is; one vote per
  target; and a dated post's votes inside the dates a post may carry. It gives
  each rating vote its option's own question.

What a Draft may hold is less than what may be cast. A Limited, Shadowbanned or
Banned Persona may stay in a Draft, as in the discussion; an option chosen
earlier and archived, deactivated or deleted since stays chosen through any
save that keeps the vote with it — a new choice must be open. Before the votes
are cast, `readinessErrors()` asks more of the votes as saved, keyed by their
place in the plan's order: whatever a Draft is held to, every Persona `Active`
and able to vote (`canVote()`, as `PostPolicy::vote()` asks), and every option
still open, however long ago it was chosen. It only reads.

The save checks the votes first, then in one transaction locks the
administrator's and every voting Persona's `users` rows in ascending id order —
all named by the save itself, so nothing read meanwhile can change which they
are — then the plan (`LocksStudioPlanDraft`), never a user after it, and asks
everything again on them. The post's author and the comments' Personas it
compares with are the locked plan's own rows, which nothing changes without
that lock, so they are not locked themselves. A save drawn from a version
somebody else replaced is refused, `isStale()`; a plan past its Draft is
`isNotDraft()`; a plan deleted meanwhile is `isGone()`.

The database holds a Persona to one vote per target at every moment, not only
at the end, so the save deletes the votes left out first, and every vote kept
but given another Persona or target, to write it again with its own id and its
first date: two votes trading targets would otherwise each meet the other
where it was. Then the votes kept in place are changed, and the moved and the
new ones written, in the order the save lists them. A write a model event
cancels fails the whole save as an exception would. The save raises the plan's
version, like any other write to it.

A save and a sanction or a deletion of a Persona it names lock that Persona's
row in the same order, so they take turns rather than deadlocking: saved first,
the vote stays; deleted first, the save is refused. A save of the votes, a save
of the discussion, a new date for the post and an approval take turns on the
plan's row: the later one, drawn from the version the first replaced, is
refused.

### Approving it

Approval writes an action for every prepared vote (see "The action it writes"
under Approval), once the preflight finds every vote one the executor can cast
as it is — the same checks as `readinessErrors()`, each problem as its own code
on the field `votes`, adding up to `invalid_votes` (see "The preflight"). A
vote that can no longer be cast refuses the whole plan, nothing of it approved
or written; nothing is ever dropped to make a plan fit. The executor casts
them (see "Running a plan", "Votes").

### Logs

`DomainLogger` events: `studio.votes.saved` (the plan, the administrator, how
many votes of each kind, how many were deleted, the new version), written only
once the outermost transaction has committed, and `studio.votes.rejected` (the
plan, the administrator, a code — `access_denied`, `plan_gone`, `not_draft`,
`stale_version` or `invalid_votes` — and the fields that failed).

### The Post votes editor

The editor's Post step has two tabs, as the prototype's (StudioEditor,
StudioPostVotes): **Media & texts**, the post — its media and its texts — and
**Votes**, the votes on the post and the answers to its rating questions.
Continue goes from the texts to the votes and on to Discussion; Back goes the
other way, and Discussion's Back comes back to the votes. The footer says where
the editor is (`Step 1 of 3 · Post · Votes`).

A boost has a Post step too (`EditsStudioPlan::BOOST_STEPS`; "Comments for a
published post"), with the same two tabs: **Post**, the post it targets as it
is now, read only, in place of Media & texts, and **Votes**, the same editor on
that post. Back, Continue and leaving the Votes tab with a change not saved go
as they do on a publication's (`Step 1 of 3 · Post · Post`, then `· Votes`).

The Votes tab is `StudioPlanPostVotesEditor`, drawn once with the page and
hidden on the other steps and tab, like the Discussion step, so its settings
and its draw live as long as the page; the texts' cards stay drawn while
the votes are on screen. A new publication has no plan to keep votes on until
its Draft is made: the tab says "Save the draft first to prepare its votes.",
and the editor appears by itself once a photo or Save has made the Draft.

What is on it, as the prototype lays it out:

- **Post voters** — the post's author, who never votes on it ("Can’t vote on
  own post"); **Random**, a number of the active Personas who can vote, of how
  many there are, with Pick others; or **Choose**, Personas found on the
  server (`PersonasQuery`, never every account sent to the browser) by name,
  username or language code, the post language's tiers listed first (its own
  Personas, then those that write it besides), each with its languages and
  temperament
  ("ru, en · Horny"), and checked one by one, Select all or shown, and Clear —
  the author listed but never chosen ("Author of this post · can’t vote on
  it"). Drawn at random, the voters are the post language's own Personas
  first, then those that write it besides, the others only once all of those
  are drawn ("Making the votes"), and
  the voters grow with the votes and answers asked for, as far as there are
  Personas to draw; chosen by hand, too few voters for what is asked is said
  exactly ("…need 5 personas; 3 are chosen — 2 short"), and nothing is
  lowered to fit.
- **Post votes** — Up · down, Answers and Post voters at a glance; then three
  tabs. *Votes & answers*: up and down votes on the post, each a number of
  different Personas, drawn at random from the post voters — who votes which
  way is on the Voters tab, when on the Timing tab, as the block says; and
  every active rating question with its active options
  (`RatingConfigurationManager`) — on as it is under every post on the site,
  no switch to turn it on, answers set to none planning none — its number of
  Answers spread over its options in proportion to what each has, **Even
  split** — as even as whole answers go, the rest to the first options in the
  question's own order — and + and − moving one answer between options, the
  total kept. The author's own answers (`authorAnswerOptionIds`) are a field
  of the post, not these. *Voters*: every voter with its post vote and its
  answer to each question, All, Voting or Not used, and Reshuffle. *Timing*:
  when the voters come — First vote after and Spread over, 5 min to 1 day and
  1 h to 1 week, one pair for all of them: each voter comes once, votes on
  the post, then answers the questions a minute or two apart — then every
  vote: Persona, When, on what, which way or which answer, and what keeps it
  from being cast now (`readinessErrors()`). A vote's When is changed in
  place, in minutes, hours or days after the post.

Every change is saved at once, as the prototype's draft changes with each
setting — once for a request, however many settings it carries: the votes the
settings ask for are made through `BuildStudioPostVotesData` (below) — a
Persona keeping its saved vote, and its moment, as far as the settings allow,
so a change moves only what it must — and saved, unless they are the votes
saved already. A change that
can't be made — too few Personas, a moment past thirty days — is said where it
is and in the strip under the card ("Not saved · fix what is marked"), and
nothing is saved until it is fixed, or **Discard** draws the saved votes
again. **Pick others** and **Reshuffle** make a new draw, saved at once.
**Remove post votes**, asked first, takes the votes on the post and its
questions away. Saving and removing go through `SaveStudioVotesAction` with
the plan's whole set: the discussion's votes are read as the plan has them at
the version the save is checked against, and kept as they are — a comment the
discussion deleted meanwhile, with its votes, is not put back.

A vote's moment set by hand — never before the post, nor more than thirty
days after — is saved at once, every other vote keeping the moment it has:
from then on they keep them, a vote added comes in its voter's visit, and
First vote after or Spread over lays them all out again ("Set by hand" says
the votes keep moments of their own).

Opened again, the editor draws the votes as saved: how many vote the post up
and down, the answers to each option, and when, the first vote and the spread
to the last, and each vote's own moment when any came away from its place in
that layout. The voters are chosen as this session left them — Random with its
number, or the Personas chosen by hand — kept for the plan in the session
(`StudioPlanPostVotesEditor::VOTERS_SESSION`); with nothing kept, they are a
random draw of as many as a draw starts with, or as vote now if more, the
Personas voting now kept in it — never a hand-chosen list of exactly those
voting, which one vote more would be short of. The strip under the
card says what is saved, and how many votes can't be cast now. A Persona
Limited, Shadowbanned, Banned or deleted since stays in the saved votes, with
its state, until it is replaced; an option archived, deactivated or deleted
since stays as chosen, marked Not open, until its answers are moved or Even
split puts them on the open ones.

#### Making the votes

`BuildStudioPostVotesData::handle($plan, StudioPostVotesSettings)` makes the
votes on the post and its rating questions and only reads:

- **Who:** the Personas chosen by hand, or as many as asked for drawn from the
  active ones — the post's cohort first, in its tiers: the Personas whose
  own, first-listed language the plan's is, as it is saved, then those that
  write it besides (`PersonasQuery::activeCohort()`), and the others only
  once all of those are drawn; while the saved votes are
  preferred, the Personas casting them first in the draw
  (`DrawsPersonaVotes::randomVoters()`), so a draw made again with a seed of
  its own keeps them. Never the plan's saved author. A new vote only for an
  active Persona able to vote; one chosen earlier and restricted since keeps
  the vote it has, and a deleted one keeps none.
- **What:** each Persona votes on the post once, up or down, and answers each
  question once, with one option — so the votes on the post, and the answers
  to each question, each need that many Personas. A Persona may vote on the
  post and answer every question.
- **Which Persona casts which:** in an order a seed draws — tier by tier,
  then the others, each in the seed's own order
  (`DrawsPersonaVotes::drawnCohortFirst()`); with no cohort, the order the
  seed draws every voter in — so the same settings give the same votes; Personas
  chosen by hand are drawn the same way. While the saved votes are preferred, a
  Persona keeps its saved vote on a target as far as the counts allow, and a
  vote that has to change goes first to a Persona already voting on that
  target, so its row is changed rather than replaced; a new draw prefers
  nothing.
- **When:** every voter comes once and casts all its votes then — on the
  post first, then the answers in the questions' order, each 1, 2 or 3
  minutes after the one before (`visitSteps()`, the same for the same
  Persona, so a layout saved is read back as one). The voters come one after
  another, the first after First vote after and the last after the spread,
  most of them soon and fewer and fewer after, at gaps of their own:
  `visit(i) = first + StudioVoteSpread::moments(n, spread, post:{plan})[i]`,
  `i = 0 … n − 1` (see "When a run of votes comes" below); one voter comes at
  the first moment; while the saved votes are preferred, the
  voters who had votes come in the order they came. A vote whose Persona has a
  moment of its own on the target (`postMoments`, a question's `moments`)
  comes then; equal moments keep the order drawn (`sort_order`).
- **Ids:** a vote that is a saved one's Persona and target again keeps that
  vote's id, whatever changed of its way, option or moment.
- **Refused, whole:** too few Personas, an option that is not the question's or
  more answers kept on an option no longer open than it had, a last moment
  past thirty days or the dates a post may carry, or more than 1,000 votes
  with the discussion's — keyed by what to change, nothing cut to fit.

#### One version, four editors

The page's editors — the post's, the discussion's, the post votes' and the
comment votes' (see "The Comment votes editor" below) — share the plan's
`lock_version`. A save of the post votes raises it by one and says so with
`studio-plan-version-moved` from `post_votes`; a Reload of it says
`studio-plan-reloaded` from `post_votes`. The post votes editor takes a move
of the post's (`editor`), the discussion's (`discussion`) or the comment
votes' (`discussion_votes`) when it was written from the version it holds and
the plan's post and rating votes are still the ones it last read or wrote; the
other editors take its moves the same way. Anything else is somebody else's
save: the editor says the draft changed, writes nothing, and asks for Reload.
An author picked on the page and not saved yet is the post's author to be
(the page tells the editor, `$store.adminEditor.authorUserId`,
`followAuthor()`): the Post voters card shows it as "author, not saved yet",
and it is left out of the voters at once as the saved one is — its votes, if
it has any, go to others — so the votes are saved at once whatever the page
holds. A Save draft that gives
the post another author is read on the move it takes, and the votes are made
again right after, on a request of their own once every editor on the page
has taken that move (`remake()`): the new author never votes on it. Chosen
among the voters, its place goes to another active Persona — one who writes
the post's language while any is left, the same one for the same draw; in a
random draw of every voter, one fewer is drawn. An author the editor finds among the
saved voters when it opens is left out the same way, so a vote it can't cast
never stands in the way of the comment votes' save. Nothing on the tab saves
the post's texts, photo, category or author.

Every editor takes every move, but draws itself again — sends its HTML back
to the browser — only when the move changed what it shows. The post's own
save (`editor`) draws the discussion, both votes editors and the text
suggestions again; the discussion's write draws the comment votes; a save of
either votes editor draws no other editor. The page draws itself again only
on the Publication step, which shows the plan as saved, or to take back its
notice. The listeners are renderless (`#[Renderless]`), and an editor that
must draw itself asks to (`forceRender()`): Livewire skips the drawing only
when a request carries nothing else for that editor, so a click or a field the
browser sends on the same request — a tab, a step, a search — is drawn as
ever. A setting a request carries along with another editor's move is saved
once, at the version that move left, and drawn.

A change that can't be saved is not left behind unasked: Back, Continue and
the steps, leaving the Post step, ask the editor first (`rgPostVotes` store,
`askLeave()`). It tries the change once more and, when it still can't be
made, says what keeps it and offers Keep editing or Discard change, which
goes on with the votes saved. Moving between the step's own tabs asks
nothing.

#### Departures from the prototype

- As in the prototype, the votes change as each setting moves; here each
  change is saved at once, a change that can't be made is said and saves
  nothing, and each vote's moment can be set by hand.
- The prototype times the votes on the post and each question's answers
  apart; here one pair times the voters' visits, so a Persona's vote and
  answers come a minute or two apart, as one visitor's would.
- The prototype lowers the votes to fit fewer voters; here a random draw grows
  to fit the votes, and voters chosen by hand too few are said short, nothing
  lowered.
- The prototype's closed questions (not shown under a post) have no
  counterpart on the site: every active rating question is offered, and one no
  longer active shows only while saved answers name it.
- The list of every vote on the Timing tab, with each one's moment to change,
  is this editor's: the prototype's post timeline shows the votes in a few
  batches.

### The Comment votes editor

The Discussion step draws `StudioPlanDiscussionVotesEditor`, apart from the
discussion: the votes on the prepared comments and replies. Its parts stand
where the step lays them out, and the discussion editor keeps an empty place
for each (`wire:ignore`), which the votes editor draws in with `@teleport`, so
their state and actions stay the votes editor's:

- the **Comment voters** and **Comment votes** cards, in the step's settings
  row beside the Discussion settings, as the prototype's three cards
  (`#rg-admin-studio-comment-voters`, `#rg-admin-studio-comment-vote-settings`);
- each comment's **breakdown**, beside the discussion tree
  (`#rg-admin-studio-comment-breakdown`);
- the voters, on the tree's **Voters** tab
  (`#rg-admin-studio-comment-voters-table`);
- the tree's **Timing** tab (`#rg-admin-studio-timing`): every comment,
  reply and vote in one list.

Under the tree it says only what keeps the votes from being saved: a draft
deleted, a plan past its Draft, or somebody else's change to reload. The
discussion's own card, tabs and dialogs stay as they are; the votes on the
post and its questions stay on Post · Votes. Like the other editors it is
drawn once with the page, so its settings and the votes made of them live as
long as the page does.

A boost's comments already under its post (`p{comment}` wherever a comment of
the plan's own is keyed by its id) are targets of their own here: each one the
post shows and the plan did not write itself, drawn on the tree with its ▲
and ▼ as the site counts them now beside the votes prepared on it, with See
breakdown. Its breakdown sets its up and down votes and when they come, as a
plan comment's does, from its own moment counted from the start, never before
the start (`BuildStudioDiscussionVotesData::postedMoment()`); it has no
priority and takes no share of Total up and Total down, which stay the plan's
own comments'. Its votes are on the Timing tab at its fixed moment — the
comment itself never moved there — and on the Voters tab by its name, E1, E2,
…, numbered over the comments drawn as already posted only — one the plan
wrote itself once it ran is drawn as its own, and leaves no gap
(`StudioBoostThread::postedLabels()`); the tree and the Action plan name them
so too, while a request keeps sending each by its own `posted_{n}`. Neither its
writer, nor a Persona that voted on it on the site, nor one another approved
or running plan of the post is still to vote on it with
(`StudioBoostCastVotes::commentVoters()`, `withScheduled`) is drawn for it, and
the random voters grow to cover all of them. A comment the post stops showing
while the editor is open — hidden or deleted — is taken out of the settings
on the next request, so it never holds up a save of the others: given no
votes it goes unsaid, given some they go with it, said in a warning, and the
change is saved; any refusal of a comment no longer drawn is said in the
Generate strip's status all the same. Only a comment the post really stopped
showing loses its votes — the rule the votes are made by, in one place
(`StudioBoostThread::stillShown()`): the post still taking comments, the
comment under it visible and not deleted, and not one the plan wrote itself;
a post hidden, rejected or deleted takes every one's. One with votes saved on
it is drawn however many newer comments push it past the latest
`StudioBoostThread::MOST_SHOWN`
(`StudioBoostThread::shownFor()`), opened again as saved, and one past them
with votes not saved yet keeps them until they are. One the post starts
showing while the editor is open — written since by a member, say — is taken
into the settings on the next request with no votes and the default timing,
the others keeping what was set, so its breakdown opens and takes votes like
any other's; that alone is no change to save. **Spread over the posted comments**, on the Comment
votes card, sets them all at once: so many votes, so many in a hundred of them
up, over so long from each comment's moment, the votes prepared on them
replaced (`spreadOnPosted()`). They are never shared out evenly:
`BuildStudioDiscussionVotesData::spreadOverPosted()` places them one at a time,
each on a comment drawn in proportion to one plus its score above nothing —
the site's up less down now, with the votes placed so far — so a comment that
already scores higher draws more, and every vote placed up makes its comment
likelier still; which go up is drawn as well, and no comment takes more votes
than Personas can vote on it — of the Personas chosen by hand, while the
voters are chosen so, or else of every active one.

What is on it:

- **Comment voters** — **Random**, a number of the active Personas who can
  vote, of how many there are — drawn in the post language's tiers, its own
  Personas first, then those that write it besides — with Pick others; or
  **Choose**, Personas found on the server (`PersonasQuery`), the same tiers
  listed first, each with its languages and
  temperament, and checked one by one, Select all or shown, and Clear. A
  Persona who writes a comment is listed with it instead ("Writes C3 ·
  can’t vote on it") and may still be chosen: it never votes on its own
  comment, and votes on the others all the same. A deleted or restricted
  Persona gets no new vote; a restricted one keeps the vote it has until it is
  replaced.
- **Comment votes** — with no comments yet, Total up, Total down and when the
  votes come are what the comments to come get: once the tree is generated or
  written, the totals are shared out over its comments by priority and their
  votes come as asked, saved once every editor on the page has taken the
  tree's write — the same carry-over as a tree written anew. Until then they are kept for the plan in the session
  (`StudioPlanDiscussionVotesEditor::ASKED_SESSION`), so the editor opened
  again — by a new publication's save, say — starts from them. A comment added
  later takes the timing last asked of every comment. Then Total up and Total
  down, always what the comments' votes add up to. **Distribute automatically** shares both among the
  comments by their priorities' weights (Low 1, Normal 2, High 3): each gets
  the whole part of its share, and the votes left over go to the largest
  remainders, equal ones to the comment first in the tree — never drawn
  (`BuildStudioDiscussionVotesData::distribute()`). A total changed gives at
  once only the difference: each vote gained to the comment furthest below
  its share of the new total, equal ones first in the tree, and each lost
  from the one furthest above, equal ones last — every other comment keeps
  its votes as set. A comment's own votes changed in its breakdown move the
  totals. Then when every comment's votes come: First vote after (5 min to 1
  day) and Spread over (1 h to 1 week), counted from each comment's own
  moment. Both totals set to none take every vote on the comments away.
- **On the tree** — each comment shows, beside its moment, its up and down
  votes as set on the step, "Not saved" while a change to them can't be saved,
  and a mark when something stands in the way of them; **See breakdown**
  under them opens the comment's breakdown. The Generate strip says the
  comment votes after the discussion's own numbers — how many, up and down —
  and "Not saved" while a change can't be. The Voters tab lists every voter
  with the comments it votes on
  up and down and the ones it writes — All, Voting, Also commenting or Not
  used — and Reshuffle. The discussion editor draws the saved counts and the
  votes editor puts what is set over them, through the `rgCommentVotes` store
  (`filament.pages.studio-plan.discussion`).
- **Timing** — the tree's tab lists every comment, reply and vote on them in
  one list, in the order they come after the post, a comment before the votes
  at its moment: #, Action (Comment C1, Reply C2, Vote up or down), Executor,
  Parent (the post, the comment answered, or the comment voted on), Offset
  from post, After its parent, Dependency ("After C1 at +2 min") and, for a
  comment, its votes and when they come. Every moment changes in place, in
  min, h or d. A comment's is the discussion editor's: told to it
  (`StudioPlanDiscussionEditor::OFFSET_EVENT`), it is saved at once, its
  votes moving with it — never while a generation is on its way, and never
  before the comment a reply answers. A vote's is set here, as its Persona's
  own moment after the comment, never before the comment nor past thirty
  days, and saved at once; while a change can't be saved, the tab says so,
  with Discard. A new First vote after or Spread
  over for a comment spreads its votes again, none keeping a moment of its
  own. Opened again, a vote saved away from its place in the spread keeps its
  moment.
- **The breakdown** — beside the tree, which moves aside for it where both
  fit and gives it its place where they do not, until it is closed: the
  comment, its up and down votes set by hand, its priority, its own First vote
  after and Spread over, and each vote as it stands — who casts it, which way,
  and when, after the post and after the comment — with what keeps a saved
  one from being cast. A comment asking for more votes than it has voters says
  how many it needs, how many can, and how many are short.

Every change is saved at once, as the post's votes are — once for a request,
however many settings it carries: the votes the settings ask for are made
(`BuildStudioDiscussionVotesData`) — a Persona keeping its saved vote and its
moment as far as the settings allow — and saved, unless they are the saved
ones already, and shown on the tree, in the breakdown and on the Voters and
Timing tabs. A change that can't be made — a comment short of voters, a moment
past thirty days — is marked where it is, and nothing is saved until it is
fixed, or **Discard** puts the saved votes back. Drawn at random, the comment
voters grow with what a comment asks for — one more than its votes, its own
Persona never voting on it — as far as there are Personas. **Pick others** and
**Reshuffle** draw anew with the same numbers, saved at once. Votes compare by
who casts which, when and in what order: a comment deleted before them shifts
the numbers their places were saved with, and that alone writes nothing.
Saving goes through `SaveStudioVotesAction` with the plan's whole set: the votes on the post and its questions are read as the plan has them at
the version the save is checked against, and kept as they are. When one of
those no longer passes — its Persona deleted since, say — the save is refused,
saying what stands in the way and that it is fixed on Post · Votes; nothing of
them is changed here.

A change that can't be saved is not left behind unasked: Back, Continue and
the editor's steps ask the votes editor first, which tries it once more and,
when it still can't be made, lists what keeps it — each changed comment's
votes as set and as saved, or what stands in the way of them — and offers
**Keep editing** or **Discard change**, which goes on with the votes saved.
With every change saved, the step goes on at once. Leaving the page asks as
the browser does.

A discussion written anew as a whole — Regenerate tree — takes the old
comments' votes with it, but not what was asked of them: the editor keeps its
voters, shares the same Total up and Total down out over the new comments by
priority, and gives them the timing every voted comment had — saved on a
request of their own (`StudioPlanDiscussionVotesEditor::SAVE_EVENT`) once
every editor on the page has taken the tree's write, so the write never moves
the version under them. A comment deleted on its own takes its votes, and the
totals drop; every other comment keeps its votes as set.

Opened again, the editor draws the votes as saved: each comment's up and down
votes and their timing after the comment, and the voters as this session left
them (`StudioPlanDiscussionVotesEditor::VOTERS_SESSION`) — or, with nothing
kept, a random draw of as many as a draw starts with, the Personas voting kept
in it, never a hand-chosen list one vote more would be short of. Priorities
are not part of a vote, so every comment starts Normal.

#### Making the votes

`BuildStudioDiscussionVotesData::handle($plan,
StudioDiscussionVotesSettings)` makes the votes on the comments and only
reads; it shares its draw with the post votes' builder
(`DrawsPersonaVotes`):

- **Who:** the Personas chosen by hand, or as many as asked for drawn from the
  active ones: the post's cohort first, in its tiers — the Personas whose
  own language the plan's is, as it is saved, then those that write it
  besides — and the others only once all of those are drawn, those with a
  saved vote first while it is preferred. On each
  comment, all of them but the comment's own Persona. A new vote only for an
  active Persona able to vote; one chosen earlier and restricted since keeps
  the vote it has, and a deleted one keeps none.
- **What:** each Persona votes on a comment once, up or down, so a comment's
  votes need as many of its voters; one Persona votes on as many comments as
  it is given.
- **Which Persona casts which:** in an order a seed draws, one of its own
  for each comment, so the votes are shared among the voters rather than cast
  by the same few on every comment — tier by tier in each, the others
  casting only what the cohort can't. While the saved votes are preferred, a
  Persona keeps its saved vote on a comment as far as the counts allow, and
  its place among the comment's votes in time; a new draw prefers nothing.
- **When:** a comment's votes come one after another from its own moment,
  most of them soon and fewer and fewer after, at gaps of their own:
  `offset(i) = comment + first + StudioVoteSpread::moments(n, spread, comment:{plan}:{key})[i]`,
  seconds after the post as every prepared vote is kept, so no vote comes
  before its comment. **Spread over the posted comments** lays each comment's
  votes out so too: uneven counts, and uneven moments within each.

  **When a run of votes comes** (`StudioVoteSpread`): never at even steps.
  The moments are drawn as from a stream of votes whose rate falls away over
  the spread — the last at e^−3 the rate of the first, so about four in five
  come in its first half — then laid over it so the first comes at its start
  and the last at its end: First vote after and the spread are kept, and are
  read back from the votes as saved. The draw is fixed by what the votes are
  of — the comment, as the editor keys it, or the plan's post — and how many
  they are, never by the spread: built again from the votes it made, the same
  run comes at the same moments, so a vote away from its place is still told
  as one at a moment of its own, and a longer spread only stretches the run.
- **Ids:** a vote of a Persona on a comment that it had saved keeps that
  vote's id.
- **Refused, whole:** too few voters for a comment, a comment the discussion
  no longer has, a last moment past thirty days or the dates a post may carry,
  or more than 1,000 votes with the post's — keyed by the comment to change
  (`targets.{node}`, `timing.{node}`), nothing cut to fit.

#### Its version

A save of the comment votes raises the plan's version by one and says so with
`studio-plan-version-moved` from `discussion_votes`; a Reload says
`studio-plan-reloaded` from `discussion_votes`. It takes a move of the post's
or the post votes' when it was written from the version it holds and the
plan's comment votes and comments are still the ones it last read or wrote. A
move of the discussion's own is taken the same way, its comments read again —
a new one offered with no votes, a deleted one gone — so long as no comment
vote was added or changed: deleting a comment takes its votes with it, and
that is all a save of the discussion may do to them. Votes the comments'
change asks for again are saved on a request of their own (`SAVE_EVENT`),
once every editor has taken that version. Anything else
is somebody else's save: the editor says the draft changed, writes nothing,
and asks for Reload.

#### Departures from the prototype

- Priorities are Low, Normal and High, weighted 1, 2 and 3, and the totals are
  Total up and Total down, instead of the prototype's Normal, High and Main
  with a total, a positive share and a choice of distributions.
- A comment's votes are set in its breakdown beside the tree, opened with See
  breakdown, rather than in a Comment votes tab of the tree; the tree keeps
  Comments, Voters and Timing.
- The Timing tab lists the votes among the comments, each moment changed in
  place; a comment moved takes its votes with it, and a vote may be given a
  moment of its own.
- One First vote after and one Spread over, counted from each comment's own
  moment, for every comment at once, or for one comment in its breakdown.
- The totals are what the comments' votes add up to, and a total changed
  gives or takes only the difference at once, as the prototype's sliders do,
  keeping each comment's own votes.
- The votes are made and saved as soon as they are asked for, as the
  prototype's draft changes, and leaving the step with a change that can't be
  saved asks first, listing what keeps it.
- The comment votes are said in the Generate strip, and every vote is shown
  at its moment on the Timing tab, which the prototype does not show.

### Casting them

Approval writes their actions and the executor casts them (see "Running a
plan", "Votes"); the Publication step shows each before approval and as it
runs, and the Action queue retries, resumes or cancels one (see "The
Publication step", "The Action queue").

## Discussion generation

An administrator may have a plan's thread written by OpenAI — a whole one, or
one comment of the plan's discussion again. What comes back is a
**proposal**, kept apart from the plan's discussion: nothing reaches the
discussion until an administrator takes it in. Nothing here makes a comment,
post or action, or runs by itself.

### What it writes

| Mode | Writes | Keeps |
| --- | --- | --- |
| `full_discussion` | a whole new thread of as many comments as asked for — fewer when fewer active Personas are left — two levels, each comment with its Persona, text, place and time | — taken in, it replaces the plan's discussion whole |
| `regenerate_comment` | the text of one comment on the post | its id, author, place, time and replies; every other comment |
| `regenerate_reply` | the text of one reply | its id, author, comment, place and time; every other comment |

A comment keeps its shape so that what will later point at it — votes among
other things — still finds it. Adding, deleting or moving a comment is the
editor's, by hand. A comment with its replies is no longer written again as
one branch: the branch generations kept before were deleted when the mode was
retired, and rolling that migration back does not bring them back. A whole
thread is a new proposal beside the plan's: asking for one deletes nothing.

### How the code decides the thread

Code decides the structure and the typing; the model writes only words
(`StudioThreadPlanner`, docs/architecture/studio-personas.md "How a Persona is
used"):

- **Slots.** As many as asked for — fifteen until an administrator sets
  another number — each the profile of a random kept comment or reply of the
  sample library in the post's language (of any language when it has fewer
  than the thread has comments, of the built-in profiles while it has none,
  and of them too once nothing is left to draw but a second rating): its
  intents, what it is about, its form, its tone and `length: about N words`.
  Never its text. Content Studio's own media are always of verified adults
  (docs/architecture/studio-personas.md “Verified adults”), so their thread
  draws the library as it is. For a member's post no administrator checked
  (“Comments for a published post” below), a sample that is horny, a
  proposal or about her body (`breasts`, `butt`, `legs`, `figure` —
  `StudioSlotProfile::needsVerifiedAdults()`) is replaced by a neutral
  built-in profile of its kind, and its text is never an example.
- **Mood.** Drawn at random for each thread unless the administrator pins one
  (`StudioThreadMood`): admiring draws compliments twice as often; horny,
  horny comments twice and proposals one and a half times; playful, jokes and
  riffs on the title twice and questions one and a half times; mixed takes
  the library as it is. On a member's post no administrator checked, there
  is nothing horny to draw, and Horny is drawn as a mixed one. A thread has
  one rating at most.
- **Replies.** A sample that was a reply makes a reply slot under one of the
  comments on the post before it, with a move: agree and add, tease, push
  back, ask, or a word or two.
- **Hooks and examples.** A slot about her is hooked on one of the analysis's
  `viewer_notes.about_her`, each used once before any repeats; one about the
  setting on one of `in_scene`. Each slot carries up to two real comments of
  the library that share an intent, never its own — none when the library
  has none.
- **Languages and Personas.** Every new comment on the post, and every reply
  to one, is in the post's language — never in another its Persona happens
  to write — so the thread reads as its language's own. Only a boost's reply
  to a comment already under its post is in that comment's language, when the
  site knows it. Each slot is given an active Persona of its language's tiers
  — one whose own language it is, then one that writes it besides only once
  none of those is left — within a tier a regular three times as often, none
  twice, never the post's author (`StudioPersonaPicker`); once nobody who
  writes it is left, another active Persona, who writes it in the slot's
  language all the same — for a boost's reply in another language than the
  post's, one of the post language's tiers before anyone else.
- **Times.** Comments on the post come minutes to hours after it, closer
  together at first; a reply after the comment it answers and the replies
  before it in its branch, with a live gap; none past the latest moment the
  plan's date leaves. The model never writes a time.
- **A slot of emoji alone** is typed by the code, never sent — unless its
  Persona types no emoji, when it is a word or two the model writes. A reply
  drawn before there is a comment to answer is a comment on the post, its
  labels of answering another commenter dropped.

The slots are decided when the thread is asked for and kept with the
generation (`parameters.slots`). A comment written again is written on the
slot the last whole thread taken in gave its Persona at its level — answering
the comment it answers now, at its time — or else on a new slot of the
library's comments or replies as it is one: a new one too when that slot is
one verified adults are needed for and the request has not confirmed them —
a member's post whose tree was written unchecked. Either is
in the post's language, whatever language the slot was decided in — or,
answering a comment already under a boost's post, in that comment's when the
site knows it. A slot in any other language when the generation is written
makes it stale (`stale_context`).

### What it is written from

`StudioDiscussionContext`: the post's final title — required; never one picked
from the options on its behalf — description, which may be missing as a
post's may, and language; the finished analysis of the plan's photo
(`StudioPostTextContext`), never the photo; the Personas given its comments,
with the languages and habits they type in; and the plan's discussion as it
is. Without a finished analysis of the plan's photo, or without a title,
nothing is asked for and nothing is paid for (`analysis_missing`,
`incomplete_post`).

The request (`StudioThreadBriefs`) carries, as data in a block of its own,
`<` and `>` escaped: the post (title, description, language and, for a video
or GIF whose analysis says what moves, `media` — its kind, length and
sound), the photo analysis, the comments already under the post with their
times — none for a whole thread, which replaces them; every other comment for one written again,
named `existing_1`, `existing_2` in the order the discussion lists them —
the slots, fifteen real comments of the library, and the comments of the
site's latest hundred posts and Studio plans not all posted yet — drafts,
approved and running (`StudioSiteMemoryQuery`); never a comment hidden by
moderation or deleted, nor the plan's comment it was published from — the
newest 150 that say more than one word, as `recently_used_comments`, with the
text a comment written again replaces. A published comment is as new as when
it was made, a plan's comment as when it was last saved, since writing one
again rewrites it in place; as many are read as it takes to find those 150.
Never a Persona, a name or a time. For a member's post no administrator
checked, none of the fifteen real comments is horny, a proposal or about her
body (`StudioSlotProfile::needsVerifiedAdults()`), as none of its slots is:
such comments are left out by the draw itself (`StudioSamplesQuery::pick()`,
`neutralOnly`), so the post's language's neutral comments are drawn first
and another language's only top them up while it has too few. The
`recently_used_comments` are not filtered: they are a list of what not to
repeat, never an example.

The instructions are the agreed text (`OpenAiStudioThreadWriter::INSTRUCTIONS`)
with the site's name and its profile filled in, the register said for a
photo of verified adults — Content Studio's own media always, a member's
post only once an administrator checked it — under a video or GIF whose analysis says what
moves a line describing how comments under a clip are, and the same two
closing lines as the post's
(“Post text suggestions”). There is no list of words and no number of words
in them.

### The answer

OpenAI's Responses API (`OpenAiStudioThreadWriter`): one stateless request —
`store` false, no conversation, tool or web search, no redirect — answered as
strict Structured Output named `studio_thread` against
`OpenAiStudioThreadWriter::schema()`: one text for each slot, named by it.
`StudioThreadComposer` then:

1. holds each text, in the thread's order (`StudioRepetition`, words found
   by the Unicode word rules in every script, those written without spaces
   included): a text that shares a run of three words with a comment the
   model was told is already used — the site's, or one this thread no longer
   wants — opens with the same word as another comment of the thread, or is
   a second rating (a score out of something, or a number alone or after one
   word, in any script's digits), is turned down — as is a slot left without
   a text. Within the thread words may repeat: plain
   compliments repeat between people, and a reply picks up the words of the
   comment it answers;
2. asks once more, for the slots turned down and the replies to a comment
   among them — which would otherwise answer words it no longer has — the
   comments kept from the first answer now part of the thread and the texts
   turned down told as already used, only while the job has 25 s left. A
   text that still fails is kept, and its slot listed in the proposal's
   `flagged` for the editor. A slot the second answer leaves out keeps its
   first text, part of the thread the new texts are held against — flagged
   when it was turned down, or when it is a reply to a comment written again.
   A slot still without a text, or a failed first request, fails the
   generation;
3. types each comment as its Persona types (`StudioTypingHabits`).

The proposal (`StudioDiscussionProposal::from()`) is made of the slots — their
keys, parents, Personas and times — and the typed texts: every slot with a
text, no Persona saying the same text twice (two Personas may say the same
plain compliment, as real threads do), and the discussion it makes — the new
one, or the plan's with the new text in it, built in memory — held to
`StudioDiscussionValidationRules`, the one set every discussion is. Anything
else fails the generation whole; nothing is trimmed into shape.

### History

`studio_plan_discussion_generations` (`StudioPlanDiscussionGeneration`,
`StudioPlan::discussionGenerations()`) keeps a row per attempt, gone with its
plan: who asked; the mode; the comment written again (`target_node_id`,
cleared if that comment is deleted from the draft, its id kept in
`parameters`); the Personas given comments; what was asked — the count asked
and the count the thread has, the mood drawn and the one pinned, the
language, the slots; what it was written from — the plan's version, the
photo's id, and three hashes that together hold everything the request
carries and the code types with: the analysis; the post's texts and language
with the discussion; and the Personas' languages and habits; its state,
attempt id and error code; the validated proposal (`result`, with `flagged`);
the model, request id, tokens and latency of both requests together; and when
it was asked, started, finished and taken in (`applied_at`). Never a prompt,
a photo, a key or what the provider sent back beyond the proposal, and
nothing of it reaches any page or API.

### Life of a generation

`queued` → `running` → `completed` or `failed`. Completed says only that a
proposal was written; `applied_at` says it was taken in.

- `RequestStudioDiscussionGenerationAction` asks `manage-studio-plans`, that it
  is configured, and the count (1 to 40); decides the thread on the plan as it
  is, before any lock (`StudioThreadPlanner`) — no active Persona left is
  `no_personas` — then locks the administrator's and every Persona's `users`
  rows in ascending id order, then the plan, still a Draft at the version the
  editor was drawn from, its photo analysis — still the one the thread was
  decided on, or the plan changed meanwhile — then its generations on their
  way. On the locked rows every Persona must still be one and not deleted, and
  for a new thread active; a comment written again keeps its author whatever
  its status. It writes the generation `queued` and sends
  `GenerateStudioDiscussionJob` once the transaction commits. The plan and
  its discussion are not touched, its version included. While a generation of
  the plan is on its way, asking again returns that one, whatever operation is
  asked for: no second paid request from a double click, a second tab or a
  second administrator. So does the plan's last generation once it has
  finished with a proposal not taken in yet that the plan could still take in
  (`ApplyStudioDiscussionGenerationAction::fits()`). The caller reads what it
  waits for from the generation returned. One the plan can no longer take in
  stays as history and stands in the way of nothing. One on its way longer
  than `stale_after_seconds` is ended as lost.
- `GenerateStudioDiscussionJob` carries the generation's id and attempt id
  only; `tries` 1, `timeout` 80, `failOnTimeout`. Each request is given no
  longer than the job has left once its brief is made, 5 s kept back for
  keeping the result — 70 s at most — and none is sent with less than 15 s. It
  claims its generation first (`StartStudioDiscussionGenerationAction`): only
  a queued one with that attempt id is claimed, so a job delivered twice sends
  nothing. It sends nothing unless the plan is still a Draft with the same
  context as the hashes say, and generation still configured; no transaction
  is open while it waits. A worker that dies after sending leaves the
  generation to be asked for again only by an administrator.
- `CompleteStudioDiscussionGenerationAction` keeps the proposal — on the plan,
  its analysis and the generation, locked — only when the plan is still a
  Draft with the same context and the texts make a valid proposal for it;
  otherwise the generation fails (`plan_closed`, `stale_context`,
  `invalid_persona`, `invalid_provider_response`). A new date for the plan is
  no change of context: the discussion is relative to it.
- `FailStudioDiscussionGenerationAction` ends a generation with a reason, only
  while it is on its way.
- `EndOutdatedStudioThreadsAction` ends, as `stale_context`, every
  generation of a Draft still on its way that was asked for in another language
  (`language` in its parameters) or from another analysis than the plan has now
  — both in its hashes, so none could ever be taken in — locking the
  administrator's row, the plan (its version neither asked nor changed), its
  analysis, then the generations. One still waiting is never sent: its job finds
  nothing to claim. One running keeps nothing of its answer (`superseded`).
  The editor asks for it when the post is written again in a language just
  chosen, so a thread in the language before never stands in the way of the
  one in the post's.

### Taking a proposal in

`ApplyStudioDiscussionGenerationAction::handle($admin, $plan, $generationId,
$expectedLockVersion)` — the trusted step the editor's Discussion step takes
the moment a generation it waits for is ready. Before any lock it reads every
Persona the check and the save depend on — those the proposal was written
by, whose habits the hash holds; the authors of the discussion it was written
from; and the authors of the discussion it makes — and locks their `users`
rows with the administrator's in ascending id order, then the plan at the
version the administrator saw, its analysis, then the generation. None is
locked after the plan: one found only once the plan is locked refuses the
proposal (`stale_context`). It takes in only a completed proposal of this
plan, not taken in before (`not_completed`, `already_applied`), written from
the context the plan still has — the same post, photo, analysis, discussion
and Personas' habits (`stale_context`). A discussion edited by hand since, a
comment deleted, an author changed, a Persona's habits changed: the proposal
can no longer be taken in, so nothing saved is written over without being
seen. A Persona deleted since fails the discussion's own rules.

The discussion it makes is saved through `SaveStudioDiscussionTreeAction`, its
checks and all: a whole thread replaces the plan's discussion, every comment
given a new id; a comment written again changes only its own text, every id
kept. The save and `applied_at` commit together, or neither does; the plan's
version rises once. A hand save, a new date for the post, a deletion or
another administrator taking the same proposal in take turns on the plan's
row: the later one is refused as `stale_version`. Earlier generations stay as
history. A whole thread keeps the discussion it made as it was taken in
(`taken_in_discussion` in its parameters, `StudioDiscussionNode::fingerprintOf()`),
so `StudioPlanThreadQuery::untouched()` can tell a discussion nobody changed
since — no comment written, edited, moved, written again or deleted, no vote
made on its comments — from one an administrator worked on. A tree taken in
before that was kept counts as changed.

### Errors and logs

`StudioDiscussionGenerationError`: `not_configured`, `analysis_missing`,
`incomplete_post`, `post_unavailable` (a boost's post no longer published), `no_personas`, `invalid_persona`, `invalid_target`,
`stale_version`, `stale_context`, `plan_closed`, `not_completed`,
`already_applied`, `changed_by_hand` (a thread asked to replace an unchanged discussion, which was voted on or
kept as is meanwhile), `authentication_failed`, `rate_limited`, `provider_timeout`,
`provider_unavailable`, `provider_rejected`, `provider_refused`,
`invalid_provider_response`, `unexpected_failure` — each with a message of its
own, never anything the provider said.

`DomainLogger` events `studio.discussion_generation.requested` (with the count
and the mood), `.started`, `.completed` (with how many comments, and how many
flagged), `.failed`, `.discarded`, `.applied` and `.rejected`, with the plan,
the generation, the administrator, the mode, the comment written again, the
state, the code, the model, the latency, the tokens and the request id — `.failed`
with `reason` `outdated` for one ended on its way by
`EndOutdatedStudioThreadsAction`. Never a comment, the
instructions, the key or the analysis.

### Configuration

The key, base URL and switch are the integration's
(`content_studio.image_analysis`): one Content Studio integration, never
Translation AI's key. `content_studio.discussion_generation` holds the rest:
`model` (`CONTENT_STUDIO_OPENAI_MODEL`, `gpt-6.2-sol` — a setting apart from
the post's), `connect_timeout` 5, `timeout` 70, `max_output_tokens` 8000,
`stale_after_seconds` 180, `max_nodes` 40, `default_comments` 15. Switched off,
a discussion is still written and saved by hand.

## Measuring the generation

`php artisan studio:generation:measure` (`StudioGenerationMeasureCommand`) is for whoever tunes the generation —
its instructions, weights or slots — to compare figures rather than impressions. For existing plans whose media is
ready, `--plans=12,14,15` or the latest `--latest=N` (1 to 100), it writes each post as Generate post would
(`StudioGenerationDryRun`): the post's request with the media (`StudioPostBriefs`, `StudioPostWriter`), then the
thread for the first title it wrote (`StudioThreadPlanner`, `StudioThreadBriefs`, `StudioThreadComposer`) — as many
comments as `--comments` asks, the Discussion step's default otherwise, in the mood `--mood` pins or drawn for
each thread. The plan's copy with that title and the analysis are held in memory only: nothing is written to the
database — no analysis, option, generation, comment or field of the plan — and nothing is queued. Each post is
held against what the site already says with, in front of it, what the run wrote before — the title each post
would keep, its first, and its thread's comments, newest first by when they come, a reply after a later comment
included (`StudioSiteMemory::withNewer()`, handed to the briefs) — as the site would hold them once kept, so the posts of one run are measured against each other as
posts written one after another are.

It prints the models of both steps, then each post — its titles, descriptions and thread, every comment with its
Persona, language and whether the checks flagged it — and the totals (`StudioGenerationMeasurement`): how many
titles, and how many comments, share a run of three words with another post's (`StudioRepetition`, the engine's
own check, every language alike), the words titles and comments open with most often, ratings and flagged
comments a thread, refusals and other failures by step, and each step's calls, latency and tokens, with a rough
cost where `content_studio.pricing` prices the model that answered (USD per million tokens, the model or the one a
dated snapshot is of; none until set, a rate below zero none either, and an unknown cost is never guessed); tokens
are totalled over the requests that reported them — a thread asked again counted as its two requests, each with
its own usage — and how many did not is said beside them, a cost then unknown. Each plan makes one paid request for
the post and one or two for its thread — the second for the comments the checks turned down — with the time
budgets the two jobs give them, the thread's time counted from when its context and brief are made, as in its job;
a step that fails makes fewer, and a thread of emoji alone, which the code types, makes none. Plans named by id are written for once each
(`7` and `07` are one), and `--latest` takes the newest by when they were made. Nothing is sent while Content
Studio AI is not configured, and the command says so and fails.

## Running a plan

The executor publishes an approved plan's `create_post` as a real post of its
Persona, then each `create_comment` as a real comment on it and each
`create_reply` as a real reply to that comment, and casts each `vote_post`,
`vote_comment` and `vote_rating` as a real vote of its Persona on that post, on
that comment, or for that rating option — every one by its own Persona, dated
as the plan said — and applies each once however often its job is delivered.
Every kind approval writes runs (`ExecuteStudioAction::RUNNABLE`).

### Life of an action

`pending` → `dispatched` → `running` → `done`, and besides:

| State | Means | Moved there by |
| --- | --- | --- |
| `pending` | waits for its `run_after` and a parent done | approval; the executor, for a Persona at its posting, commenting or voting limit, or for one sent before its parent was done (`parent_not_done`) |
| `dispatched` | its job is on the queue; `attempts` counts this send | `studio:dispatch-due`, sending it or sending it again |
| `running` | claimed by a worker (`claimed_at`); its post not yet committed | the executor's claim |
| `done` | its post, comment or vote written — or, for a vote, the same vote found already cast; `result_type`/`result_id` and the real `finished_at` kept | the executor's run |
| `held` | stopped for an administrator to resume: the Persona Limited or Shadowbanned | the executor |
| `cancelled` | for good: the Persona banned, deleted or no Persona; the plan, photo, category or an answer no longer usable; the post a comment or vote is for hidden, deleted or unpublished (`post_unavailable`), the comment a reply answers hidden or deleted (`reply_target_unavailable`), the comment a vote is on hidden or deleted (`comment_unavailable`), the option a rating vote chooses, or its question, no longer active (`rating_option_unavailable`); or the action it depends on cancelled (`parent_cancelled`) | the executor |
| `failed` | for an administrator to decide: the approver may no longer approve, the Persona's vote already there going the other way or choosing another option (`vote_conflict`), it was sent `max_attempts` times, its posting, commenting or voting limit sent it back `max_deferrals` times, or something unexpected | the executor; `studio:dispatch-due` |

Each stop keeps a stable `failure_code` (`StudioActionFailure`) and, for an
unexpected error, only the exception's class in `failure_reason`.

**Dependencies.** An action runs only once its parent is done: a comment after
its post, a reply after its comment, a vote on the post or for a rating option
after the post, a vote on a comment or reply after that comment or reply. A parent pending, sent, running, held or
failed — waiting for its time, for recovery or for an administrator — leaves
its children pending; nothing of a branch is cancelled for a stop that is not
final. A parent cancelled for good takes its branch with it, in the
transaction that cancels it (`CancelsDependentStudioActions`): every action
below it, however deep, still pending, held or sent is cancelled,
`parent_cancelled`; what is done stays done, and nothing beside the branch —
another comment, another comment's replies — is touched. Asked again, it
cancels nothing more. The dispatcher sends only children whose parent is done,
and the executor asks again: at the claim, a child sent before its parent was
done goes back to `pending` (the send counted as a deferral, never as a lost
delivery), or, its parent cancelled, is cancelled with its branch; and right
before writing, the run asks the parent once more. Nothing is
deleted: a held, cancelled or failed action stays as the record of what
happened. Nothing resumes a held action by itself; resuming, retrying and
cancelling are an administrator's, in the Action queue (see "The Action queue"
below).

### The dispatcher

`studio:dispatch-due`, scheduled `everyMinute()->withoutOverlapping(5)` and run
by the existing `schedule:run` — no cron or Supervisor program of its own
(`DispatchDueStudioActionsAction`). Its overlap lock lapses after five minutes
rather than Laravel's default day, so a scheduler killed mid-run stops sending
for minutes, not a day; two runs at once are safe anyway. Each run, at most
`batch_size` of each:

1. sends again the actions lost on their way: `dispatched`, and not claimed
   `dispatched_stale_after_seconds` after they were sent — Redis lost the job,
   a worker of an older release did not know it, the queue was flushed;
2. sends again the actions left by a worker that died: `running`, and not
   finished `running_stale_after_seconds` after they were claimed;
3. sends what is due: `pending`, its `run_after` come, of a kind that runs,
   with no parent or a parent done — `run_after` first, then id. Approval
   writes a discussion's actions by time, so comments due at once go in the
   order they come.

Each one is locked and asked again before it is sent, in a short transaction
of its own: it becomes `dispatched`, `attempts` one more, `dispatched_at` now,
and `ExecuteStudioActionJob` is pushed once that transaction commits. An action
already sent `max_attempts` times — not counting the sends its Persona's
posting limit sent back (`deferrals`) — is failed instead,
`attempts_exhausted`. Two dispatchers never send one action twice. A push Redis refuses after the commit
leaves the action `dispatched`, so it is found lost and sent again: nothing is
left that could never be sent again. Every kind approval writes runs, so every
kind is sent, sent again, counted and failed alike.

### Waking the dispatcher

The minute is the schedule and the recovery, never a delay between one
generation of a plan and the next. The moment something may have become due,
the dispatcher is woken (`StudioDispatchWake`), once the write that made it so
has committed — never inside its transaction, and never for one rolled back:

- an approval, so a post due at once — published now, or on a past date — is
  sent straight away;
- a run done with actions of its own already due waiting for it — a past-dated
  post's comments and votes, a comment's replies and votes — so they are sent
  at once, and a whole historical plan runs post, comments, replies and votes
  without a minute between them; an action still to come waits for its own
  moment and the minute's run;
- an administrator's Retry or Resume in the Action queue;
- the executor switched on, so whatever became due while it was off runs now.

Waking sends one `DispatchDueStudioActionsJob`, which runs the very pass the
minute runs — the same selection, locks, attempts, recovery and switch, no
second queue and no second executor. It is unique until a worker takes it: one
waits on the queue at most, however often it is asked for, and one asked for
while it runs waits behind it, so nothing that became due during a run is left
for the minute. A run that sent a whole `batch_size` may have left more due, and
asks for the next one; a run that sent less found everything due there was, so
a plan larger than a batch is carried through to its end, a batch a run, and the
chain stops. Nothing is waked while the executor is off, a wake that fails is
only logged (`studio.dispatch.wake_failed`), and the minute's run, beside it or
after it, sends whatever is due: two runs at once never send one action twice.

### The job and the run

`ExecuteStudioActionJob` carries the action's id and nothing else; `tries` 1,
`timeout` 75 s under Redis's 90 s `retry_after`, `failOnTimeout`. It calls
`ExecuteStudioAction` and holds no rule of its own; `failed()` only logs.

The run has two transaction boundaries:

1. **The claim**, committed on its own: the action locked, still `dispatched`,
   of a kind that runs and due, becomes `running` with `claimed_at`, and its
   plan, if still Approved, Running. `attempts` is not touched. Anything else —
   a redelivered job, an action done, cancelled or sent again — claims nothing
   and does nothing.
2. **The run**, one transaction: the action locked again and found still
   `running` at the claimed attempt; the Persona's and the approving
   administrator's `users` rows, in ascending id order (`LocksUsersInOrder`);
   the plan; then, inside the site's own actions, the photo and the post. The
   locks are always taken in that order — the action, the users, the plan, the
   photo, the post — so a sanction, a moderation or a vote beside it takes turns
   with it rather than deadlocking. On the locked rows, the Persona must still
   be an Active Persona and the plan still the approved one. The post is written
   through `CreatePostAction` — the plan's photo by its id, as stored, checked
   and locked there; the plan's texts, category, tags and answers; `occurs_at` as
   its `created_at` and `updated_at` — then approved through
   `ApprovePostAction` as the administrator who approved the plan, published on
   `occurs_at`, and scored through `RecalculatePostScoreAction` under the post's
   lock. Both actions ask their own policies again: an administrator who may no
   longer approve cannot publish through an approval given earlier. The action
   becomes `done` with its post and the real `finished_at`, and the plan
   Completed once nothing of it is left. All of it commits together, or none of
   it does.

   A comment's or a reply's run takes its locks in the same order: the action;
   its parent asked again, done, and what that wrote read — the post, or the
   comment answered and its post; the commenting Persona's and the post's
   author's `users` rows in ascending id order — the post's author is who
   `PostCommentedNotification` goes to, and the notification locks that row
   again, so no user is first locked after the post; the plan, still Running;
   the post, still able to receive comments (`canReceiveComments()`); and, for
   a reply, the comment it answers — still there, visible, a comment on this
   post and no reply itself. The post's author may be the commenting Persona
   itself, answering under its own post: its row is then locked once. A
   member's comment or vote on the same post never locks the post's author
   while it holds the post: each writes the post once, its count and its score
   in one update, and PostgreSQL checks a row's foreign keys — `FOR KEY SHARE`
   on the author's row — only on a second update of it in one transaction. A
   member's comment notifies the author only once its own transaction has
   committed, holding nothing of the post. The Persona must still be a Persona
   able to comment (`canComment()`). The comment is written through
   `AddCommentAction` with the action's `occurs_at` as its `created_at`
   and `updated_at` — every lock it takes already held — under
   `Post::withoutTimestamps()` and `Comment::withoutTimestamps()`, so the
   post's comment count and score it updates leave the post's dates as they
   are. The action becomes `done` with its comment, and the plan Completed once
   nothing of it is left.

What stops a run is recorded only after the run is rolled back, by a short
transaction that writes to the attempt it claimed and to nothing else — and,
cancelling it for good, to the rest of its branch (see "Dependencies"). A
lost connection or a deadlock is no verdict: the action stays `running`, and
recovery sends it again.

| A comment's Persona now | The comment's action |
| --- | --- |
| an Active Persona able to comment | runs |
| Limited or Shadowbanned | held for an administrator; its replies wait |
| Banned | cancelled, `author_banned`, with its replies |
| deleted | cancelled, `author_deleted`, with its replies |
| no longer a Persona | cancelled, `author_not_persona`, with its replies |

A sanction of the post's author cancels
nobody else's comment while the post stays published.

### Votes

A vote's run is the comment's, with what the site's toggling vote actions need
besides (`docs/architecture/content-studio-phase-0.md`, D4): `VotePostAction`
and `VoteCommentAction` take a vote back when it is asked for again, and
`VoteRatingOptionAction` puts another option in place of one chosen, so none of
them is ever called on a vote already there.

1. **What it is cast on** is read before any user is locked: its parent asked
   again, done, of the plan, its result the kind it must be — the post a
   `create_post` wrote, or the comment a `create_comment` or `create_reply`
   wrote, the one whose `discussion_node_id` the vote names, on the post the
   plan's own `create_post` wrote. A boost's vote on its post, or answer to
   one of its questions, has no parent: it is cast on the post the boost
   targets (`planPostId()`), and a boost's vote on a comment on that post —
   and so has its vote on a comment already under that post, the comment
   named in its payload (`comment_id`), read again under its lock. A
   result of another kind, another plan's, or a comment of another post is
   never voted on: the action fails, `unexpected_failure`.
2. **The locks**, in the project's order: the action; the voting Persona's
   `users` row — the post's author's is never needed: `VotePostAction` writes
   the post's counters and score in one update, which checks none of its keys;
   the plan, still Running; the post, still able to receive votes
   (`canReceiveVotes()`); and the comment, still visible and not deleted. No
   `post_votes` or `comment_votes` row is locked before them: every member's
   vote takes the voter's row and the post first, so the post held already
   keeps any other vote on it out.
3. **The vote as it stands**, read only then, all of those held:
   - none there — `VotePostAction`, `VoteCommentAction` or
     `VoteRatingOptionAction` casts it, as the Persona, every lock it takes
     already held, with the action's `occurs_at` as the vote's own date;
   - the same vote there already — up for up, or the option planned — the
     action is done with it, nothing cast and no limit spent, its dates its own;
   - a vote the other way, or another option — never taken back or turned to
     make room for the plan's: the action fails, `vote_conflict`, for an
     administrator to decide.

   A boost's post had votes before the plan: a Persona already at it is left
   out of its post votes and refused by the preflight (`vote_already_cast`),
   so a vote found here was cast after the approval — by the Persona
   elsewhere, or another plan. It is met as above: the same one is the
   action's, nothing cast; another fails the action. Nothing of the site's
   is ever taken back.
4. **The commit**: the vote — or the one found — becomes the action's
   `result_type`/`result_id`, and the vote and `done` commit together.

A rating vote's option is asked as the run reads it — still there, active, of
the question the plan approved, the question active — and again by
`VoteRatingOptionAction` on the rows it locks; an option no longer one to vote
for is never replaced by another, the action cancelled,
`rating_option_unavailable`.

| What a vote finds | Its action |
| --- | --- |
| its Persona Limited or Shadowbanned | held, `author_restricted` |
| its Persona Banned, deleted, or no Persona | cancelled, `author_banned`, `author_deleted`, `author_not_persona` |
| the post hidden, deleted or unpublished | cancelled, `post_unavailable` |
| the comment hidden or deleted | cancelled, `comment_unavailable` |
| the option, or its question, no longer active | cancelled, `rating_option_unavailable` |
| its parent not done yet | back to pending, `parent_not_done` |
| its parent cancelled for good | cancelled, `parent_cancelled` |
| the Persona's voting limit reached | back to pending, `rate_limited`, later |
| the Persona's own vote there the other way | failed, `vote_conflict` |
| anything unexpected | failed, `unexpected_failure` |
| a lost connection or a deadlock | stays `running`; recovery sends it again |

A vote cancelled takes nothing with it but its own row; the comments and the
other votes go on. Cancelling a post or a comment for good cancels the votes
on it with the rest of its branch, and nothing done is taken back.

### Applied once

- **A job delivered twice** finds the action done, or not `dispatched`, and
  claims nothing: no second post, notification, score or attempt.
- **Two workers at once** take turns on the action's row; the second finds it
  `running` or done.
- **A worker killed** after its claim, or with its post written but not
  committed, leaves the action `running` and nothing else — PostgreSQL rolls
  its transaction back. Recovery sends it again after
  `running_stale_after_seconds`, and the second attempt publishes it once:
  `attempts` is 2, not 3.
- **A late run**, whose action recovery has sent again since, finds another
  attempt on it and writes nothing. Recovery itself waits for a run that is
  still alive — the run holds the action's row — and then finds it done.
- **Every critical write is checked** — the post's score included: a save a
  model event cancels fails the whole run as an exception would.
- **A vote** is read after its rows are locked and cast only when it is not
  there (see "Votes"): a job delivered again, or a second worker, never takes a
  vote back or casts it twice, and a vote already there is never redated.

`attempts` grows by one on every send — the first, and every one after a loss
— and never on a claim or a finish.

### Dates

`occurs_at` is the post's: its `created_at`, `updated_at` and `published_at` all
take it, however late the run — a post meant for now that runs a minute late
is still that moment's. The approval, the first publication and the score run
under `Post::withoutTimestamps()`, so none of them stamps the post's
`updated_at` with the real time; a later real edit does, as ever. `finished_at`
is the real moment the action ran; the moderation log and the notifications
keep their real times. A future `run_after` is never sent, and a job sent early
by hand is never claimed.

A comment's `occurs_at` is its own `created_at` and `updated_at`, given to
`AddCommentAction` as its trusted date — the executor alone gives one
(`tests/Unit/Actions/StudioTrustedParametersTest.php`); a member's comment is
dated as it is written, and a later edit or moderation moves `updated_at` as
ever. The post's comment count and score it updates run under
`Post::withoutTimestamps()`, so a historical post keeps its `updated_at`
through its whole discussion. Several comments of one moment keep that moment,
whenever and in whatever order they run.

A vote's `occurs_at` is its own `created_at` — and for a rating its
`updated_at` too; on a post or a comment that says when the vote was written,
which the evening's summary goes by (`docs/architecture/notifications.md`). It
is the fourth argument of `VotePostAction`, `VoteCommentAction` and `VoteRatingOptionAction`,
which only the executor gives (the same test); a member's vote is dated as it is
cast. `PostVote` takes it in its `create()`, `CommentVote` through
`forceFill()` on the new row only — its `$fillable` is not widened — and
`RatingVote` in its `upsert()`, whose update leaves an answer's `created_at` as
it was. The post's counters and score, and the comment's counters, run under
`Post::withoutTimestamps()` and `Comment::withoutTimestamps()`, so a vote never
moves a post's or a comment's `updated_at`. A vote found already cast keeps its
own dates.

### Notifications and side jobs

The Persona's `PostApprovedNotification` is written in the run's transaction
and commits with it. The followers' job (`NotifyFollowersAboutNewPostJob`) and
the photo's variants job are pushed only once the transaction commits —
`ApprovePostAction` now sends the followers' job after the commit for every
approval, at once when there is no transaction — so nobody hears of a post that
was rolled back. The variants job skips the variants the photo already has.

A comment's `PostCommentedNotification` to the post's author is
`AddCommentAction`'s own, written in the run's transaction through
`LifecycleSafeDatabaseNotifier` and committed with the comment: a comment
rolled back tells nobody, and a job delivered again after it is done writes
nothing, so tells nobody twice. It carries the real time it was written. A
reply is told to the author of the comment it answers, and to those who replied
there before, by `TellOfReplyJob` once the run is committed; the post's author
gets no `PostCommentedNotification` of a reply to their own comment.

### The posting, commenting and voting limits

The Persona's posts count against the site's ordinary upload limit
(`rate_limits.upload`, 5 in 600 s), its comments against the commenting limit
(`rate_limits.comment`, 10 in 60 s), and its votes against the voting limit
(`rate_limits.vote`, 60 in 60 s, one counter for every kind) — none ever
bypassed. An action
that meets one is no failure: the run is rolled back and the action goes back
to `pending`, its `run_after` moved to when the limit allows — never earlier
than it was — `occurs_at` unchanged, `failure_code` `rate_limited`, and
`deferrals` one more. The commenting and voting limits say how soon
(`CannotCommentException`, `CannotVoteException`, `CannotVoteCommentException`
and `CannotVoteForRatingOptionException` keep the reason and the seconds,
`isRateLimited()`, `retryAfterSeconds()`); the executor never reads it from the
message, which a member sees as before. Comments or votes of one Persona due at
one moment — a historical plan's, all at once — run one after another as the
limit lets them, each dated as planned, none of them dropped.

That send still counts in `attempts`, which the run's fence compares, but the
dispatcher leaves the deferrals out of `max_attempts`: a backlog the limit
spreads out — a Persona's history approved in one go, published five at a time
— is not a run of lost deliveries, and none of it is given up for waiting its
turn. Deferrals are bounded on their own: an action the limit sends back once
more after `max_deferrals` is failed, `rate_limited`, for an administrator.

### The switch

The project's `content_studio_execution_enabled` flag (`ProjectSettingsManager`,
`StudioExecutionSwitch`) is **off** by default, on staging and production too,
and only an administrator switches it, from the Action queue, after
confirming (`SwitchStudioExecutionAction`) — one who may both manage plans and
the project's settings; the settings page neither shows it nor clears it when
saved, and every other setting and flag is kept as stored. While it is off,
`studio:dispatch-due` sends nothing,
takes nothing back and changes nothing, and a job already sent begins nothing.
It is read afresh every time, never from what a long-lived worker resolved
earlier, so switching it off stops the very next send and the very next claim;
a run a worker already claimed finishes, and nothing written is taken back.
Switched on, the dispatcher is woken at once.

A deploy therefore publishes nothing: the migrations run, the new code goes
live, the worker restarts as it always does, and the actions stay as they are
until an administrator switches the flag on deliberately. A job a worker of an
older release does not know
fails there and leaves its action `dispatched`, and recovery sends it again.

### Configuration

`config/content_studio.php`, section `actions`:

| Setting | Default | Means |
| --- | --- | --- |
| `batch_size` | 50 | actions sent, and sent again, per run |
| `max_attempts` | 3 | sends before an action is failed `attempts_exhausted`, those its posting limit sent back left out |
| `max_deferrals` | 48 | times the Persona's posting, commenting or voting limit may send an action back — eight hours of ten-minute windows — before it is failed `rate_limited` |
| `dispatched_stale_after_seconds` | 900 | a sent action unclaimed this long was lost |
| `running_stale_after_seconds` | 180 | a claimed action unfinished this long was left by a dead worker — past the job's 75 s timeout and Redis's 90 s `retry_after` |

### Logs

`DomainLogger` events `studio.action.sent`, `.resent`, `.dispatch_failed`,
`.skipped`, `.discarded` (a run that found its attempt gone), `.done`,
`.held`, `.cancelled`, `.failed`, `.postponed` and `.job_failed` — with the
action's id, the plan, the Persona, the type, the state, the attempt, the
failure code and the moments — and, for an administrator's operations,
`studio.action.retried`, `.resumed`, `.cancelled` (with the administrator),
`studio_plan.stopped` (how many it cancelled), `studio.execution.switched` and
`studio.dispatch.wake_failed`. Never the post's texts.

### Testing it

The executor is tested with the flag switched on in the test alone
(`switchStudioExecution()`), OpenAI and every other outside service faked, and
the jobs run in the test as a worker would (`runStudioActionJob()`); no real
post is published anywhere. A plan's discussion is run round by round
(`tests/Feature/Actions/ExecuteStudioDiscussionActionTest.php`), and its votes
(`tests/Feature/Actions/ExecuteStudioVoteActionTest.php`). The races run
as processes of their own against PostgreSQL
(`tests/Feature/Concurrency/StudioExecutorRaceTest.php`), a worker killed in the
middle included, and a comment's run beside a ban of its Persona or of the
post's author, a moderator hiding the post or the comment it answers, and a
member's own comment or vote on the same post — none of them deadlocking. So do
a vote's: two workers on one vote of each kind, a worker killed with its vote
cast, and a vote beside a member's own vote on the same post or comment, a
moderator hiding the post or the comment, a ban of its Persona, and an
administrator archiving its option, both orders. Approval races two
administrators on a plan with votes, a save of its votes and a ban of a voter
(`tests/Feature/Concurrency/StudioPlanRaceTest.php`); an administrator's Cancel
races a run of the same action, both orders, Retry races Cancel, and Stop
remaining actions races a comment's run.

A whole plan runs on the queue as tests run it — every job handled the moment
it is pushed — so nothing moves the clock between generations
(`tests/Feature/Actions/StudioPlanRunTest.php`): a historical plan published the
moment it is approved, generation after generation, its one future vote left
for its moment; a plan published now and one in the future; one larger than a
batch; the executor switched on after the approval; and a Persona's voting
limit. The wake on its own (`StudioDispatchWakeTest`) and the Action queue's
operations (`ManageStudioActionsTest`) are tested beside them.

## Comments for a published post

An administrator may have Personas write comments for a post already on the
site — a post Content Studio published, or a member's (the "manual boost") —
and vote on it and answer its rating questions, with the same editor,
schedule, executor, preflight and Action queue as a publication. Such a plan is a **boost** (`kind` `boost`, `StudioPlanKind`): it
names the post (`target_post_id`) and holds no post of its own — no author,
photo, texts, category, tags or answers — and its date is the **start** its
comments and votes are timed from: `now` (on approval) or a moment of its own,
`publish_at`, past or future.

### Opening one

Generate comments, in a published post's row menu of the Posts list, is
offered to whoever manages plans (`manage-studio-plans`, asked once a
drawing). It calls `OpenStudioBoostAction`: the administrator's `users` row
locked, then the post — still published and taking comments
(`canReceiveComments()`) — so two administrators open one Draft between them:
the post's Draft boost is opened again, or a new one made at version 1,
starting on approval, in the post's language when the site has it. Once that
has committed, the analysis of the post's media is asked for (nothing new
when it has one) and the editor opens on the Discussion step. A post pending,
hidden, rejected or deleted is refused (`CannotOpenStudioBoostException`). It
logs `studio_plan.created` with `kind` and `target_post_id`.

### The editor

A boost shows the Post, Discussion and Publication steps
(`EditsStudioPlan::steps()`, `BOOST_STEPS`), opening on Discussion — what
Generate comments opened it for — under a slim card of its post: its
picture, title, author, when it was published, whether a member or Content
Studio published it (`StudioPlan::targetsMemberPost()`: its media is no
running or completed publication's photo), how many comments it shows, how
far the analysis of its media has got — with Run analysis again — and the
language of the comments, saved with the draft. Discussion's Back goes to the
Post step's Votes tab, as a publication's does. The Publication step calls its
date the start, and the final card is the comments' own, with the post votes
and answers prepared.

The Post step's **Post** tab shows the post as it is now, read only
(`filament.pages.studio-plan.target-post`): its photo or video, title, author,
when it was published, its votes (▲ up, ▼ down: the post's own counters) and,
for each active rating question, how many answered each of its own options —
as the post's page reads them (`RatingVoteDistribution`: the stored totals,
`post_rating_totals`, an answer given in a regional scale read into the
question's own options, never the scale of wherever the administrator is).
Those figures are on that tab alone, never on the card over it as well.

Its **Votes** tab is the Post votes editor ("The Post votes editor") on the post
the boost targets: up and down votes and answers to every active rating
question, by Personas drawn in the language's tiers or chosen by hand, each
voting once, timed from the start as the comments are (the first vote after,
spread over) — never before the post was published, which the start never is.
Two kinds of Persona never vote: the post's author
(`StudioPlan::postAuthorId()`, a member's or a Persona's), and any Persona
already at the post on the site — a vote on it, or an answer to any of its
questions (`StudioBoostCastVotes`). A voter comes once and casts all its votes
in that visit, so one that came already does not come again. Both are left out
of the random draw and of the number that can vote, listed in Choose as
unavailable ("Already voted on this post or answered its questions, or
scheduled to by another plan" — and "Voted or scheduled" on one chosen
before), never taken by a click or Select all, and a vote saved for one goes
to another the next time the votes are made. A Persona that votes on the site
after its vote was saved keeps it until then, marked on the Timing tab, and the
preflight refuses it (`vote_already_cast`) on the very target it is on. Two boosts of
one post may be open at once: a Persona another approved or running plan of
the post — a boost of it, or the publication that made it — still has a vote
on the post or an answer waiting, held, sent or running is left out the same
way (`StudioBoostCastVotes::scheduled()`), and a vote of it on that same
target that slips in is refused by the preflight (`vote_already_scheduled`).

The Discussion step draws the comments already under the post
(`StudioBoostThread::shownFor()`: visible, oldest first) among the plan's own: E1, E2, …
fixed at their own moments — shown before or after the start and in the
administrator's time zone — members' and Personas' alike, never edited, moved
or written again; the plan's own keep C1, C2, …. Each says who wrote it:
Member for anybody who is not a Persona, Persona for one of Content Studio's,
and Post author besides for the post's own; the Action plan's final timeline
says the same after its writer. It draws every comment the post shows, not
only the latest `content_studio.boost.context_comments` a request carries: a
member's comment that came early — before a Studio thread spread over the
hours after it — is not left off the screen because the latest sixty were
Personas'. Only a runaway thread past `StudioBoostThread::MOST_SHOWN` (500) is
cut, the latest drawn and besides them every branch the plan prepares votes
in, however old, and the step says how many the post shows — both counts
without the comments the plan wrote itself once it ran, which the tree draws
as its own, so a boost that ran is never said to be cut. A comment on the post among
them has Reply, opening the comment dialog on it (`reply-posted`): its moment
is after the start, a few minutes after that comment by default, and saving it
earlier than that comment is refused by the field. The Persona it opens on is
one that has not commented on the post; the comment's own writer is offered
besides, marked "wrote it", once it may answer in its own branch
(`StudioBoostThread::ownBranchWriterOf()`): an active Persona, not the post's
author, with nothing of another plan still to write there, and somebody else
has replied to that comment — under the post, or in the plan's own replies.
Saved so, it is no comment there again, and approval warns of none
(`persona_already_commented`), as for a generated reply. A reply to a reply is
written under its comment, as the site has two levels, and a reply to a
comment already there is never offered as a parent. Re-time
(`RetimeStudioBoostDiscussionAction`) places every comment of the plan again
from the start around the comments already there (`StudioThreadTimeline`)
and saves it, votes moving with their comments. The comments a plan's replies
answer are read however old they are, with their own replies, beside the
latest ones (`StudioBoostThread::forPlan()`), so those replies are drawn,
re-timed after the end of their branch and written again under them. The post's card counts every comment it shows, and
is read again every few seconds while its media is analysed.

Each comment already there shows its ▲ and ▼ as the site counts them now, and
the votes the plan prepares on it, set with the Comment votes editor as a plan
comment's are ("The Comment votes editor"). Once the boost has run, the
comments it wrote are under the post too: each is drawn once, as the plan's
own row (`StudioBoostThread::writtenBy()`, the result of its `create_comment`
or `create_reply` mapped back to the comment of the discussion it was written
from) with its votes on the site now, never again as Already posted, and a
comment already there answering it is drawn under it.

### Times

`StudioThreadTimeline` decides when each new comment comes, never the model.
It is pure — the same draws give the same times — and holds the comments
already there fixed:

- the new comments on the post follow the start with live gaps, the first
  within minutes, each next one a little further apart, shortened to fit
  `content_studio.boost.spread_seconds` (six hours) when they run longer;
- a reply comes after what it answers and everything before it in its branch,
  with a live gap: a comment posted at 00:15 is answered from about 00:16 even
  when the start is 00:10; never before the start;
- a Persona that already wrote in the thread — a comment already there, or a
  new one on the post or a reply — writes again no sooner than two minutes
  after its last;
- nothing past the latest moment the plan leaves: a comment that would come
  later is left out of a generated thread, and Re-time refuses rather than
  move anything — a reply is never moved before what it answers.

The start is never earlier than the post (`publishAt` refused otherwise, and
`start_before_post` in the preflight), so nothing comes before the post; a
start that would put a reply before the comment it answers is refused too
("Choose a later start, or re-time the comments"). The comments already there
never move. Approval writes each comment `start + offset_seconds` as its
`occurs_at`: a past moment is written as a past date, a future one waits for
itself (`run_after`), exactly as a publication's comments are.

### Generation

Generate tree writes a thread for the post (`StudioThreadPlanner::boost()`):
its title and description as the post has them, the analysis of its media,
and the comments already under it as context — by name, `posted_1`,
`posted_2`, …, their writers by an alias (`poster` for the post's author,
`person_1`, … for anybody else, member and Persona alike), never a username,
an email or an id — nor in what the comments, or a member's post's title and
description, say: the writers' email addresses are replaced by their aliases
and any other by `[email]`, then their names by their aliases — at most
`content_studio.boost.context_comments` (60) of them, the latest. They are
left out of the site's memory the request carries, so no text goes twice. A
new comment may answer one of those on the post — never one posted too late
for a reply to fit — and no Persona that already commented on the post, or is
still to in another approved or running plan of it, nor its author, is given
a comment — but one: a Persona that wrote a comment on the post, with nothing
of another plan still to write there, may answer in its own branch
(`StudioBoostThread::personasAnsweringInOwnBranch()`). Once that comment has a
reply of somebody else's — already there, or earlier in the thread — a reply
drawn under it goes to its writer half the time
(`StudioThreadPlanner::OWN_BRANCH_SHARE`), once in the thread: a reply to that
same comment, the site having two levels, and after the replies before it in
the branch, as every reply is. It never writes a comment on the post again.
Every moment the request carries — the comments already there and
the plan's own, written again — is counted from the post. The names given are
kept with the generation (`parameters.anchors`, ids and names only), and those
very comments are read again by their ids, however many came since, so the
request, its answer and its taking in name the same comments. Neither the
comments nor their texts are part of its hashes: a member's comment written
meanwhile makes no generation stale; one a slot answers deleted or hidden does
(`stale_context`), and a post no longer taking comments ends it
(`post_unavailable`). Taken in, a reply to a comment already there is a node
with `reply_to_comment_id`.

**Adults.** Content Studio's own media are always of verified adults
(docs/architecture/studio-personas.md “Verified adults”); a member's post is
not. For a member's post, Generate tree asks first, every time,
whether the administrator checked that everyone shown is an adult — unchecked
each time — and that answer alone decides the adult register for that request
(`StudioProjectProfile::current($adults)`, and the slots the planner may
draw): kept as `adults_confirmed` with `adults_basis` (`admin_checked`,
`not_checked`) and logged in `studio.discussion_generation.requested`; a
comment written again is written on the answer of the tree it belongs to,
decided on the server (`kept_from_tree`). The analysis of a member's media is asked
without the register. Content Studio's own post — one a running or completed
publication made from the same media — is written for verified adults with
nothing asked: no answer is kept, and the basis says so (`studio_media`).

### Approval and running

The preflight holds a boost to its own rules instead of a post's
(`StudioPlanApprovalPreflight`): the post still there (`target_post_missing`)
and still published (`target_post_unavailable`, rejection
`target_unavailable`); a start no earlier than it (`start_before_post`); at
least one comment or one vote (`boost_empty`); each reply to a comment already
there answering one the post still shows (`discussion_reply_target_unavailable`)
and, once the start is a date, no earlier than it (`discussion_reply_too_early`);
and its votes held as a publication's are — the target post's author never a
voter (`vote_own_content`) — and besides no vote on the post or on a comment
under it, nor answer to a question, by a Persona that already voted on it or
answered that question on the site (`vote_already_cast`), nor by one another
approved or running plan of the post still has to cast on that same target
(`vote_already_scheduled`), both asked of a Draft
only; a vote on a comment already there on one the post still shows
(`vote_comment_missing`), never its writer's (`vote_own_content`), and — once
the start is a date — no earlier than it (`vote_timing_invalid`). A vote problem is sent
to the Discussion step when every vote it marks is on a comment, else to the
Post step's Votes tab (`Post · Votes`). Two warnings never refuse it
(`StudioPlanApprovalPreflight::warnings()`, `StudioPlanApprovalWarning`): another
plan still writes on the post (`post_has_open_plan`), and a Persona of it
already commented there, or is still to in another plan
(`persona_already_commented`) — not for a reply by a Persona in the branch of
the comment on the post it wrote itself (`StudioBoostThread::answersOwnBranch()`),
unless another plan still has it write there.

Approval locks no row of the boost's discussion: a post's purge deletes its
comments — the replies prepared to them going with them — before it lets go
of the boost, an order such a lock would cross. A boost left with nothing to
write is refused; a reply whose comment is purged after approval is cancelled
when it runs.

`StudioPlanSchedule` writes no `create_post`: a comment on the post depends on
no action, nor does a vote on the post or an answer to one of its questions;
a reply to one of the boost's own comments on that comment's action, and a
reply to a comment already there on none — that comment is named in its
payload (`reply_to_comment_id`), and so is a vote on a comment already there
(`comment_id`), on none either. Each vote's `occurs_at` is the start plus its
`offset_seconds`, as a comment's is. The executor casts a vote on the post and
an answer on the post the boost targets ("Votes", under "Running a plan"): a
vote of the Persona's found there already is the action's when it is the
same, and fails it (`vote_conflict`) when it is not, nothing taken back. The executor writes each on the
post the boost targets, in the same lock order as ever (the action, the
Persona's and the post author's `users` rows, the plan, the post, the comment
answered); a reply's comment found deleted, hidden or a reply cancels that
reply alone and its votes (`reply_target_unavailable`), and a comment already
there a vote is on found deleted or hidden cancels that vote alone
(`comment_unavailable`). The post found hidden,
rejected, deleted or purged cancels the action, and then — in a transaction of
its own, the Stop's lock order — everything of the boost still waiting, held,
failed or sent (`CancelStudioBoostForUnavailablePostAction`, `post_unavailable`,
`studio_plan.boost_cancelled`); the dispatcher does the same, before sending
anything, for an approved or running boost whose post took no comments any
more, so a future boost is cancelled at once rather than at its moments. A
post restored afterwards gets nothing of a cancelled boost back. The
commenting and voting limits defer as they do for any plan, keeping the
dates. A boost is Completed once it wrote anything, Cancelled when it wrote
nothing.

The Publication step's Action plan is the final timeline before approval: the
comments already under the post (Existing, Already posted) among the plan's
own actions, each new comment after the start ("After the start · keeps its
past date" for a past start), each reply after the comment it answers
("After E1"), and each vote on a comment already there named by it
("Upvote E1", "After E1"), on approval or at its own moment.

### Beside a release without these votes

A boost's votes on its post, on its questions and on the comments already
under it are new to the schema and to the executor: the `comment_id` of
`studio_plan_votes`, and vote actions that depend on no action. A release
from before them — the one a deploy replaces, or the one a rollback goes back
to — runs the same `ExecuteStudioActionJob`, so its worker never fails to know
the job, leaving the action `dispatched` for recovery ("The dispatcher"): it
runs it, and its executor, which knows a vote only under an action of the
plan's own that is done, fails it `unexpected_failure` with nothing cast. Two
moments let it meet one:

- **A deploy.** `deploy` runs the migrations before it switches `current`, so
  until the switch the release it replaces serves the site and its worker runs
  on the new schema — and writes none of these votes: its editors have no
  place for them, and its approval refuses a vote on a boost's post or for a
  question. From the switch until that worker takes `queue:restart` — sent
  after the health check, and taken once its job in hand is done — a boost
  approved on the new release with a vote due at once (a past start, or a vote
  set at the start) may be run by the old worker. The window is the health
  check and one job long, and only while the executor is switched on.
- **A rollback.** `rollback` moves `current` back and restarts the worker, and
  never migrates: the column, the votes prepared in it and the approved
  actions stay. Every such vote that comes due while the older release runs is
  failed the same way. Its Comment votes editor, saving a boost Draft's comment
  votes, writes only those on the plan's own comments, and the save replaces
  the plan's comment votes whole (`SaveStudioVotesAction`): the votes prepared
  on the comments already under the post are deleted. Nothing of them is cast —
  its approval refuses a Draft that still has any. A schema rolled back by hand
  (`migrate:rollback`) deletes those prepared votes before it drops the column;
  the approved actions keep their comments' ids in their payloads.

Nothing tells one release's worker from another's, so neither moment is closed
in the code; both are recovered by hand. A vote failed so is retried in the
Action queue (Retry) once a release with these votes runs again — every check
of the run asks again, a vote the Persona cast meanwhile the same or in
conflict — and the votes an older editor deleted are prepared again. A failed
vote holds nothing, so another plan of the post may have been approved
meanwhile with the same Persona voting on the same target; while that plan
is still to cast it, the Retry is refused and says which plan, and goes
through once that vote is done or cancelled. Switched
off before a rollback ("The switch"), the executor instead leaves every action
where it is, nothing sent or begun, until it is switched on again on the newer
release.

### Time zone

Every date on Content Studio's screens is shown and typed in the
administrator's time zone (`AdminTimeZone`): the editor asks the browser once
it is drawn and keeps the answer in the session; until then, and for anything
that is no zone, the application's (UTC). A form keeps the zone it was drawn
with, so another tab taking another zone moves no date in it; its date, while
shown as drawn, is the moment it was drawn with — an hour the clocks repeat,
which reads two ways, never moves on a save. Every date is stored, compared
and run in UTC. A local moment a change of the clocks skips is taken as the
one after it.

Comments for a published post start at a moment chosen on the Publication step
or once the plan is approved. The calendar offers **Post published**, the very
moment the post was published, to the second, and lets nothing be taken before
it — the floor `StudioDiscussionValidationRules::boostFloor()` also holds the
save and the approval to, whatever the page sends. Every new comment and vote
is timed forward from the start, so none is dated before the post.

### Later

A boost's comments notify
the post's author as any comment does, at the moment each runs, those not read
yet in one notice (`docs/architecture/notifications.md`). Members' comments are sent to OpenAI as context, by alias
and capped. Comments raise the post's score as any comment does, and an up
vote on a member's comment recognises that member as any member's up vote
does.

## The Publication step

The editor's last step (`resources/views/filament/pages/studio-plan/publication.blade.php`)
is where a Draft is approved and where an approved plan is followed.

**A Draft.** Its publication mode and date, as on every step. What of the plan is
already overdue — its actions whose moment is past by now — said as a count, and
that each runs as soon as the plan is approved, in plan order and each once what
it depends on is done, within its Persona's limits, keeping its planned date
(decision H1: the post, its comments and votes are dated as planned; when each
really ran is kept in the queue). Nothing else is offered for them: running
them at once is the only rule, so the prototype's Spread from now and Skip
overdue are left out. Then whether the plan is ready to approve — every problem
the preflight finds on the plan as it is saved, each with the step that holds it
— and the final publication card: the photo, the title and description, the
author, the category, the date, how many actions the plan holds, the post's
votes and answers and the discussion's comments, replies and votes, each part
with Edit. Beside them the Action plan (`StudioPlanActionPlan`,
`StudioActionPlan`): the preview of exactly what approval writes now
(`StudioPlanSchedule`), from the saved plan — when each happens, its part (the
post's or the discussion's), what it does and after what (C1, C1's replies), its
Persona, when it runs (on approval, or at its own moment) and how it stands
(Ready to run, Scheduled, Overdue) — over a timeline of the two parts, narrowed
to a part and read 25 a page on the server. Nothing of it is written or sent; it
is drawn afresh when another editor on the page saves, and Recalculate draws it
again.

**Review and confirm**, in the footer, approves the plan — only as it is saved:
with anything unsaved on the page (the draft's own values, the post's votes or
the comment votes) it is held back and says so; at a version somebody else saved
since, it is refused with Reload; with anything the preflight finds, it is
disabled and says so. It asks first, with what approval writes: the post's
date, the comments and replies, the votes and answers, how many actions, how
many are overdue and how many wait for later, and whether the executor is on.
Confirmed, it calls `ApproveStudioPlanAction` with the editor's version — a
second press finds the plan approved and writes nothing — and opens the plan
again, closed.

**An approved plan** opens on this step, closed: its mode and card as approved,
and how the publication stands — who approved it and when, its post (published,
dated, when it ran, a link to it), whether the executor runs — over the plan's
own actions as they stand, each with when it ran or why it stopped and a link to
what it wrote, Open in Action queue, and Stop remaining actions. The Action plan
alone reads itself again every five seconds while the executor is on and any
action waits, is sent or runs, and stops once nothing is left to move; a plan
that moves on meanwhile — Running, Completed — tells the editor, whose header
says so.

## The Action queue

Content Studio's Action queue (`StudioActionQueue`, `/admin/studio-actions`) is
the business queue itself, `studio_plan_actions` — never Laravel's `jobs` or
`failed_jobs`. Every action of every approved plan: its publication (a link to
the plan), what it does, its Persona, when it is planned (`occurs_at`), when it
may run (`run_after`), when it finished (`finished_at`), its state by the
queue's own names — Pending, Dispatched, Running, Done, Held, Failed,
Cancelled — and why it stopped, with its details opened in place: its attempts
and deferrals, the action it depends on, and the post or comment it wrote.
Pending, Running, Held and Errors are counted in the header; State, Kind, Plan
kind — the actions of a new post's plan, or of comments for a post
(`?plan_kind=publication|boost`) — and Publication narrow it and a search finds a publication's title, an action's id
or a Persona, on the server, 25 a page (`StudioActionsQuery`). It reads itself
again every five seconds while the executor is on and anything waits or runs.

An administrator's operations, each asked again on the locked rows, the
administrator read afresh — never locked first, as a run locks its action
before the approving administrator's row:

- **Retry** a failed action (`RetryStudioActionAction`): pending again, its
  attempts and deferrals counted afresh, its dates as they were; every check
  of the run asks again, so a vote still in conflict fails again rather than
  taking anything back. Never an action done or cancelled, nor one whose parent
  is not done. Nor a vote another approved or running plan of its post — a
  boost of it, or the publication that made it — was given since and still has
  waiting, held, sent or running, by the same Persona on the same target: the
  post, the same rating question, or the same comment
  (`StudioBoostCastVotes::scheduledElsewhere()`, `vote_already_scheduled`). A
  vote failed holds nothing, so that plan's approval did not find it; run
  again, the two would compete, and which the site kept would depend on which
  ran first. The Retry says which plan holds it, and goes through once that
  vote is done or cancelled. The vote's Persona's `users` row is locked, after
  the action's, before this is asked: an approval with a vote of that Persona
  locks the row before its preflight, so either the Retry finds that plan or
  the approval finds the vote pending again.
- **Resume** a held action (`ResumeStudioActionAction`): pending again, the same
  way; a Persona still restricted holds it again.
- **Cancel** an action not yet run — pending, held, failed, or sent and not yet
  claimed — asked first (`CancelStudioActionAction`): cancelled for good,
  `cancelled_by_administrator`, its branch with it (`parent_cancelled`), the
  plan settled. Never an action done, so nothing published is taken back, nor
  one a worker runs; a job sent before claims nothing.
- **Stop remaining actions** of an approved or running plan, from its
  Publication step and asked first (`StopStudioPlanAction`): every action of it
  not yet run cancelled, `cancelled_by_administrator`, in ascending id order,
  then the plan settled — Completed when its post was published, Cancelled when
  it never will be. A published post, and the comments and votes already
  written, stay; a run already claimed finishes, and nothing follows it. Nothing
  goes back to a draft.
- **Switch the executor** on or off, asked first (`SwitchStudioExecutionAction`,
  see "The switch").

Retry and Resume wake the dispatcher, so the action runs now rather than at the
next minute. Each refusal — the action moved on meanwhile, gone, or its parent
not done, a vote another plan is still to cast there, the administrator no
longer allowed — writes nothing and says why.

## The photo

The photo is an ordinary post image owned by the administrator who uploaded
it, never by the author, so changing the author leaves it as it is. While a
plan points at it, the media audit counts it as used and no Release or purge
removes it; replacing it, taking it off or deleting the Draft releases it to
the ordinary media lifecycle. See "A publication plan's photo" in
`docs/architecture/media.md`.

## Photo analysis

A Draft's saved photo is described by OpenAI in the same request that writes
the post's title and description options ("Post text suggestions"): one
request with the photo — a video or an animated GIF shown as frames of
itself ("A video or GIF" below) — written for the editors and the thread,
never shown to visitors. A photo's first request is made by the editor's
Post step the moment the photo is stored on the Draft; a video's or a GIF's,
the moment the media queue has made it Ready (`AnalyseReadyStudioMediaAction`),
since only processing makes the master its frames are taken from, and the
poster; any other is asked for by an administrator, through Re-run analysis,
Try again, Write again or Generate post on the Post step. Every request is a
separate, paid call, and nothing is sent while
generation is not configured.

### What is kept

One row per plan in `studio_plan_image_analyses` (`StudioPlanImageAnalysis`),
deleted with the plan — the status row of the post's request:

| Column | Contract |
| --- | --- |
| `studio_plan_id` | the plan; unique, cascades on delete |
| `source_image_asset_id` | the photo the row is about; a plain indexed id, no foreign key |
| `status` | `StudioImageAnalysisStatus` of the latest attempt: `queued`, `running`, `completed`, `failed` |
| `attempt_id` | the latest attempt's UUID, new for every attempt; unique |
| `error_code` | `StudioImageAnalysisError` of a failed attempt |
| `result` | the last valid `StudioImageDescription` for the photo, as JSON |
| `model`, `request_id`, `input_tokens`, `output_tokens`, `total_tokens`, `latency_ms`, `finished_at` | the call that gave that result |
| `requested_at`, `started_at` | the latest attempt's |

The row is about the photo it names. When the plan's photo is replaced or
taken off, the row describes nothing current — the new photo is simply not
analysed yet — and nothing is written to say so: the editor compares the two
ids. `source_image_asset_id` holds nothing: it is no foreign key, and
`MediaReferenceChecker` does not count it, so a replaced photo is released and
purged by the media lifecycle exactly as before.

A photo with no row, or a row about another photo, is *not analysed*. A
re-run of the same photo keeps its last result, with the call that gave it,
until a new one replaces it — also through a failed attempt, whose failure is
the row's status and error code alone — and that result stays the photo's
analysis meanwhile (`StudioPostTextContext::complete`): the thread is still
written from it, and the options written with it stay usable, while a re-run
is on its way or after it failed. An attempt for another photo clears it. Only the
validated description and the call's metadata are stored — never the image,
its base64, the prompt, the API key or the provider's raw answer. The title
and description options the same call wrote are kept as a batch of their own
("Post text suggestions").

### The response contract

The analysis is the `analysis` of the post's answer, strict Structured Output
against `StudioImageDescription::schema()`: an object with exactly these
fields, every one required, an empty string or list when nothing applies.

```json
{
  "summary": "string",
  "subjects": ["string"],
  "actions": ["string"],
  "setting": "string",
  "composition": "string",
  "notable_details": ["string"],
  "visible_text": ["string"],
  "uncertainties": ["string"],
  "viewer_notes": {
    "presentation": "string",
    "body": "string",
    "face": "string",
    "hair_and_style": "string",
    "pose_and_mood": "string",
    "about_her": ["string"],
    "in_scene": ["string"]
  }
}
```

`summary` is one or two sentences on what the photo shows; `subjects`, the main
visible people, animals and objects; `actions`, what is visibly happening;
`setting`, the visible place; `composition`, framing, viewpoint, light and
focus; `notable_details`, small visible details; `visible_text`, text readable
in the photo, as written; `uncertainties`, what the photo leaves unclear.
`viewer_notes` is what a visitor of the site notices: how the person presents,
body and figure, face, expression and where she looks, hair, makeup, clothes
and accessories, pose and mood; `about_her`, the things about her a visitor
notices first, and `in_scene`, the things around her that stand out. The
thread's slots are hooked on those two lists ("Discussion generation"). The
request for a video or GIF also asks, and requires, `viewer_notes.motion`:
what moves across its frames, and how (`StudioImageDescription::schema(true)`,
`motion()`); a photo's request has no such field.

An answer is kept only when its analysis has exactly those fields and types
and a summary that says something — and, from the post's request, viewer
notes, with `motion` exactly when the request showed a clip's frames
(`StudioImageDescription::from()`). Lengths are the code's to keep, never
said in the instructions: a summary past 600 characters, or another text past
400 — `motion` among them — is cut at a word; a list keeps its first 12
entries, each on one line and cut at a word to 200 characters, an empty one
left out; a control character becomes a space. A paid answer is never thrown
away for being too long. A description stored before the post and its photo
were one request has no viewer notes, keeps its hash, and is still a
description: a thread written from it has no hooks. A photo's description has
no `motion` and keeps the hash it always had; a clip's hashes with it. Nothing is
recovered from prose or a Markdown fence.

### Requests, the job and the result

| Class | Does |
| --- | --- |
| `RequestStudioImageAnalysisAction` | queues an attempt for the photo the editor showed |
| `AnalyzeStudioPlanImageJob` | the one request to OpenAI, from the queue |
| `StartStudioImageAnalysisAction` | the job's claim: `queued` → `running`, for its attempt id only |
| `CompleteStudioImageAnalysisAction` | keeps the analysis and the batch of options while they still describe the plan's photo |
| `FailStudioImageAnalysisAction` | ends an unfinished attempt with its reason |
| `StudioPostBriefs`, `StudioPostBrief` | what the request carries, decided in code ("Post text suggestions") |
| `OpenAiStudioPostWriter` (`StudioPostWriter`) | the Responses API call and the reading of its answer |
| `StudioAnalysisImageReader` | reads what is sent: the stored photo, or a clip's frames — its poster when they cannot be taken (`media()`) |
| `StudioAnalysisFrameReader` | takes a video's or a GIF's frames, within their time budget |
| `StudioAnalysisMedia` | the photo or the frames, and what the request says of a clip |
| `StudioClock` | the monotonic clock the job and the frames count their time on |

A request asks `manage-studio-plans`, then locks the administrator's row and the
plan (`LocksStudioPlanDraft`) and its analysis row, and checks on them that the
administrator may still manage plans, the plan is still a Draft, its photo is
still the one the editor showed, and generation is configured. It writes
nothing of the plan — not a field, not `lock_version` — so an analysis never
makes a save of the texts stale, and a save of the texts never makes an
analysis stale. The job is dispatched after the commit and carries only the
analysis id and the attempt id.

No paid call is made twice by accident. While an attempt for the photo is
queued or running, asking again starts nothing — a double click and a second
administrator get the same attempt. Once the photo has a result or a failed
attempt, a new one starts only when the administrator asks to replace *that*
attempt (Re-run analysis, Generate and Try again send the attempt id on
screen): two administrators re-running the same result start one, and a
re-run of a result somebody has already replaced starts none. An attempt still
queued or running `stale_after_seconds` (180) after it was requested or started
is taken as lost — its worker died, or no worker took it — and may be replaced
the same way; its job, should it still arrive, finds nothing to claim.

The job claims its attempt before anything else, so a redelivered job — or one
of an attempt replaced since — sends nothing. It then checks the plan as it is
now: still a Draft, still that photo, generation still configured. It reads the
photo — the `post_feed_1280` variant when there is one that can be read, the
normalized master otherwise, through `MediaStorage` by the asset's disk and
path, at most `max_image_bytes`, JPEG, PNG or WebP by its own signature, the
stream closed whatever happens; a video's or a GIF's frames ("A video or
GIF") — makes the brief, and sends the photo or the frames inline as base64
data URLs, never a link to them. No transaction is open while it waits. Its
timings nest inside the queue's: job 80 s (`tries = 1`, `failOnTimeout`),
Redis `retry_after` 90 s. One clock counts from the job's start: a clip's
frames take 5 s at most, and the request is given what the job has left once
the photo or the frames are read and the brief made, 5 s kept back, 70 s at
most — and is not sent at all with less than 15 s. It is never retried:
whether to try again is the administrator's choice.

`CompleteStudioImageAnalysisAction` locks the plan, then the analysis row, and
keeps the analysis — and writes the batch of options, completed, with the same
call's metadata — only when the plan is still there and a Draft, its photo is
still the attempt's, and the attempt is still the latest and running. A photo
replaced or taken off meanwhile, or a plan past its Draft, ends the attempt
(`stale_image`, `plan_closed`) and drops both; a plan deleted meanwhile leaves
nothing to write. The plan itself is never written.

### A video or GIF

A video or an animated GIF that processing has made Ready is shown to the
request as frames of itself, so the analysis and the texts see it move
(`StudioAnalysisImageReader::media()`, `StudioAnalysisFrameReader`). One not
Ready — still processing, or failed — has no master yet, its asset pointing
at the original as it arrived: no frame is taken of it, it is read as a photo
is, and with no picture of it to send the attempt ends `image_unavailable`,
nothing paid for; the analysis is asked for again once it is Ready
(`AnalyseReadyStudioMediaAction`).

- **Which frames.** Four to six: one for every five seconds of the clip — four
  for twenty seconds or less, five up to twenty-five, six for a longer one —
  spread evenly from a twentieth of the way in to as far from the end, past a
  fade in, a title card or a fade out. A 24-second video gives five, at 1.2,
  6.6, 12, 17.4 and 22.8 s. A seek gives the first frame at or after its
  moment, so a clip of few frames a second can give the same frame for two
  moments: processing keeps a master's own rate up to 30 frames a second
  (`-fpsmax 30` caps it, never raises it), so a GIF of two frames a second
  has a master of two frames a second. A frame the same, byte for byte, as
  the one before it is left out, and only different frames count. Picking
  them in one run with a select filter instead would decode the whole clip —
  longer than the budget for a long video — where a seek decodes from the
  keyframe before its moment.
- **How.** From the processed master, by the very ffmpeg run that takes a
  content classifier's frames (`VideoTranscoder::frame()`, through
  `FfmpegInput`'s whitelists), as JPEGs no larger than 1280 on either side —
  the feed's own size — each kept only within `max_image_bytes`. The master is
  copied from the storage's own stream a megabyte at a time, and the frames
  written, into a directory of the run's own inside the
  worker's (`WorkerTemporaryDirectory`, `studio-frames`), removed in a
  `finally` however the run ends; one a killed job left behind is cleared by a
  later run after ten minutes. The frames live in memory for the one request:
  never stored, never variants.
- **Time.** The frames have 5 s in all, the copy counted in: a copy still
  going when they run out is given up, with no frame; each ffmpeg run is
  bounded by what is left of them, none starts with less than a second left,
  and a frame ffmpeg cannot take, takes too long over, or a signal stops is
  left out. The request is then given what is left of the job's 80 s, 5 s kept
  back, never more than its own 70 s and not sent at all with less than 15 s.
  The job and the frames count on one monotonic clock (`StudioClock`, hrtime)
  from the job's start, so a wall clock set back or forward changes no budget.
  Frames that take their whole 5 s still leave the request its 70 s; anything
  slower before it shortens the request rather than running the job past its
  timeout.
- **What the request carries.** After the data block, a line saying what the
  frames are — “The next 5 images are frames of one 24-second video, in the
  order they play.”, or “… animated GIF …” — then the frames in that order.
  The data opens with `media: {kind: "video" | "gif", seconds, frames,
  sound}` (a GIF never has sound). For a clip only, the instructions say what
  `viewer_notes.motion` is (`OpenAiStudioPostWriter::MOTION_NOTE`) and
  describe how people title a clip — now and then by what moves or how it
  plays (`CLIP_NOTE`) — a description, never a rule, and no list of words,
  in words that hold whether or not the register is said.
  The analysis card lists the motion as Motion.
- **The poster instead.** With fewer than two frames — ffmpeg missing or
  failing, the master unreadable, no length known, the time up — the poster's
  feed-sized picture is sent as a photo is, with no `media` and no motion, and
  `studio.image_analysis.frames_unavailable` is logged as a warning.
- **The thread.** When the analysis it is written from says what moves, a
  clip's thread request carries what the clip is in its post (`media: {kind,
  seconds, sound}`) and, in its instructions, a line describing how comments
  under a clip are (`OpenAiStudioThreadWriter::CLIP_NOTE`). An analysis of
  the poster alone, or one written before clips were shown as frames, says
  nothing of what moves, and its thread is told nothing of the clip.

The sample library cannot tell which samples came from posts of videos, so a
clip's title and comment slots are drawn as a photo's are.

### Errors

`StudioImageAnalysisError`, each with the sentence the editor shows:
`not_configured`, `image_missing`, `image_unavailable`, `authentication_failed`
(HTTP 401, 403), `rate_limited` (429), `provider_timeout` (408, 504, a timed-out
connection), `provider_rejected` (another 4xx), `provider_unavailable` (5xx, no
connection), `provider_refused` (a refusal), `invalid_provider_response` (a
response that is not `completed`, has no single `output_text`, whose analysis
is not a valid description with viewer notes — with motion exactly when the
request showed a clip's frames — or that has no usable title),
`stale_image`, `plan_closed` and `unexpected_failure` (the job itself failed or
timed out, or the queue could not take it). A failure changes nothing of the
plan or its photo, and keeps the last result for the photo.

### Configuration

`config/content_studio.php`: the integration in `image_analysis` — its own
settings, apart from the translation engine's; `TRANSLATION_OPENAI_API_KEY` is
never read here — and the post's request in `post_generation`:

| Setting | Source | Default |
| --- | --- | --- |
| `image_analysis.enabled` | `CONTENT_STUDIO_OPENAI_ENABLED` | `false` |
| `image_analysis.api_key` | `CONTENT_STUDIO_OPENAI_API_KEY` | none |
| `image_analysis.model` (the sample library's) | `CONTENT_STUDIO_OPENAI_MODEL` | `gpt-6.2-sol` |
| `image_analysis.base_url` | `CONTENT_STUDIO_OPENAI_BASE_URL` | `https://api.openai.com/v1` |
| `image_analysis.max_image_bytes` | config only | 8 MiB |
| `image_analysis.stale_after_seconds` | config only | 180 |
| `post_generation.model` | `CONTENT_STUDIO_OPENAI_MODEL` | `gpt-6.2-sol` |
| `post_generation.connect_timeout`, `timeout` | config only | 5 s, 70 s |
| `post_generation.max_output_tokens` | config only | 4000 |
| `post_generation.title_options`, `description_options` | config only | 10, 3 |

The post's model and the thread's (`discussion_generation.model`) are two
settings, so either can change without the other; both read the one
variable until a target needs them apart. No temperature is sent: the models
take none, and variety comes from the input — slots of real samples, the
details of the photo and what the site already says.

The four variables are declared in `infrastructure/config/environment-contract.json`
(section Content Studio AI, the key sensitive and blank) and so in every
target's environment template, and the deploy's contract check asks each
target's `shared/.env` to declare them — the key may stay blank. The key lives
only in that file: never in the repository, a workflow or a GitHub secret.
`gpt-6.2-sol` is what new targets' templates — and the config fallback, when
the variable is unset — give; a target that already has a `shared/.env` keeps
the `CONTENT_STUDIO_OPENAI_MODEL` written there. Generation is off until a
target sets `CONTENT_STUDIO_OPENAI_ENABLED=true` and a key; while it is off,
or the key is blank, the application, its workers and the admin run as
before, nothing is sent, and the editor says “Photo analysis is not
configured.”

### Logs

`DomainLogger` events `studio.image_analysis.requested`, `.started`,
`.completed` (with how many titles and descriptions it kept), `.failed` and
`.discarded` (a job that claimed nothing, or a result dropped because the plan
changed), with the plan id, the attempt id, the status, the error code, and
the call's model, latency, HTTP status, tokens and `provider_request_id`; and
the warning `.frames_unavailable` (a clip shown by its poster), with the
asset id, its type, the frames taken and the class of what failed. Never the
key, the image, the prompt, the description, the texts or the provider's
answer.

## Post text suggestions

A Draft's title and description options are written from its photo, in the
one request that analyses it ("Photo analysis"): ten titles and three
descriptions, in the plan's language (`studio_plans.language`, the project's
default until given another). They are options, never the post's texts:
choosing a title or a description puts it in the editor's final field,
unsaved, and the plan's `title` and `description` change only with Save
draft. Nothing written ever replaces a final text. There is no tone and no
author's voice: the poster is a regular of the site who found the photo and
shares it — not the person in it — so a title talks about her, to the
visitors, or just labels the photo.

### What the request carries

The code decides everything but the words (`StudioPostBriefs`):

- **Title slots.** Ten, each the profile of a random kept title of the sample
  library (`StudioSamplesQuery::pick()`) in the post's language — of any
  language when it has too few, the built-in profiles
  (`StudioBuiltInProfiles`) filling what the library still lacks: what it does, what it
  is about, its form, its tone (`StudioSampleLabels`) and `length: about N
  words`, the sample's words a fifth fewer to a quarter more. A slot about
  her body, face, hair, clothes, pose or gaze is hooked on “a detail about her
  you noticed — a different one for each such slot”. Never the sample's text.
- **Description slots.** Three lengths drawn from 3, 5, 8, 12 and 18 words.
- **Real titles.** Twenty-five kept titles of the library in the post's
  language, of any language when it has none, to show how people here write.
- **Verified adults.** Content Studio's own media are always of verified
  adults (docs/architecture/studio-personas.md “Verified adults”), so their
  brief takes the library as it is. For a member's post — a boost's analysis
  — no title slot is horny, a proposal or about her body (`breasts`, `butt`,
  `legs`, `figure` — `StudioSlotProfile::needsVerifiedAdults()`): a neutral
  built-in profile stands in for each such sample, and no such real title is
  shown — left out by the draw itself (`StudioSamplesQuery::pick()`,
  `neutralOnly`), so the real titles are the post's language's neutral ones
  whenever it has any.
- **What the site already says** (`StudioSiteMemoryQuery`): the titles of its
  latest hundred posts — published posts and Studio plans not all posted yet
  — told as `recently_used_titles`; a title is held against exactly those.
  They are not filtered for a member's post: they are a list of what not to
  repeat, never an example.
- **The clip.** For a video or GIF shown as its frames, `media` — its kind,
  length, frames and sound — first in the data ("A video or GIF").

The instructions are the agreed text (`OpenAiStudioPostWriter::INSTRUCTIONS`)
with the site's name, its profile (`StudioProjectProfile`) and the post's
language filled in. The profile is the one an administrator writes in
Project settings › Feature flags › Content Studio
(`project_settings.content_studio_profile`, `{site}` in it filled with the
site's name); while there is none, “{site} is a photo-rating site where
people post photos, rate them and comment.” For Content Studio's own media,
always of verified adults, with no setting to say so or switch it off, the
profile says so in one more sentence and the instructions carry the site's
register — “People here say tits, boobs, titties, and react to her, not to
how the photo was taken.” — and titles are written “the way people really
title posts on adult forums”. A member's post, which no administrator
uploaded, has its analysis asked with titles written the way people title
posts “on forums” and closing lines that open with “Nothing sexual about the
person shown.”; its thread's instructions say so too, unless the
administrator checked that everyone shown is an adult. Two lines close every instruction, whatever else: “Never sexualise a minor,
or anyone the photo or the data suggests may be one.” and “Nothing about
force or lack of consent.” There is no list of words and no number of words
in them; the data goes in a block of its own after the instructions, `<` and
`>` escaped.

### The answer

One request to the Responses API: `store` false, no conversation, tool or web
search, the answer required as strict Structured Output named `studio_post`
(`OpenAiStudioPostWriter::schema()`): the analysis, then one text for each
title slot and each description slot, named by its slot. The model writes
clean text; the code types each title as the sample its slot was made from
was typed (`StudioTitleSlot::surface()`): starting in lower case when the
sample did, ending in its emoticon (`;)`, `:3`, `<3`, `:)`, `:P`, `xD`) when
it had one, never ending in a full stop. A title that is not a post title (3
to 120 characters on one line, an empty one never made one by its emoticon) or
one the batch already has is left out. So is one that shares a run of three
words with a title the site already has (`StudioRepetition`, every language
alike) — but when that would leave no title at all, the batch keeps those
repeated titles rather than none. The model is never asked again for a title: a
batch is ten options of which one is chosen. A description is kept within a
post description's bounds, each once; a batch may have none, as most posts
do.

### What is kept

A batch per request in `studio_plan_text_generations`
(`StudioPlanTextGeneration`), every batch of a plan kept, deleted with the
plan: its photo, the hash of the analysis the same request wrote
(`source_analysis_hash`), its titles and descriptions, the language they were
written in (`language`, the plan's when the request was made; none for a batch
written before it was kept), the request's attempt id and the call's metadata,
written completed by `CompleteStudioImageAnalysisAction` with the analysis. The
language is the plan's as the job reads it when it makes the request, never as
it was when the request was asked for. A batch written in another language
than the post's now (`writtenInOtherLanguage()`) is neither shown nor used: the
editor says what language the options were written in, and writes them again
in the post's (see "The editor"). A batch belongs to
the photo and the analysis it names: the editor lets an administrator use
only the completed batches whose image id and hash match the plan's photo and
that photo's analysis now, in the post's language, and shows the newest of
them — a new batch takes the place of the one before in view, while every
earlier one stays stored. Since each request writes the analysis again, a
batch of a language chosen back after the post was written in another is no
longer its analysis's, and is not shown again: the post is written again in
that language too. A
batch written before the post and its photo were one request keeps its
status, error code and hash as history, and is shown while its hash is the
analysis's. Only the validated texts and the call's metadata are stored —
never the prompt, the analysis sent, the API key or the provider's raw answer.

### Errors and configuration

Those of the post's request ("Photo analysis"). While generation is off, or
the key is blank, nothing is sent and the editor says “Post generation is not
configured. The post can still be written by hand.” — the Post step works as
before. No key is in the
repository, and tests send nothing to OpenAI.

## The editor

Administrators work with plans in Content Studio › Publications & plans (`StudioPlanResource`): a list read
through `StudioPlansQuery`, a new publication and a publication's editor in three steps — Post, Discussion and
Publication — described in `docs/design/admin/design-contract.md`. The Post step is the whole post on one page,
its Media & texts tab, in the order a post is made: the post's language and author; then, side by side on a desktop's
screen and one over the other below it, the photo or video with its analysis folded under it on the left, and the
post's text on the right — Generate post, the title options over the final title beside the description options over
the final description where its half is wide enough, one pair over the other where it is not, and the source — then
the category, tags and answers. Every post written from its media — the first or again, in any way — looks the same
while it is: the options lists wait over placeholders, the options already there kept aside and out of reach —
refused on the server too — the analysis line, drawn again as the request starts and ends, waits as for a re-run,
and while the request is on its way (never while a language just chosen settles) the final title and description are
read-only (the `rgStudioPost` store's `writing`, which `StudioPlanImageAnalysisCard` is read again by), until it
lands — its options in their place — or fails — the options before back, usable; its
Votes tab is the post's
votes. Comments for a published post are listed by their post: its title, found by the search too, and its picture,
which the With image and Without image filters read — loaded once for the page. Each row is chipped with its kind,
New post or Comments for a post, and the Kind filter narrows the list to one of them (`?kind=publication|boost`),
kept in the address as State and Image are. The pages hold no rule of their own:

- A new publication exists once Create draft runs `CreateStudioPlanAction`, which an untouched editor may do too —
  or once its first photo arrives, which makes one Draft, empty but for its author, to keep the photo on. The page
  starts with an active Persona drawn at random as the author (`startAuthorId`) — one whose own language is the
  project's default, the post's until another is chosen; one who writes it besides only when none is, and any
  active one only when nobody writes it — the page's starting value rather than a change, which Discard comes back
  to; Pick at random in the author picker draws another the same way, in the post language's tiers. The author
  picker lists the Persona whose username the search is exactly first, then the tiers, each newest first and each
  with the languages it writes in its line, and anyone after them, who may still be chosen by hand. The page
  remembers the plan it has (`planId`): later photos replace that plan's photo, and Save draft writes the texts to
  it through `UpdateStudioPlanAction` rather than making another, then opens the plan's editor on the step the page
  was on, going on there with what asked for the save (`CreateStudioPlan::RESUME`: Generate tree, the thread of
  Generate post, Generate post, or Write again).
- Save draft runs `UpdateStudioPlanAction` when the texts, the language or the settings changed. The photo is no
  part of the draft: one chosen from the computer — picked or dropped — or imported from a link or a social post is
  stored the moment it arrives through `SetStudioPlanImageAction`, and Remove from draft runs
  `RemoveStudioPlanImageAction` at once. Each is its own transaction, handed the version the editor last read or
  wrote, which the page then takes from the plan; the texts on screen stay as typed and as unsaved as they were, so
  the next Save is no conflict with the photo, while a photo from an editor drawn before somebody else's save is
  refused like any stale save. None waits for a file inside a transaction, and an upload reported twice is stored
  once.
- A photo from a link is downloaded by `StoreImportedImageAction::download()` — the importer's own safeguards,
  no client of the page's — passed in as `ImageInputSource::UrlImport`, and its temporary file removed with
  `cleanup()` whatever happens. A social post's image is found first by `ImportFromUrlAction`, the site's own
  import, and downloaded the same way. The browser sends a link only once it is a whole address and typing has
  paused, and the same address is never fetched twice running. The link is the photo's; the post's `source_url`
  is set apart.
- A photo is shown through `PostImagePresenter::assetThumbnailUrl()` in the list and `assetPreviewUrl()` in the
  editor — a variant on disk when there is one, the master otherwise — without a post to show it through.
- Delete draft runs `DeleteStudioPlanDraftAction` with the version the page showed.
- A stored photo's analysis is asked for at once through `RequestStudioImageAnalysisAction` — a new attempt for
  the new photo, so nothing of the one before is shown for it, and a result of an earlier attempt that still
  arrives finds nothing to claim. Not configured, or refused, it is not asked for, and the photo stays stored.
- Photo analysis — What the model sees — is a component of its own at the foot of the media card
  (`StudioPlanImageAnalysisCard`), folded to one line that says how far it has got and what needs the admin — a
  failure with Try again, a photo changed elsewhere with Reload — and opened in the browser for the rest, a native
  fold (`details`) that a plan past its draft, whose step disables its controls, opens too; about the saved
  photo the editor shows: Re-run analysis and Try again run `RequestStudioImageAnalysisAction` — the post's
  request, which writes the title and description options with the analysis — apart from Save draft and
  touching nothing of the draft. It alone is read again every few seconds while an attempt is queued or
  running — whether its line is on screen or not — and stops when it ends. While a new photo is on its way it
  says so — Uploading photo…, Processing photo… or Importing photo… — and shows nothing of the one before; a photo
  changed elsewhere is said to be, with Reload.
- **Generate post** and the title and description options are a component of its own
  (`StudioPlanTextSuggestionsCard`), about the saved media the editor shows, in the Post text card under the media:
  drawn in the places the page keeps for them (`@teleport`, into `wire:ignore` places) — Generate post in the card's
  header, the titles over the page's own Final title and the descriptions over its Final description — so the final
  fields stay the page's whatever media the component is drawn afresh for. Generate post runs
  `RequestStudioImageAnalysisAction` for that media — replacing the attempt on screen, or waiting for one already
  on its way, so no paid request is made twice — and waits for it (`awaiting`, locked); once the request has
  written the options, the card says so to the plan's editor (`WRITTEN_EVENT`, with the attempt), which puts the
  first title the request wrote in the draft's Final title when none is typed or chosen — or in place of the one an
  earlier Generate post put there, still as it put it (kept on the server, `FILLED_TITLE_SESSION`, forgotten once a
  title is chosen) — as choosing it would, only from a batch of the media and the analysis the plan has now,
  and has the thread asked for: the draft saved first when it has changes (`save('thread')`, the way Generate tree
  saves it; on a new publication in place, the page staying where it is, nothing left for an editor that may never
  open), then the discussion's editor told to generate without asking again
  (`StudioPlanDiscussionEditor::GENERATE_EVENT`), as many comments in the mood its settings ask. Not asking again
  is never the browser's to say: the page keeps its word for the plan on the server
  (`StudioPlanDiscussionEditor::confirmFor()`, taken once), for the discussion as it was then
  (`discussionFingerprint()`) — a comment saved before the thread is asked for makes it no word — and without it the
  discussion's editor asks as Generate tree does. The thread replaces the discussion's comments only when Generate
  post asked first (“Write the post again?”) — the card keeps on the server the attempt it was answered for and the
  comments the question showed (`StudioPlanTextSuggestionsCard::REPLACES_SESSION`), taken by that attempt alone,
  never moved to a newer one, and no word once a comment changed; Write the thread again's answer is for the
  comments its question showed too; media just kept on the page goes the same way once its own
  request — asked the moment it was kept, or by the media queue for a video, once processed — has written
  (`keptMediaId`, the card's `afterMedia`), and replaces no comment: with comments, the post stays written and a
  toast says to write the thread on the Discussion step. Media found on the plan when the page opens goes on to
  nothing. No thread is asked for options written in another language than the post's now, nor for a title that is
  an option of a batch written in another: a thread is never written for a title in another language. A thread
  the plan can no longer take in — written for the post as it was before a save, a new analysis or a change of a
  Persona, refused when it was kept or when it was to be taken in — is said on the Post step to be out of date,
  with Write the thread again, so a paid thread is never lost unseen. All of it happens while the editor is open: the
  card, drawn once with the page and hidden on the other steps, is read again every few seconds while the request
  or the thread is on its way, whichever step is on screen, and only then; a request failed or replaced by another
  media goes on to nothing, and so does one that wrote its options in a language the post no longer has. A
  language chosen on a new publication before its first media made its Draft is saved with that media — alone,
  the rest of the plan as it is saved, what is typed staying unsaved — before its post's request is asked for, the
  two writes said to the page's other editors as one move (`VERSION_EVENT` with `writes`,
  `StudioPlanDiscussionEditor::isOneMove()`, two at most) so they stay with the plan; one whose save was refused is
  saved first by Generate post (`save('post')`). A request of the options alone on its way is joined by Generate post, never
  paid for twice; with the thread's request not configured, Generate post is off and Write again still writes the
  options. Write again writes the options alone — the analysis with them, a paid
  request, no thread — and Try again does after a failure. The card shows the newest batch written for the media
  and the analysis the plan has now, alone; a new one takes its place, the earlier ones staying stored. No
  description comes first among the descriptions, in use while the draft has none, so a post's description may
  stay empty, as most posts' are. Choosing a title, a description or No description — each with the batch shown —
  checks on the server that the batch is still the photo's and its analysis's, in the post's language, and hands the text to the editor (`use-studio-suggestion`), which
  sets its final field as typing would: unsaved, counted among the unsaved changes, editable, and saved only by
  Save draft. A batch written in another language than the post's is never shown: the lists say what language
  the options were written in, with Write in the post's language.
- The post's language is chosen on the Post step from the languages the site offers (`LocaleManager::enabled()`),
  the project's default first, and the plan's own — as the page was drawn, as saved and as chosen — when the site
  no longer offers it, marked. Chosen, it is taken at once (`updatedPostLanguage()`, whose `followLanguage()` asks
  `StudioAuthorForLanguage` — it only reads — who the author is to be, and keeps the choice by hand, the field and
  the toast its own): an author — saved or chosen and not saved yet — whose own, first-listed language it is not
  gives way, unless the administrator chose it by hand on the page (`authorChosenByHand`; never the saved author,
  nor one drawn at the start, at random or by an earlier change) and it writes the language at all. It gives way to
  the plan's saved author when the language is that one's own, or else to an active Persona drawn from those whose
  own language it is, those that write it besides only when none is left — within each, one with no vote saved on
  the post first, so the post votes need not be made again for an author among their voters; an author that writes
  it besides is never swapped for another that only writes it besides — a change like any other until Save draft,
  and a toast says who ("Author changed to @…, who writes …"); when no active Persona writes it, the author stays.
  A publication's language is saved on the
  plan the moment it is chosen, alone (`SetStudioPlanLanguageAction`), against the version the page holds, which
  it then takes and says to its other editors (`VERSION_EVENT`), so the next Save draft is no conflict; whatever
  else is typed stays as typed and unsaved. A save refused — somebody else saved meanwhile — is said as every
  conflict on the page is ("Someone saved this draft after you opened it, so the language wasn’t saved.", with
  Reload), the language staying chosen and unsaved. A boost's language waits for Save draft as before. The
  combobox sends the language as a call carrying it (`chooseLanguage()` on its `choose`, the field bound with a
  plain `wire:model`), never as a live field: Livewire lets one live field's request take the place of another
  still on its way, sending it again from the page as it was before, so a language — or the author search typed
  after it — would be sent from a version the page's own save had already left. A call waits for any request on
  its way, and a live search waits for it; carrying its language, it is never undone by an answer that arrives
  meanwhile and puts the field back in the browser. The page goes on from its own saves all the same: each language save of a page (`pageKey`, one
  per page drawn) is kept by plan and page in the cache, from the version it was made from to the one it left,
  one save of a page at a time (a cache lock), so a request sent again from the page as it was starts from where
  the page's own saves brought the plan, takes that version and says each of those saves to the other editors as a
  move of its own, from the version they still hold, marked as a language save (`language` on `VERSION_EVENT`):
  only such a move may find the plan already past the version it says — the page may have saved its language
  again before an editor hears of it — every other must find it exactly there, so a later write by another page
  is never taken for it. Any other write since — another tab's, another administrator's — is still refused and
  said as a conflict, the language already the plan's or not (`SetStudioPlanLanguageAction` brings the page's plan
  up to date even when it writes nothing, so a save made meanwhile is seen).
  `SetStudioPlanLanguageAction` writes nothing for a plan in that language already, whatever its version. A known
  limit: a tab the browser duplicates carries the page as it was, `pageKey` and all, so the two tabs share their
  own saves — neither takes the other's language save for somebody else's.
- **The post written again in the language chosen.** The page tells the post's card the language was saved
  (`StudioPlanTextSuggestionsCard::LANGUAGE_EVENT`, with the language saved); the card waits until it has stayed
  chosen for `LANGUAGE_SETTLES_MS` (2.5 s) — every change starts the wait again, so going through the list sends
  nothing, and a quick run through three languages writes in the last one only — the browser asking once it should
  have settled, the card's poll after it. Nothing of the post goes on meanwhile, and nothing is ended or asked for in
  a language the plan no longer has once the wait is over: the one it has now — saved since by this page, by
  another, or with a word that never reached the card — is waited for to settle in its turn. A page drawn again
  within the wait writes nothing by itself: its lists say what language the options were
  written in, with Write in the post's language. Once it has settled, threads on their way in another language,
  for other media or from another analysis, are ended (`EndOutdatedStudioThreadsAction`);
  then (`rewrite()`) a post's request on its way is waited for, never a second asked for beside it — the one the
  card waits for to chain on (Generate post's, media kept's), still waiting when the language was chosen, reads
  the language when it is sent, so it writes in the new one and goes on as the request it is; one that wrote in
  the language before goes on to nothing; and one the card does not wait for — Write again's, another tab's — is
  only waited out, never taken for the post written again: no thread follows it. Then, when none of the media's
  options for its analysis is in the post's language — looked at as the lists show them, a batch that kept no
  language being the project default's — they are written again — the analysis with them, one paid request,
  waited for — and the thread follows; only an attempt the post written again queued itself
  (`RequestStudioImageAnalysisAction::queue()` says so) carries its word (`REWRITE_CACHE`, bound to that attempt
  and to the page the language was chosen on, `pageKey`), and it goes on from that attempt alone: one that takes
  its place — Write again, Try again, another tab's — or a failure ends the word, no thread following. By that word
  the card also knows its own attempt when the answer that asked for it never reached the page — Livewire drops a
  poll's answer for a call made while it is on its way, as the browser's own call once the language has settled may
  be — and waits for it as if it had (`check()`). The word is kept for as long as a session lasts. One already
  on its way when it asks is only waited out. Options in the post's language already — the language chosen back
  before anything was written again — are kept, asking nothing, and only a thread taken in in another language,
  with none on its way, is asked for again. Media never written from, still processed, or whose request failed with
  nothing written has nothing to write again: its language is simply saved. While this runs, the lists say
  “Writing in Russian…” over placeholders, The post says it is written again in that language, Generate post and
  Write the thread again wait (the `rgStudioPost` store), and nothing in the language before is shown as the
  post's.
- **What the post written again never writes over.** The final title is replaced by the new first option only
  while it is empty or still the one an earlier Generate post put there (`FILLED_TITLE_SESSION`), as ever. A
  title or description the administrator typed or chose is left as it is, marked as given in the language before
  (`ownTexts`, set as the language changes, and on opening the plan for a saved option of a batch in another
  language), and says so under its field while the field still holds it (“Your title was given in English, and
  the post is in Russian now…”) — compared trimmed as a browser trims, non-breaking spaces and all, on the server
  as in the browser (`ownText()`); back in its language it says nothing. No thread is written for a title so kept,
  as none is for an option of a batch in another language. The thread replaces the discussion unasked only when
  it is in another language and nobody changed it since it was taken in (`StudioPlanThreadQuery::untouched()`,
  `StudioPlanDiscussionGeneration::untouchedIn()`), on the word the card keeps on the server for the attempt that
  wrote the post again and the page that chose it (`StudioPlanTextSuggestionsCard::rewritingFor()`, taken once); the
  Discussion step promises it only while that post is on its way with both requests configured, and otherwise says
  Regenerate writes it in the post's language. A proposal waited for that is in a language the post no longer has
  is settled before the thread is asked for, never standing in its way. A discussion changed by
  hand — a comment written, edited, moved, written again or deleted, votes made on its comments, or Keep as is
  pressed — stays, a toast says so, and Write the thread in Russian offers it with its question. A thread in the
  post's language already, kept as is for it, or a discussion written by hand is never paid for again: the post is
  written and its discussion stays. The word holds only while it stays true: the thread is asked for
  `while_untouched` (`StudioPlanDiscussionEditor::confirmFor()`, `StudioDiscussionGenerationData`), and
  `ApplyStudioDiscussionGenerationAction` asks again when it is taken in — votes made or Keep as is pressed while it
  was written, which no hash holds, refuse it (`changed_by_hand`), the discussion kept and the Post step saying so
  (`kept`); an edit makes it stale_context as ever.
- **The thread is written for the post as the page holds it.** Before it is asked for — Generate post's, media
  kept's, the post written again's, or Write the thread again's — what it is written from is saved as the page holds
  it, alone: the final title and description, the author (whom the thread never gives a comment, so an author the
  language just drew, or one chosen and not saved, never comments on their own post), the publication's mode and
  date (which its comments' times follow) and the language (`saveWhatTheThreadIsWrittenFrom()`, checked as Save draft
  checks the draft, then `UpdateStudioPlanAction` with the rest of the plan as it is saved, under the same version),
  said in a toast (“The title, description, author and date were saved, as the thread is written for them. Anything
  else not saved yet is still to save.”); the category, tags, source and answers typed stay unsaved for Save
  draft.
- Once a thread was taken in and the post's title, description or language changed since — as saved
  (`writtenForOtherTexts()`, `writtenInOtherLanguage()`), or as typed — Post text offers Write the thread
  again — named Write the thread in the post's language once the thread is in another, saying whether it is
  replaced with the post or was changed since — which saves the title and description first and asks before it replaces
  comments; it waits while the post's request is on its way, since the thread is written from what that request
  writes. A thread kept as is for the post's language since (`kept_language`) is not said to be written in
  another. A thread lost on its way — waiting or running longer than a live one could — is said not to have
  finished, nothing written, to ask for again. What the Post step says of the thread — on its way, ready to be
  taken in, out of date, failed, written, taken in for other texts or in another language, changed since it was
  taken in — is read through `StudioPlanThreadQuery`, never from the generations by the step's components.
- Under the media, one line says whether it is rated SFW or NSFW and by whom, or why not yet
  (`MediaRatingStatusQuery`, from the asset's rating and its source and the configured classifiers' answers,
  never asking one), a component of its own (`StudioPlanMediaRating`) so only it is read again: “SFW · rated
  automatically”, “NSFW · set by a moderator”, “Checking whether it is SFW…” while a check can still be on its
  way — a configured classifier still to answer, or every one answered and the rating they decide about to be
  set, within `MediaRatingStatusQuery::CHECK_MINUTES` of the media becoming ready (read again every few seconds
  while on screen, and only then) — “Not rated yet: the automatic check didn’t run — choose by hand” once none
  could still be, “Checked for SFW once it is processed” for a video on its way, “Not rated: the automatic check
  failed — choose by hand”, “Not rated: the classifiers on this server only record their answers — choose by
  hand”, or “Not checked: no classifier is configured on this server — choose by hand”; Mark SFW and Mark NSFW
  stay beside it.
- The Publication step's Action plan is a component of its own (`StudioPlanActionPlan`), drawing a preview of what
  approval writes (`StudioPlanSchedule`) for a Draft and the plan's own actions once approved; Review and confirm
  runs `ApproveStudioPlanAction` with the version the page showed, only with nothing unsaved on the page, and Stop
  remaining actions runs `StopStudioPlanAction` (see "The Publication step").
- The Action queue is a page of its own (`StudioActionQueue`): Retry, Resume, Cancel and the executor's switch run
  `RetryStudioActionAction`, `ResumeStudioActionAction`, `CancelStudioActionAction` and
  `SwitchStudioExecutionAction` (see "The Action queue").
