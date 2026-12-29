<?php

use App\Http\Requests\Auth\EmailSignInRequest;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Models\User;
use Illuminate\Support\Js;
use Laravel\Socialite\Facades\Socialite;

/*
 * What the pages render: one modal per guest page, three states inside it,
 * the same form components on the standalone pages, and the fixed order —
 * providers first, then email/password, the switch last.
 */

/** @return list<string> the data-testid values in document order */
function testIdsIn(DOMNode $node): array
{
    $ids = [];

    foreach ((new DOMXPath($node->ownerDocument ?? $node))->query('.//*[@data-testid]', $node) as $element) {
        $ids[] = $element->getAttribute('data-testid');
    }

    return $ids;
}

it('renders the modal exactly once for a guest, closed, in login mode', function (string $page) {
    Post::factory()->published()->create();

    $html = $this->get($page)->assertOk()->getContent();
    $modal = authModalElement($html);

    expect(substr_count($html, 'data-testid="auth-modal-root"'))->toBe(1)
        ->and(substr_count($html, 'data-testid="auth-modal"'))->toBe(1)
        ->and(substr_count($html, 'data-testid="auth-modal-login-form"'))->toBe(1)
        ->and(substr_count($html, 'data-testid="auth-modal-register-form"'))->toBe(1)
        ->and(substr_count($html, 'data-testid="auth-modal-forgot-password-form"'))->toBe(1)
        ->and($modal->getAttribute('data-auth-modal-open'))->toBe('false')
        ->and($modal->getAttribute('data-auth-modal-mode'))->toBe('login');
})->with(['/', '/about', '/contact']);

it('renders no modal for a signed-in user', function () {
    $this->actingAs(User::factory()->create())
        ->get('/')
        ->assertOk()
        ->assertDontSee('data-testid="auth-modal-root"', false)
        ->assertDontSee('data-testid="header-login-link"', false);
});

it('renders no modal on a page that has no session to post back to', function () {
    $this->get('/this-page-does-not-exist')
        ->assertNotFound()
        ->assertDontSee('data-auth-modal', false)
        ->assertSee('data-testid="header-login-link"', false);
});

it('opens from the header and from the guest upload button by naming a mode only', function () {
    $document = pageDocument($this->get('/')->assertOk()->getContent());
    $xpath = new DOMXPath($document);
    $handler = fn (string $testId): string => $xpath->evaluate('string(//*[@data-testid="'.$testId.'"]/@*[name()="x-on:click"])');

    expect($handler('header-login-link'))->toBe("rgOpenAuthModal(\$event, 'login')")
        ->and($handler('header-register-link'))->toBe("rgOpenAuthModal(\$event, 'register')")
        ->and($handler('guest-upload-button'))->toStartWith("rgOpenAuthModal(\$event, 'register', ")
        // Still real links, for a page without JavaScript or a new tab.
        ->and($xpath->evaluate('string(//*[@data-testid="header-login-link"]/@href)'))->toBe(route('login'))
        ->and($xpath->evaluate('string(//*[@data-testid="header-register-link"]/@href)'))->toBe(route('register'))
        // Each names itself as what opened the dialog (AuthTrigger), for the registration funnel.
        ->and(array_map(fn (string $testId): string => $xpath->evaluate('string(//*[@data-testid="'.$testId.'"]/@data-auth-trigger)'), ['header-login-link', 'header-register-link', 'guest-upload-button']))
        ->toBe(['header_login', 'header_signup', 'upload']);
});

it('names the standalone pages as what showed their form, and the state each shows', function (string $path, string $mode) {
    $xpath = new DOMXPath(pageDocument($this->get($path)->assertOk()->getContent()));

    expect($xpath->evaluate('string(//*[@data-rg-traffic-signal="signup_form"]/@data-rg-traffic-mode)'))->toBe($mode)
        ->and($xpath->evaluate('string(//*[@data-rg-traffic-signal="signup_form"]/@data-rg-traffic-trigger)'))->toBe('page');
})->with([
    'sign in' => ['/login', 'login'],
    // The page opens on the email, as Log in does; the registration form counts once the email needs it.
    'sign up' => ['/register', 'login'],
]);

