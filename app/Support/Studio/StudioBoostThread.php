<?php

namespace App\Support\Studio;

use App\Enums\CommentStatus;
use App\Enums\StudioActionStatus;
use App\Enums\StudioActionType;
use App\Enums\StudioPlanKind;
use App\Enums\StudioPlanStatus;
use App\Enums\UserRole;
use App\Models\Comment;
use App\Models\Post;
use App\Models\StudioAction;
use App\Models\StudioDiscussionNode;
use App\Models\StudioPlan;
use App\Models\StudioPlanVote;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * The comments already under a post a boost writes for
 * (docs/architecture/studio-plans.md, "Comments for a published post"): read
 * live, never copied into the plan, and never moved — they are the fixed
 * anchors the boost's own comments are timed and written around.
 *
 * What it reads: the comments the post shows — visible, not deleted —
 * oldest first, at most `content_studio.boost.context_comments` of them,
 * the latest kept, for what a request carries; the Discussion step and the
 * Action plan draw every one up to MOST_SHOWN (shownFor()), as the post's
 * card counts every one — a member's comment that came early, before a
 * Studio thread spread over the hours after it, is never left off the
 * screen because the latest ones were sixty Personas', and one the plan
 * prepares votes on is drawn however many came since. Each is named as a
 * thread's request names it, `posted_1`, `posted_2`, … — or by the names a
 * generation kept, so a comment keeps its name between the request and its
 * answer — and its writer by an alias:
 * `poster` for the post's author, `person_1`, `person_2`, … for everybody
 * else, member and Persona alike. Never a username, an email or an id — nor
 * one said in a comment's text, which the request carries with those names
 * replaced by the aliases (redacted()).
 *
 * A comment on the post (no parent) may be answered; a reply may not — the
 * site has two levels, and a reply to a reply is written under its comment.
 * Besides, everyone who ever commented on the post, whatever became of the
 * comment, so a boost gives none of its Personas another comment there — but
 * a reply in the branch of a comment on the post it wrote itself, answering
 * a reply to it, as its writer would (personasAnsweringInOwnBranch()).
 */
