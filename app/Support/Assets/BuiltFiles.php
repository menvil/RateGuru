<?php

namespace App\Support\Assets;

use App\Support\Settings\ProjectSettingsManager;
use Filament\Facades\Filament;

/**
 * Where a page loads what Vite built — its scripts, styles and fonts — from:
 * the static address, once an administrator has named one
 * (docs/architecture/static-files.md), or the site itself.
 *
 * The administration always loads its own from the site: an address that has
 * stopped answering is taken out there.
 */
final readonly class BuiltFiles
{
    public function __construct(
        private ProjectSettingsManager $settings,
    ) {}

    /** The host pages load built files from; null for the site itself. */
    public function host(): ?string
    {
        return Filament::isServing() ? null : $this->settings->current()->staticUrl();
    }

    /** @param  string  $path  under public/, as `build/assets/app-1a2b3c.js` */
    public function url(string $path, ?bool $secure = null): string
    {
        $host = $this->host();

        return $host === null ? asset($path, $secure) : "{$host}/{$path}";
    }

    /**
     * A script of another host and the fonts of its styles are always asked
     * for without cookies, its styles only when told to: told, all of them
     * share one connection.
     *
     * @return array<string, string>
     */
    public function styleAttributes(): array
    {
        return $this->host() === null ? [] : ['crossorigin' => 'anonymous'];
    }
}
