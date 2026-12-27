<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** CREATE INDEX CONCURRENTLY cannot run inside a transaction. */
    public $withinTransaction = false;

    /**
     * The evening's summary asks whom the last days brought a vote or a follower (ActivitySummaryQuery), every ten
     * minutes: without these, each time by reading the whole table.
     */
    private const array INDEXES = [
        'post_votes' => ['post_votes_updated_at_index', 'updated_at'],
        'comment_votes' => ['comment_votes_updated_at_index', 'updated_at'],
        'follows' => ['follows_created_at_index', 'created_at'],
    ];

    /**
     * CONCURRENTLY, so people go on voting while they are built, unless something has a transaction open around this
     * migration (the test suite's own): there it would fail, and there is no one writing to wait for.
     */
    private static function concurrently(): string
    {
        return DB::transactionLevel() === 0 ? 'CONCURRENTLY ' : '';
    }

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            foreach (self::INDEXES as $table => [$name, $column]) {
                Schema::table($table, function (Blueprint $blueprint) use ($name, $column) {
                    $blueprint->index($column, $name);
                });
            }

            return;
        }

        DB::statement("set lock_timeout = '5s'");

        foreach (self::INDEXES as $table => [$name, $column]) {
            // One a build cut short left behind is invalid, and would stop another of its name.
            DB::statement('DROP INDEX '.self::concurrently().'IF EXISTS '.$name);
            DB::statement('CREATE INDEX '.self::concurrently()."{$name} ON {$table} ({$column})");
        }

        DB::statement('reset lock_timeout');
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => [$name]) {
            if (DB::getDriverName() === 'pgsql') {
                DB::statement('DROP INDEX '.self::concurrently().'IF EXISTS '.$name);

                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($name) {
                $blueprint->dropIndex($name);
            });
        }
    }
};
