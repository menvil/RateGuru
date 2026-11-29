<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What a visit's landing page measured and what its signs say
        // (VisitQuality), kept on its row: on screen, used, from a hosting,
        // cloud or VPN network, in a browser something drives, and looking
        // like a person's. Visits recorded before pages measured have none of
        // them, as the defaults say.
        Schema::table('analytics_visits', function (Blueprint $table) {
            $table->boolean('seen')->default(false);
            $table->boolean('engaged')->default(false);
            $table->boolean('datacenter')->default(false);
            $table->boolean('automated')->default(false);
            $table->boolean('human_like')->default(false);
        });

        // How many of a cell's visits whose page ran were each.
        Schema::table('analytics_cells', function (Blueprint $table) {
            $table->unsignedBigInteger('seen_visits')->default(0);
            $table->unsignedBigInteger('datacenter_visits')->default(0);
            $table->unsignedBigInteger('automated_visits')->default(0);
            $table->unsignedBigInteger('human_like_visits')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('analytics_cells', function (Blueprint $table) {
            $table->dropColumn(['seen_visits', 'datacenter_visits', 'automated_visits', 'human_like_visits']);
        });

        Schema::table('analytics_visits', function (Blueprint $table) {
            $table->dropColumn(['seen', 'engaged', 'datacenter', 'automated', 'human_like']);
        });
    }
};
