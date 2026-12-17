<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tells the browser how long the response took on the server, and how much of
 * that was the database (docs/architecture/performance.md, "Server timing").
 * The browser's developer tools show it, and a page's script can read it, so
 * what people wait for can be split into the server's part and the network's.
 */
final class SendServerTiming
{
    public const string HEADER = 'Server-Timing';

    public function handle(Request $request, Closure $next): Response
    {
        // The database's time is counted from here, not from when its connection opened: a worker kept alive between requests would add them up.
        $databaseBefore = DB::totalQueryDuration();
        $response = $next($request);

        $started = defined('LARAVEL_START') ? (float) LARAVEL_START : (float) $request->server('REQUEST_TIME_FLOAT', microtime(true));
        $app = max(0.0, (microtime(true) - $started) * 1000);
        $database = max(0.0, DB::totalQueryDuration() - $databaseBefore);

        $response->headers->set(self::HEADER, sprintf('app;dur=%.1f, db;dur=%.1f', $app, $database), false);

        return $response;
    }
}
