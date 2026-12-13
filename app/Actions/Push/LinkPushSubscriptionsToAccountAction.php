<?php

namespace App\Actions\Push;

use App\Models\PushSubscription;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Ties a browser's subscriptions to the account it signs in to, and back
 * off it when it signs out (docs/architecture/push.md, "Subscriptions"): the
 * account's pushes reach the devices it is signed in on, and a shared
 * computer stops getting them once its person has left. Found by the
 * browser's visitor cookie, or by the subscriptions this session has seen —
 * a browser that doesn't let the site measure has no cookie to find them by.
 * A device newly tied takes the member's choices.
 */
final class LinkPushSubscriptionsToAccountAction
{
    public function __construct(private readonly TiePushDeviceToMemberAction $tie) {}

    /**
     * The browser's devices — a handful at most, one a push service each —
     * tied to the member, each whole or not at all.
     *
     * @param  list<int>  $sessionSubscriptions
     */
    public function link(?string $visitorHash, array $sessionSubscriptions, User $user): void
    {
        $now = CarbonImmutable::now();

        // A row renewed since its id was read is found ended, and the tie takes the row that took its place under
        // their locks: a renewal at the moment of signing in never leaves the device behind.
        $devices = $this->found($visitorHash, $sessionSubscriptions, leading: true)
            ->where(fn ($query) => $query->whereNotNull('gone_at')->orWhereNull('user_id')->orWhere('user_id', '!=', $user->getKey()))
            ->get();

        foreach ($devices as $device) {
            $this->tie->handle($device, $user, $now);
        }
    }

    /** @param  list<int>  $sessionSubscriptions */
    public function unlink(?string $visitorHash, array $sessionSubscriptions, User $user): void
    {
        // Ended ones a renewal could still bring back too: they come back untied. Under the member's lock, as every
        // change to a member's devices is made.
        DB::transaction(function () use ($visitorHash, $sessionSubscriptions, $user): void {
            User::query()->whereKey($user->getKey())->lockForUpdate()->first();
            $this->found($visitorHash, $sessionSubscriptions, renewable: true)->where('user_id', $user->getKey())->update(['user_id' => null]);
        });
    }

    /**
     * @param  list<int>  $sessionSubscriptions
     * @return Builder<PushSubscription>
     */
    private function found(?string $visitorHash, array $sessionSubscriptions, bool $renewable = false, bool $leading = false)
    {
        $remembered = self::withReplacements($sessionSubscriptions);
        $query = match (true) {
            $renewable => PushSubscription::query()->renewable(),
            // In use, or ended by the renewal that leads on from it.
            $leading => PushSubscription::query()->where(fn ($query) => $query->whereNull('gone_at')->orWhereNotNull('replaced_by_id')),
            default => PushSubscription::query()->active(),
        };

        return $query->where(function ($query) use ($visitorHash, $remembered): void {
            $query->whereKey($remembered === [] ? [0] : $remembered);

            if ($visitorHash !== null) {
                $query->orWhere('visitor_hash', $visitorHash);
            }
        });
    }

    /**
     * What the session remembers, and what took each one's place when its
     * browser renewed it, however many renewals on and never round in a
     * circle: a row leads on only while that renewal is what ended it.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    private static function withReplacements(array $ids): array
    {
        $found = array_fill_keys($ids, true);

        for ($next = $ids; $next !== [];) {
            $next = array_values(array_filter(
                PushSubscription::query()->whereKey($next)->whereNotNull('gone_at')->whereNotNull('replaced_by_id')->pluck('replaced_by_id')->map(intval(...))->all(),
                fn (int $id): bool => ! isset($found[$id]),
            ));
            $found += array_fill_keys($next, true);
        }

        return array_keys($found);
    }
}
