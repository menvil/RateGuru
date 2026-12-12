<?php

namespace App\Support\Engagement;

use InvalidArgumentException;

/**
 * What a fact is about (`engagement_facts.subject`): the post voted on, the
 * game played, the round answered. A person has one fact of a signal for one
 * subject, so recording the same thing again — a vote taken back and cast
 * again — makes no second fact. A fact a person has once, such as signing
 * up, is about nothing in particular.
 */
final readonly class EngagementSubject
{
    /** Stands for the day until the fact is written; no part of a real subject can hold an @. */
    private const string THE_DAY = '@day';

    private function __construct(public string $key) {}

    /** For a fact a person has once: signing up, confirming their address. */
    public static function once(): self
    {
        return new self('');
    }

    /**
     * A thing of a kind and its id, and any parts inside it: `of('attempt', 7, 'round', 3)`.
     *
     * @param  string|int  ...$parts  kinds and ids in turn, each a short word or a number
     */
    public static function of(string|int ...$parts): self
    {
        if ($parts === [] || count($parts) % 2 !== 0) {
            throw new InvalidArgumentException('A subject is kinds and ids in pairs.');
        }

        foreach ($parts as $part) {
            if (preg_match('/\A[a-z0-9_-]{1,40}\z/', (string) $part) !== 1) {
                throw new InvalidArgumentException("A subject's parts are short lowercase words and numbers; [{$part}] is not.");
            }
        }

        $key = implode(':', array_map(strval(...), $parts));

        if (strlen($key) > 120) {
            throw new InvalidArgumentException('A subject is at most 120 characters.');
        }

        return new self($key);
    }

    public static function post(int $id): self
    {
        return self::of('post', $id);
    }

    public static function comment(int $id): self
    {
        return self::of('comment', $id);
    }

    public static function user(int $id): self
    {
        return self::of('user', $id);
    }

    /** A day, for a fact a person has once a day of their own: `day:2026-12-10`. */
    public static function day(string $localDay): self
    {
        return self::of('day', $localDay);
    }

    /**
     * The person's day the fact falls on, worked out where it is written — from the account as it is then, its zone
     * included — so the day it is about and the day it is dated on are always the same one.
     */
    public static function theDay(): self
    {
        return new self(self::THE_DAY);
    }

    public function isTheDay(): bool
    {
        return $this->key === self::THE_DAY;
    }
}
