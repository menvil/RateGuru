<?php

use App\Models\User;
use Illuminate\Support\Facades\Notification;

it('renders feed interface in Russian locale', function () {
    $this->withSession(['locale' => 'ru'])
        ->get(route('feed'))
        ->assertOk()
        ->assertSee('Популярное')
        ->assertSee('Войти');
});

it('renders feed interface in Bulgarian locale', function () {
    $this->withSession(['locale' => 'bg'])
        ->get(route('feed'))
        ->assertOk()
        ->assertSee('Популярно')
        ->assertSee('Вход');
});

it('renders feed interface in English by default', function () {
    $this->get(route('feed'))
        ->assertOk()
        ->assertSee('Hot')
        ->assertSee('Log in');
});

it('renders the sign-in screen in the visitor language through named keys', function (string $locale) {
    offerEveryInstalledLocale();

    $this->withSession(['locale' => $locale])
        ->get(route('login'))
        ->assertOk()
        ->assertSee(__('auth.fields.email', [], $locale))
        ->assertSee(__('auth.fields.password', [], $locale))
        ->assertSee(__('auth.login.remember', [], $locale))
        ->assertSee(__('auth.login.forgot_password', [], $locale))
        ->assertSee(__('auth.login.action', [], $locale))
        // The English these screens used to carry as JSON prose keys.
        ->assertDontSee('Remember me')
        ->assertDontSee('Forgot your password?');
})->with(representativeTranslatedLocales());

it('renders the registration and password screens in the visitor language', function (string $locale) {
    offerEveryInstalledLocale();

    $this->withSession(['locale' => $locale])
        ->get(route('register'))
        ->assertOk()
        ->assertSee(__('auth.fields.password_confirmation', [], $locale))
        ->assertSee(__('auth.register.action', [], $locale))
        ->assertDontSee('Confirm password');

    $this->withSession(['locale' => $locale])
        ->get(route('password.request'))
        ->assertOk()
        ->assertSee(__('auth.forgot_password.intro', [], $locale))
        ->assertSee(__('auth.forgot_password.action', [], $locale))
        ->assertDontSee('Email me a link');
})->with(representativeTranslatedLocales());

it('renders account settings in the account language', function (string $locale) {
    offerEveryInstalledLocale();
    $user = User::factory()->create(['locale' => $locale]);

    $this->actingAs($user)
        ->get(route('profile.edit'))
        ->assertOk()
        ->assertSee(__('profile.information.title', [], $locale))
        ->assertSee(__('profile.password.update_title', [], $locale))
        ->assertSee(__('profile.delete.title', [], $locale))
        ->assertSee(__('profile.delete.confirm_title', [], $locale))
        ->assertSee(__('profile.delete.action', [], $locale))
        ->assertDontSee('Delete account')
        ->assertDontSee('Profile information')
        ->assertDontSee('Update password');
})->with(representativeTranslatedLocales());

it('translates, in every language, the lines these screens used to carry as English prose', function () {
    // The screens above are drawn for the languages whose code path differs.
    // What any other language can still get wrong is its own text: a line
    // left as the English it replaced, which the parity check cannot tell
    // from a translation. Every language, without a request each.
    $lines = ['auth.login.remember', 'auth.login.forgot_password', 'auth.fields.password_confirmation', 'auth.forgot_password.action', 'auth.forgot_password.not_arrived', 'auth.forgot_password.sent_again', 'profile.delete.title', 'profile.information.title', 'profile.password.update_title'];

    foreach (translatedLocales() as $locale) {
        foreach ($lines as $key) {
            expect(__($key, [], $locale))->not->toBe(__($key, [], 'en'), "{$key} is still English in {$locale}");
        }
    }
});

it('names the failing field in the visitor language', function (string $locale) {
    offerEveryInstalledLocale();

    $this->withSession(['locale' => $locale])
        ->from(route('register'))
        ->post(route('register'), ['name' => 'Reader', 'email' => '', 'password' => 'long-enough-password', 'password_confirmation' => 'long-enough-password', 'age_terms' => '1'])
        ->assertSessionHasErrors([
            'email' => __('validation.required', ['attribute' => __('validation.attributes.email', [], $locale)], $locale),
        ]);
})->with(representativeLocales());

it('reports a password reset link in the visitor language', function (string $locale) {
    offerEveryInstalledLocale();
    Notification::fake();
    User::factory()->create(['email' => "reader-{$locale}@example.test"]);

    $this->withSession(['locale' => $locale])
        ->from(route('password.request'))
        ->post(route('password.email'), ['email' => "reader-{$locale}@example.test"])
        ->assertRedirect(route('password.request'));

    $this->withSession(['locale' => $locale])
        ->get(route('password.request'))
        ->assertSee(__('passwords.sent', [], $locale))
        ->assertSee(__('auth.forgot_password.not_arrived', [], $locale));
})->with(representativeLocales());
