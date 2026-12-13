<?php

namespace App\Filament\Support;

use App\Enums\EngagementCount;
use App\Enums\EngagementFilter;
use App\Enums\EngagementSignal;
use App\Enums\EngagementSignalGroup;
use App\Enums\EngagementSignalStatus;

/**
 * What Engagement → Signals shows (docs/admin/engagement.md): every signal
 * EngagementSignal lists, in its order, with what one fact of it is, how a
 * condition may count it, the details it carries, whether a guest can have
 * it and whether the site records it yet. Read from code alone: nothing here
 * asks the database.
 */
final class EngagementSignalsReference
{
    /**
     * @return array{
     *     rows: list<array{key: string, label: string, description: string, group: string, groupLabel: string, counts: string, filters: string, guests: bool, status: string, statusTone: string, search: string}>,
     *     groups: list<array{value: string, label: string, trigger?: string, liveCount?: string}>,
     *     stats: array{recorded: int, waiting: int}
     * }
     */
    public function build(): array
    {
        $rows = [];
        $recorded = 0;
        $waiting = 0;

        foreach (EngagementSignal::cases() as $signal) {
            $status = $signal->status();
            $group = $signal->group();
            $recorded += $status->isRecorded() ? 1 : 0;
            $waiting += $status === EngagementSignalStatus::NotYetRecorded ? 1 : 0;

            $rows[] = [
                'key' => $signal->value,
                'label' => $signal->label(),
                'description' => $signal->description(),
                'group' => $group->value,
                'groupLabel' => $group->label(),
                'counts' => implode(', ', array_map(fn (EngagementCount $count): string => $count->label(), $signal->counts())),
                'filters' => implode(', ', array_map(fn (EngagementFilter $filter): string => $filter->label(), $signal->filters())),
                'guests' => $signal->guestsToo(),
                'status' => $status->label(),
                'statusTone' => self::tone($status),
                'search' => self::searchable($signal->label().' '.$signal->value.' '.$signal->description().' '.$group->label()),
            ];
        }

        $groups = [['value' => '', 'label' => 'All groups', 'trigger' => 'All']];

        foreach (EngagementSignalGroup::cases() as $group) {
            $groups[] = ['value' => $group->value, 'label' => $group->label()];
        }

        return [
            'rows' => $rows,
            'groups' => $groups,
            'stats' => ['recorded' => $recorded, 'waiting' => $waiting],
        ];
    }

    /** The tone each status is drawn in (STS-01), decided here and nowhere else on the screen. */
    public static function tone(EngagementSignalStatus $status): string
    {
        return match ($status) {
            EngagementSignalStatus::Recorded => 'success',
            EngagementSignalStatus::NotYetRecorded => 'neutral',
            EngagementSignalStatus::WithFriendDuels, EngagementSignalStatus::WithReferrals => 'outline',
        };
    }

    /**
     * Text as the search compares it: lower case, a typographic apostrophe read as the one a keyboard types. The page's
     * script reads what is typed the same way.
     */
    public static function searchable(string $text): string
    {
        return str_replace('’', "'", mb_strtolower($text));
    }

    /** The search the address names, as the page reads it. */
    public static function query(mixed $value): string
    {
        return is_string($value) ? mb_substr(trim($value), 0, 100) : '';
    }

    /** A group named in the address, read as one the page offers: anything else is all of them. */
    public static function group(mixed $value): string
    {
        return is_string($value) && EngagementSignalGroup::tryFrom($value) !== null ? $value : '';
    }
}
