<?php

namespace App\Support\Analytics\Funnels;

use App\Enums\TrafficDevice;
use App\Support\Analytics\AnalyticsSource;

/**
 * What is looked at in the people of a funnel's step (FunnelPeople), as the
 * page's address keeps it: whose step it is, whether those who stopped after
 * it or those who got to the end, what they are told apart by, what the list
 * is narrowed to, and its page. Whatever an address can't mean is left out.
 * Pure.
 */
final readonly class FunnelPeopleChoice
{
    /** @var array<string, string> what the people are told apart by, and the list narrowed to */
    public const array BY = ['source' => 'Source', 'device' => 'Device', 'country' => 'Country', 'landing' => 'Landing'];

    /** The furthest page an address can name: past the longest list there is. */
    private const int MOST_PAGES = 9999;

    /**
     * @param  int  $step  its place, the first one 1
     * @param  string  $by  one of BY
     * @param  array<string, string>  $only  what the list is narrowed to, by BY or `day`
     */
    private function __construct(
        public int $step,
        public bool $end = false,
        public string $by = 'source',
        public array $only = [],
        public int $page = 1,
    ) {}

    /** As an address says it; none that names no step. */
    public static function read(mixed $given): ?self
    {
        $given = is_array($given) ? $given : [];
        $step = self::number($given['step'] ?? null, FunnelDefinition::MOST_STEPS);

        if ($step === null) {
            return null;
        }

        $by = $given['by'] ?? null;

        return new self(
            step: $step,
            end: in_array($given['end'] ?? null, [true, 1, '1'], true),
            by: is_string($by) && isset(self::BY[$by]) ? $by : 'source',
            only: array_filter(array_map(fn (string $name): ?string => self::value($name, $given[$name] ?? null), ['source' => 'source', 'device' => 'device', 'country' => 'country', 'landing' => 'landing', 'day' => 'day'])),
            page: self::number($given['page'] ?? null, self::MOST_PAGES) ?? 1,
        );
    }

    /** Of a funnel of so many steps: those who got to the last one made it to the end. None past the last. */
    public function within(int $steps): ?self
    {
        return $this->step > $steps ? null : new self($this->step, $this->end || $this->step === $steps, $this->by, $this->only, $this->page);
    }

    /** @return array<string, string> by name, what is as it opens left out */
    public function toArray(): array
    {
        return array_filter([
            'step' => (string) $this->step,
            'end' => $this->end ? '1' : '',
            'by' => $this->by === 'source' ? '' : $this->by,
            ...$this->only,
            'page' => $this->page === 1 ? '' : (string) $this->page,
        ], fn (string $value): bool => $value !== '');
    }

    /** Those who stopped after the step, or those who got to the end: everyone again, from the first page. */
    public function of(bool $end): self
    {
        return new self($this->step, $end, $this->by);
    }

    public function toldApartBy(mixed $by): self
    {
        return new self($this->step, $this->end, is_string($by) && isset(self::BY[$by]) ? $by : $this->by, $this->only, $this->page);
    }

    /** The list narrowed to one value more, or — given nothing that can be one — no longer by it. */
    public function narrowed(string $name, mixed $value): self
    {
        $read = isset(self::BY[$name]) || $name === 'day' ? self::value($name, $value) : null;

        return new self($this->step, $this->end, $this->by, array_filter([...$this->only, $name => $read]));
    }

    public function everyone(): self
    {
        return new self($this->step, $this->end, $this->by);
    }

    public function at(mixed $page): self
    {
        return new self($this->step, $this->end, $this->by, $this->only, self::number($page, self::MOST_PAGES) ?? 1);
    }

    /**
     * The people of the list.
     *
     * @param  int  $steps  how many the funnel has
     */
    public function crowd(int $steps): FunnelCrowd
    {
        return new FunnelCrowd($this->end ? $steps : $this->step, ! $this->end, ...$this->only);
    }

    private static function value(string $name, mixed $given): ?string
    {
        if (! is_string($given) || $given === '') {
            return null;
        }

        if ($given === FunnelCrowd::UNKNOWN) {
            return in_array($name, ['source', 'device', 'country'], true) ? $given : null;
        }

        return match ($name) {
            'source' => AnalyticsSource::read($given),
            'device' => TrafficDevice::tryFrom($given)?->value,
            'country' => preg_match('/^[A-Z]{2}$/D', $given) === 1 ? $given : null,
            'landing' => in_array($given, FunnelAudience::LANDINGS, true) ? $given : null,
            default => preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $given, $day) === 1 && checkdate((int) $day[2], (int) $day[3], (int) $day[1]) ? $given : null,
        };
    }

    private static function number(mixed $given, int $most): ?int
    {
        return (is_int($given) || is_string($given)) && preg_match('/^[1-9]\d{0,3}$/D', (string) $given) === 1 && (int) $given <= $most ? (int) $given : null;
    }
}
