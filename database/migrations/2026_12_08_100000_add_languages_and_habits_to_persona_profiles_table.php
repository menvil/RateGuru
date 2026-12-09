<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Where the English Personas of the Tits Guru set are kept: their habits are taken from it. */
    private const ENGLISH_SET = 'studio/personas/tits-guru/en.json';

    /**
     * Each new habit's column, the key the set file gives it under, and the
     * values it may hold. How often a Persona uses emoji was there before and
     * may have been edited since: it is left as it is.
     */
    private const HABITS = [
        'casing' => ['casing', ['normal', 'lower', 'caps']],
        'typos' => ['typos', ['none', 'some', 'many']],
        'temperament' => ['temperament', ['reserved', 'mixed', 'horny']],
        'activity' => ['activity', ['regular', 'occasional']],
    ];

    /**
     * A Persona is an account, the languages it writes in and its typing
     * habits; its reply settings go. Its character, speech style, topics and
     * what it never writes about stay until generation stops reading them.
     */
    public function up(): void
    {
        Schema::table('persona_profiles', function (Blueprint $table) {
            // Site locale codes, its own first; filled below for every
            // Persona there is, and given by every save after.
            $table->json('languages')->nullable();
            $table->json('favourite_emoji')->nullable();
            // Closed sets, checked by the database on every engine.
            $table->enum('casing', ['normal', 'lower', 'caps'])->default('normal');
            $table->enum('typos', ['none', 'some', 'many'])->default('none');
            $table->enum('temperament', ['reserved', 'mixed', 'horny'])->default('mixed');
            $table->enum('activity', ['regular', 'occasional'])->default('occasional');
        });

        $this->describeExistingPersonas();

        Schema::table('persona_profiles', function (Blueprint $table) {
            $table->dropColumn(['engagement', 'max_replies_per_day']);
        });
    }

    public function down(): void
    {
        Schema::table('persona_profiles', function (Blueprint $table) {
            $table->enum('engagement', ['off', 'low', 'normal', 'high'])->default('off');
            $table->unsignedTinyInteger('max_replies_per_day')->default(0);
        });

        Schema::table('persona_profiles', function (Blueprint $table) {
            $table->dropColumn(['languages', 'favourite_emoji', 'casing', 'typos', 'temperament', 'activity']);
        });
    }

    /**
     * Every Persona there is writes in English, as every one so far was
     * written; the ones the English set describes get its new habits too —
     * favourite emoji, casing, typos, temperament and activity — so the set
     * imported again finds them unchanged. Nothing else of any account
     * changes — no id, name, username, avatar, bio, emoji frequency or
     * history.
     */
    private function describeExistingPersonas(): void
    {
        if (! DB::table('persona_profiles')->exists()) {
            return;
        }

        DB::table('persona_profiles')->update([
            'languages' => json_encode(['en'], JSON_THROW_ON_ERROR),
            'favourite_emoji' => json_encode([], JSON_THROW_ON_ERROR),
        ]);

        $entries = $this->englishSet();

        if ($entries === []) {
            return;
        }

        // Persona accounts only; and a username an engine matched without
        // regard to case is no entry of the file's.
        $ids = DB::table('users')->where('role', 'persona')->whereIn('username', array_keys($entries))->pluck('id', 'username');

        foreach ($ids as $username => $id) {
            $habits = $entries[$username] ?? [];

            if ($habits !== []) {
                DB::table('persona_profiles')->where('user_id', $id)->update($habits);
            }
        }
    }

    /**
     * The English set's habits by username, as the columns hold them; a value
     * the columns would refuse is left at its default. Nothing when the file
     * is not there to read.
     *
     * @return array<string, array<string, string>>
     */
    private function englishSet(): array
    {
        $path = resource_path(self::ENGLISH_SET);

        if (! is_file($path)) {
            return [];
        }

        $entries = json_decode((string) file_get_contents($path), true);

        if (! is_array($entries)) {
            return [];
        }

        $habits = [];

        foreach ($entries as $entry) {
            if (! is_array($entry) || ! is_string($entry['username'] ?? null)) {
                continue;
            }

            $values = [];

            foreach (self::HABITS as $column => [$key, $allowed]) {
                if (in_array($entry[$key] ?? null, $allowed, true)) {
                    $values[$column] = $entry[$key];
                }
            }

            $emoji = $entry['favouriteEmoji'] ?? null;

            if (is_array($emoji) && array_is_list($emoji) && array_filter($emoji, is_string(...)) === $emoji) {
                $values['favourite_emoji'] = json_encode($emoji, JSON_THROW_ON_ERROR);
            }

            $habits[$entry['username']] = $values;
        }

        return $habits;
    }
};
