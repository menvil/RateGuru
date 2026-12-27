<?php

namespace App\Jobs;

use App\Services\Media\MediaCdn;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Asks the CDN to forget files, and again until it does: files that are gone,
 * after it did not the first time (MediaCdn::forgetOrLater()), and files put
 * back, which nothing waits on (MediaCdn::forgetLater()). For a day, which is
 * longer than it is ever away.
 */
final class ForgetMediaAddressesJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 7;

    /** @var list<int> */
    public array $backoff = [60, 300, 1800, 7200, 21600, 43200];

    /** Inside the Redis queue's retry window, like every class the application queues. */
    public int $timeout = 60;

    /** @param  list<string>  $paths */
    public function __construct(
        public readonly array $paths,
        public readonly ?string $at,
    ) {}

    public function handle(MediaCdn $cdn): void
    {
        $cdn->forget($this->paths, $this->at);
    }
}
