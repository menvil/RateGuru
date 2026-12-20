<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every answer cast is checked against rating_options: the keys added
        // here lock it for a moment, refused after five seconds rather than
        // queueing every vote behind a long transaction.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("set local lock_timeout = '5s'");
        }

        Schema::table('rating_groups', function (Blueprint $table) {
            // Its own answers are letters or numbers: they read the same in every language, none to translate.
            $table->boolean('same_in_every_language')->default(false);
        });

        // An option of a regional scale sits in rating_options beside the
        // question's own, so a vote for either is the same row in
        // rating_votes. Its stretch of the question's own answers, the line
        // from 0 to their count, is range_from to range_to: 2.8 is 80% into the
        // third. The question's own answers have neither; their place on the
        // line is their order.
        Schema::table('rating_options', function (Blueprint $table) {
            $table->unsignedBigInteger('rating_scale_id')->nullable();
            $table->decimal('range_from', 7, 4)->nullable();
            $table->decimal('range_to', 7, 4)->nullable();

            $table->foreign(['rating_scale_id', 'rating_group_id'])
                ->references(['id', 'rating_group_id'])
                ->on('rating_scales')
                ->cascadeOnDelete();
            $table->index('rating_scale_id');
        });

        // SQLite takes a CHECK only with its table (docs/architecture/games.md, "Database checks"): there the
        // stretch is held by SaveRatingScaleAction alone.
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        DB::statement(
            'ALTER TABLE rating_options ADD CONSTRAINT rating_options_scale_range_check CHECK ('
            .'(rating_scale_id IS NULL AND range_from IS NULL AND range_to IS NULL)'
            .' OR (rating_scale_id IS NOT NULL AND range_from IS NOT NULL AND range_to IS NOT NULL'
            .' AND range_from >= 0 AND range_to > range_from AND range_to <= 15))'
        );
    }

    public function down(): void
    {
        // Without its scale, a regional scale's option would read as one of its question's own answers, and the
        // votes cast for it with it.
        if (DB::table('rating_options')->whereNotNull('rating_scale_id')->exists()) {
            throw new RuntimeException('Regional scales have options: delete the scales before rolling this migration back.');
        }

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement(match (DB::getDriverName()) {
                'mysql', 'mariadb' => 'ALTER TABLE rating_options DROP CHECK rating_options_scale_range_check',
                default => 'ALTER TABLE rating_options DROP CONSTRAINT rating_options_scale_range_check',
            });
        }

        Schema::table('rating_options', function (Blueprint $table) {
            $table->dropForeign(['rating_scale_id', 'rating_group_id']);
            $table->dropIndex(['rating_scale_id']);
            $table->dropColumn(['rating_scale_id', 'range_from', 'range_to']);
        });

        Schema::table('rating_groups', function (Blueprint $table) {
            $table->dropColumn('same_in_every_language');
        });
    }
};
