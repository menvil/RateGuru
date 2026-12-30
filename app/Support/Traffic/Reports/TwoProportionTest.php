<?php

namespace App\Support\Traffic\Reports;

/**
 * Whether one version of a game brings more accounts per new paid visitor
 * than another: a two-proportion z-test, with the confidence that the
 * difference is real. Too early with fewer than 10 accounts on either; a
 * leader from 95 % confidence; ahead, not sure yet, from 80 %, with how many
 * visitors each would need to be sure; else no clear difference.
 */
final class TwoProportionTest
{
    public const int MIN_ACCOUNTS = 10;

    private const float SURE = 0.95;

    /** How many of either kind both sides together would give each, for the test to hold. */
    private const int MIN_EXPECTED = 5;

    /** @return array{verdict: string, confidence: float|null, needed: int|null} verdict: too_early, leader, ahead or no_difference */
    public static function compare(int $nA, int $xA, int $nB, int $xB): array
    {
        if (! self::enoughToCompare($xA, $xB) || $nA <= 0 || $nB <= 0) {
            return ['verdict' => 'too_early', 'confidence' => null, 'needed' => null];
        }

        $rA = $xA / $nA;
        $rB = $xB / $nB;
        $confidence = self::confidence($nA, $xA, $nB, $xB);
        $needed = $rA === $rB ? null : (int) ceil(7.84 * ($rA * (1 - $rA) + $rB * (1 - $rB)) / (($rA - $rB) ** 2));

        return [
            'verdict' => match (true) {
                $confidence >= self::SURE => 'leader',
                $confidence >= 0.80 => 'ahead',
                default => 'no_difference',
            },
            'confidence' => $confidence,
            'needed' => $needed,
        ];
    }

    /**
     * Whether versions have what a comparison of them needs, by the accounts
     * each brought: MIN_ACCOUNTS on every one; too early otherwise.
     */
    public static function enoughToCompare(int ...$accounts): bool
    {
        return $accounts !== [] && min($accounts) >= self::MIN_ACCOUNTS;
    }

    /**
     * Whether two shares differ by more than chance alone would make them,
     * with the confidence a leader needs. By how many there are to take a
     * share of, not by how many got there: a share that fell to nothing is
     * told as well. False while there are too few to tell.
     */
    public static function differ(int $nA, int $xA, int $nB, int $xB): bool
    {
        if ($nA <= 0 || $nB <= 0) {
            return false;
        }

        [$all, $got] = [$nA + $nB, $xA + $xB];

        // In whole numbers, so that exactly as many as it takes are enough.
        return min($nA, $nB) * min($got, $all - $got) >= self::MIN_EXPECTED * $all && self::confidence($nA, $xA, $nB, $xB) >= self::SURE;
    }

    /** How sure it is that the shares are not the same, from 0 to 1. */
    private static function confidence(int $nA, int $xA, int $nB, int $xB): float
    {
        $pooled = ($xA + $xB) / ($nA + $nB);
        $error = sqrt($pooled * (1 - $pooled) * (1 / $nA + 1 / $nB));

        return self::erf(($error > 0 ? abs($xA / $nA - $xB / $nB) / $error : 0.0) / M_SQRT2);
    }

    /** The error function, by Abramowitz and Stegun 7.1.26 (error below 1.5e-7). */
    public static function erf(float $x): float
    {
        $sign = $x < 0 ? -1 : 1;
        $x = abs($x);
        $t = 1 / (1 + 0.3275911 * $x);
        $y = 1 - (((((1.061405429 * $t - 1.453152027) * $t) + 1.421413741) * $t - 0.284496736) * $t + 0.254829592) * $t * exp(-$x * $x);

        return $sign * $y;
    }
}
