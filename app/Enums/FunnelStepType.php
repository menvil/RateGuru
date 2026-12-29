<?php

namespace App\Enums;

/**
 * What a step of a funnel can be (Growth → Analytics → Funnels): the names an
 * administrator picks from, each read from one or several of the moments the
 * site keeps (AnalyticsStep), with what it can be narrowed to (FunnelStep).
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
}
