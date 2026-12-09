<?php

namespace App\Support\Studio;

use App\Enums\CommentStatus;
use App\Enums\UserRole;
use App\Models\Comment;
use App\Models\Post;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * The comments already under a post a boost writes for
 * (docs/architecture/studio-plans.md, "Comments for a published post"): read
 * live, never copied into the plan, and never moved — they are the fixed
 * anchors the boost's own comments are timed and written around.
 *
 * What it reads: the comments the post shows — visible, not deleted —
 * oldest first, at most `content_studio.boost.context_comments` of them,
 * the latest kept. Each is named as a thread's request names it, `posted_1`,
 * `posted_2`, … — or by the names a generation kept, so a comment keeps its
 * name between the request and its answer — and its writer by an alias:
 * `poster` for the post's author, `person_1`, `person_2`, … for everybody
 * else, member and Persona alike. Never a username, an email or an id.
 *
 * A comment on the post (no parent) may be answered; a reply may not — the
 * site has two levels, and a reply to a reply is written under its comment.
 * Besides, everyone who ever commented on the post, whatever became of the
 * comment, so a boost gives none of its Personas another comment there.
 */
final readonly class StudioBoostThread
{
    /** The prefix a comment already under the post is named with in a request. */
    public const ALIAS = 'posted_';

    /**
     * @param  list<array{id: int, alias: string, by: string, parent_id: int|null, root_id: int, user_id: int, body: string, created_at: CarbonImmutable, language: string|null, repliable: bool}>  $comments  oldest first
     * @param  list<int>  $commenters  everyone who ever commented on the post, ascending
     */
    private function __construct(
        public int $postId,
        public int $postAuthorId,
        public CarbonImmutable $postedAt,
        public array $comments,
        public array $commenters,
    ) {}

    /**
     * The post's thread as it is now.
     *
     * @param  array<int, string>|null  $aliases  the names a generation kept, by comment id: only those comments, by those names
     */
    public static function of(Post $post, ?array $aliases = null): self
    {
        $limit = max(1, (int) config('content_studio.boost.context_comments', 60));
        $rows = Comment::query()
            ->where('post_id', $post->id)
            ->where('status', CommentStatus::Visible)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get(['id', 'post_id', 'parent_id', 'user_id', 'body', 'created_at', 'language'])
            ->reverse()
            ->values();

        if ($aliases !== null) {
            $rows = $rows->filter(fn (Comment $comment): bool => isset($aliases[(int) $comment->id]))->values();
        }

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
                'parent_id' => $parentId,
                'root_id' => $parentId ?? (int) $comment->id,
                'user_id' => $userId,
                'body' => (string) $comment->body,
                'created_at' => CarbonImmutable::instance($comment->created_at ?? now())->utc(),
                'language' => is_string($comment->language) && $comment->language !== '' ? $comment->language : null,
                // A comment on the post may be answered; a reply's parent hidden or gone leaves it with nothing to answer under.
                'repliable' => $parentId === null,
            ];

            if ($parentId !== null && ! $visible->has($parentId)) {
                $comments[array_key_last($comments)]['parent_id'] = null;
            }
        }

        $commenters = Comment::withTrashed()->where('post_id', $post->id)->distinct()->pluck('user_id')
            ->map(fn (mixed $id): int => (int) $id)->sort()->values()->all();

        $at = $post->published_at ?? $post->created_at ?? now();

        return new self((int) $post->id, (int) $post->user_id, CarbonImmutable::instance($at)->utc(), $comments, $commenters);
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

        return User::query()->whereKey($this->commenters)->where('role', UserRole::Persona)->orderBy('id')->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)->all();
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
     * The comment a name stands for.
     *
     * @return array{id: int, alias: string, by: string, parent_id: int|null, root_id: int, user_id: int, body: string, created_at: CarbonImmutable, language: string|null, repliable: bool}|null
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
     * @return array{id: int, alias: string, by: string, parent_id: int|null, root_id: int, user_id: int, body: string, created_at: CarbonImmutable, language: string|null, repliable: bool}|null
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
     * @return list<array{id: int, alias: string, by: string, parent_id: int|null, root_id: int, user_id: int, body: string, created_at: CarbonImmutable, language: string|null, repliable: bool}>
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
            'text' => $comment['body'],
        ], $this->comments);
    }
}
