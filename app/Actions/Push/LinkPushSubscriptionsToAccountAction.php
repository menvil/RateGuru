<?php

namespace App\Actions\Push;

use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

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
    public function __construct(private readonly AdoptMemberPushChoicesAction $adopt) {}

    /** @param  list<int>  $sessionSubscriptions */
    public function link(?string $visitorHash, array $sessionSubscriptions, User $user): void
    {
        foreach ($this->found($visitorHash, $sessionSubscriptions)->where(fn ($query) => $query->whereNull('user_id')->orWhere('user_id', '!=', $user->getKey()))->get() as $device) {
            PushSubscription::query()->whereKey($device->id)->update(['user_id' => $user->getKey()]);
            $this->adopt->handle($device, $user);
        }
    }

    /** @param  list<int>  $sessionSubscriptions */
    public function unlink(?string $visitorHash, array $sessionSubscriptions, User $user): void
    {
        $this->found($visitorHash, $sessionSubscriptions)->where('user_id', $user->getKey())->update(['user_id' => null]);
    }

    /**
     * @param  list<int>  $sessionSubscriptions
     * @return Builder<PushSubscription>
     */
    private function found(?string $visitorHash, array $sessionSubscriptions)
    {
        return PushSubscription::query()->active()->where(function ($query) use ($visitorHash, $sessionSubscriptions): void {
            $query->whereKey($sessionSubscriptions === [] ? [0] : $sessionSubscriptions);

            if ($visitorHash !== null) {
                $query->orWhere('visitor_hash', $visitorHash);
            }
        });
    }
}
