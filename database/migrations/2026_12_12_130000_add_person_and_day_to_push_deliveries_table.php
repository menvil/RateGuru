<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Whom a daily push was for — an account, a browser, or a device that
        // is neither — and on which of their own days, so a person gets one a
        // day across all their devices (docs/architecture/push.md, "The daily
        // push"). Empty for a test.
        Schema::table('push_deliveries', function (Blueprint $table) {
            $table->string('person_key', 80)->nullable()->after('subscription_id');
            $table->char('local_day', 10)->nullable()->after('person_key');

            $table->index(['person_key', 'created_at'], 'push_deliveries_person_index');
            // One daily push a device a day of its person's, whatever runs queue it.
            $table->unique(['subscription_id', 'local_day'], 'push_deliveries_device_day_unique');
        });
    }

    public function down(): void
    {
        Schema::table('push_deliveries', function (Blueprint $table) {
            $table->dropUnique('push_deliveries_device_day_unique');
            $table->dropIndex('push_deliveries_person_index');
            $table->dropColumn(['person_key', 'local_day']);
        });
    }
};
