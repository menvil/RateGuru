<?php

namespace App\Support\Engagement;

use App\Enums\EngagementSignal;
use App\Enums\UserRole;
use App\Models\EngagementChallenge;
use App\Models\EngagementFact;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Who a challenge is for (docs/architecture/engagement.md, "Challenges"): a
 * member — never staff, a Persona or a deleted account — whose address is
 * confirmed, who signed up in one of its countries, if it names any, and is
 * one of those it is for: every member, those who signed up since it opened,
 * or those away from the site a number of days.
 */
final class ChallengeAudience
{
    /** Whether an account can take part in challenges at all. */
    public static function member(User $user): bool
    {
        return $user->role === UserRole::User && $user->anonymized_at === null && $user->hasVerifiedEmail();
    }

    public static function includes(EngagementChallenge $challenge, User $user, CarbonImmutable $now): bool
    {
        if (! self::member($user)) {
            return false;
        }

        $countries = $challenge->countries();

        if ($countries !== [] && ! in_array(strtoupper((string) $user->signup_country), $countries, true)) {
            return false;
        }

        return match ($challenge->audienceWho()) {
            EngagementChallenge::NEW => $user->created_at !== null && $challenge->opens_at !== null && CarbonImmutable::instance($user->created_at)->gte($challenge->opens_at),
            EngagementChallenge::AWAY => self::away($user, $challenge->awayDays(), $now),
            default => true,
        };
    }

    /** Away the days before today: no active day among them, nor — never active — an account as new as they are. */
    private static function away(User $user, int $days, CarbonImmutable $now): bool
    {
        $today = EngagementDay::forUser($user, $now);
        $since = CarbonImmutable::parse($today, 'UTC')->subDays($days)->format('Y-m-d');
        $last = EngagementFact::query()->where('user_id', $user->id)->where('signal', EngagementSignal::DayActive->value)->where('local_day', '<', $today)->max('local_day');

        if ($last === null) {
            return $user->created_at !== null && EngagementDay::forUser($user, CarbonImmutable::instance($user->created_at)) < $since;
        }

        return (string) $last < $since;
    }
}
