<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Each block on its own: a row inserted holds its post, question and
     * option by their keys until it commits, and the votes on those posts
     * wait for that — for one block's statement, never for the whole fill.
     */
    public $withinTransaction = false;

    /** @var list<string> */
    private const array COLUMNS = ['post_id', 'rating_group_id', 'rating_option_id', 'votes'];

    /**
     * The answers given before the totals were kept, counted into them: a
     * thousand posts at a time, deleted posts among them, each block with one
     * INSERT … SELECT of its votes grouped by question and option — every
     * engine. A block's rows are deleted first, so a run cut short runs again
     * from the start.
     *
     * The release still serving while this runs does not write totals: an
     * answer it takes after its post's block was counted is counted by the
     * next answer to that question on the post, or by the nightly
     * `ratings:rebuild-totals`, which writes again every total that differs
     * from its votes.
     */
    public function up(): void
    {
        DB::table('posts')
            ->select('id')
            ->chunkById(1000, function ($posts): void {
                $ids = $posts->pluck('id')->all();

                DB::table('post_rating_totals')->whereIn('post_id', $ids)->delete();
                DB::table('post_rating_totals')->insertUsing(self::COLUMNS, DB::table('rating_votes')
                    ->whereIn('post_id', $ids)
                    ->select(['post_id', 'rating_group_id', 'rating_option_id'])
                    ->selectRaw('COUNT(*) as votes')
                    ->groupBy('post_id', 'rating_group_id', 'rating_option_id'));
            });
    }

    public function down(): void
    {
        DB::table('post_rating_totals')->delete();
    }
};
