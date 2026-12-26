<?php

namespace App\Actions\Traffic;

use App\Actions\Traffic\Concerns\LocksTrafficRecords;
use App\Enums\TrafficConnectionStatus;
use App\Exceptions\Traffic\CannotManageTrafficException;
use App\Models\TrafficApiConnection;
use App\Models\TrafficSource;
use App\Models\User;
use App\Services\Traffic\Connectors\ConnectorDescription;
use App\Services\Traffic\Connectors\ConnectorException;
use App\Services\Traffic\Connectors\ConnectorRegistry;
use App\Services\Traffic\Connectors\ConnectorSession;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Connects a source to its network's API with a key the administrator typed
 * — checked with the network first, outside any transaction, then kept
 * encrypted — or disconnects it, forgetting the key and switching blocking
 * by itself off. A connected source is synced at once, and its spend read
 * back up to 30 days.
 */
final class ConnectTrafficApiAction
{
    use LocksTrafficRecords;

    public const int BACKFILL_DAYS = 30;

    public function __construct(private readonly ConnectorRegistry $registry) {}

    /**
     * @param  array<string, mixed>  $typed  what the network's description asks for (`credentials`), by its keys; anything else is left out
     *
     * @throws CannotManageTrafficException
     */
    public function connect(User $admin, TrafficSource $source, array $typed): TrafficApiConnection
    {
        if ($source->connector === null) {
            throw CannotManageTrafficException::because('This network has no API '.site_name().' can connect to yet.');
        }

        DB::transaction(fn () => $this->lockAdministrator($admin));
        $credentials = [];

        foreach (ConnectorDescription::of($source->connector)->credentials as $credential) {
            $value = $typed[$credential['key']] ?? null;
            $credentials[$credential['key']] = is_string($value) && trim($value) !== '' ? trim($value) : throw CannotManageTrafficException::because('Enter the '.$credential['label'].' first.');
        }

        $session = new ConnectorSession($credentials);

        try {
            $account = $this->registry->connector($source->connector)->verify($session);
        } catch (ConnectorException $exception) {
            throw CannotManageTrafficException::because($exception->getMessage());
        }

        return DB::transaction(function () use ($admin, $source, $session, $account): TrafficApiConnection {
            $locked = $this->lockAdministrator($admin);
            $this->lockSource((int) $source->id);
            $connection = TrafficApiConnection::query()->where('source_id', $source->id)->first() ?? new TrafficApiConnection;
            $label = mb_substr($account->label, 0, 120);

            $connection->forceFill([
                'source_id' => $source->id,
                'connector' => $source->connector,
                'credentials' => $session->credentials(),
                'account_label' => $label,
                // The administrator's word was for the lists of the account it was given for.
                'may_replace_block_lists' => $connection->may_replace_block_lists === true && $connection->account_label === $label,
                'status' => TrafficConnectionStatus::Connected,
                'connected_at' => now(),
                'next_sync_at' => now(),
                'campaigns_synced_at' => null,
                'backfill_cursor' => CarbonImmutable::now($source->reporting_timezone)->subDays(self::BACKFILL_DAYS)->toDateString(),
                'day_turn' => 0,
                'unpaid_day' => null,
                'last_error' => null,
                'failures' => 0,
                'connected_by_user_id' => $locked->id,
            ])->save();

            return $connection;
        });
    }

    /** @throws CannotManageTrafficException */
    public function disconnect(User $admin, TrafficSource $source): void
    {
        DB::transaction(function () use ($admin, $source): void {
            $this->lockAdministrator($admin);
            $record = $this->lockSource((int) $source->id);
            TrafficApiConnection::query()->where('source_id', $source->id)->update(['credentials' => null, 'status' => TrafficConnectionStatus::Disconnected, 'next_sync_at' => null, 'may_replace_block_lists' => false]);
            $record->forceFill(['block_auto' => false, 'lock_version' => $record->lock_version + 1])->save();
        });
    }

    /**
     * An administrator's word that RateGuru may replace the campaigns' block
     * lists of a network that shows them to no call, or its taking back: kept
     * on the connection, and gone with it.
     *
     * @throws CannotManageTrafficException
     */
    public function mayReplaceBlockLists(User $admin, TrafficSource $source, bool $may): void
    {
        DB::transaction(function () use ($admin, $source, $may): void {
            $this->lockAdministrator($admin);
            $changed = TrafficApiConnection::query()->where('source_id', $source->id)->where('status', '!=', TrafficConnectionStatus::Disconnected)->update(['may_replace_block_lists' => $may]);

            if ($changed === 0) {
                throw CannotManageTrafficException::because('Connect the network’s API first.');
            }
        });
    }

    /** "Sync now": the next run of traffic:sync-networks takes it first. */
    public function syncNow(User $admin, TrafficSource $source): void
    {
        DB::transaction(function () use ($admin, $source): void {
            $this->lockAdministrator($admin);
            TrafficApiConnection::query()->where('source_id', $source->id)->where('status', '!=', TrafficConnectionStatus::Disconnected)
                ->update(['next_sync_at' => now(), 'status' => TrafficConnectionStatus::Connected, 'failures' => 0]);
        });
    }
}