it('no longer shows guests the sign-up-required toast', function () {
    $this->get('/')->assertOk()->assertDontSee('Create an account or sign in to upload a post.');
});

it('tells every modal form and provider link which page it was opened on', function () {
    $modal = authModalElement($this->get('/?sort=top&page=2')->assertOk()->getContent());
    $xpath = new DOMXPath($modal->ownerDocument);

    foreach (['login', 'register', 'forgot-password'] as $mode) {
        $form = './/form[@data-testid="auth-modal-'.$mode.'-form"]';

        expect($xpath->evaluate('string('.$form.'//input[@name="_auth_surface"]/@value)', $modal))->toBe('modal')
            ->and($xpath->evaluate('string('.$form.'//input[@name="_auth_mode"]/@value)', $modal))->toBe($mode)
            ->and($xpath->evaluate('string('.$form.'//input[@name="_auth_return_to"]/@value)', $modal))->toBe('/?sort=top&page=2');
    }

    foreach (['google', 'facebook'] as $provider) {
        $href = $xpath->evaluate('string(.//*[@data-testid="auth-modal-sign-in-panel"]//a[@data-testid="social-'.$provider.'"]/@href)', $modal);
        parse_str((string) parse_url($href, PHP_URL_QUERY), $query);

        expect(parse_url($href, PHP_URL_PATH))->toBe('/auth/'.$provider)
            ->and($query)->toBe(authModalFields('login', '/?sort=top&page=2'));
    }
});

it('gives every field of the modal its own id and a label that points at it', function () {
    $modal = authModalElement($this->get('/')->assertOk()->getContent());
    $xpath = new DOMXPath($modal->ownerDocument);

    $ids = [];
    foreach ($xpath->query('.//*[@id]', $modal) as $element) {
        $ids[] = $element->getAttribute('id');
    }

    expect($ids)->toContain(
        'modal-email-first', 'modal-login-password', 'modal-login-remember',
        'modal-register-name', 'modal-register-password', 'modal-register-password-confirmation', 'modal-register-age-terms',
        'modal-forgot-password-email',
    )->and(array_unique($ids))->toHaveCount(count($ids));

    foreach ($xpath->query('.//label[@for]', $modal) as $label) {
        $target = $xpath->query('.//*[@id="'.$label->getAttribute('for').'"]', $modal);

        expect($target->length)->toBe(1, 'label for="'.$label->getAttribute('for').'" points at nothing');
    }

    expect($xpath->query('.//label[@for]', $modal)->length)->toBe(8);
});

it('does not reuse the ids of the modal on the standalone pages', function (string $path, array $ids) {
    $html = $this->get($path)->assertOk()->getContent();
    $xpath = new DOMXPath(pageDocument($html));

    foreach ($ids as $id) {
        expect($xpath->query('//*[@id="'.$id.'"]')->length)->toBe(1, $id)
            ->and($xpath->query('//label[@for="'.$id.'"]')->length)->toBe(1, 'label for '.$id);
    }

    expect($html)->not->toContain('id="modal-')
        ->and($html)->not->toContain('_auth_surface')
        ->and($html)->not->toContain('data-auth-modal');
})->with([
    ['/login', ['page-email-first', 'page-login-password', 'page-login-remember', 'page-register-name', 'page-register-password', 'page-register-password-confirmation']],
    ['/register', ['page-email-first', 'page-login-password', 'page-login-remember', 'page-register-name', 'page-register-password', 'page-register-password-confirmation']],
    ['/forgot-password', ['page-forgot-password-email']],
]);

