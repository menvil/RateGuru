# User Lifecycle

This document is the contract for what each `UserStatus` means in the
product. The single source of truth in code is the capability API on
`App\Enums\UserStatus`; `App\Models\User` exposes convenience methods that
delegate to it and fail closed when `status` is `null`. No other place may
define lifecycle meaning.

## Role vs lifecycle

`UserRole` and `UserStatus` are independent dimensions:

- **Status** answers "is this account in good standing" (lifecycle).
- **Role** answers "what may this account administer" (authorization).

Privileged-panel access requires **both**: a lifecycle-eligible status
(`UserStatus::canAccessPrivilegedPanel()`, Active only) **and** an allowed
role (Admin, Moderator or Translator) — see `User::canAccessPanel()`.

| role \ status | Active | Limited | Banned | Shadowbanned | Deleted |
| ------------- | ------ | ------- | ------ | ------------ | ------- |
| Admin         | panel allowed | denied | denied | denied | denied |
| Moderator     | panel allowed | denied | denied | denied | denied |
| Translator    | Translation Center only | denied | denied | denied | denied |
| Persona       | denied | denied | denied | denied | denied |
| User          | denied | denied | denied | denied | denied |

(A Deleted admin/moderator cannot exist in practice — anonymization demotes
the role to User — but the panel gate fails closed regardless.)

Staff means Admin and Moderator — `UserRole::isStaff()`, the one definition.
Nothing treats "not a `User`" as staff.

### Translator

A Translator (`UserRole::Translator`) translates, and administers nothing
else. The panel lets it in, and every page refuses it by its own gate but
Translation Center's two lists — the project's content and the site's own
texts — which ask `translate-content` (`TranslationPolicy`: an Admin or a
Translator, Active only). There it works in every language, saves the
project's content and asks the AI as an administrator does; the English it
translates from, and Translation AI's settings, stay the administrator's.
The panel opens on Translation Center for it, since it has no dashboard.

A Translator is not staff: it moderates nothing. Like staff and a Persona it
is one of the project's own accounts, not a member's: what counts members —
levels, medals and their facts, the retention and journey analytics, a paid
visit's activation — leaves it out, as it leaves them out. An administrator
gives the role, and takes it back, in the user editor. The site texts it
marks checked (`site_text_reviews`) and the changes it suggests to them and
questions it asks about them (`site_text_suggestions`, which also name the
administrator who decided or answered, and are deleted 12 months after they
close, unless Undo accept may still open them again) keep naming the account, a tombstone once it is deleted, as moderation
logs do; so does a line's note (`site_text_notes`) the administrator who wrote
it last.

### Persona

A Persona (`UserRole::Persona`) is a managed account: a `users` row like a
member's, which takes part in the community only through trusted
administrative actions and never signs in for itself. Three things are kept
apart:

| | User | Persona | Moderator / Admin |
| --- | --- | --- | --- |
| Content participation (post, comment, vote, report, follow) | by status | by status | by status |
| Signing in for itself (`User::canSignIn()`) | while living | never | while living |
| Administrative powers (panel, moderation) | none | none | by role, Active only |

- **Participation** belongs to status, plus a confirmed address for a
  member ("Unconfirmed accounts" below), which a Persona never needs. An
  Active Persona has every capability in the matrix below; a sanctioned one loses them exactly as a
  member does, and Limit, Shadowban, Ban and Restore access apply to it
  unchanged. Its posts always wait for moderation, whatever its trust or
  address (`CreatePostAction`): it is published only by an administrator's
  approval, never as staff and never through a confirmed address.
- **Signing in** is `canAuthenticate() && ! isPersona()`. Password login,
  Google/Facebook (a linked identity and an email match alike), the
  verified-email claim, linking an identity, password reset and change,
  email verification and a surviving session (`EnsureAccountIsNotTombstoned`)
  all ask it, on the locked row wherever they write, and refuse with their
  usual generic outcome. `canAuthenticate()` stays the lifecycle answer.
- **Administration**: none. `User::canAccessPanel()` requires Admin or
  Moderator, so the panel is closed to a Persona in every status, and
  `UserPolicy::markTrusted` never marks one trusted.
