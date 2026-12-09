<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The language a batch of title and description options was written in:
     * the plan's language when its request was made, so the editor can say
     * once the post is given another. None for a batch written before the language
     * was kept with it — nothing is said of those.
     */
    public function up(): void
    {
        Schema::table('studio_plan_text_generations', function (Blueprint $table) {
            $table->string('language', 12)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('studio_plan_text_generations', function (Blueprint $table) {
            $table->dropColumn('language');
        });
    }
};
