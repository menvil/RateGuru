<?php

namespace App\Support\Database;

use Illuminate\Database\Connectors\PostgresConnector;
use PDO;
use Throwable;

/**
 * Opens a connection to PostgreSQL, and another in the place of one kept from
 * an earlier page (WebWorkerConnection) that PostgreSQL has closed since — as
 * it restarted, or a database was restored.
 *
 * PDO hands such a connection over as if it were open. The search path set on
 * every connection taken is the first thing sent on it, so that is what fails,
 * and it is dealt with here, before the page has the connection. Left to
 * Laravel, which opens another once the page's own first call fails, a page
 * that begins with a transaction would lose it: the lost connection shares
 * its place in PDO with the new one, and lets go of it by rolling back what
 * is open there, so the page's writes would be saved one by one.
 */
final class KeptPostgresConnector extends PostgresConnector
{
    /** @param  array<string, mixed>  $config  the connection as config/database.php sets it */
    public function connect(array $config): PDO
    {
        return $this->connectUnlessLost($config) ?? parent::connect($config);
    }

    /**
     * Null for a kept connection that was closed. The failure, whose trace may
     * hold the lost connection, is let go of as this returns — before another
     * is opened in its place.
     *
     * @param  array<string, mixed>  $config
     */
    private function connectUnlessLost(array $config): ?PDO
    {
        try {
            return parent::connect($config);
        } catch (Throwable $exception) {
            if (! ($config['options'][PDO::ATTR_PERSISTENT] ?? false) || ! $this->causedByLostConnection($exception)) {
                throw $exception;
            }

            return null;
        }
    }
}
