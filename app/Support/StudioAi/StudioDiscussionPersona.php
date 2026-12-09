<?php

namespace App\Support\StudioAi;

use App\Enums\PersonaActivity;
use App\Enums\PersonaCasing;
use App\Enums\PersonaEmojiFrequency;
use App\Enums\PersonaTypos;
use App\Models\User;

/**
 * One Persona as the thread's code uses it: the languages it writes — its
 * own first — how often it turns up, and its typing habits — how often it
 * puts emoji and which it favours, how it capitalises, how many typos it
 * leaves (StudioTypingHabits). The model is told nothing of any Persona: it
 * writes the words of a slot, and the code gives the slot a Persona that
 * writes its language — another only once none is left, the slot's language
 * staying the post's — and types the words in that Persona's habits.
 */
final readonly class StudioDiscussionPersona
{
    /**
     * @param  list<string>  $languages  its own first
     * @param  list<string>  $favouriteEmoji
     */
    private function __construct(
        public int $userId,
        public array $languages,
        public PersonaActivity $activity,
        public PersonaEmojiFrequency $emojiFrequency,
        public array $favouriteEmoji,
        public PersonaCasing $casing,
        public PersonaTypos $typos,
    ) {}

    /** The Persona as this account and its profile — loaded with it — have it now. */
    public static function of(User $persona): self
    {
        $profile = $persona->personaProfile;

        return new self(
            userId: (int) $persona->getKey(),
            languages: $profile?->languageCodes() ?? [],
            activity: $profile->activity ?? PersonaActivity::Occasional,
            emojiFrequency: $profile->emoji_frequency ?? PersonaEmojiFrequency::None,
            favouriteEmoji: array_values(array_filter($profile->favourite_emoji ?? [], fn (string $emoji): bool => $emoji !== '')),
            casing: $profile->casing ?? PersonaCasing::Normal,
            typos: $profile->typos ?? PersonaTypos::None,
        );
    }

    /** Whether it writes this language, its own or another. */
    public function writes(string $language): bool
    {
        return in_array($language, $this->languages, true);
    }

    /** Whether this language is its own: the first it writes. */
    public function isOwn(string $language): bool
    {
        return ($this->languages[0] ?? null) === $language;
    }

    /**
     * What a generation keeps a hash of, to tell whether the Persona changed
     * since: everything the code wrote its comments with, with whose it is.
     *
     * @return array<int|string|list<string>>
     */
    public function fingerprint(): array
    {
        return [
            $this->userId,
            $this->languages,
            $this->emojiFrequency->value,
            $this->favouriteEmoji,
            $this->casing->value,
            $this->typos->value,
        ];
    }
}
