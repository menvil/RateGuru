<?php

namespace App\Services\Traffic\Connectors;

use App\Enums\TrafficBlockLevel;
use App\Enums\TrafficCampaignDetail;
use App\Enums\TrafficConnectionStatus;
use App\Enums\TrafficConnector;
use App\Models\TrafficApiConnection;

/**
 * The connector for a network — the one place that names its class — with
 * what it blocks, what it says of a campaign and whether it has been checked on a real account
 * (config/traffic_presets.php, "connectors"): an unverified one may read,
 * never block by itself.
 */
final class ConnectorRegistry
{
    public function connector(TrafficConnector $connector): TrafficNetworkConnector
    {
        return match ($connector) {
            TrafficConnector::PopAds => app(PopAdsConnector::class),
            TrafficConnector::PopCash => app(PopCashConnector::class),
            // TrafficFactory's public settings (GET /network/settings) have blocking and statistics by domain switched off.
            TrafficConnector::ExoClick => new ExadsConnector($connector, 'https://api.exoclick.com/v2', bySite: true),
            TrafficConnector::TrafficFactory => new ExadsConnector($connector, 'https://api.trafficfactory.com/v2', bySite: false),
            TrafficConnector::Adnium => new AdniumConnector($connector, 'https://api.adnium.com/v1'),
            TrafficConnector::AdZumo => new AdniumConnector($connector, 'https://api.adzumo.net/v1'),
            TrafficConnector::TrafficStars => app(TrafficStarsConnector::class),
            TrafficConnector::Kadam => app(KadamConnector::class),
            TrafficConnector::TrafficJunky => app(TrafficJunkyConnector::class),
            TrafficConnector::JuicyAds => app(JuicyAdsConnector::class),
            TrafficConnector::TrafficHaus => app(TrafficHausConnector::class),
            TrafficConnector::Adsterra => app(AdsterraConnector::class),
            TrafficConnector::Mondiad => app(MondiadConnector::class),
            TrafficConnector::ReachEffect => new GoAdServerConnector($connector, 'https://panel.reacheffect.com'),
            TrafficConnector::AdOperator => app(AdOperatorConnector::class),
            TrafficConnector::Clickadu => app(ClickaduConnector::class),
            TrafficConnector::HilltopAds => app(HilltopAdsConnector::class),
            TrafficConnector::PushHouse => app(PushHouseConnector::class),
            TrafficConnector::Youtarget => app(YoutargetConnector::class),
            TrafficConnector::AdMaven => app(AdMavenConnector::class),
            TrafficConnector::Adexium => app(AdexiumConnector::class),
            TrafficConnector::EvaDav => app(EvaDavConnector::class),
            TrafficConnector::RichAds => app(RichAdsConnector::class),
            TrafficConnector::BidVertiser => app(BidVertiserConnector::class),
            TrafficConnector::TrafficShop => app(TrafficShopConnector::class),
            TrafficConnector::EroAdvertising => app(EroAdvertisingConnector::class),
            TrafficConnector::MyBid => app(MyBidConnector::class),
            TrafficConnector::RollerAds => app(RollerAdsConnector::class),
            TrafficConnector::Galaksion => app(GalaksionConnector::class),
            TrafficConnector::PropellerAds => app(PropellerAdsConnector::class),
            TrafficConnector::Adcash => app(AdcashConnector::class),
            TrafficConnector::ClickAdilla => new ClickAdillaConnector('https://core.clickadilla.com/api/v1'),
            TrafficConnector::Onclicka => new ClickAdillaConnector('https://core.onclicka.com/api/v1'),
            TrafficConnector::TwinRed => app(TwinRedConnector::class),
            TrafficConnector::AdsCompass => app(AdsCompassConnector::class),
            TrafficConnector::Clickaine => app(ClickaineConnector::class),
            // The version is the one each network's own help of the API is written for.
            TrafficConnector::Yeesshh => new AdKernelConnector($connector, 'https://login.yeesshh.com/advertiser', version: 6),
            TrafficConnector::EZmob => new AdKernelConnector($connector, 'https://adk.ezmob.com/advertiser', version: 4),
            TrafficConnector::TrafficHunt => app(TrafficHuntConnector::class),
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

        return $network instanceof EditsBlockLists || $network instanceof ReplacesBlockLists ? $network->blockLevels() : [];
    }

    /** Whether a block replaces a list no call of the network's API shows: it takes the administrator's word first (TrafficApiConnection::$may_replace_block_lists). */
    public function replacesListsUnread(TrafficConnector $connector): bool
    {
        $network = $this->connector($connector);

        return $network instanceof ReplacesBlockLists && ! $network instanceof ReadsBlockLists;
    }

    /** @return list<TrafficCampaignDetail> what the network's API says of a campaign; nothing for a connector that reads none */
    public function campaignDetails(TrafficConnector $connector): array
    {
        $network = $this->connector($connector);

        return $network instanceof ReadsCampaigns ? $network->campaignDetails() : [];
    }

    /** @return list<TrafficCampaignDetail> what a source's network reports of its campaigns now; nothing without a connection that works */
    public function reportedBy(?TrafficApiConnection $connection): array
    {
        return $connection?->status === TrafficConnectionStatus::Connected ? $this->campaignDetails($connection->connector) : [];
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
