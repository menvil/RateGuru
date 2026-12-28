<?php

namespace App\Actions\Profile;

use App\Actions\Analytics\ForgetMemberMomentsAction;
use App\Actions\Analytics\MarkAnalyticsPeriodHourAction;
use App\Actions\Engagement\ForgetAccountEngagementAction;
use App\Actions\Languages\MarkAuthorPostsLanguageStaleAction;
use App\Enums\ProfileActivityVisibility;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\AccountAttribution;
use App\Models\AccountBrowser;
use App\Models\AppOpen;
use App\Models\Follow;
use App\Models\GameAssignment;
use App\Models\GameAttempt;
use App\Models\GameEmailCapture;
use App\Models\PasswordResetToken;
use App\Models\PersonaProfile;
use App\Models\PostSave;
use App\Models\PushSubscription;
use App\Models\Session;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\WaitingVote;
use App\Services\Media\MediaLifecycleService;
use App\Support\Observability\DomainLogger;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * The reusable domain operation behind account deletion: turns a User row
 * into an irreversible anonymized tombstone while preserving all community
 * contribution (posts, comments, replies, votes, reports, post media).
 *
 * Deliberately free of transport concerns — no logout, no session
 * regeneration, no HTTP. DeleteUserAccountAction wraps this for the
 * self-service flow; a future admin-assisted deletion calls it directly.
 *
 * Everything here is DB-only: the avatar is detached and released through
 * MediaLifecycleService (soft-delete + the normal media:purge grace
 * period). No filesystem I/O happens inside the transaction. A Persona's
 * Content Studio profile is deleted with the rest of its private state.
 */
final class AnonymizeUserAccountAction
{
    public function __construct(
        private readonly MediaLifecycleService $lifecycleService,
        private readonly DomainLogger $logger,
        private readonly MarkAnalyticsPeriodHourAction $periodHours,
        private readonly ForgetAccountBrowsersAction $forgetBrowsers,
    ) {}

