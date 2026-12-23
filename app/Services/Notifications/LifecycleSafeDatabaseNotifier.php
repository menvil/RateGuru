<?php

namespace App\Services\Notifications;

use App\Models\Concerns\LocksUsersInOrder;
use App\Models\User;
use App\Notifications\CommentRepliedNotification;
use App\Notifications\PostCommentedNotification;
use Illuminate\Notifications\DatabaseNotification;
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

    /** How many of a recipient's notices of one post or discussion are read again: more than fit into one second. */
    private const int NEWEST = 10;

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
     * The recipient is told of a comment once, and of none once told of a later one there: two at the same moment, or a
     * job that runs again, may come in any order, and the notice leads to the newest.
     *
     * The notification puts the key, the comment and the others into its payload (`together`, `comment_id`, `others`),
     * which is where they are read from the next time.
     *
     * @param  callable(User $freshIdentitySource, list<int> $others): (PostCommentedNotification|CommentRepliedNotification)  $notification
     */
    public function sendTogether(int $recipientId, int $identitySourceId, string $together, int $commentId, callable $notification): bool
    {
        return $this->underLock($recipientId, $identitySourceId, function (User $recipient, User $identitySource) use ($together, $commentId, $notification): void {
            // The newest say it all: the one not read yet is the last written, and none before it tells of a later comment.
            $told = $recipient->notifications()->where('data->together', $together)
                ->reorder()->latest()->orderByDesc('id')->limit(self::NEWEST)->get();

            if ($told->contains(fn (DatabaseNotification $notice): bool => ($notice->data['comment_id'] ?? 0) >= $commentId)) {
                return;
            }

            $unread = $told->first(fn (DatabaseNotification $notice): bool => $notice->read_at === null);
            $people = $unread === null ? [] : [...($unread->data['others'] ?? []), $unread->data['actor_id'] ?? null];
            $others = array_values(array_unique(array_filter($people, fn (mixed $id): bool => is_int($id) && $id !== $identitySource->id)));

            $new = $notification($identitySource, array_slice($others, -self::MOST_TOGETHER));

            // Switched off by its recipient: the one they have not read stays as it is.
            if ($new->via($recipient) === []) {
                return;
            }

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
