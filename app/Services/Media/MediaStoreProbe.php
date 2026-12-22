<?php

namespace App\Services\Media;

use App\Enums\MediaVisibility;
use App\Models\MediaStore;
use Aws\Exception\AwsException;
use Illuminate\Support\Str;
use Throwable;

/**
 * Whether a store works as the site would use it: a small file is written,
 * read back and deleted in both of its places. Asked before a store is kept,
 * so a wrong key or a bucket nobody made is told to whoever typed it, not
 * found by the first upload.
 */
final readonly class MediaStoreProbe
{
    public function __construct(
        private MediaStoreDisks $disks,
    ) {}

    /** What is wrong with the store, for the administrator who typed it; null when it works. */
    public function problem(MediaStore $store): ?string
    {
        foreach ([MediaVisibility::Public, MediaVisibility::Private] as $visibility) {
            $problem = $this->problemIn($store, $visibility);

            if ($problem !== null) {
                return "{$store->provider->label()}, {$store->provider->placeName()} “{$store->bucket($visibility)}”: {$problem}";
            }
        }

        return null;
    }

    private function problemIn(MediaStore $store, MediaVisibility $visibility): ?string
    {
        $path = 'connection-check/'.Str::uuid()->toString().'.txt';
        $contents = Str::random(64);
        $step = 'open it';

        try {
            $disk = $this->disks->open($store, $visibility, [
                'throw' => true,
                'report' => false,
                'retries' => 0,
                'http' => ['connect_timeout' => 5, 'timeout' => 15],
            ]);
            $step = 'write a file there';
            $disk->put($path, $contents);
            $step = 'read a file there';
            $read = $disk->get($path);
            $step = 'delete a file there';
            $disk->delete($path);
            $left = $disk->exists($path);
        } catch (Throwable $exception) {
            return $this->said($exception, $step);
        }

        return match (true) {
            $read !== $contents => 'a file came back different from what was written.',
            $left => 'a file is still there after it was deleted.',
            default => null,
        };
    }

    private function said(Throwable $exception, string $step): string
    {
        $cause = $this->answerIn($exception);

        if ($cause === null) {
            report($exception);

            return "the site could not {$step}. The reason is in the log.";
        }

        if ($cause->isConnectionError()) {
            return 'nothing answers at its endpoint.';
        }

        return match ($cause->getAwsErrorCode()) {
            'InvalidAccessKeyId' => 'it does not know this key.',
            'SignatureDoesNotMatch' => 'the secret is not this key’s.',
            'NoSuchBucket' => 'there is no such place in this account.',
            'AccessDenied', 'Forbidden', 'Unauthorized' => "the key may not {$step}.",
            'RequestTimeTooSkewed' => 'this server’s clock is wrong.',
            default => "the site could not {$step}: ".($cause->getAwsErrorCode() ?? 'HTTP '.$cause->getStatusCode()).'.',
        };
    }

    /** The service's own answer, which the disk wraps in an exception of its own. */
    private function answerIn(Throwable $exception): ?AwsException
    {
        do {
            if ($exception instanceof AwsException) {
                return $exception;
            }

            $exception = $exception->getPrevious();
        } while ($exception !== null);

        return null;
    }
}
