<?php

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;

/*
 * An account created through a provider has no password at all. Every
 * existing password flow must treat that as "no credential" — failing with
 * its normal generic outcome, never with an exception — and password reset
 * must remain the one way to obtain a password later.
 */

it('stores no password hash at all for a social-only account', function () {
    $user = User::factory()->withoutPassword()->create();

    $this->assertDatabaseHas('users', ['id' => $user->id, 'password' => null]);
    expect($user->fresh()->password)->toBeNull();
});

it('refuses password login for a social-only account with the generic failure', function (string $password) {
    $user = User::factory()->withoutPassword()->create();

    $response = $this->post('/login', ['email' => $user->email, 'password' => $password]);

    $response->assertSessionHasErrors(['email' => trans('auth.failed')]);
    $this->assertGuest();
})->with(['password', 'wrong-password']);

it('fails password confirmation safely for a social-only account', function () {
    $user = User::factory()->withoutPassword()->create();

    $response = $this->actingAs($user)->from('/confirm-password')->post('/confirm-password', ['password' => 'anything']);

    $response->assertRedirect('/confirm-password');
    $response->assertSessionHasErrors('password');
    expect(session('auth.password_confirmed_at'))->toBeNull();
});

it('still renders the password confirmation screen for a social-only account', function () {
    $user = User::factory()->withoutPassword()->create();

    $this->actingAs($user)->get('/confirm-password')->assertOk();
});

it('fails a password update safely for a social-only account', function () {
    $user = User::factory()->withoutPassword()->create();

    $response = $this->actingAs($user)->from('/profile')->put('/password', [
        'current_password' => 'anything',
        'password' => 'new-password',
        'password_confirmation' => 'new-password',
    ]);

    $response->assertRedirect('/profile');
    $response->assertSessionHasErrorsIn('updatePassword', 'current_password');
    expect($user->fresh()->password)->toBeNull();
});

it('lets a social-only account obtain a password through the reset flow', function () {
    Notification::fake();
    $user = User::factory()->withoutPassword()->create();

    $this->post('/forgot-password', ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user): bool {
        $this->post('/reset-password', [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => 'chosen-password',
            'password_confirmation' => 'chosen-password',
        ])->assertSessionHasNoErrors()->assertRedirect(route('login'));

        return true;
    });

    expect(Hash::check('chosen-password', (string) $user->fresh()->password))->toBeTrue();

    $this->post('/login', ['email' => $user->email, 'password' => 'chosen-password']);
    $this->assertAuthenticatedAs($user);
});

it('writes about setting a first password to an account without one, and about a reset to any other', function (?string $password, string $letter, string $other, bool $first) {
    $user = User::factory()->create(['password' => $password, 'name' => 'Reader']);
    $mail = renderedMail(new ResetPassword('a-token'), $user);
    $body = html_entity_decode(strip_tags($mail['body']), ENT_QUOTES | ENT_HTML5);

    expect($mail['subject'])->toBe(trans("mail.{$letter}.subject"))
        ->and($body)->toContain(trans("mail.{$letter}.line"))
        ->and($body)->toContain(trans("mail.{$letter}.expire", ['count' => 60]))
        ->and($body)->toContain(trans('mail.reset.ignore'))
        ->and($body)->not->toContain(trans("mail.{$other}.line"))
        ->and(livewireDom($mail['body'])->evaluate('count(//a[contains(@href, "/reset-password/a-token?email=") and normalize-space() = "'.trans("mail.{$letter}.action").'"])'))->toBe(1.0)
        ->and(str_contains($mail['body'], 'first=1'))->toBe($first);
})->with([
    'made through Google or Facebook' => [null, 'set_password', 'reset', true],
    'with a password' => ['a-long-enough-password', 'reset', 'set_password', false],
]);

it('speaks of setting a password on the page the first one\'s link opens, and once it is set', function () {
    Notification::fake();
    $user = User::factory()->withoutPassword()->create();
    $this->post('/forgot-password', ['email' => $user->email]);
    $token = Notification::sent($user, ResetPassword::class)->sole()->token;
    $page = fn (string $query): DOMXPath => livewireDom((string) $this->get("/reset-password/{$token}?email=".urlencode($user->email).$query)->assertOk()->getContent());
    $button = 'normalize-space(//form//button[@type="submit"])';

    $first = $page('&first=1');
    expect($first->evaluate($button))->toBe(trans('profile.password.set_title'))
        ->and($first->evaluate('string(//title)'))->toContain(trans('profile.password.set_title'))
        ->and($first->evaluate('string(//form//input[@name="first"]/@value)'))->toBe('1');

    $ordinary = $page('');
    expect($ordinary->evaluate($button))->toBe(trans('auth.reset_password.action'))
        ->and($ordinary->evaluate('count(//form//input[@name="first"])'))->toBe(0.0);

    $this->post('/reset-password', ['token' => $token, 'email' => $user->email, 'password' => 'chosen-password', 'password_confirmation' => 'chosen-password', 'first' => '1'])
        ->assertRedirect(route('login'))
        ->assertSessionHas('status', trans('profile.password.set_done'));
});

it('rolls the nullable password column back without leaving NULLs or usable credentials behind', function () {
    $migration = require database_path('migrations/2026_09_11_100000_make_users_password_nullable.php');
    $first = User::factory()->withoutPassword()->create();
    $second = User::factory()->withoutPassword()->create();
    $withPassword = User::factory()->create();
    $hashBefore = $withPassword->password;

    $passwordColumn = fn (): array => collect(Schema::getColumns('users'))->firstWhere('name', 'password');
    $storedPassword = fn (User $user): ?string => DB::table('users')->where('id', $user->id)->value('password');

    try {
        $migration->down();

        expect($passwordColumn()['nullable'])->toBeFalse()
            ->and($storedPassword($withPassword))->toBe($hashBefore)
            ->and($storedPassword($first))->not->toBeNull()
            ->and($storedPassword($second))->not->toBeNull()
            // Each backfilled row gets its own hash, and none of them is a
            // credential anybody could know.
            ->and($storedPassword($first))->not->toBe($storedPassword($second))
            ->and(Hash::check('password', (string) $storedPassword($first)))->toBeFalse();
    } finally {
        $migration->up();

        // MariaDB commits implicitly on ALTER TABLE, which ends the test
        // transaction that would otherwise discard these rows.
        DB::table('users')->whereIn('id', [$first->id, $second->id, $withPassword->id])->delete();
    }

    expect($passwordColumn()['nullable'])->toBeTrue();
});

it('keeps the profile page working for a social-only account', function () {
    $user = User::factory()->withoutPassword()->create();

    $this->actingAs($user)->get('/profile')->assertOk();
});
