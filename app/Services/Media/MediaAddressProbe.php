<?php

namespace App\Services\Media;

use App\Enums\MediaType;
use App\Enums\MediaVisibility;
use App\Models\MediaAsset;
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
        private MediaDisks $disks,
    ) {}

    /** What is wrong with the address, for the administrator who typed it; null when it serves the media. */
    public function problem(string $address): ?string
    {
        $picture = $this->picture();

        if ($picture === null) {
            return 'There is nothing to compare the address with: no picture of the site is on this server yet. Publish a post with a picture first.';
        }

        try {
            $response = Http::connectTimeout(5)->timeout(20)->withoutRedirecting()
                // As a page of the site asks for a picture to share it: the answer has to let the page read it.
                ->withHeaders(['Origin' => $this->siteOrigin()])
                ->get("{$address}/{$picture->path}");
        } catch (ConnectionException) {
            return 'Nothing answers at this address over HTTPS. Check its DNS record and its certificate.';
        }

        if (! $response->ok()) {
            return "The address answers, but not with this site’s pictures: HTTP {$response->status()} for {$picture->path}.";
        }

        if ($response->body() !== stream_get_contents($this->storage->readStream($picture))) {
            return "The address gives another file for {$picture->path} than the one this site has.";
        }

        // The share buttons take a file that says it is a picture, and no other.
        if (! str_starts_with($response->header('Content-Type'), 'image/')) {
            return "The address gives {$picture->path} without saying it is a picture (Content-Type: {$response->header('Content-Type')}).";
        }

        return in_array($response->header('Access-Control-Allow-Origin'), ['*', $this->siteOrigin()], true)
            ? null
            : 'The address does not let the site’s pages read its pictures, so sharing one would stop working: it has to send Access-Control-Allow-Origin: *.';
    }

    /** The newest public picture whose file is on the disk. */
    private function picture(): ?MediaLocation
    {
        $newest = MediaAsset::query()
            ->whereIn('disk', $this->disks->publicNames())
            ->where('visibility', MediaVisibility::Public)
            ->where('media_type', MediaType::Image)
            ->latest('id')
            ->limit(self::LOOKED_AT)
            ->get(['id', 'disk', 'path']);

        foreach ($newest as $asset) {
            $location = new MediaLocation($asset->disk, $asset->path);

            if ($this->storage->exists($location)) {
                return $location;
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
