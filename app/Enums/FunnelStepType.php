<?php

namespace App\Enums;

/**
 * What a step of a funnel can be (Growth → Analytics → Funnels): the names an
 * administrator picks from, under the heading of their kind, each read from
 * one or several of the moments the site keeps (AnalyticsStep), with what it
 * can be narrowed to (FunnelStep).
 */
enum FunnelStepType: string
{
    case Landed = 'landed';
    case CameBack = 'came_back';

    case PostOpened = 'post_opened';
    case Voted = 'voted';
    case Commented = 'commented';
    case PostShared = 'post_shared';
    case PostPublished = 'post_published';

    case AuthOpened = 'auth_opened';
    case RegisterForm = 'register_form';
    case SignupSubmitted = 'signup_submitted';
    case SocialStarted = 'social_started';
    case LoggedIn = 'logged_in';

    case SignedUp = 'signed_up';
    case Confirmed = 'confirmed';
    case Activated = 'activated';
    case FirstPost = 'first_post';

    case MedalEarned = 'medal_earned';
    case StreakKept = 'streak_kept';

    case GameSeen = 'game_seen';
    case GameStarted = 'game_started';
    case GameFinished = 'game_finished';
    case ResultSeen = 'result_seen';
    case GameGoal = 'game_goal';
    case GameEmail = 'game_email';
    case AfterResult = 'after_result';
    case RoundReached = 'round_reached';
    case DuelReached = 'duel_reached';
    case FlowStep = 'flow_step';

    /** @return list<AnalyticsStep> the moments it is read from, any one of them */
    public function moments(): array
    {
        return match ($this) {
            self::Landed => [AnalyticsStep::Arrived],
            // While a paid click holds the browser no visit is recorded of a return: the click has a step of its own.
            self::CameBack => [AnalyticsStep::Arrived, AnalyticsStep::CameBack],
            self::PostOpened => [AnalyticsStep::PostOpened],
            // A rating question answered is a vote too, and a guest's waits for an account.
            self::Voted => [AnalyticsStep::PostVoted, AnalyticsStep::PostRated, AnalyticsStep::GuestVoted, AnalyticsStep::GuestRated],
            self::Commented => [AnalyticsStep::Commented],
            self::PostShared => [AnalyticsStep::PostShared],
            self::PostPublished => [AnalyticsStep::PostPublished],
            self::AuthOpened => [AnalyticsStep::AuthOpened],
            self::RegisterForm => [AnalyticsStep::RegisterForm],
            self::SignupSubmitted => [AnalyticsStep::SignupSubmitted],
            self::SocialStarted => [AnalyticsStep::SocialStarted],
            self::LoggedIn => [AnalyticsStep::LoggedIn],
            self::SignedUp => [AnalyticsStep::SignedUp],
            self::Confirmed => [AnalyticsStep::Confirmed],
            self::Activated => [AnalyticsStep::Activated],
            self::FirstPost => [AnalyticsStep::FirstPost],
            self::MedalEarned => [AnalyticsStep::MedalEarned],
            self::StreakKept => [AnalyticsStep::StreakReached],
            self::GameSeen => [AnalyticsStep::GameSeen],
            self::GameStarted => [AnalyticsStep::GameStarted],
            self::GameFinished => [AnalyticsStep::GameFinished],
            self::ResultSeen => [AnalyticsStep::ResultSeen],
            self::GameGoal => [AnalyticsStep::GameGoalReached],
            self::GameEmail => [AnalyticsStep::GameEmailLeft],
            self::AfterResult => [AnalyticsStep::GameLeft, AnalyticsStep::GameReplayed, AnalyticsStep::ResultShared],
            self::RoundReached => [AnalyticsStep::RoundAnswered],
            self::DuelReached => [AnalyticsStep::DuelFinished],
            self::FlowStep => [AnalyticsStep::FlowStepSeen, AnalyticsStep::ResultSeen],
        };
    }

