<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\Locale\LanguagePrefix;
use App\Support\Locale\LocaleManager;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The language a public request is served in.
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
 *
 * The admin panel is pinned to English by SetAdminLocale, which is in the
 * panel's own middleware stack. Not quite "the panel never reaches this":
 * Livewire's update endpoint is registered in the `web` group, so a panel
 * Livewire request does run this first — and then Livewire re-applies the
 * middleware recorded in the signed snapshot, which puts SetAdminLocale back
 * in charge. English wins either way; it is just not because this never ran.
 */
class SetLocale
{
    public function __construct(private LocaleManager $localeManager, private LanguagePrefix $prefix) {}

    public function handle(Request $request, Closure $next): Response
    {
        app()->setLocale($this->resolveLocale($request));

        return $next($request);
    }

    private function resolveLocale(Request $request): string
    {
        $user = $request->user();

        $chosen = [
            $user instanceof User ? $user->locale : null,
            $request->session()->get('locale'),
            $request->cookie('locale'),
        ];

        foreach ($chosen as $locale) {
            if (is_string($locale) && $this->localeManager->isEnabled($locale)) {
                return $locale;
            }
        }

        return $this->prefix->current()
            ?? $this->localeManager->fromAcceptLanguage($request->header('Accept-Language'))
            ?? $this->localeManager->default();
    }
}
