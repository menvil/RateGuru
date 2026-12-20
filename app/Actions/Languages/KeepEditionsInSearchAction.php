<?php

namespace App\Actions\Languages;

use App\Models\EditionInSearch;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Which language editions search engines are offered after a reading of
 * which languages are fully translated (SearchableEditions): an edition
 * enters only fully translated, and once in it leaves only after its
 * language has been short of that for the whole grace period
 * (config/locales.php, `editions.search_grace_days`). An English text
 * changed, or a new one, takes every edition short of fully translated for
 * as long as the translations take; search engines would otherwise see each
 * edition's noindex, alternates and posts' canonicals come and go with it.
 * A language no longer offered, or without an edition, leaves at once: its
 * addresses no longer serve an edition.
 */
final class KeepEditionsInSearchAction
{
    /**
     * @param  list<string>  $candidates  the languages with an edition, in config order
     * @param  list<string>  $translated  those of them fully translated now
     * @return list<string> the editions offered to search, in config order
     */
    public function handle(array $candidates, array $translated, CarbonImmutable $now): array
    {
        $leaveBefore = $now->subDays(max(0, (int) config('locales.editions.search_grace_days', 7)));

        return DB::transaction(function () use ($candidates, $translated, $now, $leaveBefore): array {
            $kept = EditionInSearch::query()->lockForUpdate()->get()->keyBy('locale');
            $leaving = array_values(array_diff($kept->keys()->all(), $candidates));
            $changed = [];
            $offered = [];

            foreach ($candidates as $locale) {
                $edition = $kept->get($locale);
                $complete = in_array($locale, $translated, true);

                if ($edition === null) {
                    // Entered by the reading that found it complete.
                    if ($complete) {
                        $changed[] = ['locale' => $locale, 'entered_at' => $now, 'failing_since' => null];
                        $offered[] = $locale;
                    }

                    continue;
                }

                $failingSince = match (true) {
                    $complete => null,
                    $edition->failing_since === null => $now,
                    default => $edition->failing_since,
                };

                // Short of translated since the grace began — or, with no grace, from this reading on.
                if ($failingSince !== null && $failingSince->lessThanOrEqualTo($leaveBefore)) {
                    $leaving[] = $locale;

                    continue;
                }

                if ($failingSince?->getTimestamp() !== $edition->failing_since?->getTimestamp()) {
                    $changed[] = ['locale' => $locale, 'entered_at' => $edition->entered_at, 'failing_since' => $failingSince];
                }

                $offered[] = $locale;
            }

            // Every change of the reading at once: an edition entering, and one whose gap opened or closed, keeping
            // when it entered; another reading entering one meanwhile has entered it.
            if ($changed !== []) {
                EditionInSearch::query()->upsert($changed, ['locale'], ['failing_since']);
            }

            if ($leaving !== []) {
                EditionInSearch::query()->whereIn('locale', $leaving)->delete();
            }

            return $offered;
        });
    }

    /**
     * Takes out of search the editions of languages no longer offered, at
     * once: one offered again enters only fully translated, as a new edition
     * does.
     *
     * @param  list<string>  $offered  the languages with an edition now
     */
    public function withdraw(array $offered): void
    {
        EditionInSearch::query()->whereNotIn('locale', $offered)->delete();
    }
}
