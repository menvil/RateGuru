<?php

namespace App\Actions\Engagement;

use App\Enums\UserRole;
use App\Models\Concerns\LocksActorForWrite;
use App\Models\EngagementFact;
use App\Models\User;
use App\Support\Engagement\EngagementDay;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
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
 * purged with its facts. A Persona or a member of staff takes none.
 */
final class ClaimGuestEngagementFactsAction
{
    use LocksActorForWrite;

    /** @return int the facts the account has now that were the browser's */
    public function handle(User $user, string $browserHash): int
    {
        if ($user->role !== UserRole::User) {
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

            // The browser's facts the account has an earlier or equal one of go; then the account's the browser has
            // an earlier one of. Read by id first and deleted by id: no engine is asked to delete from a table its
            // own subquery reads.
            $this->deleteByIds($this->sameAs($browser, $account, '<='));
            $this->deleteByIds($this->sameAs($account, $browser, '<'));

            $zone = EngagementDay::zoneOf($locked);
            $byDay = [];

            foreach (EngagementFact::query()->where('owner', $browser)->get(['id', 'occurred_at']) as $fact) {
                $byDay[EngagementDay::of(CarbonImmutable::instance($fact->occurred_at), $zone)][] = (int) $fact->id;
            }

            $claimed = 0;

            // One update for each of the account's days: a week of a guest's games is a handful of them.
            foreach ($byDay as $day => $ids) {
                foreach (array_chunk($ids, 1000) as $chunk) {
                    $claimed += EngagementFact::query()->whereKey($chunk)->where('owner', $browser)
                        ->update(['owner' => $account, 'user_id' => (int) $locked->id, 'local_day' => (string) $day]);
                }
            }

            return $claimed;
        });
    }

    /**
     * The ids of `$owner`'s facts that `$other` has a fact of the same signal and subject for, at `$operator` their
     * moment.
     *
     * @return list<int>
     */
    private function sameAs(string $owner, string $other, string $operator): array
    {
        return EngagementFact::query()
            ->where('owner', $owner)
            ->whereExists(fn (Builder $query) => $query->from('engagement_facts as other')
                ->where('other.owner', $other)
                ->whereColumn('other.signal', 'engagement_facts.signal')
                ->whereColumn('other.subject', 'engagement_facts.subject')
                ->whereColumn('other.occurred_at', $operator, 'engagement_facts.occurred_at'))
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    /** @param  list<int>  $ids */
    private function deleteByIds(array $ids): void
    {
        foreach (array_chunk($ids, 1000) as $chunk) {
            EngagementFact::query()->whereKey($chunk)->delete();
        }
    }
}
