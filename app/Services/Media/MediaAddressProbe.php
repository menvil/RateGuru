<?php

namespace App\Services\Media;

use App\Enums\MediaVisibility;
use App\Models\MediaAsset;
use App\Services\Media\Exceptions\MediaStorageException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Whether an address serves this site's public media: asked for a file the
 * site has, it must give that very file. Every picture and video of the site
 * moves to the address the moment it is saved, so a wrong one would blank the
 * whole site.
 */
final readonly class MediaAddressProbe
{
    /** How many of the newest pictures are looked at for one whose file is there to compare with. */
    private const LOOKED_AT = 10;

    public function __construct(
        private MediaStorage $storage,
    ) {}

    /** What is wrong with the address, for the administrator who typed it; null when it serves the media. */
    public function problem(string $address): ?string
    {
        $sample = $this->sample();
        $path = $sample->path ?? trim((string) config('media.directories.post_images'), '/').'/none.jpg';

        try {
            $response = Http::connectTimeout(5)->timeout(10)->withoutRedirecting()
                // As a page of the site asks for a picture to share it: the answer has to let the page read it.
                ->withHeaders(['Origin' => $this->siteOrigin()])
                ->head("{$address}/{$path}");
        } catch (ConnectionException) {
            return 'Nothing answers at this address over HTTPS. Check its DNS record and its certificate.';
        }

        // A site with no picture yet: that the host answers is all there is to check.
        if ($sample === null) {
            return null;
        }

        if (! $response->ok()) {
            return "The address answers, but not with this site’s pictures: HTTP {$response->status()} for {$path}.";
        }

        if ((int) $response->header('Content-Length') !== $this->storage->size($sample)) {
            return "The address gives another file for {$path} than the one this site has.";
        }

        return in_array($response->header('Access-Control-Allow-Origin'), ['*', $this->siteOrigin()], true)
            ? null
            : 'The address does not let the site’s pages read its pictures, so sharing one would stop working: it has to send Access-Control-Allow-Origin: *.';
    }

    /** The newest public picture whose file is on the disk; null for a site without one. */
    private function sample(): ?MediaLocation
    {
        $assets = MediaAsset::query()
            ->where('disk', (string) config('media.disks.public'))
            ->where('visibility', MediaVisibility::Public)
            ->latest('id')
            ->limit(self::LOOKED_AT)
            ->get(['id', 'disk', 'path']);

        foreach ($assets as $asset) {
            $location = new MediaLocation($asset->disk, $asset->path);

            try {
                if ($this->storage->exists($location)) {
                    return $location;
                }
            } catch (MediaStorageException) {
                // A disk that does not answer for this one may for the next.
            }
        }

        return null;
    }

    /** The site's scheme, host and port, as a browser names the page a request comes from. */
    private function siteOrigin(): string
    {
        $url = parse_url((string) config('app.url'));

        return ($url['scheme'] ?? 'https').'://'.($url['host'] ?? 'localhost').(isset($url['port']) ? ':'.$url['port'] : '');
    }
}
