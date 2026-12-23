<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The texts these pushes were shipped with until now, by the start of
     * their SHA-256: what tells a text nobody changed from the project's own.
     */
    private const array SHIPPED_BEFORE = [
        'overtaken.title' => [
            'ru' => 'aee6b845c974', 'bg' => '5c15b68517c3', 'de' => '25d038762a7f', 'es' => '793f44655790', 'fr' => '4028cf5c73a6', 'it' => 'bddb3df0934d',
            'pt' => '27909742974f', 'tr' => '92fab52cba83', 'ja' => 'f2005fbde6be', 'pl' => '1ce8b9ce1c88', 'ro' => '96e601338be2', 'el' => 'b88e315e7017',
            'nl' => 'a8f1a556711c', 'hu' => '074e8fc5fab6', 'cs' => 'be6ed61af41b', 'sk' => 'c5f5b8197ef7', 'sr' => '9ee6a5a79dd7', 'hr' => '0a810cadb060',
            'sl' => '537bd5be3a79', 'da' => '37a8dfda14c9', 'et' => 'b19b283664bc', 'lt' => '3505394613ec', 'lv' => '2b23a1f237cd', 'uk' => '8721e06852f8',
            'zh' => 'e57388c8300e', 'ka' => '1d793baad57f', 'is' => '13907d06c1d2', 'th' => '12b1ebb9e938', 'vi' => 'd42f0919bb40', 'ms' => '55fb66ac9653',
            'cnr' => '9ee6a5a79dd7', 'bs' => '9ee6a5a79dd7', 'mk' => '675128f43559', 'sq' => 'b97ecbbb49ba', 'hi' => '46d148d3f68b', 'bn' => '4ee3f4e00e0f',
            'id' => '37052277f88d', 'ur' => 'aae6a6062033', 'he' => '24b7cffe43cb',
        ],
        'overtaken.body' => [
            'ru' => '423230e0b716', 'bg' => 'd0e385adf019', 'de' => 'e2e3911cb27e', 'es' => 'e6a34607b79a', 'fr' => '2af105d63f72', 'it' => '9f3b6c0a2254',
            'pt' => 'b0ebd55a14a6', 'tr' => '6aa45e30175c', 'ja' => 'acb8381a75cf', 'ro' => 'f2f8cde78aca', 'el' => 'a5e6e2582e1f', 'nl' => '14c93776c77a',
            'hu' => 'fe0ee4c8cf68', 'cs' => '617d5d496262', 'sk' => '3020f76c0b26', 'sr' => 'b7654cdfa620', 'hr' => '453b27eccb9e', 'sl' => '3c54bd347b19',
            'et' => '001a8a36fbee', 'lt' => '38162b5b5f3e', 'lv' => '9bccc3e7b877', 'uk' => 'ec5e6f5a3f61', 'zh' => '77163db86d79', 'ka' => '7127f93c0b9d',
            'ms' => '04fa418d24a3', 'cnr' => '453b27eccb9e', 'bs' => '453b27eccb9e', 'mk' => 'ed426c6994cd', 'sq' => '7f62cefdffba', 'hi' => '36b506376956',
            'bn' => 'a1710b605616', 'id' => 'afd33298107e', 'ur' => '2addbd3ff85d', 'he' => '9590e7153612',
        ],
        'new_duel.title' => [
            'sr' => '3a78255bfc9e', 'hr' => 'a297b6ce6b4e', 'vi' => 'eade856ce227',
        ],
        'new_duel.body' => [
            'ru' => '0d0ce7eb78e1', 'bg' => '6655ff8d9251', 'de' => '4e01ab0da3a9', 'es' => 'e03799dadf6d', 'fr' => '8719b0eabe23', 'it' => 'ba50db135eb9',
            'pt' => 'c0b4ddb1753d', 'tr' => 'c06c3153995a', 'ja' => '48c9edd2634d', 'ro' => '3bef9fa5088e', 'el' => 'd127e6a71375', 'nl' => '18f063e42a37',
            'hu' => 'd9fccd3418ac', 'cs' => '5e9d016a4d7e', 'sk' => '7fcc5a85d37d', 'sr' => '25b8a8f522b6', 'hr' => 'd3e7bfa59bd3', 'sl' => '6c1019921ad0',
            'et' => '74be7476094c', 'lt' => '04b402d8fc2c', 'lv' => 'd60b9e5c53a8', 'uk' => 'b00985589cee', 'zh' => 'f80c04253a0a', 'ka' => '7b9628ac7837',
            'vi' => '8a160b6e4aed', 'ms' => '96b2629cfaad', 'cnr' => 'd3e7bfa59bd3', 'bs' => 'd3e7bfa59bd3', 'mk' => '0aada128c658', 'sq' => 'c8a81632bb9d',
            'hi' => 'eb12bd6dfe74', 'bn' => '1191ee4f0134', 'id' => 'c20b85658814', 'ur' => '82ed09495083',
        ],
        'rematch.title' => [
            'bg' => 'a291f4d8791b', 'es' => 'f7c08fc1f874', 'fr' => '2c71bd423aae', 'it' => 'dfb9c75ebc12', 'tr' => '584485f00409', 'ja' => '937c907ea0fc',
            'ro' => '0bf998e4ffda', 'el' => '943aa1545f65', 'sr' => 'c5ec2282c3b2', 'sv' => '889bc1905544', 'da' => 'bade54133cba', 'zh' => 'ead2d5d1afc2',
            'ka' => 'fcb63d3b8c5b', 'is' => 'd5b72c2f8192', 'ms' => 'dfe8a66a476a', 'cnr' => 'fc9fbec7d450', 'mk' => '71f6a55fe2ce', 'sq' => '1cc779ba2314',
            'hi' => 'cb97def7d4b6', 'bn' => '088ace8f0c47', 'ar' => '586c33eaad47', 'ur' => 'a6eb8d4284b7', 'he' => 'f25c87d0bee2',
        ],
        'rematch.body' => [
            'bg' => 'df789eace7e8', 'de' => '9040713fcdb0', 'es' => 'c371cbfeff76', 'fr' => 'f5f496f9e5db', 'it' => 'd719c09ef871', 'pt' => 'a0c58dfafdbd',
            'tr' => '226b871d27d4', 'ja' => '63c12361e490', 'ro' => 'ad9a51f5429b', 'nl' => 'abe773b02607', 'hu' => '8f9d45bceffe', 'cs' => '5e73f588bb58',
            'sk' => 'bff77894075e', 'sr' => '3c7b08755628', 'et' => 'f2986b2ea9d5', 'lt' => 'e439e518acdc', 'lv' => '7e990255a7b1', 'uk' => '8b606cf0806a',
            'zh' => 'f71b4fb4af80', 'ka' => 'fd8aaacfd681', 'ms' => '345a8c77971b', 'hi' => '255051957db0', 'bn' => 'cc4e16c3491c',
        ],
        'votes_waiting.title' => [
            'ru' => 'c9d003e36c71', 'bg' => '8aff5b339e3b', 'de' => 'd2f6901d1cf7', 'es' => '65c849f09954', 'fr' => '0df82df43cd1', 'it' => 'ced17e8a43d9',
            'pt' => 'a6439e18f9d3', 'tr' => '8f458f98b14b', 'ja' => 'b7642a619586', 'ro' => 'dda5487895f8', 'el' => '171610c505df', 'nl' => 'f26c02144d0c',
            'hu' => '79c3cd1ba753', 'cs' => 'a12ebf0e4baa', 'sk' => '5eba98dd3a81', 'sr' => '57a728e87a1d', 'hr' => '57a728e87a1d', 'sl' => '4a42fcd311ab',
            'et' => '73bc4aa1fc79', 'lt' => '33c20bdda53e', 'lv' => '84d6b9c9b22c', 'uk' => 'fe61e12836dc', 'zh' => 'dd2b423a23ad', 'ka' => '37d804bca571',
            'ms' => 'd8c82359264f', 'cnr' => '57a728e87a1d', 'bs' => '57a728e87a1d', 'mk' => '2708381d6b5e', 'sq' => '69b8190b163c', 'hi' => '91e27a7b2f42',
            'bn' => '61a06944ab61', 'id' => '334da77bddbe', 'ar' => '828c9d72697d', 'ur' => 'd21fa3cb0a72',
        ],
        'votes_waiting.body' => [
            'en' => 'd1dddf199ce7', 'ru' => 'df117336b7dc', 'bg' => '05acd4ebbf5e', 'de' => '62149d16e4ee', 'es' => '19da13463664', 'fr' => '86333a082570',
            'it' => 'bb6a241a35eb', 'pt' => '848e223d8dda', 'tr' => '5619fa29c6e8', 'ja' => '90c3d5e75207', 'ro' => '8409bc3fa92c', 'el' => '4abc5b6bfaa7',
            'nl' => '7587197e023c', 'hu' => '23c9b9e0ab74', 'cs' => '1b25a62cf87a', 'sk' => '7f9716c81edc', 'sr' => '98ab8c244694', 'hr' => '91f8749068cc',
            'sl' => '22f5f2b52a70', 'et' => '78a8a4f5712c', 'lt' => 'fba3d3bb5b8e', 'lv' => 'e542cd7fae17', 'uk' => 'cf405c72b3d2', 'zh' => 'fb65a1fe216c',
            'ka' => '3c7ec116527c', 'vi' => 'c476b8418ec5', 'fil' => 'b055067b1031', 'ms' => 'e621c3f46faa', 'cnr' => '98ab8c244694', 'bs' => '98ab8c244694',
            'mk' => 'c9f70518456e', 'sq' => '7962469c4409', 'hi' => '9075a404129b', 'id' => 'dac568289358', 'ar' => 'dbfcdc0831f4', 'ur' => '5203654ae334',
        ],
        'come_back.title' => [
            'ru' => 'dddd5e785fa1', 'bg' => '4518799ae1f0', 'de' => '51f69699c0f5', 'es' => '6e386c40a660', 'fr' => '1dc221430962', 'it' => '4af29505f611',
            'pt' => '7f77dcaca102', 'tr' => 'b500dd63962d', 'ja' => 'e03b2298acac', 'ro' => 'aeef64384fa1', 'el' => '562211d30c78', 'nl' => '9f2607e3a443',
            'hu' => '7284c9235ebc', 'cs' => '5e037f8f2709', 'sk' => 'f4ef3d698da8', 'sr' => 'aa3d9dbae2c7', 'hr' => 'aa3d9dbae2c7', 'sl' => 'b02a2a36a18c',
            'et' => '288d57c7d4aa', 'lt' => 'ab6087536502', 'lv' => '41695c89d04e', 'uk' => 'c80fa55860b0', 'zh' => 'c8953137eeb3', 'ka' => '4613c1190339',
            'ms' => 'a1b29a57f74a', 'cnr' => 'aa3d9dbae2c7', 'bs' => 'aa3d9dbae2c7', 'mk' => 'b1cfc4aa0e0a', 'sq' => 'ed754715dd0c', 'hi' => '82b8eefff658',
            'bn' => '18be6fac9313', 'id' => '33743c2b7ad2', 'ur' => '7b1b347fef7c',
        ],
        'come_back.body' => [
            'ru' => 'b4046b036ee2', 'bg' => '1ccaad6d250e', 'de' => 'fb051ba9913b', 'es' => '26b94c7f2d49', 'fr' => '692d2189e018', 'it' => '410caa9d447b',
            'pt' => 'eb713d9f4642', 'tr' => '72b2578e3fd4', 'ja' => '72977cc6c8c5', 'ro' => 'b635ddc73bf2', 'el' => '09496c5b0bcf', 'nl' => '13dfdd12dbb3',
            'hu' => 'a2a7bed7dc8e', 'cs' => 'd86f66c560e7', 'sk' => '43158c21c378', 'sr' => 'd17a8704f40b', 'hr' => '09dee62d5427', 'sl' => '0fb65b8387ab',
            'et' => '5f26cb0fa60f', 'lt' => '5d241524ff93', 'lv' => '92b21bee41a5', 'uk' => 'c51b8662ead3', 'zh' => 'c7e838c9d85f', 'ka' => '019d9d4211f1',
            'vi' => '6162e2a63167', 'ms' => 'bbd5180cb98a', 'cnr' => '0a72f0c1d4e3', 'bs' => '2dba477b00d5', 'mk' => '910ddb5a6242', 'sq' => '031eb232bdac',
            'hi' => 'f6e1ecf62f8f', 'bn' => 'c7dc177322aa', 'id' => '6865b92ce263', 'ur' => '8f0bdd0b05a9',
        ],
        'top_of_day.title' => [
            'es' => 'ed8ccbd8e871', 'hu' => '9aaee7bea53a', 'sr' => '96dd5b301c00', 'zh' => '13155fbc656e', 'ms' => 'd10a479c5808', 'hi' => '7894644fa94d',
            'id' => '9ca25f8c2165', 'ur' => '347445a59443',
        ],
        'top_of_day.body' => [
            'bg' => '033c813a1b8e', 'de' => '02b70238cf99', 'pt' => '2f8cdc318466', 'ja' => '8c12d390d714', 'nl' => '0d7e1c72e715', 'hu' => '6b906a7927f9',
            'cs' => '93662891630f', 'sk' => '36a882699239', 'sr' => '09ec8d13f4ae', 'sv' => '91cdac254de6', 'uk' => 'e82b7d905d67', 'ms' => '204178d0ba08',
            'mk' => '647bd1664b89', 'hi' => '6c18a4728db7',
        ],
    ];

    /**
     * The pushes address people politely, as the site does, in every
     * language with a polite form. Each text still as it was shipped becomes
     * the one config/push_messages.php ships; one the project wrote, in
     * English or in a language, stays, and so does a language it removed.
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
                    // The new English says what the old one did, so a translation made from the old one, or reworded here,
                    // is not out of date for it: the deploy's backfill records it anew (rateguru:translations:backfill).
                    // One made from some other English was out of date before, and still is.
                    DB::table('project_translation_sources')
                        ->where('unit_id', "push_messages:{$row->id}:{$field}")
                        ->where(fn (Builder $source) => $source->where('reference', $row->{$field})->orWhereIn('locale', $reworded))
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
