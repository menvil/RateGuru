<?php

namespace App\Support\StudioAi;

use RuntimeException;

/**
 * A file given to the sample library could not be cut into pieces: a regular
 * expression gave up on its text (pcre's backtracking or recursion limit). It
 * is refused, never sent whole or half cut.
 */
final class StudioSampleUnreadableException extends RuntimeException {}
