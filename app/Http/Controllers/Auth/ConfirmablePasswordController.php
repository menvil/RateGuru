<?php

namespace App\Http\Controllers\Auth;

use App\Actions\Auth\ConfirmPasswordAction;
use App\Enums\SocialProvider;
use App\Exceptions\Auth\SocialAuthenticationException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ConfirmPasswordRequest;
use App\Models\User;
use App\Queries\UserConnectedAccountsQuery;
use App\Support\Auth\ProviderRoundTripLanguage;
use App\Support\Auth\RecentConfirmation;
use App\Support\Auth\SocialLinkContext;
use App\Support\Auth\SocialProviderAvailability;
use App\Support\Auth\SocialProviderGateway;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\RedirectResponse as ProviderRedirect;

/**
 * Confirming that whoever holds the session holds the account too
 * (RecentConfirmation): with the account's password, or — for an account
 * that has none, made through Google or Facebook — by signing in again with
 * a provider connected to it.
 */
class ConfirmablePasswordController extends Controller
{
    /**
     * Show the confirmation page: the password field, or the connected
     * providers that can be used right now.
     */
    public function show(Request $request, UserConnectedAccountsQuery $connectedAccounts, SocialProviderAvailability $socialProviders): View
    {
        $user = $request->user();

        assert($user instanceof User);

        $connected = $connectedAccounts->forUser($user, $socialProviders->available());

        return view('auth.confirm-password', [
            'hasPassword' => $user->hasPassword(),
            'providers' => array_values(array_filter(
                $connected->providers(),
                fn (SocialProvider $provider): bool => $connected->accountFor($provider) !== null && $connected->isAvailable($provider),
            )),
        ]);
    }

    /**
     * Confirm the user's password.
     */
    public function store(ConfirmPasswordRequest $request, ConfirmPasswordAction $confirmPassword): RedirectResponse
    {
        /** @var array{password: string} $validated */
        $validated = $request->validated();
        $user = $request->user();

        assert($user instanceof User);

        $confirmPassword->execute($user, $validated['password']);

        RecentConfirmation::record($request->session(), now()->getTimestamp());

        return redirect()->intended(route('dashboard', absolute: false))
            ->with('toast', ['message' => __('auth.confirm_identity.confirmed')]);
    }

    /**
     * Confirm with a provider connected to the account: the provider round
     * trip, recorded as a confirmation for this account and provider, which
     * SocialAuthController finishes.
     */
    public function provider(
        Request $request,
        SocialProvider $provider,
        SocialProviderGateway $gateway,
        UserConnectedAccountsQuery $connectedAccounts,
        SocialProviderAvailability $socialProviders,
    ): RedirectResponse|ProviderRedirect {
        $user = $request->user();

        assert($user instanceof User);

        // An account with a password confirms with it, as the page offers.
        if ($user->hasPassword()) {
            return redirect()->route('password.confirm');
        }

        if ($connectedAccounts->forUser($user, $socialProviders->available())->accountFor($provider) === null) {
            return redirect()->route('password.confirm')->withErrors([
                'provider' => __('profile.connected.not_connected_error', ['provider' => $provider->label()]),
            ]);
        }

        try {
            $response = $gateway->redirectToConfirm($provider);
        } catch (SocialAuthenticationException $exception) {
            return redirect()->route('password.confirm')->withErrors(['provider' => $exception->userMessage()]);
        }

        SocialLinkContext::startConfirming($user, $provider, now())->remember($request->session());
        ProviderRoundTripLanguage::remember($request->session());

        return $response;
    }
}
