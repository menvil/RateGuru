<?php

namespace App\Actions\Analytics;

use App\Models\AccountAttribution;
use App\Support\Analytics\AnalyticsVisitRow;

/**
 * The number Analytics knows each member by (account_attributions.person_key),
 * given the first time it is asked for and kept: the number of the browser
 * they signed up in, so what that browser did before they did is theirs; or
 * one made of the account's id, when an account before theirs signed up in
 * the same browser, or none is known. A member no sign-up is recorded of has
 * the number of their id, worked out each time. Never inside a transaction
 * that reads on for long: a member changing their account waits for the row
 * numbered here.
 */
final class NumberMembersAction
{
    /**
     * @param  list<int>  $userIds
     * @return array<int, int> each member's number, by user id, in the order given
     */
    public function handle(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $keys = [];
        $unnumbered = [];

        foreach (AccountAttribution::query()->whereIn('user_id', $userIds)->orderBy('id')->toBase()->get(['id', 'user_id', 'visitor_hash', 'person_key']) as $account) {
            if ($account->person_key !== null) {
                $keys[(int) $account->user_id] = (int) $account->person_key;
            } else {
                $unnumbered[(int) $account->id] = ['user' => (int) $account->user_id, 'hash' => $account->visitor_hash === null ? null : (string) $account->visitor_hash];
            }
        }

        $owners = $this->browserOwners(array_values(array_unique(array_filter(array_column($unnumbered, 'hash')))));

        foreach ($unnumbered as $id => ['user' => $user, 'hash' => $hash]) {
            $key = $hash !== null && ($owners[$hash] ?? null) === $id ? AnalyticsVisitRow::key($hash) : self::ofAccount($user);
            // One at a time, as each is numbered once in its life, and a day brings few new ones.
            // Only while the browser is still the one just read: an account deleted meanwhile keeps none of it.
            $given = AccountAttribution::query()->whereKey($id)->whereNull('person_key')->where('visitor_hash', $hash)->toBase()->update(['person_key' => $key]) === 1;
            $keys[$user] = $given ? $key : (int) (AccountAttribution::query()->whereKey($id)->value('person_key') ?? self::ofAccount($user));
        }

        $numbers = [];

        foreach ($userIds as $user) {
            $numbers[$user] = $keys[$user] ?? self::ofAccount($user);
        }

        return $numbers;
    }

    /**
     * Takes the number off every account whose browser was forgotten, so its
     * account's own is worked out instead: one deleted by a release that
     * knows no numbers kept that of the browser it signed up in.
     */
    public function forgetNumbersOfDeleted(): void
    {
        AccountAttribution::query()->whereNull('visitor_hash')->whereNotNull('person_key')->toBase()->update(['person_key' => null]);
    }

    /** The number of a member known by no browser of their own. */
    public static function ofAccount(int $userId): int
    {
        return AnalyticsVisitRow::keyOfAccount($userId);
    }

    /**
     * The first account that signed up in each browser given, by the
     * attribution's id — nobody when the browser's number is an account's
     * already.
     *
     * @param  list<string>  $hashes
     * @return array<string, int>
     */
    private function browserOwners(array $hashes): array
    {
        if ($hashes === []) {
            return [];
        }

        $owners = [];

        foreach (AccountAttribution::query()->whereIn('visitor_hash', $hashes)->orderBy('id')->toBase()->get(['id', 'visitor_hash']) as $account) {
            $owners[(string) $account->visitor_hash] ??= (int) $account->id;
        }

        $numbers = [];

        foreach (array_keys($owners) as $hash) {
            $numbers[AnalyticsVisitRow::key((string) $hash)] = (string) $hash;
        }

        foreach (AccountAttribution::query()->whereIn('person_key', array_keys($numbers))->pluck('person_key') as $taken) {
            unset($owners[$numbers[(int) $taken]]);
        }

        return $owners;
    }
}
