<?php

namespace App\Enums;

/**
 * The goals the site comes with (funnels.built_in): of the whole site, from
 * any arrival, and of a game, from its start. What each counts never changes;
 * an administrator copies one to make their own.
 */
enum BuiltInGoal: string
{
    case Account = 'account';
    case Published = 'published';
    case Returned = 'returned';
    case ReturnedWeek = 'returned_week';
    case NewAccount = 'new_account';
    case SignedUp = 'signed_up';
    case PostOpened = 'post_opened';
    case Voted = 'voted';
    case Rated = 'rated';
    case VotedThree = 'voted_three';
    case Medal = 'medal';
    case Completed = 'completed';
    case Shared = 'shared';
    case Replayed = 'replayed';
    case NextGame = 'next_game';
    case Feed = 'feed';
    case Page = 'page';
    case Email = 'email';

    /** When it is reached, to follow "it counts when". */
    public function reached(): string
    {
        return match ($this) {
            self::Account => 'an account is confirmed',
            self::Published => 'a new member publishes a first post',
            self::Returned => 'a new member comes back the day after signing up',
            self::ReturnedWeek => 'a new member comes back on another day within a week of signing up',
            self::NewAccount => 'a new visitor signs up and confirms the account',
            self::SignedUp => 'someone signs up',
            self::PostOpened => 'a post is opened',
            self::Voted => 'someone votes on a post',
            self::Rated => 'someone answers a post’s rating question',
            self::VotedThree => 'someone votes on three posts',
            self::Medal => 'a new member earns any medal',
            self::Completed => 'the player gets to the end of the game',
            self::Shared => 'the player shares the result',
            self::Replayed => 'the player plays again',
            self::NextGame => 'the player goes on to the next game and starts a game',
            self::Feed => 'the player goes on to the feed',
            self::Page => 'the player goes on to the page the flow names',
            self::Email => 'the player leaves an email',
        };
    }

    /** Whether it is of a game, from its start, rather than of the whole site. */
    public function isOfGame(): bool
    {
        return in_array($this, [self::Completed, self::Shared, self::Replayed, self::NextGame, self::Feed, self::Page, self::Email], true);
    }

    /**
     * The same goal as a game counts it itself, at the moment it is reached
     * and of the play alone: a flow is offered that one instead.
     */
    public function ofFlow(): ?GameFlowGoal
    {
        return match ($this) {
            self::Account => GameFlowGoal::Account,
            self::NewAccount => GameFlowGoal::NewAccount,
            self::Completed => GameFlowGoal::Completed,
            self::Shared => GameFlowGoal::Shared,
            self::Replayed => GameFlowGoal::Replayed,
            self::NextGame => GameFlowGoal::NextGame,
            self::Feed => GameFlowGoal::Feed,
            self::Page => GameFlowGoal::Page,
            self::Email => GameFlowGoal::Email,
            default => null,
        };
    }

    /** Which price of a set of prices is this goal's own (TrafficPriceSet); none of a goal priced like those administrators make. */
    public function price(): ?string
    {
        return match ($this) {
            self::Account => 'account_price',
            self::Published => 'post_bonus',
            self::ReturnedWeek => 'returned_bonus',
            default => null,
        };
    }
}
