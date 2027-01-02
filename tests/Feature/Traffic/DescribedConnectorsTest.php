<?php

use App\Enums\TrafficBlockLevel;
use App\Enums\TrafficCampaignDetail;
use App\Enums\TrafficConnector;
use App\Enums\TrafficConnectorFailure;
use App\Models\TrafficApiConnection;
use App\Services\Traffic\Connectors\ConnectorDescription;
use App\Services\Traffic\Connectors\ConnectorException;
use App\Services\Traffic\Connectors\ConnectorRegistry;
use App\Services\Traffic\Connectors\ConnectorSession;
use App\Services\Traffic\Connectors\EditsBlockLists;
use App\Services\Traffic\Connectors\ReadsBlockLists;
use App\Services\Traffic\Connectors\ReadsCampaigns;
use App\Services\Traffic\Connectors\ReadsImpressionsByCountry;
use App\Services\Traffic\Connectors\ReadsSpend;
use App\Services\Traffic\Connectors\ReplacesBlockLists;
use App\Services\Traffic\Connectors\TrafficNetworkConnector;
use App\Support\Observability\SensitiveDataRedactor;
use App\Support\Traffic\Presets\PresetSchema;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * What every connector owes the engine, whatever its network: each one the
 * configuration describes is held to it here, a new one with no test added.
 */

beforeEach(function () {
    // The days read below are of this month: some networks keep only the last two, and answer nothing for an older one.
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));
    Http::preventStrayRequests();
    Sleep::fake();
});

it('describes every connector there is, and only those, whole', function () {
    $config = config('traffic_presets');

    expect(PresetSchema::violations($config, []))->toBe([])
        ->and(collect($config['connectors'])->keys()->sort()->values()->all())
        ->toBe(collect(TrafficConnector::cases())->map(fn (TrafficConnector $connector): string => $connector->value)->sort()->values()->all());
});

it('has a class for the connector, which says what it blocks', function (TrafficConnector $connector) {
    $registry = app(ConnectorRegistry::class);
    $network = $registry->connector($connector);
    $levels = $registry->blockLevels($connector);
    $blocks = $network instanceof EditsBlockLists || $network instanceof ReplacesBlockLists;

    expect($network)->toBeInstanceOf(TrafficNetworkConnector::class)
        ->and($connector->label())->not->toBe('')
        ->and($levels)->toBe($blocks ? array_values(array_unique($levels, SORT_REGULAR)) : [])
        ->and($levels === [])->toBe(! $blocks)
        // One way or the other, never both.
        ->and($network instanceof EditsBlockLists && $network instanceof ReplacesBlockLists)->toBeFalse();
})->with(TrafficConnector::cases());

it('says how often a campaign’s list may be called about where it is written whole from what was last read, of one level, and nowhere else', function (TrafficConnector $connector) {
    $network = app(ConnectorRegistry::class)->connector($connector);
    $inTurns = $network instanceof ReplacesBlockLists && $network instanceof ReadsBlockLists;

    expect(ConnectorDescription::of($connector)->blockListsEveryMinutes !== null)->toBe($inTurns)
        ->and(! $inTurns || count($network->blockLevels()) === 1)->toBeTrue();
})->with(TrafficConnector::cases());

it('says what it reads of a campaign, and gives back nothing else', function (TrafficConnector $connector) {
    $network = app(ConnectorRegistry::class)->connector($connector);
    $listed = app(ConnectorRegistry::class)->campaignDetails($connector);

    if (! $network instanceof ReadsCampaigns) {
        expect($listed)->toBe([]);

        return;
    }

    // Read from its code, as no made-up answer has the shape of every network's: what it fills a NetworkCampaign with, each by its name.
    preg_match_all('/new NetworkCampaign(\((?:[^()]++|(?1))*\))/', php_strip_whitespace((string) (new ReflectionClass($network))->getFileName()), $made);
    $filled = [];

    foreach ($made[1] as $arguments) {
        // The calls within an argument have names of their own.
        preg_match_all('/(?<=[(,\s])([a-z]\w*):(?!:)/i', '('.preg_replace('/(\((?:[^()]++|(?1))*\))|(\[(?:[^\[\]]++|(?2))*\])/', '', substr($arguments, 1, -1)), $names);
        $filled = [...$filled, ...$names[1]];
    }

    $details = collect($filled)->map(fn (string $argument): ?TrafficCampaignDetail => match ($argument) {
        'id' => null,
        'bidModel', 'bidMobile', 'bidDesktop' => TrafficCampaignDetail::Bid,
        'dailyBudget' => TrafficCampaignDetail::DailyBudget,
        default => TrafficCampaignDetail::from($argument),
    })->filter()->unique()->sortBy('value')->values()->all();

    expect($filled)->toContain('id')
        ->and($listed)->not->toBe([])
        ->and(collect($listed)->sortBy('value')->values()->all())->toBe($details);
})->with(TrafficConnector::cases());

