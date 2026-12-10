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

            // The account's facts the browser has an earlier one of give way to it. Read by id and deleted by id: no
            // engine is asked to delete from a table its own subquery reads.
            foreach (array_chunk($this->laterThanTheBrowsers($account, $browser), self::CHUNK) as $ids) {
                EngagementFact::query()->whereKey($ids)->delete();
            }

            $zone = EngagementDay::zoneOf($locked);
            $facts = EngagementFact::query()->where('owner', $browser)->orderBy('id')->get();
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

                EngagementFact::query()->whereKey($chunk->modelKeys())->where('owner', $browser)->delete();
            }

            return $claimed;
        });
    }

    /**
     * The ids of the account's facts the browser has a fact of the same signal and subject for from before them.
     *
     * @return list<int>
     */
    private function laterThanTheBrowsers(string $account, string $browser): array
    {
        return EngagementFact::query()
            ->where('owner', $account)
            ->whereExists(fn (Builder $query) => $query->from('engagement_facts as browser')
                ->where('browser.owner', $browser)
                ->whereColumn('browser.signal', 'engagement_facts.signal')
                ->whereColumn('browser.subject', 'engagement_facts.subject')
                ->whereColumn('browser.occurred_at', '<', 'engagement_facts.occurred_at'))
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }
}
