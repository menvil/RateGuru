<?php

namespace App\Support\Translations;

use App\Enums\SiteTextSuggestionKind;
use App\Enums\SiteTextSuggestionStatus;
use App\Models\SiteTextBatch;
use App\Models\SiteTextSuggestion;

/**
 * The file a batch of accepted changes to the site's own text is handed over
 * in: made again from the batch on every download, so a lost one is simply
 * downloaded again, and stored nowhere. Whoever makes the release — a
 * developer, or Claude — applies it to lang/ and commits lang/ alone; the file
 * itself is never committed.
 *
 * Each change says which line of which catalog file it is, what the line read
 * when the change was accepted ("was") and what it is to read ("new"), so it
 * is applied only to the text it was decided on: a line that reads "new"
 * already was applied, and one that reads neither was changed since and is
 * someone's to look at, not to overwrite. A translation carries the English
 * it was made from, so whoever applies it sees when the English has changed
 * since. The repository is public, so the file names nobody: no translator,
 * no administrator — "why" is the translator's own words about the line.
 */
final class SiteTextBatchFile
{
    /** The format, and its version: a reader refuses a file in another. */
    public const string FORMAT = 'rateguru-translation-review/1';

    /** What a reader of the file — a person or Claude — is to do with it. */
    public const array INSTRUCTIONS = [
        'Each change is one line of a lang/ catalog: in "file", the line at "line" (dots are nested array keys) reads "was"; make it read "new". A line with a number keeps its forms separated by "|", as written. A "was" of "" means the language lacks the line: add it.',
        'Change a line only while it reads "was", and never one marked "on_site": that change is on the site already, and may have been reverted since. A line that reads "new" already was applied; one that reads neither was changed since and is to be looked at, not overwritten. php artisan rateguru:translations:apply-reviews <this file> does exactly this, and --check says what it would do.',
        'Apply only a copy downloaded just before applying it, and never keep one to apply again later: a change that went on the site and was reverted since is marked "on_site" only in a copy downloaded after it went on the site, and an older copy would bring it back.',
        'A change of kind "english" rewords the English: translate that line again in every other language, then run php artisan rateguru:translations:confirm-english and commit the record it writes.',
        'Commit the lang/ files (and resources/translations/confirmed-english.json after an English change). Do not commit this file.',
    ];

    public function name(SiteTextBatch $batch): string
    {
        return "rateguru-site-texts-batch-{$batch->id}.json";
    }

    public function json(SiteTextBatch $batch): string
    {
        return json_encode($this->contents($batch), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }

    /**
     * The batch as the file has it: its changes in the order of their files
     * and lines.
     *
     * @return array{format: string, batch: int, made: string, instructions: list<string>, changes: list<array<string, string|bool|null>>}
     */
    public function contents(SiteTextBatch $batch): array
    {
        $changes = $batch->suggestions()
            // What is on the site already stays in its batch: applying it again leaves it as it is.
            ->whereIn('status', [SiteTextSuggestionStatus::Accepted, SiteTextSuggestionStatus::Live])
            ->orderBy('locale')
            ->orderBy('key')
            ->orderBy('id')
            ->get()
            ->map(fn (SiteTextSuggestion $suggestion): array => self::change($suggestion))
            ->values()
            ->all();

        return [
            'format' => self::FORMAT,
            'batch' => $batch->id,
            'made' => $batch->created_at->toDateString(),
            'instructions' => self::INSTRUCTIONS,
            'changes' => $changes,
        ];
    }

    /** @return array<string, string|bool|null> */
    private static function change(SiteTextSuggestion $suggestion): array
    {
        [$catalog, $line] = explode('.', $suggestion->key, 2);

        return [
            'file' => "lang/{$suggestion->locale}/{$catalog}.php",
            'line' => $line,
            'key' => $suggestion->key,
            'locale' => $suggestion->locale,
            'kind' => $suggestion->kind === SiteTextSuggestionKind::English ? 'english' : 'translation',
            'was' => $suggestion->current,
            'new' => (string) $suggestion->accepted,
            // The English a translation was made from; none for a change to the English itself.
            'english' => $suggestion->kind === SiteTextSuggestionKind::English ? null : $suggestion->english,
            // On the site already: never applied again, so a change reverted since is not brought back.
            'on_site' => $suggestion->status === SiteTextSuggestionStatus::Live,
            'why' => $suggestion->why,
        ];
    }
}
