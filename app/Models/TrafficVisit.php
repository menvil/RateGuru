<?php

namespace App\Models;

use App\Enums\AccountSignupMethod;
use App\Enums\AccountSignupPlace;
use App\Enums\AuthTrigger;
use App\Enums\TrafficChannel;
use App\Enums\TrafficDevice;
use App\Enums\TrafficEvent;
use App\Enums\TrafficKnownReason;
use App\Enums\TrafficSpendBasis;
use App\Models\Concerns\ScopesTrackedVisits;
use Carbon\CarbonImmutable;
use Database\Factories\TrafficVisitFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One visit: a paid click, an unpaid arrival on a game, or — while Record site
 * visits is on — an unpaid visit to the site's other pages. Every report is a
 * sum over these rows, so each carries its dimensions, the moments it reached,
 * what it cost and what it is worth (docs/architecture/traffic.md) — and the
 * visit its session began with, with where that one came from and the
 * campaign tags it came by (`utm_*`), and the new votes, comments and posts
 * a member made on it; the posts it opened and shared are its rows in
 * `traffic_visit_posts`. The tracker itself counts only the visits it
 * tracks: paid clicks and game visits.
 *
 * @property int $id
 * @property TrafficChannel $channel
 * @property int|null $source_id
 * @property int|null $campaign_id
 * @property string|null $site_ref
 * @property string|null $zone_ref
 * @property string|null $creative_ref
 * @property string|null $origin
 * @property string|null $click_hash
 * @property string $visitor_hash
 * @property bool $known
 * @property TrafficKnownReason|null $known_reason
 * @property TrafficDevice $device
 * @property string|null $country
 * @property string|null $region
 * @property string|null $city
 * @property int|null $game_id
 * @property int|null $version_id
 * @property int $price_set_id
 * @property string $country_group
 * @property int $worth_percent
 * @property int $bot_flags
 * @property int|null $asn
 * @property CarbonImmutable|null $measured_at
 * @property CarbonImmutable|null $seen_at
 * @property CarbonImmutable|null $engaged_at
 * @property int $quality_flags
 * @property bool $blocked_hit
 * @property CarbonImmutable $arrived_at
 * @property string $network_day
 * @property CarbonImmutable|null $holds_until
 * @property CarbonImmutable $last_seen_at
 * @property CarbonImmutable|null $opened_at
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $halfway_at
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable|null $goal_at
 * @property CarbonImmutable|null $email_at
 * @property CarbonImmutable|null $shared_at
 * @property CarbonImmutable|null $replayed_at
 * @property CarbonImmutable|null $post_opened_at
 * @property CarbonImmutable|null $post_voted_at
 * @property CarbonImmutable|null $post_rated_at
 * @property CarbonImmutable|null $feed_voted_at
 * @property CarbonImmutable|null $next_game_at
 * @property CarbonImmutable|null $page_at
 * @property CarbonImmutable|null $feed_at
 * @property CarbonImmutable|null $signup_form_at
 * @property CarbonImmutable|null $signup_at
 * @property CarbonImmutable|null $account_at
 * @property CarbonImmutable|null $login_at
 * @property CarbonImmutable|null $post_published_at
 * @property CarbonImmutable|null $returned_at
 * @property CarbonImmutable|null $settled_at
 * @property CarbonImmutable|null $activated_at
 * @property CarbonImmutable|null $auth_opened_at
 * @property AuthTrigger|null $auth_trigger what opened the sign-in dialog first on the visit
 * @property CarbonImmutable|null $register_form_at
 * @property CarbonImmutable|null $social_started_at
 * @property string|null $social_provider the provider the visit went on to first: google or facebook
 * @property CarbonImmutable|null $signup_submitted_at
 * @property CarbonImmutable|null $signup_refused_at
 * @property int $signup_refusals every reason a sign-up was refused on the visit, a SignupRefusal bit each
 * @property int|null $landing_post_id the post its session landed on
 * @property CarbonImmutable|null $late_signup_at
 * @property AccountSignupPlace|null $signup_place
 * @property AccountSignupMethod|null $signup_method
 * @property int|null $signup_after_seconds
 * @property int|null $account_after_seconds
 * @property int $rounds_answered
 * @property string|null $cost
 * @property string $spend
 * @property TrafficSpendBasis $spend_basis
 * @property bool $spend_estimated
 * @property string $value_real
 * @property string $value_expected
 * @property int|null $entry_visit_id
 * @property string|null $source_key
 * @property string|null $campaign_key
 * @property string|null $creative_key
 * @property string|null $landing_key
 * @property string|null $utm_source
 * @property string|null $utm_medium
 * @property string|null $utm_campaign
 * @property string|null $utm_content
 * @property string|null $utm_term
 * @property int $votes
 * @property int $comments
 * @property int $posts_created
 * @property CarbonImmutable|null $acted_at
 */
class TrafficVisit extends Model
{
    /** @use HasFactory<TrafficVisitFactory> */
    use HasFactory;

    use ScopesTrackedVisits;

