<?php

namespace App\Models;

use App\Enums\InstallPlatform;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * The installed app opened (docs/architecture/push.md, "Installing the
 * app"): one row a person a day — `u:{user}` or `b:{browser}`, none while
 * the browser doesn't let the site measure — by platform.
 *
 * @property int $id
 * @property CarbonImmutable $day
 * @property string|null $owner_key
 * @property InstallPlatform $platform
 * @property CarbonImmutable $created_at
 */
class AppOpen extends Model
{
    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'day' => 'immutable_date',
            'platform' => InstallPlatform::class,
            'created_at' => 'immutable_datetime',
        ];
    }
}