it('leads with the providers, then the email and Continue, then the password or the rest of a new account, with no switch', function (string $surface, string $mode) {
    if ($surface === 'modal') {
        $modal = authModalElement($this->get('/')->assertOk()->getContent());
        $panel = (new DOMXPath($modal->ownerDocument))->query('.//*[@data-testid="auth-modal-sign-in-panel"]', $modal)->item(0);
        [$prefix, $forms] = ['modal', 'auth-modal'];
    } else {
        $panel = pageDocument($this->get('/'.$mode)->assertOk()->getContent())->documentElement;
        [$prefix, $forms] = ['page', ''];
    }

    $form = fn (string $id): string => ltrim($forms.'-'.$id, '-');
    $expected = [
        'social-google',
        'social-facebook',
        'auth-divider',
        $prefix.'-email-first-email',
        $prefix.'-email-first-continue',
        $form('login-password'),
        $form('login-submit'),
        $form('register-name'),
        $form('register-password'),
        $form('register-submit'),
    ];
    $ids = testIdsIn($panel);

    expect(array_values(array_intersect($ids, $expected)))->toBe($expected)
        // Logging in and signing up are one screen: the email decides, nothing switches between them.
        ->and($ids)->not->toContain('auth-switch-to-register')
        ->and($ids)->not->toContain('auth-switch-to-login')
        ->and((new DOMXPath($panel->ownerDocument))->evaluate('string(.//*[@data-testid="'.$prefix.'-email-first"]/@data-email-first-step)', $panel))->toBe('email');
})->with(['modal', 'page'])->with(['login', 'register']);

it('lets the email stand alone when no provider is available', function (string $surface, string $mode) {
    switchSignInProviders(['google' => false, 'facebook' => false]);

    if ($surface === 'modal') {
        $modal = authModalElement($this->get('/')->assertOk()->getContent());
        $panel = (new DOMXPath($modal->ownerDocument))->query('.//*[@data-testid="auth-modal-sign-in-panel"]', $modal)->item(0);
        $prefix = 'modal';
    } else {
        $panel = pageDocument($this->get('/'.$mode)->assertOk()->getContent())->documentElement;
        $prefix = 'page';
    }

    $ids = testIdsIn($panel);

    expect(array_values(array_intersect($ids, [$prefix.'-email-first-email', $prefix.'-email-first-continue'])))
        ->toBe([$prefix.'-email-first-email', $prefix.'-email-first-continue'])
        ->and($ids)->not->toContain('auth-divider')
        ->and($ids)->not->toContain('social-buttons');
})->with(['modal', 'page'])->with(['login', 'register']);

it('brings a failed submission on a standalone page back on its own step of the sign-in screen', function (string $path, array $input, string $step, string $message) {
    User::factory()->create(['email' => 'known@example.test']);

    $this->from($path)->post('/'.$input['_auth_mode'], $input)->assertRedirect($path);

    $xpath = new DOMXPath(pageDocument($this->get($path)->assertOk()->getContent()));

    expect($xpath->evaluate('string(//*[@data-testid="page-email-first"]/@data-email-first-step)'))->toBe($step)
        ->and($xpath->evaluate('string(//*[@data-testid="page-email-first-shown"])'))->toBe($input['email'])
        ->and($xpath->evaluate('string(//*[@data-email-first-panel="'.$step.'"])'))->toContain($message);
})->with([
    'a wrong password, from Sign up' => ['/register', ['_auth_mode' => 'login', 'email' => 'known@example.test', 'password' => 'wrong'], 'password', 'Wrong email or password.'],
    'a short password, from Log in' => ['/login', ['_auth_mode' => 'register', 'name' => 'Ivan', 'email' => 'new@example.test', 'password' => 'short', 'password_confirmation' => 'short', 'age_terms' => '1'], 'register', 'The password field must be at least 8 characters.'],
]);

it('says what was wrong with a failed sign-in under the password, where the person types again', function () {
    User::factory()->create(['email' => 'known@example.test']);

    $this->from('/login')->post('/login', ['_auth_mode' => 'login', 'email' => 'known@example.test', 'password' => 'wrong'])->assertRedirect('/login');

    $ids = testIdsIn(pageDocument($this->get('/login')->assertOk()->getContent())->documentElement);

    expect(array_values(array_intersect($ids, ['login-email', 'login-password', 'login-email-error', 'login-submit'])))
        ->toBe(['login-email', 'login-password', 'login-email-error', 'login-submit'])
        // Right under the password: the next named element after the field.
        ->and($ids[array_search('login-password', $ids, true) + 1])->toBe('login-email-error');
});

