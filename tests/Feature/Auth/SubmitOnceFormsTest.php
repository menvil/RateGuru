<?php

use App\Models\Post;
use App\Models\User;
use App\Support\Votes\WaitingVoter;

/*
 * Every form that signs in, signs up, sets a password or emails a link takes one press at a time
 * (resources/js/submit-once.js), wherever it stands.
 */

/** @return list<string> the paths of the page's forms posted without a script of their own, each marked or not */
function formsPressedOnce(string $html): array
{
    $forms = [];

    foreach (livewireDom($html)->query('//form[translate(@method, "POST", "post")="post"]') as $form) {
        assert($form instanceof DOMElement);
        $forms[] = parse_url($form->getAttribute('action'), PHP_URL_PATH).($form->hasAttribute('data-submit-once') ? '' : ' (not marked)');
    }

    return array_values(array_unique($forms));
}

it('marks the forms of the sign-in dialog and of the pages of their own', function (string $page) {
    expect(formsPressedOnce($this->get($page)->assertOk()->getContent()))
        ->toContain('/login', '/register')
        ->not->toContain('/login (not marked)', '/register (not marked)', '/forgot-password (not marked)', '/reset-password (not marked)');
})->with(['/', '/login', '/register']);

it('marks the forms about a password and about confirming an address', function (string $page, string $action, Closure $user) {
    if (($member = $user()) !== null) {
        $this->actingAs($member);
    }

    expect(formsPressedOnce($this->get($page)->assertOk()->getContent()))->toContain($action)->not->toContain("{$action} (not marked)");
})->with([
    'a forgotten password' => ['/forgot-password', '/forgot-password', fn () => null],
    'a new password' => ['/reset-password/token?email=ivan%40example.com', '/reset-password', fn () => null],
    'a first password, in the profile' => ['/profile', '/password/set-link', fn () => User::factory()->withoutPassword()->create()],
    'a first password, to confirm it is them' => ['/confirm-password', '/password/set-link', fn () => User::factory()->withoutPassword()->create()],
    'the password, to confirm it is them' => ['/confirm-password', '/confirm-password', fn () => User::factory()->create()],
    'a password changed, in the profile' => ['/profile', '/password', fn () => User::factory()->create()],
    'an address to confirm' => ['/verify-email', '/email/verification-notification', fn () => User::factory()->unverified()->create()],
    'an address to confirm, where votes wait for it' => ['/', '/email/verification-notification', function (): User {
        turnGuestVotesOn();
        $account = User::factory()->unverified()->create();
        makeWaitingVote(WaitingVoter::ownerOfAccount($account->id), Post::factory()->published()->create(), ['user_id' => $account->id]);

        return $account;
    }],
    'an address to confirm, in the profile' => ['/profile', '/email/verification-notification', fn () => User::factory()->unverified()->create()],
]);
