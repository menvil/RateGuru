<?php

namespace App\Actions\Profile;

use App\Enums\AnalyticsStep;
use App\Models\AccountAttribution;
use App\Models\AccountBrowser;
use App\Models\AnalyticsGamePid;
use App\Models\AnalyticsMoment;
use App\Models\AnalyticsPerson;
use App\Models\AnalyticsPid;
use App\Models\AnalyticsVisit;
use App\Models\AppOpen;
use App\Models\EngagementFact;
use App\Models\GameAssignment;
use App\Models\GameAttempt;
use App\Models\GameEvent;
use App\Models\PushSubscription;
use App\Models\TrafficVisit;
use App\Models\User;
use App\Support\Analytics\AnalyticsVisitRow;

/**
 * Cuts the tie between a deleted account and the browsers it played and
 * came in from, while keeping every count they took part in.
 *
 * A browser is known by the hash of its visitor cookie (`visitor_hash`),
 * which stays in the browser after the account is gone. Games, the traffic
 * tracker and Analytics all keep it: left as it was, the account's games
 * would still name the browser, and every later visit of that browser would
 * join the deleted person's history. So each browser the account is known by
 * — through the tracker, its credited sign-up, or the games it played — is
 * given a new hash, random and never issued to any browser, everywhere it is
 * stored: attempts, events, assignments, visits and Analytics' own copies.
 * A push subscription made in the browser loses its browser altogether.
 *
 * One new hash for each old one, the same in every table: one browser stays
 * one visitor in every count, every distinct number Analytics shows stays as
 * it was, and Analytics' people keep their numbers in its precomputed cells
 * (only the key that finds a person's number changes). What is lost is only
 * the way back from the browser to the history. The moments of the account's
 * own steps, which no browser's hash finds, are the caller's to change once
 * the account's links are gone (ForgetMemberMomentsAction).
 *
 * Not a browser another account is known by too — a computer two people
 * share: its history is that account's as much, and the hash stays, so the
 * account still finds its own visits and plays. Only a living account keeps
 * it so: once the last of them is deleted too, the browser is forgotten,
 * the rows of the accounts deleted before with it.
 *
 * Runs inside the caller's transaction (AnonymizeUserAccountAction), which
 * first locks the account with every account it shares a browser with
 * (lockWithAccountsSharingItsBrowsers), and before the tracker's own links
 * to the account are deleted. Every update reads by an indexed column of
 * the browser hash.
 */
final class ForgetAccountBrowsersAction
{
    /**
     * Locks the account and every other account it shares a browser with,
     * living or deleted, in the order of their ids: the first thing the
     * deletion's transaction does. Two deletions of accounts that share a
     * browser then take turns, rather than each reading the other as living
     * before it commits and both keeping the browser; locked in one order,
     * they never wait on each other.
     */
    public function lockWithAccountsSharingItsBrowsers(int $userId): void
    {
        $ids = array_values(array_unique([$userId, ...array_column($this->othersKnownBy($this->browsersKnownBy($userId), $userId), 'user_id')]));

        User::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->pluck('id');
    }

    /** @return array<string, string> the new hash of each browser forgotten, by the old one */
    public function execute(int $userId): array
    {
        $renamed = [];

        foreach ($this->browsersOf($userId) as $old) {
            $renamed[$old] = hash('sha256', random_bytes(32));
            $this->rekey($old, $renamed[$old]);
        }

        return $renamed;
    }

    /** @return list<string> every browser hash the account is known by, and no other living account is */
    private function browsersOf(int $userId): array
    {
        $hashes = $this->browsersKnownBy($userId);

        if ($hashes === []) {
            return [];
        }

        $others = $this->othersKnownBy($hashes, $userId);

        // Whether each is living, read with a lock: an account deleted
        // meanwhile is read as its committed tombstone, under any isolation
        // level. A deleted account's tracker links are gone already, and its
        // attempts and events, which keep its id, do not hold the browser.
        $living = User::query()->whereKey(array_values(array_unique(array_column($others, 'user_id'))))
            ->whereNull('anonymized_at')->lockForUpdate()->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();

        $shared = array_column(array_filter($others, fn (array $other): bool => in_array($other['user_id'], $living, true)), 'visitor_hash');

        return array_values(array_diff($hashes, $shared));
    }