- A Persona has no password, no sign-in identity and an unconfirmed
  synthetic address on a reserved `.invalid` domain. No mail is ever
  delivered to it (`User::routeNotificationForMail()`; no reset or
  verification link is sent); its database notifications arrive like
  anyone's.
- It is created and edited only through Content Studio
  (`CreatePersonaAction`, `UpdatePersonaAction`, `SetPersonaAvatarAction`),
  by an active administrator (`manage-personas`), asked again on the
  administrator's and the Persona's rows, locked in ascending id order like a
  sanction's. An edit drawn before somebody else's save — a photo alone
  included — is refused and asks for a reload. Creation is a status-write boundary of its own: it makes a new
  Active account, with every way in set closed by the server — no password,
  no remember token, no identity and an unconfirmed
  `persona-{uuid}@persona.invalid` address — and fires no `Registered`.
  Editing changes the public profile and the Content Studio profile only;
  status still moves only through the moderation actions, so a sanctioned
  Persona's settings can be corrected and it stays as sanctioned as it was.
  The Users editor shows a Persona read-only and links an administrator to
  its editor, and `UpdateUserAccountAction` refuses to make one, to turn one
  back into anyone else, or to change one.
- What Content Studio keeps about it — the languages it writes in and its
  typing habits (emoji, casing, typos, temperament, how often it turns up) —
  is its `persona_profiles` row: internal, hidden from every serialization,
  never on its public profile, and deleted by anonymization in the same
  transaction. It has no written character.
- A Persona is not a member: the Users list, its tab counts, header figures
  and the dashboard's Suspicious users count members only
  (`ModerationUsersQuery`). Personas are listed on their own tab of the
  Users area, and one is still moderated in the person's editor.

Lifecycle status is **not** RBAC: no status ever grants a permission a role
withholds, and no role rescues a non-active status (fail closed).

## Unconfirmed accounts

An account that signed up with an email address takes part only once it has
confirmed one. `User::canCreateContent()`, `canComment()`, `canVote()` and
`canFollow()` ask for a living status **and** `User::hasConfirmedIdentity()`:
a confirmed address, or a Google or Facebook identity that signs in to the
account. Staff and Personas never need one — a Persona's address is
synthetic by design. Reporting, saving, unfollowing, the profile and account
security are not held back. Every action, policy and disabled button that
asks those four methods asks the address too, the locked re-checks included,
so Content Studio's executors are unchanged for Personas.

Until then the account reads `AccountConfirmationNotice` on every page —
what it may not do, where the link went, a button for a new one, and that it
is deleted otherwise — and the refusals that can be reached by a click (a
comment or reply, a follow, a post) say to confirm the address
(`User::needsAddressConfirmation()`: living and unsanctioned, lacking only
that). A sanctioned account reads its own notice instead.

Whoever signs up can type anyone's address, so mail to an address not yet
confirmed carries nothing the account wrote: it opens with a plain greeting
(`MailAddressee::greetingFor()`) and leaves out a connected provider's
address. A name or display name typed at sign-up or on the profile may not
contain a link (`ContainsNoLink`), though an account keeps one it already has
until it changes it. A name a provider supplies is not held to this: it is
only ever mailed to an address that is confirmed.

Because a Google or Facebook identity counts as confirmation, an account
whose address is unconfirmed gains none that does not prove that very
address (`LinkSocialAccountAction`): whoever registered someone else's
address could otherwise connect their own Google account, have the account
count as confirmed and escape the purge below, and keep signing in after the
owner of the mailbox took it back. The Connected accounts card says to
confirm the address first. The owner takes it back by signing in with a
provider that confirms the address (`ClaimAccountWithVerifiedEmailAction`) or
by following a password-reset link (`ResetPasswordAction`): either confirms
the address, and — for an account registered with a password that never
confirmed one — revokes every identity that cannot prove it
(`RevokeUnprovenSignInIdentitiesAction`) and deletes the votes left waiting
for the account (`docs/architecture/guest-votes.md`): its creator cast them,
and the confirmation would count them as the owner's.

