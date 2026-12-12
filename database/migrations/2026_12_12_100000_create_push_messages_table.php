<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The texts of each kind of push (docs/architecture/push.md, "Texts"):
        // the English an administrator edits in Growth → Notifications, and
        // its translations, which Translation Center edits beside the rest of
        // the project's content.
        Schema::create('push_messages', function (Blueprint $table) {
            $table->id();
            // PushKind, one row each.
            $table->string('kind', 16);
            $table->boolean('enabled')->default(true);
            $table->string('title', 60);
            $table->string('body', 160);
            $table->json('title_translations')->nullable();
            $table->json('body_translations')->nullable();
            // "field:locale" of every translation the repository has ever lent the row, or the project has written in
            // Translation Center since: never lent again, so one the project removes stays removed.
            $table->json('lent_locales')->nullable();
            $table->unsignedBigInteger('updated_by_user_id')->nullable();
            $table->unsignedInteger('lock_version')->default(1);
            $table->timestamps();

            $table->unique('kind', 'push_messages_kind_unique');
        });

        // Each kind's row as config/push_messages.php ships it: the English and
        // every language besides. A language a later release adds reaches it
        // through the deploy's translation backfill.
        $now = now();
        $translations = fn (mixed $texts): ?string => is_array($texts) && array_diff_key($texts, ['en' => true]) !== []
            ? json_encode(array_diff_key($texts, ['en' => true]), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
            : null;
        $lent = fn (array $message): string => json_encode(array_values(array_merge(...array_map(
            fn (string $field): array => array_map(fn (int|string $locale): string => "{$field}:{$locale}", array_keys(array_diff_key((array) ($message[$field] ?? []), ['en' => true]))),
            ['title', 'body'],
        ))), JSON_THROW_ON_ERROR);

        foreach ((array) config('push_messages', []) as $kind => $message) {
            DB::table('push_messages')->insert([
                'kind' => (string) $kind,
                'enabled' => (bool) ($message['enabled'] ?? true),
                'title' => (string) ($message['title']['en'] ?? ''),
                'body' => (string) ($message['body']['en'] ?? ''),
                'title_translations' => $translations($message['title'] ?? null),
                'body_translations' => $translations($message['body'] ?? null),
                'lent_locales' => $lent(is_array($message) ? $message : []),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('push_messages');
    }
};
