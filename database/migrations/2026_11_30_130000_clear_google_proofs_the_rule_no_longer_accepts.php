<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Google's confirmation of an address now counts only where Google runs
     * the mailbox — a Gmail address, or one of a Workspace domain
     * (SocialIdentityNormalizer). A Google identity linked before kept the
     * proof the earlier rule recorded for any other address, and what reads
     * that proof (SocialAccount::provesOwnershipOf()) — keeping a sign-in when
     * the owner of a mailbox takes an account back — would still trust it.
     * It is cleared for every Google identity whose address Google does not
     * host; the next sign-in through the identity records the proof again
     * under the current rule, a Workspace account's included.
     */
    public function up(): void
    {
        DB::table('social_accounts')
            ->where('provider', 'google')
            ->where('provider_email_verified', true)
            ->whereNotNull('provider_email')
            ->where('provider_email', 'not like', '%@gmail.com')
            ->where('provider_email', 'not like', '%@googlemail.com')
            ->update(['provider_email_verified' => false]);
    }

    public function down(): void
    {
        // A proof cleared is recorded again at the next sign-in: nothing to put back.
    }
};
