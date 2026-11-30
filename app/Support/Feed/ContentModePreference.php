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
 * in it), and signing in brings the account's choice to it, or, when the
 * account has none yet, its choice to the account.
 */
final class ContentModePreference
{
    public const string COOKIE = 'rg_content_mode';

    private const int LIFETIME_MINUTES = 60 * 24 * 365;

    public function __construct(private readonly UpdateContentModePreferenceAction $update) {}

    /** The mode a feed without ?mode= shows this visitor. */
    public function current(Request $request, ?User $user): FeedContentMode
    {
        return self::chosen($request->cookie(self::COOKIE))
            ?? self::chosen($user?->content_mode)
            ?? FeedContentMode::default();
    }

    /** Whether the visitor has chosen a mode, in this browser or on their account. */
    public function hasChoice(Request $request, ?User $user): bool
    {
        return self::chosen($request->cookie(self::COOKIE)) !== null || self::chosen($user?->content_mode) !== null;
    }

    /** Keeps $mode in this browser and, for a member, on their account. */
    public function choose(FeedContentMode $mode, ?User $user): void
    {
        $this->rememberInBrowser($mode);

        if ($user !== null) {
            $this->update->handle($user, $mode);
        }
    }

    /** Keeps $mode in this browser alone: what a link's ?mode= asked for. */
    public function rememberInBrowser(FeedContentMode $mode): void
    {
        Cookie::queue(Cookie::make(self::COOKIE, $mode->value, self::LIFETIME_MINUTES, httpOnly: true, sameSite: 'lax'));
    }

    private static function chosen(mixed $value): ?FeedContentMode
    {
        return is_string($value) ? FeedContentMode::tryFrom($value) : null;
    }
}
