<?php

namespace App\Livewire\Push;

use App\Actions\Push\MarkPushSubscriptionSeenAction;
use App\Actions\Push\SetPushChoicesAction;
use App\Enums\PushKind;
use App\Enums\PushMode;
use App\Models\PushMessage;
use App\Models\PushSetting;
use App\Models\PushSubscription;
use App\Models\User;
use App\Support\Engagement\EngagementOnSite;
use App\Support\Games\Play\GameVisitorResolver;
use App\Support\Privacy\MeasurementChoice;
use App\Support\Push\PushServiceHosts;
use App\Support\Push\PushSessionSubscriptions;
use App\Support\View\AppLayoutData;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;
use SensitiveParameter;

/**
 * Where a person chooses which pushes they get (docs/architecture/push.md,
 * "Subscriptions"), guest or member. The browser says which subscription is
 * its own — its address and auth secret, which only it and the site know —
 * so the page shows that device's choices: the kinds it gets, a rest of
 * seven days, turning notifications off on it. A member's choices follow
 * them to every device they are signed in on.
 *
 * A page of its own for a guest. A member has it where they edit their
 * profile, under what their bell tells them (NoticeChoices).
 */
final class NotificationSettingsPage extends Component
{
    /** This browser's subscription, once it has said which it is; never set by the browser itself. */
    #[Locked]
    public ?int $subscriptionId = null;

    /** Whether this browser came with a subscription: once it is turned off, the page still has where to say so. */
    #[Locked]
    public bool $cameSubscribed = false;

    /** Whether this is a member's profile's section, not the page. */
    #[Locked]
    public bool $onProfile = false;

    /**
     * The browser's subscription, as resources/js/push.js reads it from the browser.
     *
     * @param  mixed  $subscription  PushSubscription.toJSON()
     */
    public function identify(#[SensitiveParameter] mixed $subscription, mixed $standalone = false, mixed $timezone = null): void
    {
        $endpoint = is_array($subscription) ? ($subscription['endpoint'] ?? null) : null;
        $auth = is_array($subscription) && is_array($subscription['keys'] ?? null) ? ($subscription['keys']['auth'] ?? null) : null;
        $canonical = is_string($endpoint) ? app(PushServiceHosts::class)->canonical($endpoint) : null;
        $found = $canonical !== null && is_string($auth) ? PushSubscription::identified($canonical, $auth) : null;
        $this->subscriptionId = $found?->id;

        if ($found !== null) {
            $this->cameSubscribed = true;
            $browser = MeasurementChoice::isOff(request()) ? null : (new GameVisitorResolver(request()))->browserHash();
            app(MarkPushSubscriptionSeenAction::class)->handle($canonical, (string) $auth, $this->user(), app()->getLocale(), $browser, $standalone === true, $timezone);
            PushSessionSubscriptions::remember(request(), (int) $found->id);
        }
    }

    public function toggleKind(mixed $kind): void
    {
        $chosen = is_string($kind) ? PushKind::tryFrom($kind) : null;
        $subscription = $this->subscription();

        if ($chosen === null || $subscription === null || ! in_array($chosen, PushKind::messages(), true)) {
            return;
        }

        app(SetPushChoicesAction::class)->toggle($subscription, $this->user(), $chosen);
        $this->dispatch('push-settings-saved');
    }

    public function pause(): void
    {
        $this->rest(true);
    }

    public function resume(): void
    {
        $this->rest(false);
    }

    public function turnOff(): void
    {
        $subscription = $this->subscription();

        if ($subscription !== null) {
            app(SetPushChoicesAction::class)->turnOff($subscription);
        }

        $this->subscriptionId = null;
        $this->dispatch('push-turned-off');
    }

    public function render(): View
    {
        $settings = PushSetting::current();
        $subscription = $this->subscription();
        $user = $this->user();

        return view('livewire.push.notification-settings-page', [
            // Offered here only where someone could subscribe: everyone in the On mode, administrators in the Test mode.
            'available' => $settings->hasKeys() && ($settings->mode === PushMode::On || ($settings->mode === PushMode::Test && $user?->can('manage-push-notifications'))),
            'publicKey' => (string) $settings->vapid_public_key,
            'subscription' => $subscription,
            'kinds' => PushMessage::query()->where('enabled', true)->get()
                ->sortBy(fn (PushMessage $message): int => (int) array_search($message->kind, PushKind::messages(), true))
                ->map(fn (PushMessage $message): PushKind => $message->kind)
                ->filter(fn (PushKind $kind): bool => in_array($kind, PushKind::messages(), true))
                // Leaderboards rank members while Engagement is on the site: a guest, or anyone while it is off, has none.
                ->reject(fn (PushKind $kind): bool => $kind === PushKind::Overtaken && ! app(EngagementOnSite::class)->isForMember($user))
                ->values()->all(),
            'resting' => $subscription?->paused_until !== null && $subscription->paused_until->isAfter(CarbonImmutable::now()),
            'guest' => $user === null,
        ])->layout('layouts.app', app(AppLayoutData::class)->toArray())->title(__('push.settings.title'));
    }

    private function rest(bool $resting): void
    {
        $subscription = $this->subscription();

        if ($subscription !== null) {
            app(SetPushChoicesAction::class)->pause($subscription, $this->user(), $resting);
            $this->dispatch('push-settings-saved');
        }
    }

    private function subscription(): ?PushSubscription
    {
        return $this->subscriptionId === null ? null : PushSubscription::query()->active()->find($this->subscriptionId);
    }

    private function user(): ?User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : null;
    }
}
