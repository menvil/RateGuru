<?php

namespace App\Enums;

/**
 * The mood of a generated thread: which kinds of comment it leans to. Each
 * mood weights the library's comments by what they do — an admiring thread
 * draws compliments twice as often, a horny one horny comments and
 * proposals, a playful one jokes, riffs on the title and questions; a mixed
 * one takes the library as it is. Drawn at random for each thread unless an
 * administrator pins one.
 */
enum StudioThreadMood: string
{
    case Admiring = 'admiring';
    case Horny = 'horny';
    case Playful = 'playful';
    case Mixed = 'mixed';

    public function label(): string
    {
        return match ($this) {
            self::Admiring => 'Admiring',
            self::Horny => 'Horny',
            self::Playful => 'Playful',
            self::Mixed => 'Mixed',
        };
    }

    /**
     * How much more often a comment with each intent is drawn; an intent not
     * named is drawn as often as the library has it.
     *
     * @return array<string, float>
     */
    public function boosts(): array
    {
        return match ($this) {
            self::Admiring => ['compliment' => 2.0],
            self::Horny => ['horny' => 2.0, 'proposal' => 1.5],
            self::Playful => ['joke' => 2.0, 'title_riff' => 2.0, 'question' => 1.5],
            self::Mixed => [],
        };
    }
}
