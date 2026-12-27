<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The texts these pushes were shipped with until now, by the start of
     * their SHA-256: what tells a text nobody changed from the project's own.
     */
    private const array SHIPPED_BEFORE = [
        'overtaken.title' => [
            'hu' => '7f16aa48d165',
        ],
        'overtaken.body' => [
            'hu' => '73f6f016c48c', 'vi' => '3b007c49c9d0',
        ],
        'votes_waiting.title' => [
            'en' => '2a06b3daa307', 'ru' => '8f91749c91e6', 'bg' => 'c8975bf1fde6', 'de' => '2ef0381796a0', 'es' => '8990603abceb', 'fr' => '614ead6b3d53',
            'it' => '0760ab751675', 'pt' => '4ab3cda0ced1', 'tr' => '6005bbd95982', 'ja' => 'e8bcacf6d124', 'pl' => '08e9d064e1e0', 'ro' => 'e4e45849fb6b',
            'el' => '247b46290796', 'nl' => '52ce2d31b97c', 'hu' => '3b3aac0e3bc9', 'cs' => 'eb9d116591f9', 'sk' => '342d375c61e9', 'sr' => 'de99dbcc89ea',
            'hr' => '3e650ae54125', 'sl' => 'a486346519c3', 'fi' => 'cccda84dcf26', 'sv' => '9be4a03a9175', 'nb' => 'c448c216e966', 'da' => 'ad8a0d2e3c68',
            'et' => '89f7b722647e', 'lt' => '9b065c9a8846', 'lv' => '3727754762ab', 'uk' => '97df0f4fd6dc', 'zh' => '3b719b6a99e6', 'ka' => 'de98b4013999',
            'is' => '4db116aaef08', 'th' => '3d5422e6033d', 'vi' => 'f46fabd0c3c0', 'fil' => 'a87271fdac7f', 'ms' => '05a5f049651f', 'cnr' => '3e650ae54125',
            'bs' => '3e650ae54125', 'mk' => '60cfcedcb5ce', 'sq' => 'd64e08043ff4', 'hi' => 'fd6fd1e13075', 'bn' => 'cd35ab431ea5', 'id' => 'bf001630a6dc',
            'ar' => 'f72b43cdfd22', 'he' => 'a0ea0b0cc40c',
        ],
        'votes_waiting.body' => [
            'en' => 'b325f24f392b', 'ru' => 'f1fe6b659a9a', 'bg' => '0bde9b78da71', 'de' => 'd3cc3f28066c', 'es' => '6b0d20c5d630', 'fr' => 'bb7666e8c688',
            'it' => '30b6459f534c', 'pt' => 'e677fcbd2bbc', 'tr' => 'b583ace04639', 'ja' => '6afbc6766026', 'pl' => '3495851f08dc', 'ro' => '6776a4216707',
            'el' => 'be2bca4d7c43', 'nl' => 'bb217a83478a', 'hu' => 'f8366d382cec', 'cs' => '395a486f41db', 'sk' => '6e0af6455cf9', 'sr' => '7cc64264425d',
            'hr' => 'd1e9590e8376', 'sl' => '5b1216dca48a', 'fi' => 'c363cd90b61f', 'sv' => 'cd656ee1dd57', 'nb' => 'e8959259891d', 'da' => '86c2db9a8f0e',
            'et' => 'a7d7575e7e7c', 'lt' => 'a3260ef22075', 'lv' => 'cbc96bf45d3c', 'uk' => 'f0bd38d059fe', 'zh' => 'bb12227d39e5', 'ka' => 'c3d1641c5f1f',
            'is' => '7bc111f04f16', 'th' => 'c8c1db93ee12', 'vi' => 'e3f78d2cfe7f', 'fil' => 'ed27beb52789', 'ms' => '5ece59e69c0d', 'cnr' => '535ae3fd8cd6',
            'bs' => '535ae3fd8cd6', 'mk' => '448c52f75d80', 'sq' => '3a1bdc9af32c', 'hi' => 'd4c9b012b54f', 'bn' => '34acc57ef5f6', 'id' => '7839abf980df',
            'ar' => 'a7a559f260e6', 'ur' => '22768b649c20', 'he' => '66f54b95aed3',
        ],
    ];

    /**
     * The push about votes not counted yet no longer promises that logging in
     * counts them: it goes to members with an unconfirmed address too. Each
     * text still as it was shipped becomes the one config/push_messages.php
     * ships; one the project wrote, in English or in a language, stays, and so
     * does a language it removed.
     */
    public function up(): void
    {
        foreach (self::SHIPPED_BEFORE as $line => $hashes) {
            [$kind, $field] = explode('.', $line);
            $shipped = (array) config("push_messages.{$kind}.{$field}", []);

            // Under the row's lock, as Growth → Notifications and Translation Center save it: a save during the deploy waits, and is never undone.
            DB::transaction(function () use ($kind, $field, $hashes, $shipped): void {
                $row = DB::table('push_messages')->where('kind', $kind)->lockForUpdate()->first();

                if ($row === null) {
                    return;
                }

                $changes = [];
                $isShipped = fn (mixed $text, string $locale): bool => is_string($text)
                    && isset($hashes[$locale], $shipped[$locale])
                    && str_starts_with(hash('sha256', $text), $hashes[$locale]);

                if ($isShipped($row->{$field}, 'en') && $row->{$field} !== $shipped['en']) {
                    // A page of Growth → Notifications left open with the old English is told that it changed.
                    $changes = [$field => $shipped['en'], 'lock_version' => $row->lock_version + 1];
                }

                $stored = json_decode((string) $row->{"{$field}_translations"}, true);
                $translations = is_array($stored) ? $stored : [];

                $reworded = [];

                foreach ($translations as $locale => $text) {
                    if ($isShipped($text, (string) $locale)) {
                        $translations[$locale] = $shipped[$locale];
                        $reworded[] = (string) $locale;
                    }
                }

                if ($translations !== (is_array($stored) ? $stored : [])) {
                    $changes["{$field}_translations"] = json_encode($translations, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                }

                if ($changes === []) {
                    return;
                }

                DB::table('push_messages')->where('id', $row->id)->update($changes);

                if (isset($changes[$field])) {
                    // A translation reworded here is made from the new English: the deploy's backfill records it so
                    // (rateguru:translations:backfill). One the project wrote from the old English is out of date now,
                    // and Translation Center says so.
                    DB::table('project_translation_sources')
                        ->where('unit_id', "push_messages:{$row->id}:{$field}")
                        ->whereIn('locale', $reworded)
                        ->delete();
                }
            });
        }
    }

    public function down(): void
    {
        // The texts are the project's from here on: nothing to put back.
    }
};
