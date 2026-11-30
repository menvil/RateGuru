<?php

use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;

/*
 * What has no use once its moment passed is cleared every day: password
 * reset tokens past their hour, and failed queue jobs — a contact message
 * among them — after 30 days (docs/legal/data-inventory.md).
 */

it('clears expired password reset tokens and failed jobs past 30 days every day', function (string $command) {
    $events = collect(app(Schedule::class)->events())->filter(fn ($event): bool => str_contains((string) $event->command, $command));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('0 0 * * *');
})->with(['auth:clear-resets', 'queue:prune-failed --hours=720']);

it('leaves a reset token within its hour and a failed job within 30 days', function () {
    $user = User::factory()->create();
    DB::table('password_reset_tokens')->insert([
        ['email' => $user->email, 'token' => 'hashed-fresh', 'created_at' => now()->subMinutes(30)],
        ['email' => 'gone@example.invalid', 'token' => 'hashed-old', 'created_at' => now()->subHours(3)],
    ]);
    DB::table('failed_jobs')->insert([
        ['uuid' => 'fresh-job', 'connection' => 'redis', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()->subDays(29)],
        ['uuid' => 'old-job', 'connection' => 'redis', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()->subDays(31)],
    ]);

    $this->artisan('auth:clear-resets')->assertSuccessful();
    $this->artisan('queue:prune-failed', ['--hours' => 720])->assertSuccessful();

    expect(DB::table('password_reset_tokens')->pluck('token')->all())->toBe(['hashed-fresh'])
        ->and(DB::table('failed_jobs')->pluck('uuid')->all())->toBe(['fresh-job']);
});
