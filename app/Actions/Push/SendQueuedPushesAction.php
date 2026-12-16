<?php

namespace App\Actions\Push;

use App\Enums\GameAudience;
use App\Enums\PushDeliveryStatus;
use App\Enums\PushGoneReason;
use App\Enums\PushKind;
use App\Enums\PushMode;
use App\Enums\PushSendOutcome;
use App\Enums\UserStatus;
use App\Models\GameDuel;
use App\Models\PushCampaign;
use App\Models\PushDelivery;
use App\Models\PushMessage;
use App\Models\PushSetting;
use App\Models\PushSubscription;
use App\Models\User;
use App\Queries\Engagement\OvertakesQuery;
use App\Queries\Push\DuelPushFactsQuery;
use App\Services\Push\PushAttempt;
use App\Services\Push\PushDeliverer;
use App\Support\Engagement\EngagementOnSite;
use App\Support\Locale\LocaleManager;
use App\Support\Observability\DomainLogger;
use App\Support\Push\Base64Url;
use App\Support\Push\PushPayload;
use App\Support\Push\VapidToken;
use App\Support\Push\WebPushEncryption;
use App\Support\Settings\ProjectSettingsManager;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Throwable;

/**
 * Sends one batch of the pushes waiting in the outbox
 * (docs/architecture/push.md, "Sending"): claimed under a lock, encrypted
 * for each browser, sent outside any transaction, and each answer written
 * back only if the claim still stands. push:send calls it until the queue
 * is done; an administrator's test sends its own pushes through it at once.
 *
 * A claim not written back within two minutes is taken up again: delivery
 * is at least once. A push out of time is dropped, never sent late. An
 * administrator's test goes whatever the mode; anything else goes in the On
 * mode, to an administrator's devices alone in the Test mode, and is
 * cancelled while web push is off.
 */
final class SendQueuedPushesAction
{
    /** A claim older than this is taken to have died with its process. */
    public const int CLAIM_SECONDS = 120;

    /** Tries in all before a push that keeps failing is given up. */
    public const int MAX_ATTEMPTS = 4;

    /** How long after each failed try the next waits, by the tries so far. */
    private const array BACKOFF_SECONDS = [1 => 60, 2 => 300, 3 => 900];

    public function __construct(
        private readonly PushDeliverer $deliverer,
        private readonly LocaleManager $locales,
        private readonly DomainLogger $log,
        private readonly ProjectSettingsManager $settings,
        private readonly DuelPushFactsQuery $duels,
        private readonly OvertakesQuery $overtakes,
    ) {}

    /** The overtaken push's texts, read once a run, as an overtaken push is told again as it goes. */
    private ?PushMessage $overtakenMessage = null;

    /** Claims that died with their process, queued again. */
    public function requeueStale(): void
    {
        PushDelivery::query()
            ->where('status', PushDeliveryStatus::Sending)
            ->where('claimed_at', '<=', CarbonImmutable::now()->subSeconds(self::CLAIM_SECONDS))
            ->update(['status' => PushDeliveryStatus::Pending]);
    }

