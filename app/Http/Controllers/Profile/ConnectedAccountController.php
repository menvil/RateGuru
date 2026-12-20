<?php

namespace App\Http\Controllers\Profile;

use App\Actions\Auth\UnlinkSocialAccountAction;
use App\Enums\SocialProvider;
use App\Exceptions\Auth\CannotDisconnectSocialAccountException;
use App\Exceptions\Auth\SocialAuthenticationException;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Auth\ProviderRoundTripLanguage;
use App\Support\Auth\RecentConfirmation;
use App\Support\Auth\SocialLinkContext;
use App\Support\Auth\SocialProviderAvailability;
use App\Support\Auth\SocialProviderGateway;
use App\Support\Profile\ConnectedAccountsResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\RedirectResponse as ProviderRedirect;

class ConnectedAccountController extends Controller
{
    /**
     * Start connecting a provider to the signed-in account — once whoever
     * holds the session has confirmed they hold the account too. The server
     * records the intent — this account, this provider — before the
     * provider round trip, and only a callback that matches it attaches
     * the identity.
     */
    public function store(Request $request, SocialProvider $provider, SocialProviderGateway $gateway, SocialProviderAvailability $availability): ProviderRedirect
    {
        $user = $request->user();

        assert($user instanceof User);

        // Refused before the round trip rather than after it: the callback
        // would refuse it anyway (LinkSocialAccountAction).
        if (! $user->mayConnectSignIns()) {
            return ConnectedAccountsResponse::failure(SocialAuthenticationException::addressUnconfirmed($provider)->userMessage());
        }

        if (! $availability->isAvailable($provider)) {
            return ConnectedAccountsResponse::failure(SocialAuthenticationException::providerUnavailable($provider)->userMessage());
        }

        // A new way to sign in is as much the holder's to give as one is to
        // take away: a session alone could otherwise connect its own provider
        // and then confirm with it whatever asks for confirmation.
        if (! RecentConfirmation::isFresh($request->session(), now()->getTimestamp())) {
            return RecentConfirmation::requireFirst($request->session(), route('profile.edit', absolute: false).'#'.ConnectedAccountsResponse::FRAGMENT);
        }

        try {
            $response = $gateway->redirect($provider);
        } catch (SocialAuthenticationException $exception) {
            return ConnectedAccountsResponse::failure($exception->userMessage());
        }

        SocialLinkContext::start($user, $provider, now())->remember($request->session());
        ProviderRoundTripLanguage::remember($request->session());

        return $response;
    }

    /**
     * Disconnect a provider from the signed-in account — once whoever holds
     * the session has confirmed they hold the account too: a way to sign in
     * is not removed on the strength of a session alone.
     */
    public function destroy(Request $request, SocialProvider $provider, UnlinkSocialAccountAction $unlink): RedirectResponse
    {
        $user = $request->user();

        assert($user instanceof User);

        if (! RecentConfirmation::isFresh($request->session(), now()->getTimestamp())) {
            return RecentConfirmation::requireFirst($request->session(), route('profile.edit', absolute: false).'#'.ConnectedAccountsResponse::FRAGMENT);
        }

        try {
            $unlink->execute($user, $provider);
        } catch (CannotDisconnectSocialAccountException $exception) {
            return ConnectedAccountsResponse::failure($exception->userMessage());
        }

        return ConnectedAccountsResponse::success(
            __('profile.connected.disconnected', ['provider' => $provider->label()]),
        );
    }
}
