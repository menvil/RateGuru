<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A goal of the site's own for what the return bonus pays: a new member back
 * on another day within a week of signing up (BuiltInGoal::ReturnedWeek). The
 * one there was counts the very next day alone.
 */
return new class extends Migration
{
    private const string KEY = 'returned_week';

    public function up(): void
    {
        $now = now();

        DB::table('funnels')->insertOrIgnore([
            'built_in' => self::KEY,
            'name' => 'Came back within a week',
            'definition' => json_encode([
                'steps' => [['type' => 'landed'], ['type' => 'signed_up'], ['type' => 'came_back', 'to_day' => 7]],
                'order' => 'in_order',
                'window' => 'month',
                'audience' => (object) [],
            ]),
            'is_goal' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        DB::table('traffic_campaigns')->whereIn('goal_id', DB::table('funnels')->where('built_in', self::KEY)->select('id'))->update(['goal_id' => null]);
        DB::table('funnels')->where('built_in', self::KEY)->delete();
    }
};
