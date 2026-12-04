<?php

use App\Models\SocialAccount;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;

/*
 * The sign-in screen's first question: after this email, the password, the
 * rest of a new account, or the provider the account signs in with — asked
 * of guests only, and only so often.
 */

beforeEach(function () {
    RateLimiter::clear('email-sign-in');
});

it('asks for the rest of a new account when no account has the email', function () {
    $this->postJson(route('auth.email'), ['email' => 'nobody@example.test'])
        ->assertOk()
        ->assertExactJson(['step' => 'register', 'providers' => []]);
});

it('asks for the password of an account that has one, however the email was typed', function () {
    User::factory()->create(['email' => 'ivan@example.test']);

    $this->postJson(route('auth.email'), ['email' => '  Ivan@Example.TEST '])
        ->assertOk()
        ->assertExactJson(['step' => 'password', 'providers' => []]);
});

it('names the providers an account without a password signs in with, each on or off right now', function () {
    $user = User::factory()->create(['email' => 'social@example.test', 'password' => null]);
    SocialAccount::factory()->facebook()->for($user)->create();
    SocialAccount::factory()->google()->for($user)->create();
    switchSignInProviders(['google' => true, 'facebook' => false]);

    $this->postJson(route('auth.email'), ['email' => 'social@example.test'])
        ->assertOk()
        ->assertExactJson(['step' => 'provider', 'providers' => [
            ['value' => 'google', 'available' => true],
            ['value' => 'facebook', 'available' => false],
        ]]);
});

it('asks an account with neither a password nor a provider for a password, which the reset link sets', function () {
    User::factory()->create(['email' => 'bare@example.test', 'password' => null]);

    $this->postJson(route('auth.email'), ['email' => 'bare@example.test'])
        ->assertOk()
        ->assertJson(['step' => 'password']);
});

it('refuses what is not an email', function (mixed $email) {
    $this->postJson(route('auth.email'), ['email' => $email])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('email');
})->with(['missing' => null, 'not an address' => 'ivan', 'too long' => str_repeat('a', 250).'@example.test']);

it('answers only guests', function () {
    $this->actingAs(User::factory()->create())
        ->postJson(route('auth.email'), ['email' => 'nobody@example.test'])
        ->assertRedirect();
});

it('answers a client only ten times a minute', function () {
    foreach (range(1, 10) as $ask) {
        $this->postJson(route('auth.email'), ['email' => "person{$ask}@example.test"])->assertOk();
    }

    $this->postJson(route('auth.email'), ['email' => 'one-more@example.test'])->assertTooManyRequests();
});
