<?php

namespace App\Support\Assets;

use Illuminate\Foundation\Vite;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * A stylesheet Vite built, written into the page itself — a <style> in its
 * head — rather than linked: the page is drawn without first opening a
 * connection to the static address and waiting there for a file
 * (docs/architecture/performance.md, "Styles in the page"). Through Vite's dev
 * server it stays a link, which the server swaps as its source changes.
 *
 * A built file is read once a release. The first page that needs it writes it
 * as PHP into the release's bootstrap/cache, where OPcache keeps it in memory
 * for every worker; it is named after the file, whose name changes with its
 * content, and after the release's public/.
 *
 * The addresses a stylesheet gives from the root — its fonts',
 * url(/build/assets/…) — went to the stylesheet's own host while it was
 * linked, and would go to the page's once it is in the page: each page puts
 * the host its built files come from before them (BuiltFiles), so the fonts
 * still come from the static address.
 */
final class InlineStyles
{
    /** An address of a built file given from the root, cut before its leading slash: the part before it is kept. */
    private const string BUILT_FILE_ADDRESS = '~((?:url\(\s*|@import\s+)["\']?)/(?=build/)~i';

    /** @var array<string, list<string>> each built file this process has read, by its compiled file */
    private array $read = [];

    public function __construct(
        private readonly string $cacheDirectory,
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

        $segments = $this->segments($vite, $entry, $this->compiledFile($address));

        return new HtmlString('<style>'.implode(app(BuiltFiles::class)->url(''), $segments).'</style>');
    }

    /**
     * Where the built file at $address is kept compiled: named after the file, whose name changes with its content,
     * and after public/, which is the release's own.
     */
    private function compiledFile(string $address): string
    {
        $name = (string) preg_replace('/[^A-Za-z0-9._-]/', '', basename((string) parse_url($address, PHP_URL_PATH)));

        return $this->cacheDirectory.'/styles-'.$name.'-'.substr(sha1(public_path()), 0, 12).'.php';
    }

    /** @return list<string> the built stylesheet of $entry, cut where a host goes before an address of a built file */
    private function segments(Vite $vite, string $entry, string $compiled): array
    {
        if (isset($this->read[$compiled])) {
            return $this->read[$compiled];
        }

        if (is_file($compiled) && is_array($segments = require $compiled)) {
            return $this->read[$compiled] = $segments;
        }

        // Nothing in a stylesheet can end the element it is written in.
        $css = (string) preg_replace('~</(style)~i', '<\/$1', (string) $vite->content($entry));
        $parts = preg_split(self::BUILT_FILE_ADDRESS, $css, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$css];
        $segments = [];

        for ($i = 0; $i < count($parts); $i += 2) {
            $segments[] = $parts[$i].($parts[$i + 1] ?? '');
        }

        $this->compile($compiled, $segments);

        return $this->read[$compiled] = $segments;
    }

    /**
     * Writes $segments where the next request finds them, whole or not at all. Where that cannot be written, each
     * request reads the built file again: slower, never wrong.
     *
     * @param  list<string>  $segments
     */
    private function compile(string $compiled, array $segments): void
    {
        $partial = $compiled.'.'.Str::random(12);
        $source = '<?php return '.var_export($segments, true).';'.PHP_EOL;

        if (@file_put_contents($partial, $source) !== strlen($source) || ! @rename($partial, $compiled)) {
            @unlink($partial);
        }
    }
}
