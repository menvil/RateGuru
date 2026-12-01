<?php

namespace App\Http\Controllers;

use App\Actions\Auth\ScreenEmailChangeAction;
use App\Actions\Profile\DeleteUserAccountAction;
use App\Actions\Profile\UpdateUserIdentityAction;
use App\Exceptions\Profile\CannotUpdateProfileException;
use App\Exceptions\Profile\ProfileEmailChangedMeanwhileException;
use App\Http\Requests\DeleteUserRequest;
use App\Http\Requests\ProfileUpdateRequest;
use App\Models\User;
use App\Queries\UserConnectedAccountsQuery;
use App\Support\Auth\RecentConfirmation;
use App\Support\Auth\SocialProviderAvailability;
use App\View\Components\AccountRestrictionNotice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Redirect;
use Illuminate\View\View;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(
        Request $request,
        UserConnectedAccountsQuery $connectedAccounts,
        SocialProviderAvailability $socialProviders,
    ): View {
        $user = $request->user();

        assert($user instanceof User);

        return view('profile.edit', [
            'user' => $user,
            'connectedAccounts' => $connectedAccounts->forUser($user, $socialProviders->available()),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(
        ProfileUpdateRequest $request,
        UpdateUserIdentityAction $updateIdentity,
        ScreenEmailChangeAction $screenEmailChange,
    ): RedirectResponse {
        /** @var array{name: string, username: string, email: string} $validated */
        $validated = Arr::only($request->validated(), ['name', 'username', 'email']);
        $user = $request->user();

        assert($user instanceof User);

        $drawnFromEmail = $request->drawnFromEmail();

        // Drawn before the address moved: whatever it shows, it would put the old one back.
        if ($drawnFromEmail !== $user->email) {
            return $this->emailChangedMeanwhile();
        }

        // A new address moves the account and every reset link with it. An
        // account with a password gives it in the form (ProfileUpdateRequest);
        // one without first signs in again with a provider connected to it.
        if (! $user->hasPassword() && $validated['email'] !== $user->email && ! RecentConfirmation::isFresh($request->session(), now()->getTimestamp())) {
            return RecentConfirmation::requireFirst($request->session(), route('profile.edit', absolute: false));
        }

        $screenEmailChange->execute($user, $validated['email']);

        try {
            $updateIdentity->execute($user, $validated, drawnFromEmail: $drawnFromEmail);
        } catch (ProfileEmailChangedMeanwhileException) {
            return $this->emailChangedMeanwhile();
        } catch (CannotUpdateProfileException) {
            // A sanctioned account still sees the form; it is told why the
            // change was refused instead of getting an error page.
            return Redirect::route('profile.edit')->withErrors([
                'name' => __(AccountRestrictionNotice::messageKeyFor($user->status) ?? 'ui.account_restriction.shadowbanned'),
            ]);
        }

        return Redirect::route('profile.edit')->with('status', 'profile-updated');
    }

    private function emailChangedMeanwhile(): RedirectResponse
    {
        return Redirect::route('profile.edit')->withErrors([
            'email' => __('profile.information.email_changed_meanwhile'),
        ]);
    }

    /**
     * Delete the user's account.
     */
    public function destroy(
        DeleteUserRequest $request,
        DeleteUserAccountAction $deleteAccount,
    ): RedirectResponse {
        $user = $request->user();

        assert($user instanceof User);

        $deleteAccount->execute($user);

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }
}
