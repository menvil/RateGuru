<?php

namespace App\Jobs;

use App\Actions\Notifications\TellOfReplyAction;
use App\Models\Comment;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Tells of a reply in the background: a discussion may have many people in it, and the replier waits for none of them.
 */
final class TellOfReplyJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var array<int, int> */
    public array $backoff = [60, 300, 600];

    // Below the queue's retry_after (90 s): a run still going when the queue gives its job out again would tell the
    // same people twice.
    public int $timeout = 80;

    public function __construct(public readonly int $commentId) {}

    public function handle(TellOfReplyAction $action): void
    {
        $reply = Comment::query()->with(['post', 'parent'])->find($this->commentId);

        // Deleted before anybody was told of it.
        if ($reply !== null) {
            $action->handle($reply);
        }
    }
}