    protected $table = 'traffic_visits';

    /** @var list<string> */
    protected $guarded = ['id'];

    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'channel' => TrafficChannel::class,
            'source_id' => 'integer',
            'campaign_id' => 'integer',
            'known' => 'boolean',
            'known_reason' => TrafficKnownReason::class,
            'device' => TrafficDevice::class,
            'game_id' => 'integer',
            'version_id' => 'integer',
            'entry_visit_id' => 'integer',
            'price_set_id' => 'integer',
            'worth_percent' => 'integer',
            'bot_flags' => 'integer',
            'asn' => 'integer',
            'quality_flags' => 'integer',
            'measured_at' => 'immutable_datetime',
            'seen_at' => 'immutable_datetime',
            'engaged_at' => 'immutable_datetime',
            'blocked_hit' => 'boolean',
            'arrived_at' => 'immutable_datetime',
            'holds_until' => 'immutable_datetime',
            'last_seen_at' => 'immutable_datetime',
            'opened_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'halfway_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'goal_at' => 'immutable_datetime',
            'email_at' => 'immutable_datetime',
            'shared_at' => 'immutable_datetime',
            'replayed_at' => 'immutable_datetime',
            'post_opened_at' => 'immutable_datetime',
            'post_voted_at' => 'immutable_datetime',
            'post_rated_at' => 'immutable_datetime',
            'feed_voted_at' => 'immutable_datetime',
            'next_game_at' => 'immutable_datetime',
            'page_at' => 'immutable_datetime',
            'feed_at' => 'immutable_datetime',
            'signup_form_at' => 'immutable_datetime',
            'signup_at' => 'immutable_datetime',
            'account_at' => 'immutable_datetime',
            'login_at' => 'immutable_datetime',
            'acted_at' => 'immutable_datetime',
            'post_published_at' => 'immutable_datetime',
            'returned_at' => 'immutable_datetime',
            'settled_at' => 'immutable_datetime',
            'activated_at' => 'immutable_datetime',
            'auth_opened_at' => 'immutable_datetime',
            'auth_trigger' => AuthTrigger::class,
            'register_form_at' => 'immutable_datetime',
            'social_started_at' => 'immutable_datetime',
            'signup_submitted_at' => 'immutable_datetime',
            'signup_refused_at' => 'immutable_datetime',
            'signup_refusals' => 'integer',
            'landing_post_id' => 'integer',
            'late_signup_at' => 'immutable_datetime',
            'signup_place' => AccountSignupPlace::class,
            'signup_method' => AccountSignupMethod::class,
            'signup_after_seconds' => 'integer',
            'account_after_seconds' => 'integer',
            'rounds_answered' => 'integer',
            'votes' => 'integer',
            'comments' => 'integer',
            'posts_created' => 'integer',
            'cost' => 'decimal:8',
            'spend' => 'decimal:8',
            'spend_basis' => TrafficSpendBasis::class,
            'spend_estimated' => 'boolean',
            'value_real' => 'decimal:8',
            'value_expected' => 'decimal:8',
        ];
    }

    public function isPaid(): bool
    {
        return $this->channel->isPaid();
    }

    public function reached(TrafficEvent $event): bool
    {
        return $this->getAttribute($event->column()) !== null;
    }

    /**
     * Whether the tracker counts the visit: a paid click, or an unpaid visit
     * to a game. An unpaid visit to the rest of the site is worth nothing and
     * stays out of Traffic sources, the chances and the revaluation.
     */
    public function isTracked(): bool
    {
        return $this->game_id !== null || $this->source_id !== null;
    }

    /** @return BelongsTo<TrafficSource, $this> */
    public function source(): BelongsTo
    {
        return $this->belongsTo(TrafficSource::class, 'source_id');
    }

    /** @return BelongsTo<TrafficCampaign, $this> */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(TrafficCampaign::class, 'campaign_id');
    }

    /** @return BelongsTo<Game, $this> */
    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class, 'game_id');
    }

    /** @return BelongsTo<GameVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(GameVersion::class, 'version_id');
    }

    /** @return BelongsTo<TrafficPriceSet, $this> */
    public function priceSet(): BelongsTo
    {
        return $this->belongsTo(TrafficPriceSet::class, 'price_set_id');
    }

    /** @return HasOne<TrafficVisitDetail, $this> */
    public function detail(): HasOne
    {
        return $this->hasOne(TrafficVisitDetail::class, 'visit_id');
    }

    /** @return HasMany<TrafficConversion, $this> */
    public function conversions(): HasMany
    {
        return $this->hasMany(TrafficConversion::class, 'visit_id');
    }

    /** @return HasMany<TrafficVisitGoal, $this> the goals with a price it brought, but the three its own marks tell */
    public function goals(): HasMany
    {
        return $this->hasMany(TrafficVisitGoal::class, 'visit_id');
    }

    /** @return HasMany<TrafficVisitPost, $this> */
    public function posts(): HasMany
    {
        return $this->hasMany(TrafficVisitPost::class, 'visit_id');
    }
}
