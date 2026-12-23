<?php

use App\Actions\Auth\ScreenRegistrationAction;
use App\Actions\Contact\ScreenContactMessageAction;
use App\Mail\ContactMessageMail;
use App\Models\User;
use App\Support\Auth\RegistrationFormStamp;
use App\Support\Auth\TurnstileVerifier;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Monolog\LogRecord;

it('queues a contact message to active administrators', function () {
    Mail::fake();

    $admin = User::factory()->admin()->create([
        'email' => 'admin@example.test',
    ]);
    $inactiveAdmin = User::factory()->admin()->banned()->create([
        'email' => 'inactive-admin@example.test',
    ]);
    $regularUser = User::factory()->create([
        'email' => 'member@example.test',
    ]);

    $this->post(route('pages.contact.submit'), contactMessage([
        'name' => 'Jane Visitor',
        'email' => 'jane@example.test',
        'subject' => 'Partnership question',
        'message' => 'Could an administrator contact me about a partnership?',
    ]))
        ->assertRedirect(route('pages.contact'))
        ->assertSessionHas('contact_status', __('ui.contact.sent'));

    Mail::assertQueued(ContactMessageMail::class, function (ContactMessageMail $mail) use ($admin, $inactiveAdmin, $regularUser): bool {
        return $mail->hasTo($admin->email)
            && ! $mail->hasTo($inactiveAdmin->email)
            && ! $mail->hasTo($regularUser->email)
            && $mail->hasReplyTo('jane@example.test', 'Jane Visitor')
            && $mail->senderName === 'Jane Visitor'
            && $mail->senderEmail === 'jane@example.test'
            && $mail->messageSubject === 'Partnership question'
            && $mail->messageBody === 'Could an administrator contact me about a partnership?';
    });
});

it('validates contact messages before queuing mail', function () {
    Mail::fake();
    User::factory()->admin()->create();

    $this->from(route('pages.contact'))
        ->post(route('pages.contact.submit'), contactMessage([
            'name' => '',
            'email' => 'not-an-email',
            'subject' => '',
            'message' => '',
        ]))
        ->assertRedirect(route('pages.contact'))
        ->assertSessionHasErrors(['name', 'email', 'subject', 'message']);

    Mail::assertNothingQueued();
});

it('never treats the global sender address as a contact mailbox', function () {
    Mail::fake();
    config()->set('mail.contact_to', null);
    config()->set('mail.from.address', 'noreply@staging.invalid');

    $this->post(route('pages.contact.submit'), contactMessage([
        'name' => 'Fallback Sender',
        'email' => 'sender@example.test',
        'subject' => 'Nowhere to go',
        'message' => 'There is no administrator and no contact mailbox.',
    ]));

    // MAIL_FROM_ADDRESS is where this project sends FROM — in the deployed
    // targets a noreply address. Delivering a visitor's question there means
    // nobody reads the reply, or it bounces.
    Mail::assertNothingQueued();
});

it('tells the visitor when a contact message has nowhere to go, instead of claiming it was sent', function () {
    Mail::fake();
    config()->set('mail.contact_to', null);
    config()->set('mail.from.address', 'noreply@staging.invalid');

    $this->post(route('pages.contact.submit'), contactMessage([
        'name' => 'Fallback Sender',
        'email' => 'sender@example.test',
        'subject' => 'Nowhere to go',
        'message' => 'There is no administrator and no contact mailbox.',
    ]))
        ->assertRedirect(route('pages.contact'))
        ->assertSessionMissing('contact_status')
        ->assertSessionHas('contact_error', __('ui.contact.undeliverable'));

    // And what was typed survives. Asserted on the re-rendered VALUES, not on
    // the error box: the box proves the failure was reported, and would still
    // render with ->withInput() removed and the visitor's text thrown away.
    // Drawn first: following redirects is said for the next request alone.
    $form = contactMessage([
        'name' => 'Fallback Sender',
        'email' => 'sender@example.test',
        'subject' => 'Nowhere to go',
        'message' => 'There is no administrator and no contact mailbox.',
    ]);
    $this->followingRedirects()
        ->post(route('pages.contact.submit'), $form)
        ->assertSee('data-testid="contact-error"', false)
        ->assertSee('value="Fallback Sender"', false)
        ->assertSee('value="sender@example.test"', false)
        ->assertSee('value="Nowhere to go"', false)
        ->assertSee('There is no administrator and no contact mailbox.', false);
});

it('still reaches an administrator when one exists, whatever the contact mailbox says', function () {
    Mail::fake();
    config()->set('mail.contact_to', null);

    $admin = User::factory()->admin()->create(['email' => 'admin@example.test']);

    $this->post(route('pages.contact.submit'), contactMessage([
        'name' => 'Jane Visitor',
        'email' => 'jane@example.test',
        'subject' => 'Still works',
        'message' => 'An administrator is the first choice and needs no configuration.',
    ]))->assertSessionHas('contact_status');

    Mail::assertQueued(
        ContactMessageMail::class,
        fn (ContactMessageMail $mail): bool => $mail->hasTo($admin->email),
    );
});

