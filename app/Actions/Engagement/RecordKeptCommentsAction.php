<?php

namespace App\Actions\Engagement;

use App\Enums\CommentStatus;
use App\Enums\PostStatus;
use App\Enums\UserRole;
use App\Models\Comment;
use App\Support\Engagement\SiteFacts;
use Carbon\CarbonImmutable;

/**
 * The comments members wrote that stayed up through moderation for 48 hours
 * (docs/architecture/engagement.md, "What the site records"): a top-level
 * comment still visible, never removed nor deleted by its author, on a post
 * still published, gives its author `comment.kept`, dated when the 48 hours
 * ran out. A reply is counted when it is written. Looks back a week, newest
 * first, in small batches by primary key: a run missed is made up by the
 * next, and a comment recorded already is recorded no second time.
 */
final class RecordKeptCommentsAction
{
    /** How long a comment has to stay up. */
    public const int KEPT_HOURS = 48;

    /** How far back a run looks, so missed runs are made up for. */
    public const int LOOK_BACK_DAYS = 7;

    private const int CHUNK = 500;

    public function __construct(private readonly SiteFacts $facts) {}

    /** @return int the comments found kept */
    public function handle(CarbonImmutable $now): int
    {
        $keptBy = $now->subHours(self::KEPT_HOURS);
        $from = $now->subDays(self::LOOK_BACK_DAYS);
        $found = 0;
        $before = null;

        do {
            $comments = Comment::query()
                ->whereNull('parent_id')
                ->where('status', CommentStatus::Visible->value)
                ->whereNull('moderation_removed_at')
                ->whereBetween('created_at', [$from, $keptBy])
                ->whereHas('user', fn ($query) => $query->where('role', UserRole::User->value)->whereNull('anonymized_at'))
                ->whereHas('post', fn ($query) => $query->where('status', PostStatus::Published->value))
                ->when($before !== null, fn ($query) => $query->where('id', '<', $before))
                ->orderByDesc('id')
                ->limit(self::CHUNK)
                ->with(['user', 'post'])
                ->get();

            foreach ($comments as $comment) {
                $this->facts->commentKept($comment, CarbonImmutable::instance($comment->created_at)->addHours(self::KEPT_HOURS));
                $before = (int) $comment->id;
                $found++;
            }
        } while ($comments->count() === self::CHUNK);

        return $found;
    }
}
