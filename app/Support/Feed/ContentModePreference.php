<?php

namespace App\Support\Feed;

use App\Actions\Users\UpdateContentModePreferenceAction;
use App\Enums\FeedContentMode;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

/**
 * Which posts a visitor's feed shows when its address does not say
 * (?mode=): what they chose, kept in this browser's cookie — and, for a
 * member, on their account, so another browser they sign in on follows it —
 * else the site's default (feed.content_mode).
 *
 * The cookie is what is followed: the switcher writes it, a link with ?mode=
 * writes it too (someone who came from a page linking to the SFW feed stays
 * in it), and signing in — by hand, or by the remember-me cookie once a
 * session has ended — brings the account's choice to it, or, when the account
 * has none yet, its choice to the account.
 */
final class ContentModePreference
{
    public const string COOKIE = 'rg_content_mode';

    private const int LIFETIME_MINUTES = 60 * 24 * 365;

    public function __construct(private readonly UpdateContentModePreferenceAction $update) {}

    /** The mode a feed without ?mode= shows this visitor. */
    public function current(Request $request, ?User $user): FeedContentMode
    {
        return FeedContentMode::tryFromInput($request->cookie(self::COOKIE))
            ?? FeedContentMode::tryFromInput($user?->content_mode)
            ?? FeedContentMode::default();
    }

    /** Keeps $mode in this browser and, for a member, on their account. */
    public function choose(FeedContentMode $mode, ?User $user): void
    {
        $this->rememberInBrowser($mode);

        if ($user !== null) {
            $this->update->handle($user, $mode);
        }
    }

    /**
     * Keeps $mode in this browser alone: what a link's ?mode= asked for, or
     * what the account chose, at sign-in. The request being answered reads it
     * too, so a page drawn after a sign-in on it — by the remember-me cookie,
     * as the page opens — already shows the account's mode.
     */
    public function rememberInBrowser(FeedContentMode $mode): void
    {
        Cookie::queue(Cookie::make(self::COOKIE, $mode->value, self::LIFETIME_MINUTES, httpOnly: true, sameSite: 'lax'));
        request()->cookies->set(self::COOKIE, $mode->value);
    }
}
