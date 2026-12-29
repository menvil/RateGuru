<?php

namespace App\Support\Analytics\Funnels;

/**
 * Which people are of a crowd (FunnelCrowd), the latest first: of each, the
 * moment their attempt began with and when they did the last step, twelve
 * bytes, so a list of a hundred thousand is kept whole (toArray()) and any
 * page of it opened without counting the funnel again. Pure.
 */
final readonly class FunnelCrowdList
{
    public const int PAGE = 50;

    private const int BYTES = 12;

    /** @param  bool  $more  whether there are more than it holds */
    private function __construct(private string $people, public bool $more) {}

    /**
     * @param  iterable<array{0: int, 1: int}>  $people  the latest first
     * @param  int  $most  the most it holds
     */
    public static function of(iterable $people, int $most): self
    {
        $packed = '';
        $count = 0;

        foreach ($people as [$id, $last]) {
            if (++$count > $most) {
                return new self($packed, true);
            }

            $packed .= pack('JN', $id, $last);
        }

        return new self($packed, false);
    }

    /** @param  array{people: string, more: bool}  $kept */
    public static function fromArray(array $kept): self
    {
        return new self((string) base64_decode($kept['people'], true), $kept['more']);
    }

    /** @return array{people: string, more: bool} text alone, as any store keeps it */
    public function toArray(): array
    {
        return ['people' => base64_encode($this->people), 'more' => $this->more];
    }

    public function count(): int
    {
        return intdiv(strlen($this->people), self::BYTES);
    }

    public function pages(): int
    {
        return max(1, (int) ceil($this->count() / self::PAGE));
    }

    /**
     * @param  int  $page  from 1; one past the last is the last
     * @return list<array{0: int, 1: int}>
     */
    public function page(int $page): array
    {
        $from = (max(1, min($page, $this->pages())) - 1) * self::PAGE * self::BYTES;
        $people = [];

        foreach (array_filter(str_split(substr($this->people, $from, self::PAGE * self::BYTES), self::BYTES)) as $person) {
            /** @var array{id: int, last: int} $read */
            $read = unpack('Jid/Nlast', $person);
            $people[] = [$read['id'], $read['last']];
        }

        return $people;
    }
}
