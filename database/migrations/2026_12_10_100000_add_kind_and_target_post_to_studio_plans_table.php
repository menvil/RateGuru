<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What a plan publishes: a post of its own (`publication`, every plan
     * made before this) or comments on a post already published (`boost`),
     * and that post. A boost holds no post of its own, so only it names one.
     *
     * The post is a protective detach, as a game round's is: its purge is
     * never held back by a plan, which then has nothing to comment on and is
     * refused by its checks or cancelled when it runs. That only a boost
     * names a post is the actions' to keep: MariaDB refuses a CHECK on a
     * column with a referential action — so no engine checks it, and all
     * three agree.
     */
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            // Added in place, reference and closed set and all: a foreign key
            // added on its own has SQLite rebuild the table, which drops the
            // CHECKs that hold the plan's status and mode to their closed sets.
            DB::statement('alter table "studio_plans" add column "kind" varchar not null default \'publication\' check ("kind" in (\'publication\', \'boost\'))');
            DB::statement('alter table "studio_plans" add column "target_post_id" integer references "posts" ("id") on delete set null');
        } else {
            Schema::table('studio_plans', function (Blueprint $table) {
                // A closed set, checked by the database on every engine.
                $table->enum('kind', ['publication', 'boost'])->default('publication')->after('status');
                $table->foreignId('target_post_id')->nullable()->after('kind')->constrained('posts')->nullOnDelete();
            });
        }

        Schema::table('studio_plans', function (Blueprint $table) {
            // A post's boosts, by where they stand: the one Draft an
            // administrator opens again, and the purge's foreign key check.
            $table->index(['target_post_id', 'status'], 'studio_plans_target_post_status_index');
        });
    }

    public function down(): void
    {
        Schema::table('studio_plans', function (Blueprint $table) {
            $table->dropIndex('studio_plans_target_post_status_index');
        });

        if (DB::getDriverName() === 'sqlite') {
            // Dropped in place too, for the same reason.
            DB::statement('alter table "studio_plans" drop column "target_post_id"');
            DB::statement('alter table "studio_plans" drop column "kind"');

            return;
        }

        Schema::table('studio_plans', function (Blueprint $table) {
            $table->dropConstrainedForeignId('target_post_id');
            $table->dropColumn('kind');
        });
    }
};
