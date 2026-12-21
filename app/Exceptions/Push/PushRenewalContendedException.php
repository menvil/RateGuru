<?php

namespace App\Exceptions\Push;

use RuntimeException;

/**
 * A renewal that found its rows changing under it every time it tried
 * (docs/architecture/push.md, "Service worker"): nothing was written, and
 * the worker is told to try again later rather than to forget it.
 */
final class PushRenewalContendedException extends RuntimeException {}
