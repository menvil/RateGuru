<?php

use App\Support\Database\KeptPostgresConnector;
use Illuminate\Support\Facades\DB;

/*
 * A connection to PostgreSQL kept from one page to the next
 * (docs/architecture/performance.md, "Warm web workers"), as a web worker
 * keeps it: the next page finds it open and with nothing of the last one on
 * it, and finds another in its place when PostgreSQL closed it meanwhile — a
 * page that begins with a transaction included, which must stay whole.
 *
 * DB::purge() ends a page here: the application lets go of the connection,
 * and PDO keeps it for the next to ask.
 */

beforeEach(function () {
    if (DB::getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Only a connection to PostgreSQL is kept.');
    }

    // As in development, where a failure's trace holds what its calls were given: the lost connection among them.
    $this->ignoreArguments = ini_set('zend.exception_ignore_args', '0');

    config()->set('database.connections.kept', [...config('database.connections.pgsql'), 'options' => [PDO::ATTR_PERSISTENT => 'kept-connection-test']]);
    DB::connection('kept')->statement('drop table if exists kept_connection_probe');
    DB::connection('kept')->statement('create table kept_connection_probe (name text)');
});

afterEach(function () {
    if (DB::getDriverName() !== 'pgsql') {
        return;
    }

    DB::purge('kept');
    DB::connection('kept')->statement('drop table if exists kept_connection_probe');
    closeKeptConnection();
    ini_set('zend.exception_ignore_args', (string) $this->ignoreArguments);
});

/** The server process the kept connection talks to. */
function keptConnectionProcess(): int
{
    return (int) DB::connection('kept')->scalar('select pg_backend_pid()');
}

/** PostgreSQL ends the kept connection, as a restart or a restored database does, while no page is using it. */
function closeKeptConnection(): void
{
    $process = keptConnectionProcess();
    DB::purge('kept');
    DB::statement('select pg_terminate_backend(?)', [$process]);

    for ($wait = 0; $wait < 100 && DB::scalar('select count(*) from pg_stat_activity where pid = ?', [$process]) > 0; $wait++) {
        DB::statement('select pg_stat_clear_snapshot()');
        usleep(20_000);
    }
}

it('is the same connection on the next page, with a transaction the last one left open rolled back', function () {
    $process = keptConnectionProcess();
    DB::connection('kept')->beginTransaction();
    DB::connection('kept')->table('kept_connection_probe')->insert(['name' => 'left open']);
    DB::purge('kept');

    expect(keptConnectionProcess())->toBe($process)
        ->and(DB::connection('kept')->getPdo()->inTransaction())->toBeFalse()
        ->and(DB::connection('kept')->table('kept_connection_probe')->count())->toBe(0);
});

it('is opened again when PostgreSQL closed it, for a page that begins by reading', function () {
    $process = keptConnectionProcess();
    closeKeptConnection();

    expect(keptConnectionProcess())->not->toBe($process);
});

it('is opened again when PostgreSQL closed it, and keeps a transaction whole for a page that begins with one', function () {
    closeKeptConnection();

    expect(fn () => DB::connection('kept')->transaction(function () {
        expect(DB::connection('kept')->getPdo()->inTransaction())->toBeTrue();
        DB::connection('kept')->table('kept_connection_probe')->insert(['name' => 'first half']);

        throw new RuntimeException('the second half fails');
    }))->toThrow(RuntimeException::class, 'the second half fails')
        ->and(DB::connection('kept')->table('kept_connection_probe')->count())->toBe(0);

    closeKeptConnection();
    DB::connection('kept')->transaction(fn () => DB::connection('kept')->table('kept_connection_probe')->insert(['name' => 'whole']));

    expect(DB::connection('kept')->table('kept_connection_probe')->pluck('name')->all())->toBe(['whole']);
});

it('opens every connection to PostgreSQL through the connector that does so', function () {
    expect(app('db.connector.pgsql'))->toBeInstanceOf(KeptPostgresConnector::class);
});
