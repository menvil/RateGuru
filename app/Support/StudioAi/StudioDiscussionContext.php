<?php

namespace App\Support\StudioAi;

use App\Data\Studio\StudioPlanData;
use App\Enums\StudioDiscussionGenerationError;
use App\Enums\StudioDiscussionGenerationMode;
use App\Enums\StudioPlanPublicationMode;
use App\Models\Post;
use App\Models\StudioDiscussionNode;
use App\Models\StudioPlan;
use App\Models\StudioPlanImageAnalysis;
use App\Models\User;
use App\Support\Studio\StudioBoostThread;
use Carbon\CarbonImmutable;

/**
 * What a thread is written from (docs/architecture/studio-plans.md,
 * "Discussion generation", "What it is written from"): the post as the plan holds it now — its final title and
 * description, and its language — the stored analysis of its photo, never
 * the photo; the Personas given its comments, each with the languages and
 * habits it types in; and the plan's discussion as it is, so a comment
 * written again knows the thread around it. Nothing of any other plan.
 *
 * There is a context only once the photo's analysis has finished with a
 * valid description of the plan's photo, and the post has its final title —
 * never one picked from the options on its behalf. A description may be
 * missing, as a post's may.
 *
 * Three hashes say what it was: the analysis's (StudioImageDescription), the
 * post's texts and language with the discussion — every comment's id,
 * parent, Persona, text, place and time — and the Personas' languages and
 * habits. Everything the request carries and the code types with is in one
 * of them. A generation keeps them, and is used only while the plan still
 * has the same.
 *
 * A boost's post is the one it comments on: its title and description as
 * that post has them, the analysis of its media, and the comments already
 * under it (StudioBoostThread) — read live, by the names a generation kept
 * for them, and in none of the hashes: a member's comment written meanwhile
 * makes no generation stale; one a new comment answers gone or hidden does
 * (StudioDiscussionPrompt). A member's post's title and description are
 * carried as its comments are, the names and email addresses of its people
 * taken out (StudioBoostThread::redact()); the hashes keep them as they are.
 * There is none while the post no longer takes comments.
 */
