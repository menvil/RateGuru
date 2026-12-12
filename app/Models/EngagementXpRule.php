<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a signal's fact is worth in XP (docs/architecture/engagement.md, "XP
 * and levels"): the XP, how many of the member's day give it, whether it is
 * given once in an account's life, and, for a finished game, what else counts.
 *
 * @property int $id
 * @property string $signal
 * @property int $group_id
 * @property int $xp
 * @property int|null $daily_limit
 * @property bool $once
 * @property array<string, int>|null $options
 * @property-read EngagementXpGroup $group
 */
class EngagementXpRule extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['xp' => 'integer', 'daily_limit' => 'integer', 'once' => 'boolean', 'options' => 'array', 'group_id' => 'integer'];
    }

    /** @return BelongsTo<EngagementXpGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(EngagementXpGroup::class, 'group_id');
    }

    /** A number the rule's options give, or the one it falls back on. */
    public function option(string $key, int $default = 0): int
    {
        $value = $this->options[$key] ?? null;

        return is_numeric($value) ? (int) $value : $default;
    }
}
