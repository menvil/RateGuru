<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The people of a network day's visits no crawler made who took each step a
 * registration funnel counts — the sign-in dialog opened, the registration
 * form seen, the email form sent, Google or Facebook started, signed up,
 * confirmed, activated, a post viewed, a vote, a sign-up refused — as
 * roaring bitmaps of their numbers (AnalyticsPid), at three levels: the day
 * whole (DAY), by what opened the dialog (TRIGGER, `auth_trigger`) and by the
 * reasons a sign-up was refused (REFUSALS, the mask `signup_refusals`), each
 * step's people of the level's visits. Written by RefreshAnalyticsCellsAction
 * with the day's cells, read by RegistrationFunnelQuery.
 *
 * @property int $id
 * @property string $level
 * @property string $network_day
 * @property string|null $auth_trigger
 * @property int|null $signup_refusals
 */
class AnalyticsFunnelCell extends Model
{
    /** The day's visits, whole. */
    public const string DAY = 'day';

    /** The day's visits by what opened the sign-in dialog. */
    public const string TRIGGER = 'trigger';

    /** The day's visits by the reasons a sign-up was refused, as the mask of their bits. */
    public const string REFUSALS = 'refusals';

    protected $table = 'analytics_funnel_cells';

    public $timestamps = false;

    /** @var list<string> */
    protected $guarded = [];
}
