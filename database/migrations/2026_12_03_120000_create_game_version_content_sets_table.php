<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every content set a published version froze, and as what: its main
        // game, a rival's set on its Duel's ladder (with the rival's place), or
        // a rematch set. Written with the version, never after. A set a version
        // froze is only ever archived, so the reference is restricted.
        Schema::create('game_version_content_sets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('version_id')->constrained('game_versions')->cascadeOnDelete();
            $table->foreignId('content_set_id')->constrained('game_content_sets')->restrictOnDelete();
            $table->string('role', 20);
            $table->unsignedSmallInteger('rung')->nullable();
            $table->timestamps();

            $table->unique(['version_id', 'content_set_id', 'role']);
            $table->index('content_set_id');
        });

        // The versions published before: each froze its main set alone. None
        // has a Duel — publishing held back any flow with a Duel step until
        // the screens that play the ladder were in, and they come after this table.
        DB::table('game_versions')->orderBy('id')->select(['id', 'content_set_id', 'published_at'])->chunk(500, function ($versions): void {
            DB::table('game_version_content_sets')->insert($versions->map(fn (object $version): array => [
                'version_id' => $version->id,
                'content_set_id' => $version->content_set_id,
                'role' => 'main',
                'rung' => null,
                'created_at' => $version->published_at,
                'updated_at' => $version->published_at,
            ])->all());
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('game_version_content_sets');
    }
};
