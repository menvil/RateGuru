<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Signals whose XP a member's day is capped together (engagement_xp_groups):
 * the site's actions, uncapped, and games and duels, capped.
 *
 * @property int $id
 * @property string $key
 * @property int|null $daily_cap
 */
class EngagementXpGroup extends Model
{
    /** The site's actions: each rule limited by itself, the group not capped. */
    public const string ACTIONS = 'actions';

    /** Games and duels, capped together. */
    public const string GAMES = 'games';

    /** Medals' XP, each the medal's own: never capped, nor counted against the day's actions. */
    public const string MEDALS = 'medals';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['daily_cap' => 'integer'];
    }
}
