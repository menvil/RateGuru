<?php

namespace App\Exceptions\Analytics;

use DomainException;

/** A funnel that can't be counted: too few or too many steps, or a step that says too little. Its message is for the administrator. */
final class InvalidFunnelException extends DomainException
{
    /** @param  int|null  $step  which step it is about, the first one 0; none for the funnel as a whole */
    public function __construct(string $message, public readonly ?int $step = null)
    {
        parent::__construct($message);
    }
}
