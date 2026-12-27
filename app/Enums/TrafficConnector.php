<?php

namespace App\Enums;

/**
 * The networks RateGuru has an API connector for. What else there is to know
 * of one is said where it is described (config/traffic_presets.php,
 * "connectors") and its class where it is looked up (ConnectorRegistry).
 */
enum TrafficConnector: string
{
    case PopAds = 'popads';
    case PopCash = 'popcash';
    case ExoClick = 'exoclick';
    case TrafficFactory = 'trafficfactory';
    case Adnium = 'adnium';
    case AdZumo = 'adzumo';
    case TrafficStars = 'trafficstars';
    case Kadam = 'kadam';
    case TrafficJunky = 'trafficjunky';
    case JuicyAds = 'juicyads';
    case TrafficHaus = 'traffichaus';
    case Adsterra = 'adsterra';
    case Mondiad = 'mondiad';
    case ReachEffect = 'reacheffect';
    case AdOperator = 'adoperator';
    case Clickadu = 'clickadu';
    case HilltopAds = 'hilltopads';
    case PushHouse = 'pushhouse';
    case Youtarget = 'youtarget';
    case AdMaven = 'admaven';
    case Adexium = 'adexium';
    case EvaDav = 'evadav';
    case RichAds = 'richads';
    case BidVertiser = 'bidvertiser';
    case TrafficShop = 'trafficshop';
    case EroAdvertising = 'eroadvertising';
    case MyBid = 'mybid';
    case RollerAds = 'rollerads';
    case Galaksion = 'galaksion';
    case PropellerAds = 'propellerads';
    case Adcash = 'adcash';
    case ClickAdilla = 'clickadilla';
    case Onclicka = 'onclicka';
    case TwinRed = 'twinred';
    case AdsCompass = 'adscompass';
    case Clickaine = 'clickaine';
    case Yeesshh = 'yeesshh';
    case EZmob = 'ezmob';
    case TrafficHunt = 'traffichunt';

    public function label(): string
    {
        return match ($this) {
            self::PopAds => 'PopAds',
            self::PopCash => 'PopCash',
            self::ExoClick => 'ExoClick',
            self::TrafficFactory => 'TrafficFactory',
            self::Adnium => 'Adnium',
            self::AdZumo => 'AdZumo',
            self::TrafficStars => 'TrafficStars',
            self::Kadam => 'Kadam',
            self::TrafficJunky => 'TrafficJunky',
            self::JuicyAds => 'JuicyAds',
            self::TrafficHaus => 'TrafficHaus',
            self::Adsterra => 'Adsterra',
            self::Mondiad => 'Mondiad',
            self::ReachEffect => 'ReachEffect',
            self::AdOperator => 'AdOperator',
            self::Clickadu => 'Clickadu',
            self::HilltopAds => 'HilltopAds',
            self::PushHouse => 'Push.House',
            self::Youtarget => 'Youtarget',
            self::AdMaven => 'AdMaven',
            self::Adexium => 'Adexium',
            self::EvaDav => 'EvaDav',
            self::RichAds => 'RichAds',
            self::BidVertiser => 'BidVertiser',
            self::TrafficShop => 'TrafficShop',
            self::EroAdvertising => 'EroAdvertising',
            self::MyBid => 'MyBid',
            self::RollerAds => 'RollerAds',
            self::Galaksion => 'Galaksion',
            self::PropellerAds => 'PropellerAds',
            self::Adcash => 'Adcash',
            self::ClickAdilla => 'ClickAdilla',
            self::Onclicka => 'Onclicka',
            self::TwinRed => 'TwinRed',
            self::AdsCompass => 'AdsCompass',
            self::Clickaine => 'Clickaine',
            self::Yeesshh => 'Yeesshh',
            self::EZmob => 'EZmob',
            self::TrafficHunt => 'TrafficHunt',
        };
    }
}
