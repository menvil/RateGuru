<?php

namespace App\Support\Locale;

/**
 * The plural forms of an installed language, named the way a translator needs
 * them: how many forms the language's rule has, in Laravel's positional order,
 * and a few of the numbers each form is chosen for — "1, 21, 31…" for the
 * first of Ukrainian's three. The rule is PluralSelector's, so Montenegrin's
 * is Serbian's as everywhere else; it is read by trying numbers, never written
 * out here to drift from what the site does. Pure: no config, no I/O.
 */
final class PluralForms
{
    /** The numbers tried: enough to reach every form of every rule Laravel has (Arabic's last starts at 100). */
    private const int SAMPLE = 200;

    /** How many numbers name a form before the list is cut short. */
    private const int SHOWN = 3;

    /** @var array<string, array<int, list<int>>> the numbers each form is chosen for, by language */
    private array $numbers = [];

    public function __construct(private readonly PluralSelector $selector = new PluralSelector) {}

    /** How many forms the language's rule has. */
    public function count(string $locale): int
    {
        return count($this->numbers($locale));
    }

    /**
     * A name for each of a line's forms, in order: the numbers that choose it.
     * A line written with one form says so, since Laravel then uses it for
     * every number; a form beyond the language's rule is never chosen.
     *
     * @return list<string>
     */
    public function names(string $locale, int $forms): array
    {
        if ($forms <= 1) {
            return ['Any number'];
        }

        $numbers = $this->numbers($locale);
        $names = [];

        for ($form = 0; $form < $forms; $form++) {
            $chosen = $numbers[$form] ?? [];
            $names[] = $chosen === []
                ? 'Never used'
                : implode(', ', array_slice($chosen, 0, self::SHOWN)).(count($chosen) > self::SHOWN ? '…' : '');
        }

        return $names;
    }

    /** @return array<int, list<int>> */
    private function numbers(string $locale): array
    {
        if (! isset($this->numbers[$locale])) {
            $numbers = [];

            for ($number = 0; $number <= self::SAMPLE; $number++) {
                $numbers[$this->selector->getPluralIndex($locale, $number)][] = $number;
            }

            ksort($numbers);
            $this->numbers[$locale] = $numbers;
        }

        return $this->numbers[$locale];
    }
}
