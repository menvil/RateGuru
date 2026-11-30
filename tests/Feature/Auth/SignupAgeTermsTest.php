<?php

use App\Actions\Auth\RegisterSocialUserAction;
use App\Data\Auth\SocialIdentity;
use App\Enums\SocialProvider;
use App\Models\User;

/*
 * Signing up confirms being 18 or older and accepts the terms and the
 * privacy policy: a box on every email sign-up form, refused unticked, and
 * a notice beside Google and Facebook, whose sign-up confirms the same. The
 * account keeps when.
 */

beforeEach(function () {
    $this->travelTo(now()->startOfMinute());
});

it('refuses an email sign-up without the box ticked, and keeps when it was ticked', function () {
    $this->post(route('register'), screenedSignUp(['age_terms' => null]))
        ->assertSessionHasErrors(['age_terms' => __('auth.register.age_terms_required')]);

    expect(User::query()->where('email', 'new@example.com')->exists())->toBeFalse();

    $this->post(route('register'), screenedSignUp(['email' => 'ticked@example.com']))->assertSessionHasNoErrors();

    expect(User::query()->where('email', 'ticked@example.com')->sole()->terms_accepted_at?->toDateTimeString())->toBe(now()->toDateTimeString());
});

it('keeps when someone signed up with Google, beside the notice that doing so accepts the same', function () {
    $member = app(RegisterSocialUserAction::class)->execute(new SocialIdentity(SocialProvider::Google, 'g-terms', 'g-terms@example.com', 'Gina', null, false));

    expect($member->terms_accepted_at?->toDateTimeString())->toBe(now()->toDateTimeString());
});

it('shows the box, with the terms and the privacy policy opening in a new tab, on the sign-up page and in the dialog', function (string $path, string $testid) {
    $html = $this->get($path)->assertOk()->getContent();
    $box = livewireDom($html)->query('//*[@data-testid="'.$testid.'"]')->item(0);

    expect($box)->not->toBeNull()
        ->and(livewireDom($html)->query('//*[@data-testid="'.$testid.'"]//input[@type="checkbox"][@name="age_terms"][@required]')->length)->toBe(1)
        ->and(livewireDom($html)->query('//*[@data-testid="'.$testid.'"]//a[@href="'.route('pages.terms').'"][@target="_blank"]')->length)->toBe(1)
        ->and(livewireDom($html)->query('//*[@data-testid="'.$testid.'"]//a[@href="'.route('pages.privacy').'"][@target="_blank"]')->length)->toBe(1);
})->with([
    'the sign-up page' => ['/register', 'register-age-terms'],
    'the dialog' => ['/', 'auth-modal-register-age-terms'],
]);

it('says beside Google and Facebook what continuing with them accepts', function () {
    $html = $this->get('/register')->assertOk()->getContent();

    expect(livewireDom($html)->query('//*[@data-testid="social-age-terms"]//a[@href="'.route('pages.terms').'"]')->length)->toBe(1);
});

it('names the refusal as the unticked box’s description on the sign-up page', function () {
    $this->from('/register')->post(route('register'), screenedSignUp(['age_terms' => null]))->assertRedirect('/register');

    $dom = livewireDom($this->get('/register')->assertOk()->getContent());
    $box = $dom->query('//*[@data-testid="register-age-terms"]//input[@name="age_terms"][@aria-invalid="true"]')->item(0);

    expect($box)->not->toBeNull()
        ->and($dom->query('//*[@id="'.$box->getAttribute('aria-describedby').'"][contains(., "'.__('auth.register.age_terms_required').'")]')->length)->toBe(1);
});
