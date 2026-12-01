<?php

use App\Models\SocialAccount;

/*
 * Google identities linked under the earlier rule kept a proof of any
 * address Google confirmed once. Now that only a Gmail or Workspace address
 * counts, the proof of every other one is cleared, to be recorded again under
 * the current rule at the identity's next sign-in.
 */

function googleProofsRecheckedMigration(): object
{
    return require database_path('migrations/2026_11_30_130000_clear_google_proofs_the_rule_no_longer_accepts.php');
}

it('clears a Google proof of an address Google does not host, and keeps every other proof', function () {
    $company = SocialAccount::factory()->google()->create(['provider_email' => 'ivan@company.example', 'provider_email_verified' => true]);
    $gmail = SocialAccount::factory()->google()->create(['provider_email' => 'ivan@gmail.com', 'provider_email_verified' => true]);
    $googlemail = SocialAccount::factory()->google()->create(['provider_email' => 'ivan@googlemail.com', 'provider_email_verified' => true]);
    $facebook = SocialAccount::factory()->facebook()->create(['provider_email' => 'ivan@company.example', 'provider_email_verified' => true]);
    $unproven = SocialAccount::factory()->google()->create(['provider_email' => 'other@company.example', 'provider_email_verified' => false]);

    googleProofsRecheckedMigration()->up();

    expect($company->fresh()->provider_email_verified)->toBeFalse()
        ->and($gmail->fresh()->provider_email_verified)->toBeTrue()
        ->and($googlemail->fresh()->provider_email_verified)->toBeTrue()
        ->and($facebook->fresh()->provider_email_verified)->toBeTrue()
        ->and($unproven->fresh()->provider_email_verified)->toBeFalse();
});