A week after signing up (`UnconfirmedAccountsQuery::GRACE_DAYS`) an account
still unconfirmed is removed by the daily `users:purge-unconfirmed`
(`--dry-run` lists who would go). It is an account of the User role, living,
whose address is not confirmed, which never confirmed one
(`email_first_verified_at`, set the first time any address is confirmed and
never cleared — a change of address clears only `email_verified_at`), and
which no Google or Facebook identity signs in to. The confirmation mail says
so to exactly those accounts, and so does the notice: one that has changed a
confirmed address is only asked to confirm the new one.

A confirmation link lasts a day. An expired one opens `/verify-email`, which
says so and offers a new one, after signing in if need be. Links are sent on
signing up and on changing the address, and at most once a minute and five
times an hour per account (`SendEmailVerificationNotificationAction`). A mail
server that is down never fails the sign-up or the change. For someone the
mail cannot reach, an administrator can confirm the address from the user's
page (`ConfirmUserEmailAction`), which the moderation log records.

`PurgeUnconfirmedAccountAction` asks the account again on its locked row,
locks the posts and then the comments it touched in ascending id order — the
posts it only answered a question on among them, in the same pass — and
erases what it did before tombstoning it through `AnonymizeUserAccountAction`:

| Data | On removal of an unconfirmed account |
| --- | --- |
| Its posts | delete, with their whole graph (`PostGraphDeletionService`) |
| Its comments and replies | delete, leaves first; one others answered becomes `[comment deleted]`, its text, votes and reports gone |
| Its votes (post / comment / rating) | delete; counts on what others wrote are counted again, and the stored totals of the answers on every post it answered (`docs/rating/configurable-voting.md`, "Stored totals") |
| Reports it filed, and reports about it | delete; report counts counted again |
| Its game attempts, answers, emails, events and assignments | delete |
| What the tracker credited it to (`account_attributions`) and the browsers it was known by (`account_browsers`) | delete; the visit it signed up on keeps the sign-up, as one never confirmed, and conversions or other accounts' attributions naming its attempts let them go — an attribution with the game it copied from the attempt (`credited_game_id`) |
| The days it did something on the site (`user_activity_days`) | delete |
| Its votes waiting for its confirmation (`waiting_votes`, `docs/architecture/guest-votes.md`) | delete: they never counted |
| The hash of a browser it was known by | nothing to replace: what tied the browser to the account — its attempts, events, attribution and `account_browsers` — is deleted above, and the browser's visits stay, naming no one |
| Everything account deletion removes | as account deletion (table below) |
| Moderation logs | retain (audit history) |

This is the one place where an account's community contribution goes with
it: the account never showed it was anyone's.

## Status meanings (as audited on develop)

### Active

Full participation: create posts, comment/reply, vote (posts, comments,
rating options), report, follow, be followed, manage own content in the
feed, edit profile, and — role permitting — access the admin panel.

### Limited

A restricted / suspension-like state. Limited users cannot create posts,
comment, vote, report, follow, or be followed, are excluded from the
matched-users search, and are ineligible for the admin panel. They can still
log in, browse, manage account security, self-delete their account,
unfollow, and save/unsave posts (private state). Public profile/identity/
avatar mutation is frozen (PR-F). Their existing content stays visible.
Admin UI renders the state as a warning badge. First-class moderation
action: `LimitUserAction` (Active only). No timed expiry.

### Banned

Non-destructive participation ban. Same enforced restrictions as Limited;
additionally the moderation UI treats Banned as terminal-ish (a banned user
can only be unbanned; the ban action is hidden for already-banned users).

The ban is **strictly non-destructive**:

> Ban/shadowban modify participation state. They do not delete identity,
> posts, comments, follows, avatar, or media.

Identity, posts, comments, avatar asset, media rows and follows (both
directions) are all retained; only *new* participation is restricted. This
invariant is pinned by `tests/Feature/Actions/ModerationLifecycleIntegrityTest.php`
and is the foundation later deletion work (PR-C/PR-F) builds on.

### Shadowbanned

