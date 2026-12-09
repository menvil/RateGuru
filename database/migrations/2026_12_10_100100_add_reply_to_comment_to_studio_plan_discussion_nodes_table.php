<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A boost's comment may answer a comment already on its post rather than
     * one of its own discussion: that comment, read live, never copied.
     * Gone with it — a prepared reply to a comment purged has nothing left
     * to answer, and is never turned into a comment on the post.
     *
     * A comment answers one of its own discussion (`parent_id`) or one on
     * the site (`reply_to_comment_id`), never both. That is the
     * discussion's rules' to keep: both columns cascade, and MariaDB refuses
     * a CHECK on a column with a referential action — so no engine checks
     * it, and all three agree.
     */
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            // In place: a foreign key added on its own has SQLite rebuild the table.
            DB::statement('alter table "studio_plan_discussion_nodes" add column "reply_to_comment_id" integer references "comments" ("id") on delete cascade');
        } else {
            Schema::table('studio_plan_discussion_nodes', function (Blueprint $table) {
                $table->foreignId('reply_to_comment_id')->nullable()->after('parent_id')->constrained('comments')->cascadeOnDelete();
            });
        }

        Schema::table('studio_plan_discussion_nodes', function (Blueprint $table) {
            // The prepared replies to a comment: what its purge deletes.
            $table->index('reply_to_comment_id', 'studio_discussion_nodes_reply_to_comment_index');
        });
    }

    public function down(): void
    {
        Schema::table('studio_plan_discussion_nodes', function (Blueprint $table) {
            $table->dropIndex('studio_discussion_nodes_reply_to_comment_index');
        });

        if (DB::getDriverName() === 'sqlite') {
            DB::statement('alter table "studio_plan_discussion_nodes" drop column "reply_to_comment_id"');

            return;
        }

        Schema::table('studio_plan_discussion_nodes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reply_to_comment_id');
        });
    }
};
