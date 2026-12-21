<?php

namespace App\Enums;

/**
 * A detail a fact carries beside its signal, so a condition can count only
 * some of them: the category of the post, the game, the kind of round and how
 * it came out, a tag of the picture, how many days the member had been away,
 * the leaderboard a place was on and how high it was.
 * Each signal says which it carries (EngagementSignal::filters()); a fact
 * keeps them as `filter => value` (`engagement_facts.filters`).
 */
enum EngagementFilter: string
{
    case Category = 'category';
    case Game = 'game';
    case RoundType = 'round_type';
    case Outcome = 'outcome';
    case Tag = 'tag';
    case DaysAway = 'days_away';
    case Collection = 'collection';
    case Board = 'board';
    case Top = 'top';

    public function label(): string
    {
        return match ($this) {
            self::Category => 'Category',
            self::Game => 'Game',
            self::RoundType => 'Round type',
            self::Outcome => 'Outcome',
            self::Tag => 'Tag',
            self::DaysAway => 'Days away',
            self::Collection => 'Collection',
            self::Board => 'Leaderboard',
            self::Top => 'Top places',
        };
    }
}
