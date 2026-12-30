<?php

namespace App\Support\Traffic\Worth;

use App\Enums\GameDuelGate;
use App\Enums\GameFlowStepType;
use App\Enums\GameOnward;
use App\Enums\GameSignupMode;
use App\Enums\TrafficEvent;
use App\Support\Games\Flow\DuelStepSettings;

/**
 * The steps a visit's worth is worked out for — opened, started, every round
 * but the last (round_1 … round_{N−1}), completed, the steps after the result
 * and on the site, signing up and the account itself. An event names its
 * step, except that Halfway is the middle round of the game it happened in
 * (the last round is "completed") and the flow's goal is the goal's own step.
 */
final class TrafficStep
{
    /** @var list<string> */
    public const array AFTER_THE_RESULT = ['email', 'shared', 'replayed', 'next_game', 'page', 'feed'];

    /** @var list<string> */
    public const array ON_THE_SITE = ['post_opened', 'post_voted', 'post_rated', 'feed_voted'];

    /** @var list<string> */
    public const array ACCOUNTS = ['signup', 'account', 'login'];

    public static function round(int $answered, int $rounds): string
    {
        return $answered >= $rounds ? 'completed' : 'round_'.max(1, $answered);
    }

    public static function halfway(int $rounds): string
    {
        return self::round((int) ceil(max(1, $rounds) / 2), max(1, $rounds));
    }

    /** @return list<string> Every step of a game of the given number of rounds, in order. */
    public static function all(int $rounds): array
    {
        $playing = ['opened', 'started'];

        for ($round = 1; $round < $rounds; $round++) {
            $playing[] = 'round_'.$round;
        }

        return [...$playing, 'completed', ...self::AFTER_THE_RESULT, ...self::ON_THE_SITE, ...self::ACCOUNTS];
    }

    /** The step an event stands for; null for those that are not a step (the goal, the sign-up form, the bonuses, an account activated, the registration steps). */
    public static function ofEvent(TrafficEvent $event, int $rounds): ?string
    {
        return match ($event) {
            TrafficEvent::Halfway => self::halfway($rounds),
            TrafficEvent::Goal, TrafficEvent::SignupForm, TrafficEvent::PostPublished, TrafficEvent::Returned, TrafficEvent::Settled, TrafficEvent::Activated,
            TrafficEvent::AuthOpened, TrafficEvent::RegisterForm, TrafficEvent::SocialStarted, TrafficEvent::SignupSubmitted, TrafficEvent::SignupRefused, TrafficEvent::FunnelGoal => null,
            default => $event->value,
        };
    }

    /**
     * The steps a step of a flow lets the visitor reach, as the flow editor
     * prices it: the landing its opening, the game every round, Full Result
     * whatever it offers — sharing and an inline sign-up, or the post or the
     * feed it sends the visitor on to — and each later step its own.
     *
     * @param  array<string, mixed>  $settings
     * @return list<string>
     */
    public static function ofFlowStep(GameFlowStepType $type, array $settings, int $rounds): array
    {
        $playing = array_slice(self::all($rounds), 1, max(1, $rounds) + 1);
        $post = ['post_opened', 'post_voted', 'post_rated'];
        $account = ['signup', 'account', 'login'];

        return match ($type) {
            GameFlowStepType::Landing => ['opened'],
            GameFlowStepType::Game => $playing,
            GameFlowStepType::EmailCapture => ['email'],
            GameFlowStepType::Registration => $account,
            // A Duel asks a guest for an account at its gate or in its save reminder; with neither, it asks nothing.
            GameFlowStepType::Duel => DuelStepSettings::of($settings)->gate !== GameDuelGate::Never || DuelStepSettings::of($settings)->saveScreens !== [] ? $account : [],
            GameFlowStepType::Share => ['shared'],
            GameFlowStepType::NextGame => ['next_game'],
            GameFlowStepType::Feed => ['feed', 'feed_voted'],
            GameFlowStepType::GoToPost => $post,
            GameFlowStepType::GoToPage => ['page'],
            GameFlowStepType::FullResult => array_values(array_unique([...match ($settings['onward'] ?? GameOnward::Next->value) {
                GameOnward::Post->value => [...(($settings['share_enabled'] ?? true) ? ['shared'] : []), ...$post],
                GameOnward::Feed->value => [...(($settings['share_enabled'] ?? true) ? ['shared'] : []), 'feed', 'feed_voted'],
                GameOnward::Page->value => [...(($settings['share_enabled'] ?? true) ? ['shared'] : []), 'page'],
                default => [
                    ...(($settings['share_enabled'] ?? true) ? ['shared'] : []),
                    ...(($settings['signup'] ?? GameSignupMode::Inline->value) === GameSignupMode::Inline->value ? $account : []),
                ],
            },
                // A result hidden from guests asks for an account itself, and takes them on to what it offers.
                ...(($settings['guest_result'] ?? 'shown') === 'hidden' ? [
                    ...$account,
                    ...(($settings['offer_post'] ?? false) ? $post : []),
                    ...(($settings['offer_feed'] ?? false) ? ['feed', 'feed_voted'] : []),
                ] : []),
            ])),
            default => [],
        };
    }

    public static function isRound(string $step): bool
    {
        return preg_match('/^round_\d+$/', $step) === 1;
    }
}
