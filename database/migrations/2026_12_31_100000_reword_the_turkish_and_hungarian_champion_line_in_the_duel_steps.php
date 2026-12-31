<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * A Duel step's texts in the site's own words until now (games.duel.*),
     * each beside the words it has now, in the form a step stores them
     * (DuelDefaultTexts): :count as {count}, and the line in the plural form
     * its language gives three. By text key, then language, [before => now].
     * The champion's line read in Turkish like a "5 / 5" counter, and in
     * Hungarian as a clumsy afterthought; both now say that every rival was
     * beaten, the wins in a row after it. Written out here rather than read
     * from the language files, which a later release changes again.
     */
    private const array DUEL = [
        'champion_text' => [
            'tr' => ['Art arda yendiğiniz rakipler: {count} / {count}.' => 'Tüm rakiplerinizi yendiniz: art arda {count} galibiyet.'],
            'hu' => ['Legyőzött {count} ellenfelet egymás után – az összeset.' => 'Legyőzte az összes ellenfelét: {count} győzelem egymás után.'],
        ],
    ];

    /**
     * The site's English of each text above, as a step stores it: what the
     * new words translate. It stays as it was.
     */
    private const array ENGLISH = [
        'champion_text' => 'You beat all {count} rivals in a row.',
    ];

    /**
     * The champion's line was reworded in Turkish and Hungarian. A text still
     * in the site's words becomes the new one; one the project wrote stays.
     *
     * - A Duel step's texts: a text that is no longer the site's own words
     *   reads as the administrator's (DuelDefaultTexts), said as written —
     *   in the old wording, and with the plural form for three whatever the
     *   number.
     * - The published versions' Duel steps, as they froze them: a version is
     *   played from its snapshot, and its texts are read against the site's
     *   words of today the same way. A text frozen in the site's words was
     *   frozen to be said in the site's line, and becomes the new words so
     *   it still is; the rest of the snapshot stays as published.
     */
    public function up(): void
    {
        $this->bringDuelStepTexts();
        $this->bringDuelVersionTexts();
    }

    private function bringDuelStepTexts(): void
    {
        $flows = DB::table('game_flow_steps')->where('type', 'duel')->distinct()->orderBy('flow_id')->pluck('flow_id');

        foreach ($flows as $flowId) {
            // Under the flow's lock, as the Flow tab saves it, and each step's, as Translation Center saves it.
            DB::transaction(function () use ($flowId): void {
                if (DB::table('game_flows')->where('id', $flowId)->lockForUpdate()->doesntExist()) {
                    return;
                }

                $steps = DB::table('game_flow_steps')->where('flow_id', $flowId)->where('type', 'duel')->orderBy('id')->lockForUpdate()->get(['id', 'texts', 'texts_translations']);

                foreach ($steps as $step) {
                    $storedTexts = json_decode((string) $step->texts, true);
                    $storedTranslations = json_decode((string) $step->texts_translations, true);
                    $texts = is_array($storedTexts) ? $storedTexts : [];
                    $translations = is_array($storedTranslations) ? $storedTranslations : [];
                    $reworded = [];

                    foreach (self::DUEL as $key => $pairs) {
                        if (is_array($translations[$key] ?? null)) {
                            [$translations[$key], $reworded[$key]] = self::reword($translations[$key], $pairs);
                        }
                    }

                    $reworded = array_filter($reworded);

                    if ($reworded === []) {
                        continue;
                    }

                    // Only translations change. The Flow tab saves a step's English alone, which stays, so the flow's
                    // lock stays too.
                    DB::table('game_flow_steps')->where('id', $step->id)->update(['texts_translations' => json_encode($translations, JSON_THROW_ON_ERROR)]);

                    // A language reworded here translates the site's English: where the step's English is that, the
                    // language is made from it, and its record of an older English goes.
                    foreach ($reworded as $key => $locales) {
                        if (($texts[$key] ?? null) === self::ENGLISH[$key]) {
                            self::forgetSourcesOf("game_flow_steps:{$step->id}:{$key}", $locales);
                        }
                    }
                }
            });
        }
    }

    private function bringDuelVersionTexts(): void
    {
        // Only the versions with a Duel step are read: their snapshot names the step's type, as json_encode writes it,
        // or with the space MySQL puts in the JSON it keeps normalised.
        $snapshot = match (DB::getDriverName()) {
            'pgsql' => 'snapshot::text',
            'mysql', 'mariadb' => 'cast(snapshot as char)',
            default => 'snapshot',
        };
        $versions = DB::table('game_versions')
            ->where(fn (Builder $query) => $query->whereRaw("{$snapshot} like ?", ['%"type":"duel"%'])->orWhereRaw("{$snapshot} like ?", ['%"type": "duel"%']))
            ->orderBy('id')
            ->pluck('id');

        foreach ($versions as $versionId) {
            DB::transaction(function () use ($versionId): void {
                $version = DB::table('game_versions')->where('id', $versionId)->lockForUpdate()->first(['id', 'snapshot']);
                $snapshot = $version === null ? null : json_decode((string) $version->snapshot, true);

                if (! is_array($snapshot) || ! is_array($snapshot['flow']['steps'] ?? null)) {
                    return;
                }

                $changed = false;

                foreach ($snapshot['flow']['steps'] as $index => $step) {
                    if (! is_array($step) || ($step['type'] ?? null) !== 'duel' || ! is_array($step['texts'] ?? null)) {
                        continue;
                    }

                    foreach (self::DUEL as $key => $pairs) {
                        if (! is_array($step['texts'][$key] ?? null)) {
                            continue;
                        }

                        // A frozen text holds its English and its translations as one map.
                        [$texts, $reworded] = self::reword($step['texts'][$key], $pairs);

                        if ($reworded !== []) {
                            $snapshot['flow']['steps'][$index]['texts'][$key] = $texts;
                            $changed = true;
                        }
                    }
                }

                if ($changed) {
                    DB::table('game_versions')->where('id', $version->id)->update(['snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR)]);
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
     * Only a language reworded here is made from the English it now
     * translates: its record is let go, and the deploy's backfill records it
     * anew (rateguru:translations:backfill). Every other language keeps its
     * record, and Translation Center still calls one made from some other
     * English out of date.
     *
     * @param  list<string>  $reworded
     */
    private static function forgetSourcesOf(string $unitId, array $reworded): void
    {
        DB::table('project_translation_sources')->where('unit_id', $unitId)->whereIn('locale', $reworded)->delete();
    }

    public function down(): void
    {
        // Nothing to put back: a text reworded here is the site's own words now, and the old wording would read as an
        // administrator's. The texts are the project's from here on.
    }
};
