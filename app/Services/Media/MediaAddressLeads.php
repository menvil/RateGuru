<?php

namespace App\Services\Media;

use App\Enums\MediaStoreProvider;
use App\Enums\MediaVisibility;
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

    public function to(MediaStoreProvider $provider, string $address): bool
    {
        $disk = $this->disks->at($provider, MediaVisibility::Public);
        $path = 'media/connection-check/'.Str::uuid()->toString().'.txt';
        $contents = Str::random(64);

        if (! $disk->put($path, $contents, 'public')) {
            return false;
        }

        try {
            $response = Http::connectTimeout(5)->timeout(15)->withoutRedirecting()->get("{$address}/{$path}");

            return $response->ok() && $response->body() === $contents;
        } catch (ConnectionException) {
            return false;
        } finally {
            $disk->delete($path);
        }
    }
}
