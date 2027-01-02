<?php

namespace App\Actions\Import;

use App\Exceptions\Import\ImportFetchException;
use App\Exceptions\Import\UrlImportDisabledException;
use App\Support\Import\ImportedImageLimit;
use App\Support\Import\SafeImportHttpClient;
use App\Support\Settings\ProjectSettingsManager;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class StoreImportedImageAction
{
    /**
     * Bounded so a short write never has to re-copy a large remaining
     * buffer via substr() just to retry — each attempt only ever slices
     * off this much.
     */
    private const WRITE_CHUNK_BYTES = 65536;

    public function __construct(
        private readonly SafeImportHttpClient $client,
        private readonly ProjectSettingsManager $settings,
    ) {}

    public function download(string $imageUrl): UploadedFile
    {
        // The project's switch for fetching anything from a link holds here,
        // where every direct-image download passes — the upload form and
        // Content Studio alike — not only in the link preview.
        if (! $this->settings->featureEnabled('allow_url_imports')) {
            throw new UrlImportDisabledException;
        }

        $allowedMimes = (array) config('import.allowed_image_mimes', ['image/jpeg', 'image/png', 'image/webp']);

        $response = $this->client->get($imageUrl, ImportedImageLimit::bytes());

        $rawContentType = $response->header('Content-Type') ?? '';
        $host = parse_url($imageUrl, PHP_URL_HOST) ?? 'unknown';

        if (empty(trim($rawContentType))) {
            throw new ImportFetchException("No Content-Type header from {$host}");
        }

        $contentType = strtolower(trim(explode(';', $rawContentType)[0]));

        if (! in_array($contentType, $allowedMimes, true)) {
            throw new ImportFetchException("Unsupported MIME type '{$contentType}' for imported image.");
        }

        $body = $response->body;

        $extension = match ($contentType) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'jpg',
        };

        // The OS temp directory is self-cleaning by design; there's no
        // existing storage/app/tmp convention (or cleanup job) in this
        // codebase to place this under instead. Str::uuid() matches the
        // naming convention MediaPathGenerator already uses elsewhere, and
        // building the extension into the name up front avoids the
        // tempnam()+rename() dance tempnam() alone would otherwise need.
        $tmpPath = sys_get_temp_dir().'/rg_import_'.Str::uuid()->toString().'.'.$extension;

        // Created empty and locked down to 0600 *before* any body byte is
        // written — the previous order (write, then chmod) left the file
        // briefly world-readable, with the downloaded content already in
        // it, in the shared OS temp directory. 'x' mode both creates the
        // file and fails atomically if something already exists at this
        // (UUID-derived, so practically never colliding) path.
        $handle = @fopen($tmpPath, 'x');

        if ($handle === false) {
            throw new ImportFetchException('Failed to create temporary file for imported image.');
        }

        if (! @chmod($tmpPath, 0600) || (@fileperms($tmpPath) & 0777) !== 0600) {
            fclose($handle);
            $this->deleteQuietly($tmpPath);

            throw new ImportFetchException('Failed to secure temporary file permissions for imported image.');
        }

        $this->writeTemporaryFile($handle, $tmpPath, $body);

        return new UploadedFile(
            path: $tmpPath,
            // A sanitized display hint only, never trusted for anything
            // else — the URL's own path basename with its extension
            // stripped and replaced by the canonical one from the
            // validated Content-Type above (the URL's claimed extension,
            // if any, could easily disagree with what the bytes actually
            // are).
            originalName: $this->originalNameHint($imageUrl, $extension),
            mimeType: $contentType,
            error: UPLOAD_ERR_OK,
            test: true,
        );
    }

    /**
     * Writes the body and closes the file — or, when the write fails, removes
     * the partial file and says the import failed. Any throw is a failed
     * write: fwrite() reports one (a full disk) as a notice, which Laravel
     * raises as an ErrorException rather than a RuntimeException.
     *
     * @param  resource  $handle
     */
    private function writeTemporaryFile($handle, string $tmpPath, string $body, ?Closure $writer = null): void
    {
        try {
            $this->writeAll($handle, $body, $writer);
        } catch (Throwable) {
            fclose($handle);
            $this->deleteQuietly($tmpPath);

            throw new ImportFetchException('Failed to write temporary file for imported image.');
        }

        fclose($handle);
    }

    /**
     * fwrite() is documented to not guarantee writing the whole string in
     * one call — looping on the actually-written offset is the PHP-manual-
     * recommended way to avoid silently truncating a large (up to several
     * MB) downloaded body into an incomplete file. Bounded to
     * WRITE_CHUNK_BYTES per attempt rather than re-slicing the entire
     * remaining buffer on every retry.
     *
     * $writer is overridable only for tests, which can't otherwise force a
     * real short write deterministically — production always uses the
     * real fwrite().
     *
     * @param  resource  $handle
     */
    private function writeAll($handle, string $body, ?Closure $writer = null): void
    {
        $writer ??= fwrite(...);

        $length = strlen($body);
        $written = 0;

        while ($written < $length) {
            $chunk = substr($body, $written, self::WRITE_CHUNK_BYTES);
            $bytesWritten = $writer($handle, $chunk);

            if ($bytesWritten === false || $bytesWritten === 0) {
                throw new RuntimeException('Failed writing to temporary file.');
            }

            $written += $bytesWritten;
        }
    }

    private function originalNameHint(string $imageUrl, string $extension): string
    {
        $baseName = basename((string) parse_url($imageUrl, PHP_URL_PATH));
        $nameWithoutExtension = $baseName !== '' ? pathinfo($baseName, PATHINFO_FILENAME) : '';

        return ($nameWithoutExtension !== '' ? $nameWithoutExtension : 'imported').'.'.$extension;
    }

    /**
     * Removes the temp file this action created for a UrlImport-sourced
     * image. The caller (UploadPostForm) owns calling this from a finally
     * block once it's done with the UploadedFile — download() itself can't
     * clean up on success, since the file must still exist for whatever
     * reads it afterward (ImageUploadStorer, by way of ImageIngestor).
     * Best-effort and silent: a cleanup failure must never turn a
     * successful (or already-failed) post submission into an error.
     */
    public function cleanup(UploadedFile $file): void
    {
        $path = $file->getRealPath();

        if ($path !== false) {
            $this->deleteQuietly($path);
        }
    }

    private function deleteQuietly(string $path): void
    {
        try {
            if (is_file($path)) {
                @unlink($path);
            }
        } catch (Throwable) {
            // Best-effort — the OS temp directory is self-cleaning anyway.
        }
    }
}
