<?php

namespace App\Console\Commands;

use App\Actions\Push\SendQueuedPushesAction;
use Illuminate\Console\Command;

/**
 * Sends the pushes waiting in the outbox (docs/architecture/push.md,
 * "Sending") — the table itself, not the job queue its one worker shares
 * with media and translations. Every minute, for up to 45 seconds, batch
 * after batch until nothing is due. While web push is off only an
 * administrator's tests go — tried again and dropped in time like any push —
 * and anything else that comes up is cancelled.
 */
final class PushSendCommand extends Command
{
    protected $signature = 'push:send';

    protected $description = 'Send the pushes waiting in the outbox.';

    private const int SECONDS = 45;

    public function handle(SendQueuedPushesAction $send): int
    {
        $deadline = microtime(true) + self::SECONDS;
        $handled = 0;

        $send->requeueStale();

        while (microtime(true) < $deadline) {
            $batch = $send->handle();

            if ($batch === null) {
                break;
            }

            $handled += count($batch);
        }

        $this->info("Handled {$handled} pushes.");

        return self::SUCCESS;
    }
}
