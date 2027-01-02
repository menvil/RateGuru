<?php

namespace App\Support\Assets;

use App\Support\Observability\DomainLogger;
use Illuminate\Foundation\Vite;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\HtmlString;
use Throwable;

/**
 * A stylesheet Vite built, written into the page itself — a <style> in its
 * head — rather than linked: the page is drawn without first opening a
 * connection to the static address and waiting there for a file
 * (docs/architecture/performance.md, "Styles in the page"). Through Vite's dev
 * server it stays a link, which the server swaps as its source changes.
 *
 * A built file is read once. The first page that needs it writes it as PHP
 * beside Blade's compiled views, where OPcache keeps it in memory for every
 * worker. It is named after the built file, whose name changes with its
 * content, so every release that has the same file reads the same one.
 *
 * The addresses a stylesheet gives from the root — its fonts',
 * url(/build/assets/…) — went to the stylesheet's own host while it was
 * linked, and would go to the page's once it is in the page: each page puts
 * the host its built files come from before them (BuiltFiles), so the fonts
 * still come from the static address.
 */
final class InlineStyles
{
    /**
     * An address of a built file given from the root, in url(/build/…) or quoted ("/build/…", as image-set() gives
     * one, and an import), cut before its leading slash: the url( or the quote before it is kept.
     */
    private const string BUILT_FILE_ADDRESS = '~(url\(\s*|["\'])/(?=build/)~i';

    /** How often a stylesheet that cannot be compiled is logged, in seconds. */
    private const int UNCOMPILED_LOGGED_EVERY = 3600;

    /** @param  string  $compiledDirectory  where the stylesheets are compiled: Blade's compiled views (view.compiled) */
    public function __construct(
        private readonly string $compiledDirectory,
    ) {}

    /** @param  string  $entry  Vite's entry, as `resources/css/app.css` */
    public function tags(string $entry): HtmlString
    {
        // Resolved on each call: a test puts Vite away, and back.
        $vite = app(Vite::class);

        if ($vite->isRunningHot()) {
            return $vite($entry);
        }

        $address = (string) $vite->asset($entry);

        // Vite put away, as in a feature test: no build to read, as @vite links none.
        if ($address === '') {
            return new HtmlString('');
        }

        $name = (string) preg_replace('/[^A-Za-z0-9._-]/', '', basename((string) parse_url($address, PHP_URL_PATH)));

        return new HtmlString('<style data-site-styles>'.implode(app(BuiltFiles::class)->url(''), $this->segments($vite, $entry, $name)).'</style>');
    }

    /** @return list<string> the built stylesheet of $entry, $name, cut where a host goes before an address of a built file */
    private function segments(Vite $vite, string $entry, string $name): array
    {
        // Named after how it is cut, too: a release that cuts it otherwise never reads another's.
        $compiled = "{$this->compiledDirectory}/styles-{$name}-".hash('crc32b', self::BUILT_FILE_ADDRESS).'.php';

        try {
            if (is_file($compiled) && ($segments = self::compiledSegments(require $compiled)) !== null) {
                return $segments;
            }
        } catch (Throwable) {
            // A compiled file that cannot be read is written again below.
        }

        // Nothing in a stylesheet can end the element it is written in.
        $css = (string) preg_replace('~</(style)~i', '<\/$1', (string) $vite->content($entry));
        $parts = preg_split(self::BUILT_FILE_ADDRESS, $css, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$css];
        $segments = [];

        for ($i = 0; $i < count($parts); $i += 2) {
            $segments[] = $parts[$i].($parts[$i + 1] ?? '');
        }

        $this->compile($compiled, $name, $segments);

        return $segments;
    }

    /** @return list<string>|null the segments a compiled file returned, or none for a file that is not what compile() writes */
    private static function compiledSegments(mixed $kept): ?array
    {
        if (! is_array($kept)) {
            return null;
        }

        $segments = [];

        foreach ($kept as $segment) {
            if (! is_string($segment)) {
                return null;
            }

            $segments[] = $segment;
        }

        return $segments;
    }

    /**
     * Writes $segments where the next request finds them, whole or not at all. Where that cannot be written, each
     * request reads the built file again: slower, never wrong. That is logged once an hour, and the log itself can
     * never stop the page.
     *
     * @param  list<string>  $segments
     */
    private function compile(string $compiled, string $name, array $segments): void
    {
        // Asked first: tempnam() would otherwise make an empty file in the system's temporary directory each time.
        if (! is_dir($this->compiledDirectory) || ! is_writable($this->compiledDirectory)) {
            $this->uncompiled($name, 'the directory cannot be written');

            return;
        }

        $source = '<?php return '.var_export($segments, true).';'.PHP_EOL;
        $partial = @tempnam($this->compiledDirectory, 'styles-');

        // Written beside the place it goes and moved there whole; a write that fails part way — a full disk — leaves
        // nothing behind, or each request would add another half-written file.
        try {
            if ($partial === false || @file_put_contents($partial, $source) !== strlen($source)) {
                $this->uncompiled($name, 'the compiled stylesheet could not be written');

                return;
            }

            @chmod($partial, 0777 - umask());

            if (! @rename($partial, $compiled)) {
                $this->uncompiled($name, 'the compiled stylesheet could not be moved into place');
            }
        } finally {
            if ($partial !== false && is_file($partial)) {
                @unlink($partial);
            }
        }
    }

    private function uncompiled(string $name, string $why): void
    {
        try {
            if (Cache::add("inline-styles:uncompiled:{$name}", true, self::UNCOMPILED_LOGGED_EVERY)) {
                app(DomainLogger::class)->warning('assets.inline_styles.compile_failed', [
                    'stylesheet' => $name,
                    'directory' => $this->compiledDirectory,
                    'reason' => $why,
                ]);
            }
        } catch (Throwable) {
            // The page goes on with the stylesheet it has read.
        }
    }
}
