<?php

namespace App\Enums;

use App\Models\User;

/**
 * What a member may switch off in their bell (docs/architecture/notifications.md, "Choices"). What is not here is told
 * always: a post approved or not let through, a video processed, a prize, a change to how they sign in.
 *
 * The value is what `users.notices_off` keeps: never renamed.
 */
enum NoticeKind: string
{
    case PostComments = 'post_comments';
    case CommentReplies = 'comment_replies';
    case DiscussionReplies = 'discussion_replies';
    case Votes = 'votes';
    case Followers = 'followers';
    case FollowedPosts = 'followed_posts';
    case Engagement = 'engagement';

    public function isWantedBy(object $notifiable): bool
    {
        return ! $notifiable instanceof User || $notifiable->wantsNotice($this);
    }

    /**
     * Asked of the member as they are saved now: whoever tells may have read them, and hundreds of others with them, a
     * while ago.
     *
     * @return list<string> the channels of a notice of this kind to them: their bell, or none
     */
    public function channelsTo(object $notifiable): array
    {
        $member = $notifiable instanceof User
            ? User::query()->select(['id', 'notices_off', 'notify_followed_author_posts'])->find($notifiable->getKey()) ?? $notifiable
            : $notifiable;

        return $this->isWantedBy($member) ? ['database'] : [];
    }
}
