<?php

use App\Enums\SocialProvider;
use App\Http\Controllers\App\AppInstallController;
use App\Http\Controllers\Feed\ContentModeController;
use App\Http\Controllers\Games\GameResultController;
use App\Http\Controllers\Games\PlayGamePageController;
use App\Http\Controllers\Games\ShareGameResultController;
use App\Http\Controllers\LiveUpdates\AuthorizeLiveChannelController;
use App\Http\Controllers\LiveUpdates\UnreadNoticesController;
use App\Http\Controllers\Locale\ChangeLocaleController;
use App\Http\Controllers\Moderation\WithdrawnMediaController;
use App\Http\Controllers\Notifications\OpenNoticeController;
use App\Http\Controllers\Privacy\MeasurementChoiceController;
use App\Http\Controllers\Profile\ConnectedAccountController;
use App\Http\Controllers\Profile\MemberThemeController;
use App\Http\Controllers\Profile\MemberTimezoneController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\Push\OpenPushController;
use App\Http\Controllers\Push\PushSubscriptionController;
use App\Http\Controllers\Push\RecordPushAskController;
use App\Http\Controllers\Push\ResumeRematchController;
use App\Http\Controllers\Sharing\SharePostController;
use App\Http\Controllers\StaticPageController;
use App\Http\Controllers\SubmitContactMessageController;
use App\Http\Controllers\Traffic\VisitSignalController;
use App\Http\Middleware\EnsureDevEnvironment;
use App\Http\Middleware\EnsureGamesAreEnabled;
use App\Http\Middleware\RecordAccountReturn;
use App\Http\Middleware\RequireSignInWhileGuestViewingIsOff;
use App\Http\Middleware\TrackMemberVisit;
use App\Livewire\Account\GuruJourneyPage;
use App\Livewire\Engagement\BoardPage;
use App\Livewire\Engagement\BoardsPage;
use App\Livewire\Engagement\MedalPage;
use App\Livewire\Feed\FeedPage;
use App\Livewire\Games\PreviewGame;
use App\Livewire\Posts\PostShow;
use App\Livewire\Posts\RecentlyDeletedPostsPage;
use App\Livewire\Profile\ProfilePage;
use App\Livewire\Push\NotificationSettingsPage;
use App\Livewire\SavedPosts\SavedPostsPage;
use App\Models\Post;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Models\User;
use App\Services\Media\MediaLifecycleService;
use App\Support\Locale\LanguagePrefix;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;

// The pages a visitor reads, and the forms on them, are each also at a language
// edition's address (`/de/posts/12`, LanguagePrefix), whose links keep the
// prefix. Machine endpoints — the language switch, pushes, the app's hand-over,
// shares on their way to a provider, OAuth — stay out: a prefix on one of them
// is not found.
$languagePrefix = [LanguagePrefix::ROUTE_ACTION => true];

Route::post('/locale', ChangeLocaleController::class)->name('locale.change')->middleware('throttle:10,1');

// Which posts the feed shows, chosen in a switcher (x-content-mode-switcher, resources/js/switchers.js).
Route::post('/content-mode', ContentModeController::class)->name('content-mode.keep')->middleware('throttle:30,1,content-mode');

// What a page's script tells the traffic tracker: the page ran, or a sign-up
// form was shown (docs/architecture/traffic.md). Outside the guest-viewing
// check, like the locale: it answers 204 whatever it is sent. Limited per
// browser, by the limiter of the same name (AppServiceProvider).
Route::post('/visit/signal', VisitSignalController::class)->name('traffic.signal')->middleware('throttle:traffic-signal');

// Where opening a push leads first (docs/architecture/push.md, "Receipts"):
// signed with the push's own address, outside the guest-viewing check, so a
// push always opens.
Route::get('/push/open/{delivery}', OpenPushController::class)
    ->whereNumber('delivery')
    ->middleware(['signed:relative', 'throttle:push-receipt'])
    ->name('push.open');

