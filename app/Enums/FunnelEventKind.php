<?php

namespace App\Enums;

/** What a line of a funnel's history is about. */
enum FunnelEventKind: string
{
    case Created = 'created';
    case Changed = 'changed';
    case Archived = 'archived';
    case Restored = 'restored';
    case Deleted = 'deleted';

    public function label(): string
    {
        return match ($this) {
            self::Created => 'Created',
            self::Changed => 'Changed',
            self::Archived => 'Archived',
            self::Restored => 'Restored',
            self::Deleted => 'Deleted',
        };
    }
}
