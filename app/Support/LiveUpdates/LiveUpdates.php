<?php

namespace App\Support\LiveUpdates;

use App\Models\User;
use App\Support\Observability\DomainLogger;
use App\Support\Settings\ProjectSettingsManager;
use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\Factory;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Throwable;

/**
 * The site's side of live updates (docs/architecture/live-updates.md): whether they are on, what a signed-in member's
 * page needs to connect, who may listen to a channel, and telling a member's open pages something.
 *
 * Telling never stands in anyone's way: it takes a second at most, a failure is logged and nothing more, and after one
 * nothing is told for a while. A page that was not told hears it from its own checks or the next page.
 */
final class LiveUpdates
{
    /** The project's switch (Project settings → Features). */
    public const string FLAG = 'live_updates';

    /** The broadcasting connection, named here and not in the environment: the site's own default stays what it is. */
    public const string CONNECTION = 'live-updates';

    private const string PAUSE_KEY = 'live-updates:paused';

    private ?PusherBroadcaster $broadcaster = null;

    public function __construct(
        private readonly ProjectSettingsManager $settings,
        private readonly Factory $broadcasting,
        private readonly DomainLogger $logger,
    ) {}

    public function isOn(): bool
    {
        return $this->settings->featureEnabled(self::FLAG);
    }

    /**
     * What a signed-in member's page connects with (resources/js/live-updates.js), or null while live updates are off.
     *
     * @return array{key: string, path: string, address: string|null, channel: string, authorize: string, unread: string, late_after: int, check_every: int, look_every: int, answer_within: int, leave_after: int, spread: int, again_after: int}|null
     */
    public function pageFor(?User $member): ?array
    {
        if ($member === null || ! $this->isOn()) {
            return null;
        }

        $address = config('live_updates.address');
        $page = (array) config('live_updates.page');
        $seconds = fn (string $name): int => (int) ($page[$name] ?? 0);

        return [
            'key' => $this->keys()->key,
            'path' => (string) config('live_updates.path'),
            'address' => is_string($address) ? $address : null,
            'channel' => $this->channelOf($member),
            'authorize' => route('live-updates.authorize', absolute: false),
            'unread' => route('live-updates.unread', absolute: false),
            'late_after' => $seconds('late_after'),
            'check_every' => $seconds('check_every'),
            'look_every' => $seconds('look_every'),
            'answer_within' => $seconds('answer_within'),
            'leave_after' => $seconds('leave_after'),
            'spread' => $seconds('spread'),
            'again_after' => $seconds('again_after'),
        ];
    }

    /**
     * A member's own channel. It is another one from the moment the account's earlier sessions end — a new password, a
     * new owner (SessionGeneration): whoever still listens to the old one hears nothing more.
     */
    public function channelOf(User $member): string
    {
        $mark = hash_hmac('sha256', "live updates: {$member->id} {$member->session_generation}", (string) config('app.key'));

        return "members.{$member->id}.".substr($mark, 0, 16);
    }

    /**
     * The service's own proof that a member's connection may listen to the channel its page asks for: their own, and no
     * other.
     *
     * @return array{auth: string}
     *
     * @throws AccessDeniedHttpException
     */
    public function authorize(User $member, string $channel, string $socketId): array
    {
        if ($channel !== (new PrivateChannel($this->channelOf($member)))->name) {
            throw new AccessDeniedHttpException;
        }

        return json_decode($this->broadcaster()->getPusher()->authorizeChannel($channel, $socketId), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Tells every page a member has open.
     *
     * @param  array<string, mixed>  $what
     */
    public function tellMember(User $member, string $event, array $what): bool
    {
        try {
            if (Cache::has(self::PAUSE_KEY)) {
                return false;
            }

            $this->broadcaster()->broadcast([new PrivateChannel($this->channelOf($member))], $event, $what);

            return true;
        } catch (Throwable $exception) {
            $this->pause($exception);

            return false;
        }
    }

    /** The service's client, for what only the service can say: how many pages are connected (LiveUpdatesProbe). */
    public function broadcaster(): PusherBroadcaster
    {
        if ($this->broadcaster !== null) {
            return $this->broadcaster;
        }

        $keys = $this->keys();

        config(['broadcasting.connections.'.self::CONNECTION => [
            'driver' => 'reverb',
            'key' => $keys->key,
            'secret' => $keys->secret,
            'app_id' => $keys->key,
            'options' => [
                'host' => config('live_updates.host'),
                'port' => config('live_updates.port'),
                'scheme' => 'http',
                'useTLS' => false,
                // The client's own, sent with every request over the one below.
                'timeout' => config('live_updates.client_options.timeout'),
            ],
            'client_options' => config('live_updates.client_options'),
        ]]);

        $broadcaster = $this->broadcasting->connection(self::CONNECTION);
        assert($broadcaster instanceof PusherBroadcaster);

        return $this->broadcaster = $broadcaster;
    }

    private function keys(): LiveUpdateKeys
    {
        return LiveUpdateKeys::of((string) config('app.key'));
    }

    /** Nothing more for a while, and one line of the log saying why: without the address, whose query signs the request. */
    private function pause(Throwable $exception): void
    {
        try {
            $seconds = (int) config('live_updates.pause_after_failure');

            // Of the many that may fail at once, one says so.
            if (Cache::add(self::PAUSE_KEY, true, $seconds)) {
                $this->logger->warning('live_updates.publish_failed', [
                    'error_class' => ($exception->getPrevious() ?? $exception)::class,
                    'reason' => mb_substr((string) preg_replace('~\S*/apps/\S*~', '…', $exception->getMessage()), 0, 200),
                    'paused_seconds' => $seconds,
                ]);
            }
        } catch (Throwable $cache) {
            report($cache);
        }
    }
}
