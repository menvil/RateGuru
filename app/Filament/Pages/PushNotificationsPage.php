<?php

namespace App\Filament\Pages;

use App\Actions\Push\CreatePushKeysAction;
use App\Actions\Push\RemovePushSubscriptionAction;
use App\Actions\Push\SavePushSubscriptionAction;
use App\Actions\Push\SendPushTestAction;
use App\Actions\Push\SetPushModeAction;
use App\Enums\PushDeliveryStatus;
use App\Enums\PushKind;
use App\Enums\PushMode;
use App\Exceptions\Push\CannotManagePushException;
use App\Exceptions\Push\PushSubscriptionRefusedException;
use App\Filament\Support\AdminNavigationGroup;
use App\Models\PushDelivery;
use App\Models\PushSetting;
use App\Models\PushSubscription;
use App\Models\User;
use App\Support\Push\PushServiceHosts;
use App\Support\Push\PushSubscriptionInput;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use SensitiveParameter;
use UnitEnum;

/**
 * Growth → Notifications: web push (docs/architecture/push.md). Whom it
 * reaches — nobody, the administrators' own devices, everyone subscribed —
 * the site's VAPID keys, and the administrator's own devices: this browser
 * subscribed from here, and a test sent to every one of them at once, which
 * shows the keys, the encryption and the push services all work before
 * anyone else gets a thing.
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

    public static function canAccess(): bool
    {
        return Gate::allows('manage-push-notifications');
    }

    public function mount(): void
    {
        $this->lockVersion = PushSetting::current()->lock_version;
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

        return [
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

    private function admin(): User
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        return $user;
    }

    /** @param  callable(): void  $change */
    private function attempt(callable $change): void
    {
        try {
            $change();
        } catch (CannotManagePushException $exception) {
            if ($exception->isStale()) {
                $this->lockVersion = PushSetting::current()->lock_version;
            }

            $this->toast($exception->getMessage(), 'danger');
        }
    }

    private function toast(string $message, string $tone): void
    {
        $this->dispatch('rg-admin-toast', message: $message, tone: $tone);
    }
}
