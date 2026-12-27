<?php

namespace App\Services\Traffic\Connectors;

use App\Enums\TrafficConnectorFailure;
use App\Support\Traffic\Money\TrafficMoney;

/**
 * What a network's answer says, taken only where it says it: a row with no
 * cost, a count that is no count or an answer that holds no rows is one the
 * site doesn't understand, never nought and never a day with nothing in it —
 * stored so, it would replace the figures already kept. Each refuses with
 * `UnexpectedResponse`.
 */
final class StrictAnswer
{
    /**
     * The rows of a report or a list: an empty one is a list, anything else than rows is none.
     *
     * @return list<array<mixed>>
     *
     * @throws ConnectorException
     */
    public static function rows(mixed $rows): array
    {
        if (! is_array($rows) || array_filter($rows, 'is_array') !== $rows) {
            throw self::unexpected();
        }

        return array_values($rows);
    }

    /**
     * An amount as it is stored, zero included, given as a number or in a string.
     *
     * @throws ConnectorException
     */
    public static function amount(mixed $value): string
    {
        return is_numeric($value) ? TrafficMoney::stored($value) : throw self::unexpected();
    }

    /**
     * A campaign's daily budget: nought where the network says there is no
     * limit, by a 0 or by nothing in the field, and null where the answer has
     * no such field.
     *
     * @param  array<mixed>  $campaign
     *
     * @throws ConnectorException
     */
    public static function dailyBudget(array $campaign, string $field): ?string
    {
        return array_key_exists($field, $campaign) ? TrafficMoney::stored(self::amount($campaign[$field] ?? 0), 2) : null;
    }

    /**
     * A whole count, zero included, given as a number or in a string.
     *
     * @throws ConnectorException
     */
    public static function count(mixed $value): int
    {
        $count = is_numeric($value) ? (float) $value : -1.0;

        if ($count < 0 || is_infinite($count) || floor($count) !== $count) {
            throw self::unexpected();
        }

        return (int) $count;
    }

    /**
     * An ID — a campaign's, a site's, a zone's — given as a number or as a string with something in it.
     *
     * @throws ConnectorException
     */
    public static function id(mixed $value): string
    {
        return is_int($value) || (is_string($value) && trim($value) !== '') ? trim((string) $value) : throw self::unexpected();
    }

    /**
     * The site or the zone a row of a report by it names: nothing where the
     * row leaves it blank, as for traffic of no known place, whose cost is
     * then its campaign's. A row without the field isn't one by it.
     *
     * @param  array<mixed>  $row
     *
     * @throws ConnectorException
     */
    public static function place(array $row, string $field): string
    {
        $place = array_key_exists($field, $row) ? $row[$field] ?? '' : null;

        return is_string($place) && trim($place) === '' ? '' : self::id($place);
    }

    private static function unexpected(): ConnectorException
    {
        return new ConnectorException(TrafficConnectorFailure::UnexpectedResponse);
    }
}
