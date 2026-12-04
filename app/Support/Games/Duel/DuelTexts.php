<?php

namespace App\Support\Games\Duel;

use App\Support\Games\Play\StepText;
use App\Support\Games\Snapshot\LocalizedText;
use App\Support\Games\Snapshot\SnapshotStep;
use App\Support\Locale\IsolatedTranslation;

/**
 * A Duel step's texts in the player's language: what the administrator wrote
 * for the step — {rival}, {target}, {count} and {wins} put in, the rival's
 * name read its own way — or, left empty or still the site's own words
 * (DuelDefaultTexts), the site's line (games.duel.*) with the plural form
 * its number asks for.
 */
final readonly class DuelTexts
{
    /** The site's lines with plural forms, and the number each form follows. */
    private const PLURALS = ['challenge_text' => 'target', 'ladder_title' => 'count', 'champion_text' => 'count'];

    /**
     * @param  int  $count  the ladder's rivals
     * @param  int  $wins  the fights the player won
     */
    public function __construct(
        private SnapshotStep $step,
        private string $locale,
        private int $count,
        private int $wins,
    ) {}

    /** The text by its key, about this rival and its target where it speaks of one. */
    public function text(string $key, string $rival = '', int $target = 0): StepText
    {
        $written = $this->step->text($key, $this->locale);
        $untouched = DuelDefaultTexts::untouched($this->step->texts[$key] ?? LocalizedText::of([]), $key, $this->locale);

        if (trim($written) !== '' && ! $untouched) {
            return StepText::written($written, ['{rival}' => $rival], [
                '{target}' => (string) $target,
                '{count}' => (string) $this->count,
                '{wins}' => (string) $this->wins,
            ]);
        }

        $replace = ['target' => $target, 'count' => $this->count, 'wins' => $this->wins];
        $plural = self::PLURALS[$key] ?? null;

        return StepText::own($plural === null
            ? IsolatedTranslation::line('games.duel.'.$key, ['rival' => $rival], $replace)
            : IsolatedTranslation::choice('games.duel.'.$key, $plural === 'target' ? $target : $this->count, ['rival' => $rival], $replace));
    }
}
