<?php

use App\Models\Post;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;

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

it('speaks of setting a password to an account that signs in with a provider, from the dialog and from the sign-in page', function (array $surface, string $from, string $lands, string $testId, string $title) {
    Notification::fake();
    $user = User::factory()->withoutPassword()->create(['email' => 'ivan@example.com']);
    $send = fn (array $extra = []) => $this->from($from)->post('/forgot-password', ['email' => 'ivan@example.com', '_auth_set_password' => '1'] + $surface + $extra)->assertRedirect($lands);
    $page = fn (): DOMXPath => livewireDom($this->get($lands)->assertOk()->getContent());
    $sent = '//*[@data-testid="'.$testId.'-sent"]';

    $send();
    Notification::assertSentTo($user, ResetPassword::class);
    $screen = $page();

    expect(trim($screen->evaluate("string({$sent}//*[@role='status'])")))->toBe(trans('profile.password.set_sent', ['email' => 'ivan@example.com']))
        ->and(trim($screen->evaluate("string({$title})")))->toContain(trans('profile.password.set_title'))
        // The address is in those words: it is not said again beside Change.
        ->and($screen->query("{$sent}//*[@data-testid='{$testId}-email']")->length)->toBe(0)
        // Another one asked for there is for setting a password as well.
        ->and($screen->evaluate("string({$sent}//form//input[@name='_auth_set_password']/@value)"))->toBe('1');

    $this->travel(2)->minutes();
    $send(['_auth_resend' => '1']);
    Notification::assertSentToTimes($user, ResetPassword::class, 2);
    $screen = $page();

    expect(trim($screen->evaluate("string({$sent}//*[@role='status'])")))->toBe(trans('auth.forgot_password.sent_again'))
        ->and($screen->evaluate("string({$sent}//*[@data-testid='{$testId}-email'])"))->toBe('ivan@example.com');

    // Refused, the account's address having changed meanwhile: still about setting one.
    $user->update(['email' => 'petr@example.com']);
    $this->travel(2)->minutes();
    $this->from($lands)->post('/forgot-password', ['email' => 'ivan@example.com', '_auth_set_password' => '1', '_auth_resend' => '1'] + $surface)->assertRedirect($lands);
    $screen = $page();

    expect($screen->evaluate("string({$sent}//*[@data-testid='{$testId}-refused'])"))->toContain(trans('passwords.user'))
        ->and(trim($screen->evaluate("string({$title})")))->toContain(trans('profile.password.set_title'))
        ->and($screen->evaluate("string({$sent}//form//input[@name='_auth_set_password']/@value)"))->toBe('1');
})->with([
    'the dialog' => fn (): array => [authModalFields('forgot-password', '/?sort=top'), '/?sort=top', '/?sort=top', 'auth-modal-reset-link', '//*[@data-testid="auth-modal-title-forgot-password"]'],
    'the sign-in page' => fn (): array => [[], '/login', '/forgot-password', 'reset-link', '//title'],
]);

it('answers the dialog\'s own script with the screen a whole page would show', function () {
    Notification::fake();
    $user = User::factory()->withoutPassword()->create(['email' => 'ivan@example.com']);
    $fields = ['email' => 'Ivan@Example.com', '_auth_set_password' => '1'] + authModalFields('forgot-password', '/?sort=top');
    $ask = fn (array $extra = []): array => $this->postJson('/forgot-password', $fields + $extra)->assertOk()->assertSessionMissing('auth_modal')->json();
    $says = fn (array $answer, string $testId): string => trim(livewireDom($answer['panel'])->evaluate('normalize-space(string(//*[@data-testid="auth-modal-reset-link-'.$testId.'"]))'));

    $first = $ask();
    expect($first)->toHaveKeys(['email', 'title', 'panel'])
        ->and($first['email'])->toBe('ivan@example.com')
        ->and($first['title'])->toBe(trans('profile.password.set_title'))
        ->and($says($first, 'sent'))->toContain(trans('profile.password.set_sent', ['email' => 'ivan@example.com']))
        ->and($says($first, 'wait'))->toBe('')
        ->and(livewireDom($first['panel'])->evaluate('string(//form[@data-password-link]//input[@name="_auth_return_to"]/@value)'))->toBe('/?sort=top');

    // Within the minute: when another can be asked for, and not that it was sent again.
    $second = $ask(['_auth_resend' => '1']);
    expect($says($second, 'wait'))->toBe(trans('auth.verify_email.throttled', ['minutes' => 1]))
        ->and($says($second, 'sent'))->not->toContain(trans('auth.forgot_password.sent_again'));

    $this->travel(2)->minutes();
    expect($says($ask(['_auth_resend' => '1']), 'sent'))->toContain(trans('auth.forgot_password.sent_again'));
    Notification::assertSentToTimes($user, ResetPassword::class, 2);

    $this->postJson('/forgot-password', ['email' => 'nobody@example.com'] + $fields)
        ->assertUnprocessable()
        ->assertJsonPath('errors.email.0', trans('passwords.user'));
});