**Audited semantics:** today Shadowbanned enforces exactly the same
capability profile as Banned — the user cannot create, comment, vote,
report, follow or be followed, and existing content remains visible to
everyone. There is **no viewer-dependent visibility** anywhere in the
product: a shadowbanned user's posts are not hidden from others, and the
author is not shown a different view. The differences from Banned are
moderation-facing only: a separate badge, the `SuspiciousUsersWidget`
listing, and different transition availability (a shadowbanned user can
still be banned).

If real contextual visibility ("author sees own content, others do not") is
introduced later, it must be modelled where viewer and target exist (Gate
policies / query objects), not as a boolean on the enum.

### `null` status

Fails closed. The DB column defaults to `'active'` and is non-nullable, so
`null` only occurs on unhydrated/legacy instances — every `User::can*()`
convenience method returns `false` for it.

### Deleted (irreversible tombstone)

**Account deletion invariant: delete identity, preserve community
contribution.** Normal account deletion never physically deletes the users
row. `AnonymizeUserAccountAction` turns it into an irreversible tombstone:

- `status = Deleted`, `anonymized_at = now()` — set exactly once, never
  reversible; this is deliberately **not** a Laravel SoftDelete.
- PII is replaced: `name = "Deleted user"`, unique non-identifying
  `username` (`deleted_{id}_{random}`) and non-routable `email`
  (`deleted-{id}-{uuid}@deleted.invalid`), everything else personal is
  nulled — where the account signed up and last visited from included
  (the places, their IP hashes and any IP address kept, below); credentials
  are scrambled (random password, cleared remember token / verification /
  reset tokens / sessions).
- A deleted former admin/moderator is demoted to an ordinary `User` role —
  no privileged tombstones.
- Every capability fails closed, including `canUpdateProfile` and
  `canAuthenticate`.
- Public UI renders the author of surviving posts/comments as
  **Deleted user** — no @handle, no profile link, no avatar, and the
  internal tombstone username/email never appear anywhere public. The
  presentation boundary is centralized in `resolved_display_name` and
  `public_username` on `User`; views never test the status directly.
- The profile route 404s (`ProfilePage` uses the `withoutTombstoned`
  scope); the pre-deletion username 404s naturally because no row carries
  it anymore.
- Admin UI shows tombstones read-only: `UserPolicy` refuses
  manage/ban/unban/shadowban/markTrusted for tombstone targets, and the
  moderation actions re-check under lock so a stale instance cannot slip a
  tombstone back into the moderation lifecycle.
- The `NoPhysicalUserDeletionRule` PHPStan rule (non-ignorable) bans the
  Eloquent ways to physically delete a users row in all app code: on a user
  (`delete()`, `forceDelete()`, `deleteQuietly()`, `forceDeleteQuietly()`,
  `deleteOrFail()`), on an Eloquent query or relation of users
  (`User::where(...)->delete()`, `truncate()`) and on the class
  (`User::destroy()`, `forceDestroy()`, `truncate()`). A delete through the
  query builder underneath, or raw SQL, is `RestrictedDatabaseFacadeRule`'s
  and `RestrictedRawQueryRule`'s to refuse.
- The `EnsureAccountIsNotTombstoned` middleware (web group) force-terminates
  any surviving session of a tombstoned account on its next request —
  effective for file/redis session backends the DB cleanup cannot reach.
- Profile mutations (`UpdateUserIdentityAction`, `UpdateUserProfileAction`)
  re-read the user under `lockForUpdate()` and check `canUpdateProfile()` on
  the current row, so an in-flight stale edit racing anonymization can never
  write PII or an avatar back into a committed tombstone.
- A tombstone neither receives new notifications (`User::notify()` is a
  centralized no-op for tombstones) nor stays referenced in other users'
  inboxes: notifications whose payload snapshots the pre-deletion
  name/username (`author_id`/`actor_id`) are deleted during anonymization.
- Social sign-in identities (`social_accounts`: the Google/Facebook subject
  ids and the provider emails shown on the profile) are deleted. An external provider id is a persistent identifier of
  the person, and "Continue with Google" must never find the tombstone
  again. `ResolveSocialLoginAction` additionally refuses a tombstone that
  somehow still carries one (`canAuthenticate`), with the same generic
  failure as a password login.

