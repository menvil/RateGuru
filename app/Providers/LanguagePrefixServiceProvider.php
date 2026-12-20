<?php

namespace App\Providers;

use App\Http\Middleware\ReadLanguagePrefix;
use App\Livewire\Hooks\SupportLanguagePrefix;
use App\Support\Locale\LanguagePrefix;
use App\Support\Notifications\ChannelWithPlainLinks;
use App\Support\Seo\SearchableEditions;
use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Language editions at addresses with a language in front of their path
 * (LanguagePrefix): the links Laravel generates follow the page's edition, a
 * prefixed request finds only a page that takes a prefix, a Livewire update
 * keeps the page's edition, and a notification is written as a plain page
 * would write it.
 */
final class LanguagePrefixServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Scoped, like the settings it reads: a queued job starts plain, with this project's settings of the moment.
        $this->app->scoped(LanguagePrefix::class);
        $this->app->scoped(SearchableEditions::class);

        // Before Livewire boots: it wires the hooks registered by then.
        Livewire::componentHook(SupportLanguagePrefix::class);
    }

    public function boot(): void
    {
        URL::formatPathUsing(fn (string $path, ?Route $route = null): string => $this->app->make(LanguagePrefix::class)->format($path, $route));

        // `/de/admin`, `/de/up`, `/de/livewire/update`, `/de/auth/google/callback`: a machine endpoint or the admin is
        // never at a prefix. Told by the request itself, not by the edition in use, which a Livewire update restores.
        Event::listen(RouteMatched::class, function (RouteMatched $event): void {
            if (ReadLanguagePrefix::editionOf($event->request) === null) {
                return;
            }

            if (! $this->app->make(LanguagePrefix::class)->takes($event->route)) {
                throw new NotFoundHttpException;
            }

            ReadLanguagePrefix::routed($event->request);
        });

        // Mail and in-app notifications reach someone else, who reads them from wherever they are: their links are
        // the plain addresses, whichever edition the person whose action sent them was reading.
        Notification::extend('mail', fn ($app): ChannelWithPlainLinks => new ChannelWithPlainLinks($app->make(MailChannel::class)));
        Notification::extend('database', fn ($app): ChannelWithPlainLinks => new ChannelWithPlainLinks($app->make(DatabaseChannel::class)));
    }
}
