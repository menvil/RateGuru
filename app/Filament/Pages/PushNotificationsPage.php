<?php

namespace App\Filament\Pages;

use App\Actions\Push\CreatePushKeysAction;
use App\Actions\Push\RemovePushSubscriptionAction;
use App\Actions\Push\SaveAppInstallingAction;
use App\Actions\Push\SavePushAskingAction;
use App\Actions\Push\SavePushMessageAction;
use App\Actions\Push\SavePushSubscriptionAction;
use App\Actions\Push\SendPushTestAction;
use App\Actions\Push\SetPushModeAction;
use App\Enums\InstallPlatform;
use App\Enums\PushAskMoment;
use App\Enums\PushDeliveryStatus;
use App\Enums\PushKind;
use App\Enums\PushMode;
use App\Enums\PushOffer;
use App\Enums\PushPlatform;
use App\Exceptions\Push\CannotManagePushException;
use App\Exceptions\Push\PushSubscriptionRefusedException;
use App\Filament\Support\AdminNavigationGroup;
use App\Models\PushDelivery;
use App\Models\PushMessage;
use App\Models\PushSetting;
use App\Models\PushSubscription;
use App\Models\User;
use App\Queries\Push\PushStatsQuery;
use App\Support\Locale\LocaleManager;
use App\Support\Push\PushServiceHosts;
use App\Support\Push\PushSubscriptionInput;
use App\Support\Settings\ProjectSettingsManager;
use App\Support\Translations\TranslatableField;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use SensitiveParameter;
use UnitEnum;

/**
 * Growth → Notifications: web push (docs/architecture/push.md). Setup: whom
 * it reaches — nobody, the administrators' own devices, everyone
 * subscribed — the site's VAPID keys, and the administrator's own devices:
 * this browser subscribed from here, and a test sent to every one of them
 * at once, which shows the keys, the encryption and the push services all
 * work before anyone else gets a thing. Messages: each kind of push's
 * English texts and whether it is sent, previewed in any language, with how
 * far its translations — Translation Center's — have come.
 *
 * Every change is an Action under the administrator's lock; the settings
 * row is saved under its lock_version, so a change someone made meanwhile
 * is never overwritten.
 */
final class PushNotificationsPage extends Page
{
    protected string $view = 'filament.pages.push-notifications';

    // A screen drawn in Admin v2 brings its own header band and gutter.
    protected Width|string|null $maxContentWidth = 'rg-admin-main';

    protected static string|UnitEnum|null $navigationGroup = AdminNavigationGroup::GROWTH;

    protected static ?string $navigationLabel = 'Notifications';

    protected static ?string $title = 'Notifications';

    protected static ?string $slug = 'notifications';

    protected static ?int $navigationSort = 5;

    /** The settings row's version when the page drew it; never set by the browser. */
    #[Locked]
    public int $lockVersion = 1;

    /** Setup or Messages. */
    #[Url]
    public mixed $tab = 'setup';

    /** The language the messages are previewed in. */
    #[Url(as: 'preview')]
    public mixed $previewLocale = 'en';

    /**
     * Each kind's English texts and switch as they are being edited, by kind:
     * title, body and enabled — or whatever the browser sent, which saving
     * validates first.
     *
     * @var array<string, array<string, mixed>>
     */
    public array $drafts = [];

    /**
     * Each kind's row version when its card was drawn, by kind; never set by the browser.
     *
     * @var array<string, int>
     */
    #[Locked]
    public array $messageVersions = [];

    /**
     * The moments the site asks at, as being edited: moment => on.
     *
     * @var array<string, mixed>
     */
    public array $askMoments = [];

    /** Days of quiet after "Not now", as being edited. */
    public mixed $askAgainDays = 14;

    /** The days the Stats tab counts over: 7, 30 or 90. */
    #[Url(as: 'days', except: 30)]
    public int $statsDays = 30;

    /** Whom the site offers to be installed to, as being edited: a PushMode value. */
    public string $installMode = 'off';

    /**
     * The devices it is offered on, as being edited: platform => on.
     *
     * @var array<string, mixed>
     */
    public array $installPlatforms = [];

    /** Example values the previews fill the placeholders with. */
    private const array EXAMPLES = ['{game}' => 'Trust Your Taste', '{rival}' => '@mia', '{score}' => '5 : 7', '{board}' => 'Top voters', '{place}' => '4'];

    public static function canAccess(): bool
    {
        return Gate::allows('manage-push-notifications');
    }

    public function mount(): void
    {
        $this->normalize();
        $this->loadDrafts();
        $this->loadSettings(PushSetting::current());
    }