#### Data policy on account deletion

| Data | On account delete |
| --- | --- |
| User PII (name, email, username, bio, website, display name) | anonymize |
| Credentials, sessions, reset tokens, remember token | delete / revoke |
| Social sign-in identities (Google / Facebook) | delete |
| A Persona's Content Studio profile (`persona_profiles`) | delete |
| Followers / following (both directions) | delete |
| Avatar | detach + release via media lifecycle (grace-period purge) |
| Posts | retain |
| Comments / replies | retain (author label becomes "Deleted user") |
| Votes (post / comment / rating) | retain |
| Reports | retain (moderation evidence) |
| Post media | retain |
| Post saves | delete |
| Game attempts (Growth → Games) | retain, as the game's anonymous history — under a new browser hash (below) |
| Emails left on a game's Email Capture step by attempts that became the account's | delete |
| The browsers the tracker knew the account by (`account_browsers`) | delete |
| The hash of each browser the account is known by — through the tracker, its credited sign-up or the games it played — wherever games, the tracker and Analytics keep it (`game_attempts`, `game_events`, `game_assignments`, `traffic_visits`, `analytics_visits`, `analytics_pids`, `analytics_people`, `analytics_game_pids`) | replace with a new random hash, one per browser and the same in every table (`ForgetAccountBrowsersAction`): every count stays as it was and Analytics' people keep their numbers in its cells, but the cookie still in the browser no longer leads to the history, and the browser's later visits start a history of their own. A browser another living account is known by too — a shared computer — keeps its hash: that account's history is in it as much. A deleted account's own attempts and events do not hold it, so deleting the last such account replaces it. Deletions of accounts sharing a browser take turns: each — an account deletion or the removal of an unconfirmed account — first locks its account with every account it shares a browser with, in the order of their ids, before anything else, and reads whether they live with a lock, so the later one sees the earlier one's tombstone even when both run at once |
| What the tracker credited the account to (`account_attributions`) | retain, without the browser's hash: it is already an anonymous count |
| Votes still waiting for the account (`waiting_votes`) | delete: they never counted, and name the browser they were cast in |
| The days the account did something on the site (`user_activity_days`) | retain, as the anonymous history the account's cohort is counted from; gone after 400 days (`traffic:purge-expired`) |
| The segments of a paid source an administrator made or last changed (`traffic_segments`) | retain, naming the tombstone |
| The funnels an administrator made or changed (`funnels`, `funnel_events`) | retain, naming the tombstone |
| The tracking links an administrator made or last changed (`tracking_links`) | retain, naming the tombstone |
| Received notifications | delete |
| Other users' notifications referencing this identity | delete |

## Capability matrix

| capability | Active | Limited | Banned | Shadowbanned | Deleted | `null` |
| --- | --- | --- | --- | --- | --- | --- |
| canCreateContent | yes | no | no | no | no | no |
| canComment (incl. replies) | yes | no | no | no | no | no |
| canVote (post/comment/rating) | yes | no | no | no | no | no |
| canReport | yes | no | no | no | no | no |
| canFollow (as follower) | yes | no | no | no | no | no |
| canBeFollowed (as author) | yes | no | no | no | no | no |
| canManageContent (feed delete) | yes | no | no | no | no | no |
| canUpdateProfile | yes | no | no | no | no | no |
| canAuthenticate | yes | yes | yes | yes | no | no |
| canAccessPrivilegedPanel | yes | no | no | no | no | no |

Notes:

- **canUpdateProfile** is Active-only since PR-F, enforced by the locked
  actor re-reads inside `UpdateUserIdentityAction`/`UpdateUserProfileAction`.
  The password-security flow and account self-deletion are deliberately NOT
  gated by it: a sanctioned living user can always secure or delete their
  account.
- **canAuthenticate** is enforced at the auth boundary through
  `User::canSignIn()` (`AuthenticateUserAction` for passwords,
  `ResolveSocialLoginAction` for Google/Facebook): living sanctions log in
  normally and never force logout or session revocation; a Deleted
  tombstone — and a Persona, whatever its status — is refused with the
  generic failure message. The stale-session terminal-account
  middleware (`EnsureAccountIsNotTombstoned`) is unchanged. The sanctioned
  authenticated user sees a private, translated restriction notice on
  normal pages — neutral for Shadowbanned, never exposing the internal
  moderation reason.
