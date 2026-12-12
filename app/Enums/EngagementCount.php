<?php

namespace App\Enums;

/**
 * A way a condition can count a signal's facts (EngagementSignal::counts()):
 * how many, on how many days or things, the longest run of days, the total or
 * the best of their values, the share that came out right, or whether there
 * is one at all.
 */
enum EngagementCount: string
{
    case Count = 'count';
    case DistinctDays = 'distinct_days';
    case DistinctPosts = 'distinct_posts';
    case DistinctGames = 'distinct_games';
    case DistinctCategories = 'distinct_categories';
    case Streak = 'streak';
    case Sum = 'sum';
    case Best = 'best';
    case Accuracy = 'accuracy';
    case First = 'first';

    public function label(): string
    {
        return match ($this) {
            self::Count => 'Count',
            self::DistinctDays => 'Distinct days',
            self::DistinctPosts => 'Distinct posts',
            self::DistinctGames => 'Distinct games',
            self::DistinctCategories => 'Distinct categories',
            self::Streak => 'Days in a row',
            self::Sum => 'Sum',
            self::Best => 'Best result',
            self::Accuracy => 'Accuracy, %',
            self::First => 'First time',
        };
    }
}
