<?php

namespace App\Console\Commands;

use App\Support\Locale\LocaleManager;
use App\Support\Translations\LangFileEditor;
use App\Support\Translations\SiteTextBatchFile;
use App\Support\Translations\TranslationCatalogInspector;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Applies a batch of accepted changes to the site's own text — the file
 * downloaded from Suggestions → Batches — to lang/: a development step, run
 * by whoever makes the release, who then commits lang/ and never the file.
 *
 * A line is changed only while it reads what it read when the change was
 * accepted ("was"). One that reads the new text already is left as it is —
 * the batch, or that change, was applied before — and one that reads neither
 * was changed since and is reported, not overwritten: the command fails so
 * nobody misses it, having applied the rest. --check says what would happen
 * and changes nothing; --undo puts back what the batch changed, under the same
 * rule the other way round. Each edit touches the one string (LangFileEditor).
 */
class ApplySiteTextReviewsCommand extends Command
{
    protected $signature = 'rateguru:translations:apply-reviews
        {file : The batch file downloaded from Suggestions → Batches}
        {--check : Say what would be done, and change nothing}
        {--undo : Put back what the batch changed}';

    protected $description = 'Apply a batch of accepted changes to the site texts to lang/, each only while its line reads what it read when accepted';

    public function handle(LangFileEditor $editor, LocaleManager $locales): int
    {
        try {
            $changes = $this->changes((string) $this->argument('file'), $locales);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $check = (bool) $this->option('check');
        $undo = (bool) $this->option('undo');
        $counts = ['done' => 0, 'already' => 0, 'changed' => 0];
        $english = [];

        foreach ($changes as $change) {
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

                continue;
            }

            if ($reads !== $from) {
                $counts['changed']++;
                $this->warn("  changed  {$change['file']}  {$change['line']}: it reads ".self::quoted($now).', not '.self::quoted($from === '' ? null : $from).'. Left as it is.');

                continue;
            }

            if (! $check) {
                $to === '' ? $editor->remove($path, $change['line']) : $editor->write($path, $change['line'], $to);
            }

            $counts['done']++;
            $this->info(sprintf('  %s  %s  %s', $check ? 'would change' : ($undo ? 'put back' : 'changed'), $change['file'], $change['line']));

            if ($change['kind'] === 'english') {
                $english[] = $change['key'];
            }
        }

        $this->newLine();
        $this->line(sprintf('%d %s, %d already so, %d changed since and left as they are.', $counts['done'], $check ? 'to change' : ($undo ? 'put back' : 'changed'), $counts['already'], $counts['changed']));

        if ($english !== [] && ! $check) {
            $this->warn('The English of '.implode(', ', $english).' changed: translate it again in every other language, then run php artisan rateguru:translations:confirm-english and commit the record it writes.');
        }

        return $counts['changed'] === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * The file's changes, each one checked to be a line of a catalog of an
     * installed language — never a path anywhere else.
     *
     * @return list<array{file: string, line: string, key: string, locale: string, kind: string, was: string, new: string}>
     */
    private function changes(string $file, LocaleManager $locales): array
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

            [$catalog, $line] = array_pad(explode('.', $fields['key'], 2), 2, '');
            $installed = $fields['locale'] === TranslationCatalogInspector::REFERENCE_LOCALE || $locales->isSupported($fields['locale']);

            if (! $installed
                || preg_match('/^[a-z][a-z0-9_]*$/', $catalog) !== 1
                || preg_match('/^[A-Za-z0-9_\-]+(\.[A-Za-z0-9_\-]+)*$/', $line) !== 1
                || $fields['line'] !== $line
                || $fields['file'] !== "lang/{$fields['locale']}/{$catalog}.php"
                || ! in_array($fields['kind'], ['translation', 'english'], true)
                || ($fields['kind'] === 'english') !== ($fields['locale'] === TranslationCatalogInspector::REFERENCE_LOCALE)
                || $fields['new'] === '') {
                throw new RuntimeException("Change {$index} of {$file} is not a line of a catalog of an installed language.");
            }

            $changes[] = $fields;
        }

        return $changes;
    }

    private static function quoted(?string $text): string
    {
        return $text === null ? 'nothing (the line is not there)' : '"'.$text.'"';
    }
}
