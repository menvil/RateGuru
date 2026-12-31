<?php

namespace App\Support\StudioAi;

use App\Data\Studio\StudioDiscussionData;
use App\Data\Studio\StudioDiscussionNodeData;
use App\Enums\StudioDiscussionGenerationError;
use App\Enums\StudioDiscussionGenerationMode;
use App\Support\Studio\StudioBoostThread;
use App\Support\Studio\StudioDiscussionValidationRules;
use Illuminate\Validation\ValidationException;

/**
 * A thread generation's proposal, as it is kept and as it is taken into the
 * plan (docs/architecture/studio-plans.md, "Discussion generation"):
 *
 * - a whole thread — new comments and replies, each with a key of its own
 *   (its slot's), the key of the comment a reply answers, its Persona, its
 *   text, its place among its siblings and its time — which takes the place
 *   of the plan's discussion when it is taken in;
 * - or the new text of one comment of the plan's discussion, by id, which
 *   changes nothing else of it, nor any other comment.
 *
 * Everything but the words is the code's: the comments, their Personas and
 * times are the slots' (StudioThreadSlot), and the words are typed as each
 * Persona types (StudioThreadComposer). A proposal is made only when every
 * slot has a text; no Persona says the same text twice; and the discussion
 * it makes — a whole new one, or the plan's with the new text in it — is
 * held to the one set of rules every discussion is
 * (StudioDiscussionValidationRules). Anything else is refused whole:
 * nothing is trimmed into shape, dropped or made up to fill a gap. Which
 * slots the checks still turned down after the second request is kept with
 * it (`flagged`), for the editor to show.
 */
