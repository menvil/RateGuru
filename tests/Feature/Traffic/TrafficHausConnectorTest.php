<?php

use App\Actions\Traffic\ConnectTrafficApiAction;
use App\Actions\Traffic\SyncTrafficNetworkAction;
use App\Enums\TrafficConnectionStatus;
use App\Enums\TrafficConnector;
use App\Enums\TrafficConnectorFailure;
use App\Exceptions\Traffic\CannotManageTrafficException;
use App\Models\TrafficApiConnection;
use App\Models\TrafficCampaign;
use App\Models\TrafficSource;
use App\Models\TrafficSpendDay;
use App\Models\User;
use App\Services\Traffic\Connectors\ConnectorException;
use App\Services\Traffic\Connectors\ConnectorRegistry;
use App\Services\Traffic\Connectors\ConnectorSession;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * TrafficHaus is asked here as its documentation says to
 * (https://admin.traffichaus.com/api.php, "Advertiser Stats", read 25 December
 * 2026). It shows no answer: the refusal is the one a call without a key
 * gets, and the field that holds the cost is a guess.
 */

beforeEach(function () {
    // Ten in the evening of the 16th in California.
    $this->travelTo(CarbonImmutable::parse('2026-11-17 06:00:00'));
    Http::preventStrayRequests();
    Sleep::fake();
});

it('reads what each campaign cost on each day of the network’s, a campaign and a day at a time', function () {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::TrafficHaus, 'reporting_timezone' => 'America/Los_Angeles']);
    $connection = TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => TrafficConnector::TrafficHaus, 'credentials' => ['api_key' => 'k'], 'backfill_cursor' => null]);
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '11356']);
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '98764']);
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '11356,98764']);
    Http::fake(['admin.traffichaus.com/*' => fn (Request $request) => Http::response($request->data()['campaigns'] === '11356' && $request->data()['end_date'] === '2026-11-15' ? [['cost' => '4.2500']] : [])]);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBeNull()->spend_closed_through->toBe('2026-11-15')
        ->and(TrafficSpendDay::query()->sole())->campaign_id->toBe($campaign->id)->network_day->toBe('2026-11-15')->site_ref->toBe('')->zone_ref->toBe('')->amount->toBe('4.25000000')
        ->reported_clicks->toBeNull()->reported_impressions->toBeNull()
        ->and(collect(Http::recorded())->map(fn (array $pair): array => $pair[0]->data())->all())->toEqual(array_map(fn (array $asked): array => [
            'api_key' => 'k', 'start_date' => $asked[0], 'end_date' => $asked[0], 'campaigns' => $asked[1], 'group_by' => 'campaign', 'format' => '0',
        ], [['2026-11-16', '11356'], ['2026-11-16', '98764'], ['2026-11-15', '11356'], ['2026-11-15', '98764']]));
});

it('takes a key by the account’s last month, and refuses one TrafficHaus doesn’t know or whose costs can’t be read', function (array $answer, ?TrafficConnectorFailure $failure) {
    Http::fake(['admin.traffichaus.com/*' => Http::response($answer)]);
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::TrafficHaus]);
    $connect = fn (): TrafficApiConnection => app(ConnectTrafficApiAction::class)->connect(User::factory()->admin()->create(), $source, ['api_key' => 'k']);

    $failure === null
        ? expect($connect()->account_label)->toBe('TrafficHaus account')
        : expect($connect)->toThrow(CannotManageTrafficException::class, $failure->message());

    Http::assertSent(fn (Request $request): bool => $request->data()['start_date'] === '2026-10-17' && $request->data()['end_date'] === '2026-11-16' && ! isset($request->data()['campaigns']));
})->with([
    'its costs' => [[['cost' => '4.2500'], ['cost' => 0]], null],
    'nothing spent yet' => [[], null],
    // Sent with a 200, as every error of it.
    'a key it doesn’t know' => [['status' => ['code' => 'error', 'message' => 'Permission Denied']], TrafficConnectorFailure::Auth],
    'another error' => [['status' => ['code' => 'error', 'message' => 'Range too long']], TrafficConnectorFailure::Rejected],
    'costs under another name' => [[['total' => '4.2500']], TrafficConnectorFailure::UnexpectedResponse],
    'rows in an envelope' => [['data' => [['cost' => '4.2500']]], TrafficConnectorFailure::UnexpectedResponse],
]);

it('takes several rows of one campaign’s day for no answer to what it asked', function () {
    Http::fake(['admin.traffichaus.com/*' => Http::response([['cost' => '4.2500'], ['cost' => '1.0000']])]);

    expect(fn () => app(ConnectorRegistry::class)->connector(TrafficConnector::TrafficHaus)->spendForDay(new ConnectorSession(['api_key' => 'k']), '2026-11-15', ['11356']))
        ->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse));
});
