<?php

namespace App\Support\Rating;

use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Models\RatingScale;
use App\Models\User;
use App\Support\Geo\Countries;
use App\Support\Geo\GeoLookup;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;

/**
 * Which scale of a question a visitor sees (docs/rating/configurable-voting.md,
 * "Regional scales"): the one switched on with the visitor's country in it,
 * else the question's own answers. The country is the one chosen in Sizes and
 * units (ScaleCountryPreference), else the one the request's address is in,
 * else the last a member was seen in.
 */
final class ViewerRatingScales
{
    private bool $looked = false;

    private ?string $located = null;

    public function __construct(
        private readonly Request $request,
        private readonly ScaleCountryPreference $preference,
    ) {}

    /** The visitor's country, as a code of App\Support\Geo\Countries; null when nothing tells. */
    public function country(?User $user): ?string
    {
        return $this->preference->current($this->request, $user) ?? $this->located($user);
    }

    /** The country the visitor is in, chosen or not: what Sizes and units' Automatically follows. */
    public function located(?User $user): ?string
    {
        if (! $this->looked) {
            // Read only when a question has a scale: the address database is opened for it alone.
            $this->located = ScaleCountryPreference::known(app(GeoLookup::class)->lookup($this->request->ip())->countryCode);
            $this->looked = true;
        }

        return $this->located ?? ScaleCountryPreference::known($user?->visit_country);
    }

    /** The scale of the question this visitor sees; null for its own answers. */
    public function scaleOf(RatingGroup $group, ?User $user): ?RatingScale
    {
        $scale = self::scaleFor($group, $group->scales->isEmpty() ? null : $this->country($user));

        // A scale left with no options takes none: its countries see the question's own.
        return $scale !== null && $scale->currentOptions()->isNotEmpty() ? $scale : null;
    }

    /**
     * The buttons this visitor sees for the question, left to right: its scale's options, or its own active ones.
     *
     * @return Collection<int, RatingOption>
     */
    public function buttonsOf(RatingGroup $group, ?User $user): Collection
    {
        return $this->scaleOf($group, $user)?->currentOptions() ?? $group->currentOptions();
    }

    /** The scale of the question a visitor from $country sees; null for its own answers. */
    public static function scaleFor(RatingGroup $group, ?string $country): ?RatingScale
    {
        if ($country === null) {
            return null;
        }

        return $group->currentScales()->first(fn (RatingScale $scale): bool => $scale->hasCountry($country));
    }

    /** The name of a country in the visitor's language, its English name where the language has none. */
    public static function countryName(string $code): string
    {
        $name = class_exists(\Locale::class) ? \Locale::getDisplayRegion('-'.$code, app()->getLocale()) : '';

        return is_string($name) && $name !== '' && $name !== $code ? $name : Countries::name($code);
    }
}
