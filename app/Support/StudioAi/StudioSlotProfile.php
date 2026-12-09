<?php

namespace App\Support\StudioAi;

use App\Enums\StudioSampleKind;
use App\Models\StudioSample;

/**
 * The shape of one real text a slot is built on: what it does, what it is
 * about, its form and tone (StudioSampleLabels), how many words it has, and
 * what kind of text it is — never the words themselves, which the model
 * never sees as a slot. The text is kept only for what code takes from it:
 * a title's casing and trailing emoticon, and which examples to leave out.
 *
 * Made from a kept sample of the library, or from the built-in profiles
 * (StudioBuiltInProfiles) while the library has none.
 */
final readonly class StudioSlotProfile
{
    /**
     * @param  list<string>  $intents
     * @param  list<string>  $abouts
     * @param  list<string>  $forms
     * @param  list<string>  $tones
     */
    public function __construct(
        public StudioSampleKind $kind,
        public array $intents,
        public array $abouts,
        public array $forms,
        public array $tones,
        public int $words,
        public ?string $text = null,
    ) {}

    public static function ofSample(StudioSample $sample): self
    {
        return new self(
            kind: $sample->kind,
            intents: StudioSampleLabels::only('intent', $sample->intents),
            abouts: StudioSampleLabels::only('about', $sample->abouts),
            forms: StudioSampleLabels::only('form', $sample->forms),
            tones: StudioSampleLabels::only('tone', $sample->tones),
            words: max(1, $sample->word_count),
            text: $sample->text,
        );
    }

    /**
     * A built-in profile, as StudioBuiltInProfiles lists it.
     *
     * @param  array{intent: list<string>, about: list<string>, form: list<string>, tone: list<string>, words: int}  $profile
     */
    public static function builtIn(StudioSampleKind $kind, array $profile): self
    {
        return new self($kind, $profile['intent'], $profile['about'], $profile['form'], $profile['tone'], $profile['words']);
    }

    /**
     * The profile as a comment on the post: a reply's labels of answering
     * another commenter dropped, so a reply drawn before there is anything
     * to answer reads as what it is then.
     */
    public function onThePost(): self
    {
        if ($this->kind !== StudioSampleKind::Reply) {
            return $this;
        }

        return new self(
            StudioSampleKind::Comment,
            array_values(array_diff($this->intents, ['reply_to_other'])),
            array_values(array_diff($this->abouts, ['other_commenter'])),
            $this->forms,
            $this->tones,
            $this->words,
            $this->text,
        );
    }

    public function has(string $intent): bool
    {
        return in_array($intent, $this->intents, true);
    }

    /** Whether what it is about is the person shown: her body, face, hair, clothes, pose or gaze. */
    public function isAboutHer(): bool
    {
        return array_intersect($this->abouts, StudioBuiltInProfiles::ABOUT_HER) !== [];
    }

    public function isAboutSetting(): bool
    {
        return in_array('setting', $this->abouts, true);
    }

    /**
     * How long a text on this slot is to be: the sample's words, a quarter
     * more or a fifth less, at least one.
     */
    public function lengthIn(StudioRandom $random): int
    {
        return max(1, (int) round($this->words * (0.8 + 0.45 * $random->float())));
    }
}
