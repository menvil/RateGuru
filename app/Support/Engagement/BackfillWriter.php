<?php

namespace App\Support\Engagement;

use App\Actions\Engagement\RecordEngagementFactAction;
use App\Enums\EngagementSignal;
use App\Enums\UserRole;
use App\Models\EngagementFact;
use App\Models\EngagementStreak;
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

    private ?StreakSettings $settings = null;

    /** @var array<int, true> the members a streak day was brought in for: their streak is read again from them */
    private array $streakUsers = [];

    /** @param  array<string, string|int>  $filters */
    public function add(int $userId, EngagementSignal $signal, EngagementSubject $subject, CarbonImmutable $at, ?int $value = null, array $filters = []): void
    {
        $this->pending[] = ['user' => $userId, 'signal' => $signal, 'subject' => $subject, 'at' => $at, 'value' => $value, 'filters' => $filters];

        // A day of the history the streak rules count — a vote, a comment, a game finished, as the site counts them now;
        // a day the site was only opened, where opening it counts — is a day of the member's streak too: the Loyalty
        // medals count its days in a row.
        $settings = $this->settings ??= StreakSettings::current();

        if ($settings->counts($signal) || ($signal === EngagementSignal::DayActive && in_array('visit', $settings->acts, true))) {
            $this->pending[] = ['user' => $userId, 'signal' => EngagementSignal::StreakDay, 'subject' => EngagementSubject::theDay(), 'at' => $at, 'value' => 1, 'filters' => []];
            $this->streakUsers[$userId] = true;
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
        $streakUsers = array_keys($this->streakUsers);
        sort($streakUsers);
        $this->pending = [];
        $this->streakUsers = [];

        $this->written += DB::transaction(function () use ($pending, $streakUsers): int {
            // The batch's members held in one pass, ascending — the order every write that holds several accounts takes
            // them in, so the history never holds one while it waits for a lower one. Shared; held alone, every one of
            // them, where the batch reads any member's streak again, before any fact is written: a member's own action
            // holds them, shared, before it writes its fact and counts its day, so the action waits for the history or
            // the history for the action, neither holding what the other waits on.
            $members = User::query()
                ->whereKey(array_values(array_unique(array_column($pending, 'user'))))
                ->where('role', UserRole::User->value)
                ->whereNull('anonymized_at')
                ->orderBy('id');

            $zones = ($streakUsers === [] ? $members->sharedLock() : $members->lockForUpdate())
                ->get(['id', 'timezone', 'visit_country', 'signup_country'])
                ->mapWithKeys(fn (User $user): array => [(int) $user->id => EngagementDay::zoneOf($user)])
                ->all();

            $rows = [];
            /** @var array<int, list<string>> $streakDays the days the history brings in as streak days, each member's */
            $streakDays = [];

            foreach ($pending as $fact) {
                $zone = $zones[$fact['user']] ?? null;

                if ($zone === null) {
                    continue;
                }

                $day = EngagementDay::of($fact['at'], $zone);
                $subject = $fact['subject']->isTheDay() ? EngagementSubject::day($day) : $fact['subject'];
                $rows[] = RecordEngagementFactAction::row(EngagementFact::ownerOfUser($fact['user']), $fact['user'], $fact['signal'], $subject, $fact['at'], $day, $fact['value'], $fact['filters']);

                if ($fact['signal'] === EngagementSignal::StreakDay) {
                    $streakDays[$fact['user']][] = $day;
                }
            }

            // A streak already kept, held while its days are brought in and read again from them in the same transaction:
            // an action meanwhile waits, then sees both, never the days without the streak read from them.
            $held = $streakUsers === [] ? collect() : EngagementStreak::query()->whereKey($streakUsers)->orderBy('user_id')->lockForUpdate()->get();
            $written = $rows === [] ? 0 : EngagementFact::query()->insertOrIgnore($rows);

            foreach ($held as $streak) {
                // A day a freeze kept that the history shows they acted on: theirs, the freeze given back.
                $days = array_map(fn (string $day): string => EngagementSubject::day($day)->key, array_values(array_unique($streakDays[$streak->user_id] ?? [])));
                $frozen = $days === [] ? [] : EngagementFact::query()->where('owner', EngagementFact::ownerOfUser((int) $streak->user_id))
                    ->where('signal', EngagementSignal::StreakDay->value)->whereIn('subject', $days)->where('value', 0)->pluck('local_day')->all();

                foreach ($frozen as $day) {
                    StreakTracker::thaw($streak, (string) $day);
                }

                // A run of the history it did not see counts.
                StreakTracker::rebuild((int) $streak->user_id);
            }

            return $written;
        });

        return $this->written;
    }
}
