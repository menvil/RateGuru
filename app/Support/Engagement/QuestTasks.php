<?php

namespace App\Support\Engagement;

use App\Enums\EngagementSignal;
use App\Support\Engagement\Conditions\ConditionRow;

/**
 * A quest's tasks as members read them (docs/architecture/engagement.md,
 * "Quests"): the signals a task can be — those a member does and can be asked
 * to — each said in the reader's language (`engagement.quest_tasks.*`), its
 * threshold shown beside it as progress, never in the words.
 */
final class QuestTasks
{
    /** The signals a quest's task can be: one a member is asked to do, said to them in their language. */
    public const array SIGNALS = [
        EngagementSignal::VoteCast,
        EngagementSignal::RatingAnswered,
        EngagementSignal::CommentPosted,
        EngagementSignal::CommentReplied,
        EngagementSignal::PostSubmitted,
        EngagementSignal::AuthorFollowed,
        EngagementSignal::GameCompleted,
        EngagementSignal::GamePerfect,
        EngagementSignal::RoundAnswered,
        EngagementSignal::DuelWon,
        EngagementSignal::DuelLadderCompleted,
        EngagementSignal::DayActive,
        EngagementSignal::MedalEarned,
        EngagementSignal::AccountEmailConfirmed,
        EngagementSignal::AccountProfileCompleted,
        EngagementSignal::StreakDay,
    ];

    /**
     * Whether a task can ask for the signal — in a challenge, one a member can still do once they joined: joining
     * asks for a confirmed address, and an address is confirmed once.
     */
    public static function allows(EngagementSignal $signal, bool $inChallenge = false): bool
    {
        return in_array($signal, self::SIGNALS, true) && ! ($inChallenge && $signal === EngagementSignal::AccountEmailConfirmed);
    }

    /**
     * Tasks as a member reads them, from their rows' progress (EngagementConditionQuery::progress()): each in their
     * words, how far they are — never past what it asks — and whether it is done; all done where the whole is.
     *
     * @param  list<array{row: ConditionRow, counted: int|null, met: bool}>  $progress
     * @return list<array{text: string, counted: int, needed: int, done: bool}>
     */
    public static function progress(array $progress, bool $done): array
    {
        return array_map(fn (array $task): array => [
            'text' => self::phrase($task['row']),
            'counted' => $done ? max($task['row']->value, 1) : min((int) ($task['counted'] ?? 0), max($task['row']->value, 1)),
            'needed' => max($task['row']->value, 1),
            'done' => $done || $task['met'],
        ], $progress);
    }

    /** A task in the reader's words: "Vote on posts". */
    public static function phrase(ConditionRow $row): string
    {
        return __('engagement.quest_tasks.'.str_replace('.', '_', $row->signal->value));
    }
}
