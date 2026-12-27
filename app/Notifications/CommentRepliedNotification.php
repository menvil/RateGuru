<?php

namespace App\Notifications;

use App\Enums\NoticeKind;
use App\Models\Comment;
use App\Models\Post;
use App\Models\User;
use Illuminate\Notifications\Notification;

/**
 * Tells of a reply under a comment (TellOfReplyAction): its author, that their comment was answered, and by how many
 * others since that was last read; everyone who replied there before, that the discussion goes on. One unread notice a
 * comment for each of them (LifecycleSafeDatabaseNotifier::sendTogether()).
 */
final class CommentRepliedNotification extends Notification
{
    /**
     * $actor must be the FRESH locked replier provided by LifecycleSafeDatabaseNotifier.
     *
     * @param  list<int>  $others  who else replied since the notice was last read
     */
    public function __construct(
        public readonly Post $post,
        public readonly Comment $reply,
        public readonly User $actor,
        public readonly bool $toTheCommentsAuthor,
        public readonly array $others = [],
    ) {}

    public static function together(Comment $reply): string
    {
        return "replies:{$reply->parent_id}";
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ($this->toTheCommentsAuthor ? NoticeKind::CommentReplies : NoticeKind::DiscussionReplies)->channelsTo($notifiable);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $common = [
            'post_id' => $this->post->id,
            'post_title' => $this->post->title,
            'comment_id' => $this->reply->id,
            'actor_id' => $this->actor->id,
            'actor_name' => $this->actor->resolved_display_name,
            'actor_username' => $this->actor->username,
            'together' => self::together($this->reply),
            'others' => $this->others,
            'message_params' => ['name' => $this->actor->resolved_display_name],
            'url' => route('posts.show', $this->post).'#comment-'.$this->reply->id,
        ];

        // Each key written out whole, so the translation check finds it.
        return match (true) {
            ! $this->toTheCommentsAuthor => ['type' => 'discussion_replied', 'message_key' => 'ui.notifications.messages.discussion_replied'],
            $this->others === [] => ['type' => 'comment_replied', 'message_key' => 'ui.notifications.messages.comment_replied'],
            default => ['type' => 'comment_replied', 'message_key' => 'ui.notifications.messages.comment_replied_by_many', 'message_count' => count($this->others)],
        } + $common;
    }
}
