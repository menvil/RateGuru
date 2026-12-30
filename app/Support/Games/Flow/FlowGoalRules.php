<?php

namespace App\Support\Games\Flow;

use App\Contracts\Games\FlowGoal;
use App\Enums\FunnelStepType;
use App\Enums\GameFlowGoal;
use App\Enums\GameFlowStepType;
use App\Enums\GameOnward;
use App\Enums\GamePageDestination;
use App\Enums\GameResultOffer;
use App\Enums\GameSignupMode;
use App\Enums\GameStepAudience;
use App\Support\Analytics\Funnels\FunnelStep;

/**
 * Which step of a flow reaches a goal, and the goal a flow has when it names
 * none. An account is reached where the flow asks for one — first a Result
 * Preview asking before the result, then a Registration step, sign-up on Full
 * Result, or a Duel's gate or save block — or on the site, after a step that
 * sends
 * the visitor there: voting or commenting asks for an account, and a sign-up
 * within the goal's window counts. When Full Result sends the visitor on to a
 * post or the feed, it is the way in, and the steps after it are never shown.
 *
 * A goal of Analytics → Funnels needs a way to each thing it asks of the play
 * itself; what it asks of the visitor on the site afterwards, or never, no
 * flow keeps them from.
 */
final class FlowGoalRules
{
    /**
     * The index of the step that reaches the goal, or null when nothing in the
     * flow can — or when a goal of the list is reached on the site alone. The
     * game finished and played again are always within reach.
     *
     * @param  list<FlowStepDraft>  $steps
     */
    public static function stepFor(array $steps, FlowGoal $goal): ?int
    {
        if (! $goal instanceof GameFlowGoal) {
            $asked = $goal instanceof ListedGoal ? $goal->inTheGame() : [];

            return $asked === [] ? null : self::stepAsked($steps, array_last($asked));
        }

        $result = self::indexOf($steps, GameFlowStepType::FullResult);
        $onward = $result === null ? GameOnward::Next : $steps[$result]->onward();

        return match ($goal) {
            GameFlowGoal::Account, GameFlowGoal::NewAccount => self::accountStep($steps, $result, $onward),
            GameFlowGoal::Email => self::indexOf($steps, GameFlowStepType::EmailCapture),
            GameFlowGoal::Shared => self::indexOf($steps, GameFlowStepType::Share)
                ?? ($result !== null && (bool) $steps[$result]->setting('share_enabled') ? $result : null),
            GameFlowGoal::PostOpened, GameFlowGoal::PostVoted => self::postStep($steps, $result, $onward),
            GameFlowGoal::PostRated => self::ratedStep($steps, $result, $onward),
            GameFlowGoal::FeedVoted, GameFlowGoal::Feed => self::indexOf($steps, GameFlowStepType::Feed)
                ?? ($onward === GameOnward::Feed || self::offered($steps, $result, GameResultOffer::Feed) ? $result : null),
            GameFlowGoal::NextGame => self::indexOf($steps, GameFlowStepType::NextGame),
            GameFlowGoal::Page => self::indexOf($steps, GameFlowStepType::GoToPage) ?? ($onward === GameOnward::Page ? $result : null),
            GameFlowGoal::Replayed => $result,
            GameFlowGoal::Completed => self::indexOf($steps, GameFlowStepType::Game),
        };
    }

    /** @param  list<FlowStepDraft>  $steps */
    public static function reaches(array $steps, FlowGoal $goal): bool
    {
        return self::missing($steps, $goal) === null;
    }

    /**
     * What the flow lacks to reach the goal, in words, and the step the editor
     * offers to add for it, if one would do; null when it can. Of a goal of
     * the list, the first of what it asks of the play that the flow has no way
     * to; nothing is lacking of one that can't be asked of a game at all, whose
     * reason is its own (ListedGoal::$problem).
     *
     * @param  list<FlowStepDraft>  $steps
     * @return array{needs: string, fix: GameFlowStepType|null}|null
     */
    public static function missing(array $steps, FlowGoal $goal): ?array
    {
        if ($goal instanceof GameFlowGoal) {
            $needs = $goal->needs();

            return $needs === null || self::stepFor($steps, $goal) !== null ? null : ['needs' => $needs, 'fix' => $goal->fix()];
        }

        foreach ($goal instanceof ListedGoal ? $goal->inTheGame() : [] as $asked) {
            $like = self::goalLike($asked);

            if ($like !== null) {
                if (! self::reaches($steps, $like)) {
                    return self::missing($steps, $like);
                }

                // Played again is within reach of a flow with no step of its own for it.
                continue;
            }

            $step = self::stepAsked($steps, $asked);

            if ($step === null) {
                return $asked->type === FunnelStepType::DuelReached
                    ? ['needs' => 'a Duel step', 'fix' => GameFlowStepType::Duel]
                    : ['needs' => 'the step of the flow it asks for, which this flow doesn’t have', 'fix' => null];
            }

            if ($asked->type === FunnelStepType::DuelReached && ($asked->numberOf('at') ?? 1) > max(1, count(DuelStepSettings::of($steps[$step]->settings)->rungs))) {
                return ['needs' => 'a Duel with '.$asked->numberOf('at').' rivals or more', 'fix' => null];
            }
        }

        return null;
    }

