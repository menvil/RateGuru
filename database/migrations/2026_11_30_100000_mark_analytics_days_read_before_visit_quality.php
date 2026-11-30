<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Every day Analytics has already read, marked as changed
     * (MarkAnalyticsDayAction's mark), so analytics:refresh-visits reads it
     * again: the rows got `datacenter` and `automated` as false and the cells
     * none of either when the columns came, while the visits' bot flags say
     * otherwise for some. The refresh reads the marked days a few dozen a
     * minute, Analytics reading the rows meanwhile; the mark's moment is now,
     * so the days are read long before a mark counts as left unread.
     */
    public function up(): void
    {
        $now = CarbonImmutable::now('UTC');
        $days = DB::table('analytics_visits')->distinct()->orderBy('network_day')->pluck('network_day')
            ->map(fn (mixed $day): string => substr((string) $day, 0, 10))
            ->all();

        foreach (array_chunk($days, 200) as $block) {
            DB::table('analytics_dirty_days')->upsert(
                array_map(fn (string $day): array => ['day' => $day, 'token' => (string) Str::ulid(), 'marked_at' => $now], $block),
                ['day'],
                ['token'],
            );
        }
    }

    public function down(): void
    {
        // A day read once more is read as it is: nothing to put back.
    }
};
