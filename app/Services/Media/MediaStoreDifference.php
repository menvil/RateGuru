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
        /** Files no row names: of what was hidden, erased or purged since they were copied. */
        public int $extra,
        /** One of them, to look at. */
        public ?string $first,
        /**
         * The first of the missing ones.
         *
         * @var list<MediaLocation>
         */
        public array $lacking = [],
    ) {}

    public function isNone(): bool
    {
        return $this->missing === 0 && $this->different === 0;
    }
}