    /** @return list<string> every browser hash the account is known by: through the tracker, its credited sign-up, or the games it played */
    private function browsersKnownBy(int $userId): array
    {
        return array_values(array_unique(array_filter(array_merge(
            AccountBrowser::query()->where('user_id', $userId)->pluck('visitor_hash')->all(),
            AccountAttribution::query()->where('user_id', $userId)->whereNotNull('visitor_hash')->pluck('visitor_hash')->all(),
            GameAttempt::query()->where('user_id', $userId)->whereNotNull('visitor_hash')->distinct()->pluck('visitor_hash')->all(),
            GameEvent::query()->where('user_id', $userId)->whereNotNull('visitor_hash')->distinct()->pluck('visitor_hash')->all(),
        ), fn (mixed $hash): bool => is_string($hash) && $hash !== '')));
    }

    /**
     * @param  list<string>  $hashes
     * @return list<array{visitor_hash: string, user_id: int}> every other account each of these browsers is known by, the same ways
     */
    private function othersKnownBy(array $hashes, int $userId): array
    {
        if ($hashes === []) {
            return [];
        }

        $others = [];

        foreach ([AccountBrowser::query(), AccountAttribution::query(), GameAttempt::query(), GameEvent::query()] as $query) {
            $rows = $query->whereIn('visitor_hash', $hashes)->whereNotNull('user_id')->where('user_id', '!=', $userId)
                ->distinct()->get(['visitor_hash', 'user_id']);

            foreach ($rows as $row) {
                $others[] = ['visitor_hash' => (string) $row->getAttribute('visitor_hash'), 'user_id' => (int) $row->getAttribute('user_id')];
            }
        }

        return $others;
    }

    private function rekey(string $old, string $new): void
    {
        $oldKey = AnalyticsVisitRow::key($old);
        $newKey = AnalyticsVisitRow::key($new);

        // Analytics' copy of a visit shares the visit's id and keeps no index
        // by browser on purpose, so it is found through the visits.
        TrafficVisit::query()->where('visitor_hash', $old)->select('id')->chunkById(500, function ($visits) use ($newKey, $new): void {
            $ids = $visits->pluck('id')->all();
            AnalyticsVisit::query()->whereKey($ids)->update(['visitor_key' => $newKey]);
            // What the visits recorded, the browser's or a member's until now: with no account known of it, the browser's again.
            AnalyticsMoment::query()->whereIn('visit_id', $ids)->whereIn('step', AnalyticsStep::ofVisits())->update(['person_key' => $newKey]);
            // Only where the refresh keeps the hash at all: a game's or a paid click's visit (AnalyticsVisitRow).
            AnalyticsVisit::query()->whereKey($ids)->whereNotNull('visitor_hash')->update(['visitor_hash' => $new]);
        });

        TrafficVisit::query()->where('visitor_hash', $old)->update(['visitor_hash' => $new]);
        AnalyticsPid::query()->whereKey($oldKey)->update(['visitor_key' => $newKey]);
        AnalyticsPerson::query()->whereKey($oldKey)->update(['visitor_key' => $newKey]);
        AnalyticsGamePid::query()->whereKey($old)->update(['visitor_hash' => $new]);

        GameAttempt::query()->where('visitor_hash', $old)->update(['visitor_hash' => $new]);
        GameEvent::query()->where('visitor_hash', $old)->update(['visitor_hash' => $new]);
        // An open assignment is held by its browser's key.
        GameAssignment::query()->where('visitor_hash', $old)->whereNotNull('active_key')->update(['active_key' => 'v:'.$new]);
        GameAssignment::query()->where('visitor_hash', $old)->update(['visitor_hash' => $new]);
        // A guest's push subscription made in the same browser keeps its pushes, and loses the browser altogether: a
        // subscription its browser still names would lead straight to the new hash, and so to the history.
        PushSubscription::query()->where('visitor_hash', $old)->update(['visitor_hash' => null]);
        // What the browser gathered for Engagement as a guest would go to the next account signing in there: gone.
        EngagementFact::query()->where('owner', EngagementFact::ownerOfBrowser($old))->delete();
        // The installed app's opens in that browser stay counted, under the new hash.
        AppOpen::query()->where('owner_key', 'b:'.$old)->update(['owner_key' => 'b:'.$new]);
    }
}
