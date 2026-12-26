<?php

namespace App\Services\Traffic\Connectors;

use App\Enums\TrafficConnector;

/**
 * A connector as config/traffic_presets.php, "connectors", describes it:
 * its name and what it promises, whether it was checked on a real account,
 * what the administrator types to connect it, the time zone the network's
 * days are counted in, how often its network is asked, for how many days'
 * spend at most, how often about one campaign's block list, and how long its
 * key lives. PresetSchema holds the file to all of it.
 */
final readonly class ConnectorDescription
{
    /** How often a network is asked where its description doesn't say. */
    private const int SYNC_EVERY_MINUTES = 5;

    /** @param  list<array{key: string, label: string, help: string}>  $credentials */
    public function __construct(
        public string $name,
        public string $promise,
        public bool $verified,
        public array $credentials,
        public string $reportsIn,
        public int $syncEveryMinutes,
        public ?int $daysATurn,
        public ?int $blockListsEveryMinutes,
        public ?int $keyLivesDays,
    ) {}

    public static function of(TrafficConnector $connector): self
    {
        $described = (array) config('traffic_presets.connectors.'.$connector->value, []);

        return new self(
            (string) ($described['name'] ?? $connector->label().' API'),
            str_replace(':site', site_name(), (string) ($described['promise'] ?? '')),
            (bool) ($described['verified'] ?? false),
            array_values((array) ($described['credentials'] ?? [])),
            (string) ($described['reports_in'] ?? 'UTC'),
            (int) ($described['sync_every_minutes'] ?? self::SYNC_EVERY_MINUTES),
            isset($described['days_a_turn']) ? (int) $described['days_a_turn'] : null,
            isset($described['block_lists_every_minutes']) ? (int) $described['block_lists_every_minutes'] : null,
            isset($described['key_lives_days']) ? (int) $described['key_lives_days'] : null,
        );
    }
}
