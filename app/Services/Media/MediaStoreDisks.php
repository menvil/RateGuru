<?php

namespace App\Services\Media;

use App\Enums\MediaVisibility;
use App\Models\MediaStore;
use Aws\Middleware;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Filesystem\FilesystemManager;
use Psr\Http\Message\RequestInterface;

/**
 * Opens a cloud store's public or closed place as a disk, over S3.
 *
 * None of the services keeps a file's own access list — a place is public or
 * closed as a whole — so the header that sets one is never sent: some refuse
 * the upload for it. Nor are the checksums newer than S3 itself, which not
 * every one of them knows.
 */
class MediaStoreDisks
{
    public function __construct(
        private readonly FilesystemManager $filesystem,
    ) {}

    /** @param  array<string, mixed>  $options  over the ones a site's pages and jobs use it with */
    public function open(MediaStore $store, MediaVisibility $visibility, array $options = []): FilesystemAdapter
    {
        $disk = $this->filesystem->createS3Driver([
            ...$store->key($visibility),
            'endpoint' => $store->endpoint,
            'region' => $store->provider->region($store->endpoint),
            'bucket' => $store->bucket($visibility),
            'use_path_style_endpoint' => true,
            'request_checksum_calculation' => 'when_required',
            'response_checksum_validation' => 'when_required',
            'retries' => 2,
            'http' => ['connect_timeout' => 5, 'timeout' => 120],
            'stream_reads' => true,
            // As the public files of this server are given: a week, for a browser and a CDN alike.
            'options' => $visibility === MediaVisibility::Public ? ['CacheControl' => 'public, max-age=604800'] : [],
            'throw' => false,
            // What went wrong is in the log, since the disk itself says only that it did.
            'report' => true,
            ...$options,
        ]);

        assert($disk instanceof AwsS3V3Adapter);
        $disk->getClient()->getHandlerList()->appendBuild(
            Middleware::mapRequest(fn (RequestInterface $request): RequestInterface => $request->withoutHeader('x-amz-acl')),
            'media-store.no-access-list',
        );

        return $disk;
    }
}
