<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Two pushes' texts as config/push_messages.php shipped them until now,
     * each beside the one it ships now: by kind, field and language,
     * [before => now]. The come-back push promised new duels and posts that
     * nothing checks are there, and the top push a day's top five that the
     * page it opens does not show; both now say what they open. English
     * ("en") is the row's own column; the rest are its translations. Written
     * out here rather than read from the config, which a later release
     * changes again.
     */
    private const array PUSH = [
        'come_back' => [
            'title' => [
                'en' => ['New posts are waiting for you' => 'Come back and vote'],
                'ru' => ['Вас ждут новые посты' => 'Заходите голосовать'],
                'uk' => ['На вас чекають нові дописи' => 'Заходьте голосувати'],
            ],
            'body' => [
                'en' => ['Fresh duels and posts since your last visit. Come and vote.' => 'Browse the feed and vote for the posts you like.'],
                'ru' => ['С вашего прошлого визита появились новые дуэли и посты. Заходите голосовать.' => 'Посмотрите ленту и проголосуйте за понравившиеся посты.'],
                'uk' => ['Після вашого останнього візиту з’явилися нові дуелі й дописи. Заходьте й голосуйте.' => 'Перегляньте стрічку й проголосуйте за дописи, що сподобалися.'],
            ],
        ],
        'top_of_day' => [
            'title' => [
                'en' => ['Top 5 of the day' => 'Top posts'],
                'ru' => ['Топ-5 за день' => 'Лучшие посты'],
                'uk' => ['Топ-5 за день' => 'Найкращі дописи'],
            ],
            'body' => [
                'en' => ['The posts people voted on most today.' => 'See the top-rated posts on the site.'],
                'ru' => ['Посты, за которые сегодня голосовали чаще всего.' => 'Посмотрите посты с самым высоким рейтингом.'],
                'uk' => ['Дописи, за які сьогодні голосували найчастіше.' => 'Перегляньте дописи з найвищим рейтингом.'],
            ],
        ],
    ];

    public function up(): void
    {
        foreach (self::PUSH as $kind => $fields) {
            // Under the row's lock, as Growth → Notifications and Translation Center save it: a save during the deploy waits, and is never undone.
            DB::transaction(function () use ($kind, $fields): void {
                $row = DB::table('push_messages')->where('kind', $kind)->lockForUpdate()->first();

                if ($row === null) {
                    return;
                }

                // Only a language the row has is reworded, none added or removed, so what the backfill knows it lent
                // (lent_locales, rateguru:translations:backfill) stays true: a language there is never lent again.
                $lent = $row->lent_locales === null ? [] : json_decode((string) $row->lent_locales, true);
                $unlent = [];
                $changes = [];
                $oldEnglish = [];
                $reworded = [];

                foreach ($fields as $field => $pairs) {
                    $english = self::rewordingOf($row->{$field}, $pairs['en']);

                    if ($english !== null) {
                        $changes[$field] = $english;
                        $oldEnglish[$field] = $row->{$field};
                    }

                    $stored = json_decode((string) $row->{"{$field}_translations"}, true);
                    [$translations, $reworded[$field]] = self::reword(is_array($stored) ? $stored : [], array_diff_key($pairs, ['en' => true]));

                    if ($reworded[$field] !== []) {
                        $changes["{$field}_translations"] = json_encode($translations, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                    }

                    foreach ($reworded[$field] as $locale) {
                        if (is_array($lent) && ! in_array("{$field}:{$locale}", $lent, true)) {
                            $unlent[] = "{$field}:{$locale}";
                        }
                    }
                }

                if ($unlent !== []) {
                    $changes['lent_locales'] = json_encode([...array_values($lent), ...$unlent], JSON_THROW_ON_ERROR);
                }

                if ($oldEnglish !== []) {
                    // A page of Growth → Notifications left open with the old English is told that it changed.
                    $changes['lock_version'] = $row->lock_version + 1;
                }

                if ($changes === []) {
                    return;
                }

                DB::table('push_messages')->where('id', $row->id)->update($changes);

                foreach ($oldEnglish as $field => $old) {
                    self::forgetSourcesOf("push_messages:{$row->id}:{$field}", $reworded[$field]);
                }
            });
        }
    }

    /**
     * The texts by language, each still in words before put in the words now,
     * and the languages that were.
     *
     * @param  array<array-key, mixed>  $texts  by language
     * @param  array<string, array<string, string>>  $pairs  by language, now by before
     * @return array{array<array-key, mixed>, list<string>}
     */
    private static function reword(array $texts, array $pairs): array
    {
        $reworded = [];

        foreach ($texts as $locale => $text) {
            $now = self::rewordingOf($text, $pairs[(string) $locale] ?? []);

            if ($now !== null) {
                $texts[$locale] = $now;
                $reworded[] = (string) $locale;
            }
        }

        return [$texts, $reworded];
    }

    /**
     * The words now of a text exactly as it was before, or null for any other.
     *
     * @param  array<string, string>  $pairs  now by before
     */
    private static function rewordingOf(mixed $text, array $pairs): ?string
    {
        return is_string($text) ? ($pairs[$text] ?? null) : null;
    }

    /**
     * The new English says something else than the old one did, so every
     * translation made from the old one is out of date, and Translation
     * Center tells it so by the English its record names. Only a language
     * reworded here translates the new English: its record is let go, and the
     * deploy's backfill records it anew (rateguru:translations:backfill).
     *
     * @param  list<string>  $reworded
     */
    private static function forgetSourcesOf(string $unitId, array $reworded): void
    {
        if ($reworded === []) {
            return;
        }

        DB::table('project_translation_sources')->where('unit_id', $unitId)->whereIn('locale', $reworded)->delete();
    }

    public function down(): void
    {
        // Nothing to put back: a text reworded here is the site's own words now, and the old wording would read as an
        // administrator's. The texts are the project's from here on.
    }
};
