<?php

namespace App\Notifications;

use App\Models\Post;
use Illuminate\Notifications\Notification;

/**
 * Tells the author that a moderator did not let their post through. The moderator's reason is a note among the staff
 * and is not in it, and it leads nowhere: the post has no page anyone may open.
 */
final class PostRejectedNotification extends Notification
{
    public function __construct(public readonly Post $post) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'post_rejected',
            'post_id' => $this->post->id,
            'post_title' => $this->post->title,
            'message_key' => 'ui.notifications.messages.post_rejected',
            'message_params' => ['title' => $this->post->title],
            'url' => '#',
        ];
    }
}