    /**
     * Sends the next batch: only these pushes when ids are given.
     *
     * @param  list<int>|null  $only
     * @return array<int, PushDeliveryStatus>|null where each push of the batch ended up, by id; null when none was due
     */
    public function handle(?array $only = null): ?array
    {
        $settings = PushSetting::current();
        // Read before anything is claimed: a key that can't be read sends nothing, and leaves nothing half claimed.
        $privateKey = $settings->readablePrivateKey();

        if ($privateKey === null) {
            if ($settings->hasKeys()) {
                $this->log->warning('push.keys.unreadable');
            }

            return null;
        }

        $claimed = $this->claim($settings->mode, $only);

        if ($claimed === null) {
            return null;
        }

        $outcomes = $claimed['settled'];
        $pushes = [];
        $now = CarbonImmutable::now();
        $subject = self::subject();
        $publicKey = (string) Base64Url::decode((string) $settings->vapid_public_key);
        $authorizations = [];

        foreach ($claimed['sending'] as $id => $delivery) {
            try {
                $endpoint = $delivery->subscription->endpoint;
                $origin = VapidToken::origin($endpoint);
                $authorizations[$origin] ??= VapidToken::header($endpoint, $subject, $privateKey, $publicKey, $now);
                $pushes[$id] = [
                    'endpoint' => $endpoint,
                    'body' => WebPushEncryption::encrypt(
                        $this->plaintext($delivery),
                        (string) Base64Url::decode($delivery->subscription->p256dh),
                        (string) Base64Url::decode($delivery->subscription->auth),
                    ),
                    'headers' => [
                        // Whole seconds: a push service refuses a fraction.
                        'TTL' => (string) max(0, min((int) config('push.ttl_seconds'), (int) floor($now->diffInSeconds($delivery->expires_at, false)))),
                        'Urgency' => 'normal',
                        'Topic' => $delivery->kind->value,
                        'Content-Encoding' => 'aes128gcm',
                        'Authorization' => $authorizations[$origin],
                    ],
                ];
            } catch (Throwable $exception) {
                // A subscription whose keys can't be used — never sent, whatever the rest of the batch does.
                report($exception);
                $outcomes[$id] = $this->record($id, $delivery->attempts, new PushAttempt(PushSendOutcome::Refused, null), $delivery->subscription->endpoint_hash);
            }
        }

        foreach ($this->deliverer->send($pushes, (int) config('push.concurrency')) as $id => $attempt) {
            try {
                $outcomes[(int) $id] = $this->record((int) $id, $claimed['sending'][$id]->attempts, $attempt, $claimed['sending'][$id]->subscription->endpoint_hash);
            } catch (Throwable $exception) {
                report($exception);

                continue;
            }

            $this->log->info('push.delivery.attempt', ['delivery_id' => (int) $id, 'outcome' => $attempt->outcome->value, 'http_status' => $attempt->httpStatus]);
        }

        return $outcomes;
    }

    /**
     * The next batch, claimed: each row locked and checked again — those out
     * of time expired, those whose subscription is gone marked so, those the
     * Test mode keeps from people cancelled — the rest marked as being sent.
     *
     * @param  list<int>|null  $only
     * @return array{sending: array<int, PushDelivery>, settled: array<int, PushDeliveryStatus>}|null null when nothing was due
     */
    private function claim(PushMode $mode, ?array $only): ?array
    {
        return DB::transaction(function () use ($mode, $only): ?array {
            $now = CarbonImmutable::now();
            $ids = PushDelivery::query()
                ->where('status', PushDeliveryStatus::Pending)
                ->where('due_at', '<=', $now)
                ->when($only !== null, fn ($query) => $query->whereIn('id', $only))
                ->orderBy('due_at')
                ->orderBy('id')
                ->limit(max(1, (int) config('push.concurrency')))
                ->pluck('id')
                ->all();

            if ($ids === []) {
                return null;
            }

            $sending = [];
            $settled = [];
            $deliveries = PushDelivery::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->with('subscription.user')->get();
            // The kinds an administrator still has on: one switched off after it was queued goes no further.
            $enabled = PushMessage::query()->where('enabled', true)->pluck('kind')->map(fn (PushKind $kind): string => $kind->value)->flip();

            // Votes wait only while the site lets them, as at planning: none is told about once guest votes are switched off.
            // Read afresh for each batch, as push:send goes on batch after batch and an administrator's save made
            // meanwhile reaches no other process.
            $this->settings->flush();

            if (! $this->settings->current()->guestVotes()->enabled) {
                $enabled->forget(PushKind::VotesWaiting->value);
            }

            // Leaderboards are on the site only while Engagement is: nobody is told about one that is gone.
            if (! $this->settings->featureEnabled(EngagementOnSite::FLAG)) {
                $enabled->forget(PushKind::Overtaken->value);
            }

            foreach ($deliveries as $delivery) {
                if ($delivery->status !== PushDeliveryStatus::Pending || $delivery->due_at->greaterThan($now)) {
                    continue;
                }

                $status = match (true) {
                    $now->greaterThanOrEqualTo($delivery->expires_at) => PushDeliveryStatus::Expired,
                    $delivery->subscription->gone_at !== null => PushDeliveryStatus::Gone,
                    ! $delivery->kind->ignoresMode() && ! $this->reaches($mode, $delivery->subscription) => PushDeliveryStatus::Cancelled,
                    ! $delivery->kind->ignoresMode() && (! $enabled->has($delivery->kind->value) || ! $this->stillWanted($delivery, $now)) => PushDeliveryStatus::Cancelled,
                    default => PushDeliveryStatus::Sending,
                };

                if ($status !== PushDeliveryStatus::Sending) {
                    $delivery->forceFill(['status' => $status])->save();
                    $settled[(int) $delivery->id] = $status;

                    continue;
                }

                $delivery->forceFill(['status' => PushDeliveryStatus::Sending, 'attempts' => $delivery->attempts + 1, 'claimed_at' => $now])->save();
                $sending[(int) $delivery->id] = $delivery;
            }

            return ['sending' => $sending, 'settled' => $settled];
        });
    }

