<?php

namespace App\Support\Seo;

use Illuminate\Support\Facades\Cache;

/**
 * Which offering of languages the site is in: a counter moved on each time
 * a language is offered or withdrawn (SearchableEditions::offeringChanged()).
 * A reading of the editions in search belongs to the offering it began in,
 * so none of an earlier one is taken again, nor writes over a newer one's.
 * Kept in the cache with the readings it keys: a cache flushed takes both.
 */
final class EditionOffering
{
    private const string KEY = 'seo:editions-in-search:offering';

    public function current(): int
    {
        return (int) Cache::get(self::KEY, 0);
    }

    public function begin(): void
    {
        // Added first: a store's increment may leave a missing counter missing.
        Cache::add(self::KEY, 0);
        Cache::increment(self::KEY);
    }
}
