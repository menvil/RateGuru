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

            EditionInSearch::query()->whereNotIn('locale', $candidates)->delete();

            foreach ($candidates as $locale) {
                $edition = $kept->get($locale);

                if (in_array($locale, $translated, true)) {
                    if ($edition === null) {
                        // Entered by the reading that found it complete; another reading entering it meanwhile has.
                        EditionInSearch::query()->insertOrIgnore(['locale' => $locale, 'entered_at' => $now, 'failing_since' => null, 'created_at' => $now, 'updated_at' => $now]);
                    } elseif ($edition->failing_since !== null) {
                        $edition->forceFill(['failing_since' => null])->save();
                    }

                    continue;
                }

                if ($edition === null) {
                    continue;
                }

                if ($edition->failing_since === null) {
                    $edition->forceFill(['failing_since' => $now])->save();
                } elseif ($edition->failing_since->lessThanOrEqualTo($leaveBefore)) {
                    $edition->delete();
                }
            }

            $offered = EditionInSearch::query()->pluck('locale')->all();

            return array_values(array_filter($candidates, fn (string $locale): bool => in_array($locale, $offered, true)));
        });
    }
}