it('takes a key the network refuses for one refused, saying nothing the network said nor the key', function (TrafficConnector $connector, int $status) {
    [$session, $secrets] = typedSecrets($connector);
    Http::fake(['*' => Http::response(['code' => $status, 'message' => 'Go away, '.implode(' ', $secrets)], $status)]);

    expect(connectorFailure(fn () => app(ConnectorRegistry::class)->connector($connector)->verify($session), $secrets))->toBe(TrafficConnectorFailure::Auth);
})->with(TrafficConnector::cases())->with([401, 403]);

it('keeps what an administrator types to connect a network, and what is kept of it, out of the logs, whatever the network calls it', function (TrafficConnector $connector) {
    [$session, $secrets] = typedSecrets($connector);
    $logged = (string) json_encode(app(SensitiveDataRedactor::class)->redact(['secrets' => $session->credentials(), 'connection' => ['credentials' => $session->credentials()]]));

    expect($logged)->not->toContain('nobody-may-read')
        ->and(array_key_exists('credentials', (new TrafficApiConnection)->forceFill(['connector' => $connector, 'credentials' => $session->credentials()])->toArray()))->toBeFalse()
        ->and($secrets)->not->toBe([]);
})->with(TrafficConnector::cases());

it('reads nothing from a page that is no JSON', function (TrafficConnector $connector) {
    [$session, $secrets] = typedSecrets($connector);
    Http::fake(['*' => Http::response('<!doctype html><title>Log in</title>', 200, ['Content-Type' => 'text/html'])]);
    $network = app(ConnectorRegistry::class)->connector($connector);
    $reads = array_filter([
        fn () => $network->verify($session),
        $network instanceof ReadsSpend ? fn () => $network->spendForDay($session, '2026-11-16', ['555']) : null,
        $network instanceof ReadsImpressionsByCountry ? fn () => $network->impressionsByCountry($session, '2026-11-16', ['555']) : null,
        $network instanceof ReadsCampaigns ? fn () => $network->campaigns($session, ['555']) : null,
        ...array_map(fn (TrafficBlockLevel $level): Closure => fn () => $network->applyBlockDelta($session, '555', $level, ['777'], []), $network instanceof EditsBlockLists ? $network->blockLevels() : []),
        ...array_map(fn (TrafficBlockLevel $level): Closure => fn () => $network->replaceBlockList($session, '555', $level, ['777']), $network instanceof ReplacesBlockLists ? $network->blockLevels() : []),
    ]);

    foreach ($reads as $read) {
        expect(connectorFailure($read, $secrets))->toBe(TrafficConnectorFailure::UnexpectedResponse);
    }
})->with(TrafficConnector::cases());

it('turns a call that never got through into its reason alone, never the address it was made to', function (TrafficConnector $connector, string $said, TrafficConnectorFailure $failure) {
    [$session, $secrets] = typedSecrets($connector);
    Http::fake(fn () => throw new ConnectionException($said.' for https://network.example/?key='.implode('&', $secrets)));

    expect(connectorFailure(fn () => app(ConnectorRegistry::class)->connector($connector)->verify($session), $secrets))->toBe($failure);
})->with(TrafficConnector::cases())->with([
    'slow' => ['cURL error 28: Operation timed out', TrafficConnectorFailure::Timeout],
    'down' => ['cURL error 7: Failed to connect', TrafficConnectorFailure::Unavailable],
]);

/**
 * A session with something typed for each secret the connector asks for, and
 * — for a network that signs in — a session of an hour.
 *
 * @return array{0: ConnectorSession, 1: list<string>}
 */
function typedSecrets(TrafficConnector $connector): array
{
    $secrets = collect(ConnectorDescription::of($connector)->credentials)->mapWithKeys(fn (array $credential): array => [$credential['key'] => 'nobody-may-read-'.$credential['key']])->all();

    return [new ConnectorSession([...$secrets, 'session_token' => 'nobody-may-read-the-session', 'session_expires_at' => now()->addHour()->toIso8601String()]), [...array_values($secrets), 'nobody-may-read-the-session']];
}

/**
 * The reason a call failed for, its exception holding none of the secrets
 * nor another exception that might.
 *
 * @param  list<string>  $secrets
 */
function connectorFailure(Closure $call, array $secrets): ?TrafficConnectorFailure
{
    try {
        $call();
    } catch (ConnectorException $exception) {
        expect($exception->getPrevious())->toBeNull()
            ->and($exception->getMessage())->toBe($exception->failure->message());

        foreach ($secrets as $secret) {
            expect((string) $exception)->not->toContain($secret);
        }

        return $exception->failure;
    }

    return null;
}
