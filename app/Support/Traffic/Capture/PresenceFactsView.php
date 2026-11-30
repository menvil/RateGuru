<?php

namespace App\Support\Traffic\Capture;

/**
 * What a visit's landing page measured (PresenceFacts, kept on its details
 * for 90 days), as lines an administrator reads beside its signs: first
 * whether the visit looks like a person's (VisitQuality), then the page —
 * on screen when it began, how long until it was and until it loaded, how
 * long on screen, the first input and how many — then the browser: time
 * zone, languages, system, screen and window, touch, cores and memory,
 * plugins, graphics, WebDriver, automation marks, BotD, a frame. A fact
 * the report left out is left out; none at all is no lines.
 */
final class PresenceFactsView
{
    /** @var array<string, string> each input kind as read */
    private const array INPUT_KINDS = ['pointer' => 'A click', 'touch' => 'A touch', 'key' => 'A key', 'wheel' => 'A scroll'];

    /** @var array<string, string> each graphics class as read */
    private const array GRAPHICS = ['hw' => 'A graphics card', 'software' => 'Drawn by software', 'none' => 'None'];

    /**
     * @param  array<string, mixed>  $presence
     * @return list<array{0: string, 1: string}> label and value
     */
    public static function lines(array $presence, bool $humanLike): array
    {
        if ($presence === []) {
            return [];
        }

        $int = fn (string $key): ?int => is_numeric($presence[$key] ?? null) ? (int) $presence[$key] : null;
        $text = fn (string $key): ?string => is_string($presence[$key] ?? null) && $presence[$key] !== '' ? $presence[$key] : null;
        $yes = fn (string $key): bool => ($presence[$key] ?? false) === true;
        $size = fn (?int $width, ?int $height): ?string => $width === null || $height === null ? null : number_format($width).' × '.number_format($height);
        $inputs = $int('inputs');
        $scripted = $int('untrusted');
        $kind = self::INPUT_KINDS[(string) ($presence['input_kind'] ?? '')] ?? null;
        $screen = array_filter([
            $size($int('screen_width'), $int('screen_height')),
            ($window = $size($int('window_width'), $int('window_height'))) === null ? null : 'window '.$window,
            ($outer = $size($int('outer_width'), $int('outer_height'))) === null ? null : 'outer '.$outer,
            is_numeric($presence['pixel_ratio'] ?? null) ? 'pixel ratio '.rtrim(rtrim(number_format((float) $presence['pixel_ratio'], 2), '0'), '.') : null,
        ]);
        $machine = array_filter([
            $int('cores') === null ? null : $int('cores').' '.($int('cores') === 1 ? 'core' : 'cores'),
            $int('memory_gb') === null ? null : $int('memory_gb').' GB',
        ]);

        return array_values(array_filter([
            ['Looks like a person', $humanLike ? 'Yes' : 'No'],
            ['On screen when it began', ($presence['visible_at_start'] ?? false) === true ? 'Yes' : 'No'],
            ['Until on screen', self::seconds($int('to_visible_ms'))],
            ['Until loaded', self::seconds($int('to_load_ms'))],
            ['On screen for', self::seconds($int('visible_ms'))],
            ['First input', $kind === null ? null : $kind.(($ms = $int('to_input_ms')) === null ? '' : ', '.self::seconds($ms).' after it was on screen')],
            ['Inputs', $inputs === null && $scripted === null ? null : implode(' · ', array_filter([
                $inputs === null ? null : number_format($inputs).' by the visitor',
                $scripted === null || $scripted === 0 ? null : number_format($scripted).' by a script',
            ]))],
            ['Input while hidden', $yes('hidden_input') ? 'Yes' : null],
            ['Time zone', $text('time_zone') === null ? null : $text('time_zone').(($offset = $int('offset_minutes')) === null ? '' : ' ('.self::offset($offset).')')],
            ['Languages', $text('languages')],
            ['System', $text('platform')],
            ['Screen', $screen === [] ? null : implode(' · ', $screen)],
            ['Touch points', $int('touch_points') === null ? null : (string) $int('touch_points')],
            ['Cores · memory', $machine === [] ? null : implode(' · ', $machine)],
            ['Plugins', $int('plugins') === null ? null : (string) $int('plugins')],
            ['Graphics', self::GRAPHICS[(string) ($presence['graphics'] ?? '')] ?? null],
            ['WebDriver', $yes('webdriver') ? 'Yes' : null],
            ['Automation marks', ($marks = $int('automation')) === null || $marks === 0 ? null : (string) $marks],
            ['BotD', $text('botd') === null ? null : ($text('botd') === 'none' ? 'No bot found' : 'A bot: '.$text('botd'))],
            ['Inside another site’s frame', $yes('framed') ? 'Yes' : null],
        ], fn (array $line): bool => $line[1] !== null && $line[1] !== ''));
    }

    private static function seconds(?int $milliseconds): ?string
    {
        return $milliseconds === null ? null : number_format($milliseconds / 1000, 1).' s';
    }

    /** A browser's getTimezoneOffset(), minutes behind UTC, as the offset it means: -60 is UTC+1. */
    private static function offset(int $minutesBehind): string
    {
        $ahead = -$minutesBehind;

        return 'UTC'.($ahead < 0 ? '−' : '+').intdiv(abs($ahead), 60).(abs($ahead) % 60 === 0 ? '' : ':'.str_pad((string) (abs($ahead) % 60), 2, '0', STR_PAD_LEFT));
    }
}
