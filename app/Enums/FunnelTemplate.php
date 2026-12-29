<?php

namespace App\Enums;

use App\Support\Analytics\Funnels\FunnelAudience;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Analytics\Funnels\FunnelStep;

/** The funnels a new one can be started from: questions worth asking of any site, each open to change before it is saved. */
enum FunnelTemplate: string
{
    case AdToSignUp = 'ad_to_sign_up';
    case GameToAccount = 'game_to_account';
    case AccountLife = 'account_life';
    case Registration = 'registration';
    case LongPlay = 'long_play';
    case AdToRegularMember = 'ad_to_regular_member';
    case Duelist = 'duelist';
    case RetainedMember = 'retained_member';

    /** The key of the medal for being active on several days, which the site starts with. */
    public const string REGULAR_MEDAL = 'regular';

    public function label(): string
    {
        return match ($this) {
            self::AdToSignUp => 'Ad → sign-up',
            self::GameToAccount => 'Game → account',
            self::AccountLife => 'Account life',
            self::Registration => 'Registration (in order)',
            self::LongPlay => 'Long play before sign-up',
            self::AdToRegularMember => 'Ad → regular member',
            self::Duelist => 'Duelist',
            self::RetainedMember => 'Retained member',
        };
    }

    public function about(): string
    {
        return match ($this) {
            self::AdToSignUp => 'From an ad that led to a post to an account, within a day',
            self::GameToAccount => 'From the start of a game to a confirmed account',
            self::AccountLife => 'A new member’s first post and a return on another day',
            self::Registration => 'The Registration funnel card, step by step and in order',
            self::LongPlay => 'Three duels, back another day, five duels, and only then an account',
            self::AdToRegularMember => 'From a paid click to a medal for days of activity',
            self::Duelist => 'A goal: three duels, back the next day, then an account',
            self::RetainedMember => 'A goal: signed up, then back the next day',
        };
    }

    public function isGoal(): bool
    {
        return in_array($this, [self::Duelist, self::RetainedMember], true);
    }

    /** @param  int|null  $regularMedal  the medal of REGULAR_MEDAL; any medal where the site has none */
    public function definition(?int $regularMedal): FunnelDefinition
    {
        $step = FunnelStep::of(...);
        $nextDay = $step(FunnelStepType::CameBack, ['from_day' => 1, 'to_day' => 1]);

        return match ($this) {
            self::AdToSignUp => new FunnelDefinition(
                [$step(FunnelStepType::Landed), $step(FunnelStepType::PostOpened), $step(FunnelStepType::Voted), $step(FunnelStepType::SignedUp)],
                window: FunnelWindow::Day,
                audience: new FunnelAudience(traffic: FunnelAudience::PAID, landing: 'post', newOnly: true),
            ),
            self::GameToAccount => new FunnelDefinition(
                [$step(FunnelStepType::GameStarted), $step(FunnelStepType::ResultSeen), $step(FunnelStepType::SignedUp), $step(FunnelStepType::Confirmed)],
                audience: new FunnelAudience(newOnly: true),
            ),
            self::AccountLife => new FunnelDefinition([$step(FunnelStepType::SignedUp), $step(FunnelStepType::FirstPost), $step(FunnelStepType::CameBack)]),
            self::Registration => new FunnelDefinition(
                [$step(FunnelStepType::Landed), $step(FunnelStepType::AuthOpened), $step(FunnelStepType::RegisterForm), $step(FunnelStepType::SignedUp), $step(FunnelStepType::Confirmed), $step(FunnelStepType::Activated)],
                audience: new FunnelAudience(newOnly: true),
            ),
            self::LongPlay => new FunnelDefinition(
                [$step(FunnelStepType::GameStarted), $step(FunnelStepType::DuelReached, ['at' => 3]), $step(FunnelStepType::CameBack), $step(FunnelStepType::DuelReached, ['at' => 5]), $step(FunnelStepType::SignedUp)],
                window: FunnelWindow::Month,
                audience: new FunnelAudience(newOnly: true),
            ),
            self::AdToRegularMember => new FunnelDefinition(
                [$step(FunnelStepType::Landed), $step(FunnelStepType::SignedUp), $step(FunnelStepType::MedalEarned, $regularMedal === null ? [] : ['medal' => $regularMedal, 'level' => 1])],
                window: FunnelWindow::Month,
                audience: new FunnelAudience(traffic: FunnelAudience::PAID, newOnly: true),
            ),
            self::Duelist => new FunnelDefinition(
                [$step(FunnelStepType::GameStarted), $step(FunnelStepType::DuelReached, ['at' => 3]), $nextDay, $step(FunnelStepType::SignedUp)],
                audience: new FunnelAudience(newOnly: true),
            ),
            self::RetainedMember => new FunnelDefinition([$step(FunnelStepType::SignedUp), $nextDay]),
        };
    }
}
