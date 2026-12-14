<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Medals grouped for a profile's showcase (engagement_collections): Welcome,
 * Loyalty, Activity and the like, in their order.
 *
 * @property int $id
 * @property string $key
 * @property string $name
 * @property array<string, string>|null $name_translations
 * @property int $position
 */
class EngagementCollection extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['name_translations' => 'array', 'position' => 'integer'];
    }

    /** @return HasMany<EngagementMedal, $this> */
    public function medals(): HasMany
    {
        return $this->hasMany(EngagementMedal::class, 'collection_id');
    }
}