it('puts a provider failure and a switched-off provider with the buttons, before the form', function (array $switches, array $expected) {
    SocialAccount::factory()->facebook()->create();

    // A Google sign-in started from the login page and cancelled there, while Google was still on.
    Socialite::fake('google');
    $this->get('/auth/google')->assertRedirect();
    $this->get(socialCallbackUrl('google', ['code' => null, 'error' => 'access_denied']))->assertRedirect(route('login'));

    switchSignInProviders($switches);
    $html = $this->get('/login')->assertOk()->assertSee(trans('auth.social.cancelled', ['provider' => 'Google']))->getContent();
    $ids = testIdsIn(pageDocument($html)->documentElement);

    expect(array_values(array_intersect($ids, [...$expected, 'auth-divider'])))->toBe($expected)
        ->and($ids)->not->toContain('auth-switch-to-register');
})->with([
    'with a provider still on' => [
        ['facebook' => false],
        ['social-google', 'social-error', 'social-unavailable-notice', 'auth-divider', 'page-email-first-email', 'login-submit'],
    ],
    'with none on, and no divider' => [
        ['google' => false, 'facebook' => false],
        ['social-error', 'social-unavailable-notice', 'page-email-first-email', 'login-submit'],
    ],
]);

it('asks for a reset link without providers and leads back to login', function (string $surface) {
    if ($surface === 'modal') {
        $modal = authModalElement($this->get('/')->assertOk()->getContent());
        $panel = (new DOMXPath($modal->ownerDocument))->query('.//*[@data-testid="auth-modal-forgot-password-panel"]', $modal)->item(0);
        $prefix = 'auth-modal-forgot-password';
    } else {
        $panel = pageDocument($this->get('/forgot-password')->assertOk()->getContent())->documentElement;
        $prefix = 'forgot-password';
    }

    $ids = testIdsIn($panel);

    expect(array_values(array_intersect($ids, [$prefix.'-email', $prefix.'-submit', 'auth-switch-to-login'])))
        ->toBe([$prefix.'-email', $prefix.'-submit', 'auth-switch-to-login'])
        ->and($ids)->not->toContain('auth-divider')
        ->and($ids)->not->toContain('social-buttons')
        ->and($ids)->not->toContain('auth-switch-to-register')
        ->and(trim($panel->ownerDocument->saveHTML($panel)))->toContain(e(trans('auth.prompts.remembered_password')));
})->with(['modal', 'page']);

it('has no tabs: the reset-link request is switched to and from by the links inside the dialog', function () {
    $modal = authModalElement($this->get('/')->assertOk()->getContent());
    $xpath = new DOMXPath($modal->ownerDocument);

    expect($xpath->query('.//*[@role="tab" or @role="tablist"]', $modal)->length)->toBe(0)
        ->and($xpath->query('.//*[@data-testid="auth-switch-to-register"]', $modal)->length)->toBe(0)
        ->and($xpath->evaluate('string(.//button[@data-testid="auth-switch-to-login"]/@*[name()="x-on:click"])', $modal))
        ->toBe("\$dispatch('open-auth-modal', { mode: 'login' })")
        // The reset-link form has a paragraph of its own: the switch is the panel's last one.
        ->and(trim($xpath->evaluate('string((.//*[@data-testid="auth-modal-forgot-password-panel"]//p)[last()])', $modal)))
        ->toContain(trans('auth.prompts.remembered_password'));
});

it('emails the link to the address on screen from the steps of the sign-in dialog, without leaving the page for the reset form', function () {
    $modal = authModalElement($this->get('/?sort=top')->assertOk()->getContent());
    $xpath = new DOMXPath($modal->ownerDocument);
    $form = $xpath->query('.//form[@id="modal-password-link"]', $modal)->item(0);
    $sent = fn (string $button): array => [
        $xpath->evaluate('string(.//button[@type="submit"][@data-testid="'.$button.'"]/@form)', $modal),
        $xpath->evaluate('string(.//button[@type="submit"][@data-testid="'.$button.'"]/@name)', $modal),
    ];

    expect($sent('auth-modal-login-forgot-password'))->toBe(['modal-password-link', ''])
        // The email step has it too, under the field, before Continue.
        ->and($sent('modal-email-first-forgot-password'))->toBe(['modal-password-link', EmailSignInRequest::STEP_FIELD])
        ->and($xpath->query('.//form[@data-email-first-panel="email"]//button[@data-testid="modal-email-first-forgot-password"]', $modal)->length)->toBe(1)
        ->and($sent('modal-email-first-set-password'))->toBe(['modal-password-link', '_auth_set_password'])
        ->and($form->getAttribute('action'))->toBe(route('password.email'))
        ->and($xpath->evaluate('string(.//input[@name="_auth_surface"]/@value)', $form))->toBe('modal')
        ->and($xpath->evaluate('string(.//input[@name="_auth_return_to"]/@value)', $form))->toBe('/?sort=top')
        ->and(trim($xpath->evaluate('string(.//*[@data-testid="auth-modal-title-forgot-password"])', $modal)))
        ->toBe(trans('auth.forgot_password.title'))
        // No link inside the dialog leads to the standalone page any more.
        ->and($xpath->query('.//a[contains(@href, "/forgot-password")]', $modal)->length)->toBe(0);
});

