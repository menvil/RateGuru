<?php

namespace App\Models;

use App\Enums\PushAskMoment;
use App\Enums\PushAskStep;
use App\Enums\PushBrowser;
use App\Enums\PushOffer;
use App\Enums\PushPlatform;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * One step of one time the site asked a person to turn notifications on
 * (docs/architecture/push.md, "Asking"), by moment and device; nothing
 * about who.
 *
 * @property int $id
 * @property CarbonImmutable $occurred_at
 * @property PushOffer $offer to turn notifications on, or to install
 * @property PushAskMoment $moment
 * @property PushAskStep $step
 * @property PushPlatform $platform
 * @property PushBrowser $browser
 */
class PushAsk extends Model
{
    protected $table = 'push_asks';

    /** @var list<string> */
    protected $guarded = ['id'];

    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'occurred_at' => 'immutable_datetime',
            'offer' => PushOffer::class,
            'moment' => PushAskMoment::class,
            'step' => PushAskStep::class,
            'platform' => PushPlatform::class,
            'browser' => PushBrowser::class,
        ];
    }
}
