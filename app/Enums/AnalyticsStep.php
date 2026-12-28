<?php

namespace App\Enums;

/**
 * A step a person takes on the site that Growth → Analytics keeps the moment
 * of (`analytics_moments`, docs/architecture/analytics.md, "The moments of
 * each step"). Each is read either from a visit, with everything else that
 * visit recorded (ofVisits()), or from what a member's account did, by the
 * day it did it (ofMembers()) — never both, so the two are written apart.
 */
enum AnalyticsStep: string
{
    case Arrived = 'arrived';
    case PostOpened = 'post_opened';
    case PostShared = 'post_shared';
    case GuestVoted = 'guest_voted';
    case GuestRated = 'guest_rated';
    case AuthOpened = 'auth_opened';
    case RegisterForm = 'register_form';
    case SocialStarted = 'social_started';
    case SignupSubmitted = 'signup_submitted';
    case SignupRefused = 'signup_refused';
    case LoggedIn = 'logged_in';

    case SignedUp = 'signed_up';
    case Confirmed = 'confirmed';
    case Activated = 'activated';
    case FirstPost = 'first_post';
    case Returned = 'returned';
    case PostPublished = 'post_published';
    case PostVoted = 'post_voted';
    case PostRated = 'post_rated';
    case Commented = 'commented';

    /** Whether it is something a member's account did, rather than something a visit recorded. */
    public function isMembers(): bool
    {
        return match ($this) {
            self::SignedUp, self::Confirmed, self::Activated, self::FirstPost, self::Returned,
            self::PostPublished, self::PostVoted, self::PostRated, self::Commented => true,
            default => false,
        };
    }

    /** @return list<string> the steps read from a visit */
    public static function ofVisits(): array
    {
        return self::values(fn (self $step): bool => ! $step->isMembers());
    }

    /** @return list<string> the steps read from what a member's account did */
    public static function ofMembers(): array
    {
        return self::values(fn (self $step): bool => $step->isMembers());
    }

    /** @return list<string> the steps read from what a visit did with a post, kept no longer than that is */
    public static function ofPosts(): array
    {
        return self::values(fn (self $step): bool => in_array($step, [self::PostOpened, self::PostShared, self::GuestVoted, self::GuestRated], true));
    }

    /** @return list<string> the member's steps that are the account's own */
    public static function ofAccounts(): array
    {
        return self::values(fn (self $step): bool => $step->isAccounts());
    }

    /** Whether it is an account's own, counted with the visit it is credited to, or with none. */
    public function isAccounts(): bool
    {
        return in_array($this, [self::SignedUp, self::Confirmed, self::Activated, self::FirstPost, self::Returned], true);
    }

    /** Every step there is, as one short text: another once a release knows other steps. */
    public static function known(): string
    {
        return md5(implode(',', self::values(fn (): bool => true)));
    }

    /**
     * @param  callable(self): bool  $wanted
     * @return list<string>
     */
    private static function values(callable $wanted): array
    {
        return array_values(array_map(fn (self $step): string => $step->value, array_filter(self::cases(), $wanted)));
    }
}
