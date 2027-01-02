<?php

use App\Models\User;

/** The theme a member turned the page to, kept on their account (MemberThemeController). */
it('keeps the theme a member chose on their account', function (string $theme) {
    $user = User::factory()->create(['theme_preference' => null]);

    $this->actingAs($user)->postJson('/account/theme', ['theme' => $theme])->assertNoContent();

    expect($user->fresh()->theme_preference)->toBe($theme);
})->with(['system', 'light', 'dark']);

it('refuses what is no theme, keeping the one there was', function (mixed $theme) {
    $user = User::factory()->create(['theme_preference' => 'dark']);

    $this->actingAs($user)->postJson('/account/theme', ['theme' => $theme])->assertUnprocessable();

    expect($user->fresh()->theme_preference)->toBe('dark');
})->with([
    'another word' => ['neon'],
    'nothing' => [''],
    'a list' => [['light']],
]);

it('keeps nothing for a guest', function () {
    $this->postJson('/account/theme', ['theme' => 'dark'])->assertUnauthorized();
});
