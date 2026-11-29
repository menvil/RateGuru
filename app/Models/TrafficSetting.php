<?php

namespace App\Models;

use App\Enums\GeoEdition;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The tracker's own settings, one row: the block rule's general thresholds
 * — a network source may set its own in place of any (BlockRule) — the IP
 * database edition, and the switches that start recording visits — the
 * games' and paid clicks', and the rest of the site's — and sending
 * postbacks.
 *
 * @property int $id
 * @property string $block_min_spend
 * @property int $block_min_clicks
 * @property int $block_roi_below
 * @property int $block_open_below
 * @property int $block_open_below_average
 * @property int $block_open_floor
 * @property int $block_grace_days
 * @property string $block_target_multiple
 * @property int $block_bot_clicks
 * @property int $block_start_clicks
 * @property int $block_start_percent
 * @property GeoEdition $geo_edition
 * @property CarbonImmutable|null $geo_refresh_requested_at
 * @property bool $capture_enabled
 * @property bool $site_capture_enabled
 * @property bool $presence_enabled
 * @property bool $postbacks_enabled
 * @property int|null $updated_by_user_id
 * @property int $lock_version
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class TrafficSetting extends Model
{
    /**
     * Named by the switches it holds: a release that adds one reads a key of
     * its own, never a value cached before it — so nothing cached is ever
     * thrown away, which could throw away what a save had just stored.
     */
    private const string CAPTURE_FLAGS_KEY = 'traffic-capture-switches:capture,site,presence';

    /** Held across a refresh's read of the row and its write, by every process. */
    private const string CAPTURE_FLAGS_LOCK = 'traffic-capture-switches-refresh';

    /** How long a refresh may hold its lock, and wait for another's. */
    private const int CAPTURE_FLAGS_LOCK_SECONDS = 10;

    private const string BLOCK_RULE_RAN_KEY = 'traffic-block-rule-ran-at';

    protected $table = 'traffic_settings';

    /** @var list<string> */
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'block_min_spend' => 'decimal:2',
            'block_min_clicks' => 'integer',
            'block_roi_below' => 'integer',
            'block_open_below' => 'integer',
            'block_open_below_average' => 'integer',
            'block_open_floor' => 'integer',
            'block_grace_days' => 'integer',
            'block_target_multiple' => 'decimal:1',
            'block_bot_clicks' => 'integer',
            'block_start_clicks' => 'integer',
            'block_start_percent' => 'integer',
            'geo_edition' => GeoEdition::class,
            'geo_refresh_requested_at' => 'immutable_datetime',
            'capture_enabled' => 'boolean',
            'site_capture_enabled' => 'boolean',
            'presence_enabled' => 'boolean',
            'postbacks_enabled' => 'boolean',
            'updated_by_user_id' => 'integer',
            'lock_version' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * The city database chosen to place visitors: the networks' database names
     * networks and places no one, so a value that ever named it reads as the
     * default.
     */
    public function cityEdition(): GeoEdition
    {
        $edition = $this->geo_edition ?? GeoEdition::GeoLite2City;

        return $edition->isCity() ? $edition : GeoEdition::GeoLite2City;
    }

    /** The row, or the defaults while nobody has saved one; never written here. */
    public static function current(): self
    {
        return self::query()->find(1) ?? (new self)->forceFill(['id' => 1])->setRawAttributes([
            'id' => 1,
            'block_min_spend' => '2.00',
            'block_min_clicks' => 200,
            'block_roi_below' => -40,
            'block_open_below' => 50,
            'block_open_below_average' => 50,
            'block_open_floor' => 5,
            'block_grace_days' => 3,
            'block_target_multiple' => '2.0',
            'block_bot_clicks' => 100,
            'block_start_clicks' => 1000,
            'block_start_percent' => 60,
            'geo_edition' => GeoEdition::GeoLite2City->value,
            'geo_refresh_requested_at' => null,
            'capture_enabled' => false,
            'site_capture_enabled' => false,
            'presence_enabled' => false,
            'postbacks_enabled' => false,
            'updated_by_user_id' => null,
            'lock_version' => 1,
        ]);
    }

    /**
     * The recording switches, as every page reads them: whether visits are
     * recorded, whether the site's own pages record one too, and whether a
     * landing page measures what its visitor sees and does — each of the
     * last two only ever with the first. One read of the cache, which a save
     * of the row stores afresh; a page that asks costs no query.
     *
     * @return array{capture: bool, site: bool, presence: bool}
     */
    public static function captureFlags(): array
    {
        $cached = Cache::get(self::CAPTURE_FLAGS_KEY);

        if (! is_array($cached) || array_diff(['capture', 'site', 'presence'], array_keys($cached)) !== []) {
            $cached = self::flagsOf(self::current());
            // Kept only where nothing is yet: a save that commits after this read stores its own switches (refreshCaptureFlags()),
            // which this read, older, must never overwrite — or recording would go on once it is switched off. A lifetime makes the
            // store's own add() do it, at once; without one the cache would look, then write.
            Cache::add(self::CAPTURE_FLAGS_KEY, $cached, now()->addYears(10));
        }

        return ['capture' => (bool) $cached['capture'], 'site' => (bool) $cached['site'], 'presence' => (bool) $cached['presence']];
    }

    /**
     * Stores the switches as the row has them now, for every page after: what
     * a save does once it is committed. One refresh at a time, in whatever
     * process: one that read the row before a later save committed would
     * otherwise write after that save's own refresh, and keep recording on
     * once it is switched off.
     */
    public static function refreshCaptureFlags(): void
    {
        Cache::lock(self::CAPTURE_FLAGS_LOCK, self::CAPTURE_FLAGS_LOCK_SECONDS)
            ->block(self::CAPTURE_FLAGS_LOCK_SECONDS, fn () => Cache::forever(self::CAPTURE_FLAGS_KEY, self::flagsOf(self::current())));
    }

    /** @return array{capture: bool, site: bool, presence: bool} */
    private static function flagsOf(self $settings): array
    {
        return [
            'capture' => (bool) $settings->capture_enabled,
            'site' => (bool) $settings->capture_enabled && (bool) $settings->site_capture_enabled,
            'presence' => (bool) $settings->capture_enabled && (bool) $settings->presence_enabled,
        ];
    }

    /**
     * When traffic:block-losers last went over the sources, as a source's
     * Blocking pane shows it. Kept in the cache, not on this row: the row is
     * saved under its lock_version, and a write every five minutes would
     * make an administrator's save of the block rule stale; a cleared cache
     * only shows no run until the next one, within five minutes.
     */
    public static function blockRuleRanAt(): ?CarbonImmutable
    {
        $at = Cache::get(self::BLOCK_RULE_RAN_KEY);

        return is_string($at) && $at !== '' ? CarbonImmutable::parse($at) : null;
    }

    public static function recordBlockRuleRun(CarbonInterface $at): void
    {
        Cache::forever(self::BLOCK_RULE_RAN_KEY, $at->toIso8601String());
    }

    protected static function booted(): void
    {
        // Whoever saves the row — the Tracking card, a seeder — the switches are stored afresh once it is committed.
        static::saved(fn () => DB::afterCommit(fn () => self::refreshCaptureFlags()));
    }
}
