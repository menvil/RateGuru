<?php

namespace App\Models;

use App\Enums\PushBrowser;
use App\Enums\PushGoneReason;
use App\Enums\PushKind;
use App\Enums\PushPlatform;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\PushSubscriptionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One browser's — or installed app's — permission to be sent pushes
 * (docs/architecture/push.md). Its address at the push service carries the
 * token that reaches the device, so it is encrypted and found by its hash;
 * the auth secret is encrypted too. Neither ever reaches a log, an array or
 * JSON form of the row.
 *
 * @property int $id
 * @property string $endpoint
 * @property string $endpoint_hash
 * @property string $p256dh the browser's public key, URL-safe Base64 of the raw point
 * @property string $auth the subscription's auth secret, URL-safe Base64
 * @property int|null $user_id
 * @property string|null $visitor_hash the browser's, only while it lets the site measure
 * @property string $locale
 * @property string $timezone
 * @property PushPlatform $platform
 * @property PushBrowser $browser
 * @property bool $installed_app
 * @property list<string>|null $kinds_off the PushKind values its person turned off
 * @property CarbonImmutable|null $paused_until
 * @property int $unopened_in_row
 * @property CarbonImmutable $last_seen_at
 * @property CarbonImmutable|null $last_sent_at
 * @property CarbonImmutable|null $gone_at
 * @property PushGoneReason|null $gone_reason
 * @property CarbonImmutable|null $choices_set_at when its person last chose here, all on included
 * @property CarbonImmutable|null $replaced_at when it was replaced: pushes sent to it before then are its replacement's to open
 * @property int|null $replaced_by_id the subscription that took its place, when its browser renewed it to one the page had already subscribed
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class PushSubscription extends Model
{
    /** @use HasFactory<PushSubscriptionFactory> */
    use HasFactory;

    protected $table = 'push_subscriptions';

    /** @var list<string> */
    protected $guarded = ['id'];

    /** @var list<string> */
    protected $hidden = ['endpoint', 'auth'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'endpoint' => 'encrypted',
            'auth' => 'encrypted',
            'user_id' => 'integer',
            'platform' => PushPlatform::class,
            'browser' => PushBrowser::class,
            'installed_app' => 'boolean',
            'kinds_off' => 'array',
            'paused_until' => 'immutable_datetime',
            'choices_set_at' => 'immutable_datetime',
            'replaced_at' => 'immutable_datetime',
            'unopened_in_row' => 'integer',
            'last_seen_at' => 'immutable_datetime',
            'last_sent_at' => 'immutable_datetime',
            'gone_at' => 'immutable_datetime',
            'gone_reason' => PushGoneReason::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** How a subscription's address is found: its hash, since the address itself is stored encrypted. */
    public static function hashOf(string $endpoint): string
    {
        return hash('sha256', $endpoint);
    }

    /** Whether its person wants this kind of push: not turned off, and not resting. */
    public function wants(PushKind $kind, CarbonInterface $now): bool
    {
        return ! in_array($kind->value, $this->kinds_off ?? [], true)
            && ($this->paused_until === null || $this->paused_until->lessThanOrEqualTo($now));
    }

    /**
     * The subscription a browser's address and auth secret name, still sent to:
     * knowing the address alone finds nothing.
     */
    public static function identified(string $endpoint, string $auth): ?self
    {
        $subscription = self::query()->active()->where('endpoint_hash', self::hashOf($endpoint))->first();

        return $subscription !== null && hash_equals($subscription->auth, $auth) ? $subscription : null;
    }

    /**
     * A subscription its browser can still renew (docs/architecture/push.md,
     * "Service worker"): an active one, or one ended only because its push
     * service said the old address was gone — the renewal the worker was
     * still telling. Never one its person turned off or one made with keys
     * since replaced.
     *
     * @param  Builder<self>  $query
     */
    public function scopeRenewable(Builder $query): void
    {
        $query->where(fn (Builder $renewable) => $renewable->whereNull('gone_at')->orWhere('gone_reason', PushGoneReason::Service));
    }

    /** @param  Builder<self>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('gone_at');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<PushDelivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(PushDelivery::class, 'subscription_id');
    }
}
