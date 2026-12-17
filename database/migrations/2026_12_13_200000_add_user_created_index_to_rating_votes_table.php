<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A person's answers to posts' questions read by when they were given: a Persona's latest answer for the
        // Personas list's Last active, and who answered today for its header, as their post and comment votes are.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("set local lock_timeout = '5s'");
        }

        Schema::table('rating_votes', function (Blueprint $table) {
            $table->index(['user_id', 'created_at'], 'rating_votes_user_created_index');
        });
    }

    public function down(): void
    {
        Schema::table('rating_votes', function (Blueprint $table) {
            $table->dropIndex('rating_votes_user_created_index');
        });
    }
};
