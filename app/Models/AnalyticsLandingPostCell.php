<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The people a registration funnel counts — new visitors whose page ran, no
 * crawler's — whose session landed on a post's own page, on a network day,
 * by device, the session's landing and the post, as a roaring bitmap of their
 * numbers (AnalyticsPid): what no level of the cells is split by. Written by
 * RefreshAnalyticsCellsAction with the day's cells, read by
 * RegistrationFunnelQuery for a funnel of one post and the posts landed on
 * most.
 *
 * @property int $id
 * @property string $network_day
 * @property string|null $device
 * @property string|null $landing_key
 * @property int $landing_post_id
 */
class AnalyticsLandingPostCell extends Model
{
    protected $table = 'analytics_landing_post_cells';

    public $timestamps = false;

    /** @var list<string> */
    protected $guarded = [];
}