- **canFollow** enforcement is the one deliberate behavior change of PR-A:
  previously only the *author's* status was validated, so a banned/limited/
  shadowbanned user could still start following people. "New participation
  restricted" now includes creating follows. Unfollowing (removing a follow)
  remains allowed for every status.
- Replies reuse `canComment` — same permission, no duplicate rule.

## Moderation transitions

Implemented by `LimitUserAction`, `BanUserAction`, `ShadowbanUserAction`
and `RestoreUserAccessAction` — all through one shared executor
(`ExecutesUserStatusTransition`) that locks BOTH the acting admin and the
target in ascending primary-key order, re-authorizes on the fresh locked
rows (`Gate::forUser`), validates the transition matrix against the locked
target status, and writes exactly one ModerationLog with the authoritative
`from_status`/`to_status`. Only an **Active Admin** may sanction: a stale
request from a just-sanctioned admin fails even though its caller object
still says Active. Invalid or same-state transitions throw and log nothing.

```text
Active                           --limit-->        Limited
Active | Limited | Shadowbanned  --ban-->          Banned
Active | Limited                 --shadowban-->    Shadowbanned
Limited | Banned | Shadowbanned  --restore access--> Active
any living state                 --self-delete-->  Deleted   (terminal)
```

Banned deliberately cannot move sideways to Limited/Shadowbanned: to
downgrade a ban, restore to Active first, then apply the new state
explicitly. Deleted is terminal in both directions — no sanction may
target a tombstone and nothing transitions out of it.

`UnbanUserAction` is gone; `ModerationActionType::UnbanUser` remains only
so historical log rows keep hydrating — new restores log
`RestoreUserAccess`. `MarkUserTrustedAction` is not a lifecycle transition
(it mutates `trust_level`, requiring an Active regular-user target) but
uses the same actor+target pair locking. Sanctions never change role or
trust_level: a sanctioned Moderator keeps role=Moderator, merely losing
panel access until restored; only account anonymization demotes role.

Lifecycle mutation happens **only** through these boundaries: the generic
Filament user edit form shows status read-only (a raw select would bypass
locking, the matrix, reason capture and the log), and an architecture
guard (`UserLifecycleWriteBoundaryTest`) keeps `'status' => UserStatus::…`
writes inside anonymization, the shared executor and admin bootstrap.

## Lock ordering and stale actors

The uniform deterministic order for every lifecycle-dependent write:

```text
Actor User -> other User rows (ascending id) -> Post -> Comment /
RatingGroup / child rows -> edges (votes, saves, follows, reports)
```

