<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A step type with more texts than the fixed columns — a Duel — keeps
        // them here by key: English in `texts`, each key's translations in
        // `texts_translations`, as the columns keep theirs beside them.
        Schema::table('game_flow_steps', function (Blueprint $table) {
            $table->json('texts')->nullable();
            $table->json('texts_translations')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('game_flow_steps', function (Blueprint $table) {
            $table->dropColumn(['texts', 'texts_translations']);
        });
    }
};
