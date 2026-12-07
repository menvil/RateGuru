<?php

namespace App\Support\Votes;

use App\Models\User;

/**
 * Who a waiting vote waits for: a guest, by their browser, or an account not
 * confirmed yet, by the account (WaitingVoters). `owner` is the key their
 * waiting votes are kept under.
 */
final readonly class WaitingVoter
{
    private function __construct(
        public string $owner,
        public string $browserHash,
        public ?User $user,
        // The address a guest votes from, for the limit on a network as well as on a browser; null when unknown.
        public ?string $ip = null,
    ) {}

    public static function guest(string $browserHash, ?string $ip = null): self
    {
        return new self(self::ownerOfBrowser($browserHash), $browserHash, null, $ip);
    }

    /** An account's waiting votes, cast in the browser of this hash ('' when it has no visitor cookie). */
    public static function account(User $user, string $browserHash): self
    {
        return new self(self::ownerOfAccount((int) $user->id), $browserHash, $user);
    }

    public static function ownerOfBrowser(string $browserHash): string
    {
        return 'b:'.$browserHash;
    }

    public static function ownerOfAccount(int $userId): string
    {
        return 'u:'.$userId;
    }

    public function isGuest(): bool
    {
        return $this->user === null;
    }
}