final readonly class StudioDiscussionProposal
{
    /**
     * @param  list<array{key: string, parent_key: string|null, reply_to_comment_id?: int|null, persona_user_id: int, body: string, sort_order: int, offset_seconds: int}>  $nodes  a whole thread; a boost's reply to a comment already under its post names it by id
     * @param  array<int, string>  $bodies  the new text of the comment written again, by id
     * @param  list<string>  $flagged  the slots whose text the checks still turned down
     */
    private function __construct(
        public StudioDiscussionGenerationMode $mode,
        public array $nodes,
        public array $bodies,
        public array $flagged = [],
    ) {}

    /**
     * The proposal these texts make for this request, or why they make none.
     *
     * @param  array<string, string>  $texts  each slot's text, as its Persona typed it, by slot
     * @param  list<string>  $flagged
     */
    public static function from(StudioDiscussionPrompt $prompt, array $texts, StudioDiscussionValidationRules $rules, array $flagged = []): self|StudioDiscussionGenerationError
    {
        $proposal = $prompt->mode === StudioDiscussionGenerationMode::FullDiscussion
            ? self::wholeThread($prompt, $texts, $flagged)
            : self::comment($prompt, $texts, $flagged);

        if ($proposal === null) {
            return StudioDiscussionGenerationError::InvalidProviderResponse;
        }

        if ($proposal->repeatsItself($prompt->context)) {
            return StudioDiscussionGenerationError::InvalidProviderResponse;
        }

        try {
            $rules->validated($proposal->applyTo(self::current($prompt->context)));
        } catch (ValidationException $invalid) {
            $personas = array_filter(array_keys($invalid->errors()), fn (string $field): bool => str_ends_with($field, '.personaUserId'));

            return count($personas) === count($invalid->errors())
                ? StudioDiscussionGenerationError::InvalidPersona
                : StudioDiscussionGenerationError::InvalidProviderResponse;
        }

        return $proposal;
    }

    /**
     * A proposal as a generation keeps it; none when what is kept is not one.
     */
    public static function fromStored(StudioDiscussionGenerationMode $mode, mixed $result): ?self
    {
        if (! is_array($result)) {
            return null;
        }

        if ($mode === StudioDiscussionGenerationMode::FullDiscussion) {
            $nodes = $result['nodes'] ?? null;

            if (! is_array($nodes) || ! array_is_list($nodes)) {
                return null;
            }

            foreach ($nodes as $node) {
                if (! is_array($node) || ! is_string($node['key'] ?? null)
                    || ! array_key_exists('parent_key', $node) || ! ($node['parent_key'] === null || is_string($node['parent_key']))
                    || ! (($node['reply_to_comment_id'] ?? null) === null || is_int($node['reply_to_comment_id']))
                    || ! is_int($node['persona_user_id'] ?? null) || ! is_string($node['body'] ?? null)
                    || ! is_int($node['sort_order'] ?? null) || ! is_int($node['offset_seconds'] ?? null)) {
                    return null;
                }
            }

            return new self($mode, $nodes, [], self::flaggedIn($result));
        }

        $bodies = [];

        foreach (is_array($result['bodies'] ?? null) ? $result['bodies'] : [] as $entry) {
            if (! is_array($entry) || ! is_int($entry['node_id'] ?? null) || ! is_string($entry['body'] ?? null)) {
                return null;
            }

            $bodies[$entry['node_id']] = $entry['body'];
        }

        return $bodies === [] ? null : new self($mode, [], $bodies, self::flaggedIn($result));
    }

    /** @return array<string, mixed> as a generation keeps it: the nodes or the bodies, and the slots flagged */
    public function toArray(): array
    {
        if ($this->mode === StudioDiscussionGenerationMode::FullDiscussion) {
            return ['nodes' => $this->nodes, 'flagged' => $this->flagged];
        }

        $bodies = [];

        foreach ($this->bodies as $id => $body) {
            $bodies[] = ['node_id' => $id, 'body' => $body];
        }

        return ['bodies' => $bodies, 'flagged' => $this->flagged];
    }

    /** How many comments it writes. */
    public function count(): int
    {
        return $this->mode === StudioDiscussionGenerationMode::FullDiscussion ? count($this->nodes) : count($this->bodies);
    }

    /**
     * The discussion the plan would have with it: a whole new one in place of
     * the plan's; or the plan's own, every comment as it is but for the new
     * texts of those written again.
     */
    public function applyTo(StudioDiscussionData $current): StudioDiscussionData
    {
        if ($this->mode === StudioDiscussionGenerationMode::FullDiscussion) {
            return new StudioDiscussionData(array_map(fn (array $node): StudioDiscussionNodeData => new StudioDiscussionNodeData(
                key: $node['key'],
                parentKey: $node['parent_key'],
                personaUserId: $node['persona_user_id'],
                body: $node['body'],
                sortOrder: $node['sort_order'],
                offsetSeconds: $node['offset_seconds'],
                replyToCommentId: $node['reply_to_comment_id'] ?? null,
            ), $this->nodes));
        }

        return new StudioDiscussionData(array_map(fn (StudioDiscussionNodeData $node): StudioDiscussionNodeData => $node->id !== null && array_key_exists($node->id, $this->bodies)
            ? $node->saying($this->bodies[$node->id])
            : $node, $current->nodes));
    }

    /** The plan's discussion as the context read it. */
    public static function current(StudioDiscussionContext $context): StudioDiscussionData
    {
        return new StudioDiscussionData(array_map(fn ($node): StudioDiscussionNodeData => StudioDiscussionNodeData::of($node), $context->nodes));
    }

    /**
     * Whether one Persona says the same thing twice. Different people saying
     * the same plain compliment is how real threads read, and is kept; one
     * Persona repeating itself word for word is not.
     */
    private function repeatsItself(StudioDiscussionContext $context): bool
    {
        $said = fn (int $persona, string $text): string => $persona.'|'.mb_strtolower(trim($text));

        if ($this->mode === StudioDiscussionGenerationMode::FullDiscussion) {
            $texts = array_map(fn (array $node): string => $said($node['persona_user_id'], $node['body']), $this->nodes);

            return count($texts) !== count(array_unique($texts));
        }

        // A part written again is held against everything its Persona already
        // says in the plan, as a whole discussion is — only a new text can
        // make the repeat; one the plan already holds is the editor's.
        $counts = [];
        $new = [];

        foreach ($context->nodes as $node) {
            $key = $said($node->persona_user_id, $this->bodies[$node->id] ?? $node->body);
            $counts[$key] = ($counts[$key] ?? 0) + 1;

            if (array_key_exists($node->id, $this->bodies)) {
                $new[] = $key;
            }
        }

        foreach ($new as $key) {
            if ($counts[$key] > 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * A whole thread: a comment on each slot, in the slot's order, by its
     * Persona, at its time, answering its comment — each place among its
     * siblings in that order — once every slot has a text, none past the
     * latest moment.
     *
     * @param  array<string, string>  $texts
     * @param  list<string>  $flagged
     */
    private static function wholeThread(StudioDiscussionPrompt $prompt, array $texts, array $flagged): ?self
    {
        $nodes = [];
        $places = [];

        foreach ($prompt->slots as $slot) {
            $text = $texts[$slot->key] ?? null;

            if (! self::isText($text) || trim($text) === '' || $slot->offsetSeconds > $prompt->latestOffsetSeconds) {
                return null;
            }

            $place = $places[$slot->replyTo ?? ''] ?? 0;
            $places[$slot->replyTo ?? ''] = $place + 1;
            // A boost's reply to a comment already under the post: that comment, by id.
            $posted = $slot->replyTo !== null && str_starts_with($slot->replyTo, StudioBoostThread::ALIAS) ? ($prompt->posted[$slot->replyTo] ?? null) : null;

            if ($slot->replyTo !== null && str_starts_with($slot->replyTo, StudioBoostThread::ALIAS) && $posted === null) {
                return null;
            }

            $nodes[] = [
                'key' => $slot->key,
                'parent_key' => $posted === null ? $slot->replyTo : null,
                ...($posted !== null ? ['reply_to_comment_id' => $posted] : []),
                'persona_user_id' => $slot->personaUserId,
                'body' => trim($text),
                'sort_order' => $place,
                'offset_seconds' => $slot->offsetSeconds,
            ];
        }

        return $nodes === [] ? null : new self(StudioDiscussionGenerationMode::FullDiscussion, $nodes, [], array_values(array_intersect($flagged, array_column($nodes, 'key'))));
    }

    /**
     * The new text of the one comment written again, on its one slot.
     *
     * @param  array<string, string>  $texts
     * @param  list<string>  $flagged
     */
    private static function comment(StudioDiscussionPrompt $prompt, array $texts, array $flagged): ?self
    {
        $labels = $prompt->context->labels();
        $scope = $prompt->scope;
        $slot = $prompt->slots[0] ?? null;
        $text = $slot !== null ? ($texts[$slot->key] ?? null) : null;

        if (count($scope) !== 1 || ! isset($labels[$scope[0]]) || count($prompt->slots) !== 1 || ! self::isText($text) || trim($text) === '') {
            return null;
        }

        return new self($prompt->mode, [], [$scope[0] => trim($text)], array_values(array_intersect($flagged, [$slot->key])));
    }

    /**
     * @param  array<mixed>  $result  as a generation keeps it, unchecked
     * @return list<string>
     */
    private static function flaggedIn(array $result): array
    {
        return array_values(array_filter(is_array($result['flagged'] ?? null) ? $result['flagged'] : [], is_string(...)));
    }

    /** Valid UTF-8 with no control character but a line feed; its length is the rules' to check. */
    private static function isText(mixed $value): bool
    {
        return is_string($value) && mb_check_encoding($value, 'UTF-8') && preg_match('/[\x00-\x09\x0B-\x1F\x7F\x{80}-\x{9F}]/u', $value) === 0;
    }
}
