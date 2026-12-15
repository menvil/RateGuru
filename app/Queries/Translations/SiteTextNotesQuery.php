<?php

namespace App\Queries\Translations;

use App\Models\SiteTextNote;

/**
 * The notes for translators on the site's own text, as Site texts shows them:
 * every line's, by key, for the rows, and one line's with who wrote it, for
 * the drawer. Read only.
 */
final class SiteTextNotesQuery
{
    /** @return array<string, SiteTextNote> */
    public function all(): array
    {
        return SiteTextNote::query()->get(['key', 'note'])->keyBy('key')->all();
    }

    public function find(string $key): ?SiteTextNote
    {
        return SiteTextNote::query()->with('author:id,name')->where('key', $key)->first();
    }
}
