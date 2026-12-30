<?php

namespace App\Support\Analytics\Funnels;

use App\Enums\AuthTrigger;
use App\Enums\FunnelStepType;
use App\Support\Geo\Countries;
use Carbon\CarbonImmutable;

/**
 * A funnel in words: each step as its kind and what narrows it, and who
 * enters. Pure: what things are called is given (FunnelNames).
 */
final readonly class FunnelWords
{
    /** @var array<string, string> where a session landed, by its kind (FunnelAudience::LANDINGS) */
    public const array LANDINGS = ['feed' => 'Home feed', 'post' => 'A post', 'game' => 'A game', 'other' => 'Another page'];

    public function __construct(private FunnelNames $names) {}

    /** @return array{name: string, of: string|null} the kind of a step, and what it is narrowed to; none of any */
    public function step(FunnelStep $step): array
    {
        $own = $this->own($step);
        $of = $own === null ? [] : [$own];

        if ($step->numberOf('post') !== null) {
            $of[] = $this->names->post($step->numberOf('post'));
        }

        if ($step->numberOf('game') !== null) {
            $of[] = $this->names->game($step->numberOf('game'));
        }

        if ($step->numberOf('version') !== null) {
            $of[] = $this->names->version($step->numberOf('version'));
        }

        return ['name' => $step->type->label(), 'of' => $of === [] ? null : implode(' · ', $of)];
    }

    /** A step in one line: “Voted: on 3 posts”. */
    public function line(FunnelStep $step): string
    {
        ['name' => $name, 'of' => $of] = $this->step($step);

        return $of === null ? $name : $name.': '.$of;
    }

    /**
     * What to say of the steps after the first that were recorded only since
     * some day of those counted, or never: whoever did them sooner reads as
     * if they hadn't.
     *
     * @param  list<string|null>  $since  the first day each step was recorded on (FunnelQuery::recordedSince())
     * @param  string  $fromDay  the first day counted
     * @return list<string>
     */
    public static function recordedLate(FunnelDefinition $funnel, array $since, string $fromDay): array
    {
        $late = [];

        foreach ($since as $step => $day) {
            if ($step > 0 && ($day === null || $day > $fromDay)) {
                $label = $funnel->steps[$step]->type->label();
                $late[] = $day === null
                    ? '“'.$label.'” was never recorded yet, so nobody can have reached it.'
                    : '“'.$label.'” was first recorded on '.CarbonImmutable::parse($day, 'UTC')->format('j M Y').': of those who came sooner some may have done it unrecorded.';
            }
        }

        return array_values(array_unique($late));
    }

    public function who(FunnelAudience $audience): string
    {
        $who = $this->narrowed($audience);

        return $who === [] ? 'Everyone' : implode(' · ', $who);
    }

    /** @return list<string> each thing who enters is narrowed to; nothing of everyone */
    public function narrowed(FunnelAudience $audience): array
    {
        return array_values(array_filter([
            match ($audience->traffic) {
                FunnelAudience::PAID => 'Paid traffic',
                FunnelAudience::UNPAID => 'Unpaid traffic',
                default => null,
            },
            $audience->source === null ? null : $this->names->source($audience->source),
            $audience->campaign === null ? null : $this->names->campaign($audience->campaign),
            $audience->device?->label(),
            $audience->country === null ? null : Countries::name($audience->country),
            match ($audience->landing) {
                null => null,
                'feed' => 'Landed on the home feed',
                'post' => 'Landed on '.($audience->landingId === null ? 'a post' : $this->names->post($audience->landingId)),
                'game' => 'Landed on '.($audience->landingId === null ? 'a game' : $this->names->game($audience->landingId)),
                default => 'Landed on another page',
            },
            $audience->newOnly ? 'New visitors only' : null,
        ]));
    }

    /** How long something took: “40 s”, “5 min”, “2 h 15 min”, “3 days 4 h”. */
    public static function duration(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds.' s';
        }

        $minutes = (int) round($seconds / 60);
        $hours = (int) round($seconds / 3600);

        return match (true) {
            $minutes < 60 => $minutes.' min',
            $minutes < 600 => intdiv($minutes, 60).' h'.($minutes % 60 === 0 ? '' : ' '.($minutes % 60).' min'),
            $hours < 24 => $hours.' h',
            default => intdiv($hours, 24).' '.str('day')->plural(intdiv($hours, 24)).($hours % 24 === 0 ? '' : ' '.($hours % 24).' h'),
        };
    }

    /** What narrows a step beside a post, a game or its version. */
    private function own(FunnelStep $step): ?string
    {
        $at = $step->numberOf('at');
        $days = $step->numberOf('days');

        return match ($step->type) {
            FunnelStepType::CameBack => self::cameBack($step->returnDays() ?? [1, null]),
            FunnelStepType::Voted => $step->is('rating') ? 'an answer to the rating question' : ($step->times() > 1 ? 'on '.$step->times().' posts' : null),
            FunnelStepType::AuthOpened => $step->wordOf('trigger') === null ? null : (AuthTrigger::tryFrom($step->wordOf('trigger'))?->label() ?? $step->wordOf('trigger')),
            FunnelStepType::MedalEarned => $step->numberOf('medal') === null ? 'any' : $this->names->medal($step->numberOf('medal'), $step->numberOf('level')),
            FunnelStepType::StreakKept => $days.' '.str('day')->plural((int) $days).' in a row',
            FunnelStepType::AfterResult => $step->wordOf('did') === null ? null : lcfirst(FunnelStepDraft::AFTER_RESULT[$step->wordOf('did')] ?? $step->wordOf('did')),
            FunnelStepType::RoundReached => 'round '.$at,
            FunnelStepType::DuelReached => 'duel '.$at.($step->is('won') ? ', won' : ''),
            FunnelStepType::FlowStep => $step->wordOf('key') === null ? null : $this->names->flowStep($step->wordOf('key')),
            default => null,
        };
    }

    /** @param  array{0: int, 1: int|null}  $days  from which, and to which — none for any later one */
    private static function cameBack(array $days): string
    {
        [$from, $to] = $days;

        return match (true) {
            $to === null => $from === 1 ? 'any later day' : 'day '.$from.' or later',
            $from === $to => $from === 1 ? 'the next day' : 'on day '.$from,
            $from === 1 => 'within '.$to.' days',
            default => 'day '.$from.' to '.$to,
        };
    }
}