    /** The round a goal of the list asks for that a game of so many never gets to; null when it gets to all of them. */
    public static function roundPast(FlowGoal $goal, int $rounds): ?int
    {
        $asked = array_map(fn (FunnelStep $step): int => $step->type === FunnelStepType::RoundReached ? (int) $step->numberOf('at') : 0, $goal instanceof ListedGoal ? $goal->inTheGame() : []);

        return $asked !== [] && max($asked) > $rounds ? max($asked) : null;
    }

    /** The goal of the game's own that is reached where a step a funnel asks of a play is done; null when none is. */
    private static function goalLike(FunnelStep $asked): ?GameFlowGoal
    {
        return match ($asked->type) {
            FunnelStepType::GameEmail => GameFlowGoal::Email,
            FunnelStepType::AfterResult => match ($asked->wordOf('did')) {
                'post' => GameFlowGoal::PostOpened,
                'feed' => GameFlowGoal::Feed,
                'page' => GameFlowGoal::Page,
                'next_game' => GameFlowGoal::NextGame,
                'share' => GameFlowGoal::Shared,
                default => GameFlowGoal::Replayed,
            },
            default => null,
        };
    }

    /**
     * Which step of the flow what a funnel asks of a play is done on.
     *
     * @param  list<FlowStepDraft>  $steps
     */
    private static function stepAsked(array $steps, FunnelStep $asked): ?int
    {
        $like = self::goalLike($asked);

        return match (true) {
            $like !== null => self::stepFor($steps, $like),
            $asked->type === FunnelStepType::DuelReached => self::indexOf($steps, GameFlowStepType::Duel),
            $asked->type === FunnelStepType::ResultSeen => self::indexOf($steps, GameFlowStepType::FullResult),
            // By its key alone: every play records it now, and one asked for by its type is of the plays before that.
            $asked->type === FunnelStepType::FlowStep => array_find_key($steps, fn (FlowStepDraft $step): bool => $step->key === $asked->wordOf('key')),
            default => self::indexOf($steps, GameFlowStepType::Game),
        };
    }

    /**
     * Whether the goal is reached on the site, after the step that sends the
     * visitor there, rather than on a screen of the flow.
     *
     * @param  list<FlowStepDraft>  $steps
     */
    public static function viaSite(array $steps, FlowGoal $goal): bool
    {
        if (! in_array($goal, [GameFlowGoal::Account, GameFlowGoal::NewAccount], true)) {
            return false;
        }

        $index = self::stepFor($steps, $goal);

        if ($index === null) {
            return false;
        }

        $step = $steps[$index];

        return in_array($step->type, [GameFlowStepType::GoToPost, GameFlowStepType::GoToPage, GameFlowStepType::Feed], true)
            || ($step->type === GameFlowStepType::FullResult && $step->onward() !== GameOnward::Next && ! $step->hidesResult());
    }

    /**
     * The goal a flow has when it names none: what its steps are evidently
     * there for, the first that fits of a way into the site, an account asked
     * for, the next game, an email, a share, the feed — else an account when
     * one can be reached, else the game finished.
     *
     * @param  list<FlowStepDraft>  $steps
     */
    public static function defaultFor(array $steps): GameFlowGoal
    {
        if (self::stepFor($steps, GameFlowGoal::Page) !== null) {
            return GameFlowGoal::Page;
        }

        $post = self::postSender($steps);

        if ($post !== null) {
            return match (true) {
                (bool) $post->setting('ask_vote') => GameFlowGoal::PostVoted,
                $post->askGroups() !== [] => GameFlowGoal::PostRated,
                default => GameFlowGoal::PostOpened,
            };
        }

        return match (true) {
            // A result hidden until sign-up is there for the account, whatever it offers meanwhile.
            self::askingPreview($steps) !== null, self::indexOf($steps, GameFlowStepType::Registration) !== null, self::hidingResult($steps) => GameFlowGoal::Account,
            self::indexOf($steps, GameFlowStepType::NextGame) !== null => GameFlowGoal::NextGame,
            self::indexOf($steps, GameFlowStepType::EmailCapture) !== null => GameFlowGoal::Email,
            self::indexOf($steps, GameFlowStepType::Share) !== null => GameFlowGoal::Shared,
            self::stepFor($steps, GameFlowGoal::Feed) !== null => GameFlowGoal::Feed,
            self::stepFor($steps, GameFlowGoal::Account) !== null => GameFlowGoal::Account,
            default => GameFlowGoal::Completed,
        };
    }

