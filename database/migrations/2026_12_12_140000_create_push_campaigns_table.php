<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // An administrator's "Tell players about a new duel" on a version
        // (docs/architecture/push.md, "Duel pushes"): whom it tells — of the
        // audiences the version holds all the traffic of — which rival it
        // names and on which set, and the days it lasts.
        Schema::create('push_campaigns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_id')->constrained('games')->cascadeOnDelete();
            $table->foreignId('version_id')->unique()->constrained('game_versions')->cascadeOnDelete();
            $table->string('audience', 16);
            $table->json('reaches');
            $table->string('rival', 120);
            $table->foreignId('persona_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('set_key', 40);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->timestamps();

            $table->index(['ends_at', 'starts_at'], 'push_campaigns_running_index');
        });

        // What a duel push was about — a campaign, a rival after a loss — so
        // a person is told about each once.
        Schema::table('push_deliveries', function (Blueprint $table) {
            $table->string('subject', 80)->nullable()->after('local_day');
        });
    }

    public function down(): void
    {
        Schema::table('push_deliveries', function (Blueprint $table) {
            $table->dropColumn('subject');
        });

        Schema::dropIfExists('push_campaigns');
    }
};
