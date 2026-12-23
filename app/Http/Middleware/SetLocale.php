<?php

namespace App\Http\Middleware;

use App\Support\Locale\RequestLanguage;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves a public request in its language (RequestLanguage).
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
    public function __construct(private RequestLanguage $language) {}

    public function handle(Request $request, Closure $next): Response
    {
        app()->setLocale($this->language->of($request));
        $this->language->settle($request);

        return $next($request);
    }
}
