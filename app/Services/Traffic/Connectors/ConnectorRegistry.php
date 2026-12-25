<?php

namespace App\Services\Traffic\Connectors;

use App\Enums\TrafficBlockLevel;
use App\Enums\TrafficConnector;

/**
 * The connector for a network — the one place that names its class — with
 * what it blocks and whether it has been checked on a real account
 * (config/traffic_presets.php, "connectors"): an unverified one may read,
 * never block by itself.
 */
final class ConnectorRegistry
{
    public function connector(TrafficConnector $connector): TrafficNetworkConnector
    {
        return match ($connector) {
            TrafficConnector::PopAds => app(PopAdsConnector::class),
            // TrafficFactory's public settings (GET /network/settings) have blocking and statistics by domain switched off.
            TrafficConnector::ExoClick => new ExadsConnector($connector, 'https://api.exoclick.com/v2', bySite: true),
            TrafficConnector::TrafficFactory => new ExadsConnector($connector, 'https://api.trafficfactory.com/v2', bySite: false),
        };
    }

    public function verified(TrafficConnector $connector): bool
    {
        return ConnectorDescription::of($connector)->verified;
    }

    /** @return list<TrafficBlockLevel> what the network's API can block; none for a connector that edits no block list */
    public function blockLevels(TrafficConnector $connector): array
    {
        $network = $this->connector($connector);

        return $network instanceof EditsBlockLists ? $network->blockLevels() : [];
    }

    /**
     * What the connector a preset names can block, for the source made from
     * the preset; null for a preset without a connector.
     *
     * @param  array<string, mixed>  $preset
     * @return list<TrafficBlockLevel>|null
     */
    public function blockLevelsOfPreset(array $preset): ?array
    {
        $connector = TrafficConnector::tryFrom((string) ($preset['connector'] ?? ''));

        return $connector === null ? null : $this->blockLevels($connector);
    }
}