    /** @param  list<FlowStepDraft>  $steps */
    private static function accountStep(array $steps, ?int $result, GameOnward $onward): ?int
    {
        // Asked before the result, the visitor signs up there, whatever comes after.
        $preview = self::askingPreview($steps);

        if ($preview !== null) {
            return $preview;
        }

        // A result hidden until the guest signs up asks there, whatever way on it sends them by.
        if ($result !== null && $steps[$result]->hidesResult()) {
            return $result;
        }

        // Sent on into the site, the visitor signs up there; sent to another site, nowhere this flow can count.
        if ($result !== null && $onward !== GameOnward::Next && ! ($onward === GameOnward::Page && $steps[$result]->destination() === GamePageDestination::Url)) {
            return $result;
        }

        $registration = self::indexOf($steps, GameFlowStepType::Registration);

        if ($registration !== null) {
            return $registration;
        }

        // Sign-up on the result only while the result sends nobody on: sent on, it isn't drawn there.
        if ($result !== null && $onward === GameOnward::Next && $steps[$result]->signup() === GameSignupMode::Inline) {
            return $result;
        }

        // A Duel asks a guest on its own screens: at its gate, or in the save block it shows them.
        $duel = self::indexOf($steps, GameFlowStepType::Duel);

        if ($duel !== null && $steps[$duel]->audience !== GameStepAudience::Authenticated && DuelStepSettings::of($steps[$duel]->settings)->asksForAccount()) {
            return $duel;
        }

        foreach ($steps as $index => $step) {
            $intoTheSite = match ($step->type) {
                GameFlowStepType::GoToPost, GameFlowStepType::Feed => true,
                GameFlowStepType::GoToPage => $step->destination() !== GamePageDestination::Url,
                default => false,
            };

            if ($intoTheSite && $step->audience !== GameStepAudience::Authenticated) {
                return $index;
            }
        }

        return null;
    }

    /**
     * The Result Preview asking an anonymous visitor for an account before the result, if any.
     *
     * @param  list<FlowStepDraft>  $steps
     */
    private static function askingPreview(array $steps): ?int
    {
        foreach ($steps as $index => $step) {
            if ($step->type === GameFlowStepType::ResultPreview && $step->asksForAccount()) {
                return $index;
            }
        }

        return null;
    }

    /** @param  list<FlowStepDraft>  $steps */
    private static function hidingResult(array $steps): bool
    {
        foreach ($steps as $step) {
            if ($step->type === GameFlowStepType::FullResult && $step->hidesResult()) {
                return true;
            }
        }

        return false;
    }

    /** @param  list<FlowStepDraft>  $steps */
    private static function postStep(array $steps, ?int $result, GameOnward $onward): ?int
    {
        return self::indexOf($steps, GameFlowStepType::GoToPost)
            ?? ($onward === GameOnward::Post || self::offered($steps, $result, GameResultOffer::Post) ? $result : null);
    }

    /**
     * Whether the Full Result offers this way on to the guests it keeps the
     * result from — only while it does keep it: a shown result's offer
     * settings are left over, and offer nothing.
     *
     * @param  list<FlowStepDraft>  $steps
     */
    private static function offered(array $steps, ?int $result, GameResultOffer $offer): bool
    {
        return $result !== null && in_array($offer, $steps[$result]->offers(), true);
    }

    /** @param  list<FlowStepDraft>  $steps */
    private static function ratedStep(array $steps, ?int $result, GameOnward $onward): ?int
    {
        $index = self::postStep($steps, $result, $onward);

        return $index !== null && $steps[$index]->askGroups() !== [] ? $index : null;
    }

    /**
     * The step that sends the visitor to a post, if any.
     *
     * @param  list<FlowStepDraft>  $steps
     */
    private static function postSender(array $steps): ?FlowStepDraft
    {
        foreach ($steps as $step) {
            if ($step->sendsToPost()) {
                return $step;
            }
        }

        return null;
    }

    /** @param  list<FlowStepDraft>  $steps */
    private static function indexOf(array $steps, GameFlowStepType $type): ?int
    {
        foreach ($steps as $index => $step) {
            if ($step->type === $type) {
                return $index;
            }
        }

        return null;
    }
}
