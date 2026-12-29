<?php

namespace App\Providers;

use App\Enums\AuthModalMode;
use App\Enums\PostStatus;
use App\Enums\ThemePreference;
use App\Events\Games\GameMilestoneReached;
use App\Http\Middleware\EnsureGamesAreEnabled;
use App\Http\Middleware\RequireSignInWhileGuestViewingIsOff;
use App\Models\Category;
use App\Models\Tag;
use App\Models\TrafficSetting;
use App\Policies\EngagementPolicy;
use App\Policies\GamePolicy;
use App\Policies\MediaDiagnosticsPolicy;
use App\Policies\ModerationPolicy;
use App\Policies\PersonaPolicy;
use App\Policies\ProjectSettingsPolicy;
use App\Policies\PushNotificationPolicy;
use App\Policies\StudioPlanPolicy;
use App\Policies\TrafficSourcePolicy;
use App\Policies\TranslationPolicy;
use App\Queries\Analytics\AnalyticsRollupGate;
use App\Queries\SocialProvidersInUseQuery;
use App\Rules\ContainsNoNullCharacter;
use App\Services\Languages\LocalLanguageDetector;
use App\Services\Languages\OpenAiLanguageDetector;
use App\Services\Media\FilesystemMediaStorage;
use App\Services\Media\FilesystemMediaUrlResolver;
use App\Services\Media\GdImageIngestor;
use App\Services\Media\GdImageVariantProcessor;
use App\Services\Media\ImageIngestor;
use App\Services\Media\ImageVariantProcessor;
use App\Services\Media\MediaStorage;
use App\Services\Media\MediaToolRunner;
use App\Services\Media\MediaUrlResolver;
use App\Services\Media\ProcessMediaToolRunner;
use App\Support\Assets\BuiltFiles;
use App\Support\Assets\InlineStyles;
use App\Support\Auth\DisposableDomainList;
use App\Support\Auth\RecordMemberPlaceOnSignIn;
use App\Support\Auth\RememberSessionGenerationOnLogin;
use App\Support\Auth\SendConfirmationMailOnSignUp;
use App\Support\Auth\SocialProviderAvailability;
use App\Support\Database\KeptPostgresConnector;
use App\Support\Database\WebWorkerConnection;
use App\Support\Engagement\ClaimGuestEngagementFactsOnSignIn;
use App\Support\Engagement\RecordAccountFactsOnSignUp;
use App\Support\Engagement\SiteLevels;
use App\Support\Engagement\SiteMedals;
use App\Support\Feed\FeedAddress;
use App\Support\Feed\SyncContentModeOnSignIn;
use App\Support\Games\Play\ClaimGameAttemptsOnSignIn;
use App\Support\Games\Play\GameVisitorResolver;
use App\Support\Geo\GeoDatabaseLocator;
use App\Support\Geo\GeoLookup;
use App\Support\Geo\MmdbGeoLookup;
use App\Support\Geo\MmdbNetworkLookup;
use App\Support\Geo\NetworkLookup;
use App\Support\Import\Dns\DnsHostResolver;
use App\Support\Import\Dns\HostResolver;
use App\Support\Import\ImportHttpTransport;
use App\Support\Import\Net\PublicIpClassifier;
use App\Support\Import\PinnedImportHttpTransport;
use App\Support\Locale\RequestLanguage;
use App\Support\Notifications\TellBellOnNotificationSent;
use App\Support\Observability\DomainLogger;
use App\Support\Push\LinkPushSubscriptionsOnSignIn;
use App\Support\Push\PushServiceHosts;
use App\Support\Rating\RatingConfigurationManager;
use App\Support\Rating\SyncScaleCountryOnSignIn;
use App\Support\Rating\ViewerRatingScales;
use App\Support\Settings\ProjectSettingsManager;
use App\Support\StudioAi\OpenAiStudioPostWriter;
use App\Support\StudioAi\OpenAiStudioSampleReader;
use App\Support\StudioAi\OpenAiStudioThreadWriter;
use App\Support\StudioAi\StudioClock;
use App\Support\StudioAi\StudioPostWriter;
use App\Support\StudioAi\StudioRandom;
use App\Support\StudioAi\StudioSampleReader;
use App\Support\StudioAi\StudioThreadWriter;
use App\Support\Theme\ThemeManager;
use App\Support\Traffic\Attribution\AttributeAccountOnSignIn;
use App\Support\Traffic\Attribution\ConfirmAttributionOnVerified;
use App\Support\Traffic\Attribution\SignupOrigin;
use App\Support\Traffic\Capture\TrafficArrival;
use App\Support\Traffic\Conversions\RecordGameMilestoneOnVisit;
use App\Support\Translations\Telemetry\TranslationAiCallRecorder;
use App\Support\Translations\TranslatableField;
use App\Support\View\AppLayoutData;
use App\Support\VisualRegression\PestVisualScreenshotRunner;
use App\Support\VisualRegression\VisualScreenshotRunner;
use App\Support\Votes\CountWaitingVotesOnSignIn;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Illuminate\Auth\Listeners\SendEmailVerificationNotification;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        WebWorkerConnection::keepOpen($this->app->make(Repository::class));
        $this->app->bind('db.connector.pgsql', KeptPostgresConnector::class);

        $this->app->bind(SendEmailVerificationNotification::class, SendConfirmationMailOnSignUp::class);

        // The push services a subscription may point at, read from config/push.php wherever one is checked.
        $this->app->bind(PushServiceHosts::class, fn (): PushServiceHosts => PushServiceHosts::fromConfig());

        // One for the process, which keeps each stylesheet it has read; compiled into the release's own bootstrap/cache.
        $this->app->singleton(InlineStyles::class, fn (): InlineStyles => new InlineStyles($this->app->bootstrapPath('cache')));

        // The package's own binding, with a list that cannot stop sign-ups.
        // Its cache stays off (config/disposable-email.php).
        $this->app->singleton('disposable_email.domains', fn () => (new DisposableDomainList)
            ->setIncludeSubdomains((bool) config('disposable-email.include_subdomains'))
            ->setStoragePath((string) config('disposable-email.storage'))
            ->setWhitelist((array) config('disposable-email.whitelist'))
            ->bootstrap());

        // Scoped, not singleton: the settings are cached for one request or
        // one queued job, never for the life of a queue worker, which would
        // otherwise keep serving the languages and defaults it started with.
        // ThemeManager holds the settings manager, so it has to be scoped too —
        // a singleton would capture the first scope's instance for good.
        $this->app->scoped(ProjectSettingsManager::class);
        // The site's levels read once a request, however many names by a nickname draw them.
        $this->app->scoped(SiteLevels::class);
        // How rare each medal is, read once a request however many medals a page draws.
        $this->app->scoped(SiteMedals::class);
        // The rating questions in use, read once a request however many cards draw them.
        $this->app->scoped(RatingConfigurationManager::class);
        // One per request: the visitor's country is looked up once, however many questions are drawn.
        $this->app->scoped(ViewerRatingScales::class);
        $this->app->scoped(ThemeManager::class);
        // Whether Analytics reads its own rows of the visits, decided once a request.
        $this->app->scoped(AnalyticsRollupGate::class);

        $this->app->bind(VisualScreenshotRunner::class, PestVisualScreenshotRunner::class);

        $this->app->singleton(MediaStorage::class, FilesystemMediaStorage::class);
        $this->app->singleton(MediaUrlResolver::class, FilesystemMediaUrlResolver::class);
        $this->app->singleton(ImageIngestor::class, GdImageIngestor::class);
        $this->app->singleton(ImageVariantProcessor::class, GdImageVariantProcessor::class);
        $this->app->singleton(MediaToolRunner::class, ProcessMediaToolRunner::class);

        $this->app->singleton(HostResolver::class, DnsHostResolver::class);
        $this->app->singleton(ImportHttpTransport::class, PinnedImportHttpTransport::class);

        // A singleton, so a provider call is recorded once however often its
        // result is handed to the recorder within a request or a worker.
        $this->app->singleton(TranslationAiCallRecorder::class);

        // The arrival token of the page being drawn, shared by the capture
        // middleware, the game player and the layout for one request.
        $this->app->scoped(TrafficArrival::class);
        $this->app->scoped(SignupOrigin::class);

        // The IP location database (docs/architecture/geo.md). The lookup is
        // scoped: one reader per request or job, opened by the first lookup
        // that needs it and never kept by a queue worker past its job, so a
        // database replaced by an update is picked up by the next one.
        $this->app->singleton(GeoDatabaseLocator::class, fn (): GeoDatabaseLocator => new GeoDatabaseLocator((string) config('geo.directory')));
        $this->app->scoped(GeoLookup::class, fn ($app): GeoLookup => new MmdbGeoLookup(
            $app->make(GeoDatabaseLocator::class),
            TrafficSetting::current()->cityEdition(),
            $app->make(PublicIpClassifier::class),
            $app->make(DomainLogger::class),
        ));
        // The networks' database and lists beside it, scoped the same way.
        $this->app->scoped(NetworkLookup::class, fn ($app): NetworkLookup => new MmdbNetworkLookup(
            $app->make(GeoDatabaseLocator::class),
            $app->make(PublicIpClassifier::class),
            $app->make(DomainLogger::class),
        ));

        // The language of a text, told on this server when it is written: a
        // singleton, so a process loads the detector's database once, and only
        // when a post or a comment is written (docs/architecture/language-ranking.md).
        $this->app->singleton(LocalLanguageDetector::class, fn (): LocalLanguageDetector => new LocalLanguageDetector(
            array_keys((array) config('locales.supported')),
        ));
        $this->app->bind(OpenAiLanguageDetector::class, fn (): OpenAiLanguageDetector => new OpenAiLanguageDetector(
            array_keys((array) config('locales.supported')),
        ));

        // Reads its settings on every call, so it holds nothing worth keeping
        // and needs none of them to be built: a missing key never fails boot.
        $this->app->bind(StudioPostWriter::class, OpenAiStudioPostWriter::class);
        $this->app->bind(StudioThreadWriter::class, OpenAiStudioThreadWriter::class);
        $this->app->bind(StudioSampleReader::class, OpenAiStudioSampleReader::class);
        // A secure engine for every draw the generation makes; a test binds a seeded one.
        $this->app->bind(StudioRandom::class, fn (): StudioRandom => new StudioRandom);
        // The host's monotonic clock for the generation's time budgets; a test binds a stopped one.
        $this->app->bind(StudioClock::class, fn (): StudioClock => StudioClock::running());
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Read as each tag is made: the address is the site's setting, not the deployment's.
        Vite::createAssetPathsUsing(fn (string $path, ?bool $secure = null): string => app(BuiltFiles::class)->url($path, $secure));
        Vite::useStyleTagAttributes(fn (): array => app(BuiltFiles::class)->styleAttributes());
        // @inlineStyles('resources/css/app.css'): a built stylesheet written into the page, where @vite would link it.
        Blade::directive('inlineStyles', fn (string $entry): string => '<?php echo app(\\'.InlineStyles::class."::class)->tags({$entry}); ?>");

        // Stamps every signed-in session with its account's session
        // generation; EnsureSessionGenerationIsCurrent ends older ones.
        Event::listen(Login::class, RememberSessionGenerationOnLogin::class);
        // Where the account is, first: what the listeners below record for Engagement is dated in its zone.
        Event::listen([Registered::class, Login::class], RecordMemberPlaceOnSignIn::class);
        Event::listen([Registered::class, Login::class], ClaimGameAttemptsOnSignIn::class);
        // The votes that waited for an account: counted once it may vote, taken over to wait for its confirmation
        // until then (docs/architecture/guest-votes.md).
        Event::listen([Registered::class, Login::class, Verified::class], CountWaitingVotesOnSignIn::class);
        // After the claim: a new account is credited to the play the claim
        // has just made its own (docs/architecture/traffic.md, "Accounts").
        Event::listen([Registered::class, Login::class], AttributeAccountOnSignIn::class);
        Event::listen(Verified::class, ConfirmAttributionOnVerified::class);
        // The account's own facts for Engagement, dated in the zone of the place recorded above.
        Event::listen([Registered::class, Verified::class], RecordAccountFactsOnSignUp::class);
        // What a guest's browser gathered for Engagement — games, duels — becomes the account's
        // (docs/architecture/engagement.md, "Guests"), dated on the days of the place recorded above.
        Event::listen([Registered::class, Login::class], ClaimGuestEngagementFactsOnSignIn::class);
        Event::listen([Registered::class, Login::class], SyncContentModeOnSignIn::class);
        Event::listen([Registered::class, Login::class], SyncScaleCountryOnSignIn::class);
        // A browser's push subscriptions follow who is signed in on it (docs/architecture/push.md).
        Event::listen([Registered::class, Login::class, Logout::class], LinkPushSubscriptionsOnSignIn::class);
        // A notice in a member's list reaches the bell of the pages they have open (docs/architecture/live-updates.md).
        Event::listen(NotificationSent::class, TellBellOnNotificationSent::class);
        // A moment of a play becomes its visit's mark, conversion and
        // postbacks, inside the game action's own transaction.
        Event::listen(GameMilestoneReached::class, RecordGameMilestoneOnVisit::class);

        // What pages' scripts tell the traffic tracker (docs/architecture/
        // traffic.md): 60 signals a minute for a browser, known by its
        // visitor cookie; without one, 120 a minute from an address, which a
        // carrier's or a café's many browsers may share.
        RateLimiter::for('traffic-signal', function (Request $request): Limit {
            $browser = (new GameVisitorResolver($request))->browserHash();

            return $browser !== null
                ? Limit::perMinute(60)->by('browser:'.$browser)
                : Limit::perMinute(120)->by('address:'.$request->ip());
        });

        // What service workers say about pushes and where opening one leads (docs/architecture/push.md): signed, so
        // only ever pushes that were sent; limited per address all the same, as nothing else tells the senders apart.
        RateLimiter::for('push-receipt', fn (Request $request): Limit => Limit::perMinute(120)->by('address:'.$request->ip()));
        // What a page's script says about this browser's subscription: subscribed, seen, turned off. A handful a day is
        // a lot for one browser; a café's many share an address.
        RateLimiter::for('push-subscription', fn (Request $request): Limit => Limit::perMinute(30)->by('address:'.$request->ip()));
        // What became of an ask: a few per page at most, many pages behind one carrier's address.
        RateLimiter::for('push-ask', fn (Request $request): Limit => Limit::perMinute(120)->by('address:'.$request->ip()));
        // What the site's script says and asks about installing it: a few calls a visit (docs/architecture/push.md, "Installing the app").
        RateLimiter::for('app-install', fn (Request $request): Limit => Limit::perMinute(30)->by('address:'.$request->ip()));

        // A component drawn on the feed, a post or a profile keeps that
        // page's guest check on every later request it makes.
        Livewire::addPersistentMiddleware([RequireSignInWhileGuestViewingIsOff::class, EnsureGamesAreEnabled::class]);

        // Here so that every form setting a password refuses it.
        Password::defaults(fn (): Password => Password::min(8)->rules([new ContainsNoNullCharacter]));

        Gate::define('moderate-content', [ModerationPolicy::class, 'moderateContent']);
        Gate::define('ban-user', [ModerationPolicy::class, 'banUser']);
        Gate::define('manage-project-settings', [ProjectSettingsPolicy::class, 'manage']);
        Gate::define('translate-content', [TranslationPolicy::class, 'translate']);
        Gate::define('keep-translation-notices', [TranslationPolicy::class, 'keepNotices']);
        Gate::define('view-media-diagnostics', [MediaDiagnosticsPolicy::class, 'view']);
        Gate::define('manage-personas', [PersonaPolicy::class, 'manage']);
        Gate::define('manage-studio-plans', [StudioPlanPolicy::class, 'manage']);
        Gate::define('manage-games', [GamePolicy::class, 'manage']);
        Gate::define('manage-engagement', [EngagementPolicy::class, 'manage']);
        Gate::define('manage-traffic-sources', [TrafficSourcePolicy::class, 'manage']);
        Gate::define('manage-push-notifications', [PushNotificationPolicy::class, 'manage']);

        // Before a page for a failed request is drawn: it may have failed before its language was set.
        View::composer('errors::*', function (): void {
            app()->setLocale(app(RequestLanguage::class)->ofErrorPage(request()));
        });

        View::composer(['layouts.app', 'layouts.guest'], function ($view): void {
            $themeManager = app(ThemeManager::class);
            $user = auth()->user();
            $themePreference = $themeManager->preferenceForUser($user);
            $appliedTheme = $themeManager->appliedThemeFromPreference($themePreference);

            $view->with([
                'themePreference' => $themePreference,
                'appliedTheme' => $appliedTheme,
                // A choice saved to the account outranks one a browser kept
                // in localStorage — the client reads which this is. A stored
                // value that is no choice is none, and the browser's stands.
                'themeSource' => is_string($user?->theme_preference) && ThemePreference::isValid($user->theme_preference) ? 'user' : 'default',
            ]);
        });

        View::composer('layouts.app', function ($view): void {
            // The header renders auth()->user()->resolved_avatar_srcset,
            // which never lazy-loads variants (see AvatarUrlResolver) — load
            // it once here so the header actually gets a real srcset instead
            // of silently always falling back to the master image.
            auth()->user()?->loadMissing('avatarAsset.variants');

            $settings = app(ProjectSettingsManager::class)->current();
            $view->with(array_merge(app(AppLayoutData::class)->toArray(), [
                'projectSettings' => $settings,
            ]));
        });

        View::composer('components.auth.panel', function ($view): void {
            $availability = app(SocialProviderAvailability::class);
            $mode = AuthModalMode::fromInput($view->getData()['mode'] ?? null);

            $view->with([
                'socialProviders' => $availability->available(),
                // Only the login side names switched-off providers, and only
                // those somebody actually signs in with: a provider this site
                // never offered is not news to anyone.
                'unavailableSocialProviders' => $mode === AuthModalMode::Login
                    ? app(SocialProvidersInUseQuery::class)->among($availability->unavailable())
                    : [],
            ]);
        });

        View::composer('layouts.guest', function ($view): void {
            $view->with('projectSettings', app(ProjectSettingsManager::class)->current());
        });

        View::composer('layouts.partials.app-sidebar-content', function ($view): void {
            $locale = app()->getLocale();
            $onFeed = request()->routeIs('feed');

            // Cached as plain arrays, not Eloquent models: the file cache store's
            // serializable_classes=false setting silently corrupts cached objects
            // on read (unserialize returns __PHP_Incomplete_Class).
            $sidebarCategories = Cache::remember('sidebar-nav-categories', 300, function () {
                return Category::query()
                    ->active()
                    ->ordered()
                    ->get()
                    ->map(fn (Category $category): array => [
                        'slug' => $category->slug,
                        'name' => $category->name,
                        'name_translations' => $category->name_translations,
                    ])
                    ->all();
            });

            // Each link changes one part of the feed and keeps the others: a
            // sort, a category and a tag narrow the feed together. What is
            // marked as chosen is the feed as FeedPage reads it.
            $address = FeedAddress::fromRequest(request(), array_column($sidebarCategories, 'slug'));
            $activeCategories = $address->part('category') ?? [];
            $activeTag = $address->part('tag');
            $sort = $address->part('sort');
            $feed = $address->part('feed');

            $categories = [
                [
                    'label' => __('ui.feed.all'),
                    'href' => $address->with(['category' => null]),
                    'active' => $onFeed && $activeCategories === [],
                ],
            ];

            foreach ($sidebarCategories as $category) {
                $categories[] = [
                    'label' => TranslatableField::resolve(
                        $category['name_translations'],
                        $category['name'],
                        $locale,
                    ),
                    'href' => $address->with(['category' => [$category['slug']]]),
                    'active' => in_array($category['slug'], $activeCategories, true),
                ];
            }

            // Not locale-sensitive: tags are named by slug, not by translation.
            $topTagSlugs = Cache::remember('sidebar-nav-top-tag-slugs', 300, function () {
                return Tag::query()
                    ->whereHas('posts', fn ($query) => $query->where('status', PostStatus::Published))
                    ->withCount(['posts as published_posts_count' => fn ($query) => $query->where('status', PostStatus::Published)])
                    ->orderByDesc('published_posts_count')
                    ->orderBy('name')
                    ->limit(5)
                    ->pluck('slug')
                    ->all();
            });

            $topTags = array_map(fn (string $slug): array => [
                'label' => '#'.$slug,
                'href' => $address->with(['tag' => $slug]),
                'active' => $activeTag === $slug,
            ], $topTagSlugs);

            $settings = app(ProjectSettingsManager::class);
            $user = auth()->user();

            // The sorts and the following feed are one choice: picking one
            // replaces the other, and keeps the categories, the tag and the search.
            $navItems = [
                ['label' => __('ui.nav.home'), 'icon' => 'home', 'href' => $address->with(['sort' => null, 'feed' => null]), 'active' => $onFeed && blank($sort) && blank($feed), 'testid' => 'nav-home'],
                ['label' => __('ui.nav.top'), 'icon' => 'flame', 'href' => $address->with(['sort' => 'top', 'feed' => null]), 'active' => $sort === 'top', 'testid' => 'nav-top'],
                ['label' => __('ui.nav.new'), 'icon' => 'plus', 'href' => $address->with(['sort' => 'newest', 'feed' => null]), 'active' => $sort === 'newest', 'testid' => 'nav-new'],
                ['label' => __('ui.nav.hot'), 'icon' => 'trending', 'href' => $address->with(['sort' => 'hot', 'feed' => null]), 'active' => $sort === 'hot', 'testid' => 'nav-hot'],
            ];

            if ($user !== null) {
                $navItems[] = ['label' => __('ui.nav.following'), 'icon' => 'users', 'href' => $address->with(['feed' => 'following', 'sort' => null]), 'active' => $feed === 'following', 'testid' => 'nav-following'];
            }

            if ($user !== null && $settings->featureEnabled('show_saved_posts')) {
                $navItems[] = ['label' => __('saved_posts.saved_posts'), 'icon' => 'bookmark', 'href' => route('saved-posts.index'), 'active' => request()->routeIs('saved-posts.index'), 'testid' => 'nav-saved-posts'];
            }

            $view->with([
                'navItems' => $navItems,
                'categories' => $categories,
                'topTags' => $topTags,
            ]);
        });
    }
}
