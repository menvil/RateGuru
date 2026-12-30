<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * How far the rows Growth → Analytics reads are (analytics_visits): the day
 * they were filled up to on the way to every day, when every day first was,
 * and when they were last brought up to date — and the same of the cells of
 * people per day (analytics_cells), and of the registration steps written
 * with them (analytics_funnel_cells), with the last time a refresh that
 * writes those brought the rows up to date; and the hours of assignments a traffic
 * period's funnel is summed from (analytics_period_hours): the last hour every
 * hour up to which is counted; and the people of the games' days
 * (analytics_game_cells): the last day every day up to which is counted
 * whole, the moment the days after it are counted up to, and when every day
 * first was; and the moments of each step (analytics_moments): the day they
 * were filled up to, when every day first was, and the last refresh that
 * wrote them; and the last of them the goals visits brought were looked for
 * in (RecordGoalsReachedAction), those networks are told of
 * (TellGoalsReachedAction), and those of games' flows
 * (MarkFlowGoalsReachedAction). One row, id 1.
 *
 * @property int $id
 * @property string|null $filled_through
 * @property CarbonImmutable|null $filled_at
 * @property CarbonImmutable|null $refreshed_at
 * @property string|null $cells_through
 * @property CarbonImmutable|null $cells_filled_at
 * @property string|null $funnel_cells_through
 * @property CarbonImmutable|null $funnel_cells_filled_at
 * @property CarbonImmutable|null $funnel_refreshed_at
 * @property string|null $game_days_through
 * @property CarbonImmutable|null $game_days_filled_at
 * @property CarbonImmutable|null $period_hours_through
 * @property string|null $game_cells_through
 * @property CarbonImmutable|null $game_cells_moment
 * @property CarbonImmutable|null $game_cells_filled_at
 * @property string|null $moments_through
 * @property CarbonImmutable|null $moments_filled_at
 * @property CarbonImmutable|null $moments_refreshed_at
 * @property string|null $moments_of
 * @property int|null $goals_recorded_to
 * @property int $goals_record_tries
 * @property int|null $goals_told_to
 * @property int $goals_tell_tries
 * @property int|null $flow_goals_marked_to
 * @property int $flow_goals_mark_tries
 */
class AnalyticsRollupState extends Model
{
    public const int ID = 1;

    protected $table = 'analytics_rollup_states';

    public $incrementing = false;

    public $timestamps = false;

    /** @var list<string> */
    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'filled_at' => 'immutable_datetime',
            'refreshed_at' => 'immutable_datetime',
            'cells_filled_at' => 'immutable_datetime',
            'funnel_cells_filled_at' => 'immutable_datetime',
            'funnel_refreshed_at' => 'immutable_datetime',
            'game_days_filled_at' => 'immutable_datetime',
            'period_hours_through' => 'immutable_datetime',
            'game_cells_moment' => 'immutable_datetime',
            'game_cells_filled_at' => 'immutable_datetime',
            'moments_filled_at' => 'immutable_datetime',
            'moments_refreshed_at' => 'immutable_datetime',
            'goals_recorded_to' => 'integer',
            'goals_record_tries' => 'integer',
            'goals_told_to' => 'integer',
            'goals_tell_tries' => 'integer',
            'flow_goals_marked_to' => 'integer',
            'flow_goals_mark_tries' => 'integer',
        ];
    }

    /** The row, as it stands; one not written yet is nothing filled and nothing refreshed. */
    public static function current(): self
    {
        return self::query()->find(self::ID) ?? new self(['id' => self::ID]);
    }
}