    /**
     * Whether a queued push is still wanted when it comes up: its person's
     * account, if any, is still in good standing; they didn't turn its kind
     * off or rest meanwhile, didn't leave five pushes in a row unopened, — for
     * "come back" — didn't come back, and what a duel push is about still
     * holds.
     */
    private function stillWanted(PushDelivery $delivery, CarbonImmutable $now): bool
    {
        $subscription = $delivery->subscription;

        // A member limited, banned or hidden since it was queued gets it no more than one planned for them now would.
        return ($subscription->user === null || $subscription->user->status === UserStatus::Active)
            && $subscription->wants($delivery->kind, $now)
            && $subscription->unopened_in_row < (int) config('push.stop_after_unopened')
            && ! ($delivery->kind === PushKind::ComeBack && $this->cameBack($delivery))
            && $this->stillAbout($delivery, $now);
    }

    /**
     * Whether what a duel push is about still holds (docs/architecture/push.md,
     * "Duel pushes"): its campaign still runs, its game live and its version
     * still given to the audience its device is in now, and its person hasn't
     * played the version or met the rival meanwhile; its loss is still the
     * last fight of its attempt, the rematch still on offer, and the person
     * hasn't started the game again since.
     */
    private function stillAbout(PushDelivery $delivery, CarbonImmutable $now): bool
    {
        $subject = (string) $delivery->subject;

        if (str_starts_with($subject, 'new_duel:')) {
            $campaign = PushCampaign::query()->whereKey((int) substr($subject, 9))->running($now)->with('version')->first();
            // The audience the device plays in now: a guest who signed in since it was queued plays as a member.
            $audience = $delivery->subscription->user_id !== null ? GameAudience::Authenticated : GameAudience::Anonymous;

            if ($campaign === null || ! $this->duels->stillReaches($campaign, $audience)) {
                return false;
            }

            $owners = $this->owners($delivery);
            $device = $delivery->subscription;
            // The browser the push lands in, while no account is signed in there, stands for every device in it.
            $browsers = array_values(array_filter([
                str_starts_with((string) $delivery->person_key, 'b:') ? (string) $delivery->person_key : null,
                $device->user_id === null && $device->visitor_hash !== null ? 'b:'.$device->visitor_hash : null,
            ]));

            // Told on another evening already — a guest who signed in since being the member who was — it isn't told
            // again; its own evening's pushes to the person's other devices still go.
            return ! $this->duels->playedSince($campaign, $owners)
                && $this->duels->told(collect([$campaign]), [(string) $delivery->person_key, ...$owners], $browsers, $delivery) === [];
        }

        if (str_starts_with($subject, 'overtaken:')) {
            return $this->passStillHolds($delivery, $subject);
        }

        if (str_starts_with($subject, 'rematch:')) {
            $loss = GameDuel::query()->with('attempt')->find((int) substr($subject, 8));

            return $loss !== null
                && ! GameDuel::query()->where('attempt_id', $loss->attempt_id)->where('id', '>', $loss->id)->exists()
                && $this->duels->rematchOpen($loss->attempt)
                && ! $this->duels->startedAgain($this->owners($delivery), (int) $loss->attempt->game_id, (int) $loss->attempt_id);
        }

        return true;
    }

    /**
     * A pass the push tells of still stands as it goes: the device still its member's, the board still active, the
     * pass made that day of its running period, its passer still ranked and still ahead (OvertakesQuery::standing). A
     * member who won their place back is told nothing; one who stands elsewhere now is told their place now.
     */
    private function passStillHolds(PushDelivery $delivery, string $subject): bool
    {
        [, $boardId, $byUserId, $day] = array_pad(explode(':', $subject, 4), 4, '');
        $userId = str_starts_with((string) $delivery->person_key, 'u:') ? (int) substr((string) $delivery->person_key, 2) : 0;

        if ($userId === 0 || (int) $delivery->subscription->user_id !== $userId || $day === '') {
            return false;
        }

        $pass = $this->overtakes->standing($userId, (int) $boardId, (int) $byUserId, $day);

        if ($pass === null) {
            return false;
        }

        // The texts again with the pass as it stands now: saved with the push's claim that follows.
        $message = $this->overtakenMessage ??= PushMessage::query()->where('kind', PushKind::Overtaken->value)->first();

        if ($message !== null) {
            $fill = PlanDailyPushesAction::overtakenFill($pass, $delivery->locale);
            $delivery->forceFill([
                'title' => mb_substr(strtr($message->textIn('title', $delivery->locale), $fill), 0, 120),
                'body' => mb_substr(strtr($message->textIn('body', $delivery->locale), $fill), 0, 300),
            ]);
        }

        return true;
    }

