<?php

namespace App\Support\Analytics\Funnels;

use App\Enums\TrafficDevice;
use App\Enums\TrafficSourceType;
use App\Exceptions\Analytics\InvalidFunnelException;
use App\Models\TrafficSource;
use App\Support\Analytics\AnalyticsSource;
use App\Support\Analytics\CampaignKey;
use App\Support\Analytics\LandingRoute;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Who enters a funnel, by the visit its first step was counted with: paid or
 * unpaid traffic, one source, one campaign, a device, a country, where the
 * session landed, and whether the browser was new. What comes after is
 * counted whatever visit it was done on. As it is saved (toArray(),
 * fromArray()) and as a narrowing of Analytics' own rows (narrow()).
 *
 * Traffic sources narrows paid traffic further, to the clicks of ad networks
 * or those of banners and links: a type of source (TrafficSourceType) as the
 * traffic, which no saved funnel has.
 */
final readonly class FunnelAudience
{
    public const string PAID = 'paid';

    public const string UNPAID = 'unpaid';

    /** @var list<string> where a session can have landed */
    public const array LANDINGS = ['feed', 'post', 'game', 'other'];

    /** The home feed, as a landing is kept (LandingRoute) — the page the registration funnel calls so too. */
    private const string FEED = 'feed';

    private const string POST = 'posts.show';

    public function __construct(
        public ?string $traffic = null,
        public ?string $source = null,
        public ?string $campaign = null,
        public ?TrafficDevice $device = null,
        public ?string $country = null,
        public ?string $landing = null,
        public ?int $landingId = null,
        public bool $newOnly = false,
    ) {}

    /**
     * @param  array<array-key, mixed>  $saved
     *
     * @throws InvalidFunnelException
     */
    public static function fromArray(array $saved): self
    {
        $text = function (string $name, string $pattern) use ($saved): ?string {
            $value = $saved[$name] ?? null;

            if ($value === null || $value === '') {
                return null;
            }

            return is_string($value) && preg_match($pattern, $value) === 1 ? $value : throw new InvalidFunnelException('Who enters is narrowed to something it can’t be.');
        };
        $device = $text('device', '/^[a-z]{1,8}$/D');
        $landing = $text('landing', '/^(feed|post|game|other)$/D');
        // A form hands numbers and switches over as text.
        $landingId = is_int($saved['landing_id'] ?? null) ? (string) $saved['landing_id'] : $saved['landing_id'] ?? '';
        $newOnly = $saved['new_only'] ?? false;

        if (($device !== null && TrafficDevice::tryFrom($device) === null)
            || ($landingId !== '' && (! is_string($landingId) || preg_match('/^[1-9][0-9]{0,17}$/D', $landingId) !== 1 || ! in_array($landing, ['post', 'game'], true)))
            || ! in_array($newOnly, [true, 1, '1', false, 0, '0', ''], true)) {
            throw new InvalidFunnelException('Who enters is narrowed to something it can’t be.');
        }

        return new self(
            traffic: $text('traffic', '/^(paid|unpaid)$/D'),
            source: $text('source', '/^.{1,140}$/us'),
            campaign: $text('campaign', '/^.{1,140}$/us'),
            device: $device === null ? null : TrafficDevice::from($device),
            country: $text('country', '/^[A-Z]{2}$/D'),
            landing: $landing,
            landingId: $landingId === '' ? null : (int) $landingId,
            newOnly: (bool) $newOnly,
        );
    }

    /** @return array<string, int|string|bool> what it is narrowed to, by name, nothing of everyone */
    public function toArray(): array
    {
        return array_filter([
            'traffic' => $this->traffic,
            'source' => $this->source,
            'campaign' => $this->campaign,
            'device' => $this->device?->value,
            'country' => $this->country,
            'landing' => $this->landing,
            'landing_id' => $this->landingId,
            'new_only' => $this->newOnly,
        ], fn (mixed $value): bool => $value !== null && $value !== false);
    }

    public function isEveryone(): bool
    {
        return $this->toArray() === [];
    }

    /** Whether everyone who enters came by a paid click, so what they cost is known. */
    public function isPaid(): bool
    {
        return $this->traffic === null
            ? ($this->source !== null && AnalyticsSource::paidSourceId($this->source) !== null)
                || ($this->campaign !== null && CampaignKey::paidCampaignId($this->campaign) !== null)
            : $this->traffic !== self::UNPAID;
    }

    /** The same people, of paid or unpaid traffic alone, or of both. */
    public function withTraffic(?string $traffic): self
    {
        return new self($traffic, $this->source, $this->campaign, $this->device, $this->country, $this->landing, $this->landingId, $this->newOnly);
    }

    /** Those who are of both; null when nobody can be. */
    public function within(self $others): ?self
    {
        $both = [];

        foreach (['traffic', 'source', 'campaign', 'device', 'country', 'landing', 'landingId'] as $narrowed) {
            [$these, $those] = [$this->{$narrowed}, $others->{$narrowed}];

            // The clicks of one type of source are paid traffic: they are of both.
            if ($these === self::PAID && self::isOfOneType($those)) {
                $these = $those;
            } elseif ($those === self::PAID && self::isOfOneType($these)) {
                $those = $these;
            }

            if ($these !== null && $those !== null && $these !== $those) {
                return null;
            }

            $both[$narrowed] = $these ?? $those;
        }

        $audience = new self(...$both, newOnly: $this->newOnly || $others->newOnly);
        $paidSource = $audience->source !== null && AnalyticsSource::paidSourceId($audience->source) !== null;

        // A campaign named by its tag may be of either: a banner's link carries one too.
        return match ($audience->traffic) {
            null => false,
            self::UNPAID => $paidSource || ($audience->campaign !== null && CampaignKey::paidCampaignId($audience->campaign) !== null),
            default => $audience->source !== null && ! $paidSource,
        } ? null : $audience;
    }

    private static function isOfOneType(mixed $traffic): bool
    {
        return is_string($traffic) && TrafficSourceType::tryFrom($traffic) !== null;
    }

    /**
     * The visits, among Analytics' own rows, of those who enter.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $visits
     * @param  string  $of  the name the rows go by in the query
     * @return Builder<TModel>
     */
    public function narrow(Builder $visits, string $of): Builder
    {
        // A paid click's source is kept on every visit of its session (AnalyticsSource).
        match ($this->traffic) {
            self::PAID => $visits->where("{$of}.source_key", 'like', 'paid:%'),
            self::UNPAID => $visits->where(fn (Builder $unpaid) => $unpaid->whereNull("{$of}.source_key")->orWhere("{$of}.source_key", 'not like', 'paid:%')),
            null => $visits,
            default => $visits->whereIn("{$of}.source_key", TrafficSource::query()->where('type', $this->traffic)->pluck('id')->map(fn (int $id): string => AnalyticsSource::paid($id))->all()),
        };

        foreach (['source_key' => $this->source, 'campaign_key' => $this->campaign, 'device' => $this->device?->value, 'country' => $this->country] as $column => $value) {
            if ($value !== null) {
                $visits->where("{$of}.{$column}", $value);
            }
        }

        if ($this->newOnly) {
            $visits->where("{$of}.known", false);
        }

        return $this->landed($visits, $of);
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $visits
     * @return Builder<TModel>
     */
    private function landed(Builder $visits, string $of): Builder
    {
        $key = "{$of}.landing_key";

        return match (true) {
            $this->landing === null => $visits,
            $this->landing === 'post' && $this->landingId !== null => $visits->where("{$of}.landing_post_id", $this->landingId),
            $this->landing === 'game' => $visits->where(fn (Builder $game) => self::landedOnGame($game, $key, $this->landingId)),
            default => self::landedOn($visits, $key, $this->landing),
        };
    }

    /**
     * The rows whose session landed on a kind of page: the feed, a post, a
     * game — its own page or a result shared from it —, or any other.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $rows
     * @param  string  $key  the column of the page landed on (LandingRoute)
     * @param  string  $landing  one of LANDINGS
     * @return Builder<TModel>
     */
    public static function landedOn(Builder $rows, string $key, string $landing): Builder
    {
        return match ($landing) {
            'feed' => $rows->where($key, self::FEED),
            'post' => $rows->where($key, self::POST),
            'game' => $rows->where(fn (Builder $game) => self::landedOnGame($game, $key)),
            default => $rows->where(fn (Builder $other) => $other
                ->whereNull($key)
                ->orWhere(fn (Builder $named) => $named->whereNotIn($key, [self::FEED, self::POST])->whereNot(fn (Builder $game) => self::landedOnGame($game, $key)))),
        };
    }

    /**
     * Each of a game's pages is kept with the game, and with its version once
     * that is known — with neither, of a click on a game there is no more;
     * of any game, or of the one given.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $rows
     * @return Builder<TModel>
     */
    private static function landedOnGame(Builder $rows, string $key, ?int $game = null): Builder
    {
        foreach (LandingRoute::gamePages() as $page) {
            $game === null
                ? $rows->orWhere($key, $page)->orWhere($key, 'like', $page.':%')
                : $rows->orWhere($key, LandingRoute::key($page, $game, null))->orWhere($key, 'like', LandingRoute::key($page, $game, null).':%');
        }

        return $rows;
    }

    /** The kind of page a key of a landing is of. */
    public static function landingOf(?string $key): string
    {
        return match (true) {
            $key === self::FEED => 'feed',
            $key === self::POST => 'post',
            $key !== null && LandingRoute::showsGame($key) => 'game',
            default => 'other',
        };
    }
}
