<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One of Engagement's settings that is a value of its own (engagement_settings):
 * the streaks' rules, by key.
 *
 * @property string $key
 * @property array<string, mixed> $value
 */
class EngagementSetting extends Model
{
    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['value' => 'array'];
    }
}
