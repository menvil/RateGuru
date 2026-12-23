<?php

namespace App\Support\Locale;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * The language a public request is answered in.
 *
 * First match wins, and only a language the project offers can match:
 *
 *  1. the account's chosen language
 *  2. the session — a choice made earlier in this visit
 *  3. the `locale` cookie — a choice made on an earlier visit
 *  4. at a language edition's address (`/de/…`, LanguagePrefix), the
 *     edition's language: a visitor who never chose — a newcomer, a crawler
 *     — reads the edition entirely in it
 *  5. the browser's Accept-Language, in its quality order
 *  6. English, the default — only when nothing above matches
 *
 * A visitor who chose a language reads every address in it, an edition's
 * too: entering through `/de/` serves the German edition in their language,
 * and changes nothing they chose. No language is ever guessed from the
 * visitor's country or IP address.
 *
 * A stored value the project does not offer is skipped, never deleted: the
 * search goes on to the next place, and the account, session and cookie keep
 * the value, so it applies again the day the language is offered again.
 * Nothing here writes anything — a language guessed from the browser serves
 * this request only.
 */
final class RequestLanguage
{
    /** Marks a request whose language is set: an error page drawn for it stays in that language. */
    private const string SETTLED = 'rg.language-settled';

    public function __construct(private readonly LocaleManager $locales, private readonly LanguagePrefix $prefix) {}

    public function of(Request $request): string
    {
        return SavedLanguageChoice::of($request)
            ?? $this->prefix->current()
            ?? $this->locales->fromAcceptLanguage($request->header('Accept-Language'))
            ?? $this->locales->default();
    }

    /** Says the request's language is set, by a middleware that set it. */
    public function settle(Request $request): void
    {
        $request->attributes->set(self::SETTLED, true);
    }

    /**
     * The language of an error page. A request can fail before its language
     * is set — a form's token expired, too many requests, an address the site
     * does not have, the site down for maintenance — and before its cookies
     * and session are read: of what the visitor chose, the `locale` cookie is
     * then all there is to go by. It can fail for want of the very database
     * its language is read from, too: a language is then looked for among the
     * installed ones, which no database is asked for.
     */
    public function ofErrorPage(Request $request): string
    {
        if ($request->attributes->get(self::SETTLED) === true) {
            return app()->getLocale();
        }

        // The admin is in English, whoever reads it (SetAdminLocale).
        if ($request->is('admin', 'admin/*')) {
            return $this->locales->default();
        }

        $chosen = $this->chosenOnAnEarlierVisit($request);

        try {
            return SavedLanguageChoice::of($request)
                ?? ($chosen !== null && $this->locales->isEnabled($chosen) ? $chosen : null)
                ?? $this->of($request);
        } catch (Throwable) {
            return $chosen
                ?? $this->locales->fromAcceptLanguage($request->header('Accept-Language'), amongInstalled: true)
                ?? $this->locales->default();
        }
    }

    /** The installed language the `locale` cookie names, decrypted here if the request failed before EncryptCookies. */
    private function chosenOnAnEarlierVisit(Request $request): ?string
    {
        $cookie = $request->cookies->get('locale');

        if (! is_string($cookie) || $this->locales->isSupported($cookie)) {
            return $cookie;
        }

        try {
            $value = CookieValuePrefix::validate('locale', Crypt::decryptString($cookie), Crypt::getAllKeys());
        } catch (DecryptException) {
            return null;
        }

        // Null where the value was encrypted for a cookie of another name.
        return is_string($value) && $this->locales->isSupported($value) ? $value : null;
    }
}