    /**
     * @return list<string> whose games are the push's person's: their account, and their devices' browsers — and the
     *                      device's as it is now: its own browser, played in as a guest by a member signed out since, and
     *                      the account a guest signed in to on it
     */
    private function owners(PushDelivery $delivery): array
    {
        $owners = PlanDailyPushesAction::owners((string) $delivery->person_key, $this->personDevices($delivery)->get(['id', 'visitor_hash']));
        $device = $delivery->subscription;
        $userId = $device->user_id;

        if ($device->visitor_hash !== null) {
            $owners[] = 'b:'.$device->visitor_hash;
        }

        if ($userId !== null && $delivery->person_key !== 'u:'.$userId) {
            $owners = [...$owners, ...PlanDailyPushesAction::owners('u:'.$userId, PushSubscription::query()->active()->where('user_id', $userId)->get(['id', 'visitor_hash']))];
        }

        return array_values(array_unique($owners));
    }

    /** @return Builder<PushSubscription> the active devices of the push's person — just its own device for one that is neither */
    private function personDevices(PushDelivery $delivery): Builder
    {
        $key = (string) $delivery->person_key;

        return match (true) {
            str_starts_with($key, 'u:') => PushSubscription::query()->active()->where('user_id', (int) substr($key, 2)),
            str_starts_with($key, 'b:') => PushSubscription::query()->active()->where('visitor_hash', substr($key, 2)),
            default => PushSubscription::query()->whereKey($delivery->subscription_id),
        };
    }

    /**
     * Whether the person a "come back" was for was on the site since it was
     * queued: on the device it is for — whatever it is tied to now, as a guest
     * who stopped measurement no longer carries their browser — on any other
     * of their devices, or in their account.
     */
    private function cameBack(PushDelivery $delivery): bool
    {
        $key = (string) $delivery->person_key;
        $since = $delivery->created_at;

        if ($delivery->subscription->last_seen_at->greaterThan($since)) {
            return true;
        }

        $accountSeen = str_starts_with($key, 'u:') ? User::query()->whereKey((int) substr($key, 2))->value('last_seen_at') : null;

        return $this->personDevices($delivery)->where('last_seen_at', '>', $since)->exists()
            || ($accountSeen !== null && CarbonImmutable::parse((string) $accountSeen)->greaterThan($since));
    }

    /** Whether the mode lets a push other than a test reach this subscription. */
    private function reaches(PushMode $mode, PushSubscription $subscription): bool
    {
        return match ($mode) {
            PushMode::On => true,
            PushMode::Test => $subscription->user !== null && $subscription->user->isAdmin() && $subscription->user->canAccessPrivilegedPanel(),
            PushMode::Off => false,
        };
    }

    /**
     * The answer written back, if the claim still stands, with what follows
     * from it. The address it was sent to ends only if the subscription still
     * has it: its browser may have renewed it meanwhile.
     */
    private function record(int $id, int $attempts, PushAttempt $attempt, string $sentTo): PushDeliveryStatus
    {
        // A renewal may move the push to the device's new row between the read and the locks: the whole answer is
        // tried again then, in a fresh transaction holding nothing, never while still holding the push.
        for ($try = 1; ; $try++) {
            $status = $this->recordOnce($id, $attempts, $attempt, $sentTo, $try >= 3);

            if ($status !== null) {
                return $status;
            }
        }
    }

