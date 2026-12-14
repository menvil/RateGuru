<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * What an iPhone's Home Screen app takes over from Safari on its first start
 * (docs/architecture/push.md, "Installing the app"): the browser's visitor
 * token and its cookie choices, encrypted, under a code kept only as its
 * hash, for 30 minutes and once.
 *
 * @property int $id
 * @property string $code_hash
 * @property string $device phone, or tablet (an iPad, or a Mac)
 * @property string|null $browser_hash the SHA-256 of the visitor token it carries
 * @property array{visitor: string|null, measurement: string|null, notice: string|null, locale: string|null} $payload
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $used_at
 * @property CarbonImmutable $created_at
 */
class AppHandover extends Model
{
    public const int MINUTES = 30;

    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $guarded = ['id'];

    /** @var list<string> */
    protected $hidden = ['payload'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'payload' => 'encrypted:array',
            'expires_at' => 'immutable_datetime',
            'used_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }
}
