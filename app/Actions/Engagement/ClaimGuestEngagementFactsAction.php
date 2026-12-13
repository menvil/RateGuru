<?php

namespace App\Actions\Engagement;

use App\Enums\EngagementSignal;
use App\Enums\UserRole;
use App\Jobs\Engagement\EvaluateEngagementJob;
use App\Models\Concerns\LocksActorForWrite;
use App\Models\EngagementFact;
use App\Models\EngagementStreak;
use App\Models\User;
use App\Support\Engagement\EngagementDay;
use App\Support\Engagement\EngagementSubject;
use App\Support\Engagement\StreakSettings;
use App\Support\Engagement\StreakTracker;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The facts a guest's browser gathered — games played, duels fought — become
 * the account's that signs up or in from it (docs/architecture/engagement.md,
 * "Guests"), dated again on the account's own days. Where the account has a
 * fact of the same signal for the same subject already, the earlier of the
 * two stays: it is when that happened.
 *
 * Unlike a waiting vote, a fact goes to an account not confirmed yet at once:
 * it changes nothing anybody else sees, and an account that never confirms is
 * purged with its facts. A Persona, a member of staff or a deleted account
 * takes none.
 */
final class ClaimGuestEngagementFactsAction
{
    use LocksActorForWrite;

    private const int CHUNK = 500;

    /** @return int the facts the account has now that were the browser's */
    public function handle(User $user, string $browserHash): int
    {
        // A role known and not a member's settles it; an account just made carries none until it is read again.
        if ($user->role !== null && $user->role !== UserRole::User) {
            return 0;
        }

        $browser = EngagementFact::ownerOfBrowser($browserHash);

        // Most sign-ins come from a browser with nothing waiting: no lock taken for them.
        if (! EngagementFact::query()->where('owner', $browser)->exists()) {
            return 0;
        }

        $account = EngagementFact::ownerOfUser((int) $user->id);

        return DB::transaction(function () use ($user, $browser, $account): int {
            // The account's row first, as every write about an account locks it: one deleted meanwhile takes nothing.
            $locked = $this->lockActor($user);

            if ($locked === null || $locked->anonymized_at !== null || $locked->role !== UserRole::User) {
                return 0;
            }

            // The browser's facts, held for the rest of the claim and the one list it works from: a purge or a browser
            // forgotten meanwhile either deletes them first — and the account keeps what it had — or waits for the claim.
            $facts = EngagementFact::query()->where('owner', $browser)->orderBy('id')->lockForUpdate()->get();

            if ($facts->isEmpty()) {
                return 0;
            }

            // The account's facts the browser has an earlier one of give way to it.
            foreach (array_chunk($this->laterThan($facts, $account), self::CHUNK) as $ids) {
                EngagementFact::query()->whereKey($ids)->delete();
            }

            $zone = EngagementDay::zoneOf($locked);
            $claimed = 0;

            // Written as the account's and then gone from the browser, rather than moved: a fact of the account's
            // that another tab records meanwhile is kept, never a reason for the claim to fail.
            foreach ($facts->chunk(self::CHUNK) as $chunk) {
                $claimed += EngagementFact::query()->insertOrIgnore($chunk->map(fn (EngagementFact $fact): array => [
                    'owner' => $account,
                    'user_id' => (int) $locked->id,
                    'signal' => $fact->signal->value,
                    'subject' => $fact->subject,
                    'occurred_at' => $fact->occurred_at->utc(),
                    'local_day' => EngagementDay::of(CarbonImmutable::instance($fact->occurred_at), $zone),
                    'value' => $fact->value,
                    'filters' => $fact->filters === null ? null : json_encode($fact->filters, JSON_THROW_ON_ERROR),
                    'created_at' => $fact->created_at->utc(),
                ])->values()->all());

                EngagementFact::query()->whereKey($chunk->modelKeys())->delete();
            }

            // The days the guest did a counted thing on are days of the account's streak — before its last too, so a day
            // done as a guest between two of the account's fills the gap — and the streak is read again from them all.
            $settings = StreakSettings::current();
            $guestDays = $facts->filter(fn (EngagementFact $fact): bool => $settings->counts($fact->signal))
                ->map(fn (EngagementFact $fact): string => EngagementDay::of(CarbonImmutable::instance($fact->occurred_at), $zone))
                ->unique()->sort()->values();

            if ($guestDays->isNotEmpty() && EngagementStreak::query()->whereKey($locked->id)->exists()) {
                $guestDays->each(fn (string $day) => app(RecordEngagementFactAction::class)->writeForMember((int) $locked->id, EngagementSignal::StreakDay, EngagementSubject::day($day), CarbonImmutable::now(), $day, 1));
                StreakTracker::rebuild((int) $locked->id);
            } else {
                $guestDays->each(fn (string $day) => app(StreakTracker::class)->countDay((int) $locked->id, $day, CarbonImmutable::now()));
            }

            // The facts the account now has are looked at for XP and the level, once the claim commits.
            if ($claimed > 0) {
                EvaluateEngagementJob::dispatch((int) $locked->id)->afterCommit();
            }

            return $claimed;
        });
    }

    /**
     * The ids of the account's facts that one of the browser's, of the same signal and subject, happened before.
     *
     * @param  Collection<int, EngagementFact>  $facts  the browser's
     * @return list<int>
     */
    private function laterThan(Collection $facts, string $account): array
    {
        $browsers = [];

        foreach ($facts as $fact) {
            $browsers[$fact->signal->value."\n".$fact->subject] = $fact->occurred_at;
        }

        $signals = $facts->map(fn (EngagementFact $fact): string => $fact->signal->value)->unique()->values()->all();
        $later = [];

        foreach ($facts->pluck('subject')->unique()->chunk(self::CHUNK) as $subjects) {
            $theirs = EngagementFact::query()
                ->where('owner', $account)
                ->whereIn('signal', $signals)
                ->whereIn('subject', $subjects->values()->all())
                ->lockForUpdate()
                ->get(['id', 'signal', 'subject', 'occurred_at']);

            foreach ($theirs as $fact) {
                $browserAt = $browsers[$fact->signal->value."\n".$fact->subject] ?? null;

                if ($browserAt !== null && $browserAt->lessThan($fact->occurred_at)) {
                    $later[] = (int) $fact->id;
                }
            }
        }

        return $later;
    }
}
