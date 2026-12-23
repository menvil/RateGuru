<?php

namespace App\Services\Notifications;

use App\Models\Concerns\LocksUsersInOrder;
use App\Models\User;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;

/**
 * The single boundary for database notifications that snapshot User
 * identity (docs/architecture/user-lifecycle.md). A fresh() before
 * notify() still leaves a TOCTOU window against anonymization; this
 * serializes instead: recipient and identity source are locked in the
 * deterministic ascending-id order every user-pair path uses, the
 * notification is constructed ONLY from the fresh locked identity source,
 * and it is persisted while the locks are held.
 *
 * Race semantics — exactly two outcomes:
 * - notifier wins: the row is written under lock; anonymization waits,
 *   then its cleanup removes the identity-bearing row (actor_id/
 *   author_id keys) — no old PII remains;
 * - anonymization wins: the locked re-read sees Deleted and nothing is
 *   created.
 *
 * Recipient rule mirrors the lifecycle policy: every living account (sanctions included)
 * keeps its inbox; only a Deleted tombstone receives nothing. This is not
 * a general notification bus — notifications without identity snapshots
 * do not need it.
 */
final class LifecycleSafeDatabaseNotifier
{
    use LocksUsersInOrder;

    /** The most people one notice of many keeps in mind: what it says of more stays at this number. */
    private const int MOST_TOGETHER = 500;

    /**
     * @param  callable(User $freshIdentitySource): Notification  $notification
     */
    public function send(int $recipientId, int $identitySourceId, callable $notification): bool
    {
        return $this->underLock($recipientId, $identitySourceId, function (User $recipient, User $identitySource) use ($notification): void {
            $recipient->notify($notification($identitySource));
        });
    }

    /**
     * The same, as one unread notice for everything that belongs together — the comments on one post — however many
     * people it comes from: the notice not read yet gives way to the new one, which says how many others are in it.
     * It keeps the id, so a page that lists the one before still opens and marks it.
     *
     * The notification puts the key and the others into its payload (`together`, `others`), which is where they are
     * read from the next time.
     *
     * @param  callable(User $freshIdentitySource, list<int> $others): Notification  $notification
     */
    public function sendTogether(int $recipientId, int $identitySourceId, string $together, callable $notification): bool
    {
        return $this->underLock($recipientId, $identitySourceId, function (User $recipient, User $identitySource) use ($together, $notification): void {
            $unread = $recipient->unreadNotifications()->where('data->together', $together)->first();
            $people = $unread === null ? [] : [...($unread->data['others'] ?? []), $unread->data['actor_id'] ?? null];
            $others = array_values(array_unique(array_filter($people, fn (mixed $id): bool => is_int($id) && $id !== $identitySource->id)));

            $new = $notification($identitySource, array_slice($others, -self::MOST_TOGETHER));

            if ($unread !== null) {
                $unread->delete();
                $new->id = (string) $unread->id;
            }

            $recipient->notify($new);
        });
    }

    /**
     * @param  callable(User $recipient, User $identitySource): void  $tell
     */
    private function underLock(int $recipientId, int $identitySourceId, callable $tell): bool
    {
        return DB::transaction(function () use ($recipientId, $identitySourceId, $tell): bool {
            $locked = $this->lockUsersInOrder($recipientId, $identitySourceId);

            $recipient = $locked->get($recipientId);
            $identitySource = $locked->get($identitySourceId);

            if ($recipient === null || $recipient->isTombstoned()) {
                return false;
            }

            if ($identitySource === null || $identitySource->isTombstoned()) {
                return false;
            }

            $tell($recipient, $identitySource);

            return true;
        });
    }
}
