<?php

namespace App\Services\Media;

use App\Enums\MediaStoreProvider;
use App\Enums\MediaVisibility;
use App\Support\SiteOrigin;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Whether the media address leads to a store: a file put there has to come
 * back from the address. Asked before the site keeps its media there, since
 * whatever is uploaded from then on is nowhere else.
 */
final readonly class MediaAddressLeads
{
    public function __construct(
        private MediaDisks $disks,
    ) {}

    /** What keeps the address from serving the store's files, for the administrator who chooses it; null when nothing does. */
    public function problem(MediaStoreProvider $provider, string $address): ?string
    {
        $elsewhere = "{$address} doesn’t lead to {$provider->label()}. Point its DNS record there first, and try again once it has spread.";
        $disk = $this->disks->at($provider, MediaVisibility::Public);
        $path = 'media/connection-check/'.Str::uuid()->toString().'.txt';
        $contents = Str::random(64);

        if (! $disk->put($path, $contents, 'public')) {
            return "{$provider->label()} did not take a file.";
        }

        try {
            $response = Http::connectTimeout(5)->timeout(15)->withoutRedirecting()->withHeaders(['Origin' => SiteOrigin::current()])->get("{$address}/{$path}");

            return match (true) {
                ! $response->ok() || $response->body() !== $contents => $elsewhere,
                ! in_array($response->header('Access-Control-Allow-Origin'), ['*', SiteOrigin::current()], true) => "{$provider->label()} doesn’t let the site’s pages read its pictures, so sharing one would stop working: let every site read the open place (CORS: origin *, method GET).",
                default => null,
            };
        } catch (ConnectionException) {
            return $elsewhere;
        } finally {
            $disk->delete($path);
        }
    }
}