it('labels the provider buttons the same in both states and on both pages', function (string $path) {
    $this->get($path)
        ->assertOk()
        ->assertSee('Continue with Google')
        ->assertSee('Continue with Facebook')
        ->assertDontSee('Log in with Google')
        ->assertDontSee('Sign up with Google');
})->with(['/', '/login', '/register']);

it('emails the link from the standalone pages too, and leads back to them with a plain link', function () {
    $login = new DOMXPath(pageDocument($this->get('/login')->assertOk()->getContent()));
    $register = new DOMXPath(pageDocument($this->get('/register')->assertOk()->getContent()));
    $forgot = new DOMXPath(pageDocument($this->get('/forgot-password')->assertOk()->getContent()));

    expect($login->evaluate('string(//form[@id=//button[@data-testid="login-forgot-password"]/@form]/@action)'))->toBe(route('password.email'))
        ->and($login->evaluate('string(//form[@id=//button[@data-testid="page-email-first-forgot-password"]/@form]/@action)'))->toBe(route('password.email'))
        // That button has the address only from the script, and shows with it: without one, the page that asks for it.
        ->and($login->query('//button[@data-testid="page-email-first-forgot-password"][@x-cloak]')->length)->toBe(1)
        ->and($login->evaluate('string(//noscript/a[@data-testid="page-email-first-forgot-password-page"]/@href)'))->toBe(route('password.request'))
        ->and($register->evaluate('string(//form[@id=//button[@data-testid="login-forgot-password"]/@form]/@action)'))->toBe(route('password.email'))
        ->and($login->query('//*[@data-testid="auth-switch-to-register"]')->length)->toBe(0)
        ->and($register->query('//*[@data-testid="auth-switch-to-login"]')->length)->toBe(0)
        ->and($forgot->evaluate('string(//a[@data-testid="auth-switch-to-login"]/@href)'))->toBe(route('login'));
});

it('has one "Forgot your password?" on the email step, which reads the field as it is pressed', function (string $surface, string $path) {
    $html = $this->get($path)->assertOk()->getContent();
    $root = $surface === 'modal' ? authModalElement($html) : pageDocument($html)->documentElement;
    $xpath = new DOMXPath($root->ownerDocument);
    $step = './/*[@data-testid="'.$surface.'-email-first"]';
    $controls = $xpath->query($step.'//form[@data-email-first-panel="email"]//*[self::button or self::a][normalize-space()="'.trans('auth.login.forgot_password').'"][not(ancestor::noscript)]', $root);

    // One control whatever the field holds: the button that emails the link, shown once the script runs.
    expect(array_map(fn (DOMElement $control): string => $control->getAttribute('data-testid'), iterator_to_array($controls)))
        ->toBe([$surface.'-email-first-forgot-password'])
        ->and($xpath->query($step.'//button[@type="submit"][@form="'.$surface.'-password-link"][@x-cloak][not(@x-show)][@data-testid="'.$surface.'-email-first-forgot-password"]', $root)->length)->toBe(1)
        // What it does is decided by the field as it is pressed (forgotPassword): with no address, the form that asks for one.
        ->and($xpath->evaluate('string('.$step.'//*[@data-testid="'.$surface.'-email-first-forgot-password"]/@*[name()="x-on:click"])', $root))->toBe('forgotPassword($event)')
        ->and($xpath->evaluate('string('.$step.'/@x-data)', $root))->toContain('passwordRequestUrl: '.Js::from(route('password.request')))
        // Without a script, on a page, the link to that form; the dialog has none, and switches to its own.
        ->and($xpath->evaluate('string('.$step.'//noscript/a[@data-testid="page-email-first-forgot-password-page"]/@href)', $root))->toBe($surface === 'page' ? route('password.request') : '');
})->with([
    'the dialog' => ['modal', '/'],
    'the login page' => ['page', '/login'],
    'the register page' => ['page', '/register'],
]);

