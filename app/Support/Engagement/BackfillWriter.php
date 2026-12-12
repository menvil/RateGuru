<?php

namespace App\Support\Engagement;

use App\Actions\Engagement\RecordEngagementFactAction;
use App\Enums\EngagementSignal;
use App\Enums\UserRole;
use App\Models\EngagementFact;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Writes the facts the site's history gives (BackfillEngagementFactsAction)
 * in batches rather than one by one: each dated on its member's own day, only
 * a member's — never a Persona's, staff's or a deleted account's — and each
 * once, however often the history is read again. A fact about the member's
 * day is about the day it is dated on.
 */
final class BackfillWriter
{
    private const int BATCH = 1000;

    /** @var list<array{user: int, signal: EngagementSignal, subject: EngagementSubject, at: CarbonImmutable, value: int|null, filters: array<string, string|int>}> */
    private array $pending = [];

    /** @var array<int, string|false> each account's zone; false for one that is no member */
    private array $zones = [];

    private int $written = 0;

    public function add(int $userId, EngagementSignal $signal, EngagementSubject $subject, CarbonImmutable $at, ?int $value = null, array $filters = []): void
    {
        $this->pending[] = ['user' => $userId, 'signal' => $signal, 'subject' => $subject, 'at' => $at, 'value' => $value, 'filters' => $filters];

        if (count($this->pending) >= self::BATCH) {
            $this->flush();
        }
    }

    /** @return int the facts written so far that were not there before */
    public function flush(): int
    {
        if ($this->pending === []) {
            return $this->written;
        }

        $this->learnZones(array_values(array_unique(array_column($this->pending, 'user'))));
        $rows = [];
        $now = CarbonImmutable::now()->utc();

        foreach ($this->pending as $fact) {
            $zone = $this->zones[$fact['user']] ?? false;

            if ($zone === false) {
                continue;
            }

            $day = EngagementDay::of($fact['at'], $zone);
            $subject = $fact['subject']->isTheDay() ? EngagementSubject::day($day) : $fact['subject'];
            $filters = RecordEngagementFactAction::filters($fact['signal'], $fact['filters']);

            $rows[] = [
                'owner' => EngagementFact::ownerOfUser($fact['user']),
                'user_id' => $fact['user'],
                'signal' => $fact['signal']->value,
                'subject' => $subject->key,
                'occurred_at' => $fact['at']->utc(),
                'local_day' => $day,
                'value' => $fact['value'],
                'filters' => $filters === [] ? null : json_encode($filters, JSON_THROW_ON_ERROR),
                'created_at' => $now,
            ];
        }

        $this->pending = [];

        if ($rows !== []) {
            $this->written += EngagementFact::query()->insertOrIgnore($rows);
        }

        return $this->written;
    }

    /** @param  list<int>  $ids */
    private function learnZones(array $ids): void
    {
        $unknown = array_values(array_filter($ids, fn (int $id): bool => ! array_key_exists($id, $this->zones)));

        if ($unknown === []) {
            return;
        }

        foreach ($unknown as $id) {
            $this->zones[$id] = false;
        }

        User::query()->whereKey($unknown)
            ->where('role', UserRole::User->value)
            ->whereNull('anonymized_at')
            ->get(['id', 'timezone', 'visit_country', 'signup_country'])
            ->each(function (User $user): void {
                $this->zones[(int) $user->id] = EngagementDay::zoneOf($user);
            });

        // A run over a large history should not keep every account it met.
        if (count($this->zones) > 20_000) {
            $this->zones = array_slice($this->zones, -10_000, null, true);
        }
    }
}
