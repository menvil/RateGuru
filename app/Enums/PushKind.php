<?php

namespace App\Enums;

/**
 * What a push is about. A growing set, kept as a string in the database:
 * the test an administrator sends to their own devices, and the kinds the
 * daily push chooses from (docs/architecture/push.md, "Texts"), listed in
 * the order of their priority — when more than one is due for a person on
 * the same day, the first goes and the rest wait.
 */
enum PushKind: string
{
    case Test = 'test';
    case Overtaken = 'overtaken';
    case NewDuel = 'new_duel';
    case Rematch = 'rematch';
    case VotesWaiting = 'votes_waiting';
    case ComeBack = 'come_back';
    case TopOfDay = 'top_of_day';

    public function label(): string
    {
        return match ($this) {
            self::Test => 'Test',
            self::Overtaken => 'Overtaken',
            self::NewDuel => 'New duel',
            self::Rematch => 'Rematch',
            self::VotesWaiting => 'Votes waiting',
            self::ComeBack => 'Come back',
            self::TopOfDay => 'Top posts',
        };
    }

    /** When and to whom it goes, as Growth → Notifications says it. */
    public function description(): string
    {
        return match ($this) {
            self::Test => 'Sent by an administrator to their own devices.',
            self::Overtaken => 'To a member someone passed on a leaderboard since their last evening, while Engagement is on.',
            self::NewDuel => 'When you publish a new duel and tell players about it.',
            self::Rematch => 'The day after a lost fight, while the rival has rematches left.',
            self::VotesWaiting => 'To a guest whose votes still wait for an account, a day after the last one.',
            self::ComeBack => 'To someone not seen for 3 days, and once more at 7.',
            self::TopOfDay => 'Every day it is switched on: the top-rated posts, of all time.',
        };
    }

    /** Sent whatever the mode: an administrator's test of their own devices. */
    public function ignoresMode(): bool
    {
        return $this === self::Test;
    }

    /** Whether leaving it unopened counts toward the run that stops pushes: a test proves the device gets them, and is no choice of its person's. */
    public function countsWhenUnopened(): bool
    {
        return $this !== self::Test;
    }

    /**
     * The kinds a person can be sent, each with its own texts, in the order of
     * their priority.
     *
     * @return list<self>
     */
    public static function messages(): array
    {
        return [self::Overtaken, self::NewDuel, self::Rematch, self::VotesWaiting, self::ComeBack, self::TopOfDay];
    }
}
