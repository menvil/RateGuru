<?php

namespace App\Http\Controllers\Moderation;

use App\Http\Controllers\Controller;
use App\Queries\Media\WithdrawnMediaFileQuery;
use App\Services\Media\MediaDisks;
use App\Services\Media\MediaStorage;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Filesystem\LocalFilesystemAdapter;
use Illuminate\Http\RedirectResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves a file withdrawn from the public disk to moderators — the picture
 * of a post taken out of view, so a moderator deciding whether to restore it
 * still sees it (ModerationMediaUrlResolver). Nobody else reaches it: the
 * route asks for the moderation gate. Never cached, never sniffed, never
 * able to run anything of its own. This server's own disk serves a byte range
 * as asked, which a video needs to play in every browser. A file in the cloud
 * is given by a link its store signed, good for a few minutes and that file
 * alone: the store serves the ranges, and the file never passes through here.
 */
class WithdrawnMediaController extends Controller
{
    /** How long a signed link is good for: a video is asked for piece by piece while it is watched. */
    private const int LINK_MINUTES = 30;

    private const array HEADERS = [
        'Content-Disposition' => 'inline',
        'Cache-Control' => 'private, no-store',
        'X-Content-Type-Options' => 'nosniff',
        'Content-Security-Policy' => "default-src 'none'; sandbox",
    ];

    public function __invoke(string $path, WithdrawnMediaFileQuery $files, MediaStorage $storage, MediaDisks $disks): BinaryFileResponse|StreamedResponse|RedirectResponse
    {
        $file = $files->find($path);

        if ($file === null) {
            abort(404);
        }

        $location = $file['location'];
        $disk = $disks->filesystem($location->disk);

        if ($disks->isInTheCloud($location->disk)) {
            assert($disk instanceof FilesystemAdapter);

            return redirect()->away($disk->temporaryUrl($location->path, now()->addMinutes(self::LINK_MINUTES), [
                'ResponseContentType' => $file['mime'],
                'ResponseContentDisposition' => 'inline',
                'ResponseCacheControl' => 'private, no-store',
            ]))->withHeaders(['Cache-Control' => 'private, no-store']);
        }

        if (! $storage->exists($location)) {
            abort(404);
        }

        $headers = ['Content-Type' => $file['mime'], ...self::HEADERS];

        if ($disk instanceof LocalFilesystemAdapter) {
            // Not public: a response nothing between here and the moderator keeps.
            return new BinaryFileResponse($disk->path($location->path), 200, $headers, public: false);
        }

        return response()->stream(function () use ($storage, $location): void {
            $stream = $storage->readStream($location);
            fpassthru($stream);
            fclose($stream);
        }, 200, ['Content-Length' => (string) $storage->size($location), ...$headers]);
    }
}
