<?php

namespace App\Models;

use App\Enums\PushMode;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Web push's own settings, one row (docs/architecture/push.md): who it
 * reaches and the site's VAPID key pair. The private key is encrypted with
 * the application key and hidden from every array and JSON form of the
 * row; only the sender reads it.
 *
 * @property int $id
 * @property PushMode $mode
 * @property string|null $vapid_public_key the raw public point, URL-safe Base64
 * @property string|null $vapid_private_key the private key, PEM
 * @property CarbonImmutable|null $vapid_created_at
 * @property int|null $updated_by_user_id
 * @property int $lock_version
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class PushSetting extends Model
{
    protected $table = 'push_settings';

    /** @var list<string> */
    protected $guarded = ['id'];

    /** @var list<string> */
    protected $hidden = ['vapid_private_key'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'mode' => PushMode::class,
            'vapid_private_key' => 'encrypted',
            'vapid_created_at' => 'immutable_datetime',
            'updated_by_user_id' => 'integer',
            'lock_version' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** Where every page reads whom notifications are offered to, without a query; a save stores it afresh. */
    private const string OFFER_KEY = 'push-settings-offer';

    /**
     * Whether the site offers notifications to this person — a link to the
     * Notifications page, an ask — read from the cache, so a page that asks
     * costs no query: everyone in the On mode, administrators in the Test
     * mode, nobody without keys.
     */
    public static function offeredTo(?User $user): bool
    {
        // Five minutes at most: a read that raced a save can only keep an old offer that long.
        $offer = Cache::remember(self::OFFER_KEY, now()->addMinutes(5), function (): array {
            $settings = self::current();

            return ['mode' => $settings->mode->value, 'keys' => $settings->hasKeys()];
        });

        return $offer['keys'] && match ($offer['mode']) {
            PushMode::On->value => true,
            PushMode::Test->value => $user?->can('manage-push-notifications') ?? false,
            default => false,
        };
    }

    protected static function booted(): void
    {
        // Whoever saves the row, every page reads the new offer once it is committed.
        static::saved(fn () => DB::afterCommit(fn () => Cache::forget(self::OFFER_KEY)));
    }

    /** The row, or the defaults — off, no keys — while nobody has saved one; never written here. */
    public static function current(): self
    {
        return self::query()->find(1) ?? (new self)->forceFill(['id' => 1])->setRawAttributes([
            'id' => 1,
            'mode' => PushMode::Off->value,
            'vapid_public_key' => null,
            'vapid_private_key' => null,
            'vapid_created_at' => null,
            'updated_by_user_id' => null,
            'lock_version' => 1,
        ]);
    }

    /**
     * The private key, or null when there is none or it can't be read — the
     * database was restored without the application key it was encrypted
     * with, and only new keys help.
     */
    public function readablePrivateKey(): ?string
    {
        if (! $this->hasKeys()) {
            return null;
        }

        try {
            // What the encrypted cast does, said here so the failure is the one this asks about.
            $key = Crypt::decryptString((string) $this->getAttributes()['vapid_private_key']);
        } catch (DecryptException) {
            return null;
        }

        return $key !== '' ? $key : null;
    }

    public function hasKeys(): bool
    {
        return is_string($this->vapid_public_key) && $this->vapid_public_key !== ''
            && is_string($this->getRawOriginal('vapid_private_key')) && $this->getRawOriginal('vapid_private_key') !== '';
    }
}
