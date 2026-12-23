<?php

use App\Models\Post;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Notification;

/*
 * A reset link requested from the authentication modal: the same
 * POST /forgot-password, SendPasswordResetLinkRequest and
 * SendPasswordResetLinkAction as the standalone page, plus the way back to
 * the page the modal was opened on — with the modal open again, in the same
 * state, saying what happened.
 */

it('emails the link and comes back to the page with the modal saying so', function () {
    Notification::fake();
    $post = Post::factory()->published()->create();
    $user = User::factory()->create(['email' => 'ivan@example.com']);
    $page = route('posts.show', $post, absolute: false).'?from=feed';

    $this->post('/forgot-password', ['email' => 'ivan@example.com'] + authModalFields('forgot-password', $page))
        ->assertRedirect($page)
        ->assertSessionHasNoErrors();

    Notification::assertSentTo($user, ResetPassword::class);

    $modal = authModalElement($this->get($page)->assertOk()->getContent());
    $xpath = new DOMXPath($modal->ownerDocument);

    expect($modal->getAttribute('data-auth-modal-open'))->toBe('true')
        ->and($modal->getAttribute('data-auth-modal-mode'))->toBe('forgot-password')
        ->and($xpath->evaluate('string(.//*[@data-testid="auth-modal-forgot-password-panel"]//*[@data-testid="auth-modal-reset-link-sent"])', $modal))
        ->toContain(trans('passwords.sent'))
        ->toContain('ivan@example.com')
        ->toContain(trans('auth.forgot_password.not_arrived'))
        // Said of the reset link alone: the sign-in screen beside it says nothing of it.
        ->and($xpath->query('.//*[@data-testid="auth-modal-sign-in-panel"]//*[@data-testid="auth-modal-reset-link-sent"]', $modal)->length)->toBe(0)
        // The form is kept behind it for Change, with the address to put right.
        ->and($xpath->evaluate('string(.//input[@id="modal-forgot-password-email"]/@value)', $modal))->toBe('ivan@example.com');
});

it('comes back to the same screen when the link is asked for again too soon', function (array $surface, string $from, string $testId) {
    Notification::fake();
    User::factory()->create(['email' => 'ivan@example.com']);
    $send = fn (array $extra = []) => $this->from($from)->post('/forgot-password', ['email' => 'ivan@example.com'] + $surface + $extra)->assertRedirect($from);

    $send();
    $send(['_auth_resend' => '1']);

    $page = livewireDom($this->get($from)->assertOk()->getContent());
    $screen = '//*[@data-testid="'.$testId.'-sent"]';

    expect($page->evaluate("string({$screen})"))->toContain('ivan@example.com')
        ->and($page->evaluate("string({$screen}//*[@data-testid=\"{$testId}-refused\"])"))->toContain(trans('passwords.throttled'));
    Notification::assertCount(1);
})->with([
    'the dialog' => fn (): array => [authModalFields('forgot-password', '/?sort=top'), '/?sort=top', 'auth-modal-reset-link'],
    'the page' => fn (): array => [[], '/forgot-password', 'reset-link'],
]);

it('says that a link asked for again was sent again, not the same as before', function (array $surface, string $from, string $testId) {
    Notification::fake();
    User::factory()->create(['email' => 'ivan@example.com']);
    $send = fn (array $extra = []) => $this->from($from)->post('/forgot-password', ['email' => 'ivan@example.com'] + $surface + $extra)->assertRedirect($from);
    $says = fn (): string => livewireDom($this->get($from)->assertOk()->getContent())->evaluate('string(//*[@data-testid="'.$testId.'-sent"]//*[@role="status"])');

    $send();
    expect($says())->toContain(trans('passwords.sent'));

    $this->travel(2)->minutes();
    $send(['_auth_resend' => '1']);

    expect($says())->toContain(trans('auth.forgot_password.sent_again'))->not->toContain(trans('passwords.sent'));
    Notification::assertCount(2);
})->with([
    'the dialog' => fn (): array => [authModalFields('forgot-password', '/?sort=top'), '/?sort=top', 'auth-modal-reset-link'],
    'the page' => fn (): array => [[], '/forgot-password', 'reset-link'],
]);

