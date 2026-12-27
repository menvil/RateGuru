<?php

namespace App\Notifications;

use App\Enums\NoticeKind;
use App\Models\Comment;
use App\Models\Post;
use App\Models\User;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Route;

/**
 * Tells a post's author of the comments on it: one unread notice a post, naming who commented last and how many others
 * did since it was last read (LifecycleSafeDatabaseNotifier::sendTogether()).
 */
final class PostCommentedNotification extends Notification
{
    /**
     * @param  list<int>  $others  who else commented since the notice was last read
     */
    public function __construct(
        public readonly Post $post,
        public readonly Comment $comment,
        public readonly User $actor,
        public readonly array $others = [],
    ) {}

    public static function together(Post $post): string
    {
        return "comments:{$post->id}";
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return NoticeKind::PostComments->channelsTo($notifiable);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'post_commented',
            'post_id' => $this->post->id,
            'post_title' => $this->post->title,
            'comment_id' => $this->comment->id,
            'actor_id' => $this->actor->id,
            'actor_name' => $this->actor->resolved_display_name,
            'actor_username' => $this->actor->username,
            'together' => self::together($this->post),
            'others' => $this->others,
            // Each key written out whole, so the translation check finds it.
            ...($this->others === []
                ? ['message_key' => 'ui.notifications.messages.post_commented']
                : ['message_key' => 'ui.notifications.messages.post_commented_by_many', 'message_count' => count($this->others)]),
            'message_params' => ['name' => $this->actor->resolved_display_name],
            'url' => $this->postUrl(),
        ];
    }

    private function postUrl(): string
    {
        return Route::has('posts.show')
            ? route('posts.show', $this->post).'#comment-'.$this->comment->id
            : '#';
    }
}
