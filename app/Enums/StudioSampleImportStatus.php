<?php

namespace App\Enums;

/**
 * Where one file — or one pasted text — given to the sample library stands.
 * Queued until a worker reads its first piece, Reading while its pieces are
 * read, then Review once the last one is: its samples wait, pending, for the
 * administrator. Saved keeps the samples ticked; Discarded keeps none.
 * Failed is a piece that could not be read: the import keeps nothing and says
 * why, and the file is uploaded again.
 */
enum StudioSampleImportStatus: string
{
    case Queued = 'queued';
    case Reading = 'reading';
    case Review = 'review';
    case Saved = 'saved';
    case Discarded = 'discarded';
    case Failed = 'failed';

    /** Whether its pieces are still to be read, one way or the other. */
    public function isInProgress(): bool
    {
        return $this === self::Queued || $this === self::Reading;
    }

    /** Whether the administrator has decided it: saved or discarded. */
    public function isDecided(): bool
    {
        return $this === self::Saved || $this === self::Discarded;
    }

    public function label(): string
    {
        return match ($this) {
            self::Queued => 'Queued',
            self::Reading => 'Reading',
            self::Review => 'Ready to review',
            self::Saved => 'Saved',
            self::Discarded => 'Discarded',
            self::Failed => 'Failed',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $status): string => $status->value, self::cases());
    }
}
