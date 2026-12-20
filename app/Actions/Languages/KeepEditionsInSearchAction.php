<?php

namespace App\Actions\Languages;

use App\Models\EditionInSearch;
use App\Support\Seo\EditionOffering;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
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
 *
 * One reading writes at a time, under one lock for the whole table: readings
 * of different languages offered have locks of their own, and every one
 * writes the same rows. A reading begun in an earlier offering of languages
 * (EditionOffering) writes nothing — it would take out of search an edition
 * a newer one entered — and neither does one that waits its turn too long;
 * both go by what is written.
 */
final class KeepEditionsInSearchAction
{
    private const string LOCK = 'seo:editions-in-search:writing';

    /** Seconds a write may take before its lock lapses, and seconds a reading waits for its turn. */
    private const int LOCK_SECONDS = 30;

    private const int WAIT_SECONDS = 5;

    public function __construct(private readonly EditionOffering $offering) {}

    /**
     * @param  list<string>  $candidates  the languages with an edition, in config order
     * @param  list<string>  $translated  those of them fully translated now
     * @param  int  $offering  the offering of languages the reading began in
     * @return list<string> the editions offered to search, in config order
     */
    public function handle(array $candidates, array $translated, CarbonImmutable $now, int $offering): array
    {
        return $this->inTurn(fn (): array => $offering < $this->offering->current()
            ? EditionInSearch::amongThese($candidates)
            : $this->write($candidates, $translated, $now), fn (): array => EditionInSearch::amongThese($candidates));
    }

    /**
     * Takes out of search the editions of languages no longer offered, at
     * once: one offered again enters only fully translated, as a new edition
     * does. Worked out in an earlier offering, it takes nothing out — a newer
     * one may offer the language again, and have entered it — and one that
     * waits its turn too long is finished by the next reading, whose writes
     * take every language it does not offer out (handle()).
     *
     * @param  list<string>  $offered  the languages with an edition in the offering it was worked out in
     * @return bool whether it was written, or had nothing to write
     */
    public function withdraw(array $offered, int $offering): bool
    {
        return $this->inTurn(function () use ($offered, $offering): bool {
            if ($offering >= $this->offering->current()) {
                EditionInSearch::query()->whereNotIn('locale', $offered)->delete();
            }

            return true;
        }, fn (): bool => false);
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $write
     * @param  callable(): TReturn  $instead  what a write that waited too long for its turn gives
     * @return TReturn
     */
    private function inTurn(callable $write, callable $instead): mixed
    {
        try {
            return Cache::lock(self::LOCK, self::LOCK_SECONDS)->block(self::WAIT_SECONDS, $write);
        } catch (LockTimeoutException) {
            return $instead();
        }
    }

    /**
     * @param  list<string>  $candidates
     * @param  list<string>  $translated
     * @return list<string>
     */
    private function write(array $candidates, array $translated, CarbonImmutable $now): array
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
}
