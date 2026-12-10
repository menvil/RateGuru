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
    /** The tone each status is drawn in (STS-01), decided here and nowhere else on the screen. */
    private const array TONES = [
        'recorded' => 'success',
        'not_yet_recorded' => 'neutral',
        'with_friend_duels' => 'outline',
        'with_referrals' => 'outline',
    ];

    /**
     * @return array{
     *     rows: list<array{key: string, label: string, description: string, group: string, groupLabel: string, counts: string, filters: string, guests: bool, status: string, statusTone: string, search: string}>,
     *     groups: list<array{value: string, label: string, trigger?: string, liveCount?: string}>,
     *     stats: array{recorded: int, waiting: int}
     * }
     */
    public function build(): array
    {
        $rows = array_map(fn (EngagementSignal $signal): array => [
            'key' => $signal->value,
            'label' => $signal->label(),
            'description' => $signal->description(),
            'group' => $signal->group()->value,
            'groupLabel' => $signal->group()->label(),
            'counts' => implode(', ', array_map(fn (EngagementCount $count): string => $count->label(), $signal->counts())),
            'filters' => implode(', ', array_map(fn (EngagementFilter $filter): string => $filter->label(), $signal->filters())),
            'guests' => $signal->guestsToo(),
            'status' => $signal->status()->label(),
            'statusTone' => self::TONES[$signal->status()->value],
            'search' => mb_strtolower($signal->label().' '.$signal->value.' '.$signal->description()),
        ], EngagementSignal::cases());

        $groups = [['value' => '', 'label' => 'All groups', 'trigger' => 'All']];

        foreach (EngagementSignalGroup::cases() as $group) {
            $groups[] = ['value' => $group->value, 'label' => $group->label()];
        }

        $recorded = count(array_filter(EngagementSignal::cases(), fn (EngagementSignal $signal): bool => $signal->status() === EngagementSignalStatus::Recorded));

        return [
            'rows' => $rows,
            'groups' => $groups,
            'stats' => ['recorded' => $recorded, 'waiting' => count($rows) - $recorded],
        ];
    }

    /** A group named in the address, read as one the page offers: anything else is all of them. */
    public static function group(mixed $value): string
    {
        return is_string($value) && EngagementSignalGroup::tryFrom($value) !== null ? $value : '';
    }
}
