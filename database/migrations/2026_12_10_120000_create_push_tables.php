<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Web push's own settings, one row (docs/architecture/push.md): who it
        // reaches, and the site's VAPID key pair — the public key every
        // subscription is made with, the private key encrypted with the
        // application key. Off, and without keys, until an administrator
        // makes them in Growth → Notifications.
        Schema::create('push_settings', function (Blueprint $table) {
            $table->id();
            // PushMode.
            $table->string('mode', 8)->default('off');
            $table->string('vapid_public_key', 100)->nullable();
            $table->text('vapid_private_key')->nullable();
            $table->dateTime('vapid_created_at')->nullable();
            $table->unsignedBigInteger('updated_by_user_id')->nullable();
            $table->unsignedInteger('lock_version')->default(1);
            $table->timestamps();
        });

        // One browser's — or installed app's — permission to be sent pushes:
        // the address the browser's push service gave it, which is secret
        // enough to be stored encrypted and found by its hash, and the keys a
        // message is encrypted for it with. The language and time zone it
        // gets them in, and what it is.
        Schema::create('push_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->text('endpoint');
            $table->char('endpoint_hash', 64);
            $table->string('p256dh', 100);
            $table->text('auth');
            $table->foreignId('user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('locale', 12);
            $table->string('timezone', 64);
            // PushPlatform, PushBrowser.
            $table->string('platform', 12);
            $table->string('browser', 12);
            $table->boolean('installed_app')->default(false);
            $table->unsignedSmallInteger('unopened_in_row')->default(0);
            $table->dateTime('last_seen_at');
            $table->dateTime('last_sent_at')->nullable();
            $table->dateTime('gone_at')->nullable();
            // PushGoneReason.
            $table->string('gone_reason', 16)->nullable();
            $table->timestamps();

            $table->unique('endpoint_hash', 'push_subscriptions_endpoint_unique');
            $table->index(['user_id', 'gone_at'], 'push_subscriptions_user_index');
        });

        // The outbox: one push for one subscription, its text rendered in the
        // subscription's language when it was queued, sent by push:send and
        // tried again until it is sent or out of time; with when the device
        // showed it and when its person opened it.
        Schema::create('push_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subscription_id')->constrained('push_subscriptions')->cascadeOnDelete();
            // PushKind.
            $table->string('kind', 16);
            $table->string('title', 120);
            $table->string('body', 300);
            $table->string('url', 500);
            $table->string('locale', 12);
            // PushDeliveryStatus.
            $table->string('status', 12)->default('pending');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->dateTime('due_at');
            $table->dateTime('expires_at');
            $table->dateTime('claimed_at')->nullable();
            $table->dateTime('sent_at')->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->dateTime('shown_at')->nullable();
            $table->dateTime('opened_at')->nullable();
            $table->unsignedBigInteger('sent_by_user_id')->nullable();
            $table->timestamps();

            $table->index(['status', 'due_at'], 'push_deliveries_due_index');
            $table->index(['subscription_id', 'id'], 'push_deliveries_subscription_index');
            $table->index(['kind', 'created_at'], 'push_deliveries_kind_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_deliveries');
        Schema::dropIfExists('push_subscriptions');
        Schema::dropIfExists('push_settings');
    }
};
