<?php

namespace App\Providers;

use App\Livewire\Hooks\SupportLanguagePrefix;
use App\Support\Locale\LanguagePrefix;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Language editions at addresses with a language in front of their path
 * (LanguagePrefix): the links Laravel generates follow the page's edition, a
 * prefixed request finds only a page that takes a prefix, and a Livewire
 * update keeps the page's edition.
 */
final class LanguagePrefixServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Scoped, like the settings it reads: a queued job starts plain, with this project's settings of the moment.
        $this->app->scoped(LanguagePrefix::class);

        // Before Livewire boots: it wires the hooks registered by then.
        Livewire::componentHook(SupportLanguagePrefix::class);
    }

    public function boot(): void
    {
        URL::formatPathUsing(fn (string $path, ?Route $route = null): string => $this->app->make(LanguagePrefix::class)->format($path, $route));

        // `/de/admin`, `/de/up`, `/de/livewire/update`, `/de/auth/google`: a machine endpoint or the admin is never at a prefix.
        Event::listen(RouteMatched::class, function (RouteMatched $event): void {
            $prefix = $this->app->make(LanguagePrefix::class);

            if ($prefix->current() !== null && ! $prefix->takes($event->route)) {
                throw new NotFoundHttpException;
            }
        });
    }
}
