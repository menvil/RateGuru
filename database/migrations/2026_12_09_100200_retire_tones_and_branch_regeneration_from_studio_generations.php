<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The generation writes no tone any more: the title and description
     * options lose the tone they were written in. A comment with its replies
     * is no longer written again as one branch, so the branch generations kept
     * as history go: nothing can take them in, and the model no longer reads
     * their mode.
     */
    public function up(): void
    {
        Schema::table('studio_plan_text_generations', function (Blueprint $table) {
            $table->dropColumn('tone');
        });

        DB::table('studio_plan_discussion_generations')->where('mode', 'regenerate_branch')->delete();
    }

    /**
     * The tone column comes back, at the default it had, so the code before
     * this one runs again. The branch generations do not: deleting them is
     * deliberately irreversible — `regenerate_branch` is not a mode the
     * application can read any more, and the history was a record of
     * requests, never part of a plan — so a rollback leaves them gone.
     */
    public function down(): void
    {
        Schema::table('studio_plan_text_generations', function (Blueprint $table) {
            $table->string('tone', 32)->default('cheeky');
        });
    }
};
