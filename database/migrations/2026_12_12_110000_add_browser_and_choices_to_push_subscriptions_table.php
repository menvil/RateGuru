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
            // When its person last chose — a kind on or off, a rest begun or ended — so choices made back to all on
            // are told apart from none made at all.
            $table->dateTime('choices_set_at')->nullable()->after('paused_until');
            // The subscription that took this one's place when its browser renewed it to an address the page had
            // already subscribed: what a session remembers of this one leads there.
            $table->foreignId('replaced_by_id')->nullable()->after('gone_reason')->constrained('push_subscriptions')->nullOnDelete();
            // When it was replaced: pushes sent to it before then are the replacement's to open, any after are its own.
            $table->dateTime('replaced_at')->nullable()->after('replaced_by_id');

            $table->index('visitor_hash', 'push_subscriptions_visitor_index');
        });
    }

    public function down(): void
    {
        Schema::table('push_subscriptions', function (Blueprint $table) {
            $table->dropForeign(['replaced_by_id']);
            $table->dropIndex('push_subscriptions_visitor_index');
            $table->dropColumn(['visitor_hash', 'kinds_off', 'paused_until', 'choices_set_at', 'replaced_by_id', 'replaced_at']);
        });
    }
};
