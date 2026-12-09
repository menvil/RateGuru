<?php

namespace App\Filament\Support;

use App\Filament\Resources\Personas\PersonaResource;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\UserResource;
use App\Queries\Personas\PersonasQuery;
use App\Queries\Users\ModerationUsersQuery;

/**
 * The tab strip (NAV-03) over the Users area: the members' tabs — All,
 * Active, Limited, Banned, Shadowbanned, Deleted, Trusted, each with its
 * count — then Personas, with theirs, for whoever may manage them
 * (`manage-personas`). Users (ListUsers) and Personas (ListPersonas) draw the
 * same strip, so the two read as one area: on Users a member's tab switches
 * the list in place and Personas leads to its page; on Personas the members'
 * tabs lead back to Users.
 *
 * Members are counted without the Personas (ModerationUsersQuery), so no
 * account is counted twice.
 */
final class UsersAreaTabs
{
    /** The id of the Personas tab, after the members' tabs (ListUsers::TABS). */
    public const PERSONAS = 'personas';

    public function __construct(
        private readonly ModerationUsersQuery $members,
        private readonly PersonasQuery $personas,
    ) {}

    /**
     * @param  string  $active  the tab open: one of ListUsers::TABS, or PERSONAS
     * @param  array<string, int>|null  $counts  the members' counts by tab, when the page has read them already
     * @param  int|null  $personas  how many Personas there are, when the page has read it already
     * @return list<array{id: string, label: string, count: string, href: string, attributes?: array<string, string>}>
     */
    public function items(string $active, ?array $counts = null, ?int $personas = null): array
    {
        $counts ??= $this->members->counts();
        $inPlace = $active !== self::PERSONAS;
        $items = [];

        foreach (ListUsers::TABS as $id => $label) {
            $items[] = [
                'id' => $id,
                'label' => $label,
                'count' => number_format($counts[$id] ?? 0),
                'href' => UserResource::getUrl('index', $id === 'all' ? [] : ['status' => $id]),
                ...($inPlace ? ['attributes' => ['wire:click.prevent' => "\$set('status', '{$id}')"]] : []),
            ];
        }

        if (PersonaResource::canAccess()) {
            $items[] = [
                'id' => self::PERSONAS,
                'label' => 'Personas',
                'count' => number_format($personas ?? $this->personas->count()),
                'href' => PersonaResource::getUrl('index'),
            ];
        }

        return $items;
    }
}
