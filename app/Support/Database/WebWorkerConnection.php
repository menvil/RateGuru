<?php

namespace App\Support\Database;

use Illuminate\Contracts\Config\Repository;
use PDO;

/**
 * Keeps a web worker's connection to PostgreSQL open from one page to the
 * next (docs/architecture/performance.md, "Warm web workers", with what it
 * saves): opening one takes time, and a new connection reads its tables'
 * descriptions anew, so the page's first queries are slow too.
 *
 * Only a PHP-FPM worker keeps one — a command and a queue worker hold theirs
 * for as long as they run as it is. Nothing of a page stays on it: a
 * transaction a page leaves open, by an error or a timeout, PHP rolls back as
 * the page ends, and the application sets nothing else on a connection — no
 * session setting, no advisory lock, no temporary table — and must not
 * start to. A worker that ends — a deploy's reload, a crash — closes its own;
 * one PostgreSQL closed is opened again as a page takes it
 * (KeptPostgresConnector).
 */
final class WebWorkerConnection
{
    private const string OPTIONS = 'database.connections.pgsql.options';

    public static function keepOpen(Repository $config, string $sapi = PHP_SAPI): void
    {
        if ($sapi !== 'fpm-fcgi') {
            return;
        }

        $config->set(self::OPTIONS, [PDO::ATTR_PERSISTENT => true] + (array) $config->get(self::OPTIONS, []));
    }
}