    /** One try at writing the answer back; null when the push moved to another subscription meanwhile and it may be tried again. */
    private function recordOnce(int $id, int $attempts, PushAttempt $attempt, string $sentTo, bool $last): ?PushDeliveryStatus
    {
        return DB::transaction(function () use ($id, $attempts, $attempt, $sentTo, $last): ?PushDeliveryStatus {
            $now = CarbonImmutable::now();
            // The subscription first, then the push — the order a renewal takes them in — so whether the address changed
            // and what becomes of the push are decided together, never between a renewal's reads and writes.
            $subscriptionId = PushDelivery::query()->whereKey($id)->value('subscription_id');
            $subscription = $subscriptionId === null ? null : PushSubscription::query()->whereKey($subscriptionId)->lockForUpdate()->first();
            $delivery = PushDelivery::query()->whereKey($id)->lockForUpdate()->first();

            if ($delivery === null) {
                return PushDeliveryStatus::Failed;
            }

            if ($subscription === null || (int) $delivery->subscription_id !== (int) $subscription->id) {
                // Left as it is after the last try: the stale-claim recovery sends it again.
                return $last ? $delivery->status : null;
            }

            // Ended while it was out — by a renewal, or by a claim after its own went stale: an answer that it reached the
            // phone still goes in the device's history, as sent; any other leaves it ended.
            $reachedAfterEnding = $delivery->status === PushDeliveryStatus::Gone && $delivery->attempts === $attempts && $attempt->outcome === PushSendOutcome::Accepted;

            if (! $reachedAfterEnding && ($delivery->status !== PushDeliveryStatus::Sending || $delivery->attempts !== $attempts)) {
                return $delivery->status;
            }

            $retryAt = $now->addSeconds(max($attempt->retryAfter ?? 0, self::BACKOFF_SECONDS[$attempts] ?? 0));
            // The old address gone because its browser renewed it meanwhile: tried again at the new one.
            $renewed = $attempt->outcome === PushSendOutcome::Gone && $subscription->gone_at === null && $subscription->endpoint_hash !== $sentTo;
            $status = match ($attempt->outcome) {
                PushSendOutcome::Accepted => PushDeliveryStatus::Sent,
                PushSendOutcome::Gone => $renewed && $attempts < self::MAX_ATTEMPTS ? PushDeliveryStatus::Pending : PushDeliveryStatus::Gone,
                PushSendOutcome::TryAgain => match (true) {
                    $attempts >= self::MAX_ATTEMPTS => PushDeliveryStatus::Failed,
                    $retryAt->greaterThanOrEqualTo($delivery->expires_at) => PushDeliveryStatus::Expired,
                    default => PushDeliveryStatus::Pending,
                },
                PushSendOutcome::Refused, PushSendOutcome::BlockedUrl => PushDeliveryStatus::Failed,
            };

            $delivery->forceFill([
                'status' => $status,
                'http_status' => $attempt->httpStatus,
                'sent_at' => $status === PushDeliveryStatus::Sent ? $now : $delivery->sent_at,
                'due_at' => $status === PushDeliveryStatus::Pending ? $retryAt : $delivery->due_at,
            ])->save();

            if ($status === PushDeliveryStatus::Sent) {
                $subscription = PushSubscription::query()->whereKey($delivery->subscription_id);

                // One its person opened before its answer was written back counts as the open it was.
                $delivery->kind->countsWhenUnopened() && $delivery->opened_at === null
                    ? $subscription->increment('unopened_in_row', 1, ['last_sent_at' => $now])
                    : $subscription->update(['last_sent_at' => $now]);
            }

            if ($status === PushDeliveryStatus::Gone) {
                PushSubscription::query()->whereKey($delivery->subscription_id)->where('endpoint_hash', $sentTo)->whereNull('gone_at')
                    ->update(['gone_at' => $now, 'gone_reason' => PushGoneReason::Service]);
            }

            return $status;
        });
    }

    /** What the service worker gets: the text, and the two addresses it leads through, signed so nobody else can make them. */
    private function plaintext(PushDelivery $delivery): string
    {
        return PushPayload::json(
            $delivery->title,
            $delivery->body,
            $delivery->locale,
            $this->locales->direction($delivery->locale),
            $delivery->kind->value,
            URL::temporarySignedRoute('push.open', $delivery->expires_at->addDays(30), ['delivery' => $delivery->id], absolute: false),
            URL::temporarySignedRoute('push.receipts.shown', $delivery->expires_at->addHour(), ['delivery' => $delivery->id], absolute: false),
        );
    }

    /** Whom a push service may write to about this site's pushes: its mail sender, otherwise the site itself. */
    private static function subject(): string
    {
        $address = config('mail.from.address');

        if (is_string($address) && filter_var($address, FILTER_VALIDATE_EMAIL) !== false) {
            return 'mailto:'.$address;
        }

        return 'https://'.(parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost');
    }
}
