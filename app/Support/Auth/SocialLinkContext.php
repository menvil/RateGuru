<?php

namespace App\Support\Auth;

use App\Enums\SocialCallbackIntent;
use App\Enums\SocialProvider;
use App\Models\User;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Carbon;

/**
 * The server's record that the signed-in account started a provider round
 * trip of its own: to connect the provider, or to confirm that whoever holds
 * the session holds the account too (RecentConfirmation).
 *
 * OAuth state proves that a callback belongs to the round trip this session
 * started; it says nothing about whether that round trip was a sign-in, a
 * connection or a confirmation, or which account it was for. This is that
 * second half, and the only thing that lets a callback act for a signed-in
 * account: written by the Connected accounts card, or by the confirmation
 * page, right before the provider redirect, bound to one account, one
 * provider and one purpose, valid for ten minutes, and consumed by the first
 * callback whatever its outcome.
 *
 * Server-side session only, and deliberately minimal: no token, no email.
 * Separate from AuthSurfaceContext, which only decides where a sign-in
 * started from and returns to.
 */
final readonly class SocialLinkContext
{
    public const string SESSION_KEY = 'auth.social_link_context';

    public const int LIFETIME_MINUTES = 10;

    private const string CONNECT = 'connect';

    private const string CONFIRM = 'confirm';

    private function __construct(
        private int $userId,
        private SocialProvider $provider,
        private Carbon $createdAt,
        private string $purpose,
    ) {}

    public static function start(User $user, SocialProvider $provider, Carbon $now): self
    {
        return new self((int) $user->getKey(), $provider, $now, self::CONNECT);
    }

    public static function startConfirming(User $user, SocialProvider $provider, Carbon $now): self
    {
        return new self((int) $user->getKey(), $provider, $now, self::CONFIRM);
    }

    /** One slot: a newer connection replaces an abandoned one, like the OAuth state it travels with. */
    public function remember(Session $session): void
    {
        $session->put(self::SESSION_KEY, [
            'user_id' => $this->userId,
            'provider' => $this->provider->value,
            'created_at' => $this->createdAt->getTimestamp(),
            'purpose' => $this->purpose,
        ]);
    }

    /** An ordinary sign-in round trip starts: whatever connection was abandoned before is void. */
    public static function forget(Session $session): void
    {
        $session->forget(self::SESSION_KEY);
    }

    /**
     * Consumes the context — one-time, whatever the outcome — and decides
     * what this callback may do. A context that is present but cannot be
     * read back never authorizes anything.
     */
    public static function consume(Session $session, SocialProvider $provider, ?User $user, Carbon $now): SocialCallbackIntent
    {
        if (! $session->has(self::SESSION_KEY)) {
            return SocialCallbackIntent::SignIn;
        }

        $context = self::fromSession($session->pull(self::SESSION_KEY));

        if ($context === null) {
            return SocialCallbackIntent::StaleConnect;
        }

        $confirming = $context->purpose === self::CONFIRM;

        if (! $context->authorizes($provider, $user, $now)) {
            return $confirming ? SocialCallbackIntent::StaleConfirm : SocialCallbackIntent::StaleConnect;
        }

        return $confirming ? SocialCallbackIntent::Confirm : SocialCallbackIntent::Connect;
    }

    private function authorizes(SocialProvider $provider, ?User $user, Carbon $now): bool
    {
        return $user !== null
            && (int) $user->getKey() === $this->userId
            && $provider === $this->provider
            && ! $this->createdAt->copy()->addMinutes(self::LIFETIME_MINUTES)->lessThan($now);
    }

    /** Null for anything that is not a well-formed payload written by remember(). */
    private static function fromSession(mixed $payload): ?self
    {
        if (! is_array($payload)) {
            return null;
        }

        $userId = $payload['user_id'] ?? null;
        $provider = is_string($payload['provider'] ?? null) ? SocialProvider::tryFrom($payload['provider']) : null;
        $createdAt = $payload['created_at'] ?? null;
        // A context that names no purpose is a connection.
        $purpose = $payload['purpose'] ?? self::CONNECT;

        if (! is_int($userId) || $userId < 1 || $provider === null || ! is_int($createdAt) || ! in_array($purpose, [self::CONNECT, self::CONFIRM], true)) {
            return null;
        }

        return new self($userId, $provider, Carbon::createFromTimestamp($createdAt), $purpose);
    }
}
