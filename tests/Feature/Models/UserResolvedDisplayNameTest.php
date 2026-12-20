<?php

use App\Models\User;

it('shows the display name a member chose', function () {
    $user = User::factory()->create(['display_name' => 'Ivan', 'name' => 'John Doe']);

    expect($user->resolved_display_name)->toBe('Ivan');
});

it('falls back to the name when there is no display name', function () {
    $user = User::factory()->create(['name' => 'John Doe', 'display_name' => null]);

    expect($user->resolved_display_name)->toBe('John Doe');
});

it('falls back to the username when there is neither a display name nor a name', function () {
    $user = User::factory()->create(['name' => '', 'display_name' => null, 'username' => 'fallback_user']);

    expect($user->resolved_display_name)->toBe('fallback_user');
});
