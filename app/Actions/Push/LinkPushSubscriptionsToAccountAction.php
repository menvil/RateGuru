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

        foreach ($this->found($visitorHash, $sessionSubscriptions)->where(fn ($query) => $query->whereNull('user_id')->orWhere('user_id', '!=', $user->getKey()))->get() as $device) {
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
    private function found(?string $visitorHash, array $sessionSubscriptions, bool $renewable = false)
    {
        $remembered = $sessionSubscriptions === [] ? [0] : $sessionSubscriptions;
        $query = $renewable ? PushSubscription::query()->renewable() : PushSubscription::query()->active();

        return $query->where(function ($query) use ($visitorHash, $remembered): void {
            // What the session remembers, and what took its place when its browser renewed it.
            $query->whereKey($remembered)
                ->orWhereIn('id', PushSubscription::query()->whereKey($remembered)->whereNotNull('gone_at')->whereNotNull('replaced_by_id')
                    // Ended by that replacement — a renewal writes both at once — not by something since.
                    ->whereColumn('replaced_at', '>=', 'gone_at')->select('replaced_by_id'));

            if ($visitorHash !== null) {
                $query->orWhere('visitor_hash', $visitorHash);
            }
        });
    }
}
