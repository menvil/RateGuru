<?php

namespace App\Actions\Push;

use App\Enums\PushDeliveryStatus;
use App\Enums\PushGoneReason;
use App\Exceptions\Push\PushRenewalContendedException;
use App\Models\PushDelivery;
use App\Models\PushSubscription;
use App\Models\User;
use App\Support\Push\PushServiceHosts;
use Carbon\CarbonImmutable;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;
use Throwable;

/**
 * A subscription the browser replaced on its own — its push service renewed
 * it — told by the service worker (docs/architecture/push.md, "Service
 * worker"). Only the worker that held the old one can say so: its address
 * and auth secret together.
 *
 * The device keeps its row, with the new address and keys: its id — what a
 * session remembers of it — its account, browser, choices and every push
 * queued or being sent stay as they were. When the page had already
 * subscribed the new address with the same keys, that row is the device:
 * it takes the old one's choices and every push — unless it is another
 * member's — and the old one ends, pointing at it. An address known by
 * other keys is never taken over.
 */
final class RenewPushSubscriptionAction
{
    use DetectsConcurrencyErrors;

    public function __construct(
        private readonly PushServiceHosts $hosts,
        private readonly TiePushDeviceToMemberAction $tie,
    ) {}

    /**
     * @param  array{endpoint: string, p256dh: string, auth: string, timezone: string}  $fresh  as PushSubscriptionInput read it
     *
     * @throws PushRenewalContendedException when its rows kept changing under it: nothing was written, and it may be told again
     */
    public function handle(#[SensitiveParameter] string $oldEndpoint, #[SensitiveParameter] string $oldAuth, #[SensitiveParameter] array $fresh): bool
    {
        $canonical = $this->hosts->canonical($oldEndpoint);
        // The old address may already have come back gone from its push service: the worker's report still proves it.
        $old = $canonical === null ? null : PushSubscription::query()->renewable()->where('endpoint_hash', PushSubscription::hashOf($canonical))->first();

        if ($old === null || ! hash_equals($old->auth, $oldAuth) || PushSubscription::hashOf($fresh['endpoint']) === $old->endpoint_hash) {
            return false;
        }

        // The members whose devices this may bring back or join take their locks first, as every tie does: read
        // before the locks, so a member who changed meanwhile has the whole renewal tried again, holding nothing.
        for ($try = 1; $try <= 3; $try++) {
            try {
                $renewed = $this->renewOnce($old, $fresh);
            } catch (Throwable $exception) {
                // Deadlocked on each of its own tries: told again later, like a renewal whose rows kept changing.
                if ($this->causedByConcurrencyError($exception)) {
                    throw new PushRenewalContendedException('The subscription kept deadlocking while it was renewed.', previous: $exception);
                }

                throw $exception;
            }

            if ($renewed !== null) {
                return $renewed;
            }
        }

        throw new PushRenewalContendedException('The subscription kept changing while it was renewed.');
    }

    /**
     * @param  array{endpoint: string, p256dh: string, auth: string, timezone: string}  $fresh
     * @return bool|null whether it was renewed; null when a member of the rows changed before their locks were taken
     */
    private function renewOnce(PushSubscription $old, #[SensitiveParameter] array $fresh): ?bool
    {
        // Tried again on a deadlock: a push the planner queues for the new row meanwhile meets the pushes moved onto
        // it at the one-a-day index, and PostgreSQL stops one of the two.
        return DB::transaction(function () use ($old, $fresh): ?bool {
            $hash = PushSubscription::hashOf($fresh['endpoint']);
            $members = array_values(array_unique(array_filter([
                PushSubscription::query()->whereKey($old->id)->value('user_id'),
                PushSubscription::query()->where('endpoint_hash', $hash)->value('user_id'),
            ])));
            sort($members);

            foreach ($members as $member) {
                User::query()->whereKey($member)->lockForUpdate()->first();
            }

            // Two renewals at once — or a renewal and the page's own subscribing — take turns on the old row, and the
            // second finds it renewed already: still at the old address, or nothing to do.
            $old = PushSubscription::query()->renewable()->whereKey($old->id)->where('endpoint_hash', $old->endpoint_hash)->lockForUpdate()->first();

            if ($old === null) {
                return false;
            }

            $taken = PushSubscription::query()->where('endpoint_hash', $hash)->lockForUpdate()->first();

            // A member the locks above don't cover: tried again from the start.
            foreach ([$old->user_id, $taken?->user_id] as $member) {
                if ($member !== null && ! in_array((int) $member, array_map(intval(...), $members), true)) {
                    return null;
                }
            }

            if ($taken === null) {
                // Back to work if the old address had already come back gone, leading nowhere else.
                $old->forceFill(['endpoint' => $fresh['endpoint'], 'endpoint_hash' => $hash, 'p256dh' => $fresh['p256dh'], 'auth' => $fresh['auth'], 'gone_at' => null, 'gone_reason' => null, 'replaced_by_id' => null])->save();

                // A member's device brought back counts against their devices again.
                if ($old->user_id !== null) {
                    $this->tie->keepWithinLimit((int) $old->user_id, (int) $old->id, CarbonImmutable::now());
                }

                return true;
            }

            if ($taken->is($old) || $taken->gone_at !== null || ! hash_equals($taken->auth, $fresh['auth']) || ! hash_equals($taken->p256dh, $fresh['p256dh'])) {
                return false;
            }

            // The page's row keeps choices of its own — a member's, or ones its person made there, all on included — and takes the old one's otherwise.
            $ownChoices = $taken->user_id !== null || $taken->choices_set_at !== null;
            $taken->forceFill([
                'user_id' => $taken->user_id ?? $old->user_id,
                'visitor_hash' => $taken->visitor_hash ?? $old->visitor_hash,
                'kinds_off' => $ownChoices ? $taken->kinds_off : $old->kinds_off,
                'paused_until' => $ownChoices ? $taken->paused_until : $old->paused_until,
                'choices_set_at' => $ownChoices ? $taken->choices_set_at : $old->choices_set_at,
                'unopened_in_row' => max($taken->unopened_in_row, $old->unopened_in_row),
                'last_sent_at' => $taken->last_sent_at === null || ($old->last_sent_at !== null && $old->last_sent_at->greaterThan($taken->last_sent_at)) ? $old->last_sent_at : $taken->last_sent_at,
            ])->save();
            $now = CarbonImmutable::now();
            PushSubscription::query()->whereKey($old->id)->update(['gone_at' => $now, 'gone_reason' => PushGoneReason::Replaced, 'replaced_by_id' => $taken->id]);
            // Every push goes with the device: one queued, or tried again after a failed send, goes to the address that
            // works, and one sent is opened on the row the device has now, whatever becomes of the old one later. Never
            // onto another member's row: one member's pushes stay theirs, and go with their account; queued, they end.
            if ($old->user_id === null || (int) $taken->user_id === (int) $old->user_id) {
                // A device takes one push a day. A day both rows have keeps the push further on its way — gone out, over
                // going, over one tried before, queued again or ended; that over queued; queued over one that ended before
                // it was ever tried; the new row's when they are even — and the other gives up the day: ended if it was
                // still queued or going, else kept as it is. Then every push moves, so the one kept goes on at the address
                // that works and the history stays the device's.
                $days = array_values(array_intersect(
                    PushDelivery::query()->where('subscription_id', $old->id)->whereNotNull('local_day')->pluck('local_day')->all(),
                    PushDelivery::query()->where('subscription_id', $taken->id)->whereNotNull('local_day')->pluck('local_day')->all(),
                ));
                // Every push about to move, and the new row's on a day both rows have, locked before anything is read or
                // written, at once and in id order as the sender claims them: one it claims meanwhile is seen going out,
                // one judged queued can't be claimed after, and the two never wait on each other.
                $shared = PushDelivery::query()
                    ->where(fn ($query) => $query->where('subscription_id', $old->id)
                        ->when($days !== [], fn ($query) => $query->orWhere(fn ($query) => $query->where('subscription_id', $taken->id)->whereIn('local_day', $days))))
                    ->orderBy('id')->lockForUpdate()->get(['id', 'subscription_id', 'local_day', 'status', 'attempts'])
                    ->whereIn('local_day', $days)->groupBy('local_day');
                // One gone out is the evening's push, and one going would be, so a try queued again beside either would
                // be a second. One already tried — queued again after a failed try, or ended since — may have reached the
                // phone, and keeps its day over one only queued, as the planner keeps it.
                $reach = fn (PushDelivery $push): int => match (true) {
                    $push->status === PushDeliveryStatus::Sent => 4,
                    $push->status === PushDeliveryStatus::Sending => 3,
                    $push->attempts > 0 => 2,
                    $push->status === PushDeliveryStatus::Pending => 1,
                    default => 0,
                };
                $ending = [];
                $keeping = [];

                foreach ($shared as $pair) {
                    $mine = $pair->firstWhere('subscription_id', $old->id);
                    $other = $pair->firstWhere('subscription_id', $taken->id);

                    if ($mine === null || $other === null) {
                        continue;
                    }

                    $loser = $reach($mine) > $reach($other) ? $other : $mine;

                    if (in_array($loser->status, [PushDeliveryStatus::Pending, PushDeliveryStatus::Sending], true)) {
                        $ending[] = (int) $loser->id;
                    } else {
                        $keeping[] = (int) $loser->id;
                    }
                }

                // One still being sent ends too: its answer never puts it back in the queue, and only one that it reached
                // the phone is still written down, as sent.
                if ($ending !== []) {
                    PushDelivery::query()->whereKey($ending)->update(['local_day' => null, 'status' => PushDeliveryStatus::Gone]);
                }

                if ($keeping !== []) {
                    PushDelivery::query()->whereKey($keeping)->update(['local_day' => null]);
                }

                PushDelivery::query()->where('subscription_id', $old->id)->update(['subscription_id' => $taken->id]);
            } else {
                // Now, not at the sender's claim: the old address brought back by then would send them on. One being sent
                // ends too, so a try-again answer or a dead claim never puts it back in the queue.
                PushDelivery::query()->where('subscription_id', $old->id)->whereIn('status', [PushDeliveryStatus::Pending, PushDeliveryStatus::Sending])->update(['status' => PushDeliveryStatus::Gone]);
            }

            if ($taken->user_id !== null) {
                $this->tie->keepWithinLimit((int) $taken->user_id, (int) $taken->id, CarbonImmutable::now());
            }

            return true;
        }, 3);
    }
}
