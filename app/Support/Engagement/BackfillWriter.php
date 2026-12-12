<?php

namespace App\Support\Engagement;

use App\Actions\Engagement\RecordEngagementFactAction;
use App\Enums\EngagementSignal;
use App\Enums\UserRole;
use App\Models\EngagementFact;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Writes the facts the site's history gives (BackfillEngagementFactsAction)
 * in batches rather than one by one: each dated on its member's own day, only
 * a member's — never a Persona's, staff's or a deleted account's — and each
 * once, however often the history is read again. A fact about the member's
 * day is about the day it is dated on.
 *
 * Each batch reads its members again under a shared lock and writes in the
 * same transaction, as a single fact is written (RecordEngagementFactAction):
 * an account deleted while the history is read takes none back.
 */
final class BackfillWriter
{
    private const int BATCH = 1000;

    /** @var list<array{user: int, signal: EngagementSignal, subject: EngagementSubject, at: CarbonImmutable, value: int|null, filters: array<string, string|int>}> */
    private array $pending = [];

    private int $written = 0;

    /** @param  array<string, string|int>  $filters */
    public function add(int $userId, EngagementSignal $signal, EngagementSubject $subject, CarbonImmutable $at, ?int $value = null, array $filters = []): void
    {
        $this->pending[] = ['user' => $userId, 'signal' => $signal, 'subject' => $subject, 'at' => $at, 'value' => $value, 'filters' => $filters];

        // A day active in the history is a day of the member's streak too: the Loyalty medals count its days in a row.
        if ($signal === EngagementSignal::DayActive) {
            $this->pending[] = ['user' => $userId, 'signal' => EngagementSignal::StreakDay, 'subject' => $subject, 'at' => $at, 'value' => 1, 'filters' => []];
        }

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

        $pending = $this->pending;
        $this->pending = [];

        $this->written += DB::transaction(function () use ($pending): int {
            $zones = User::query()
                ->whereKey(array_values(array_unique(array_column($pending, 'user'))))
                ->where('role', UserRole::User->value)
                ->whereNull('anonymized_at')
                // Ascending, the order every write that holds several accounts takes them in.
                ->orderBy('id')
                ->sharedLock()
                ->get(['id', 'timezone', 'visit_country', 'signup_country'])
                ->mapWithKeys(fn (User $user): array => [(int) $user->id => EngagementDay::zoneOf($user)])
                ->all();

            $rows = [];

            foreach ($pending as $fact) {
                $zone = $zones[$fact['user']] ?? null;

                if ($zone === null) {
                    continue;
                }

                $day = EngagementDay::of($fact['at'], $zone);
                $subject = $fact['subject']->isTheDay() ? EngagementSubject::day($day) : $fact['subject'];
                $rows[] = RecordEngagementFactAction::row(EngagementFact::ownerOfUser($fact['user']), $fact['user'], $fact['signal'], $subject, $fact['at'], $day, $fact['value'], $fact['filters']);
            }

            return $rows === [] ? 0 : EngagementFact::query()->insertOrIgnore($rows);
        });

        return $this->written;
    }
}
