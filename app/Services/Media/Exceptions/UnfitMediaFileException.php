<?php

namespace App\Services\Media\Exceptions;

use RuntimeException;

/** What keeps one media file from being copied, whatever the store it comes from and the one it goes to (MediaStoreCopier). */
final class UnfitMediaFileException extends RuntimeException {}
