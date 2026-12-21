<?php

namespace App\Support\Locale;

/**
 * The plural forms of a line with a number, named the way a translator needs
 * them: for each form, a few of the numbers that show it — "1, 21, 31…" for
 * the first of Ukrainian's three.
 *
 * Which form a number shows is Laravel's to say, so it is asked, never worked
 * out again here: a probe line — each form's condition ("{0}", "[2,*]") kept,
 * its text replaced by a marker — goes through PluralSelector::choose(), the
 * very call that picks a form for visitors, with Montenegrin's rule being
 * Serbian's as everywhere else. So a condition wins over the rule, as it does
 * on the site, and a line missing a form its language needs shows which
 * numbers fall back to the first form, which is what visitors then read.
 * Pure: no config, no I/O.
 */
final class PluralForms
{
    /**
     * The numbers tried: every rule repeats its forms every 100 numbers, and
     * the sparsest — Slovenian's 1, 101, 201, 301 — needs 400 to show three
     * numbers for a form and know a fourth comes after them.
     */
    private const int SAMPLE = 400;

    /** How many numbers name a form before the list is cut short. */
    private const int SHOWN = 3;

    /** A form's condition as Laravel reads it (MessageSelector::stripConditions()). */
    private const string CONDITION = '/^\s*[\{\[]\s*[-?\d|*,\.*]*\s*[\}\]]/';

    /** @var array<string, int> how many forms each language's rule has */
    private array $counts = [];

    public function __construct(private readonly PluralSelector $selector = new PluralSelector) {}

    /** How many forms the language's rule has. */
    public function count(string $locale): int
    {
        if (! isset($this->counts[$locale])) {
            $forms = [];

            for ($number = 0; $number <= self::SAMPLE; $number++) {
                $forms[$this->selector->getPluralIndex($locale, $number)] = true;
            }

            $this->counts[$locale] = count($forms);
        }

        return $this->counts[$locale];
    }

    /**
     * A name for each of a line's forms, in order: the numbers that show it.
     * A line written with one form says so, since it is shown for every
     * number; a form no number reaches says that instead.
     *
     * @return list<string>
     */
    public function names(string $locale, string $line): array
    {
        $forms = explode('|', $line);

        if (count($forms) === 1) {
            return ['Any number'];
        }

        $probe = implode('|', array_map(
            fn (string $form, int $index): string => self::condition($form)."#{$index}#",
            $forms,
            array_keys($forms),
        ));
        $shown = [];

        foreach (self::probed($forms) as $number) {
            preg_match('/#(\d+)#/', (string) $this->selector->choose($probe, $number, $locale), $match);
            $shown[(int) ($match[1] ?? 0)][] = $number;
        }

        $names = [];

        foreach (array_keys($forms) as $form) {
            $numbers = $shown[$form] ?? [];
            $names[] = $numbers === []
                ? 'Never used'
                : implode(', ', array_slice($numbers, 0, self::SHOWN)).(count($numbers) > self::SHOWN ? '…' : '');
        }

        return $names;
    }

    /**
     * The numbers tried for a line: every number up to SAMPLE, which reaches
     * each form of every rule, and from just before every number its own
     * conditions name to SAMPLE past it — "{1000}" is chosen at 1000 alone,
     * an "[1000,*]" after it only from 1001, and past "[0,1000]" the rule's
     * forms only from 1001 on — in order.
     *
     * @param  list<string>  $forms
     * @return list<int>
     */
    private static function probed(array $forms): array
    {
        $numbers = range(0, self::SAMPLE);

        foreach ($forms as $form) {
            preg_match_all('/-?\d+/', self::condition($form), $named);

            // Each number, the one before it, and as many after it as the rule needs to reach every form
            // again: "[1000,*]" after "{1000}" first shows at 1001, and past "[0,1000]" the rule's own
            // forms show only from 1001 on. A count is never below zero.
            foreach (array_map(intval(...), $named[0]) as $number) {
                array_push($numbers, ...range(max(0, $number - 1), max(0, $number) + self::SAMPLE));
            }
        }

        $numbers = array_values(array_unique($numbers));
        sort($numbers);

        return $numbers;
    }

    /**
     * The numbers each form of the language's rule is shown for, in form
     * order — for Ukrainian's three: 1, 21, 31…; 2, 3, 4…; 0, 5, 6….
     *
     * @return list<list<int>>
     */
    public function numbersByForm(string $locale): array
    {
        $numbers = [];

        for ($number = 0; $number <= self::SAMPLE; $number++) {
            $numbers[$this->selector->getPluralIndex($locale, $number)][] = $number;
        }

        ksort($numbers);

        return array_values($numbers);
    }

    /** What a line says for a number in a language, as visitors read it: the form Laravel chooses, its condition left out. */
    public function textFor(string $line, int $number, string $locale): string
    {
        return self::text((string) $this->selector->choose($line, $number, $locale));
    }

    /** What a form's text is, its condition left out, as visitors read it. */
    public static function text(string $form): string
    {
        return trim((string) preg_replace(self::CONDITION, '', $form));
    }

    /** A form's condition as written, or nothing. */
    public static function condition(string $form): string
    {
        return preg_match(self::CONDITION, $form, $match) === 1 ? $match[0] : '';
    }
}
