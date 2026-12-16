<?php

namespace App\Queries\Push;

use App\Enums\PushDeliveryStatus;
use App\Enums\PushKind;
use App\Enums\UserStatus;
use App\Models\Post;
use App\Models\PushDelivery;
use App\Models\PushMessage;
use App\Models\PushSubscription;
use App\Models\User;
use App\Models\WaitingVote;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * What the daily push decides by (docs/architecture/push.md, "The daily
 * push"), read for many people at once: their devices, what those devices
 * were already sent, when their accounts were last seen, and their votes
 * still waiting for an account. A person's history is their devices' — so a
 * device that moves from a guest to an account brings what it was sent
 * with it. Read-only.
 */
final class DailyPushFactsQuery
{
    /** How far back a device's pushes matter: a come-back run is a week, a waiting vote's notice longer. */
    public const int HISTORY_DAYS = 60;

    /** @return list<PushKind> the kinds an administrator left on */
    public function enabledKinds(): array
    {
        return PushMessage::query()->where('enabled', true)->get()->map(fn (PushMessage $message): PushKind => $message->kind)
            ->filter(fn (PushKind $kind): bool => in_array($kind, PushKind::messages(), true))->values()->all();
    }

    /**
     * Every active subscription of a guest or of a member in good standing —
     * an account limited, banned or closed gets no pushes — only the columns
     * planning reads.
     *
     * @return Collection<int, PushSubscription>
     */
    public function devices(): Collection
    {
        return PushSubscription::query()->active()
            ->where(fn ($query) => $query->whereNull('user_id')->orWhereIn('user_id', User::query()->where('status', UserStatus::Active)->select('id')))
            ->get(['id', 'user_id', 'visitor_hash', 'locale', 'timezone', 'kinds_off', 'paused_until', 'unopened_in_row', 'last_seen_at'])
            ->toBase();
    }

    /**
     * What these people were told of one kind since the history began: the
     * pushes queued for them, on any device — replaced or retired ones too —
     * and never another person's on a device they share. Not cancelled,
     * dropped or failed ones, which reached nobody.
     *
     * @param  list<string>  $personKeys
     * @return Collection<string, Collection<int, PushDelivery>>
     */
    public function told(PushKind $kind, array $personKeys, CarbonImmutable $now): Collection
    {
        if ($personKeys === []) {
            return collect();
        }

        return PushDelivery::query()->whereIn('person_key', $personKeys)
            ->where('kind', $kind->value)
            ->whereIn('status', [PushDeliveryStatus::Pending->value, PushDeliveryStatus::Sending->value, PushDeliveryStatus::Sent->value])
            ->where('due_at', '>', $now->subDays(self::HISTORY_DAYS))
            ->get(['person_key', 'subject', 'created_at'])
            ->toBase()
            ->groupBy('person_key');
    }

    /**
     * The pushes these devices were queued since the history began — not
     * cancelled, dropped or failed ones, which reached nobody.
     *
     * @param  list<int>  $deviceIds
     * @return Collection<int, PushDelivery>
     */
    public function history(array $deviceIds, CarbonImmutable $now): Collection
    {
        if ($deviceIds === []) {
            return collect();
        }

        return PushDelivery::query()->whereIn('subscription_id', $deviceIds)
            ->where('kind', '!=', PushKind::Test->value)
            ->whereIn('status', [PushDeliveryStatus::Pending->value, PushDeliveryStatus::Sending->value, PushDeliveryStatus::Sent->value])
            ->where('due_at', '>', $now->subDays(self::HISTORY_DAYS))
            ->get(['subscription_id', 'kind', 'local_day', 'subject', 'due_at'])
            ->toBase();
    }

    /**
     * When each of these accounts was last seen on the site, by id.
     *
     * @param  list<int>  $userIds
     * @return array<int, CarbonImmutable>
     */
    public function accountsLastSeen(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        return User::query()->whereKey($userIds)->whereNotNull('last_seen_at')->get(['id', 'last_seen_at'])
            ->mapWithKeys(fn (User $user): array => [(int) $user->id => CarbonImmutable::parse($user->last_seen_at)])->all();
    }

    /**
     * The newest vote still waiting for an account on a post anyone can see,
     * by owner — the votes the site's own bar shows.
     *
     * @param  list<string>  $owners  b:{browser}, u:{user}
     * @return array<string, CarbonImmutable>
     */
    public function newestWaitingVotes(array $owners): array
    {
        if ($owners === []) {
            return [];
        }

        return WaitingVote::query()->whereIn('owner', $owners)->whereIn('post_id', Post::query()->published()->select('id'))
            ->get(['owner', 'created_at'])
            ->groupBy('owner')
            ->map(fn (Collection $votes): CarbonImmutable => CarbonImmutable::parse($votes->max('created_at')))
            ->all();
    }
}
