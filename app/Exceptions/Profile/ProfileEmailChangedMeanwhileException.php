<?php

namespace App\Exceptions\Profile;

use RuntimeException;

/**
 * The account's email address changed — in another tab or session — after
 * the form being saved was drawn. Saving the form as it was would put the
 * old address back without the proof a change of address asks for, so
 * nothing is saved and the person reloads.
 */
class ProfileEmailChangedMeanwhileException extends RuntimeException
{
    public static function sinceTheFormWasDrawn(): self
    {
        return new self('The account email address changed after the form was drawn.');
    }
}
