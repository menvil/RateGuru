<?php

namespace App\Console\Commands;

use App\Support\Locale\LocaleManager;
use App\Support\Translations\LangFileEditor;
use App\Support\Translations\SiteTextBatchFile;
use App\Support\Translations\SiteTextCatalog;
use App\Support\Translations\TranslationCatalogInspector;
use Exception;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/**
 * Applies a batch of accepted changes to the site's own text — the file
 * downloaded from Suggestions → Batches — to lang/: a development step, run
 * by whoever makes the release, who then commits lang/ and never the file.
 *
 * A line is changed only while it reads what it read when the change was
 * accepted ("was"). One that reads the new text already is left as it is —
 * the batch, or that change, was applied before — and one that reads neither
 * was changed since and is reported, not overwritten: the command fails so
 * nobody misses it, having applied the rest — as it does for a line it could
 * not change. --check works every change out and writes none; --undo puts
 * back what the batch changed, under the same rule the other way round. Each
 * edit touches the one string (LangFileEditor). A translation whose English
 * changed since it was accepted is applied, and said so, to be read again.
 */
class ApplySiteTextReviewsCommand extends Command
{
    protected $signature = 'rateguru:translations:apply-reviews
        {file : The batch file downloaded from Suggestions → Batches}
        {--check : Say what would be done, and change nothing}
        {--undo : Put back what the batch changed}';

    protected $description = 'Apply a batch of accepted changes to the site texts to lang/, each only while its line reads what it read when accepted';

