<?php

namespace App\Support\LiveUpdates;

use App\Models\User;
use App\Support\Observability\DomainLogger;
use App\Support\Settings\ProjectSettingsManager;
use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\Factory;
use Illuminate\Http\Request;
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

    private const string MEMBER_CHANNEL = 'members.{member}';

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
     * @return array{key: string, path: string, address: string|null, channel: string, authorize: string, unread: string, late_after: int, check_every: int, leave_after: int, spread: int, again_after: int}|null
     */
    public function pageFor(?User $member): ?array
    {
        if ($member === null || ! $this->isOn()) {
            return null;
        }

        return [
            'key' => $this->keys()->key,
            'path' => (string) config('live_updates.path'),
            'address' => config('live_updates.address'),
            'channel' => self::memberChannel($member->id),
            'authorize' => route('live-updates.authorize', absolute: false),
            'unread' => route('live-updates.unread', absolute: false),
            ...array_map(intval(...), (array) config('live_updates.page')),
        ];
    }

    /**
     * The service's own proof that the signed-in member may listen to the channel the page asks for: their own, and no
     * other.
     *
     * @return array<string, mixed>
     *
     * @throws AccessDeniedHttpException
     */
    public function authorize(Request $request): array
    {
        return (array) $this->broadcaster()->auth($request);
    }

    /**
     * Tells every page a member has open.
     *
     * @param  array<string, mixed>  $what
     */
    public function tellMember(int $memberId, string $event, array $what): bool
    {
        try {
            if (Cache::has(self::PAUSE_KEY)) {
                return false;
            }

            $this->broadcaster()->broadcast([new PrivateChannel(self::memberChannel($memberId))], $event, $what);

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
        $broadcaster->channel(self::MEMBER_CHANNEL, fn (User $user, string $member): bool => (string) $user->id === $member);

        return $this->broadcaster = $broadcaster;
    }

    private static function memberChannel(int $memberId): string
    {
        return str_replace('{member}', (string) $memberId, self::MEMBER_CHANNEL);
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
