<?php

namespace App\Exceptions\Engagement;

use RuntimeException;

/**
 * A medal's history could not be asked for: the cache did not keep its run. What was saved stays saved; the members
 * whose history already earns it get it once the medal is saved again.
 */
final class MedalHistoryNotAskedException extends RuntimeException
{
    public static function forMedal(int $medalId): self
    {
        return new self("The history of medal {$medalId} was not asked for: the cache did not keep its run.");
    }
}
