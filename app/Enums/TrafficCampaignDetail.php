<?php

namespace App\Enums;

use Illuminate\Support\Arr;

/**
 * What a network's API may say of a campaign, as its connector lists it
 * (ReadsCampaigns::campaignDetails()): the rest is typed in by the
 * administrator.
 */
enum TrafficCampaignDetail: string
{
    case Name = 'name';
    case Format = 'format';
    case Countries = 'countries';
    case Devices = 'devices';
    case Bid = 'bid';
    case DailyBudget = 'daily_budget';

    /** @return non-empty-list<string> the campaign's columns that hold it, which its editor names the same */
    public function fields(): array
    {
        return match ($this) {
            self::Bid => ['bid_model', 'bid_mobile', 'bid_desktop'],
            default => [$this->value],
        };
    }

    /**
     * The details not among these.
     *
     * @param  list<self>  $details
     * @return list<self>
     */
    public static function besides(array $details): array
    {
        return array_values(array_filter(self::cases(), fn (self $detail): bool => ! in_array($detail, $details, true)));
    }

    /**
     * Named in a sentence, whatever their order: "name, format and
     * countries" — and all of where a campaign is shown as "targeting".
     *
     * @param  list<self>  $details
     */
    public static function inWords(array $details): string
    {
        // In the order of the cases.
        $details = self::besides(self::besides($details));
        $targeting = [self::Format, self::Countries, self::Devices];
        $whole = array_filter($targeting, fn (self $detail): bool => in_array($detail, $details, true)) === $targeting;

        return Arr::join(array_values(array_unique(array_map(fn (self $detail): string => match (true) {
            $whole && in_array($detail, $targeting, true) => 'targeting',
            $detail === self::DailyBudget => 'budget',
            default => $detail->value,
        }, $details))), ', ', ' and ');
    }
}
