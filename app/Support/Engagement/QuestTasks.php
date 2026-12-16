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

    public static function allows(EngagementSignal $signal): bool
    {
        return in_array($signal, self::SIGNALS, true);
    }

    /** A task in the reader's words: "Vote on posts". */
    public static function phrase(ConditionRow $row): string
    {
        return __('engagement.quest_tasks.'.str_replace('.', '_', $row->signal->value));
    }
}