final readonly class StudioBoostThread
{
    /** The prefix a comment already under the post is named with in a request. */
    public const ALIAS = 'posted_';

    /**
     * The most comments already under the post the screens draw — far past
     * any thread a post here has, so only a runaway one is cut, the latest
     * kept, and the Discussion step says so.
     */
    public const MOST_SHOWN = 500;

    /**
     * @param  list<array{id: int, alias: string, by: string, parent_id: int|null, root_id: int, user_id: int, body: string, text: string, created_at: CarbonImmutable, language: string|null, repliable: bool}>  $comments  oldest first; `text` the body as a request carries it
     * @param  list<int>  $commenters  everyone who ever commented on the post, ascending
     * @param  array<string, string>  $names  each name and email address of the post's author and the comments' writers, and the alias it is said as
     */
    private function __construct(
        public int $postId,
        public int $postAuthorId,
        public ?int $postMediaId,
        public CarbonImmutable $postedAt,
        public array $comments,
        public array $commenters,
        private array $names = [],
    ) {}

    /**
     * The post's thread as it is now.
     *
     * @param  array<int, string>|null  $aliases  the names a generation kept, by comment id: only those comments, by those names
     * @param  list<int>  $including  comments read besides the latest, however old, while the post shows them — those a plan's replies answer, or it prepares votes under — each with its replies
     * @param  int|null  $most  how many of the latest are read: `content_studio.boost.context_comments` unless given
     */
    public static function of(Post $post, ?array $aliases = null, array $including = [], ?int $most = null): self
    {
        $limit = max(1, $most ?? (int) config('content_studio.boost.context_comments', 60));
        $columns = ['id', 'post_id', 'parent_id', 'user_id', 'body', 'created_at', 'language'];
        $shown = fn () => Comment::query()->where('post_id', $post->id)->where('status', CommentStatus::Visible);

        // The comments a generation named, by their ids, however many came since; otherwise the latest ones,
        // and those the plan's own replies answer.
        $rows = $aliases !== null
            ? $shown()->whereKey(array_keys($aliases))->orderBy('created_at')->orderBy('id')->get($columns)
            : $shown()->orderByDesc('created_at')->orderByDesc('id')->limit($limit)->get($columns)
                // Each with its replies: where its branch ends is what a reply to it comes after.
                ->concat($including !== [] ? $shown()->where(fn ($branch) => $branch->whereKey($including)->orWhereIn('parent_id', $including))->get($columns) : [])
                ->unique('id')
                ->sortBy(fn (Comment $comment): array => [$comment->created_at?->getTimestamp() ?? 0, (int) $comment->id])
                ->values();

        $visible = $rows->keyBy('id');
        $people = [];
        $comments = [];

        foreach ($rows as $index => $comment) {
            $userId = (int) $comment->user_id;
            $by = $userId === (int) $post->user_id ? 'poster' : ($people[$userId] ??= 'person_'.(count($people) + 1));
            $parentId = $comment->parent_id !== null ? (int) $comment->parent_id : null;

            $comments[] = [
                'id' => (int) $comment->id,
                'alias' => $aliases[(int) $comment->id] ?? self::ALIAS.($index + 1),
                'by' => $by,
                // A reply whose parent is hidden or gone is read as a comment of its own.
                'parent_id' => $parentId !== null && $visible->has($parentId) ? $parentId : null,
                'root_id' => $parentId ?? (int) $comment->id,
                'user_id' => $userId,
                'body' => (string) $comment->body,
                'created_at' => CarbonImmutable::instance($comment->created_at ?? now())->utc(),
                'language' => is_string($comment->language) && $comment->language !== '' ? $comment->language : null,
                // A comment on the post may be answered; a reply's parent hidden or gone leaves it with nothing to answer under.
                'repliable' => $parentId === null,
            ];
        }

        $commenters = array_values(Comment::withTrashed()->where('post_id', $post->id)->distinct()->pluck('user_id')
            ->map(fn (mixed $id): int => (int) $id)->sort()->all());
        $names = self::namesOf($comments, (int) $post->user_id);
        $comments = array_map(fn (array $comment): array => [...$comment, 'text' => self::scrubbed($comment['body'], $names)], $comments);

        $at = $post->published_at ?? $post->created_at ?? now();

        return new self((int) $post->id, (int) $post->user_id, $post->image_asset_id !== null ? (int) $post->image_asset_id : null, CarbonImmutable::instance($at)->utc(), $comments, $commenters, $names);
    }

    /**
     * The Personas who already commented on the post, ascending — never
     * given another comment there by a generated thread.
     *
     * @return list<int>
     */
    public function personasWhoCommented(): array
    {
        if ($this->commenters === []) {
            return [];
        }

        return array_values(User::query()->whereKey($this->commenters)->where('role', UserRole::Persona)->orderBy('id')->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)->all());
    }

    /**
     * The post's thread for a plan of it: the latest comments, and every one
     * the plan's own replies answer, however old, while the post shows it.
     */
    public static function forPlan(Post $post, StudioPlan $plan): self
    {
        return self::of($post, null, self::answeredBy($plan));
    }

    /**
     * The post's thread as the screens draw it for a plan of it: every
     * comment the post shows, up to MOST_SHOWN of the latest, every one the
     * plan's own replies answer, and every branch the plan prepares votes in
     * — members' and Personas' alike, never only the latest the request is
     * capped to. A comment with votes prepared on it is drawn however many
     * came since, so the votes editor never takes for gone, and lets go of
     * the votes on, a comment the post still shows.
     */
    public static function shownFor(Post $post, StudioPlan $plan): self
    {
        return self::of($post, null, array_values(array_unique([...self::answeredBy($plan), ...self::votedIn($plan)])), self::MOST_SHOWN);
    }

    /**
     * The comments under the post the plan's own actions wrote once it ran,
     * each with the comment of its discussion it was written from — so a
     * screen draws each once, as the plan's own, never again among the
     * comments that were already there.
     *
     * @return array<int, int> the discussion node's id, by the id of the comment written
     */
    public static function writtenBy(StudioPlan $plan): array
    {
        $written = [];

        foreach (StudioAction::query()->where('studio_plan_id', $plan->getKey())
            ->whereIn('type', [StudioActionType::CreateComment, StudioActionType::CreateReply])
            ->where('result_type', (new Comment)->getMorphClass())
            ->whereNotNull('result_id')
            ->get(['id', 'result_id', 'payload']) as $action) {
            $node = $action->payload['discussion_node_id'] ?? null;

            if (is_int($node)) {
                $written[(int) $action->result_id] = $node;
            }
        }

        return $written;
    }

    /**
     * Of these comments, the ones already under a boost's post a vote of the
     * plan may be on: the post still taking comments, and each comment under
     * it, visible and not deleted, however many came since — never only the
     * latest the screens draw — and none the plan wrote itself (writtenBy()),
     * which are its own. None for a plan that is no boost. What the votes on
     * those comments are made of (BuildStudioDiscussionVotesData), and what
     * the Comment votes editor keeps them on while it is open.
     *
     * @param  list<int>  $ids
     * @return Collection<int, Comment> by id, each with its id, writer and moment
     */
    public static function stillShown(StudioPlan $plan, array $ids): Collection
    {
        $post = $ids !== [] && $plan->isBoost() && $plan->target_post_id !== null ? Post::query()->find($plan->target_post_id) : null;

        if ($post === null || ! $post->canReceiveComments()) {
            return new Collection;
        }

        return Comment::query()
            ->whereKey($ids)
            ->where('post_id', $post->id)
            ->where('status', CommentStatus::Visible)
            ->whereKeyNot(array_keys(self::writtenBy($plan)))
            ->get(['id', 'user_id', 'created_at'])
            ->keyBy('id');
    }

    /**
     * The comments already under the post a plan's own replies answer.
     *
     * @return list<int>
     */
    private static function answeredBy(StudioPlan $plan): array
    {
        return array_values(StudioDiscussionNode::query()->where('studio_plan_id', $plan->getKey())->whereNotNull('reply_to_comment_id')
            ->pluck('reply_to_comment_id')->map(fn (mixed $id): int => (int) $id)->unique()->all());
    }

    /**
     * The comments on the post whose branches a plan prepares votes in: each
     * comment voted on, or the one a reply voted on is under — read with its
     * replies, a reply is drawn under its own comment.
     *
     * @return list<int>
     */
    private static function votedIn(StudioPlan $plan): array
    {
        return array_values(Comment::query()
            ->whereIn('id', StudioPlanVote::query()->select('comment_id')->where('studio_plan_id', $plan->getKey())->whereNotNull('comment_id'))
            ->get(['id', 'parent_id'])
            ->map(fn (Comment $comment): int => (int) ($comment->parent_id ?? $comment->id))
            ->unique()->all());
    }

    /**
     * A text as a request carries it — a member's post's title or
     * description — with the names and email addresses of the post's author
     * and the comments' writers, and any other email address, taken out, as
     * the comments' own texts are.
     */
    public function redact(string $text): string
    {
        return self::scrubbed($text, $this->names);
    }

    /**
     * Every username, display name and name of the post's author and of the
     * comments' writers, and their email addresses, each with the alias it
     * is said as — the longest first, so a name holding another is replaced
     * whole. Names shorter than three letters are left, as they read as
     * ordinary words.
     *
     * @param  list<array<string, mixed>>  $comments
     * @return array<string, string>
     */
    private static function namesOf(array $comments, int $posterId): array
    {
        $aliases = [$posterId => 'poster'];

        foreach ($comments as $comment) {
            $aliases[$comment['user_id']] = $comment['by'];
        }

        $names = [];

        foreach (User::query()->whereKey(array_keys($aliases))->get(['id', 'username', 'name', 'display_name', 'email']) as $user) {
            foreach ([$user->email, $user->username, $user->display_name, $user->name] as $name) {
                $name = is_string($name) ? trim($name) : '';

                if (mb_strlen($name) >= 3) {
                    $names[$name] = $aliases[(int) $user->id];
                }
            }
        }

        uksort($names, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        return $names;
    }

    /**
     * A text with the people of the thread taken out: first every email
     * address — a writer's by its alias, any other as `[email]` — so no name
     * can be read inside one, then every name, a whole word whatever its
     * case, an `@` before it or not, by its alias.
     *
     * @param  array<string, string>  $names
     */
    private static function scrubbed(string $text, array $names): string
    {
        $email = '/[\p{L}\p{N}._%+\-]+@[\p{L}\p{N}.\-]+\.\p{L}{2,}/u';
        $text = (string) preg_replace_callback($email, function (array $match) use ($names): string {
            foreach ($names as $name => $alias) {
                if (str_contains($name, '@') && mb_strtolower($name) === mb_strtolower($match[0])) {
                    return $alias;
                }
            }

            return '[email]';
        }, $text);

        // The names, around the addresses already taken out, never inside them.
        $parts = preg_split('/(\[email\])/', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];

        foreach ($parts as $index => $part) {
            if ($part === '[email]') {
                continue;
            }

            foreach ($names as $name => $alias) {
                if (! str_contains($name, '@')) {
                    $part = (string) preg_replace('/(?<![\p{L}\p{N}_])@?'.preg_quote($name, '/').'(?![\p{L}\p{N}_])/iu', $alias, $part);
                }
            }

            $parts[$index] = $part;
        }

        return implode('', $parts);
    }

    /**
     * Every Persona that already commented on the post, or is to: whoever
     * wrote a comment there, and whoever an approved or running plan of the
     * post — a boost of it, or the publication that made it — still has a
     * comment or reply of waiting, held, sent or running. None of them is
     * given a new comment there by a generated thread.
     *
     * @return list<int> ascending
     */
    public function personasTakingPart(?int $exceptPlanId = null): array
    {
        $ids = array_values(array_unique([...$this->personasWhoCommented(), ...$this->personasScheduled($exceptPlanId)]));
        sort($ids);

        return $ids;
    }

    /**
     * The Personas an approved or running plan of the post — a boost of it,
     * or the publication that made it — still has a comment or reply of
     * waiting, held, sent or running.
     *
     * @return list<int> ascending
     */
    public function personasScheduled(?int $exceptPlanId = null): array
    {
        return array_values(StudioAction::query()
            ->whereIn('studio_plan_id', self::openPlansOf($this->postId, $this->postMediaId, [StudioPlanStatus::Approved, StudioPlanStatus::Running], $exceptPlanId))
            ->whereIn('type', [StudioActionType::CreateComment, StudioActionType::CreateReply])
            ->whereIn('status', [StudioActionStatus::Pending, StudioActionStatus::Held, StudioActionStatus::Dispatched, StudioActionStatus::Running])
            ->distinct()
            ->orderBy('actor_user_id')
            ->pluck('actor_user_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all());
    }

    /**
     * The Personas that may answer in their own branch: each that wrote a
     * comment on the post (no parent) the thread holds, and has nothing of
     * another plan still to write there — never the post's author. Given a
     * reply under that comment, it answers a reply to it, as its writer
     * would; it is still never given a comment on the post again.
     *
     * @param  list<int>  $leftOut  Personas never given a word: the post's author, and any other the caller rules out
     * @return list<int> ascending
     */
    public function personasAnsweringInOwnBranch(?int $exceptPlanId = null, array $leftOut = []): array
    {
        $roots = array_values(array_unique(array_map(
            fn (array $comment): int => $comment['user_id'],
            array_filter($this->comments, fn (array $comment): bool => $comment['repliable']),
        )));
        $ids = array_values(array_diff(
            array_intersect($this->personasWhoCommented(), $roots),
            $this->personasScheduled($exceptPlanId),
            [$this->postAuthorId, ...$leftOut],
        ));
        sort($ids);

        return $ids;
    }

    /**
     * Whether a comment of a plan by this Persona answers, in its own branch,
     * the comment on the post it wrote itself: what a Persona that already
     * commented may still write there.
     */
    public function answersOwnBranch(int $personaUserId, ?int $answeredCommentId): bool
    {
        $answered = $answeredCommentId !== null ? $this->comment($answeredCommentId) : null;

        return $answered !== null && $answered['repliable'] && $answered['user_id'] === $personaUserId && $personaUserId !== $this->postAuthorId;
    }

    /**
     * The Persona that wrote this comment on the post, when a reply under it
     * may be its own, answering in its branch: it may
     * (personasAnsweringInOwnBranch()), and somebody else replied there
     * already — under the post, or in the plan's own replies to it, as
     * `$repliedBy` gives their writers. None otherwise.
     *
     * @param  list<int|null>  $repliedBy  the writers of the plan's own replies to this comment
     */
    public function ownBranchWriterOf(int $commentId, ?int $exceptPlanId = null, array $repliedBy = []): ?int
    {
        $comment = $this->comment($commentId);

        if ($comment === null || ! $comment['repliable'] || ! in_array($comment['user_id'], $this->personasAnsweringInOwnBranch($exceptPlanId), true)) {
            return null;
        }

        $writer = $comment['user_id'];
        $answered = array_filter($this->comments, fn (array $reply): bool => $reply['parent_id'] === $commentId && $reply['user_id'] !== $writer) !== []
            || array_filter($repliedBy, fn (?int $by): bool => $by !== null && $by !== $writer) !== [];

        return $answered ? $writer : null;
    }

    /**
     * The other plans still to write on the post: its boosts not settled —
     * a Draft, approved or running — and the publication that made it while
     * it runs, found by the media they share.
     *
     * @param  list<StudioPlanStatus>|null  $statuses  of the boosts; a publication counts while approved or running
     * @return list<int>
     */
    public static function openPlansOf(int $postId, ?int $mediaId, ?array $statuses = null, ?int $exceptPlanId = null): array
    {
        $statuses ??= [StudioPlanStatus::Draft, StudioPlanStatus::Approved, StudioPlanStatus::Running];

        return array_values(StudioPlan::query()
            ->where(fn ($plans) => $plans
                ->where(fn ($boosts) => $boosts->where('kind', StudioPlanKind::Boost)->where('target_post_id', $postId)
                    ->whereIn('status', array_map(fn (StudioPlanStatus $status): string => $status->value, $statuses)))
                ->when($mediaId !== null, fn ($query) => $query->orWhere(fn ($publications) => $publications
                    ->where('kind', StudioPlanKind::Publication)->where('image_asset_id', $mediaId)
                    ->whereIn('status', [StudioPlanStatus::Approved->value, StudioPlanStatus::Running->value]))))
            ->when($exceptPlanId !== null, fn ($query) => $query->whereKeyNot($exceptPlanId))
            ->orderBy('id')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all());
    }

    /**
     * Each comment's name, by its id — what a generation keeps.
     *
     * @return array<int, string>
     */
    public function aliases(): array
    {
        return array_column($this->comments, 'alias', 'id');
    }

    /**
     * The names the screens give the comments already under the post — E1,
     * E2, … in the order they came — by id: only the comments drawn as
     * already posted, so the ones the plan wrote itself once it ran
     * (writtenBy()), drawn as its own, leave no gap in the numbers. The
     * Discussion step's tree, the Comment votes editor and the Action plan
     * all name them so. The names a request carries (aliases()) are not
     * these, and stay as they were.
     *
     * @param  array<int, int>  $written  the comments the plan wrote, by id (writtenBy())
     * @return array<int, string>
     */
    public function postedLabels(array $written = []): array
    {
        $labels = [];

        foreach ($this->comments as $comment) {
            if (! isset($written[$comment['id']])) {
                $labels[$comment['id']] = 'E'.(count($labels) + 1);
            }
        }

        return $labels;
    }

    /**
     * The comment a name stands for.
     *
     * @return array{id: int, alias: string, by: string, parent_id: int|null, root_id: int, user_id: int, body: string, text: string, created_at: CarbonImmutable, language: string|null, repliable: bool}|null
     */
    public function named(string $alias): ?array
    {
        foreach ($this->comments as $comment) {
            if ($comment['alias'] === $alias) {
                return $comment;
            }
        }

        return null;
    }

    /**
     * The comment with this id, when the post shows it.
     *
     * @return array{id: int, alias: string, by: string, parent_id: int|null, root_id: int, user_id: int, body: string, text: string, created_at: CarbonImmutable, language: string|null, repliable: bool}|null
     */
    public function comment(int $id): ?array
    {
        foreach ($this->comments as $comment) {
            if ($comment['id'] === $id) {
                return $comment;
            }
        }

        return null;
    }

    /**
     * The comments a new reply may answer: those on the post.
     *
     * @return list<array{id: int, alias: string, by: string, parent_id: int|null, root_id: int, user_id: int, body: string, text: string, created_at: CarbonImmutable, language: string|null, repliable: bool}>
     */
    public function repliable(): array
    {
        return array_values(array_filter($this->comments, fn (array $comment): bool => $comment['repliable']));
    }

    /**
     * The comments as the timeline holds them fixed (StudioThreadTimeline):
     * each by its name, the branch it is in, when it came and who wrote it.
     *
     * @return list<array{alias: string, root: string, created_at: CarbonImmutable, user_id: int}>
     */
    public function anchors(): array
    {
        return array_map(fn (array $comment): array => [
            'alias' => $comment['alias'],
            'root' => 'comment:'.$comment['root_id'],
            'created_at' => $comment['created_at'],
            'user_id' => $comment['user_id'],
        ], $this->comments);
    }

    /**
     * The comments as a thread's request carries them, as data: each by its
     * name, the comment it answers, its writer's alias, how long after the
     * post it came, and its text.
     *
     * @return list<array{comment: string, reply_to?: string, by: string, seconds_after_post: int, text: string}>
     */
    public function forRequest(): array
    {
        $aliases = $this->aliases();

        return array_map(fn (array $comment): array => [
            'comment' => $comment['alias'],
            ...($comment['parent_id'] !== null && isset($aliases[$comment['parent_id']]) ? ['reply_to' => $aliases[$comment['parent_id']]] : []),
            'by' => $comment['by'],
            'seconds_after_post' => max(0, (int) $this->postedAt->diffInSeconds($comment['created_at'], false)),
            // Never a name: the writers' own, said in a comment, replaced by their aliases.
            'text' => $comment['text'],
        ], $this->comments);
    }
}