it('shows the form, not the screen of a link sent, when the form itself was refused', function () {
    Notification::fake();
    User::factory()->create(['email' => 'ivan@example.com']);
    $send = fn () => $this->from('/forgot-password')->post('/forgot-password', ['email' => 'ivan@example.com']);

    $send();
    $send();

    $this->get('/forgot-password')->assertOk()
        ->assertSee(trans('auth.forgot_password.intro'))
        ->assertSee(trans('passwords.throttled'))
        ->assertDontSee('data-testid="reset-link-sent"', false);
});

it('reopens the modal in the reset-link state when the address has no account', function () {
    Notification::fake();
    $page = '/?sort=top';

    $this->post('/forgot-password', ['email' => 'nobody@example.com'] + authModalFields('forgot-password', $page))
        ->assertRedirect($page);

    Notification::assertNothingSent();

    // Followed straight away, the way a browser does: reading the session's
    // errors in between would consume them before the page can show them.
    $modal = authModalElement($this->get($page)->assertOk()->getContent());
    $xpath = new DOMXPath($modal->ownerDocument);

    expect($modal->getAttribute('data-auth-modal-open'))->toBe('true')
        ->and($modal->getAttribute('data-auth-modal-mode'))->toBe('forgot-password')
        ->and($xpath->evaluate('string(.//*[@data-testid="auth-modal-forgot-password-panel"])', $modal))->toContain(trans('passwords.user'))
        ->and($xpath->evaluate('string(.//input[@id="modal-forgot-password-email"]/@value)', $modal))->toBe('nobody@example.com')
        // The login form of the same dialog shares the field name, not the error.
        ->and($xpath->evaluate('string(.//*[@data-testid="auth-modal-sign-in-panel"])', $modal))->not->toContain(trans('passwords.user'))
        ->and($xpath->evaluate('string(.//input[@data-testid="auth-modal-login-email"]/@value)', $modal))->toBe('')
        ->and($xpath->evaluate('string(.//*[@data-testid="modal-email-first"]/@x-data)', $modal))->toContain("email: ''");
});

it('keeps the errors of a failed modal request in the bag of the modal', function (string $email, string $messageKey) {
    $response = $this->post('/forgot-password', ['email' => $email] + authModalFields('forgot-password', '/posts/123'));

    $response->assertRedirect('/posts/123');
    $response->assertSessionHasErrorsIn('authModal', ['email' => trans($messageKey, ['attribute' => 'email'])]);
    $response->assertSessionDoesntHaveErrors(['email']);
    $response->assertSessionHasInput('email', $email);
})->with([
    'no account for the address' => ['nobody@example.com', 'passwords.user'],
    'not an address at all' => ['not-an-email', 'validation.email'],
]);

it('reports a second request inside the throttle window in the modal too', function () {
    Notification::fake();
    User::factory()->create(['email' => 'ivan@example.com']);
    $request = fn () => $this->post('/forgot-password', ['email' => 'ivan@example.com'] + authModalFields('forgot-password', '/posts/123'));

    $request()->assertSessionHasNoErrors();

    $request()
        ->assertRedirect('/posts/123')
        ->assertSessionHasErrorsIn('authModal', ['email' => trans('passwords.throttled')]);
});

it('never follows a hostile return path after requesting a link', function (mixed $returnTo) {
    Notification::fake();
    User::factory()->create(['email' => 'ivan@example.com']);

    $this->post('/forgot-password', [
        'email' => 'ivan@example.com',
        '_auth_surface' => 'modal',
        '_auth_mode' => 'forgot-password',
        '_auth_return_to' => $returnTo,
    ])->assertRedirect('/');
})->with('hostile return paths');

it('leaves the standalone page answering on the page itself', function () {
    Notification::fake();
    User::factory()->create(['email' => 'ivan@example.com']);

    $this->from('/forgot-password')
        ->post('/forgot-password', ['email' => 'ivan@example.com'])
        ->assertRedirect('/forgot-password')
        ->assertSessionMissing('auth_modal');

    // Where it went, in place of the question for the email; the next visit asks again.
    $this->get('/forgot-password')->assertOk()
        ->assertSee('data-testid="reset-link-sent"', false)
        ->assertSee(trans('passwords.sent'))
        ->assertSeeInOrder(['data-testid="reset-link-email"', 'ivan@example.com'], false);
    $this->get('/forgot-password')->assertOk()
        ->assertDontSee('data-testid="reset-link-sent"', false);

    $this->from('/forgot-password')
        ->post('/forgot-password', ['email' => 'nobody@example.com'])
        ->assertRedirect('/forgot-password')
        ->assertSessionHasErrors(['email' => trans('passwords.user')]);
});