it('takes an address typed with capitals as it was typed', function () {
    Mail::fake();
    User::factory()->admin()->create();

    $this->post(route('pages.contact.submit'), contactMessage([
        'name' => 'Jane Visitor',
        'email' => 'Jane.Visitor@Example.test',
        'subject' => 'Hello',
        'message' => 'A question.',
    ]))->assertSessionHasNoErrors();

    Mail::assertQueued(ContactMessageMail::class, fn (ContactMessageMail $mail): bool => $mail->hasReplyTo('Jane.Visitor@Example.test', 'Jane Visitor'));
});

it('refuses an address the mailer could not reply to, rather than failing in the queue', function (string $email) {
    Mail::fake();
    User::factory()->admin()->create();

    $this->post(route('pages.contact.submit'), contactMessage([
        'name' => 'Jane Visitor',
        'email' => $email,
        'subject' => 'Hello',
        'message' => 'A question.',
    ]))->assertSessionHasErrors('email');

    Mail::assertNothingQueued();
})->with([
    'a comment in the address' => 'jane(work)@example.test',
    'a comment before the address' => '(work)jane@example.test',
    'folded whitespace in a quoted name' => "\"jane\r\n doe\"@example.test",
]);

it('refuses what a script sends, keeping what was typed, and writes down why without a word of it', function (Closure $form, string $reason) {
    Mail::fake();
    User::factory()->admin()->create();
    $log = fakeSecurityLog();

    $this->from(route('pages.contact'))
        ->post(route('pages.contact.submit'), $form())
        ->assertRedirect(route('pages.contact'))
        ->assertSessionHasErrors([ScreenContactMessageAction::ERROR_FIELD => __('ui.contact.refused')])
        ->assertSessionHasInput('message', 'Is there anybody to answer it?')
        ->assertSessionMissing('contact_status');

    Mail::assertNothingQueued();
    $line = collect($log->getRecords())->sole(fn (LogRecord $record): bool => $record->message === ScreenContactMessageAction::EVENT);
    expect($line->context['reason'])->toBe($reason)
        ->and(json_encode($line->context))->not->toContain('jane@example.test')->not->toContain('anybody to answer');
})->with([
    'the field people never see' => [fn (): array => contactMessage([ScreenRegistrationAction::HONEYPOT_FIELD => 'https://example.test']), 'honeypot'],
    'without opening the page' => [fn (): array => [...contactMessage(), RegistrationFormStamp::FIELD => null], 'no_form_stamp'],
    'sooner than anybody types' => [function (): array {
        // A second that passes while the page is drawn would make the form old enough.
        test()->freezeSecond();
        $form = contactMessage();
        test()->travel(-9)->seconds();

        return $form;
    }, 'filled_too_fast'],
]);

it('asks Cloudflare whether a person sent it, for this form and no other', function (array $answer, bool $sent) {
    Mail::fake();
    User::factory()->admin()->create();
    config(['services.turnstile.site_key' => 'site-key', 'services.turnstile.secret_key' => 'secret-key']);
    Http::preventStrayRequests();
    Http::fake(['challenges.cloudflare.com/*' => Http::response($answer)]);

    $form = contactMessage([TurnstileVerifier::FIELD => 'a-token']);
    $this->get(route('pages.contact'))->assertSee('data-action="contact"', false)->assertSee('data-testid="contact-challenge"', false);
    $answered = $this->from(route('pages.contact'))->post(route('pages.contact.submit'), $form);

    $sent ? $answered->assertSessionHas('contact_status') : $answered->assertSessionHasErrors(ScreenContactMessageAction::ERROR_FIELD);
    Mail::assertQueuedCount($sent ? 1 : 0);
})->with([
    'passed' => [['success' => true, 'hostname' => 'localhost', 'action' => 'contact'], true],
    'a sign-up’s token' => [['success' => true, 'hostname' => 'localhost', 'action' => 'register'], false],
    'refused' => [['success' => false, 'error-codes' => ['invalid-input-response']], false],
]);

it('lets a few through while Cloudflare cannot be asked, so a complaint still arrives', function () {
    Mail::fake();
    User::factory()->admin()->create();
    config(['services.turnstile.site_key' => 'site-key', 'services.turnstile.secret_key' => 'secret-key']);
    Http::preventStrayRequests();
    Http::fake(['challenges.cloudflare.com/*' => Http::response('', 503)]);

    foreach (range(1, 4) as $sent) {
        $this->post(route('pages.contact.submit'), contactMessage([TurnstileVerifier::FIELD => 'a-token']));
    }

    Mail::assertQueuedCount(3);
});
