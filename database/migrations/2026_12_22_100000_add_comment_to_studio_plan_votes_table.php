<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A boost's vote may be on a comment already under its post rather than
     * one of its own discussion: that comment, named by its id
     * (`comment_id`), read live, never copied — keyed `posted:{comment}`. A
     * vote on a comment names one of the two, never both; every other kind
     * names neither.
     */
    private const TARGET_CHECK = <<<'SQL'
        (type = 'vote_post' AND vote_type IS NOT NULL AND discussion_node_id IS NULL AND comment_id IS NULL
            AND rating_group_id IS NULL AND rating_option_id IS NULL AND target_key = 'post')
        OR (type = 'vote_comment' AND vote_type IS NOT NULL AND discussion_node_id IS NOT NULL AND comment_id IS NULL
            AND rating_group_id IS NULL AND rating_option_id IS NULL AND target_key LIKE 'comment:%')
        OR (type = 'vote_comment' AND vote_type IS NOT NULL AND discussion_node_id IS NULL AND comment_id IS NOT NULL
            AND rating_group_id IS NULL AND rating_option_id IS NULL AND target_key LIKE 'posted:%')
        OR (type = 'vote_rating' AND vote_type IS NULL AND discussion_node_id IS NULL AND comment_id IS NULL
            AND rating_group_id IS NOT NULL AND rating_option_id IS NOT NULL AND target_key LIKE 'rating:%')
        SQL;

    /** The shape the table had before: three kinds, a comment always the plan's own. */
    private const EARLIER_TARGET_CHECK = <<<'SQL'
        (type = 'vote_post' AND vote_type IS NOT NULL AND discussion_node_id IS NULL
            AND rating_group_id IS NULL AND rating_option_id IS NULL AND target_key = 'post')
        OR (type = 'vote_comment' AND vote_type IS NOT NULL AND discussion_node_id IS NOT NULL
            AND rating_group_id IS NULL AND rating_option_id IS NULL AND target_key LIKE 'comment:%')
        OR (type = 'vote_rating' AND vote_type IS NULL AND discussion_node_id IS NULL
            AND rating_group_id IS NOT NULL AND rating_option_id IS NOT NULL AND target_key LIKE 'rating:%')
        SQL;

    private const BOUNDS_CHECK = 'offset_seconds >= 0 AND offset_seconds <= 2592000 AND sort_order >= 0 AND sort_order <= 65535';

    /**
     * The comment is gone with the vote: a prepared vote on a comment purged
     * has nothing left to vote on — as a prepared reply to one has nothing
     * left to answer (`reply_to_comment_id`) — and a purge of a member's
     * comment is never held back by a plan. Never set to null: the row would
     * then be a vote on a comment naming none, which its shape refuses. An
     * approved plan's action keeps the comment's id in its payload, and is
     * cancelled when it runs and finds the comment gone, hidden or deleted
     * (`comment_unavailable`).
     *
     * The check reads the column, as it reads the prepared comment's, whose
     * reference cascades too.
     */
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            // SQLite takes a CHECK only with its table: the table is written
            // again whole, its rows copied over.
            $this->rebuildSqliteTable(withComment: true);

            return;
        }

        Schema::table('studio_plan_votes', function (Blueprint $table) {
            $table->foreignId('comment_id')->nullable()->after('discussion_node_id')->constrained('comments')->cascadeOnDelete();
        });

        DB::statement('ALTER TABLE studio_plan_votes DROP CONSTRAINT studio_plan_votes_target_check');
        DB::statement('ALTER TABLE studio_plan_votes ADD CONSTRAINT studio_plan_votes_target_check CHECK ('.self::TARGET_CHECK.')');

        // The prepared votes on a comment: what its purge deletes. MySQL and
        // MariaDB index a foreign key when they make it, so there it is in
        // place already.
        if (! $this->indexesForeignKeysItself()) {
            Schema::table('studio_plan_votes', function (Blueprint $table) {
                $table->index('comment_id', 'studio_plan_votes_comment_index');
            });
        }
    }

    /** The votes on comments already under a post go first: the earlier shape has no place for them. */
    public function down(): void
    {
        DB::table('studio_plan_votes')->whereNotNull('comment_id')->delete();

        if (DB::getDriverName() === 'sqlite') {
            $this->rebuildSqliteTable(withComment: false);

            return;
        }

        DB::statement('ALTER TABLE studio_plan_votes DROP CONSTRAINT studio_plan_votes_target_check');

        if (! $this->indexesForeignKeysItself()) {
            Schema::table('studio_plan_votes', function (Blueprint $table) {
                $table->dropIndex('studio_plan_votes_comment_index');
            });
        }

        Schema::table('studio_plan_votes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('comment_id');
        });

        DB::statement('ALTER TABLE studio_plan_votes ADD CONSTRAINT studio_plan_votes_target_check CHECK ('.self::EARLIER_TARGET_CHECK.')');
    }

    /**
     * The table written again whole, with or without the comment already
     * under the post — its columns, keys, referential actions, closed sets
     * and checks as the other engines have them — the rows copied over, the
     * old table dropped and the new one given its name, then its indexes
     * made again. No table refers to it, so nothing is left pointing at the
     * one dropped.
     */
    private function rebuildSqliteTable(bool $withComment): void
    {
        DB::statement(sprintf(<<<'SQL'
            CREATE TABLE "studio_plan_votes_rebuilt" (
                "id" INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
                "studio_plan_id" INTEGER NOT NULL,
                "persona_user_id" INTEGER NOT NULL,
                "type" VARCHAR NOT NULL CHECK ("type" IN ('vote_post', 'vote_comment', 'vote_rating')),
                "vote_type" VARCHAR CHECK ("vote_type" IN ('up', 'down')),
                "discussion_node_id" INTEGER,
                %s
                "rating_group_id" INTEGER,
                "rating_option_id" INTEGER,
                "target_key" VARCHAR NOT NULL,
                "offset_seconds" INTEGER NOT NULL,
                "sort_order" INTEGER NOT NULL,
                "created_at" DATETIME,
                "updated_at" DATETIME,
                FOREIGN KEY ("studio_plan_id") REFERENCES "studio_plans" ("id") ON DELETE CASCADE,
                FOREIGN KEY ("persona_user_id") REFERENCES "users" ("id") ON DELETE RESTRICT,
                CONSTRAINT "studio_plan_votes_node_foreign" FOREIGN KEY ("discussion_node_id", "studio_plan_id")
                    REFERENCES "studio_plan_discussion_nodes" ("id", "studio_plan_id") ON DELETE CASCADE,
                %s
                CONSTRAINT "studio_plan_votes_target_check" CHECK (%s),
                CONSTRAINT "studio_plan_votes_bounds_check" CHECK (%s)
            )
            SQL,
            $withComment ? '"comment_id" INTEGER,' : '',
            $withComment ? 'CONSTRAINT "studio_plan_votes_comment_id_foreign" FOREIGN KEY ("comment_id") REFERENCES "comments" ("id") ON DELETE CASCADE,' : '',
            $withComment ? self::TARGET_CHECK : self::EARLIER_TARGET_CHECK,
            self::BOUNDS_CHECK,
        ));

        $columns = '"id", "studio_plan_id", "persona_user_id", "type", "vote_type", "discussion_node_id", "rating_group_id", '
            .'"rating_option_id", "target_key", "offset_seconds", "sort_order", "created_at", "updated_at"';

        DB::statement("INSERT INTO \"studio_plan_votes_rebuilt\" ({$columns}) SELECT {$columns} FROM \"studio_plan_votes\"");
        DB::statement('DROP TABLE "studio_plan_votes"');
        DB::statement('ALTER TABLE "studio_plan_votes_rebuilt" RENAME TO "studio_plan_votes"');

        Schema::table('studio_plan_votes', function (Blueprint $table) use ($withComment) {
            $table->index(['discussion_node_id', 'studio_plan_id'], 'studio_plan_votes_node_index');
            $table->unique(['studio_plan_id', 'persona_user_id', 'target_key'], 'studio_plan_votes_target_unique');
            $table->index(['studio_plan_id', 'offset_seconds', 'sort_order', 'id'], 'studio_plan_votes_plan_order_index');
            $table->index('persona_user_id', 'studio_plan_votes_persona_index');

            if ($withComment) {
                $table->index('comment_id', 'studio_plan_votes_comment_index');
            }
        });
    }

    private function indexesForeignKeysItself(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }
};