Every participation action re-reads and locks the actor User inside its
transaction and re-checks the current capability before mutating
(`LocksActorForWrite`): post/comment/rating votes, comment creation
(Actor -> Post -> parent Comment), post creation (trust-level publishing
is decided on the fresh row), reports, author post delete/restore and
author comment delete (authorized via `Gate::forUser` on the locked
actor). Two-user operations (follows, sanctions, and an administrator's
edit of a Persona's profile or avatar in Content Studio) lock both rows in
ascending primary-key order and only then identify follower/target —
never "follower first", which would deadlock against the opposite pair.
Cheap pre-checks on the caller's instance remain but are never
authoritative.

Content Studio's publication plan actions take the same order: the
administrator's row and, when a Persona is chosen as the author, the
author's, in ascending primary-key order, then the `studio_plans` row
(`LocksStudioPlanDraft`). Which users a write locks is known before it
starts, so no user row is locked once the plan is held; a plan changed in
between is refused by its `lock_version` rather than followed. A sanction of
the chosen Persona locks the same two users in the same order, so the two
take turns instead of deadlocking. The author is asked again on its locked
row — still a Persona, not deleted; a Limited, Banned or Shadowbanned Persona
may still be a Draft's author, since saving a Draft publishes nothing.
Approving a plan (`ApproveStudioPlanAction`) locks the same rows in the same
order — the author the plan named before any lock, a plan found naming
another refused as stale — and asks more of the locked author: an Active
Persona, able to create content.

The same rule covers **content moderation as privileged participation**:
`ModerationPolicy::moderateContent`, `PostPolicy`/`CommentPolicy`
moderation abilities and `ReportPolicy` processing all require role AND
lifecycle eligibility (`canAccessPrivilegedPanel`), and every content
moderation write — Approve/Reject/Hide/Restore Post, Hide/Restore
Comment, Resolve/Ignore Report — re-reads the acting moderator under lock
inside its transaction (Actor User -> Post/Comment/Report) and
re-authorizes on the fresh row, so a moderator sanctioned mid-request
cannot finish a stale moderation write. User-target reports lock the
reporter and the target user together in ascending id order, refusing a
target that self-deleted into a tombstone mid-request.

Shadowbanned is **not** viewer-dependent shadow visibility: it is a
moderation-facing label with the same capability restrictions as
Limited/Banned, and existing content remains publicly visible.

## Where lifecycle checks live

- Enforcement call sites go through the capability API (which, for
  posting, commenting, voting and following, also asks for a confirmed
  address — "Unconfirmed accounts"):
  `PostPolicy::create/report/vote/deleteFromFeed`, `AddCommentAction`,
  `VotePostAction`, `VoteCommentAction`, `VoteRatingOptionAction`,
  `ReportContentAction`, `FollowAuthorAction`, `CreatePostAction`
  (auto-publish gate: trust plus a confirmed email), `User::canAccessPanel()`.
- Direct `UserStatus` usage remains legitimate for: transition guards in
  moderation actions (above), audience query filters
  (`MatchedUsersQuery`, `SendContactMessageAction`, Filament table
  filters/widgets, demo seeders), presentation badges, and default values
  (factories, `CreateAdminUserCommand`, `CreatePersonaAction`).
- The PHPStan rule `NoDirectControllerPermissionCheckRule` blocks
  presentation classes (Filament/Livewire/controllers/requests) from calling
  capability methods directly — presentation must authorize through Gate.
  It covers the role questions asked of an account too (`canSignIn`,
  `isPersona`, `isStaff` on a `User`); reading a role's own label or staff
  badge off `UserRole` stays presentation's.

## Tests

- `tests/Unit/Enums/UserStatusTest.php` — capability matrix (the product
  contract) + enum-case-count guard.
- `tests/Feature/Models/UserLifecycleTest.php` — User delegation to the
  enum contract, null fail-closed, role×status panel matrix.
- `tests/Feature/Domain/UserLifecycleEnforcementTest.php` — application
  integration: each participation action rejects restricted states with its
  domain exception and works for Active.
- `tests/Feature/Actions/ModerationLifecycleIntegrityTest.php` — transition
  audit logging (including the stale-instance concurrency regression) and
  the non-destructive content-preservation invariant.
- `tests/Feature/Actions/{Ban,RestoreUserAccess,Shadowban}UserActionTest.php`,
  `tests/Feature/Admin/FilamentAdminAccessTest.php` — moderation and panel
  coverage.
- `tests/Feature/Domain/UserModerationTransitionMatrixTest.php` — the full
  allowed/forbidden transition matrix, stale-admin race, authoritative
  from_status logging, role/trust preservation.
- `tests/Feature/Domain/UserStaleActorProtectionTest.php` — deterministic
  stale-actor regressions for every participation write.
- `tests/Feature/Domain/UserSanctionSemanticsTest.php` — non-destructive
  sanction invariant, public content untouched, private save/unsave,
  sanctioned-moderator panel round trip, sanctioned self-delete,
  tombstone user-report refusal.
- `tests/Feature/Livewire/AccountRestrictionNoticeTest.php` — private
  restriction notice, session survival mid-ban, reason privacy.
- `tests/Feature/Architecture/UserLifecycleWriteBoundaryTest.php` —
  sanctioned lifecycle write boundaries.
- `tests/Feature/Actions/AnonymizeUserAccountActionTest.php` — tombstone
  happy path (rich graph), rollback, idempotency, uniqueness at scale,
  Banned-vs-Deleted distinction, media retention/release.
- `tests/Feature/Livewire/DeletedUserPresentationTest.php` — public
  "Deleted user" rendering, profile-route 404, API resource redaction.
- `tests/Feature/Filament/UserResourceTombstoneTest.php` — read-only
  tombstones in the admin panel.

## Terminal write barrier and lifecycle-safe notifications

Deleted is terminal for EVERY mutable User write, not just profile:
password update/reset, email verification, locale/theme/notification
preferences, saved-post edges and social identity linking and unlinking
(`LinkSocialAccountAction`, `UnlinkSocialAccountAction`) all re-read the user under lock inside
their transactions and require a living account (`canAuthenticate`) —
a stale request that lost the race against anonymization mutates nothing
and reveals nothing (password flows fail with their generic outcomes).
Those that grant a way to sign in — password update and reset, email
verification, the verified-email claim and linking — require
`canSignIn` instead, so a Persona gains none of them either.
Living sanctions (Limited/Banned/Shadowbanned) keep every intended
private/security operation, including saved posts; only Deleted is
barred.

Identity-bearing database notifications (PostCommented, CommentReplied,
PostApproved, FollowedAuthorPosted) are serialized against anonymization through
`LifecycleSafeDatabaseNotifier`: recipient and identity source are locked
in the deterministic ascending-id pair order, the payload is built only
from the fresh locked identity source, and the row is persisted under
those locks — either the notification lands and PR-B cleanup later
removes it via its actor_id/author_id keys, or anonymization wins and
nothing is created. Deleted recipients receive nothing; living sanctioned
recipients keep their inbox.

## History (the lifecycle series)

Delivered by the completed series, kept here as history only:
FK cascade hardening (PR-C), comment tombstones (PR-D), post retention /
hard purge (PR-E), moderation lifecycle (PR-F), moderation content
retention (PR-G).

## Where a member signs up and visits from

Each account keeps where it was made from and where its latest visit started
(`RecordMemberPlaceAction`), by the request's address: the country and city the
local IP database places it in (`docs/architecture/geo.md`) and a one-way hash
of the address (`IpAddressHash`, HMAC-SHA-256 under the application key — the
same hash a recorded visit keeps), which finds the accounts that share an
address without the address itself. The address is kept beside them only while
the `keep_ip_addresses` feature flag is on — off by default, since the privacy
page has to say so first (`docs/admin/project-settings.md`). A save of the
settings that switches it off, the page's or a preset's, forgets the addresses
kept so far (`ForgetKeptIpAddressesAction`), and while it is off none is shown.
The hash is of the address in one spelling (an IPv6 address lower-case and
compressed), so an address pasted into the search in another spelling still
finds its accounts.

- **Signed up from** — `signup_*`, written once, when `Registered` fires: an
  email sign-up, or a first sign-in with Google or Facebook.
- **Last visit** — `visit_started_at` and `visit_*`, written whenever a visit
  starts: on `Login` (a password, Google or Facebook, or the remember-me cookie
  bringing the member back once their session ran out) and when
  `TouchMemberVisitAction` starts a new visit after more than an hour away — so
  a member who stays signed in for weeks still moves it each day they come back.
- **Last seen** — `last_seen_at`, any page, at most every few minutes a session.

The editor of a person (Admin → Users) shows all three, each address while it is
kept, and how many other accounts signed up or last visited from it, with the
way to them: the list's search takes an IP address, or the hash the link
carries — always the hash, never the address, which would land in browser
histories and server logs. The list shows where each person signed
up from and, under it, their latest visit when it started somewhere else. An
account made before places were kept reads them from the visits recorded — the
visit its sign-up was credited to, the latest visit of a browser of theirs —
marked as such, or Unknown. Anonymisation nulls every one of these columns,
and a deleted account reads nothing back from its visits; a visit that starts
while the account is being deleted never writes onto it. The addresses and
their hashes (`signup_ip`, `signup_ip_hash`, `visit_ip`, `visit_ip_hash`) are
never serialised — `User` hides them; the countries, cities and when the latest
visit started are, like the rest of the account.
