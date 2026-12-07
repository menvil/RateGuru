<?php

namespace App\Support\Votes;

/**
 * Whether guests vote, and how their waiting votes are shown, as Project settings hold it
 * (project_settings.guest_votes, read under DEFAULTS by ProjectSettingsManager). Every value is held to its
 * range here, so a hand-edited row cannot reach a screen out of bounds.
 */
final readonly class GuestVoteSettings
{
    /** The dialog opens by itself at the numbers of waiting votes in `open_after`. */
    public const OPEN_AFTER_VOTES = 'after';

    /** The dialog opens only when the bar of waiting votes is pressed. */
    public const OPEN_ON_TAP = 'tap';

    /** The keys an administrator sets, with what an installation that never saved them runs on. */
    public const DEFAULTS = [
        // The switch for the whole feature: off, a guest's vote asks them to sign in, as before.
        'enabled' => false,
        // A dashed +1 or −1 beside a post's score while the viewer's vote on it waits.
        'mark_waiting' => true,
        'open_window' => self::OPEN_AFTER_VOTES,
        // The numbers of waiting votes at which the dialog opens by itself, once each.
        'open_after' => [3, 10],
        // How often the waiting votes agree with most voters, in the dialog.
        'taste_match' => true,
        // How long a guest's waiting votes are kept.
        'keep_days' => 7,
    ];

    public const LONGEST_KEEP_DAYS = 30;

    /** The most numbers `open_after` holds, and the highest of them. */
    public const MOST_OPENINGS = 5;

    public const HIGHEST_OPENING = 200;

    /** The most votes one guest or account keeps waiting. */
    public const MOST_WAITING = 200;

    /**
     * @param  list<int>  $openAfter
     */
    public function __construct(
        public bool $enabled,
        public bool $markWaiting,
        public string $openWindow,
        public array $openAfter,
        public bool $tasteMatch,
        public int $keepDays,
    ) {}

    /**
     * @param  array<string, mixed>  $values  what the row holds, merged over DEFAULTS
     */
    public static function fromArray(array $values): self
    {
        $values = array_merge(self::DEFAULTS, $values);

        return new self(
            enabled: (bool) $values['enabled'],
            markWaiting: (bool) $values['mark_waiting'],
            openWindow: $values['open_window'] === self::OPEN_ON_TAP ? self::OPEN_ON_TAP : self::OPEN_AFTER_VOTES,
            openAfter: self::openings($values['open_after']),
            tasteMatch: (bool) $values['taste_match'],
            keepDays: is_numeric($values['keep_days']) ? (int) max(1, min(self::LONGEST_KEEP_DAYS, (float) $values['keep_days'])) : self::DEFAULTS['keep_days'],
        );
    }

    /**
     * The settings as Project settings stores them, under DEFAULTS' keys.
     *
     * @return array{enabled: bool, mark_waiting: bool, open_window: string, open_after: list<int>, taste_match: bool, keep_days: int}
     */
    public function toArray(): array
    {
        return [
            'enabled' => $this->enabled,
            'mark_waiting' => $this->markWaiting,
            'open_window' => $this->openWindow,
            'open_after' => $this->openAfter,
            'taste_match' => $this->tasteMatch,
            'keep_days' => $this->keepDays,
        ];
    }

    /** Whether the dialog opens by itself now that this many votes wait. */
    public function opensAt(int $waiting): bool
    {
        return $this->openWindow === self::OPEN_AFTER_VOTES && in_array($waiting, $this->openAfter, true);
    }

    /**
     * The numbers the dialog opens at: whole numbers from 1 up, each once, in order. A list, or the text an
     * administrator typed ("3, 10").
     *
     * @return list<int>
     */
    public static function openings(mixed $value): array
    {
        $parts = is_array($value) ? $value : preg_split('/[\s,;]+/', (string) $value, -1, PREG_SPLIT_NO_EMPTY);
        $numbers = [];

        foreach ($parts === false ? [] : $parts as $part) {
            if (preg_match('/\A[0-9]+\z/', (string) $part) === 1 && (int) $part >= 1 && (int) $part <= self::HIGHEST_OPENING) {
                $numbers[(int) $part] = (int) $part;
            }
        }

        ksort($numbers);

        return array_slice(array_values($numbers), 0, self::MOST_OPENINGS);
    }
}
