<?php

namespace App\Http\Controllers\Moderation;

use App\Http\Controllers\Controller;
use App\Queries\Media\WithdrawnMediaFileQuery;
use App\Services\Media\MediaStorage;
use Illuminate\Filesystem\FilesystemManager;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves a file withdrawn from the public disk to moderators — the picture
 * of a post taken out of view, so a moderator deciding whether to restore it
 * still sees it (ModerationMediaUrlResolver). Nobody else reaches it: the
 * route asks for the moderation gate. Never cached, never sniffed, never
 * able to run anything of its own. From a local disk, as the private disk
 * is, a byte range is served as asked, which a video needs to play in every
 * browser; from any other, the whole file.
 */
class WithdrawnMediaController extends Controller
{
    private const array HEADERS = [
        'Content-Disposition' => 'inline',
        'Cache-Control' => 'private, no-store',
        'X-Content-Type-Options' => 'nosniff',
        'Content-Security-Policy' => "default-src 'none'; sandbox",
    ];

    public function __invoke(string $path, WithdrawnMediaFileQuery $files, MediaStorage $storage, FilesystemManager $filesystem): BinaryFileResponse|StreamedResponse
    {
        $file = $files->find($path);

        if ($file === null || ! $storage->exists($file['location'])) {
            abort(404);
        }

        $location = $file['location'];
        $headers = ['Content-Type' => $file['mime'], ...self::HEADERS];

        if (config('filesystems.disks.'.$location->disk.'.driver') === 'local') {
            // Not public: a response nothing between here and the moderator keeps.
            return new BinaryFileResponse($filesystem->disk($location->disk)->path($location->path), 200, $headers, public: false);
        }

        return response()->stream(function () use ($storage, $location): void {
            $stream = $storage->readStream($location);
            fpassthru($stream);
            fclose($stream);
        }, 200, ['Content-Length' => (string) $storage->size($location), ...$headers]);
    }
}
