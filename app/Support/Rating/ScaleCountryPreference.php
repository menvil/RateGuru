<?php

namespace App\Support\Rating;

use App\Actions\Users\UpdateScaleCountryPreferenceAction;
use App\Models\User;
use App\Support\Geo\Countries;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

/**
 * Sizes and units: the country whose regional rating scales a visitor sees
 * when it is not the one they are in (docs/rating/configurable-voting.md,
 * "Regional scales") — kept in this browser's cookie and, for a member, on
 * their account, as the content mode is (ContentModePreference). The cookie
 * is what is followed; signing in brings the account's choice to it, or its
 * choice to an account that has none (SyncScaleCountryOnSignIn).
 */
final class ScaleCountryPreference
{
    public const string COOKIE = 'rg_scale_country';

    /** What the cookie holds for a visitor who chose to follow the country they are in. */
    public const string AUTOMATIC = 'auto';

    private const int LIFETIME_MINUTES = 60 * 24 * 365;

    public function __construct(private readonly UpdateScaleCountryPreferenceAction $update) {}

    /**
     * The country chosen: a code of App\Support\Geo\Countries, or null to follow the one the visitor is in. An
     * account's choice counts where the browser has none.
     */
    public function current(Request $request, ?User $user): ?string
    {
        $cookie = $request->cookie(self::COOKIE);

        if ($cookie === self::AUTOMATIC) {
            return null;
        }

        return self::known($cookie) ?? self::known($user?->scale_country);
    }

    /**
     * Keeps the choice in this browser and, for a member, on their account — only one that has chosen nothing yet,
     * with $unlessChosen, as a browser's choice brought in at sign-in is.
     */
    public function choose(?string $country, ?User $user, bool $unlessChosen = false): void
    {
        $country = self::known($country);
        $this->rememberInBrowser($country);

        if ($user === null) {
            return;
        }

        $stored = $this->update->handle($user, $country, $unlessChosen);

        // The account kept a choice saved meanwhile: the browser follows it.
        if ($unlessChosen && $stored !== null && self::known($stored) !== $country) {
            $this->rememberInBrowser(self::known($stored));
        }
    }

    /** Keeps the choice in this browser alone; the request being answered reads it too. */
    public function rememberInBrowser(?string $country): void
    {
        $value = self::known($country) ?? self::AUTOMATIC;

        Cookie::queue(Cookie::make(self::COOKIE, $value, self::LIFETIME_MINUTES, httpOnly: true, sameSite: 'lax'));
        request()->cookies->set(self::COOKIE, $value);
    }

    /** A code of the country list, upper-cased; null for anything else. */
    public static function known(mixed $code): ?string
    {
        if (! is_string($code)) {
            return null;
        }

        $code = strtoupper(trim($code));

        return Countries::has($code) ? $code : null;
    }
}
