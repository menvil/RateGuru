<?php

namespace App\Models;

use App\Enums\EngagementSignal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One thing a member did, or that happened to them, that Engagement counts
 * (docs/architecture/engagement.md): its signal, when it happened and on which
 * of their own days, what it was about, and the number and details it
 * carries. A guest's fact belongs to their browser until an account signs up
 * or in from it. Written once by RecordEngagementFactAction; never changed by
 * undoing the action it records.
 *
 * @property int $id
 * @property string $owner
 * @property int|null $user_id
 * @property EngagementSignal $signal
 * @property string $subject
 * @property CarbonImmutable $occurred_at
 * @property string $local_day
 * @property int|null $value
 * @property array<string, string>|null $filters
 * @property CarbonImmutable $created_at
 */
class EngagementFact extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'signal' => EngagementSignal::class,
            'occurred_at' => 'immutable_datetime',
            'value' => 'integer',
            'filters' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** The owner key of an account's facts. */
    public static function ownerOfUser(int $userId): string
    {
        return 'u:'.$userId;
    }

    /** The owner key of the facts waiting under a guest's browser, by the hash of its visitor cookie. */
    public static function ownerOfBrowser(string $browserHash): string
    {
        return 'b:'.$browserHash;
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
