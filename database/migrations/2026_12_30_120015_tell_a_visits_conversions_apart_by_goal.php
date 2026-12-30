<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One conversion per visit, event and goal, where it was one per visit and
 * event; and the conversions of a goal by when they came.
 */
return new class extends Migration
{
    /** CREATE INDEX CONCURRENTLY cannot run inside a transaction. */
    public $withinTransaction = false;

    private const string TABLE = 'traffic_conversions';

    private const string ONE_PER_EVENT = 'traffic_conversions_visit_event_unique';

    private const string ONE_PER_GOAL = 'traffic_conversions_visit_event_goal_unique';

    private const string OF_A_GOAL = 'traffic_conversions_goal_index';

    public function up(): void
    {
        // The wider one before the other goes: a visit has one conversion of an event at every moment, and MariaDB
        // keeps an index on visit_id for its foreign key.
        self::build(self::ONE_PER_GOAL, ['visit_id', 'event', 'goal_key'], unique: true);
        self::build(self::OF_A_GOAL, ['goal_id', 'occurred_at']);
        self::waitBriefly();
        Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropUnique(self::ONE_PER_EVENT));
        self::waitAsBefore();
    }

    public function down(): void
    {
        // Their postbacks go with them. The code before this knows no such event.
        DB::table(self::TABLE)->where('event', 'funnel_goal')->delete();
        Schema::table(self::TABLE, fn (Blueprint $table) => $table->unique(['visit_id', 'event'], self::ONE_PER_EVENT));
        // MariaDB keeps an index on goal_id for its foreign key: that goes first.
        Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropForeign(['goal_id']));

        foreach ([self::ONE_PER_GOAL, self::OF_A_GOAL] as $name) {
            DB::getDriverName() === 'pgsql'
                ? DB::statement('DROP INDEX '.self::concurrently().'IF EXISTS '.$name)
                : Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropIndex($name));
        }

        Schema::table(self::TABLE, fn (Blueprint $table) => $table->foreign('goal_id')->references('id')->on('funnels')->restrictOnDelete());
    }

    /** @param  non-empty-list<string>  $columns */
    private static function build(string $name, array $columns, bool $unique = false): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            // Each statement is a transaction of its own there: run again after one that failed, what is built already stays.
            Schema::hasIndex(self::TABLE, $name) ?: Schema::table(self::TABLE, fn (Blueprint $table) => $unique ? $table->unique($columns, $name) : $table->index($columns, $name));

            return;
        }

        self::waitBriefly();
        // One a build cut short left behind is invalid, and would stop another of its name.
        DB::statement('DROP INDEX '.self::concurrently().'IF EXISTS '.$name);
        DB::statement('CREATE '.($unique ? 'UNIQUE ' : '').'INDEX '.self::concurrently()."{$name} ON ".self::TABLE.' ('.implode(', ', $columns).')');
        self::waitAsBefore();
    }

    /**
     * CONCURRENTLY, so clicks go on being counted while one is built, unless something has a transaction open around
     * this migration (the test suite's own): there it would fail, and there is no one writing to wait for.
     */
    private static function concurrently(): string
    {
        return DB::transactionLevel() === 0 ? 'CONCURRENTLY ' : '';
    }

    private static function waitBriefly(): void
    {
        DB::getDriverName() !== 'pgsql' ?: DB::statement("set lock_timeout = '5s'");
    }

    private static function waitAsBefore(): void
    {
        DB::getDriverName() !== 'pgsql' ?: DB::statement('reset lock_timeout');
    }
};
