<?php

/*
 * Ad network presets for Growth → Traffic sources: data, not code
 * (docs/architecture/traffic.md, "Presets"). A preset fills a new source
 * with the network's link tokens, its postback address and what is still to
 * fill in; the source keeps a copy, so a later change here never touches
 * it. Only the labels — name, formats, whether it takes adult sites
 * (`adult_sites`, yes where not said), what to fill in, the window note and
 * what the network's API offers — are read live. A new network gets a
 * preset once someone has set it up and checked it with a test postback;
 * an API connector is code of its own, described at the end of this file.
 *
 * Every value is a literal; PresetSchema checks the whole file.
 */

return [

    'presets' => [

        'adcash' => [
            'name' => 'Adcash',
            'link_key' => 'adc',
            'adult_sites' => false,
            'formats' => ['Popunder', 'In-page push', 'Interstitial', 'Banner', 'Video'],
            'connector' => 'adcash',
            'network_api' => 'statistics and zones to exclude',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => '',
            'reporting_timezone' => 'Europe/Paris',
            // [redirection_cost] is the price of the click, or of the one impression that brought the visit.
            'cost_unit' => 'click',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '[clickid]', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '[campaign]', 'note' => ''],
                // The zone alone, as its statistics by zone name it: [zone] brings the system and the browser with it.
                ['kind' => 'zone', 'label' => 'Zone ID', 'param' => 'zone', 'token' => '[mzone]', 'note' => ''],
                ['kind' => 'creative', 'label' => 'Creative', 'param' => 'creative', 'token' => '[ban]', 'note' => ''],
                ['kind' => 'cost', 'label' => 'Click cost', 'param' => 'cost', 'token' => '[redirection_cost]', 'note' => 'Not on CPA campaigns'],
            ],
            'postback' => [
                'url_template' => 'https://www.pixelhere.com/et/event.php?advertiser=…&id={goal_code}&cid={click_id}&value={value}&tid={conversion_id}',
                'response_rules' => [],
                'otherwise' => 'ok',
            ],
            'fill' => 'Your advertiser ID in the postback address, in place of …, and a goal’s ID for each postback: Tracking → Goals shows both in the goal’s tracking code. Open the account in US dollars, not euros. Adcash is closing its adult traffic: don’t advertise an adult site there.',
            'custom' => false,
        ],

        'adexium' => [
            'name' => 'Adexium',
            'link_key' => 'adex',
            'formats' => ['Popunder', 'In-page push', 'Push', 'Telegram Mini Apps', 'Telegram bot', 'iMe Messenger'],
            'connector' => 'adexium',
            'network_api' => 'statistics and blacklists',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => '',
            'reporting_timezone' => 'UTC',
            // [CPC_PRICE] is the bid for one click, a popunder being one.
            'cost_unit' => 'click',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '[CLICK_ID]', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '[CAMPAIGN_ID]', 'note' => ''],
                // The site and its placement in one code: no token brings the site alone.
                ['kind' => 'site', 'label' => 'Source ID', 'param' => 'site', 'token' => '[SOURCE_ID]', 'note' => 'The site and its placement in one code'],
                ['kind' => 'creative', 'label' => 'Creative', 'param' => 'creative', 'token' => '[CREATIVE_ID]', 'note' => ''],
                ['kind' => 'cost', 'label' => 'Click cost', 'param' => 'cost', 'token' => '[CPC_PRICE]', 'note' => 'Your bid for one click or popunder; 0 on Telegram'],
            ],
            'postback' => [
                'url_template' => 'https://go.atechspace.live/conversion?click_id={click_id}&event_type=level1&key=…&payout={value}',
                'response_rules' => [],
                'otherwise' => 'ok',
            ],
            'fill' => 'Your postback key in the postback address, in place of …, from the Tracking page in Adexium. It counts one conversion a click on each level: a second postback rule takes event_type=level2 in place of level1. Its rules on adult content disagree — the help allows it on adult placements, the terms (9.2) prohibit it: get your manager’s word before you pay.',
            'custom' => false,
        ],

        'admaven' => [
            'name' => 'AdMaven',
            'link_key' => 'maven',
            'formats' => ['Popunder', 'Push', 'In-page push', 'Interstitial', 'Content locker'],
            'connector' => 'admaven',
            'network_api' => 'statistics and blacklists',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => '',
            'reporting_timezone' => 'UTC',
            // {:cost} is the price of the one click or view, never of a thousand.
            'cost_unit' => 'click',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '{:click_id}', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '{:campaign_id}', 'note' => ''],
                ['kind' => 'site', 'label' => 'Source ID', 'param' => 'site', 'token' => '{:source_id}', 'note' => ''],
                ['kind' => 'zone', 'label' => 'Sub-source ID', 'param' => 'zone', 'token' => '{:sub_source_id}', 'note' => ''],
                ['kind' => 'creative', 'label' => 'Creative', 'param' => 'creative', 'token' => '{:creative_id}', 'note' => ''],
                ['kind' => 'cost', 'label' => 'Click cost', 'param' => 'cost', 'token' => '{:cost}', 'note' => 'Price of one click or view'],
            ],
            'postback' => [
                'url_template' => 'https://pixel-maven.com/pixel?info=…&unique_req={click_id}&value={value}',
                'response_rules' => [],
                'otherwise' => 'ok',
            ],
            'fill' => 'Your account’s number, in place of … in the postback address: AdMaven shows the whole address under Profile → Tracking URL → Other. Check that it starts like the one filled in here. Its terms refuse “sexually explicit” content: ask your manager about a site with nudity before you pay.',
            'custom' => false,
        ],

        'adnium' => [
            'name' => 'Adnium',
            'link_key' => 'adn',
            'formats' => ['Popunder', 'Banner', 'Video'],
            'connector' => 'adnium',
            'network_api' => 'statistics and sites to exclude',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => '',
            'reporting_timezone' => 'UTC',
            // {cost} is what the impression cost, on popunders alone, where one impression is one visit.
            'cost_unit' => 'click',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '{conversion}', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '{campaign}', 'note' => ''],
                ['kind' => 'site', 'label' => 'Site ID', 'param' => 'site', 'token' => '{site}', 'note' => ''],
                ['kind' => 'zone', 'label' => 'Ad zone ID', 'param' => 'zone', 'token' => '{adzone}', 'note' => ''],
                ['kind' => 'creative', 'label' => 'Creative', 'param' => 'creative', 'token' => '{banner}', 'note' => ''],
                ['kind' => 'cost', 'label' => 'Click cost', 'param' => 'cost', 'token' => '{cost}', 'note' => 'Popunders only'],
            ],
            'postback' => [
                'url_template' => 'https://api.adnium.com/v1/advertiser/conversion/add/?token=…&atrack={click_id}&amount={value}',
                // Adnium answers 200 to a call it refuses too: {"error":1,"message":"…"}.
                'response_rules' => [
                    ['outcome' => 'rejected', 'match' => 'contains', 'text' => '"error":1'],
                    ['outcome' => 'rejected', 'match' => 'contains', 'text' => '"error": 1'],
                ],
                'otherwise' => 'ok',
            ],
            'fill' => 'Your API key in the postback address, in place of … — the same key the API is connected with, from My Profile → API → Generate. Adnium fills in the click cost on popunders only.',
            'custom' => false,
        ],

        'adoperator' => [
            'name' => 'AdOperator',
            'link_key' => 'adop',
            'formats' => ['Popunder', 'Push', 'In-page push'],
            'connector' => 'adoperator',
            'network_api' => 'statistics and subid blacklists',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => '',
            'reporting_timezone' => 'UTC',
            // {bid} is the price of a click, and of a popunder's one view, which is one visit.
            'cost_unit' => 'click',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '{conversion}', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '{campaign}', 'note' => ''],
                ['kind' => 'site', 'label' => 'Subid (source)', 'param' => 'site', 'token' => '{subid}', 'note' => ''],
                ['kind' => 'cost', 'label' => 'Click cost', 'param' => 'cost', 'token' => '{bid}', 'note' => 'Price of the click'],
            ],
            'postback' => [
                'url_template' => 'https://s2s.adoperator.com/conversion?c={click_id}&value={value}',
                // AdOperator answers 200 to a call it refuses too, with this word first.
                'response_rules' => [
                    ['outcome' => 'rejected', 'match' => 'contains', 'text' => 'Invalid:'],
                ],
                'otherwise' => 'ok',
            ],
            'fill' => 'Nothing: the postback address is the same for every account. If you send AdOperator more than one event, add &id= to each address with the ID of a goal of its own, from Conversion Tracking.',
            'custom' => false,
        ],

        'adscompass' => [
            'name' => 'AdsCompass',
            'link_key' => 'adsc',
            'formats' => ['Popunder', 'Push', 'In-page push', 'Native', 'Banner', 'Video', 'Telegram Mini Apps'],
            'connector' => 'adscompass',
            'network_api' => 'statistics and source blacklists',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => '',
            'reporting_timezone' => 'UTC',
            'cost_unit' => 'click',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '{CLICK_ID}', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '{CAMPAIGN_ID}', 'note' => ''],
                ['kind' => 'site', 'label' => 'Source ID', 'param' => 'site', 'token' => '{SOURCE_ID}', 'note' => ''],
                ['kind' => 'creative', 'label' => 'Creative', 'param' => 'creative', 'token' => '{CREATIVE_ID}', 'note' => ''],
                ['kind' => 'cost', 'label' => 'Click cost', 'param' => 'cost', 'token' => '{PRICE}', 'note' => 'Of the click on popunder and push, of the impression on the rest'],
            ],
            'postback' => [
                'url_template' => 'https://clickco.net/sst?clickid={click_id}&price={value}',
                'response_rules' => [],
                'otherwise' => 'ok',
            ],
            'fill' => 'Nothing, if the postback address on the Tracker page in AdsCompass, ready to copy there, is at clickco.net too: the panel fills its domain in, so take the one it shows. AdsCompass takes adult offers “with limits on how explicit the creative can be”, while its terms let it refuse pornography: ask your manager about a site with nudity before you pay.',
            'custom' => false,
        ],

        'adsterra' => [
            'name' => 'Adsterra',
            'link_key' => 'adst',
            'formats' => ['Popunder', 'Social bar', 'Native', 'Banner'],
            'connector' => 'adsterra',
            'network_api' => 'statistics and blacklists',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => '',
            'reporting_timezone' => 'UTC',
            // ##COST_CPC## is the price of a click, and on a CPM campaign of one impression: one popunder impression is one visit.
            'cost_unit' => 'click',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '##SUB_ID_SHORT(action)##', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '##CAMPAIGN_ID##', 'note' => ''],
                ['kind' => 'site', 'label' => 'Site (Adsterra zone)', 'param' => 'site', 'token' => '##ZONE_ID##', 'note' => ''],
                // Adsterra's statistics and blacklists go by the placement alone.
                ['kind' => 'zone', 'label' => 'Placement', 'param' => 'zone', 'token' => '##PLACEMENT_ID##', 'note' => ''],
                ['kind' => 'creative', 'label' => 'Creative', 'param' => 'creative', 'token' => '##BANNER_ID##', 'note' => ''],
                ['kind' => 'cost', 'label' => 'Click cost', 'param' => 'cost', 'token' => '##COST_CPC##', 'note' => 'CPC and CPM campaigns'],
            ],
            'postback' => [
                'url_template' => 'https://www.pbterra.com/name/…/at?subid_short={click_id}',
                'response_rules' => [],
                'otherwise' => 'ok',
            ],
            'fill' => 'Your Adsterra username in the postback address, in place of … (it is case-sensitive). Adsterra reads atpay as what you pay it for a conversion, not what the conversion is worth to you, so the address leaves it out: on a CPA campaign, add &atpay= with your CPA price, never {value}.',
            'custom' => false,
        ],

        'adzumo' => [
            'name' => 'AdZumo',
            'link_key' => 'adz',
            'formats' => ['Popunder', 'Banner', 'Native', 'Push', 'In-page push', 'Video'],
            'connector' => 'adzumo',
            'network_api' => 'statistics and sites to exclude',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => '',
            'reporting_timezone' => 'UTC',
            // The software Adnium runs on: {cost} is what the impression cost, on popunders alone, where one impression is one visit.
            'cost_unit' => 'click',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '{conversion}', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '{campaign}', 'note' => ''],
                ['kind' => 'site', 'label' => 'Site ID', 'param' => 'site', 'token' => '{site}', 'note' => ''],
                ['kind' => 'zone', 'label' => 'Ad zone ID', 'param' => 'zone', 'token' => '{adzone}', 'note' => ''],
                ['kind' => 'creative', 'label' => 'Creative', 'param' => 'creative', 'token' => '{banner}', 'note' => ''],
                ['kind' => 'cost', 'label' => 'Click cost', 'param' => 'cost', 'token' => '{cost}', 'note' => 'Popunders only'],
            ],
            'postback' => [
                'url_template' => 'https://api.adzumo.net/v1/advertiser/conversion/add/?token=…&atrack={click_id}&amount={value}',
                // AdZumo answers 200 to a call it refuses too: {"error":1,"message":"…"}.
                'response_rules' => [
                    ['outcome' => 'rejected', 'match' => 'contains', 'text' => '"error":1'],
                    ['outcome' => 'rejected', 'match' => 'contains', 'text' => '"error": 1'],
                ],
                'otherwise' => 'ok',
            ],
            'fill' => 'Your API key in the postback address, in place of … — the same key the API is connected with, from your profile → API Settings. AdZumo takes calls, postbacks among them, only from the addresses listed there: add this server’s IP address first. It fills in the click cost on popunders only.',
            'custom' => false,
        ],

        'bidvertiser' => [
            'name' => 'BidVertiser',
            'link_key' => 'bdv',
            'formats' => ['Popunder', 'Direct', 'Push', 'Native'],
            'connector' => 'bidvertiser',
            'network_api' => 'statistics and source blacklists',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => '',
            'reporting_timezone' => 'UTC',
            // {BV_BID} is the campaign's bid, and each visit is charged by it.
            'cost_unit' => 'click',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '{BV_CLICKID}', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '{BV_CAMPID}', 'note' => ''],
                ['kind' => 'site', 'label' => 'Source ID', 'param' => 'site', 'token' => '{BV_SRCID}', 'note' => ''],
                ['kind' => 'cost', 'label' => 'Bid', 'param' => 'cost', 'token' => '{BV_BID}', 'note' => 'Your bid for one visit: shares a campaign’s day out among its clicks'],
            ],
            'postback' => [
                'url_template' => 'https://secure.bidvertiser.com/performance/pc.dbm?ver=1.0&AID=…&CLICKID={click_id}&revenue={value}',
                'response_rules' => [],
                'otherwise' => 'ok',
            ],
            'fill' => 'Your account’s AID, in the postback address, in place of …: Global Postback in BidVertiser’s Campaign menu shows it once you activate it; and an API key. BidVertiser’s API says what a campaign cost a day, never a source: a day is shared out among the campaign’s clicks by the bid each carries. Explicit pages may be advertised on its adult Popunder and Direct campaigns only.',
            'custom' => false,
        ],

        'clickadilla' => [
            'name' => 'ClickAdilla',
            'link_key' => 'adilla',
            'formats' => ['Popunder', 'In-page push', 'Push', 'Native', 'Banner', 'Video', 'Tab-direct link', 'Interstitial'],
            'connector' => 'clickadilla',
            'network_api' => 'statistics and spots to block',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => '',
            'reporting_timezone' => 'UTC',
            // [PRICE] is for a thousand impressions, as popunders are sold, and for one click on a CPC campaign.
            'cost_unit' => 'cpm',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '[CLICK_ID]', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '[CAMPAIGN_ID]', 'note' => ''],
                // The site's domain: its statistics name a site by nothing else.
                ['kind' => 'site', 'label' => 'Site', 'param' => 'site', 'token' => '[DOMAIN]', 'note' => 'Its domain'],
                ['kind' => 'zone', 'label' => 'Spot ID', 'param' => 'zone', 'token' => '[SPOT_ID]', 'note' => ''],
                ['kind' => 'creative', 'label' => 'Creative', 'param' => 'creative', 'token' => '[POPUNDER_CREATIVE_ID]', 'note' => 'Popunders only: other formats have a token of their own'],
                ['kind' => 'cost', 'label' => 'Bid', 'param' => 'cost', 'token' => '[PRICE]', 'note' => 'Your price for 1,000 impressions; on a CPC campaign, for one click'],
            ],
            'postback' => [
                'url_template' => 'https://tracking.clickadilla.com/in/postbacks/?token=…&campaign_id={param:campaign}&click_id={click_id}&payout={value}',
                'response_rules' => [],
                'otherwise' => 'ok',
            ],
            'fill' => 'Your token in the postback address, in place of …: Tracking → Conversion tracking in ClickAdilla shows the whole address. The API token is another one. ClickAdilla tells several steps of a campaign apart by a number: with a second postback rule, add &conversion_id=1 to the address of the first and &conversion_id=2 to the second’s. Its rules let only visitors confirmed as adults see explicit content: ask your manager about a site with nudity before you pay.',
            'custom' => false,
        ],

        'clickadu' => [
            'name' => 'Clickadu',
            'link_key' => 'cadu',
            'formats' => ['Popunder', 'In-page push', 'Instant text message', 'Skim', 'Video', 'Banner'],
            'connector' => 'clickadu',
            'network_api' => 'statistics and zone blacklists',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => '',
            'reporting_timezone' => 'UTC',
            // {cost} is the price of one impression, not of a thousand, and one popunder impression is one visit.
            'cost_unit' => 'click',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '${SUBID}', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '{campaignid}', 'note' => ''],
                ['kind' => 'zone', 'label' => 'Zone ID', 'param' => 'zone', 'token' => '{zoneid}', 'note' => ''],
                ['kind' => 'creative', 'label' => 'Creative', 'param' => 'creative', 'token' => '{bannerid}', 'note' => ''],
                ['kind' => 'cost', 'label' => 'Click cost', 'param' => 'cost', 'token' => '{cost}', 'note' => 'Price of one impression, on SmartCPM and CPM campaigns'],
            ],
            'postback' => [
                'url_template' => 'https://sconvtrk.com/conversion/…/?visitor_id={click_id}&aid=…',
                'response_rules' => [],
                'otherwise' => 'ok',
            ],
            'fill' => 'The hash and aid from the tracker postback under Tracking in Clickadu. Clickadu takes no value, so postbacks only say that the step happened.',
            'custom' => false,
        ],

        'clickaine' => [
            'name' => 'Clickaine',
            'link_key' => 'caine',
            'formats' => ['Popunder', 'Native', 'Spotlight bar', 'Skim', 'Banner', 'Pre-roll', 'Video slider'],
            'connector' => 'clickaine',
            'network_api' => 'statistics and blacklists',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => '',
            'reporting_timezone' => 'UTC',
            // Popunders are sold by the thousand. {cost} is left out: the panel gives an example of it (0.001) and never says of how many impressions it is the price.
            'cost_unit' => 'cpm',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '{clickid}', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '{campaignId}', 'note' => ''],
                ['kind' => 'site', 'label' => 'Host ID (source)', 'param' => 'site', 'token' => '{hostId}', 'note' => ''],
                ['kind' => 'creative', 'label' => 'Creative', 'param' => 'creative', 'token' => '{creativeId}', 'note' => ''],
            ],
            'postback' => [
                // `cost` here is what the conversion is worth, not what the click cost.
                'url_template' => 'https://api.clickaine.com/v2/postback?clickid={click_id}&cost={value}',
                'response_rules' => [],
                'otherwise' => 'ok',
            ],
            'fill' => 'An API key; the postback address is the same for every account. An identity check comes before the first deposit.',
            'custom' => false,
        ],

        'eroadvertising' => [
            'name' => 'EroAdvertising',
            'link_key' => 'ero',
            'formats' => ['Popunder', 'Redirect', 'Banner', 'Native', 'Video', 'Full page'],
            'connector' => 'eroadvertising',
            'network_api' => 'statistics and ad space block filters',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => '',
            'reporting_timezone' => 'Europe/Amsterdam',
            // {paid} is a price without a unit, says EroAdvertising: no click brings one.
            'cost_unit' => 'cpm',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '{tracking}', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '{campaignid}', 'note' => ''],
                ['kind' => 'site', 'label' => 'Site ID', 'param' => 'site', 'token' => '{domainid}', 'note' => ''],
                ['kind' => 'zone', 'label' => 'Ad space ID', 'param' => 'zone', 'token' => '{spaceid}', 'note' => ''],
                ['kind' => 'creative', 'label' => 'Creative', 'param' => 'creative', 'token' => '{adid}', 'note' => ''],
            ],
            'postback' => [
                'url_template' => 'https://go.easrv.cl/conversion.go?pid=…&cid={click_id}&conv_type={goal_code}&amount=',
                'response_rules' => [],
                'otherwise' => 'ok',
            ],
            'fill' => 'Your PID, in the postback address, in place of …, and the conversion type of each postback (a, b, …) as its goal ID: Advertiser → Tracking → Conversion tracking → More Info of each goal shows both. The address leaves the amount empty, as EroAdvertising’s own does: put {value} after amount= only once its manager says your account takes one. And an API hash, which your account manager gives. Open the account in US dollars: one in euros can’t be connected.',
            'custom' => false,
        ],

        'evadav' => [
            'name' => 'EvaDav',
            'link_key' => 'evadav',
            'formats' => ['Popunder', 'Push', 'In-page push', 'Native', 'Banner'],
            'connector' => 'evadav',
            'network_api' => 'statistics and source blacklists',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => '',
            'reporting_timezone' => 'UTC',
            'cost_unit' => 'click',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '{CLICKID}', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '{CAMPAIGN_ID}', 'note' => ''],
                ['kind' => 'site', 'label' => 'Zone ID', 'param' => 'site', 'token' => '{ZONE_ID}', 'note' => 'The publisher, as s123'],
                ['kind' => 'zone', 'label' => 'Source ID', 'param' => 'zone', 'token' => '{SOURCE_ID}', 'note' => 'The publisher’s source, as s123_abc'],
                ['kind' => 'creative', 'label' => 'Creative', 'param' => 'creative', 'token' => '{CREATIVE_ID}', 'note' => ''],
                ['kind' => 'cost', 'label' => 'Click cost', 'param' => 'cost', 'token' => '{COST}', 'note' => 'Your bid'],
            ],
            'postback' => [
                'url_template' => 'https://evadav.com/phpb?goal=1&click_id={click_id}&payout={value}',
                'response_rules' => [],
                'otherwise' => 'ok',
            ],
            'fill' => 'Nothing in the postback address. EvaDav counts two goals of a campaign apart: a second postback rule takes goal=2 in place of goal=1. An API key comes from your EvaDav manager alone. Its rules prohibit any material with nudity: get the manager’s word on the site in writing before you pay.',
            'custom' => false,
        ],

        'exoclick' => [
            'name' => 'ExoClick',
            'link_key' => 'exo',
            'formats' => ['Popunder', 'Native', 'Push', 'Banner', 'In-page'],
            'connector' => 'exoclick',
            'network_api' => 'statistics and blacklists',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => 'ExoClick keeps a goal’s conversion window at 24 hours unless you raise it: set it to the source’s window under Campaigns → Conversions Tracking.',
            'reporting_timezone' => 'America/New_York',
            'cost_unit' => 'click',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '{conversions_tracking}', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '{campaign_id}', 'note' => ''],
                // The site's domain, not {site_id}: ExoClick's statistics name a site by its domain, and block it by its domain.
                ['kind' => 'site', 'label' => 'Site', 'param' => 'site', 'token' => '{src_hostname}', 'note' => ''],
                ['kind' => 'zone', 'label' => 'Zone ID', 'param' => 'zone', 'token' => '{zone_id}', 'note' => ''],
                ['kind' => 'creative', 'label' => 'Creative', 'param' => 'creative', 'token' => '{variation_id}', 'note' => ''],
                ['kind' => 'cost', 'label' => 'Click cost', 'param' => 'cost', 'token' => '{actual_cost}', 'note' => 'Spend per click'],
            ],
            'postback' => [
                'url_template' => 'https://s.magsrv.com/tag.php?goal={goal_code}&tag={click_id}&value={value}',
                // ExoClick answers 200 to everything: the body says what happened.
                'response_rules' => [
                    ['outcome' => 'ok', 'match' => 'equals', 'text' => 'OK'],
                    ['outcome' => 'duplicate', 'match' => 'contains', 'text' => 'already been notified'],
                    ['outcome' => 'rejected', 'match' => 'contains', 'text' => 'Conversion window is not respected'],
                    ['outcome' => 'rejected', 'match' => 'contains', 'text' => 'Tag is invalid'],
                    ['outcome' => 'rejected', 'match' => 'contains', 'text' => 'No tag data'],
                    ['outcome' => 'rejected', 'match' => 'contains', 'text' => 'Goal ID is invalid'],
                    ['outcome' => 'rejected', 'match' => 'contains', 'text' => 'No Goal ID'],
                ],
                'otherwise' => 'retry',
            ],
            'fill' => 'A goal ID for each postback, from Campaigns → Conversions Tracking (set the goal to Dynamic value so it takes the worth), and an API token.',
            'custom' => false,
        ],

        'ezmob' => [
            'name' => 'EZmob',
            'link_key' => 'ezmob',
            'formats' => ['Popunder', 'Direct click', 'Push', 'In-page push'],
            'connector' => 'ezmob',
            'network_api' => 'statistics and SubID blacklists',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => '',
            'reporting_timezone' => 'America/Los_Angeles',
            // {bid} is the price of the click, a popunder being one.
            'cost_unit' => 'click',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '{conversion}', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '{campaign}', 'note' => ''],
                ['kind' => 'site', 'label' => 'Feed ID', 'param' => 'site', 'token' => '{pubfeed}', 'note' => ''],
                // Both, as its blacklists name a SubID: another feed may have the same one.
                ['kind' => 'zone', 'label' => 'SubID', 'param' => 'zone', 'token' => '{pubfeed}.{subid}', 'note' => 'The feed’s, as 1011.abc'],
                ['kind' => 'creative', 'label' => 'Creative', 'param' => 'creative', 'token' => '{banner}', 'note' => ''],
                ['kind' => 'cost', 'label' => 'Click cost', 'param' => 'cost', 'token' => '{bid}', 'note' => ''],
            ],
            'postback' => [
                'url_template' => 'https://s2s.ezmob.com/?clickid={click_id}&payout={value}',
                'response_rules' => [],
                'otherwise' => 'ok',
            ],
            'fill' => 'Nothing in the postback address. EZmob asks for one postback a conversion: a second rule adds &goal= and the event’s name to its address. Its API is opened on request, by the account manager or support. Buy banners and video in a source of their own: the API’s report doesn’t hold them. Its terms let it refuse adult content: get the manager’s word on the site before you pay.',
            'custom' => false,
        ],

        'galaksion' => [
            'name' => 'Galaksion',
            'link_key' => 'gal',
            'adult_sites' => false,
            'formats' => ['Popunder', 'Native', 'Push', 'On-page notification', 'Interstitial'],
            'connector' => 'galaksion',
            'network_api' => 'statistics and zone blacklists',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => '',
            // Not published: a guess.
            'reporting_timezone' => 'UTC',
            'cost_unit' => 'click',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '{click_id}', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '{cid}', 'note' => ''],
                ['kind' => 'zone', 'label' => 'Zone ID', 'param' => 'zone', 'token' => '{zoneid}', 'note' => ''],
                ['kind' => 'creative', 'label' => 'Creative', 'param' => 'creative', 'token' => '{creative_id}', 'note' => ''],
                ['kind' => 'cost', 'label' => 'Click cost', 'param' => 'cost', 'token' => '{cost}', 'note' => 'Price per click'],
            ],
            'postback' => [
                // `cost` here is what the conversion is worth, not what the click cost.
                'url_template' => 'https://postback.report/postback?cid=…&click_id={click_id}&cost={value}',
                'response_rules' => [],
                'otherwise' => 'ok',
            ],
            'fill' => 'The cid of the postback address Galaksion shows you, in place of …, and an API key made in your account. Galaksion counts one conversion a click unless told otherwise: for a second rule add &event=registration (or deposit, purchase, subscription, login) and &rebill=1 to its address. It refuses adult sites.',
            'custom' => false,
        ],

        'hilltopads' => [
            'name' => 'HilltopAds',
            'link_key' => 'hilltop',
            'formats' => ['Popunder', 'In-page push', 'Video', 'Banner'],
            'connector' => 'hilltopads',
            'network_api' => 'statistics and blacklists',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => '',
            'reporting_timezone' => 'UTC',
            // {{price}} is the price of one impression, and one popunder impression is one visit; of one click where the campaign pays by the click.
            'cost_unit' => 'click',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '{{ctoken}}', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '{{campaignid}}', 'note' => ''],
                ['kind' => 'zone', 'label' => 'Zone ID', 'param' => 'zone', 'token' => '{{zoneid}}', 'note' => ''],
                ['kind' => 'creative', 'label' => 'Creative', 'param' => 'creative', 'token' => '{{adid}}', 'note' => ''],
                ['kind' => 'cost', 'label' => 'Click cost', 'param' => 'cost', 'token' => '{{price}}', 'note' => 'Price of one impression, or of one click'],
            ],
            'postback' => [
                'url_template' => 'https://trackhta.com/close/?token={click_id}&price={value}&currency=USD&advertiserid=…',
                'response_rules' => [],
                'otherwise' => 'ok',
            ],
            'fill' => 'Your advertiser ID in the postback address, in place of …. A postback without a goal is the conversion HilltopAds optimises by, and bills a CPA campaign by: on such a campaign take &price={value} out, and give every other rule a goal of its own, as &goal=halfway. An adults-only site has to be advertised through the non-mainstream channels.',
            'custom' => false,
        ],

        'juicyads' => [
            'name' => 'JuicyAds',
            'link_key' => 'juicy',
            'formats' => ['Banner', 'Popunder', 'Native'],
            'connector' => 'juicyads',
            'network_api' => 'statistics for popunders only',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => '',
            'reporting_timezone' => 'America/New_York',
            // {dynamicBID} is the price of the one click, or the one popunder, that came.
            'cost_unit' => 'click',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '{dynamicS2S}', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '{dynamicCMP}', 'note' => ''],
                ['kind' => 'site', 'label' => 'Site ID', 'param' => 'site', 'token' => '{dynamicSITE}', 'note' => ''],
                ['kind' => 'zone', 'label' => 'Zone ID', 'param' => 'zone', 'token' => '{dynamicZNE}', 'note' => 'Banners only'],
                ['kind' => 'creative', 'label' => 'Creative', 'param' => 'creative', 'token' => '{dynamicIMG}', 'note' => 'Banners only'],
                ['kind' => 'cost', 'label' => 'Click cost', 'param' => 'cost', 'token' => '{dynamicBID}', 'note' => 'Price of one click, or of one popunder'],
            ],
            'postback' => [
                'url_template' => '',
                'response_rules' => [],
                'otherwise' => 'ok',
            ],
            'fill' => 'The postback address from a campaign’s Performance Tracking → S2S Postbacks (popunders and banners have one each), with {click_id} after s2s= and {value} after amount=, and an API key. JuicyAds’ API knows popunder campaigns only: give banners and native ads a source of their own, leave its API unconnected and count its spend by the price in each click. A banner campaign bought by the thousand impressions passes the price of one impression, not of a click: type its spend in.',
            'custom' => false,
        ],

        'kadam' => [
            'name' => 'Kadam',
            'link_key' => 'kadam',
            'formats' => ['Popunder', 'Push', 'In-page push', 'Native', 'Banner', 'Video'],
            'connector' => 'kadam',
            'network_api' => 'statistics and site blacklists',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => '',
            'reporting_timezone' => 'UTC',
            'cost_unit' => 'click',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '{click_id}', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '{campaign_id}', 'note' => ''],
                ['kind' => 'site', 'label' => 'Site ID', 'param' => 'site', 'token' => '{site_id}', 'note' => ''],
                ['kind' => 'creative', 'label' => 'Creative', 'param' => 'creative', 'token' => '{ad_id}', 'note' => ''],
                ['kind' => 'cost', 'label' => 'Click cost', 'param' => 'cost', 'token' => '{cpc}', 'note' => 'Spend per click'],
            ],
            'postback' => [
                // Without a key of its own a second conversion of a click isn't counted.
                'url_template' => 'https://kdtrk.net/ru/postback/?data={click_id}&cost={value}&currency=USD&key={conversion_id}',
                // Kadam answers 200 to a click it doesn't know too: the body says it failed.
                'response_rules' => [
                    ['outcome' => 'rejected', 'match' => 'equals', 'text' => 'failed'],
                ],
                'otherwise' => 'ok',
                'test_note' => 'Kadam answers “failed” to any click ID it did not issue, so Send test always comes back rejected. Check the rule with an ad’s test conversion in Kadam or a real click: its postback shows as delivered in Logs → Postbacks.',
            ],
            'fill' => 'An API token, from Profile and settings in Kadam; the postback address needs nothing more. On a CPA Target campaign with “Receive conversion cost from postback” ticked, Kadam bids up to the value sent: leave it unticked, or take &cost={value} out of the address.',
            'custom' => false,
        ],

        'mondiad' => [
            'name' => 'Mondiad',
            'link_key' => 'mond',
            'formats' => ['Popunder', 'Push', 'In-page push', 'Native', 'Banner', 'Interstitial'],
            'connector' => 'mondiad',
            'network_api' => 'statistics, zone and SubID blacklists',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => '',
            'reporting_timezone' => 'UTC',
            // [bid] is the price of a click, and of a popunder's one impression, which is one visit.
            'cost_unit' => 'click',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '[clickid]', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '[campaignid]', 'note' => ''],
                // Mondiad's zone is a website and its SubIDs are the ad zones of one: a site and its zones here.
                ['kind' => 'site', 'label' => 'Zone ID (a website)', 'param' => 'site', 'token' => '[zoneid]', 'note' => ''],
                ['kind' => 'zone', 'label' => 'SubID (its ad zone)', 'param' => 'zone', 'token' => '[subid]', 'note' => ''],
                ['kind' => 'creative', 'label' => 'Creative', 'param' => 'creative', 'token' => '[creativeid]', 'note' => ''],
                ['kind' => 'cost', 'label' => 'Click cost', 'param' => 'cost', 'token' => '[bid]', 'note' => 'Popunders and CPC campaigns'],
            ],
            'postback' => [
                'url_template' => 'https://postback.mondiad.com/track?uid=…&clickid={click_id}&payout={value}',
                'response_rules' => [],
                'otherwise' => 'ok',
            ],
            'fill' => 'Your user ID in the postback address, in place of …: Mondiad shows the whole address under Conversion Tracking → Custom integration.',
            'custom' => false,
        ],

        'mybid' => [
            'name' => 'MyBid',
            'link_key' => 'mybid',
            'formats' => ['Popunder', 'In-page push', 'Push', 'Native', 'Banner', 'Video'],
            'connector' => 'mybid',
            'network_api' => 'statistics and source black lists',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => '',
            'reporting_timezone' => 'UTC',
            // No price among the tokens it documents; an opened popunder is a click.
            'cost_unit' => 'click',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '{%click_id%}', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '{%campaign_id%}', 'note' => ''],
                ['kind' => 'site', 'label' => 'Source ID', 'param' => 'site', 'token' => '{%source_id%}', 'note' => ''],
            ],
            'postback' => [
                'url_template' => 'https://postback.mb-d.com/api/v1/postback?click_id={click_id}&goal_id={goal_code}&cost={value}',
                'response_rules' => [],
                'otherwise' => 'ok',
            ],
            'fill' => 'A goal ID for each postback, from the Goals tab in MyBid (set the goal’s value type to Dynamic so it takes the worth), and an API key. Take the longest life for the key, 6 months: with a shorter one MyBid stops answering before the site warns you.',
            'custom' => false,
        ],

        'onclicka' => [
            'name' => 'Onclicka',
            'link_key' => 'onclicka',
            'formats' => ['Popunder', 'In-page push', 'Push', 'Native', 'Banner', 'Video', 'Tab-direct link', 'Interstitial', 'Telegram Mini Apps'],
            'connector' => 'onclicka',
            'network_api' => 'statistics and spots to block',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => '',
            'reporting_timezone' => 'UTC',
            // [PRICE] is for a thousand impressions, as popunders are sold, and for one click on a CPC campaign.
            'cost_unit' => 'cpm',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '[CLICK_ID]', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '[CAMPAIGN_ID]', 'note' => ''],
                // The site's domain: its statistics name a site by nothing else.
                ['kind' => 'site', 'label' => 'Site', 'param' => 'site', 'token' => '[DOMAIN]', 'note' => 'Its domain'],
                // Left out of Onclicka's own list of tokens, but trackers' templates for it have it, as ClickAdilla's list does.
                ['kind' => 'zone', 'label' => 'Spot ID', 'param' => 'zone', 'token' => '[SPOT_ID]', 'note' => ''],
                ['kind' => 'creative', 'label' => 'Creative', 'param' => 'creative', 'token' => '[POPUNDER_CREATIVE_ID]', 'note' => 'Popunders only: other formats have a token of their own'],
                ['kind' => 'cost', 'label' => 'Bid', 'param' => 'cost', 'token' => '[PRICE]', 'note' => 'Your price for 1,000 impressions; on a CPC campaign, for one click'],
            ],
            'postback' => [
                'url_template' => 'https://tracking.onclicka.com/in/postbacks/?token=…&campaign_id={param:campaign}&click_id={click_id}&payout={value}',
                'response_rules' => [],
                'otherwise' => 'ok',
            ],
            'fill' => 'Your token in the postback address, in place of …: Tracking → Conversion tracking in Onclicka shows the whole address, which should start like the one filled in here. The API token is another one. Onclicka tells several steps of a campaign apart by a number: with a second postback rule, add &conversion_id=1 to the address of the first and &conversion_id=2 to the second’s. It calls its traffic mainstream on one page and sells the sites of an adult network on another: get your manager’s word on an adult site in writing before you pay.',
            'custom' => false,
        ],

        'popads' => [
            'name' => 'PopAds',
            'link_key' => 'pop',
            'formats' => ['Popunder'],
            'connector' => 'popads',
            'network_api' => 'statistics and blacklists',
            'attribution_days' => 2,
            'click_id_ttl_hours' => 48,
            'window_note' => 'PopAds keeps a click ID for about 48 hours, so a postback later than that is lost. Keep the window at 2 days or less.',
            'reporting_timezone' => 'UTC',
            // [BID] is the price of one impression, and one popunder impression is one visit.
            'cost_unit' => 'click',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '[IMPRESSIONID]', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '[CAMPAIGNID]', 'note' => ''],
                ['kind' => 'site', 'label' => 'Website ID', 'param' => 'site', 'token' => '[WEBSITEID]', 'note' => ''],
                ['kind' => 'cost', 'label' => 'Click cost', 'param' => 'cost', 'token' => '[BID]', 'note' => 'Price of one impression'],
            ],
            'postback' => [
                'url_template' => 'https://serve.popads.net/cpixel.php?s2s=1&aid=…&id={click_id}&value={value}',
                // PopAds answers 200 with an empty body; an error code comes only in this header.
                'response_rules' => [
                    ['outcome' => 'rejected', 'match' => 'header', 'text' => 'X-PopAds-EC'],
                ],
                'otherwise' => 'ok',
                // PopAds answers every unknown impression ID, and so Send test's made-up one, with
                // X-PopAds-EC: InvalidEnvironmentException…, whatever the aid: only a real click's postback checks it.
                'test_note' => 'PopAds refuses any click ID it did not issue, so Send test always comes back rejected, even with a wrong aid. Check the rule with a real click: its postback shows as delivered in Logs → Postbacks.',
            ],
            'fill' => 'Your account’s aid from Conversions → Pixels and Postbacks, in the postback address.',
            'custom' => false,
        ],

        'popcash' => [
            'name' => 'PopCash',
            'link_key' => 'pcash',
            'formats' => ['Popunder'],
            'connector' => 'popcash',
            'network_api' => 'statistics and blacklists',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => '',
            'reporting_timezone' => 'UTC',
            // [bid] is the price of one visitor.
            'cost_unit' => 'click',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '[clickid]', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '[campaignid]', 'note' => ''],
                ['kind' => 'site', 'label' => 'Website ID', 'param' => 'site', 'token' => '[siteid]', 'note' => ''],
                ['kind' => 'cost', 'label' => 'Click cost', 'param' => 'cost', 'token' => '[bid]', 'note' => 'Price of one visitor'],
            ],
            'postback' => [
                'url_template' => 'https://ct.popcash.net/click?aid=…&type=1&clickid={click_id}&payout={value}',
                'response_rules' => [],
                'otherwise' => 'ok',
            ],
            'fill' => 'Your account’s aid, in the postback address: PopCash’s Conversion Tracker page shows it in the Main Postback URL. PopCash counts two events of a visit apart: a second postback rule takes type=2 in place of type=1.',
            'custom' => false,
        ],

        'propellerads' => [
            'name' => 'PropellerAds',
            'link_key' => 'prop',
            'adult_sites' => false,
            'formats' => ['Popunder', 'Push', 'In-page push', 'Interstitial'],
            'connector' => 'propellerads',
            'network_api' => 'statistics and zone blacklists',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => '',
            // Its panel counts days in EST unless asked otherwise; its API is asked for UTC ones.
            'reporting_timezone' => 'UTC',
            'cost_unit' => 'click',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '${SUBID}', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '{campaign_id}', 'note' => ''],
                ['kind' => 'zone', 'label' => 'Zone ID', 'param' => 'zone', 'token' => '{zone_id}', 'note' => ''],
                ['kind' => 'creative', 'label' => 'Creative', 'param' => 'creative', 'token' => '{bannerid}', 'note' => ''],
                ['kind' => 'cost', 'label' => 'Click cost', 'param' => 'cost', 'token' => '{cost}', 'note' => 'Spend per click'],
            ],
            'postback' => [
                'url_template' => 'https://ad.propellerads.com/conversion.php?aid=…&pid=&tid=…&visitor_id={click_id}&payout={value}',
                'response_rules' => [],
                'otherwise' => 'ok',
            ],
            'fill' => 'aid and tid, shown filled in on the Tracking tab of PropellerAds, and an API token. The tokens are spelled as its help lists them; some trackers write {zoneid} and {campaignid}, and the link check shows which arrive. PropellerAds counts three events of a click apart: a second postback rule takes &goal=2, a third &goal=3. It refuses adult sites.',
            'custom' => false,
        ],

        'pushhouse' => [
            'name' => 'Push.House',
            'link_key' => 'phouse',
            'formats' => ['Push', 'In-page push', 'Popunder'],
            'connector' => 'pushhouse',
            'network_api' => 'statistics and lists of sites to block',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => '',
            'reporting_timezone' => 'UTC',
            'cost_unit' => 'click',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '{click_id}', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '{camp}', 'note' => ''],
                ['kind' => 'site', 'label' => 'Site ID', 'param' => 'site', 'token' => '{site}', 'note' => ''],
                ['kind' => 'cost', 'label' => 'Click cost', 'param' => 'cost', 'token' => '{price}', 'note' => 'Price of the click'],
            ],
            'postback' => [
                'url_template' => 'https://api.push.house/v1/postback?click_id={click_id}&cost={value}',
                'response_rules' => [],
                'otherwise' => 'ok',
            ],
            'fill' => 'Nothing in the postback address: it is the same for every account. To block sites from here, give each campaign an audience with a black list in Push.House (Audiences) first. Its FAQ takes links to adult sites, though no adult creatives, and its older rules take neither: ask before you pay.',
            'custom' => false,
        ],

        'reacheffect' => [
            'name' => 'ReachEffect',
            'link_key' => 'reach',
            'formats' => ['Popunder', 'Push', 'In-page push', 'Native', 'Banner', 'Interstitial'],
            'connector' => 'reacheffect',
            'network_api' => 'statistics, source and ad zone filters',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => '',
            // Not published: the zone the reference of the software it runs on shows. The API names it, and the connector holds it to this one.
            'reporting_timezone' => 'Europe/Amsterdam',
            // {paid} is what this click, or this impression, cost.
            'cost_unit' => 'click',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '{tracking}', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '{campaignid}', 'note' => ''],
                ['kind' => 'site', 'label' => 'Source ID (SubID)', 'param' => 'site', 'token' => '{subid}', 'note' => ''],
                ['kind' => 'zone', 'label' => 'Ad zone ID', 'param' => 'zone', 'token' => '{spaceid}', 'note' => ''],
                ['kind' => 'creative', 'label' => 'Creative', 'param' => 'creative', 'token' => '{adid}', 'note' => ''],
                ['kind' => 'cost', 'label' => 'Click cost', 'param' => 'cost', 'token' => '{paid}', 'note' => 'Price of the click or impression'],
            ],
            'postback' => [
                'url_template' => 'https://go1.reacheffecti.work/conversion.go?pid=…&cid={click_id}&conv_type={goal_code}&amount={value}',
                // ReachEffect answers 200 to a call it can't use too, with this one word.
                'response_rules' => [
                    ['outcome' => 'rejected', 'match' => 'equals', 'text' => 'Error'],
                ],
                'otherwise' => 'ok',
            ],
            'fill' => 'Your account ID in the postback address, in place of …, and for each postback the letter of its conversion type (a, b, c…) as the goal code. Both are in the address ReachEffect shows under Tracking → Conversion Tracking → More Info, once the type is active: use its host too, if it isn’t the one filled in here.',
            'custom' => false,
        ],

        'richads' => [
            'name' => 'RichAds',
            'link_key' => 'rich',
            'formats' => ['Popunder', 'Push', 'In-page push', 'Banner', 'Native', 'Pre-roll'],
            'connector' => 'richads',
            'network_api' => 'statistics and blacklists',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => '',
            'reporting_timezone' => 'UTC',
            'cost_unit' => 'click',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '[CLICK_ID]', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '[CAMPAIGN_ID]', 'note' => ''],
                ['kind' => 'site', 'label' => 'Site ID', 'param' => 'site', 'token' => '[SITE_ID]', 'note' => ''],
                ['kind' => 'creative', 'label' => 'Creative', 'param' => 'creative', 'token' => '[CREATIVE_ID]', 'note' => ''],
                // Popunders' own, [CPV_PRICE], is the price of one in RichAds' help and of a thousand in its FAQ.
                ['kind' => 'cost', 'label' => 'Click cost', 'param' => 'cost', 'token' => '[BID_PRICE]', 'note' => 'Push and in-page push only'],
            ],
            'postback' => [
                'url_template' => 'https://us.ahows.co/log?action=conversion&key={click_id}&price={value}',
                'response_rules' => [],
                'otherwise' => 'ok',
            ],
            'fill' => 'Nothing in the postback address, but check that it starts like the one in the Tracking block of a campaign in RichAds. RichAds counts an approved conversion apart: a second postback rule takes action=conversion1. A popunder’s click carries no price: its cost comes through the API. The API key comes from your RichAds manager. Its terms (9.2) forbid pornographic material and its rules ask adult products for age verification: get the manager’s word before you pay.',
            'custom' => false,
        ],

        'rollerads' => [
            'name' => 'RollerAds',
            'link_key' => 'roll',
            'adult_sites' => false,
            'formats' => ['Popunder', 'Push', 'In-page push', 'Direct click'],
            'connector' => 'rollerads',
            'network_api' => 'statistics, feed and zone blacklists',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => '',
            'reporting_timezone' => 'UTC',
            'cost_unit' => 'click',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '{clickId}', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '{campaignId}', 'note' => ''],
                // Spend comes by zone alone; a campaign blocks feeds and zones, a list each.
                ['kind' => 'site', 'label' => 'Feed ID', 'param' => 'site', 'token' => '{feedId}', 'note' => ''],
                ['kind' => 'zone', 'label' => 'Zone ID', 'param' => 'zone', 'token' => '{zoneId}', 'note' => ''],
                ['kind' => 'creative', 'label' => 'Creative', 'param' => 'creative', 'token' => '{creativeId}', 'note' => ''],
                ['kind' => 'cost', 'label' => 'Click cost', 'param' => 'cost', 'token' => '{cost}', 'note' => 'Spend per click'],
            ],
            'postback' => [
                'url_template' => 'https://trk.roller.ad/conversion/aid/…/…?click_id={click_id}&goal=1',
                'response_rules' => [],
                'otherwise' => 'ok',
            ],
            'fill' => 'Your account number and tracking key in the postback address, in place of the two …: RollerAds shows the whole address under Campaigns → Tracking. Its help says it takes a payout too, without naming the parameter: ask your account manager, and add it with {value}. RollerAds counts three events of a click apart: a second postback rule takes goal=2 in place of goal=1, a third goal=3. It refuses adult sites.',
            'custom' => false,
        ],

        'trafficfactory' => [
            'name' => 'TrafficFactory',
            'link_key' => 'tf',
            'formats' => ['Popunder', 'Banner', 'Native', 'Pre-roll'],
            'connector' => 'trafficfactory',
            'network_api' => 'statistics and zone blacklists',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => 'TrafficFactory keeps a goal’s conversion window at 24 hours unless you raise it: set it to the source’s window where you set up the goal.',
            'reporting_timezone' => 'America/New_York',
            'cost_unit' => 'click',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '{conversions_tracking}', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '{campaign_id}', 'note' => ''],
                ['kind' => 'site', 'label' => 'Site ID', 'param' => 'site', 'token' => '{site_id}', 'note' => ''],
                ['kind' => 'zone', 'label' => 'Zone ID', 'param' => 'zone', 'token' => '{zone_id}', 'note' => ''],
                ['kind' => 'creative', 'label' => 'Creative', 'param' => 'creative', 'token' => '{variation_id}', 'note' => ''],
                ['kind' => 'cost', 'label' => 'Click cost', 'param' => 'cost', 'token' => '{actual_cost}', 'note' => 'Spend per click'],
            ],
            'postback' => [
                // Its host as TrafficFactory's public settings name it, `s.` before it as ExoClick's: the panel shows the one to use.
                'url_template' => 'https://s.tf4srv.com/tag.php?goal={goal_code}&tag={click_id}&value={value}',
                // The software ExoClick runs on: 200 to everything, and the body says what happened.
                'response_rules' => [
                    ['outcome' => 'ok', 'match' => 'equals', 'text' => 'OK'],
                    ['outcome' => 'duplicate', 'match' => 'contains', 'text' => 'already been notified'],
                    ['outcome' => 'rejected', 'match' => 'contains', 'text' => 'Conversion window is not respected'],
                    ['outcome' => 'rejected', 'match' => 'contains', 'text' => 'Tag is invalid'],
                    ['outcome' => 'rejected', 'match' => 'contains', 'text' => 'No tag data'],
                    ['outcome' => 'rejected', 'match' => 'contains', 'text' => 'Goal ID is invalid'],
                    ['outcome' => 'rejected', 'match' => 'contains', 'text' => 'No Goal ID'],
                    ['outcome' => 'rejected', 'match' => 'contains', 'text' => 'Goal value is invalid'],
                ],
                'otherwise' => 'retry',
            ],
            'fill' => 'A goal ID for each postback, from Conversion Tracking (set the goal to a dynamic value so it takes the worth), and an API token. Check that the postback address shown there starts like the one filled in here. TrafficFactory’s rules refuse free tube sites, OnlyFans and deepfake products: ask before you pay.',
            'custom' => false,
        ],

        'traffichaus' => [
            'name' => 'TrafficHaus',
            'link_key' => 'haus',
            'formats' => ['Popunder', 'Banner', 'Native', 'Video', 'Push'],
            'connector' => 'traffichaus',
            'network_api' => 'statistics by campaign',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => '',
            'reporting_timezone' => 'America/Los_Angeles',
            // A bid is for a thousand impressions unless a campaign is bought by the click.
            'cost_unit' => 'cpm',
            // TrafficHaus publishes no token of its links.
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '', 'note' => 'Needed for spend: its token, or the campaign’s ID typed into its own link'],
                ['kind' => 'site', 'label' => 'Site ID', 'param' => 'site', 'token' => '', 'note' => ''],
                ['kind' => 'zone', 'label' => 'Zone ID', 'param' => 'zone', 'token' => '', 'note' => ''],
            ],
            'postback' => [
                'url_template' => '',
                'response_rules' => [],
                'otherwise' => 'ok',
            ],
            'fill' => 'The tokens of its links and its postback address, which TrafficHaus publishes nowhere: ask your account manager. Without a campaign token, end each campaign’s own link with &campaign= and its ID, since spend is read only for campaigns a click has named. Its API says what a campaign cost a day, never a site or a zone: the day is shared out evenly among the campaign’s clicks, so every site of a campaign shows the same cost per click. TrafficHaus holds landing pages to the US 2257 records law: ask what it wants of a site with users’ photos before you pay.',
            'custom' => false,
        ],

        'traffichunt' => [
            'name' => 'TrafficHunt',
            'link_key' => 'hunt',
            'formats' => ['Popunder', 'Push', 'In-page push', 'Banner', 'Native'],
            'connector' => 'traffichunt',
            'network_api' => 'statistics and ad spaces to exclude',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => '',
            // Not said of a report: the zone its panel has a campaign's hours in.
            'reporting_timezone' => 'UTC',
            // [cpc] is the price of a click, and on a popunder of the one impression that brought the visit.
            'cost_unit' => 'click',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '[txn_id]', 'note' => 'Needed for postbacks'],
                // Documented on TrafficHunt's site and left out of its panel's list of tokens: one it doesn't fill in counts as none.
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '[camp_id]', 'note' => 'Needed for spend: if clicks come without it, type the campaign’s ID in its place'],
                ['kind' => 'site', 'label' => 'Ad space ID', 'param' => 'site', 'token' => '[source_id]', 'note' => ''],
                ['kind' => 'cost', 'label' => 'Click cost', 'param' => 'cost', 'token' => '[cpc]', 'note' => 'Popunders, and campaigns paid by the click'],
            ],
            'postback' => [
                // The panel shows it with http://; the same address answers over https. What it answers isn't published.
                'url_template' => 'https://ads.traffichunt.com/adx-dir-d/servlet/WebF_AdManager.AdActionManager?nid=…&txn_id={click_id}&dp={value}',
                'response_rules' => [],
                'otherwise' => 'ok',
            ],
            'fill' => 'Your account’s number in the postback address, in place of …: TrafficHunt shows the whole address on its Conversion Pixel page, the number after nid=. [camp_id] brings the campaign by TrafficHunt’s own site, though its panel’s list of tokens leaves it out: after the first clicks, look at one with Check a link, and only if no campaign shows, type each campaign’s ID into its own link in place of [camp_id], since spend is read only for campaigns a click has named. TrafficHunt adds up the values of all the postbacks of one click. With a second postback rule, tell them apart: add &conversion_type=registration to one address, and confirm, sale or custom in its place to the others. Its API answers only the addresses it was told of: before you connect it, ask your account manager to add this server’s IP address to the whitelist.',
            'custom' => false,
        ],

        'trafficjunky' => [
            'name' => 'TrafficJunky',
            'link_key' => 'tj',
            'formats' => ['Banner', 'Native', 'Pre-roll', 'Popunder'],
            'connector' => 'trafficjunky',
            'network_api' => 'statistics by campaign',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => '',
            'reporting_timezone' => 'America/New_York',
            // TrafficJunky sells by the thousand impressions alone.
            'cost_unit' => 'cpm',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '{ACLID}', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '{CampaignID}', 'note' => ''],
                ['kind' => 'site', 'label' => 'Site name', 'param' => 'site', 'token' => '{SiteName}', 'note' => ''],
                ['kind' => 'zone', 'label' => 'Spot ID', 'param' => 'zone', 'token' => '{SpotID}', 'note' => ''],
                ['kind' => 'creative', 'label' => 'Creative', 'param' => 'creative', 'token' => '{AdID}', 'note' => ''],
                // The bid, not the price paid: what a day cost comes by campaign alone, and is shared out among its clicks by their bids.
                ['kind' => 'cost', 'label' => 'Bid', 'param' => 'cost', 'token' => '{BidValue}', 'note' => 'Your bid for 1,000 impressions: shares a campaign’s day out among its clicks'],
            ],
            'postback' => [
                'url_template' => '',
                'response_rules' => [],
                'otherwise' => 'ok',
            ],
            'fill' => 'The postback address from Tools → Conversion Tracker → View code → Postback URL, with {click_id} after aclid= and {value} after ctv=, and an API token. TrafficJunky’s API says what a campaign cost a day, never a site or a spot: a day is shared out among the campaign’s clicks by the bid each carries, or evenly when one carries none, so what a site or a spot cost is an estimate. Give spots you want to compare to the cent a campaign each.',
            'custom' => false,
        ],

        'trafficshop' => [
            'name' => 'TrafficShop',
            'link_key' => 'tshop',
            'formats' => ['Popunder', 'Skimmed', 'Banner', 'Native'],
            'connector' => 'trafficshop',
            'network_api' => 'statistics and black lists of domains',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => '',
            'reporting_timezone' => 'Europe/Amsterdam',
            // Popunders and skimmed traffic are bought by the thousand; no token brings a price.
            'cost_unit' => 'cpm',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '{s2s_token}', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '{campaign_id}', 'note' => ''],
                // Its black lists take a site's domain, its statistics count the site by its number: the click brings both.
                ['kind' => 'site', 'label' => 'Site', 'param' => 'site', 'token' => '{domain}', 'note' => 'Its domain: what TrafficShop blocks it by'],
                ['kind' => 'zone', 'label' => 'Site ID', 'param' => 'zone', 'token' => '{site_id}', 'note' => 'Needed for spend: TrafficShop counts a site by its number'],
            ],
            'postback' => [
                'url_template' => 'https://ad.trafficshop.com/track.php?track_id={goal_code}&ts_subid={click_id}&atpay={value}',
                'response_rules' => [],
                'otherwise' => 'ok',
            ],
            'fill' => 'A goal for each postback, from Manage S2S in TrafficShop: its number is track_id in the tracking code; and an API key, which TrafficShop doesn’t say where to get: ask your account manager if your account shows none. To block sites through the API, make a black list in TrafficShop and attach it to each campaign: the API adds to a list but can’t attach one.',
            'custom' => false,
        ],

        'trafficstars' => [
            'name' => 'TrafficStars',
            'link_key' => 'ts',
            'formats' => ['Popunder', 'Banner', 'Native', 'Video', 'In-page'],
            'connector' => 'trafficstars',
            'network_api' => 'statistics and blacklists',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => '',
            'reporting_timezone' => 'UTC',
            'cost_unit' => 'click',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '{click_id}', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '{campaign_id}', 'note' => ''],
                ['kind' => 'site', 'label' => 'Site ID', 'param' => 'site', 'token' => '{site_id}', 'note' => ''],
                ['kind' => 'zone', 'label' => 'Ad spot ID', 'param' => 'zone', 'token' => '{adspot_id}', 'note' => ''],
                ['kind' => 'creative', 'label' => 'Creative', 'param' => 'creative', 'token' => '{creative_id}', 'note' => ''],
                ['kind' => 'cost', 'label' => 'Click cost', 'param' => 'cost', 'token' => '{cost}', 'note' => 'CPC, CPA and dynamic CPM'],
            ],
            'postback' => [
                'url_template' => 'https://tsyndicate.com/api/v1/cpa/action?key=…&clickid={click_id}&value={value}',
                'response_rules' => [],
                'otherwise' => 'ok',
            ],
            'fill' => 'Your postback key from Goals & Postbacks → Postback, in place of …, and an API key. TrafficStars counts one conversion a click: for a second rule add &lead_code={conversion_id} to the address of each.',
            'custom' => false,
        ],

        'twinred' => [
            'name' => 'TwinRed',
            'link_key' => 'twinred',
            'formats' => ['Popunder', 'Interstitial', 'Banner', 'Pre-roll', 'Outstream video', 'Video slider'],
            'connector' => 'twinred',
            'network_api' => 'statistics by site',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => '',
            // Not published: the zone its panel shows reports in.
            'reporting_timezone' => 'UTC',
            // Sold by the thousand impressions, on some formats by the click. What {cost} brings TwinRed says only in its panel: no click brings a price.
            'cost_unit' => 'cpm',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '{transactionId}', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '{campaignId}', 'note' => ''],
                // The statistics' `source_site`, by its name; whether {source} is their `source_id` or their `source` TwinRed doesn't say.
                ['kind' => 'site', 'label' => 'Source site', 'param' => 'site', 'token' => '{sourceSite}', 'note' => ''],
                ['kind' => 'zone', 'label' => 'Source', 'param' => 'zone', 'token' => '{source}', 'note' => 'Spend comes by source site, never by this'],
                ['kind' => 'creative', 'label' => 'Creative', 'param' => 'creative', 'token' => '{creativeId}', 'note' => ''],
            ],
            'postback' => [
                // The number of a tracker, one for each event, is part of the address.
                'url_template' => 'https://ad.twinrdengine.com/conversion/{goal_code}?id={click_id}&cv={value}',
                'response_rules' => [],
                'otherwise' => 'ok',
            ],
            'fill' => 'A tracker for each postback, its number as the goal ID: make it under Manage Trackers in TwinRed with “Allow dynamic conversion value” ticked, or the value is ignored; the number stands after /conversion/ in its postback URL. And an API key. A click brings no price, so without the API type the spend in. TwinRed may ask for the US records of performers’ ages (2257): ask what that means for users’ photos before you pay.',
            'custom' => false,
        ],

        'yeesshh' => [
            'name' => 'Yeesshh',
            'link_key' => 'yeesshh',
            'formats' => ['Popunder', 'New tab', 'Redirect'],
            'connector' => 'yeesshh',
            'network_api' => 'statistics and SubID blocklists',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => '',
            'reporting_timezone' => 'America/Los_Angeles',
            // {bid} is what the visit cost.
            'cost_unit' => 'click',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '{conversion}', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '{campaign}', 'note' => ''],
                ['kind' => 'site', 'label' => 'Feed ID', 'param' => 'site', 'token' => '{pubfeed}', 'note' => ''],
                // Both, as its blocklists name a SubID: another feed may have the same one.
                ['kind' => 'zone', 'label' => 'SubID', 'param' => 'zone', 'token' => '{pubfeed}.{subid}', 'note' => 'The feed’s, as 1011.abc'],
                ['kind' => 'creative', 'label' => 'Creative', 'param' => 'creative', 'token' => '{banner}', 'note' => ''],
                ['kind' => 'cost', 'label' => 'Click cost', 'param' => 'cost', 'token' => '{bid}', 'note' => ''],
            ],
            'postback' => [
                'url_template' => 'https://xml.yeesshh.com/conversion?c={click_id}&value={value}',
                'response_rules' => [],
                'otherwise' => 'ok',
            ],
            'fill' => 'Nothing in the postback address: check it against the one a campaign shows as Conversion Postback URL. Yeesshh counts conversions only on a campaign with a goal of its own. Its agreement forbids “certain sexually oriented materials” without saying which: ask your manager about the site before you pay.',
            'custom' => false,
        ],

        'youtarget' => [
            'name' => 'Youtarget',
            'link_key' => 'youtarget',
            'formats' => ['Popunder', 'Push', 'Native', 'Banner', 'Video'],
            'connector' => 'youtarget',
            'network_api' => 'statistics and zone blacklists',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => '',
            'reporting_timezone' => 'UTC',
            // {cpc} is the price of the click, and on a popunder that pays by impressions the price of one, which is one visit.
            'cost_unit' => 'click',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '{click_id}', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '{campaign}', 'note' => ''],
                ['kind' => 'zone', 'label' => 'Zone ID', 'param' => 'zone', 'token' => '{zone_id}', 'note' => ''],
                ['kind' => 'creative', 'label' => 'Creative', 'param' => 'creative', 'token' => '{creative}', 'note' => ''],
                ['kind' => 'cost', 'label' => 'Click cost', 'param' => 'cost', 'token' => '{cpc}', 'note' => 'Popunders, and campaigns that pay by the click'],
            ],
            'postback' => [
                'url_template' => 'https://postback.events/?postback_id=…&click_id={click_id}&event_type=accept&cur=usd&payout={value}',
                'response_rules' => [],
                'otherwise' => 'ok',
            ],
            'fill' => 'The postback_id of an integration, from Conversions → Integrations → Create integration (Your own option, in USD), in place of …. Make every campaign in the Adult category, which can’t be changed later: for adult pages in any other, Youtarget blocks the account and keeps its balance.',
            'custom' => false,
        ],

        'custom' => [
            'name' => 'Other ad network',
            'link_key' => '',
            'formats' => ['Any network without a preset'],
            'connector' => null,
            'network_api' => '',
            'attribution_days' => 7,
            'click_id_ttl_hours' => null,
            'window_note' => '',
            'reporting_timezone' => 'UTC',
            'cost_unit' => 'click',
            'link_params' => [
                ['kind' => 'click', 'label' => 'Click ID', 'param' => 'cid', 'token' => '', 'note' => 'Needed for postbacks'],
                ['kind' => 'campaign', 'label' => 'Campaign', 'param' => 'campaign', 'token' => '', 'note' => ''],
                ['kind' => 'site', 'label' => 'Site ID', 'param' => 'site', 'token' => '', 'note' => ''],
            ],
            'postback' => [
                'url_template' => '',
                'response_rules' => [],
                'otherwise' => 'ok',
            ],
            'fill' => 'The network’s token for each parameter and its postback address. Its help pages or support list them.',
            'custom' => true,
        ],

    ],

    /*
     * The networks whose API RateGuru can talk to, each described here and
     * nowhere else (docs/architecture/traffic.md, "Adding a network"):
     *
     * - promise: what the connector does and never does, as the editor says it;
     * - verified: true once its spend matched the network's own report on a
     *   real account; until then it reads, and blocks only when asked;
     * - credentials: what the administrator types to connect it, a field
     *   each, all of them secret, kept under their keys;
     * - reports_in: the time zone the network counts its days in;
     * - sync_every_minutes: how often it is asked, 5 where not said, more for
     *   a network that limits its calls by the hour;
     * - key_lives_days: how long a key works after it is made, not said for
     *   one that lives for ever.
     */
    'connectors' => [
        'adcash' => [
            'name' => 'Adcash API',
            'promise' => ':site only reads statistics and campaigns and edits the zones a campaign excludes; it never changes bids or budgets.',
            'verified' => false,
            'credentials' => [
                ['key' => 'reporting_token', 'label' => 'Reporting API token', 'help' => 'Adcash → API Tokens → switch on Reporting API'],
                ['key' => 'client_token', 'label' => 'Client API token', 'help' => 'Adcash → API Tokens → switch on Client API'],
            ],
            'reports_in' => 'Europe/Paris',
            // 60 calls a minute, two of them for each campaign.
            'sync_every_minutes' => 15,
        ],
        'adexium' => [
            'name' => 'Adexium API',
            'promise' => ':site only reads statistics and campaigns and edits the sources a campaign blocks; it never changes bids or budgets.',
            'verified' => false,
            'credentials' => [
                ['key' => 'api_key', 'label' => 'API key', 'help' => 'Adexium → Account → API keys → New key, without an expiry, with the scopes campaigns:read, campaigns:write and account:read. Your account manager has to turn API access on first: send them this server’s IP address (IPv4, and IPv6 if it has one) too, or its firewall may refuse the calls.'],
            ],
            // Not said of an advertiser's statistics: a publisher's days, and a campaign's hours, are in UTC.
            'reports_in' => 'UTC',
            // A call for each campaign and day read, two a second at most.
            'sync_every_minutes' => 15,
        ],
        'admaven' => [
            'name' => 'AdMaven API',
            'promise' => ':site only reads statistics and campaigns and edits the sources and sub-sources a campaign blocks; it never changes bids or budgets.',
            'verified' => false,
            'credentials' => [
                ['key' => 'api_key', 'label' => 'API key', 'help' => 'AdMaven → Profile → API Key'],
            ],
            'reports_in' => 'UTC',
            // Its figures change once an hour, and it asks not to be asked more often than this.
            'sync_every_minutes' => 15,
        ],
        'adnium' => [
            'name' => 'Adnium API',
            'promise' => ':site only reads statistics and edits the sites a campaign excludes; it never changes bids or budgets.',
            'verified' => false,
            'credentials' => [
                ['key' => 'api_key', 'label' => 'API key', 'help' => 'Adnium → My Profile → API → Generate'],
            ],
            'reports_in' => 'UTC',
            'sync_every_minutes' => 15,
        ],
        'adoperator' => [
            'name' => 'AdOperator API',
            'promise' => ':site only reads statistics and campaigns and edits the sources a campaign blocks; it never changes bids or budgets.',
            'verified' => false,
            'credentials' => [
                ['key' => 'api_token', 'label' => 'API token', 'help' => 'AdOperator → Account → API. It is shown once, and stops working when you make another or reset the account’s password.'],
            ],
            'reports_in' => 'UTC',
            'sync_every_minutes' => 15,
        ],
        'adscompass' => [
            'name' => 'AdsCompass API',
            'promise' => ':site only reads statistics and campaigns and edits the sources a campaign blocks, in a list it makes for each; it never changes bids or budgets.',
            'verified' => false,
            'credentials' => [
                ['key' => 'api_key', 'label' => 'API key', 'help' => 'AdsCompass → Settings → API keys → Create key, with a name and your account’s password. It is shown once.'],
            ],
            // Not documented: the panel counts its days so.
            'reports_in' => 'UTC',
            // A call for each campaign that cost something, for each day read; its limit isn't published.
            'sync_every_minutes' => 15,
        ],
        'adsterra' => [
            'name' => 'Adsterra API',
            'promise' => ':site only reads statistics and campaigns and edits the placements a campaign blocks; it never changes bids or budgets.',
            'verified' => false,
            'credentials' => [
                ['key' => 'api_token', 'label' => 'API token', 'help' => 'Adsterra → Settings → API → Generate new token. Only one works at a time: a new one stops the one any other tool uses.'],
            ],
            'reports_in' => 'UTC',
        ],
        'adzumo' => [
            'name' => 'AdZumo API',
            'promise' => ':site only reads statistics and edits the sites a campaign excludes; it never changes bids or budgets.',
            'verified' => false,
            'credentials' => [
                ['key' => 'api_key', 'label' => 'API key', 'help' => 'AdZumo → your profile → API Settings. Add this server’s IP address (IPv4, and IPv6 if it has one) to the whitelist there first: AdZumo refuses calls from any other.'],
            ],
            'reports_in' => 'UTC',
            'sync_every_minutes' => 15,
        ],
        'bidvertiser' => [
            'name' => 'BidVertiser API',
            'promise' => ':site only reads statistics and campaigns and edits the sources a campaign blocks, once an hour at most; it never changes bids or budgets.',
            'verified' => false,
            'credentials' => [
                ['key' => 'api_key', 'label' => 'API key', 'help' => 'BidVertiser → Manage Account → API'],
            ],
            // Not documented: it schedules campaigns in GMT.
            'reports_in' => 'UTC',
            // One report of a type an hour, so one day a turn, and never two within the hour.
            'sync_every_minutes' => 65,
            'days_a_turn' => 1,
            // "Limited to 1 call per hour per campaign", and a minute for the clocks.
            'block_lists_every_minutes' => 61,
        ],
        'clickadilla' => [
            'name' => 'ClickAdilla API',
            'promise' => ':site only reads statistics and campaigns and, once you allow it, sets the spots a campaign blocks; it never changes bids or budgets.',
            'verified' => false,
            'credentials' => [
                ['key' => 'api_token', 'label' => 'API token', 'help' => 'ClickAdilla → API in the menu → Create API key. Read-only access is enough to read; to block spots too, give it full access. It is not the token of the postback address.'],
            ],
            'reports_in' => 'UTC',
            // A call for each campaign that cost something, for each day read; its limit isn't published.
            'sync_every_minutes' => 15,
        ],
        'clickadu' => [
            'name' => 'Clickadu API',
            'promise' => ':site only reads statistics and campaigns and edits the zones a campaign blocks; it never changes bids or budgets.',
            'verified' => false,
            'credentials' => [
                ['key' => 'api_key', 'label' => 'API key', 'help' => 'Clickadu → API'],
            ],
            'reports_in' => 'UTC',
            'sync_every_minutes' => 60,
        ],
        'clickaine' => [
            'name' => 'Clickaine API',
            'promise' => ':site only reads statistics and campaigns and edits the sources a campaign blocks, in filters no other campaign uses; it never changes bids or budgets.',
            'verified' => false,
            'credentials' => [
                ['key' => 'api_key', 'label' => 'API key', 'help' => 'Clickaine → your profile menu → API → Generate API token'],
            ],
            // Its reports are asked for in UTC.
            'reports_in' => 'UTC',
            // A call for every 300 rows of a day, whose limit isn't published.
            'sync_every_minutes' => 15,
        ],
        'eroadvertising' => [
            'name' => 'EroAdvertising API',
            'promise' => ':site only reads statistics and campaigns and edits the ad spaces a campaign blocks; it never changes bids or budgets.',
            'verified' => false,
            'credentials' => [
                ['key' => 'hash', 'label' => 'API hash', 'help' => 'From your EroAdvertising account manager. The first call from this server is refused, and EroAdvertising emails you how to allow its IP address: do that, then connect again.'],
            ],
            // Not documented: the network comes from the Netherlands.
            'reports_in' => 'Europe/Amsterdam',
            // 100 calls an hour, and a day of spend is one for each campaign that cost something.
            'sync_every_minutes' => 60,
            'days_a_turn' => 1,
        ],
        'evadav' => [
            'name' => 'EvaDav API',
            'promise' => ':site only reads statistics and campaigns and edits the sources a campaign blocks, in an audience it makes for each; it never changes bids or budgets.',
            'verified' => false,
            'credentials' => [
                ['key' => 'api_key', 'label' => 'API key', 'help' => 'From your EvaDav manager: the panel doesn’t give one'],
            ],
            // Not documented.
            'reports_in' => 'UTC',
            // A call for each campaign that cost something, for each day read; its limit isn't published.
            'sync_every_minutes' => 15,
        ],
        'exoclick' => [
            'name' => 'ExoClick API',
            'promise' => ':site only reads statistics and campaigns and edits the sites and zones a campaign blocks; it never changes bids or budgets.',
            'verified' => false,
            'credentials' => [
                ['key' => 'api_token', 'label' => 'API token', 'help' => 'ExoClick → My Profile → API Tokens'],
            ],
            'reports_in' => 'America/New_York',
            'key_lives_days' => 365,
        ],
        'ezmob' => [
            'name' => 'EZmob API',
            'promise' => ':site only reads statistics and campaigns and edits the feeds and SubIDs a campaign blocks; it never changes bids or budgets.',
            'verified' => false,
            'credentials' => [
                ['key' => 'user_token', 'label' => 'User token', 'help' => 'Ask your EZmob account manager or support@ezmob.com to open the API, then make one under Settings → API Tokens at adk.ezmob.com/advertiser. Not the account’s password.'],
            ],
            // Its panel's days; its help of 2025 doesn't say that a report takes another zone.
            'reports_in' => 'America/Los_Angeles',
            // Its limit isn't published.
            'sync_every_minutes' => 15,
        ],
        'galaksion' => [
            'name' => 'Galaksion API',
            'promise' => ':site only reads statistics and campaigns and edits the zones a campaign excludes; it never changes bids or budgets.',
            'verified' => false,
            'credentials' => [
                ['key' => 'api_key', 'label' => 'API key', 'help' => 'Make an API key in your Galaksion account. Not the token its API gives for a login: that one stops working at the next login.'],
            ],
            // Not documented: a guess.
            'reports_in' => 'UTC',
            // 70 reports an hour, a day of its spend being one.
            'sync_every_minutes' => 15,
        ],
        'hilltopads' => [
            'name' => 'HilltopAds API',
            'promise' => ':site only reads statistics and edits the zones a campaign blocks; it never changes bids or budgets.',
            'verified' => false,
            'credentials' => [
                ['key' => 'api_key', 'label' => 'API key', 'help' => 'HilltopAds → API'],
            ],
            'reports_in' => 'UTC',
            'sync_every_minutes' => 30,
        ],
        'juicyads' => [
            'name' => 'JuicyAds API',
            'promise' => ':site only reads the statistics and names of popunder campaigns; it changes nothing there.',
            'verified' => false,
            'credentials' => [
                ['key' => 'api_key', 'label' => 'API key', 'help' => 'JuicyAds → My Account → Settings → API Keys → Generate a NEW API key'],
            ],
            'reports_in' => 'America/New_York',
            // Its figures are up to half an hour late, and each campaign's day is a call or two.
            'sync_every_minutes' => 30,
        ],
        'kadam' => [
            'name' => 'Kadam API',
            'promise' => ':site only reads statistics and campaigns and edits the sites a campaign blocks; it never changes bids, budgets or funds.',
            'verified' => false,
            'credentials' => [
                ['key' => 'api_token', 'label' => 'API token', 'help' => 'Kadam → Profile and settings'],
            ],
            // Its report is asked for in UTC.
            'reports_in' => 'UTC',
            // A call for each campaign, whose limit isn't published.
            'sync_every_minutes' => 10,
        ],
        'mondiad' => [
            'name' => 'Mondiad API',
            'promise' => ':site only reads statistics and campaigns and edits the zones and SubIDs a campaign blocks; it never changes bids or budgets.',
            'verified' => false,
            'credentials' => [
                ['key' => 'client_id', 'label' => 'Client ID', 'help' => 'Mondiad → Account Settings → API key → create one'],
                ['key' => 'client_secret', 'label' => 'Client secret', 'help' => 'Shown beside the client ID when the key is made'],
            ],
            'reports_in' => 'UTC',
            'sync_every_minutes' => 15,
        ],
        'mybid' => [
            'name' => 'MyBid API',
            'promise' => ':site only reads statistics and campaigns and edits the sources a campaign blocks; it never changes bids or budgets.',
            'verified' => false,
            'credentials' => [
                ['key' => 'api_key', 'label' => 'API key', 'help' => 'MyBid → API Keys → Create API key, Key TTL 6 months: the site counts its last day by that'],
            ],
            // Not documented: its hourly budgets and schedules go by UTC.
            'reports_in' => 'UTC',
            // A call for each campaign, whose limit isn't published.
            'sync_every_minutes' => 15,
            // Six months of thirty days, the longest a key can be given; one is the shortest.
            'key_lives_days' => 180,
        ],
        'onclicka' => [
            'name' => 'Onclicka API',
            'promise' => ':site only reads statistics and campaigns and, once you allow it, sets the spots a campaign blocks; it never changes bids or budgets.',
            'verified' => false,
            'credentials' => [
                ['key' => 'api_token', 'label' => 'API token', 'help' => 'Onclicka → API in the menu → Create API key. Read-only access is enough to read; to block spots too, give it full access. It is not the token of the postback address.'],
            ],
            'reports_in' => 'UTC',
            // A call for each campaign that cost something, for each day read; its limit isn't published.
            'sync_every_minutes' => 15,
        ],
        'popads' => [
            'name' => 'PopAds API',
            'promise' => ':site only reads statistics and campaigns and edits website exclusion lists; it never changes bids, budgets or funds.',
            // Checked on the owner's account: impressions and spend by day and campaign matched PopAds' own report (UTC) to the cent.
            'verified' => true,
            'credentials' => [
                ['key' => 'api_key', 'label' => 'API key', 'help' => 'PopAds → Account → API'],
            ],
            'reports_in' => 'UTC',
        ],
        'popcash' => [
            'name' => 'PopCash API',
            'promise' => ':site only reads statistics and campaigns and edits the websites a campaign excludes; it never changes bids, budgets or funds.',
            'verified' => false,
            'credentials' => [
                ['key' => 'api_key', 'label' => 'API key', 'help' => 'PopCash → Account Settings → API Keys'],
            ],
            'reports_in' => 'UTC',
            // 60 reports an hour for each campaign, a day of its spend by website being one.
            'sync_every_minutes' => 15,
        ],
        'propellerads' => [
            'name' => 'PropellerAds API',
            'promise' => ':site only reads statistics and campaigns and edits the zones a campaign excludes; it never changes bids or budgets.',
            'verified' => false,
            'credentials' => [
                ['key' => 'api_token', 'label' => 'API token', 'help' => 'PropellerAds → Profile → create an API token. It is shown once.'],
            ],
            // Its report is asked for in UTC.
            'reports_in' => 'UTC',
            // It has a limit a minute, whose number isn't published.
            'sync_every_minutes' => 10,
        ],
        'pushhouse' => [
            'name' => 'Push.House API',
            'promise' => ':site only reads statistics and campaigns and edits the sites on the lists campaigns block with; it never changes bids or budgets.',
            'verified' => false,
            'credentials' => [
                ['key' => 'api_token', 'label' => 'API token', 'help' => 'Push.House → API (push.house/panel/api)'],
            ],
            'reports_in' => 'UTC',
            'sync_every_minutes' => 30,
        ],
        'reacheffect' => [
            'name' => 'ReachEffect API',
            'promise' => ':site only reads statistics and campaigns and edits the sources and ad zones a campaign blocks; it never changes bids or budgets.',
            'verified' => false,
            'credentials' => [
                ['key' => 'api_key', 'label' => 'API key', 'help' => 'ReachEffect → Settings → API access. Give the key account.read, funds.read (the account’s currency is told there), stats.read, campaigns.read, tracking.read and tracking.write, and no other.'],
            ],
            'reports_in' => 'Europe/Amsterdam',
            'sync_every_minutes' => 10,
        ],
        'richads' => [
            'name' => 'RichAds API',
            'promise' => ':site only reads statistics and campaigns and edits the sites a campaign blocks; it never changes bids or budgets.',
            'verified' => false,
            'credentials' => [
                ['key' => 'api_key', 'label' => 'API key', 'help' => 'RichAds → Settings, once your manager or support has set the API up for you'],
            ],
            // Not documented.
            'reports_in' => 'UTC',
            // A call for each campaign that cost something, for each day read; its limit isn't published.
            'sync_every_minutes' => 15,
        ],
        'rollerads' => [
            'name' => 'RollerAds API',
            'promise' => ':site only reads statistics and campaigns and edits the feeds and zones a campaign blocks; it never changes bids or budgets.',
            'verified' => false,
            'credentials' => [
                ['key' => 'access_token', 'label' => 'Access token', 'help' => 'Ask your RollerAds account manager for it: the panel doesn’t make one.'],
            ],
            // Its report is asked for in UTC.
            'reports_in' => 'UTC',
            'sync_every_minutes' => 10,
        ],
        'trafficfactory' => [
            'name' => 'TrafficFactory API',
            'promise' => ':site only reads statistics and campaigns and edits the zones a campaign blocks; it never changes bids or budgets.',
            'verified' => false,
            'credentials' => [
                ['key' => 'api_token', 'label' => 'API token', 'help' => 'TrafficFactory → My Profile → API Tokens'],
            ],
            'reports_in' => 'America/New_York',
            'key_lives_days' => 365,
        ],
        'traffichaus' => [
            'name' => 'TrafficHaus API',
            'promise' => ':site only reads what each campaign cost a day; it changes nothing there.',
            'verified' => false,
            'credentials' => [
                ['key' => 'api_key', 'label' => 'Advertiser API key', 'help' => 'admin.traffichaus.com/api.php, signed in → Advertiser Stats → Get Your Key'],
            ],
            'reports_in' => 'America/Los_Angeles',
            // A call for each campaign's day.
            'sync_every_minutes' => 60,
        ],
        'traffichunt' => [
            'name' => 'TrafficHunt API',
            'promise' => ':site only reads statistics and campaigns and edits the ad spaces a campaign excludes; it never changes bids or budgets.',
            'verified' => false,
            'credentials' => [
                ['key' => 'login', 'label' => 'Login', 'help' => 'The one you sign in to adv.traffichunt.com with. Ask your account manager first to add this server’s IP address (IPv4, and IPv6 if it has one) to TrafficHunt’s whitelist: its API answers no other.'],
                ['key' => 'password', 'label' => 'Password', 'help' => 'The account’s own, since TrafficHunt has no key for its API. Only its MD5 is kept, encrypted, but that opens the whole account as the password does: give the account a long password you use nowhere else.'],
            ],
            // Not documented: the zone its panel has a campaign's hours in.
            'reports_in' => 'UTC',
            // A call for each campaign, whose limit isn't published.
            'sync_every_minutes' => 15,
        ],
        'trafficjunky' => [
            'name' => 'TrafficJunky API',
            'promise' => ':site only reads statistics and campaigns; it never changes bids, budgets or the sources a campaign buys.',
            'verified' => false,
            'credentials' => [
                ['key' => 'api_token', 'label' => 'API token', 'help' => 'TrafficJunky → My Profile → Connect with TrafficJunky API → Generate New Token'],
            ],
            'reports_in' => 'America/New_York',
            // Its figures are up to an hour late.
            'sync_every_minutes' => 15,
        ],
        'trafficshop' => [
            'name' => 'TrafficShop API',
            'promise' => ':site only reads statistics and campaigns and edits the black lists attached to a campaign; it never changes bids or budgets.',
            'verified' => false,
            'credentials' => [
                ['key' => 'api_key', 'label' => 'API key', 'help' => 'From your TrafficShop account manager, if your account shows none: TrafficShop doesn’t say where it is made'],
            ],
            'reports_in' => 'Europe/Amsterdam',
            // A call for each campaign, whose limit isn't published.
            'sync_every_minutes' => 15,
        ],
        'trafficstars' => [
            'name' => 'TrafficStars API',
            'promise' => ':site only reads statistics and campaigns and edits the sites and ad spots a campaign blocks; it never changes bids or budgets.',
            'verified' => false,
            'credentials' => [
                ['key' => 'api_key', 'label' => 'API key', 'help' => 'TrafficStars → your profile (admin.trafficstars.com/profile)'],
            ],
            // Not documented: every time its API writes is in UTC.
            'reports_in' => 'UTC',
            // A call for each campaign that cost something, for each day read; its limit isn't published.
            'sync_every_minutes' => 15,
        ],
        'twinred' => [
            'name' => 'TwinRed API',
            'promise' => ':site only reads statistics and campaigns; it changes nothing there.',
            'verified' => false,
            'credentials' => [
                ['key' => 'client_id', 'label' => 'Client ID', 'help' => 'TwinRed → your profile menu → Manage API Keys (control.twinred.com/apikeys) → Generate new API key'],
                ['key' => 'client_secret', 'label' => 'Client secret', 'help' => 'Shown once, when the key is made'],
                ['key' => 'advertiser_id', 'label' => 'Advertiser ID', 'help' => 'The number of your advertiser account. If the panel doesn’t show it, ask your account manager.'],
            ],
            // Not documented: the zone its panel shows reports in.
            'reports_in' => 'UTC',
            // Two reports a day read, one list of campaigns; its limit isn't published.
            'sync_every_minutes' => 10,
        ],
        'yeesshh' => [
            'name' => 'Yeesshh API',
            'promise' => ':site only reads statistics and campaigns and edits the feeds and SubIDs a campaign blocks; it never changes bids or budgets.',
            'verified' => false,
            'credentials' => [
                ['key' => 'user_token', 'label' => 'User token', 'help' => 'Yeesshh → Settings → API Tokens. Not the account’s password.'],
            ],
            // Asked for so: its agreement counts by Pacific time.
            'reports_in' => 'America/Los_Angeles',
            // Its limit isn't published.
            'sync_every_minutes' => 15,
        ],
        'youtarget' => [
            'name' => 'Youtarget API',
            'promise' => ':site only reads statistics and campaigns and edits the lists of zones campaigns block with; it never changes bids or budgets.',
            'verified' => false,
            'credentials' => [
                ['key' => 'api_token', 'label' => 'API token', 'help' => 'Youtarget → Settings → Integrations → API tokens → Create token, expiring never. It stops working when the account’s password is changed.'],
            ],
            'reports_in' => 'UTC',
            'sync_every_minutes' => 15,
        ],
    ],

];