it('brings a reset link refused from the email step back on that step, under the field, and not on the password step', function (string $path) {
    $this->from($path)
        ->post(route('password.email'), ['email' => 'nobody@rateguru.test', EmailSignInRequest::STEP_FIELD => '1'])
        ->assertRedirect($path);
    $page = new DOMXPath(pageDocument($this->get($path)->assertOk()->getContent()));

    expect($page->evaluate('string(//*[@data-testid="page-email-first"]/@data-email-first-step)'))->toBe('email')
        // The screen starts from the address that was refused.
        ->and($page->evaluate('string(//*[@data-testid="page-email-first"]/@x-data)'))->toContain('nobody@rateguru.test')
        ->and(trim($page->evaluate('string(//form[@data-email-first-panel="email"]//*[@data-server-error])')))->toBe(trans('passwords.user'));
})->with(['/login', '/register']);

it('does not open because some other form on the page has errors', function () {
    $this->from('/contact')->post('/contact', ['name' => '', 'email' => 'not-an-email', 'message' => ''])
        ->assertRedirect('/contact');

    $html = $this->get('/contact')->assertOk()->getContent();
    $modal = authModalElement($html);

    // The page does show its own error, and the modal has no part in it.
    expect($html)->toContain(trans('validation.email', ['attribute' => 'email']))
        ->and($modal->getAttribute('data-auth-modal-open'))->toBe('false')
        ->and($modal->textContent)->not->toContain(trans('validation.email', ['attribute' => 'email']))
        ->and((new DOMXPath($modal->ownerDocument))->evaluate('string(.//input[@data-testid="auth-modal-login-email"]/@value)', $modal))->toBe('')
        ->and((new DOMXPath($modal->ownerDocument))->evaluate('string(.//*[@data-testid="modal-email-first"]/@x-data)', $modal))->toContain("email: ''");
});

it('keeps an authentication error out of the other forms of the page', function () {
    User::factory()->create(['email' => 'ivan@example.com']);

    $this->post('/login', ['email' => 'ivan@example.com', 'password' => 'wrong-password'] + authModalFields('login', '/contact'))
        ->assertRedirect('/contact');

    $html = $this->get('/contact')->assertOk()->getContent();
    $modal = authModalElement($html);

    expect(substr_count($html, trans('auth.failed')))->toBe(1)
        ->and($modal->textContent)->toContain(trans('auth.failed'));
});

it('uses the dialog behaviours of the shared modal instead of its own', function () {
    $html = $this->get('/')->assertOk()->getContent();
    $modal = authModalElement($html);
    $xpath = new DOMXPath($modal->ownerDocument);
    $dialog = $xpath->query('.//*[@data-testid="auth-modal"]', $modal)->item(0);

    expect($dialog->getAttribute('role'))->toBe('dialog')
        ->and($dialog->getAttribute('aria-modal'))->toBe('true')
        ->and($dialog->getAttribute('x-on:keydown.escape.window.capture'))->toBe('if (open) { open = false; $event.stopPropagation() }')
        ->and($xpath->query('.//*[@x-trap.noscroll.noautofocus="open"]', $modal)->length)->toBe(1)
        ->and($xpath->query('.//*[@id="'.$dialog->getAttribute('aria-labelledby').'"]', $modal)->length)->toBe(1)
        // Provider glyphs are decoration: nothing extra for a screen reader.
        ->and($xpath->query('.//a[@data-auth-return-link]//*[local-name()="svg"][not(@aria-hidden="true")]', $modal)->length)->toBe(0);
});
