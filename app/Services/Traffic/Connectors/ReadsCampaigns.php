<?php

namespace App\Services\Traffic\Connectors;

use App\Enums\TrafficCampaignDetail;

interface ReadsCampaigns
{
    /**
     * What the network's API says of a campaign: only this is read and shown
     * as the network's, and the rest is the administrator's to type in — so
     * `campaigns()` gives back nothing that isn't listed here.
     *
     * @return list<TrafficCampaignDetail>
     */
    public function campaignDetails(): array;

    /**
     * @param  list<string>  $campaignIds
     * @return list<NetworkCampaign>
     *
     * @throws ConnectorException
     */
    public function campaigns(ConnectorSession $session, array $campaignIds): array;
}