    public function handle(LangFileEditor $editor, LocaleManager $locales, SiteTextCatalog $catalog): int
    {
        try {
            $changes = $this->changes((string) $this->argument('file'), $locales, $catalog);
        } catch (Throwable $exception) {
            // A file that is not a batch, or an English catalog that would not load: nothing is applied.
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $check = (bool) $this->option('check');
        $undo = (bool) $this->option('undo');
        $counts = ['done' => 0, 'already' => 0, 'changed' => 0, 'failed' => 0];
        $english = [];
        // The translations that read their new text by the end — written now or before — to check against the English.
        $translated = [];

        foreach ($changes as $change) {
            // On the site already: applying it again could bring back a change reverted since.
            if ($change['on_site']) {
                $counts['already']++;
                $this->line("  on site  {$change['file']}  {$change['line']}: left as it is.");

                continue;
            }

            [$from, $to] = $undo ? [$change['new'], $change['was']] : [$change['was'], $change['new']];
            // "lang/bg/ui.php" is bg/ui.php in the application's lang directory.
            $path = lang_path(substr($change['file'], strlen('lang/')));

            try {
                $now = $editor->read($path, $change['line']);
            } catch (RuntimeException $exception) {
                $this->error($exception->getMessage());
                $counts['changed']++;

                continue;
            }

            // A line the language lacks reads "" here, as the file puts it.
            $reads = $now ?? '';

            if ($reads === $to) {
                $counts['already']++;
                $this->line("  already  {$change['file']}  {$change['line']}");
                $translated[] = $change;

                continue;
            }

            if ($reads !== $from) {
                $counts['changed']++;
                $this->warn("  changed  {$change['file']}  {$change['line']}: it reads ".self::quoted($now).', not '.self::quoted($from === '' ? null : $from).'. Left as it is.');

                continue;
            }

            try {
                // Only while it still reads what was compared, checked in the copy that is changed and against
                // the file as it is when written: another apply or edit meanwhile is reported, never lost.
                $to === '' ? $editor->remove($path, $change['line'], ! $check, $from) : $editor->write($path, $change['line'], $to, ! $check, $from);
            } catch (Exception $exception) {
                // A file that would not parse afterwards, a line where a group is wanted, a file not writable.
                $counts['failed']++;
                $this->error("  failed   {$change['file']}  {$change['line']}: {$exception->getMessage()} Left as it is.");

                continue;
            }

            $counts['done']++;
            $this->info(sprintf('  %s  %s  %s', $check ? 'would change' : ($undo ? 'put back' : 'changed'), $change['file'], $change['line']));

            if ($change['kind'] === 'english') {
                $english[] = $change['key'];
            }

            $translated[] = $change;
        }

        // The English each translation was made from, against the English the catalogs have once the whole batch
        // is in — an English change later in the batch included — whether the translation was written now or before.
        foreach ($undo ? [] : $translated as $change) {
            if ($change['english'] === null) {
                continue;
            }

            try {
                $now = $editor->read(lang_path('en/'.substr($change['file'], strlen("lang/{$change['locale']}/"))), $change['line']);
            } catch (Exception $exception) {
                $this->warn("  the English of {$change['key']} could not be read to check the translation against: {$exception->getMessage()}");

                continue;
            }

            if ($now !== $change['english']) {
                $this->warn("  the English of {$change['key']} changed since its translation was accepted: read the translation against it again.");
            }
        }

        $this->newLine();
        $this->line(sprintf('%d %s, %d already so, %d changed since and left as they are.', $counts['done'], $check ? 'to change' : ($undo ? 'put back' : 'changed'), $counts['already'], $counts['changed']).($counts['failed'] > 0 ? " {$counts['failed']} could not be changed." : ''));

        if ($english !== [] && ! $check) {
            $this->warn('The English of '.implode(', ', $english).($undo ? ' was put back' : ' changed').': translate it again in every other language, then run php artisan rateguru:translations:confirm-english and commit the record it writes.');
        }

        return $counts['changed'] === 0 && $counts['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * The file's changes, each one checked to be a line the release's English
     * has, in a catalog of an installed language — never a path anywhere else,
     * nor a catalog or line Site texts does not show.
     *
     * @return list<array{file: string, line: string, key: string, locale: string, kind: string, was: string, new: string, english: ?string, on_site: bool}>
     */
    private function changes(string $file, LocaleManager $locales, SiteTextCatalog $catalog): array
    {
        $contents = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        if (! is_array($contents) || ($contents['format'] ?? null) !== SiteTextBatchFile::FORMAT || ! is_array($contents['changes'] ?? null)) {
            throw new RuntimeException("{$file} is not a batch file in the ".SiteTextBatchFile::FORMAT.' format.');
        }

        $changes = [];

        foreach ($contents['changes'] as $index => $change) {
            $fields = is_array($change) ? array_intersect_key($change, array_flip(['file', 'line', 'key', 'locale', 'kind', 'was', 'new'])) : [];

            if (count($fields) !== 7 || array_filter($fields, fn (mixed $value): bool => ! is_string($value)) !== []) {
                throw new RuntimeException("Change {$index} of {$file} is not a change.");
            }

            [$catalogName, $line] = array_pad(explode('.', $fields['key'], 2), 2, '');
            $installed = $fields['locale'] === TranslationCatalogInspector::REFERENCE_LOCALE || $locales->isSupported($fields['locale']);

            if (! $installed
                || preg_match('/^[a-z][a-z0-9_]*$/', $catalogName) !== 1
                || preg_match('/^[A-Za-z0-9_\-]+(\.[A-Za-z0-9_\-]+)*$/', $line) !== 1
                || $fields['line'] !== $line
                || $fields['file'] !== "lang/{$fields['locale']}/{$catalogName}.php"
                || ! in_array($fields['kind'], ['translation', 'english'], true)
                || ($fields['kind'] === 'english') !== ($fields['locale'] === TranslationCatalogInspector::REFERENCE_LOCALE)
                || $fields['new'] === '') {
                throw new RuntimeException("Change {$index} of {$file} is not a line of a catalog of an installed language.");
            }

            // Asked of the English catalog alone: a target catalog that would not load is met entry by entry, reported there.
            if ($catalog->find($fields['key'], TranslationCatalogInspector::REFERENCE_LOCALE) === null) {
                throw new RuntimeException("Change {$index} of {$file} is not a line of the site's own texts.");
            }

            $english = $change['english'] ?? null;
            $changes[] = [...$fields, 'english' => is_string($english) ? $english : null, 'on_site' => ($change['on_site'] ?? false) === true];
        }

        return $changes;
    }

    private static function quoted(?string $text): string
    {
        return $text === null ? 'nothing (the line is not there)' : '"'.$text.'"';
    }
}