final readonly class StudioDiscussionContext
{
    /**
     * @param  list<StudioDiscussionPersona>  $personas  those given comments, ascending by id
     * @param  list<StudioDiscussionNode>  $nodes  the plan's discussion: each comment on the post, then its replies, each level by its place, then by id
     */
    private function __construct(
        public int $imageAssetId,
        public StudioImageDescription $image,
        public string $analysisHash,
        public string $title,
        public ?string $description,
        public string $language,
        public array $personas,
        public array $nodes,
        public string $discussionHash,
        public string $personasHash,
        public ?StudioBoostThread $thread = null,
        public int $startAfterPost = 0,
    ) {}

    /**
     * The context of the plan as it is now, with these Personas given its
     * comments; or why there is none.
     *
     * @param  list<int>  $personaIds
     * @param  array<int, string>|null  $aliases  a boost's: the names a generation kept for the comments already under the post, by id
     */
    public static function of(StudioPlan $plan, ?StudioPlanImageAnalysis $analysis, array $personaIds, ?array $aliases = null): self|StudioDiscussionGenerationError
    {
        $post = null;

        if ($plan->isBoost()) {
            $post = $plan->target_post_id !== null ? Post::query()->find($plan->target_post_id) : null;

            if ($post === null || ! $post->canReceiveComments()) {
                return StudioDiscussionGenerationError::PostUnavailable;
            }
        }

        $photo = StudioPostTextContext::of($plan->analysedImageAssetId(), $analysis);

        if ($photo === null || ! $photo->complete) {
            return StudioDiscussionGenerationError::AnalysisMissing;
        }

        $title = StudioPlanData::normalizedText($post !== null ? $post->title : $plan->title);

        if ($title === null) {
            return StudioDiscussionGenerationError::IncompletePost;
        }

        $personaIds = array_values(array_unique($personaIds));
        sort($personaIds);
        $accounts = User::query()->whereKey($personaIds)->with('personaProfile')->get()->keyBy('id');

        if ($personaIds === [] || $accounts->count() !== count($personaIds)) {
            return StudioDiscussionGenerationError::InvalidPersona;
        }

        $personas = array_map(fn (int $id): StudioDiscussionPersona => StudioDiscussionPersona::of($accounts->get($id)), $personaIds);
        $nodes = self::ordered(array_values($plan->discussionNodes()->get()->all()));
        $description = StudioPlanData::normalizedText($post !== null ? $post->description : $plan->description);
        $language = $plan->language !== '' ? $plan->language : StudioLanguage::default();
        $thread = $post !== null ? StudioBoostThread::of($post, $aliases) : null;
        // A member's post goes to the request as its comments do: the names and addresses of its people taken out.
        $redacts = $thread !== null && $plan->targetsMemberPost();

        return new self(
            imageAssetId: $photo->imageAssetId,
            image: $photo->description,
            analysisHash: $photo->analysisHash,
            title: $redacts ? $thread->redact($title) : $title,
            description: $redacts && $description !== null ? $thread->redact($description) : $description,
            language: $language,
            personas: $personas,
            nodes: $nodes,
            discussionHash: self::hash([
                $title,
                $description,
                $language,
                array_map(fn (StudioDiscussionNode $node): array => [
                    $node->id, $node->parent_id, $node->persona_user_id, $node->body, $node->sort_order, $node->offset_seconds,
                    ...($node->reply_to_comment_id !== null ? [$node->reply_to_comment_id] : []),
                ], self::byId($nodes)),
            ]),
            personasHash: self::hash(array_map(fn (StudioDiscussionPersona $persona): array => $persona->fingerprint(), $personas)),
            thread: $thread,
            // A boost's comments come after its start, which is after its post: how long after, so every
            // moment a request carries is counted from the post.
            startAfterPost: $thread !== null ? max(0, (int) $thread->postedAt->diffInSeconds(
                $plan->publication_mode === StudioPlanPublicationMode::AtDate && $plan->publish_at !== null ? $plan->publish_at->utc() : CarbonImmutable::now('UTC'),
                false,
            )) : 0,
        );
    }

    /**
     * The post's final title and description in one value, as the plan
     * stores them — trimmed, an empty one as none — so a change of either
     * changes it and nothing else does. A whole generation keeps the one it
     * was written for (`source_text_fingerprint` in its parameters).
     */
    public static function textFingerprint(?string $title, ?string $description): string
    {
        return hash('sha256', json_encode([StudioPlanData::normalizedText($title), StudioPlanData::normalizedText($description)], JSON_THROW_ON_ERROR));
    }

    /**
     * The Personas that write the comments of the discussion.
     *
     * @param  list<int>  $nodeIds
     * @return list<int> ascending
     */
    public static function authorsOf(StudioPlan $plan, array $nodeIds): array
    {
        return array_values(StudioDiscussionNode::query()
            ->where('studio_plan_id', $plan->getKey())
            ->whereKey($nodeIds)
            ->pluck('persona_user_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->sort()
            ->all());
    }

    /**
     * The comment of a target in the plan's discussion as it is stored now —
     * read before any lock, to know whose row to lock; asked again of the
     * context once it is (scope()).
     *
     * @return list<int>|null
     */
    public static function scopeOf(StudioPlan $plan, StudioDiscussionGenerationMode $mode, ?int $targetId): ?array
    {
        return self::scopeIn(self::ordered(array_values($plan->discussionNodes()->get()->all())), $mode, $targetId);
    }

    /**
     * The comment of a target in the discussion as this context read it:
     * none when it holds no such comment, or one at the wrong level.
     *
     * @return list<int>|null
     */
    public function scope(StudioDiscussionGenerationMode $mode, ?int $targetId): ?array
    {
        return self::scopeIn($this->nodes, $mode, $targetId);
    }

    /**
     * A comment on the post, or a reply, among these comments; none when
     * they hold no such comment, or one at the wrong level.
     *
     * @param  list<StudioDiscussionNode>  $nodes
     * @return list<int>|null
     */
    private static function scopeIn(array $nodes, StudioDiscussionGenerationMode $mode, ?int $targetId): ?array
    {
        $target = null;

        foreach ($nodes as $node) {
            $target = $node->id === $targetId ? $node : $target;
        }

        if (! $mode->isTargeted() || $target === null) {
            return null;
        }

        return match ($mode) {
            StudioDiscussionGenerationMode::RegenerateReply => $target->isRoot() ? null : [$target->id],
            default => $target->isRoot() ? [$target->id] : null,
        };
    }

    /**
     * The names the comments of the plan's discussion as it is stored now go
     * by in a request (labels()) — read before any lock, to decide a comment's
     * slot; asked again of the context once the plan is locked.
     *
     * @return array<int, string> by id
     */
    public static function labelsOf(StudioPlan $plan): array
    {
        $labels = [];

        foreach (self::ordered(array_values($plan->discussionNodes()->get()->all())) as $index => $node) {
            $labels[$node->id] = 'existing_'.($index + 1);
        }

        return $labels;
    }

    /**
     * The name each comment of the discussion goes by in a request —
     * `existing_1`, `existing_2`, in the order the discussion lists them —
     * so the model names a comment without ever seeing an id.
     *
     * @return array<int, string> by id
     */
    public function labels(): array
    {
        $labels = [];

        foreach ($this->nodes as $index => $node) {
            $labels[$node->id] = 'existing_'.($index + 1);
        }

        return $labels;
    }

    /** The Persona with this id, among those given comments. */
    public function persona(int $userId): ?StudioDiscussionPersona
    {
        foreach ($this->personas as $persona) {
            if ($persona->userId === $userId) {
                return $persona;
            }
        }

        return null;
    }

    /**
     * The name the comment already under a boost's post a comment of the
     * discussion answers goes by; none for any other comment.
     */
    public function postedNameOf(StudioDiscussionNode $node): ?string
    {
        return $node->reply_to_comment_id !== null ? ($this->thread?->comment($node->reply_to_comment_id)['alias'] ?? null) : null;
    }

    /**
     * Each comment on the post, then its replies; each level by its place,
     * then by id — and, last, a boost's replies to comments already under
     * its post, by their place, then by id.
     *
     * @param  list<StudioDiscussionNode>  $nodes
     * @return list<StudioDiscussionNode>
     */
    private static function ordered(array $nodes): array
    {
        $byPlace = fn (StudioDiscussionNode $a, StudioDiscussionNode $b): int => [$a->sort_order, $a->id] <=> [$b->sort_order, $b->id];
        $roots = array_values(array_filter($nodes, fn (StudioDiscussionNode $node): bool => $node->isRoot()));
        usort($roots, $byPlace);
        $ordered = [];

        foreach ($roots as $root) {
            $ordered[] = $root;
            $replies = array_values(array_filter($nodes, fn (StudioDiscussionNode $node): bool => $node->parent_id === $root->id));
            usort($replies, $byPlace);
            array_push($ordered, ...$replies);
        }

        $answering = array_values(array_filter($nodes, fn (StudioDiscussionNode $node): bool => $node->reply_to_comment_id !== null));
        usort($answering, $byPlace);

        return [...$ordered, ...$answering];
    }

    /**
     * @param  list<StudioDiscussionNode>  $nodes
     * @return list<StudioDiscussionNode>
     */
    private static function byId(array $nodes): array
    {
        usort($nodes, fn (StudioDiscussionNode $a, StudioDiscussionNode $b): int => $a->id <=> $b->id);

        return $nodes;
    }

    /** @param  array<mixed>  $values */
    private static function hash(array $values): string
    {
        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
