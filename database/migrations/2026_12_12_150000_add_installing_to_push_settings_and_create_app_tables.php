<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Whether, and on which devices, the site offers to be installed
        // (docs/architecture/push.md, "Installing the app"): off, the
        // administrators' devices, or everyone's.
        Schema::table('push_settings', function (Blueprint $table) {
            $table->string('install_mode', 8)->default('off')->after('ask_again_days');
            $table->json('install_platforms')->nullable()->after('install_mode');
        });

        // Which offer an ask was: to turn notifications on, or to install.
        Schema::table('push_asks', function (Blueprint $table) {
            $table->string('offer', 8)->default('push')->after('occurred_at');
        });

        // An iPhone's Home Screen app starting with the browser's place:
        // what to hand over, kept 30 minutes, taken once. Only the code's
        // hash is kept, and what it carries is encrypted.
        Schema::create('app_handovers', function (Blueprint $table) {
            $table->id();
            $table->char('code_hash', 64)->unique();
            // The kind of Apple device it was made on — phone, or tablet and Mac — which alone may take it.
            $table->string('device', 8);
            // The SHA-256 of the visitor token it carries, if any: a change of that browser's measurement takes back
            // every code carrying the token, whichever session asked for it.
            $table->char('browser_hash', 64)->nullable()->index();
            $table->text('payload');
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamp('created_at');

            $table->index('expires_at');
        });

        // The installed app opened: one row a person a day on each kind of
        // device — how much the app is used, and that this person has it
        // there. Kept 400 days (push:purge).
        Schema::create('app_opens', function (Blueprint $table) {
            $table->id();
            $table->date('day');
            $table->string('owner_key', 80)->nullable();
            $table->string('platform', 16);
            $table->timestamp('created_at');

            $table->unique(['owner_key', 'day', 'platform'], 'app_opens_owner_day_platform_unique');
            $table->index('day');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_opens');
        Schema::dropIfExists('app_handovers');

        Schema::table('push_asks', function (Blueprint $table) {
            $table->dropColumn('offer');
        });

        Schema::table('push_settings', function (Blueprint $table) {
            $table->dropColumn(['install_mode', 'install_platforms']);
        });
    }
};
