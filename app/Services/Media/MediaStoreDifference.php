<?php

namespace App\Services\Media;

/** What a store lacks of the files the site's rows name. */
final readonly class MediaStoreDifference
{
    public function __construct(
        /** How many files the rows name. */
        public int $files,
        public int $missing,
        /** There, but of another length than its row says. */
        public int $different,
        /** One of them, to look at. */
        public ?string $first,
    ) {}

    public function isNone(): bool
    {
        return $this->missing === 0 && $this->different === 0;
    }
}
