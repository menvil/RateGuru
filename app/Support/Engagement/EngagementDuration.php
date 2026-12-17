<?php

namespace App\Support\Engagement;

use App\Support\Locale\LanguageRules;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterval;

/**
 * How long until a moment, in the reader's language and as Carbon writes their
 * dates (LanguageRules::dateLocale): "3 days 4 hours", never less than a
 * minute. A quest's day, a season, a leaderboard's period and a challenge's
 * time left all say it so.
 */
final class EngagementDuration
{
    public static function until(CarbonImmutable $moment, CarbonImmutable $now): string
    {
        return CarbonInterval::seconds(max(60, $moment->getTimestamp() - $now->getTimestamp()))->cascade()
            ->locale(LanguageRules::dateLocale(app()->getLocale()))->forHumans(['parts' => 2, 'join' => true]);
    }
}