// What the site's script says and asks about installing it
// (docs/architecture/push.md, "Installing the app"). Outside the guest-viewing
// check, like the subscriptions.
Route::middleware('throttle:app-install')->group(function () {
    Route::get('/app/installed', [AppInstallController::class, 'installed'])->name('app.installed');
    Route::post('/app/handover', [AppInstallController::class, 'handover'])->name('app.handover');
    Route::post('/app/handover/take', [AppInstallController::class, 'take'])->name('app.handover.take');
    Route::post('/app/opens', [AppInstallController::class, 'opened'])->name('app.opens');
});

// Where a rematch push leads (docs/architecture/push.md, "Duel pushes"): the
// game, the lost attempt resumed only when the link is signed and in time —
// the controller checks it, so a link out of time still leads to the game.
Route::get('/push/rematch/{attempt}', ResumeRematchController::class)
    ->where('attempt', '[A-Za-z0-9_-]+')
    ->middleware('throttle:push-receipt')
    ->name('push.rematch');

// What the site's script says about this browser's subscription, and the page
// where its person chooses what they get (docs/architecture/push.md,
// "Subscriptions"). Outside the guest-viewing check: notifications can always
// be turned off.
Route::middleware('throttle:push-subscription')->group(function () {
    Route::post('/push/subscriptions', [PushSubscriptionController::class, 'store'])->name('push.subscriptions.store');
    Route::post('/push/subscriptions/seen', [PushSubscriptionController::class, 'seen'])->name('push.subscriptions.seen');
    Route::delete('/push/subscriptions', [PushSubscriptionController::class, 'destroy'])->name('push.subscriptions.destroy');
});
// What became of an ask, limited apart from the subscriptions, so counts never crowd out a subscribing browser.
Route::post('/push/asks', RecordPushAskController::class)->middleware('throttle:push-ask')->name('push.asks.store');
Route::group($languagePrefix, function (): void {
    Route::get('/notifications', NotificationSettingsPage::class)->name('push.settings');
});
// A notice opened from the bell: read, and on to where it leads.
Route::get('/notifications/{notice}/open', OpenNoticeController::class)->whereUuid('notice')->middleware('auth')->name('notifications.open');

