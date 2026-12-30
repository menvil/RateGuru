<?php

namespace App\Jobs;

use App\Actions\Follows\NotifyFollowersAboutNewPostAction;
use App\Models\Post;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

final class NotifyFollowersAboutNewPostJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [60, 300, 600];

    // Below the queue's retry_after (90 s): a run still going when the queue
    // gives its job out again would notify the same followers twice.
    public int $timeout = 80;

    public function __construct(public readonly int $postId) {}

    public function handle(NotifyFollowersAboutNewPostAction $action): void
    {
        $post = Post::query()->with('user')->find($this->postId);

        if ($post === null) {
            Log::warning('NotifyFollowersAboutNewPostJob: post not found, skipping.', ['post_id' => $this->postId]);

            return;
        }

        $action->handle($post);
    }
}
