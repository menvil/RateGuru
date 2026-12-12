<?php

namespace App\Models;

use App\Enums\PushDeliveryStatus;
use App\Enums\PushKind;
use Carbon\CarbonImmutable;
use Database\Factories\PushDeliveryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One push in the outbox (docs/architecture/push.md): its text rendered in
 * the subscription's language when it was queued, sent by push:send, and
 * when the device showed it and its person opened it.
 *
 * @property int $id
 * @property int $subscription_id
 * @property string|null $person_key u:{user}, b:{browser} or s:{subscription}: whom a daily push was for
 * @property string|null $local_day that person's own date, Y-m-d
 * @property string|null $subject what a duel push was about: new_duel:{campaign}, rematch:{attempt}:{rung}
 * @property PushKind $kind
 * @property string $title
 * @property string $body
 * @property string $url the site's own path the push opens
 * @property string $locale
 * @property PushDeliveryStatus $status
 * @property int $attempts
 * @property CarbonImmutable $due_at
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $claimed_at
 * @property CarbonImmutable|null $sent_at
 * @property int|null $http_status
 * @property CarbonImmutable|null $shown_at
 * @property CarbonImmutable|null $opened_at
 * @property int|null $sent_by_user_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class PushDelivery extends Model
{
    /** @use HasFactory<PushDeliveryFactory> */
    use HasFactory;

    protected $table = 'push_deliveries';

    /** @var list<string> */
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'subscription_id' => 'integer',
            'kind' => PushKind::class,
            'status' => PushDeliveryStatus::class,
            'attempts' => 'integer',
            'due_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'claimed_at' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
            'http_status' => 'integer',
            'shown_at' => 'immutable_datetime',
            'opened_at' => 'immutable_datetime',
            'sent_by_user_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<PushSubscription, $this> */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(PushSubscription::class, 'subscription_id');
    }
}