Route::middleware(RequireSignInWhileGuestViewingIsOff::class)->group(function () use ($languagePrefix) {
    Route::group($languagePrefix, function (): void {
        Route::get('/', FeedPage::class)->name('feed');
        // The feed of what is safe for work, at an address of its own that search engines index (FeedPage::SFW_ROUTE).
        Route::get('/sfw', FeedPage::class)->defaults('sfw', true)->name(FeedPage::SFW_ROUTE);

        // A post its author deleted answers Gone, so search engines drop it at once (PostShow). An address no post
        // can have — not a number, a leading zero, past a key's range — is not found before the database is asked.
        Route::get('/posts/{post}', PostShow::class)->where('post', Post::ROUTE_KEY_PATTERN)->withTrashed()->name('posts.show');

        Route::get('/u/{username}', ProfilePage::class)->name('profile.show');

        // A medal's page: there while Engagement is on the site (MedalPage).
        Route::get('/medals/{key}', MedalPage::class)->where('key', '[a-z0-9_-]{1,40}')->name('medals.show');

        // The leaderboards running now, and one of them: there while Engagement is on the site (BoardsPage, BoardPage).
        Route::get('/boards', BoardsPage::class)->name('boards.index');
        Route::get('/boards/{board}', BoardPage::class)->where('board', '[a-z0-9_-]{1,64}')->name('boards.show');

        // Growth → Games: a live game and a shared result — a profile's, or a
        // player's own. None of them exists while Project settings has games off.
        Route::middleware(EnsureGamesAreEnabled::class)->group(function () {
            // The game played, or — for a valid test link to one of its versions — that version, recording nothing.
            Route::get('/games/{slug}', PlayGamePageController::class)->where('slug', '[a-z0-9-]+')->name('games.play');
            Route::get('/games/{slug}/v{version}/{profile}', GameResultController::class)
                ->where(['slug' => '[a-z0-9-]+', 'version' => '[0-9]+', 'profile' => '[a-z0-9-]+'])
                ->name('games.result');
            // A player's own result, by the attempt that earned it: their name on the card.
            Route::get('/games/{slug}/r/{attempt}', [GameResultController::class, 'player'])
                ->where(['slug' => '[a-z0-9-]+', 'attempt' => '[0-9A-Za-z]{26}'])
                ->name('games.player-result');
            // A title won in a Duel's fight: a profile of the set the fight was played on.
            Route::get('/games/{slug}/v{version}/d/{set}/{profile}', [GameResultController::class, 'duel'])
                ->where(['slug' => '[a-z0-9-]+', 'version' => '[0-9]+', 'set' => '[0-9]+', 'profile' => '[a-z0-9-]+'])
                ->name('games.duel-result');
        });
    });

    // A share on its way to a provider: never at a prefix, as what is shared is the plain address.
    Route::get('/posts/{post}/share/{provider}', SharePostController::class)->where('post', Post::ROUTE_KEY_PATTERN)->name('posts.share');

    // A game's result shared to a provider, likewise only while Project settings has games on.
    Route::middleware(EnsureGamesAreEnabled::class)->group(function () {
        Route::get('/games/{slug}/v{version}/{profile}/share/{provider}', ShareGameResultController::class)
            ->where(['slug' => '[a-z0-9-]+', 'version' => '[0-9]+', 'profile' => '[a-z0-9-]+'])
            ->middleware('throttle:30,1')
            ->name('games.share');
        Route::get('/games/{slug}/r/{attempt}/share/{provider}', [ShareGameResultController::class, 'player'])
            ->where(['slug' => '[a-z0-9-]+', 'attempt' => '[0-9A-Za-z]{26}'])
            ->middleware('throttle:30,1')
            ->name('games.player-share');
        Route::get('/games/{slug}/v{version}/d/{set}/{profile}/share/{provider}', [ShareGameResultController::class, 'duel'])
            ->where(['slug' => '[a-z0-9-]+', 'version' => '[0-9]+', 'set' => '[0-9]+', 'profile' => '[a-z0-9-]+'])
            ->middleware('throttle:30,1')
            ->name('games.duel-share');
    });
});

// A game as an administrator checks it — a draft or a published version —
// recording nothing. Not behind the games switch: games are prepared before
// visitors may reach them.
Route::get('/games/{game}/preview', PreviewGame::class)
    ->whereNumber('game')
    ->middleware(['auth', 'can:manage-games'])
    ->name('games.preview');

// The picture of a post a moderator took out of view, for moderators alone:
// off the public disk, so its public address no longer answers.
Route::get('/moderation/withdrawn-media/{path}', WithdrawnMediaController::class)
    ->where('path', preg_quote(MediaLifecycleService::WITHDRAWN_DIRECTORY, '#').'/.+')
    ->middleware(['auth', 'can:moderate-content'])
    ->name('moderation.withdrawn-media');

Route::group($languagePrefix, function (): void {
    Route::get('/about', [StaticPageController::class, 'about'])->name('pages.about');
    Route::get('/privacy', [StaticPageController::class, 'privacy'])->name('pages.privacy');
    Route::get('/terms', [StaticPageController::class, 'terms'])->name('pages.terms');
    Route::get('/cookies', [StaticPageController::class, 'cookies'])->name('pages.cookies');
    Route::get('/guidelines', [StaticPageController::class, 'guidelines'])->name('pages.guidelines');
    Route::get('/copyright', [StaticPageController::class, 'copyright'])->name('pages.copyright');
    Route::get('/contact', [StaticPageController::class, 'contact'])->name('pages.contact');
    Route::post('/contact', SubmitContactMessageController::class)
        ->middleware('throttle:5,1')
        ->name('pages.contact.submit');

    Route::get('/dashboard', function () {
        // Only a hop: what the last request left for the next page is for the feed.
        session()->reflash();

        return redirect()->route('feed');
    })->name('dashboard');
});
Route::post('/cookies/measurement', MeasurementChoiceController::class)->name('pages.cookies.measurement')->middleware('throttle:30,1');

