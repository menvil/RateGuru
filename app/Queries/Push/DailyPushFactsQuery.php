<?php

namespace App\Queries\Push;

use App\Enums\PushKind;
use App\Models\PushDelivery;
use App\Models\PushMessage;
use App\Models\WaitingVote;
use Carbon\CarbonImmutable;

/**
 * What the daily push decides by, for one person (docs/architecture/push.md,
 * "The daily push"): what they were already sent, and their votes still
 * waiting for an account. Read-only.
 */
final class DailyPushFactsQuery
{
    /** @return list<PushKind> the kinds an administrator left on */
    public function enabledKinds(): array
    {
        return PushMessage::query()->where('enabled', true)->get()->map(fn (PushMessage $message): PushKind => $message->kind)
            ->filter(fn (PushKind $kind): bool => in_array($kind, PushKind::messages(), true))->values()->all();
    }

    /** Whether the person was sent a push for this day of theirs already, or one less than the gap ago. */
    public function sentLately(string $personKey, string $localDay, CarbonImmutable $since): bool
    {
        return PushDelivery::query()->where('person_key', $personKey)
            ->where(fn ($query) => $query->where('local_day', $localDay)->orWhere('created_at', '>', $since))
            ->exists();
    }

    public function lastOfKind(string $personKey, PushKind $kind): ?CarbonImmutable
    {
        $at = PushDelivery::query()->where('person_key', $personKey)->where('kind', $kind)->max('created_at');

        return $at === null ? null : CarbonImmutable::parse((string) $at);
    }

    public function countOfKindSince(string $personKey, PushKind $kind, CarbonImmutable $since): int
    {
        return PushDelivery::query()->where('person_key', $personKey)->where('kind', $kind)->where('created_at', '>', $since)->count();
    }

    /** @param  list<string>  $owners  WaitingVote owners: b:{browser}, u:{user} */
    public function newestWaitingVote(array $owners): ?CarbonImmutable
    {
        if ($owners === []) {
            return null;
        }

        $at = WaitingVote::query()->whereIn('owner', $owners)->max('created_at');

        return $at === null ? null : CarbonImmutable::parse((string) $at);
    }
}
