<?php

namespace App\Services\Media;

use App\Enums\MediaType;
use App\Enums\MediaVisibility;
use App\Models\MediaAsset;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Whether an address serves this site's public media: asked for a picture the
 * site has, it must give that very picture. Every picture and video of the
 * site moves to the address the moment it is saved, so a wrong one would blank
 * the whole site.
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
        $picture = $this->picture();

        if ($picture === null && $this->pictures()->exists()) {
            return 'None of the site’s newest pictures has its file on this server, so there is nothing to compare the address with.';
        }

        $path = $picture->path ?? trim((string) config('media.directories.post_images'), '/').'/none.jpg';

        try {
            $response = Http::connectTimeout(5)->timeout(20)->withoutRedirecting()
                // As a page of the site asks for a picture to share it: the answer has to let the page read it.
                ->withHeaders(['Origin' => $this->siteOrigin()])
                ->get("{$address}/{$path}");
        } catch (ConnectionException) {
            return 'Nothing answers at this address over HTTPS. Check its DNS record and its certificate.';
        }

        // A site with no picture yet: that the host answers is all there is to check.
        if ($picture === null) {
            return null;
        }

        if (! $response->ok()) {
            return "The address answers, but not with this site’s pictures: HTTP {$response->status()} for {$path}.";
        }

        if ($response->body() !== stream_get_contents($this->storage->readStream($picture))) {
            return "The address gives another file for {$path} than the one this site has.";
        }

        return in_array($response->header('Access-Control-Allow-Origin'), ['*', $this->siteOrigin()], true)
            ? null
            : 'The address does not let the site’s pages read its pictures, so sharing one would stop working: it has to send Access-Control-Allow-Origin: *.';
    }

    /** The newest public picture whose file is on the disk. */
    private function picture(): ?MediaLocation
    {
        foreach ($this->pictures()->latest('id')->limit(self::LOOKED_AT)->get(['id', 'disk', 'path']) as $asset) {
            $location = new MediaLocation($asset->disk, $asset->path);

            if ($this->storage->exists($location)) {
                return $location;
            }
        }

        return null;
    }

    /** @return Builder<MediaAsset> */
    private function pictures(): Builder
    {
        return MediaAsset::query()
            ->where('disk', (string) config('media.disks.public'))
            ->where('visibility', MediaVisibility::Public)
            ->where('media_type', MediaType::Image);
    }

    /** The site's scheme, host and port, as a browser names the page a request comes from. */
    private function siteOrigin(): string
    {
        $url = parse_url((string) config('app.url'));

        return ($url['scheme'] ?? 'https').'://'.($url['host'] ?? 'localhost').(isset($url['port']) ? ':'.$url['port'] : '');
    }
}
