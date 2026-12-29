<?php

namespace App\Support\Games\Duel;

use App\Support\Games\Play\StepText;
use App\Support\Games\Snapshot\LocalizedText;
use App\Support\Games\Snapshot\SnapshotStep;
use App\Support\Locale\IsolatedTranslation;
use App\Support\Locale\LocalNumber;
use Closure;

/**
 * A Duel step's texts in the player's language: what the administrator wrote
 * for the step — {rival}, {target}, {count}, {wins} and {percent} put in, the
 * rival's name read its own way and the numbers as that language writes
 * them — or, left empty or still the site's own words (DuelDefaultTexts), the
 * site's line (games.duel.*) with the plural form its number asks for. A
 * text that speaks of {percent} where there is no share of players to say —
 * too few players yet, or the player behind half of them — gives way to the
 * site's own words.
 */
final readonly class DuelTexts
{
    /** The site's lines with plural forms, and the number each form follows. */
    private const PLURALS = ['challenge_text' => 'target', 'ladder_title' => 'count', 'champion_text' => 'count'];

    /**
     * @param  int  $count  the ladder's rivals
     * @param  int  $wins  the fights the player won
     * @param  (Closure(): ?int)|null  $betterThan  the share of players the game's result beats, where it is worth saying — read only for a text that says it
     */
    public function __construct(
        private SnapshotStep $step,
        private string $locale,
        private int $count,
        private int $wins,
        private ?Closure $betterThan = null,
    ) {}

    /** The text by its key, about this rival and its target where it speaks of one. */
    public function text(string $key, string $rival = '', int $target = 0): StepText
    {
        $written = $this->step->text($key, $this->locale);
        $untouched = DuelDefaultTexts::untouched($this->step->texts[$key] ?? LocalizedText::of([]), $key, $this->locale);

        // The share of players is read only for a text written to say it.
        $percent = ! $untouched && str_contains($written, '{percent}') && $this->betterThan !== null ? ($this->betterThan)() : null;

        if (trim($written) !== '' && ! $untouched && ($percent !== null || ! str_contains($written, '{percent}'))) {
            return StepText::written($written, ['{rival}' => $rival], [
                '{target}' => LocalNumber::format($target, $this->locale),
                '{count}' => LocalNumber::format($this->count, $this->locale),
                '{wins}' => LocalNumber::format($this->wins, $this->locale),
                '{percent}' => (string) $percent,
            ]);
        }

        $replace = ['target' => LocalNumber::format($target, $this->locale), 'count' => LocalNumber::format($this->count, $this->locale), 'wins' => LocalNumber::format($this->wins, $this->locale)];
        $plural = self::PLURALS[$key] ?? null;

        return StepText::own($plural === null
            ? IsolatedTranslation::line('games.duel.'.$key, ['rival' => $rival], $replace)
            : IsolatedTranslation::choice('games.duel.'.$key, $plural === 'target' ? $target : $this->count, ['rival' => $rival], $replace));
    }
}
