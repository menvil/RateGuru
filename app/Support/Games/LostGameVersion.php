<?php

namespace App\Support\Games;

/**
 * A published version players are not given any more, a post it shows having
 * left the site — or about to — and where in it the post is.
 */
final readonly class LostGameVersion
{
    /**
     * @param  string  $label  as "V2"
     * @param  int  $contentSetId  the set its rounds were published from
     * @param  list<int>  $pairs  its rounds that show the post, counted from 1
     * @param  int|null  $duelSetId  the first of its Duel's sets that shows it
     */
    public function __construct(
        public string $label,
        public int $contentSetId,
        public array $pairs,
        public ?int $duelSetId = null,
    ) {}

    /** Where the post is, as "pair 5", "pairs 2 and 5" or "pair 5 and its Duel". */
    public function place(): string
    {
        $places = [
            ...($this->pairs === [] ? [] : [(count($this->pairs) === 1 ? 'pair ' : 'pairs ').self::listed($this->pairs)]),
            ...($this->duelSetId === null ? [] : ['its Duel']),
        ];

        return implode(' and ', $places);
    }

    /** The content set where it is replaced. */
    public function setId(): int
    {
        return $this->pairs === [] && $this->duelSetId !== null ? $this->duelSetId : $this->contentSetId;
    }

    /** @param  list<int|string>  $items */
    public static function listed(array $items): string
    {
        return count($items) < 2 ? (string) ($items[0] ?? '') : implode(', ', array_slice($items, 0, -1)).' and '.$items[count($items) - 1];
    }
}
