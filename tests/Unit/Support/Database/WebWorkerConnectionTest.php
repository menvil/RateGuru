<?php

use App\Support\Database\WebWorkerConnection;
use Illuminate\Config\Repository;

/*
 * A web worker keeps its connection to PostgreSQL from one page to the next
 * (docs/architecture/performance.md, "Warm web workers"); a command, a queue
 * worker or a test opens its own, as before.
 */

it('keeps a web worker\'s connection to PostgreSQL open, beside the options the connection has', function () {
    $config = new Repository(['database' => ['connections' => [
        'pgsql' => ['driver' => 'pgsql', 'options' => [PDO::ATTR_TIMEOUT => 3]],
        'sqlite' => ['driver' => 'sqlite'],
    ]]]);

    WebWorkerConnection::keepOpen($config, 'fpm-fcgi');

    expect($config->get('database.connections.pgsql.options'))->toBe([PDO::ATTR_PERSISTENT => true, PDO::ATTR_TIMEOUT => 3])
        ->and($config->get('database.connections.sqlite'))->toBe(['driver' => 'sqlite']);
});

it('leaves a command\'s and a queue worker\'s connection as it is', function (string $sapi) {
    $config = new Repository(['database' => ['connections' => ['pgsql' => ['driver' => 'pgsql']]]]);

    WebWorkerConnection::keepOpen($config, $sapi);

    expect($config->get('database.connections.pgsql'))->toBe(['driver' => 'pgsql']);
})->with(['cli', 'cli-server', 'phpdbg']);