Route::get('/dev/ui-kit', function () {
    $demoPost = new Post([
        'title' => 'Sample Post',
        'description' => 'A neutral preview used to demonstrate configurable rating components.',
        'upvotes_count' => 128,
        'downvotes_count' => 12,
        'comments_count' => 24,
    ]);
    $demoPost->setRelation('user', new User([
        'name' => 'Demo Author',
        'username' => 'demo_author',
    ]));

    $demoRatingGroup = new RatingGroup([
        'key' => 'example',
        'label' => 'Configurable rating',
    ]);
    $demoRatingGroup->setRelation('options', collect([
        new RatingOption(['id' => 1, 'label' => 'Option A']),
        new RatingOption(['id' => 2, 'label' => 'Option B']),
        new RatingOption(['id' => 3, 'label' => 'Option C']),
    ]));

    return view('dev.ui-kit', compact('demoPost', 'demoRatingGroup'));
})->middleware(EnsureDevEnvironment::class)->name('dev.ui-kit');

Route::middleware('auth')->group(function () use ($languagePrefix) {
    Route::group($languagePrefix, function (): void {
        Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
        // Limited, as it checks the current password when the email changes.
        Route::patch('/profile', [ProfileController::class, 'update'])->middleware('throttle:6,1,profile-update')->name('profile.update');
        // Limited, as it checks the password, or the address of an account without one.
        Route::delete('/profile', [ProfileController::class, 'destroy'])->middleware('throttle:6,1,profile-destroy')->name('profile.destroy');

        // The Connected accounts card's buttons: back on the card, in the edition it was drawn in, however the round trip went.
        Route::post('/profile/connected-accounts/{provider}', [ConnectedAccountController::class, 'store'])
            ->whereIn('provider', SocialProvider::values())
            ->middleware('throttle:10,1')
            ->name('profile.connected-accounts.store');
        Route::delete('/profile/connected-accounts/{provider}', [ConnectedAccountController::class, 'destroy'])
            ->whereIn('provider', SocialProvider::values())
            ->middleware('throttle:10,1')
            ->name('profile.connected-accounts.destroy');
    });

    // The member's time zone, sent by the page when their browser's differs from the one kept (resources/js/timezone.js).
    Route::post('/account/timezone', MemberTimezoneController::class)->middleware('throttle:10,1,account-timezone')->name('account.timezone');

    // The theme a member turned the page to (x-theme-switcher, resources/js/switchers.js): a guest's stays in the browser.
    Route::post('/account/theme', MemberThemeController::class)->middleware('throttle:60,1,account-theme')->name('account.theme');

    // What an open page asks by itself while it listens for live updates (docs/architecture/live-updates.md): the
    // member may be away from it, so it counts for no visit. The first is how a page asks on every connection; it
    // changes nothing and its answer is the page's own to read, so it needs no form token, which an old page has not.
    Route::withoutMiddleware([RecordAccountReturn::class, TrackMemberVisit::class])->middleware('throttle:60,1,live-updates')->group(function (): void {
        Route::post('/live/authorize', AuthorizeLiveChannelController::class)->withoutMiddleware(PreventRequestForgery::class)->name('live-updates.authorize');
        Route::get('/live/unread', UnreadNoticesController::class)->name('live-updates.unread');
    });

    Route::group($languagePrefix, function (): void {
        Route::get('/saved', SavedPostsPage::class)->name('saved-posts.index');

        Route::get('/account/posts/deleted', RecentlyDeletedPostsPage::class)->name('posts.recently-deleted');

        // My Guru Journey: there only while Engagement is on the site (GuruJourneyPage).
        Route::get('/account/journey', GuruJourneyPage::class)->name('account.journey');
    });
});

require __DIR__.'/auth.php';