    /** Whether it is done in a game, so it can be narrowed to one. */
    public function isGames(): bool
    {
        return match ($this) {
            self::GameSeen, self::GameStarted, self::GameFinished, self::ResultSeen, self::GameGoal,
            self::GameEmail, self::AfterResult, self::RoundReached, self::DuelReached, self::FlowStep => true,
            default => false,
        };
    }

    /** Whether it is done on a post, so it can be narrowed to one. */
    public function isPosts(): bool
    {
        return in_array($this, [self::PostOpened, self::Voted, self::Commented, self::PostShared], true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Landed => 'Landed',
            self::CameBack => 'Came back',
            self::PostOpened => 'Opened a post',
            self::Voted => 'Voted',
            self::Commented => 'Commented',
            self::PostShared => 'Shared a post',
            self::PostPublished => 'Published a post',
            self::AuthOpened => 'Opened sign-in or sign-up',
            self::RegisterForm => 'Saw the registration form',
            self::SignupSubmitted => 'Sent the email form',
            self::SocialStarted => 'Started with Google or Facebook',
            self::LoggedIn => 'Signed in to an existing account',
            self::SignedUp => 'Signed up',
            self::Confirmed => 'Confirmed the account',
            self::Activated => 'Activated',
            self::FirstPost => 'Published a first post',
            self::MedalEarned => 'Earned a medal',
            self::StreakKept => 'Kept a streak',
            self::GameSeen => 'Saw a game',
            self::GameStarted => 'Started a game',
            self::GameFinished => 'Finished a game',
            self::ResultSeen => 'Saw the result',
            self::GameGoal => 'Reached the game’s goal',
            self::GameEmail => 'Left an email',
            self::AfterResult => 'After the result',
            self::RoundReached => 'Answered a round',
            self::DuelReached => 'Finished a duel',
            self::FlowStep => 'Saw a step of the flow',
        };
    }

    /** The heading it is picked under. */
    public function group(): string
    {
        return match ($this) {
            self::Landed, self::CameBack => 'Site: arrival',
            self::PostOpened, self::Voted, self::Commented, self::PostShared, self::PostPublished => 'Site: content',
            self::AuthOpened, self::RegisterForm, self::SignupSubmitted, self::SocialStarted, self::LoggedIn => 'Site: sign-in and sign-up',
            self::SignedUp, self::Confirmed, self::Activated, self::FirstPost => 'Account',
            self::MedalEarned, self::StreakKept => 'Medals and streaks',
            self::RoundReached, self::DuelReached, self::FlowStep => 'A game’s own steps',
            default => 'Any game',
        };
    }

    /** What an administrator picking it needs to know about when it counts; none where its name says it. */
    public function hint(): ?string
    {
        return match ($this) {
            self::Landed => 'Someone opened a page of the site. Which page is chosen under Who enters.',
            self::CameBack => 'A visit on a later calendar day (UTC) than the step before it.',
            self::Voted => 'An answer to a post’s rating question is a vote too, and so is a guest’s vote that waits for an account.',
            self::SignedUp, self::Confirmed, self::FirstPost => 'After signing up, a member’s steps count from any of their devices.',
            self::Activated => 'Did something on the site on one of the '.(int) config('analytics.activation_days').' days after the day of signing up.',
            self::MedalEarned => 'Members only. Of a medal with levels, the level picked or a higher one.',
            self::StreakKept => 'Members only: active on so many days in a row.',
            self::GameGoal => 'The goal the game’s flow is set to count.',
            self::AfterResult => 'Any time after the result. Leaving in the middle of the game is not it.',
            self::RoundReached => 'The round is counted once it is answered.',
            self::DuelReached => 'A duel of the ladder a game offers after its result, won or lost.',
            self::FlowStep => 'One screen of the game’s flow, so two of one type can be told apart.',
            default => null,
        };
    }
}
