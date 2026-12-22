<?php

namespace App\Support\Games;

/**
 * What a live game loses with posts that leave the site: the versions in
 * traffic that show one, which stop being given to players as a whole, and
 * where in them the posts are.
 */
final readonly class GameLosingPosts
{
    /**
     * @param  list<string>  $versions  the versions that stop, as "V2"
     * @param  list<int>  $pairs  the rounds that show one of the posts, counted from 1; none when only a Duel does
     * @param  bool  $stops  no version in traffic is left, so the game itself stops
     */
    public function __construct(
        public int $gameId,
        public string $title,
        public array $versions,
        public array $pairs,
        public bool $stops,
    ) {}

    /** Where the posts are, as "pair 5", "pairs 2 and 5" or "its Duel". */
    public function place(): string
    {
        return match (count($this->pairs)) {
            0 => 'its Duel',
            1 => 'pair '.$this->pairs[0],
            default => 'pairs '.implode(', ', array_slice($this->pairs, 0, -1)).' and '.$this->pairs[count($this->pairs) - 1],
        };
    }
}
