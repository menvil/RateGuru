<?php

namespace App\Enums;

/**
 * What a discussion generation writes (docs/architecture/studio-plans.md,
 * "Discussion generation"): a whole new thread, or the text of one comment of the one
 * the plan has — a comment on the post or a reply. A comment written again
 * keeps its id, its author, its place and its time; only its text is new.
 */
enum StudioDiscussionGenerationMode: string
{
    case FullDiscussion = 'full_discussion';
    case RegenerateComment = 'regenerate_comment';
    case RegenerateReply = 'regenerate_reply';

    /** Whether it writes one comment of the plan's discussion again, rather than a whole new thread. */
    public function isTargeted(): bool
    {
        return $this !== self::FullDiscussion;
    }
}
