<?php

namespace App\Support\Engagement;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Throwable;

/**
 * The account's own facts for Engagement (docs/architecture/engagement.md,
 * "What the site records"): signing up — with, for an account made with
 * Google or Facebook, its address confirmed and the provider linked at once —
 * and an address confirmed later. Never in the way of anybody signing up or
 * confirming.
 */
final class RecordAccountFactsOnSignUp
{
    public function __construct(private readonly SiteFacts $facts) {}

    public function handle(Registered|Verified $event): void
    {
        if (! $event->user instanceof User) {
            return;
        }

        try {
            $event instanceof Registered
                ? $this->facts->signedUp($event->user, CarbonImmutable::now())
                : $this->facts->emailConfirmed($event->user, CarbonImmutable::now());
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
