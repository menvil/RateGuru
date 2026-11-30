<?php

namespace App\Actions\Profile;

use App\Models\AccountAttribution;
use App\Models\AccountBrowser;
use App\Models\AnalyticsGamePid;
use App\Models\AnalyticsPerson;
use App\Models\AnalyticsPid;
use App\Models\AnalyticsVisit;
use App\Models\GameAssignment;
use App\Models\GameAttempt;
use App\Models\GameEvent;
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
 *
 * One new hash for each old one, the same in every table: one browser stays
 * one visitor in every count, every distinct number Analytics shows stays as
 * it was, and Analytics' people keep their numbers in its precomputed cells
 * (only the key that finds a person's number changes). What is lost is only
 * the way back from the browser to the history.
 *
 * Not a browser another account is known by too — a computer two people
 * share: its history is that account's as much, and the hash stays, so the
 * account still finds its own visits and plays. Only a living account keeps
 * it so: once the last of them is deleted too, the browser is forgotten,
 * the rows of the accounts deleted before with it.
 *
 * Runs inside the caller's transaction (AnonymizeUserAccountAction), on the
 * account it has locked, before the tracker's own links to the account are
 * deleted. Every update reads by an indexed column of the browser hash.
 */
final class ForgetAccountBrowsersAction
{
    public function execute(int $userId): void
    {
        foreach ($this->browsersOf($userId) as $old) {
            $this->rekey($old, hash('sha256', random_bytes(32)));
        }
    }

    /** @return list<string> every browser hash the account is known by, and no other account is */
    private function browsersOf(int $userId): array
    {
        $hashes = array_values(array_unique(array_filter(array_merge(
            AccountBrowser::query()->where('user_id', $userId)->pluck('visitor_hash')->all(),
            AccountAttribution::query()->where('user_id', $userId)->whereNotNull('visitor_hash')->pluck('visitor_hash')->all(),
            GameAttempt::query()->where('user_id', $userId)->whereNotNull('visitor_hash')->distinct()->pluck('visitor_hash')->all(),
            GameEvent::query()->where('user_id', $userId)->whereNotNull('visitor_hash')->distinct()->pluck('visitor_hash')->all(),
        ), fn (mixed $hash): bool => is_string($hash) && $hash !== '')));

        if ($hashes === []) {
            return [];
        }

        // A deleted account's tracker links are gone already; its attempts and events keep its id, and must not hold the browser.
        $living = User::query()->select('id')->whereKeyNot($userId)->whereNull('anonymized_at');

        $shared = array_merge(
            AccountBrowser::query()->whereIn('visitor_hash', $hashes)->where('user_id', '!=', $userId)->pluck('visitor_hash')->all(),
            AccountAttribution::query()->whereIn('visitor_hash', $hashes)->where('user_id', '!=', $userId)->pluck('visitor_hash')->all(),
            GameAttempt::query()->whereIn('visitor_hash', $hashes)->whereIn('user_id', $living)->pluck('visitor_hash')->all(),
            GameEvent::query()->whereIn('visitor_hash', $hashes)->whereIn('user_id', $living)->pluck('visitor_hash')->all(),
        );

        return array_values(array_diff($hashes, $shared));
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
    }
}