    public function execute(User $user): void
    {
        $anonymized = DB::transaction(function () use ($user): bool {
            // Locked first with every account it shares a browser with, in
            // one order: a deletion of one of them running meanwhile commits
            // before this one decides which browsers to forget, and the two
            // never wait on each other (ForgetAccountBrowsersAction).
            $this->forgetBrowsers->lockWithAccountsSharingItsBrowsers((int) $user->getKey());

            // Re-queried and locked rather than trusting the caller's
            // possibly-stale instance: the lock serializes this against
            // concurrent profile updates and a concurrent second delete
            // request, so the committed tombstone can never be partially
            // overwritten and the idempotency check below is race-free.
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            // Retry-safe no-op: an already-tombstoned account must never be
            // anonymized twice — a second pass would mint a new identity and
            // re-run cleanup against rows that no longer exist.
            if ($locked->status === UserStatus::Deleted || $locked->anonymized_at !== null) {
                $user->setRawAttributes($locked->getAttributes(), true);

                return false;
            }

            $oldEmail = (string) $locked->email;
            $avatarAssetId = $locked->avatarAsset?->id;

            $locked->forceFill([
                'name' => User::TOMBSTONE_DISPLAY_NAME,
                'display_name' => null,
                'username' => $this->tombstoneUsername($locked->id),
                'email' => $this->tombstoneEmail($locked->id),
                'email_verified_at' => null,
                // Random unusable credential; never stored or logged
                // anywhere else. Combined with the scrambled email this
                // makes the account permanently unauthenticatable.
                'password' => Hash::make(Str::random(64)),
                'remember_token' => null,
                'bio' => null,
                'profile_website_url' => null,
                'locale' => null,
                'theme_preference' => null,
                'content_mode' => null,
                'scale_country' => null,
                'notify_followed_author_posts' => false,
                'notices_off' => null,
                'activity_told_until' => null,
                'rating_activity_visibility' => ProfileActivityVisibility::Private,
                // A preference, gone with the account (docs/legal/data-inventory.md).
                'show_level' => true,
                // A deleted former admin/moderator must not remain a
                // privileged tombstone; Deleted also fails closed on every
                // lifecycle capability, including panel eligibility.
                'role' => UserRole::User,
                'trust_level' => 0,
                'status' => UserStatus::Deleted,
                'avatar_asset_id' => null,
                'anonymized_at' => now(),
                'last_seen_at' => null,
                'previous_visit_at' => null,
                // Where they signed up and visited from, and the addresses.
                'signup_ip' => null,
                'signup_ip_hash' => null,
                'signup_country' => null,
                'signup_city' => null,
                'visit_started_at' => null,
                'visit_ip' => null,
                'visit_ip_hash' => null,
                'visit_country' => null,
                'visit_city' => null,
                'timezone' => null,
            ])->save();

            // Private/social account state. Community contribution (posts,
            // comments, votes, reports and their media) is intentionally
            // never touched here.
            Follow::query()
                ->where(function ($query) use ($locked): void {
                    $query->where('follower_id', $locked->id)
                        ->orWhere('author_id', $locked->id);
                })
                ->delete();

            PostSave::query()->where('user_id', $locked->id)->delete();

            // The emails left on game steps by attempts that became this
            // account's: personal data with nothing left to keep it for. The
            // attempts themselves stay, as the game's anonymous history. An
            // email is a step of its period's funnel, told before it goes.
            $this->periodHours->ofAssignments(GameAssignment::query()->whereIn('id', GameAttempt::query()->select('assignment_id')->where('user_id', $locked->id)->whereIn('id', GameEmailCapture::query()->select('attempt_id'))));
            GameEmailCapture::query()
                ->whereIn('attempt_id', GameAttempt::query()->select('id')->where('user_id', $locked->id))
                ->delete();

            // A Google/Facebook subject id is a persistent identifier of the
            // person at the provider: once the account is a tombstone nothing
            // may recognise them by it, and "Continue with Google" must not
            // find the row again.
            SocialAccount::query()->where('user_id', $locked->id)->delete();

            // The browsers the tracker knew the account by: nothing may tie
            // a visitor's cookie to the person once the account is gone. Each
            // is given a new hash wherever games, the tracker and Analytics
            // keep it, so the counts stay and the way back from the browser
            // goes. What the account was credited to stays, as the anonymous
            // count it already is, without the browser.
            $renamed = $this->forgetBrowsers->execute((int) $locked->id);
            AccountBrowser::query()->where('user_id', $locked->id)->delete();
            app(ForgetMemberMomentsAction::class)->anonymize((int) $locked->id, $renamed);
            AccountAttribution::query()->where('user_id', $locked->id)->update(['visitor_hash' => null]);
            // Votes still waiting for the account never counted, and name the browser they were cast in.
            WaitingVote::query()->where('user_id', $locked->id)->delete();
            // Its devices' permissions to be sent pushes, and the pushes they were sent, go with it.
            PushSubscription::query()->where('user_id', $locked->id)->delete();
            // What the account gathered for Engagement — its facts, and so its XP and medals — is about the
            // person, and goes with them.
            app(ForgetAccountEngagementAction::class)->handle((int) $locked->id);
            AppOpen::query()->where('owner_key', 'u:'.$locked->id)->delete();

            // What Content Studio kept about a Persona — its character, how it
            // speaks, what it never writes about — is internal to the account
            // and goes with it. The role is reset above, so the tombstone
            // keeps no trace of having been run by Content Studio.
            PersonaProfile::query()->where('user_id', $locked->id)->delete();

            $locked->notifications()->delete();

            // Other users' notification payloads snapshot the pre-deletion
            // name/username ("Ivan commented on your post") — a real
            // identity leak once the account is anonymized. Notifications
            // are private inbox state, not community contribution or
            // moderation evidence, so the ones referencing this user are
            // simply deleted. Narrowed in the database by JSON path, which
            // Laravel compiles for PostgreSQL, MariaDB and SQLite alike, so a
            // deletion reads the notifications that name this person rather
            // than every notification there is; the strict comparison below
            // still decides.
            $namingThem = fn () => DatabaseNotification::query()
                ->where(fn ($naming) => $naming
                    ->where('data->author_id', $locked->id)
                    ->orWhere('data->actor_id', $locked->id));

            $namingThem()
                ->chunkById(200, function ($notifications) use ($locked, $namingThem): void {
                    $leaking = $notifications->filter(function (DatabaseNotification $notification) use ($locked): bool {
                        $data = (array) $notification->data;

                        return ($data['author_id'] ?? null) === $locked->id
                            || ($data['actor_id'] ?? null) === $locked->id;
                    });

                    if ($leaking->isNotEmpty()) {
                        // Asked again who it names: an unread notice of many people keeps its id as another of
                        // them takes the first place (LifecycleSafeDatabaseNotifier::sendTogether()).
                        $namingThem()->whereKey($leaking->modelKeys())->delete();
                    }
                });

            // The sessions table exists in the base schema for every DB
            // engine regardless of the configured session driver; with the
            // database driver this revokes every other device immediately.
            Session::query()->where('user_id', $locked->id)->delete();

            PasswordResetToken::query()->where('email', $oldEmail)->delete();

            // DB-only release of the now-detached avatar: soft-deletes the
            // asset only if nothing else references it; physical files wait
            // for media:purge's grace period as usual. Post images are
            // deliberately NOT collected — posts survive their author.
            if ($avatarAssetId !== null) {
                $this->releaseAvatar($avatarAssetId);
            }

            $user->setRawAttributes($locked->getAttributes(), true);

            return true;
        });

        if ($anonymized) {
            // The posts survive, their author's language does not: they are worked out again without it.
            app(MarkAuthorPostsLanguageStaleAction::class)->handle((int) $user->getKey());

            // Deferred to the outermost commit, not emitted here. The
            // transaction above is a savepoint when a caller wraps this action
            // — DeleteUserAccountAction does, for exactly this reason — so an
            // outer rollback would otherwise leave a log line claiming an
            // anonymization the database never kept. With no surrounding
            // transaction, afterCommit runs the callback immediately.
            //
            // Deliberately PII-free: no old email/username/tokens.
            DB::afterCommit(fn () => $this->logger->info('profile.account_anonymized', [
                'user_id' => $user->getKey(),
            ]));
        }
    }

    /**
     * A plain `int` parameter, for the reason MediaDiagnosticsPage has one:
     * Collection's generics are invariant, so the narrower type inferred for
     * the asset's key (int<0, max>, from its unsignedBigInteger column) does
     * not satisfy releaseUnreferenced()'s exact `Collection<int, int>` even
     * though every real value trivially is one. Crossing a real function
     * boundary with a declared parameter type resets that, without a cast
     * or a suppressed error.
     */
    private function releaseAvatar(int $assetId): void
    {
        $this->lifecycleService->releaseUnreferenced(collect([$assetId]));
    }

    private function tombstoneUsername(int $userId): string
    {
        return sprintf('deleted_%d_%s', $userId, Str::lower(Str::random(12)));
    }

    private function tombstoneEmail(int $userId): string
    {
        // .invalid is reserved (RFC 2606): this address can never route.
        return sprintf('deleted-%d-%s@deleted.invalid', $userId, Str::uuid()->toString());
    }
}
