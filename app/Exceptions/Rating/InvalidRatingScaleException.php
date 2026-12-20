<?php

namespace App\Exceptions\Rating;

use DomainException;

/** A regional scale refused as asked: the message says why, in words the admin can act on. */
final class InvalidRatingScaleException extends DomainException {}
