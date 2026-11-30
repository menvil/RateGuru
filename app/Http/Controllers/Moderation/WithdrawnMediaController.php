<?php

namespace App\Http\Controllers\Moderation;

use App\Http\Controllers\Controller;
use App\Queries\Media\WithdrawnMediaFileQuery;
use App\Services\Media\MediaStorage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves a file withdrawn from the public disk to moderators — the picture
 * of a post taken out of view, so a moderator deciding whether to restore it
 * still sees it (ModerationMediaUrlResolver). Nobody else reaches it: the
 * route asks for the moderation gate. Never cached, never sniffed, never
 * able to run anything of its own.
 */
class WithdrawnMediaController extends Controller
{
    public function __invoke(string $path, WithdrawnMediaFileQuery $files, MediaStorage $storage): StreamedResponse
    {
        $file = $files->find($path);

        if ($file === null || ! $storage->exists($file['location'])) {
            abort(404);
        }

        $location = $file['location'];

        return response()->stream(function () use ($storage, $location): void {
            $stream = $storage->readStream($location);
            fpassthru($stream);
            fclose($stream);
        }, 200, [
            'Content-Type' => $file['mime'],
            'Content-Length' => (string) $storage->size($location),
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }
}
