<?php

namespace App\Support\Rating;

use App\Models\RatingGroup;
use App\Models\RatingScale;
use App\Models\User;
use App\Support\Geo\Countries;
use App\Support\Geo\GeoLookup;
use Illuminate\Http\Request;

/**
 * Which scale of a question a visitor sees (docs/rating/configurable-voting.md,
 * "Regional scales"): the one switched on with the visitor's country in it,
 * else the question's own answers. The country is the one the request's
 * address is in, else the last a member was seen in.
 */
final class ViewerRatingScales
{
    private bool $looked = false;

    private ?string $country = null;

    public function __construct(private readonly Request $request, private readonly GeoLookup $geo) {}

    /** The visitor's country, as a code of App\Support\Geo\Countries; null when neither the address nor the account tells. */
    public function country(?User $user): ?string
    {
        if (! $this->looked) {
            $this->country = self::known($this->geo->lookup($this->request->ip())->countryCode);
            $this->looked = true;
        }

        return $this->country ?? self::known($user?->visit_country);
    }

    /** The scale of the question a visitor from $country sees; null for its own answers. */
    public static function scaleFor(RatingGroup $group, ?string $country): ?RatingScale
    {
        if ($country === null) {
            return null;
        }

        return $group->currentScales()->first(fn (RatingScale $scale): bool => $scale->hasCountry($country));
    }

    private static function known(?string $code): ?string
    {
        $code = $code === null ? null : strtoupper($code);

        return $code !== null && Countries::has($code) ? $code : null;
    }
}
