<?php

namespace App\Enums;

/** The first thing a play did once its result was seen; Left where that was nothing at all for half an hour. */
enum AfterResult: string
{
    case Post = 'post';
    case Feed = 'feed';
    case Page = 'page';
    case NextGame = 'next_game';
    case Replay = 'replay';
    case Share = 'share';
    case Duel = 'duel';
    case SignUp = 'sign_up';
    case Email = 'email';
    case Left = 'left';

    /** The events that are something done; a step entered, only the Duel's: the others follow the result by themselves. */
    public const array EVENTS = [
        GameEventType::Exit, GameEventType::PostOpened, GameEventType::ShareClicked, GameEventType::TitleShared,
        GameEventType::RegistrationCtaClicked, GameEventType::SavePromptClicked, GameEventType::EmailCaptured,
    ];

    /** By the first event of a play since; Left where there is none. */
    public static function of(?GameEventType $event, ?string $where): self
    {
        return match ($event) {
            GameEventType::Exit => self::tryFrom((string) $where) ?? self::Feed,
            GameEventType::PostOpened => self::Post,
            GameEventType::ShareClicked, GameEventType::TitleShared => self::Share,
            GameEventType::RegistrationCtaClicked, GameEventType::SavePromptClicked => self::SignUp,
            GameEventType::EmailCaptured => self::Email,
            GameEventType::StepViewed => self::Duel,
            GameEventType::Replay => self::Replay,
            default => self::Left,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Post => 'Went to a post',
            self::Feed => 'Went to the feed',
            self::Page => 'Went to a page',
            self::NextGame => 'Went to the next game',
            self::Replay => 'Played again',
            self::Share => 'Shared the result',
            self::Duel => 'Took the Duel',
            self::SignUp => 'Began to sign up',
            self::Email => 'Left an email',
            self::Left => 'Left',
        };
    }
}
