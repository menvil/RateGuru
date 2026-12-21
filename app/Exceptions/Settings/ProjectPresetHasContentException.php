<?php

namespace App\Exceptions\Settings;

use RuntimeException;

class ProjectPresetHasContentException extends RuntimeException
{
    public static function make(): self
    {
        return new self('Project content already exists. Use --force only after reviewing the destructive preset changes.');
    }

    /** A question the preset gives answers anew has a regional scale someone answered in: those answers would read as the preset's. */
    public static function becauseOfRegionalAnswers(string $groupKey, string $scaleName): self
    {
        return new self("Rating group [{$groupKey}] has answers in its regional scale “{$scaleName}”, which the preset's answers would change the meaning of. Apply the preset to a project without them.");
    }
}
