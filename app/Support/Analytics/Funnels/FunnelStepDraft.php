<?php

namespace App\Support\Analytics\Funnels;

use App\Enums\FunnelStepType;

/**
 * A step as the funnel editor holds it: every field a step can be narrowed
 * by, as text, whatever the step's type reads of them — so a control of the
 * form is always bound to something — and as it is saved (saved(), read by
 * FunnelStep). Two choices of the form are its own: what a vote has to be
 * (`kind`: any, an answer to the rating question, several posts) and when a
 * person came back (`when`: any later day, the next one, within some days, on
 * one of them, from one on, or between two — in `from` and `to`). Pure.
 *
 * @phpstan-type StepDraft array{type: string, post: string, game: string, version: string, kind: string, times: string, trigger: string, medal: string, level: string, days: string, did: string, at: string, won: string, key: string, when: string, from: string, to: string}
 */
final class FunnelStepDraft
{
    /** @var array<string, string> what a vote has to be, by `kind` */
    public const array VOTES = ['' => 'Any vote', 'rating' => 'An answer to the rating question', 'times' => 'Votes on several posts'];

    /** @var array<string, string> when a person came back, by `when` */
    public const array RETURNS = ['' => 'Any later day', 'next' => 'The next day', 'within' => 'Within some days', 'on' => 'On one day', 'since' => 'From one day on', 'between' => 'Between two days'];

    /** @var array<string, string> what was done after a result, by `did` */
    public const array AFTER_RESULT = ['' => 'Did anything', 'post' => 'Went to a post', 'feed' => 'Went to the feed', 'page' => 'Went to a page', 'next_game' => 'Went for the next game', 'replay' => 'Played again', 'share' => 'Shared the result'];

    /**
     * What a step can be narrowed to that the form holds as it was saved, as
     * text: the others (a rating, several votes, a duel won, the days of a
     * return) each have a choice of their own.
     */
    private const array TEXT = ['post', 'game', 'version', 'trigger', 'medal', 'level', 'days', 'did', 'at', 'key'];

    /** @var StepDraft a step of no type, with the numbers its steppers begin at */
    private const array BLANK = ['type' => '', 'post' => '', 'game' => '', 'version' => '', 'kind' => '', 'times' => '3', 'trigger' => '', 'medal' => '', 'level' => '', 'days' => '3', 'did' => '', 'at' => '1', 'won' => '', 'key' => '', 'when' => '', 'from' => '2', 'to' => '7'];

    /** @return StepDraft */
    public static function blank(FunnelStepType $type): array
    {
        return [...self::BLANK, 'type' => $type->value];
    }

    /**
     * The step with another type, what both can be narrowed to kept: a post,
     * a game and its version.
     *
     * @param  StepDraft  $draft
     * @return StepDraft
     */
    public static function retyped(array $draft, FunnelStepType $type): array
    {
        $kept = array_intersect(['post', 'game', 'version'], FunnelStep::refinements($type));

        return [...self::blank($type), ...array_intersect_key($draft, array_flip($kept))];
    }

    /** @return StepDraft */
    public static function of(FunnelStep $step): array
    {
        $saved = $step->toArray();
        $draft = self::blank($step->type);

        foreach (array_intersect(self::TEXT, FunnelStep::refinements($step->type)) as $name) {
            if (isset($saved[$name])) {
                $draft[$name] = (string) $saved[$name];
            }
        }

        if (isset($saved['rating'])) {
            $draft['kind'] = 'rating';
        } elseif ($step->times() > 1) {
            [$draft['kind'], $draft['times']] = ['times', (string) $step->times()];
        }

        if (isset($saved['won'])) {
            $draft['won'] = '1';
        }

        if ($step->returnDays() !== null) {
            [$from, $to] = $step->returnDays();
            $draft['when'] = match (true) {
                $to === null => $from === 1 ? '' : 'since',
                $from === $to => $from === 1 ? 'next' : 'on',
                default => $from === 1 ? 'within' : 'between',
            };
            $draft['from'] = $from === 1 ? $draft['from'] : (string) $from;
            $draft['to'] = $to === null || $draft['when'] === 'next' ? $draft['to'] : (string) $to;
        }

        return $draft;
    }

    /**
     * The step as FunnelStep::fromArray() reads it: what its type can be
     * narrowed to alone.
     *
     * @param  StepDraft  $draft
     * @return array<string, string|bool>
     */
    public static function saved(array $draft): array
    {
        $type = FunnelStepType::tryFrom($draft['type']);

        if ($type === null) {
            return ['type' => ''];
        }

        $read = [
            ...$draft,
            'rating' => $draft['kind'] === 'rating',
            'times' => $draft['kind'] === 'times' ? $draft['times'] : '',
            'won' => $draft['won'] === '1',
            'from_day' => match ($draft['when']) {
                'next' => '1',
                'on', 'since', 'between' => $draft['from'],
                default => '',
            },
            'to_day' => match ($draft['when']) {
                'next' => '1',
                'on' => $draft['from'],
                'within', 'between' => $draft['to'],
                default => '',
            },
        ];

        return ['type' => $type->value, ...array_filter(
            array_intersect_key($read, array_flip(FunnelStep::refinements($type))),
            fn (string|bool $value): bool => $value !== '' && $value !== false,
        )];
    }

    /**
     * A step as the form holds it, whatever the browser sent.
     *
     * @return StepDraft
     */
    public static function tidy(mixed $draft): array
    {
        $draft = is_array($draft) ? $draft : [];
        $text = fn (string $name): string => is_string($draft[$name] ?? null) || is_int($draft[$name] ?? null) ? mb_substr((string) $draft[$name], 0, 40) : self::BLANK[$name];
        $tidy = [
            'type' => (FunnelStepType::tryFrom($text('type')) ?? FunnelStepType::Landed)->value,
            'post' => $text('post'), 'game' => $text('game'), 'version' => $text('version'), 'kind' => $text('kind'), 'times' => $text('times'),
            'trigger' => $text('trigger'), 'medal' => $text('medal'), 'level' => $text('level'), 'days' => $text('days'), 'did' => $text('did'),
            'at' => $text('at'), 'won' => $text('won'), 'key' => $text('key'), 'when' => $text('when'), 'from' => $text('from'), 'to' => $text('to'),
        ];

        return [...$tidy, 'kind' => isset(self::VOTES[$tidy['kind']]) ? $tidy['kind'] : '', 'when' => isset(self::RETURNS[$tidy['when']]) ? $tidy['when'] : ''];
    }
}
