<?php

namespace App\Support\Translations;

use FilesystemIterator;
use Illuminate\Support\Facades\Cache;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Where the application's code names each line of its own text: the files
 * that write a key out whole, in quotes, as __() and @lang take it — read
 * from the code itself, so the answer is the release's, never a list kept by
 * hand. Not bootstrap/: what it holds is the framework's start-up and the
 * caches the deploy writes, whose service and config names would read as
 * places a line appears.
 *
 * A line is not always named whole. Code that puts a key together from a
 * catalog, a group and a variable names none of the lines it reads, and a line
 * nothing reads any more is named nowhere either; and Laravel reads the
 * lines of some catalogs itself (SiteTextCatalog::READ_BY_LARAVEL); for
 * those, no file is the honest answer, and the page says why.
 *
 * Reading the code takes a few hundred milliseconds. A deployed release never
 * changes its code, so its answer is kept in the cache under its commit
 * (config('deployment.commit')) and read once per release; a working copy,
 * which has no commit and whose code changes, is read afresh every time.
 */
final class SiteTextUsages
{
    /** Where code that names lines lives, from the application's root. */
    public const array DIRECTORIES = ['app', 'config', 'resources/views', 'routes'];

    /** How long a release's answer is kept; a release replaced before then is simply never read again. */
    private const int KEEP_DAYS = 30;

    /** @var array<string, list<string>>|null */
    private ?array $index = null;

    /** The root given is a test's scratch copy of an application; it is never cached. */
    public function __construct(
        private readonly SiteTextCatalog $catalog,
        private readonly ?string $root = null,
    ) {}

    /**
     * The files that name a line, relative to the application's root, in
     * path order; none when no file writes its key out whole.
     *
     * @return list<string>
     */
    public function of(string $key): array
    {
        return $this->index()[$key] ?? [];
    }

    /** @return array<string, list<string>> */
    private function index(): array
    {
        if ($this->index !== null) {
            return $this->index;
        }

        $commit = config('deployment.commit');

        return $this->index = $this->root === null && is_string($commit) && $commit !== ''
            ? Cache::remember("site-text-usages:{$commit}", now()->addDays(self::KEEP_DAYS), fn (): array => $this->scan())
            : $this->scan();
    }

    /**
     * Every quoted string in the code that starts with a translated catalog's
     * name and a dot, by the files it is in.
     *
     * @return array<string, list<string>>
     */
    private function scan(): array
    {
        $root = rtrim($this->root ?? base_path(), '/');
        $catalogs = implode('|', array_map(fn (string $catalog): string => preg_quote($catalog, '/'), $this->catalog->catalogs()));

        if ($catalogs === '') {
            return [];
        }

        $pattern = "/([\"'])((?:{$catalogs})\\.[A-Za-z0-9_\\-]+(?:\\.[A-Za-z0-9_\\-]+)*)\\1/";
        $index = [];

        foreach (self::DIRECTORIES as $directory) {
            if (! is_dir("{$root}/{$directory}")) {
                continue;
            }

            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/{$directory}", FilesystemIterator::SKIP_DOTS));

            foreach ($files as $file) {
                if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }

                $code = (string) file_get_contents($file->getPathname());

                if (preg_match_all($pattern, $code, $matches) > 0) {
                    $path = substr($file->getPathname(), strlen($root) + 1);

                    foreach (array_unique($matches[2]) as $key) {
                        $index[$key][] = $path;
                    }
                }
            }
        }

        foreach ($index as $key => $paths) {
            sort($paths);
            $index[$key] = $paths;
        }

        return $index;
    }
}