it('has the address the link went to ready when the person goes back to logging in', function () {
    Notification::fake();
    User::factory()->create(['email' => 'ivan@example.com']);

    $this->post('/forgot-password', ['email' => 'ivan@example.com'] + authModalFields('forgot-password'));

    expect($this->get('/')->assertOk()->getContent())->toContain("rgEmailFirst({ step: 'email', email: 'ivan@example.com'");
});

it('says that the link was sent, and when another can be, to a second request within the minute', function (string $where, array $second) {
    [$surface, $from, $testId] = $where === 'the dialog'
        ? [authModalFields('forgot-password', '/?sort=top'), '/?sort=top', 'auth-modal-reset-link']
        : [[], '/forgot-password', 'reset-link'];
    Notification::fake();
    User::factory()->create(['email' => 'ivan@example.com']);
    $send = fn (array $extra = []) => $this->from($from)->post('/forgot-password', ['email' => 'ivan@example.com'] + $surface + $extra)
        ->assertRedirect($from)
        ->assertSessionHasNoErrors();

    $send();
    $send($second);

    $page = livewireDom($this->get($from)->assertOk()->getContent());
    $screen = '//*[@data-testid="'.$testId.'-sent"]';

    expect($page->evaluate("string({$screen}//*[@role=\"status\"])"))->toContain(trans('passwords.sent'))
        ->and($page->evaluate("string({$screen})"))->toContain('ivan@example.com')
        ->and($page->evaluate("string({$screen}//*[@data-testid=\"{$testId}-wait\"])"))->toBe(trans('auth.verify_email.throttled', ['minutes' => 1]))
        // Read out with the words that take the focus.
        ->and($page->evaluate("string({$screen}//*[@role=\"status\"]/@aria-describedby)"))->toBe("{$testId}-wait")
        ->and($page->evaluate("string({$screen}//*[@data-testid=\"{$testId}-wait\"]/@id)"))->toBe("{$testId}-wait")
        ->and($page->query("{$screen}//*[@data-testid=\"{$testId}-refused\"]")->length)->toBe(0);
    Notification::assertCount(1);
})->with(['the dialog', 'the page'])->with([
    'the form pressed twice' => [[]],
    'the email asked for again' => [['_auth_resend' => '1']],
]);

it('says nothing of a wait where a link was just sent', function () {
    Notification::fake();
    User::factory()->create(['email' => 'ivan@example.com']);

    $this->from('/forgot-password')->post('/forgot-password', ['email' => 'ivan@example.com']);

    $this->get('/forgot-password')->assertOk()
        ->assertSee('data-testid="reset-link-sent"', false)
        ->assertDontSee('data-testid="reset-link-wait"', false);
});

it('comes back to the same screen with what was refused when no link can be sent there any more', function (array $surface, string $from, string $testId) {
    Notification::fake();
    $user = User::factory()->create(['email' => 'ivan@example.com']);
    $send = fn (array $extra = []) => $this->from($from)->post('/forgot-password', ['email' => 'ivan@example.com'] + $surface + $extra)->assertRedirect($from);

    $send();
    $user->update(['email' => 'ivan.moved@example.com']);
    $send(['_auth_resend' => '1']);

    $page = livewireDom($this->get($from)->assertOk()->getContent());

    expect($page->evaluate("string(//*[@data-testid=\"{$testId}-sent\"]//*[@data-testid=\"{$testId}-refused\"])"))->toContain(trans('passwords.user'));
})->with([
    'the dialog' => fn (): array => [authModalFields('forgot-password', '/?sort=top'), '/?sort=top', 'auth-modal-reset-link'],
    'the page' => fn (): array => [[], '/forgot-password', 'reset-link'],
]);

it('sends the link to someone who tries again within the minute after its mail failed', function () {
    $user = User::factory()->create(['email' => 'ivan@example.com']);
    Event::listen(NotificationSending::class, fn () => throw new RuntimeException('The mail server is down.'));

    $this->post('/forgot-password', ['email' => 'ivan@example.com'])->assertServerError();

    Event::forget(NotificationSending::class);
    Notification::fake();

    $this->from('/forgot-password')->post('/forgot-password', ['email' => 'ivan@example.com'])
        ->assertRedirect('/forgot-password')
        ->assertSessionHas('reset_link_sent_to', 'ivan@example.com')
        ->assertSessionMissing('reset_link_wait');

    Notification::assertSentToTimes($user, ResetPassword::class, 1);
});

it('keeps a newer link that was mailed while the mail of an earlier one was still failing', function () {
    $user = User::factory()->create(['email' => 'ivan@example.com']);
    $newer = null;
    Event::listen(NotificationSending::class, function () use ($user, &$newer): never {
        $newer = Password::createToken($user);

        throw new RuntimeException('The mail server is down.');
    });

    $this->post('/forgot-password', ['email' => 'ivan@example.com'])->assertServerError();

    expect(Password::tokenExists($user, $newer))->toBeTrue();
});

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
    $this->from('/forgot-password')->post('/forgot-password', ['email' => 'nobody@example.com']);

    $this->get('/forgot-password')->assertOk()
        ->assertSee(trans('auth.forgot_password.intro'))
        ->assertSee(trans('passwords.user'))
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
