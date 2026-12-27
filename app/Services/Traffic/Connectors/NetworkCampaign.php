<?php

namespace App\Services\Traffic\Connectors;

/**
 * A campaign as its network describes it: what RateGuru shows, never
 * changes. Null is what the answer didn't say, and leaves what was known; an
 * empty list of countries or devices is every one of them, and takes the
 * place of a narrower one; a daily budget of nought is none set, and takes
 * the place of one.
 */
final readonly class NetworkCampaign
{
    /**
     * @param  list<string>|null  $countries
     * @param  list<string>|null  $devices
     */
    public function __construct(
        public string $id,
        public ?string $name,
        public ?array $countries = null,
        public ?array $devices = null,
        public ?string $format = null,
        public ?string $bidModel = null,
        public ?string $bidMobile = null,
        public ?string $bidDesktop = null,
        public ?string $dailyBudget = null,
    ) {}
}
