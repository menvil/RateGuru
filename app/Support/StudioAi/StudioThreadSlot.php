<?php

namespace App\Support\StudioAi;

/**
 * One comment a thread asks for, as the code decided it (StudioThreadPlanner):
 * the profile of a real comment of the library — what it does, what it is
 * about, its form, its tone and its length; for a comment about her, a hook
 * on a detail of her the analysis noticed, and for one about the setting, a
 * thing around her; two real comments that do the same; its language; for a
 * reply, the comment it answers and how; the Persona that writes it; and
 * when it comes, in seconds after the post. A slot of emoji alone is typed
 * by the code and never sent to the model.
 *
 * Kept with its generation (toArray()), so the comment can be written again
 * on the same slot.
 */
final readonly class StudioThreadSlot
{
    /** How a reply answers the comment it is under. */
    public const MOVES = ['agree and add', 'tease', 'push back', 'ask', 'a word or two'];

    /**
     * @param  string|null  $replyTo  the slot it answers (`c2`), or a comment already in the thread (`existing_3`)
     * @param  list<string>  $intents
     * @param  list<string>  $abouts
     * @param  list<string>  $forms
     * @param  list<string>  $tones
     * @param  list<string>  $examples
     */
    public function __construct(
        public string $key,
        public ?string $replyTo,
        public ?string $move,
        public string $language,
        public array $intents,
        public array $abouts,
        public array $forms,
        public array $tones,
        public int $length,
        public ?string $hook,
        public array $examples,
        public int $personaUserId,
        public int $offsetSeconds,
        public bool $emojiOnly = false,
    ) {}

    public function isReply(): bool
    {
        return $this->replyTo !== null;
    }

    /** The same slot, coming at another time. */
    public function at(int $offsetSeconds): self
    {
        return new self(
            $this->key, $this->replyTo, $this->move, $this->language, $this->intents, $this->abouts, $this->forms,
            $this->tones, $this->length, $this->hook, $this->examples, $this->personaUserId, $offsetSeconds, $this->emojiOnly,
        );
    }

    /**
     * As the model reads it: data, never instructions. A Persona is never
     * named, nor the time.
     *
     * @return array<string, mixed>
     */
    public function toPrompt(): array
    {
        return [
            'slot' => $this->key,
            'language' => StudioLanguage::name($this->language),
            'intent' => $this->intents,
            'about' => $this->abouts,
            'form' => $this->forms,
            'tone' => $this->tones,
            'length' => StudioTitleSlot::length($this->length),
            ...($this->hook !== null ? ['hook' => $this->hook] : []),
            ...($this->replyTo !== null ? ['reply_to' => $this->replyTo, 'how' => $this->move ?? self::MOVES[0]] : []),
            'examples_like_this' => $this->examples,
        ];
    }

    /** @return array<string, mixed> as a generation keeps it */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'reply_to' => $this->replyTo,
            'move' => $this->move,
            'language' => $this->language,
            'intents' => $this->intents,
            'abouts' => $this->abouts,
            'forms' => $this->forms,
            'tones' => $this->tones,
            'length' => $this->length,
            'hook' => $this->hook,
            'examples' => $this->examples,
            'persona_user_id' => $this->personaUserId,
            'offset_seconds' => $this->offsetSeconds,
            'emoji_only' => $this->emojiOnly,
        ];
    }

    /** The slot a generation keeps; none when what is kept is not one. */
    public static function fromArray(mixed $values): ?self
    {
        if (! is_array($values) || ! is_string($values['key'] ?? null) || ! is_string($values['language'] ?? null)
            || ! is_int($values['length'] ?? null) || ! is_int($values['persona_user_id'] ?? null) || ! is_int($values['offset_seconds'] ?? null)) {
            return null;
        }

        $strings = fn (mixed $list): array => array_values(array_filter(is_array($list) ? $list : [], is_string(...)));
        $text = fn (mixed $value): ?string => is_string($value) && $value !== '' ? $value : null;

        return new self(
            key: $values['key'],
            replyTo: $text($values['reply_to'] ?? null),
            move: $text($values['move'] ?? null),
            language: $values['language'],
            intents: $strings($values['intents'] ?? []),
            abouts: $strings($values['abouts'] ?? []),
            forms: $strings($values['forms'] ?? []),
            tones: $strings($values['tones'] ?? []),
            length: max(1, $values['length']),
            hook: $text($values['hook'] ?? null),
            examples: $strings($values['examples'] ?? []),
            personaUserId: $values['persona_user_id'],
            offsetSeconds: max(0, $values['offset_seconds']),
            emojiOnly: ($values['emoji_only'] ?? false) === true,
        );
    }

    /**
     * Slots a generation keeps; none when any of them is not one.
     *
     * @return list<self>|null
     */
    public static function listFrom(mixed $values): ?array
    {
        if (! is_array($values) || ! array_is_list($values)) {
            return null;
        }

        $slots = [];

        foreach ($values as $value) {
            $slot = self::fromArray($value);

            if ($slot === null) {
                return null;
            }

            $slots[] = $slot;
        }

        return $slots;
    }
}