    public function saveInstalling(): void
    {
        $mode = PushMode::tryFrom($this->installMode) ?? PushMode::Off;
        $platforms = array_values(array_filter(InstallPlatform::cases(), fn (InstallPlatform $platform): bool => ($this->installPlatforms[$platform->value] ?? false) === true));

        $this->attempt(function () use ($mode, $platforms): void {
            $settings = app(SaveAppInstallingAction::class)->handle($this->admin(), $mode, $platforms, $this->lockVersion);
            $this->lockVersion = $settings->lock_version;
            $this->toast('Installing saved', 'success');
        });
    }

    public function saveAsking(): void
    {
        $this->validate(['askAgainDays' => ['required', 'integer', 'min:1', 'max:90']], attributes: ['askAgainDays' => 'days']);
        $moments = array_values(array_filter(PushAskMoment::cases(), fn (PushAskMoment $moment): bool => ($this->askMoments[$moment->value] ?? false) === true));

        $this->attempt(function () use ($moments): void {
            $settings = app(SavePushAskingAction::class)->handle($this->admin(), $moments, (int) $this->askAgainDays, $this->lockVersion);
            $this->lockVersion = $settings->lock_version;
            $this->toast('Asking saved', 'success');
        });
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['tab', 'previewLocale', 'statsDays'], true)) {
            $this->normalize();
        }
    }

    public function saveMessage(mixed $kind): void
    {
        $chosen = is_string($kind) ? PushKind::tryFrom($kind) : null;

        if ($chosen === null || ! in_array($chosen, PushKind::messages(), true) || ! isset($this->drafts[$chosen->value])) {
            return;
        }

        $this->validate([
            "drafts.{$chosen->value}.title" => ['required', 'string', 'max:60'],
            "drafts.{$chosen->value}.body" => ['required', 'string', 'max:160'],
            "drafts.{$chosen->value}.enabled" => ['required', 'boolean'],
        ], attributes: ["drafts.{$chosen->value}.title" => 'title', "drafts.{$chosen->value}.body" => 'text']);

        $draft = $this->drafts[$chosen->value];

        $this->attempt(function () use ($chosen, $draft): void {
            $message = app(SavePushMessageAction::class)->handle($this->admin(), $chosen, (string) $draft['title'], (string) $draft['body'], (bool) ($draft['enabled'] ?? false), $this->messageVersions[$chosen->value] ?? 0);
            $this->messageVersions[$chosen->value] = $message->lock_version;
            $this->toast($chosen->label().' saved', 'success');
        });
    }

    public function setMode(mixed $mode): void
    {
        $chosen = is_string($mode) ? PushMode::tryFrom($mode) : null;

        if ($chosen === null) {
            return;
        }

        $this->attempt(function () use ($chosen): void {
            $settings = app(SetPushModeAction::class)->handle($this->admin(), $chosen, $this->lockVersion);
            $this->lockVersion = $settings->lock_version;
            $this->toast('Notifications: '.$chosen->label(), 'success');
        });
    }

    public function createKeys(): void
    {
        $this->attempt(function (): void {
            $settings = app(CreatePushKeysAction::class)->handle($this->admin(), $this->lockVersion);
            $this->lockVersion = $settings->lock_version;
            $this->toast('Keys created', 'success');
        });
    }

    /**
     * This browser's subscription, as its push service gave it.
     *
     * @param  mixed  $subscription  PushSubscription.toJSON()
     */
    public function subscribeBrowser(#[SensitiveParameter] mixed $subscription, mixed $timezone = null, mixed $standalone = false, mixed $subscribedWith = ''): void
    {
        $input = PushSubscriptionInput::read($subscription, $timezone, app(PushServiceHosts::class), (string) config('push.default_timezone'));

        if ($input === null) {
            $this->toast('This browser’s push service isn’t one notifications are sent to.', 'danger');

            return;
        }

        try {
            app(SavePushSubscriptionAction::class)->handle($this->admin(), $input, app()->getLocale(), (string) request()->userAgent(), $standalone === true, is_string($subscribedWith) ? $subscribedWith : '');
            $this->toast('This browser is subscribed', 'success');
        } catch (PushSubscriptionRefusedException $exception) {
            $this->toast($exception->getMessage(), 'danger');
        }
    }

    public function removeDevice(int $subscriptionId): void
    {
        app(RemovePushSubscriptionAction::class)->handle($this->admin(), $subscriptionId)
            ? $this->toast('The device gets nothing more', 'success')
            : $this->toast('That device was already removed.', 'info');
    }

    public function sendTest(): void
    {
        $this->attempt(function (): void {
            $results = app(SendPushTestAction::class)->handle($this->admin(), parse_url(self::getUrl(), PHP_URL_PATH) ?: '/');
            $sent = count(array_filter($results, fn (PushDeliveryStatus $status): bool => $status === PushDeliveryStatus::Sent));
            $total = count($results);

            match (true) {
                // Taken up meanwhile by push:send, or not sent at all: what became of it shows under Recent tests.
                $total === 0 => $this->toast('The test is queued. Recent tests shows how it went.', 'info'),
                $sent === $total => $this->toast("Test sent to {$total} ".str('device')->plural($total), 'success'),
                default => $this->toast("Test sent to {$sent} of {$total} devices", 'warning'),
            };
        });
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $settings = PushSetting::current();
        $admin = $this->admin();

        $locales = app(LocaleManager::class)->supported();
        $messages = PushMessage::query()->get()->keyBy(fn (PushMessage $message): string => $message->kind->value);
        $others = array_values(array_diff(array_keys($locales), [TranslatableField::REFERENCE_LOCALE]));

        return [
            'tab' => (string) $this->tab,
            'tabItems' => [
                ['id' => 'setup', 'label' => 'Setup', 'attributes' => ['wire:click' => "\$set('tab', 'setup')"]],
                ['id' => 'messages', 'label' => 'Messages', 'attributes' => ['wire:click' => "\$set('tab', 'messages')"]],
                ['id' => 'asking', 'label' => 'Asking', 'attributes' => ['wire:click' => "\$set('tab', 'asking')"]],
                ['id' => 'stats', 'label' => 'Stats', 'attributes' => ['wire:click' => "\$set('tab', 'stats')"]],
            ],
            // Read only on its own tab: the other tabs pay nothing for it.
            'stats' => $this->tab === 'stats' ? $this->stats() : null,
            'kinds' => PushKind::messages(),
            'askChoices' => PushAskMoment::cases(),
            'installChoices' => InstallPlatform::cases(),
            'askTexts' => ['game' => 'After a game result or a duel win', 'feed' => 'After votes in the feed', 'any' => 'On a visit on another day', 'ios' => 'iPhone and iPad, before the Home Screen app'],
            'locales' => array_map(fn (array $locale): string => $locale['label'].' · '.$locale['native'], $locales),
            'previewLocale' => (string) $this->previewLocale,
            'previewDirection' => app(LocaleManager::class)->direction((string) $this->previewLocale),
            // A push shows the site's name above its title, as the installed app or the browser names it.
            'siteName' => app(ProjectSettingsManager::class)->current()->siteName(),
            'previews' => $messages->map(fn (PushMessage $message): array => [
                'title' => strtr($message->textIn('title', (string) $this->previewLocale), self::EXAMPLES),
                'body' => strtr($message->textIn('body', (string) $this->previewLocale), self::EXAMPLES),
                'translated' => $this->previewLocale === TranslatableField::REFERENCE_LOCALE
                    || (TranslatableField::isPresent($message->title_translations[(string) $this->previewLocale] ?? null) && TranslatableField::isPresent($message->body_translations[(string) $this->previewLocale] ?? null)),
            ])->all(),
            'translations' => $messages->map(fn (PushMessage $message): array => [
                'done' => count(array_filter($others, fn (string $locale): bool => TranslatableField::isPresent($message->title_translations[$locale] ?? null) && TranslatableField::isPresent($message->body_translations[$locale] ?? null))),
                'missing' => array_values(array_filter($others, fn (string $locale): bool => ! TranslatableField::isPresent($message->title_translations[$locale] ?? null) || ! TranslatableField::isPresent($message->body_translations[$locale] ?? null))),
            ])->all(),
            'languageCount' => count($others),
            'mode' => $settings->mode,
            'modes' => collect(PushMode::cases())->mapWithKeys(fn (PushMode $mode): array => [$mode->value => $mode->label()])->all(),
            'hasKeys' => $settings->hasKeys(),
            'keysReadable' => $settings->readablePrivateKey() !== null,
            'publicKey' => $settings->vapid_public_key,
            'keysCreatedAt' => $settings->vapid_created_at,
            'activeSubscriptions' => PushSubscription::query()->active()->count(),
            'devices' => PushSubscription::query()->active()->where('user_id', $admin->id)->orderByDesc('last_seen_at')->get(),
            'tests' => PushDelivery::query()->where('kind', PushKind::Test)->where('sent_by_user_id', $admin->id)
                ->with('subscription')->orderByDesc('id')->limit(10)->get(),
        ];
    }

    /**
     * The Stats tab (docs/architecture/push.md, "Statistics"), over the days
     * chosen.
     *
     * @return array<string, mixed>
     */
    private function stats(): array
    {
        $query = app(PushStatsQuery::class);
        $since = CarbonImmutable::now()->subDays($this->statsDays);
        $asks = $query->asks($since);
        $steps = ['shown', 'accepted', 'how_to', 'dismissed', 'allowed', 'blocked', 'no_answer'];
        $offers = [];

        foreach (PushOffer::cases() as $offer) {
            $byMoment = $asks[$offer->value] ?? [];
            $offers[$offer->value] = [
                'label' => $offer === PushOffer::Push ? 'Turn on notifications' : 'Install the app',
                'moments' => collect(PushAskMoment::cases())->mapWithKeys(fn (PushAskMoment $moment): array => [$moment->label() => array_map(fn (string $step): int => $byMoment[$moment->value][$step] ?? 0, array_combine($steps, $steps))])->all(),
                'total' => array_map(fn (string $step): int => array_sum(array_map(fn (array $counts): int => $counts[$step] ?? 0, $byMoment)), array_combine($steps, $steps)),
            ];
        }

        $subscribers = $query->subscribers();
        $pushes = $query->pushes($since);
        $opens = $query->appOpens($since);

        return [
            'days' => $this->statsDays,
            'subscribers' => [
                ...$subscribers,
                'platforms' => collect($subscribers['platforms'])->mapWithKeys(fn (int $count, string $platform): array => [PushPlatform::tryFrom($platform)?->label() ?? $platform => $count])->all(),
                'locales' => collect(array_slice($subscribers['locales'], 0, 8, true))->mapWithKeys(fn (int $count, string $locale): array => [(app(LocaleManager::class)->supported()[$locale]['label'] ?? $locale) => $count])->all(),
            ],
            'offers' => $offers,
            'pushes' => collect(PushKind::messages())->mapWithKeys(fn (PushKind $kind): array => [$kind->label() => $pushes[$kind->value] ?? ['queued' => 0, 'waiting' => 0, 'sent' => 0, 'shown' => 0, 'opened' => 0, 'openedSent' => 0, 'dropped' => 0]])->all(),
            'app' => collect(InstallPlatform::cases())->mapWithKeys(fn (InstallPlatform $platform): array => [$platform->label() => $opens[$platform->value] ?? ['opens' => 0, 'people' => 0]])->all(),
            'analyticsUrl' => GrowthAnalyticsPage::canAccess() ? GrowthAnalyticsPage::getUrl() : null,
        ];
    }

    /** Each kind's English and switch as saved, for its card to edit. */
    private function loadDrafts(): void
    {
        foreach (PushMessage::query()->get() as $message) {
            $this->drafts[$message->kind->value] = ['title' => $message->title, 'body' => $message->body, 'enabled' => $message->enabled];
            $this->messageVersions[$message->kind->value] = $message->lock_version;
        }
    }

    /** Whatever a link or a forged update put in the URL, read as something the page offers. */
    private function normalize(): void
    {
        $this->tab = in_array($this->tab, ['setup', 'messages', 'asking', 'stats'], true) ? $this->tab : 'setup';
        $this->statsDays = in_array($this->statsDays, [7, 30, 90], true) ? $this->statsDays : 30;
        $this->previewLocale = is_string($this->previewLocale) && array_key_exists($this->previewLocale, app(LocaleManager::class)->supported())
            ? $this->previewLocale
            : TranslatableField::REFERENCE_LOCALE;
    }

    private function admin(): User
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        return $user;
    }

    /**
     * The settings' version with the values it holds, never one without the
     * other: a Save after someone else's sends what this page now shows.
     */
    private function loadSettings(PushSetting $settings): void
    {
        $this->lockVersion = $settings->lock_version;
        $chosen = $settings->askMoments();
        $this->askMoments = collect(PushAskMoment::cases())->mapWithKeys(fn (PushAskMoment $moment): array => [$moment->value => in_array($moment, $chosen, true)])->all();
        $this->askAgainDays = $settings->ask_again_days;
        $this->installMode = $settings->install_mode->value;
        $platforms = $settings->installPlatforms();
        $this->installPlatforms = collect(InstallPlatform::cases())->mapWithKeys(fn (InstallPlatform $platform): array => [$platform->value => in_array($platform, $platforms, true)])->all();
    }

    /** @param  callable(): void  $change */
    private function attempt(callable $change): void
    {
        try {
            $change();
        } catch (CannotManagePushException $exception) {
            // Changed by someone else meanwhile: what they saved replaces this page's draft, for a fresh look first.
            if ($exception->isStale()) {
                $this->loadSettings(PushSetting::current());
            }

            $this->toast($exception->getMessage(), 'danger');
        }
    }

    private function toast(string $message, string $tone): void
    {
        $this->dispatch('rg-admin-toast', message: $message, tone: $tone);
    }
}
