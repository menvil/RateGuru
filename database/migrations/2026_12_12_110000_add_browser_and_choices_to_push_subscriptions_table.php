<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What a subscription made on the site carries besides its account:
        // the browser it was made in — only while that browser lets the site
        // measure, so a guest's pushes can be about the guest's own plays and
        // votes — which kinds its person turned off, and how long it rests.
        Schema::table('push_subscriptions', function (Blueprint $table) {
            $table->char('visitor_hash', 64)->nullable()->after('user_id');
            $table->json('kinds_off')->nullable()->after('installed_app');
            $table->dateTime('paused_until')->nullable()->after('kinds_off');

            $table->index('visitor_hash', 'push_subscriptions_visitor_index');
        });
    }

    public function down(): void
    {
        Schema::table('push_subscriptions', function (Blueprint $table) {
            $table->dropIndex('push_subscriptions_visitor_index');
            $table->dropColumn(['visitor_hash', 'kinds_off', 'paused_until']);
        });
    }
};
