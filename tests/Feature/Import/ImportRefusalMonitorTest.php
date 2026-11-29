<?php

use App\Exceptions\Import\ImportFetchException;
use App\Exceptions\Import\ImportSiteRefusingException;
use App\Livewire\Feed\UploadPostForm;
use App\Models\User;
use App\Support\Import\ImportFetchPolicy;
use App\Support\Import\ImportHttpTransport;
use App\Support\Import\ImportRefusalMonitor;
use App\Support\Import\ImportTransportResponse;
use App\Support\Import\ResolvedImportTarget;
use App\Support\Import\SafeImportHttpClient;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    Exceptions::fake();
});

it('reports a site\'s refusal from the first link, with the link, each different link once', function () {
    $monitor = app(ImportRefusalMonitor::class);

    $monitor->record('https://www.instagram.com/p/one/', 'HTTP 429');
    // The same link again — a retry, another author — is reported once.
    $monitor->record('https://www.instagram.com/p/one/', 'HTTP 429');

    Exceptions::assertReported(fn (ImportSiteRefusingException $exception): bool => $exception->getMessage() === 'instagram.com refused https://www.instagram.com/p/one/ (HTTP 429); it may be blocking this server.');
    Exceptions::assertReportedCount(1);

    // Another link of the site within the same window: reported too, for
    // the error tracker to gather into the same issue.
    $monitor->record('https://instagram.com/p/two/', 'HTTP 403');

    Exceptions::assertReportedCount(2);
});

it('reports the link without its query, fragment or credentials', function () {
    app(ImportRefusalMonitor::class)->record('https://user:secret@cdn.example.com:8443/v/clip.mp4?token=abc#t=3', 'HTTP 403');

    Exceptions::assertReported(fn (ImportSiteRefusingException $exception): bool => $exception->getMessage() === 'cdn.example.com refused https://cdn.example.com:8443/v/clip.mp4 (HTTP 403); it may be blocking this server.');
});

it('reports a link quoted in the reason without its query, fragment or credentials too', function () {
    Log::spy();

    app(ImportRefusalMonitor::class)->record('https://x.com/a/status/1', 'ERROR: [twitter] 1: Unable to download https://user:secret@api.x.com/graphql/q?token=abc#f (HTTP Error 429: Too Many Requests)');

    Exceptions::assertReported(fn (ImportSiteRefusingException $exception): bool => $exception->getMessage() === 'x.com refused https://x.com/a/status/1 (ERROR: [twitter] 1: Unable to download https://api.x.com/graphql/q (HTTP Error 429: Too Many Requests)); it may be blocking this server.');
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => ! str_contains($context['reason'], 'token') && ! str_contains($context['reason'], 'secret'));
});

it('reports a link with parentheses in its path, quoted in the reason, without its query', function () {
    Log::spy();

    app(ImportRefusalMonitor::class)->record('https://x.com/a/status/1', 'ERROR: [twitter] 1: Unable to download https://api.x.com/graphql/q(foo)?token=abc (HTTP Error 429: Too Many Requests)');

    Exceptions::assertReported(fn (ImportSiteRefusingException $exception): bool => $exception->getMessage() === 'x.com refused https://x.com/a/status/1 (ERROR: [twitter] 1: Unable to download https://api.x.com/graphql/q(foo) (HTTP Error 429: Too Many Requests)); it may be blocking this server.');
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => ! str_contains($context['reason'], 'token'));
});

it('counts a refusal the transport raises itself, from a transfer that broke off after the site said no', function () {
    bindFakeHostResolver(['news.example.org' => ['93.184.216.40']]);
    app()->instance(ImportHttpTransport::class, new class implements ImportHttpTransport
    {
        public function get(ResolvedImportTarget $target, ImportFetchPolicy $policy): ImportTransportResponse
        {
            throw ImportFetchException::requestFailed($target->url, 429);
        }

        public function download(ResolvedImportTarget $target, ImportFetchPolicy $policy, string $path): ImportTransportResponse
        {
            throw ImportFetchException::requestFailed($target->url, 429);
        }
    });

    expect(fn () => app(SafeImportHttpClient::class)->get('https://news.example.org/story'))->toThrow(ImportFetchException::class);

    Exceptions::assertReported(fn (ImportSiteRefusingException $exception): bool => $exception->getMessage() === 'news.example.org refused https://news.example.org/story (HTTP 429); it may be blocking this server.');
    Exceptions::assertReportedCount(1);
});

it('sends nothing to anyone\'s notifications: the error tracker is where a refusal is read', function () {
    Notification::fake();
    User::factory()->admin()->create();

    app(ImportRefusalMonitor::class)->record('https://www.instagram.com/p/one/', 'HTTP 429');

    Notification::assertNothingSent();
});

it('waits for as many different links of one site as configured, should single refusals be too noisy', function () {
    config(['import.refusal_alert' => ['distinct_links' => 2, 'window_seconds' => 3600]]);
    $monitor = app(ImportRefusalMonitor::class);

    $monitor->record('https://www.instagram.com/p/one/', 'HTTP 429');
    $monitor->record('https://x.com/a/status/1', 'HTTP 429');

    Exceptions::assertNothingReported();

    $monitor->record('https://www.instagram.com/p/two/', 'HTTP 429');

    Exceptions::assertReportedCount(1);
});

it('tells the author a page the site refused is to be uploaded instead, and one the site says is not there that it cannot be imported, as no error of its own', function (int $status, string $message, array $reported) {
    bindFakeHostResolver(['news.example.org' => ['93.184.216.40']]);
    Http::fake(['news.example.org/*' => Http::response('', $status)]);

    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class)
        ->set('title', 'A story')
        ->set('importedImageUrl', 'https://news.example.org/story')
        ->call('submit')
        ->assertSet('submitError', __($message));

    // A refusal is reported once, by the monitor; the form reports nothing
    // of its own, and a page that is not there nothing at all.
    expect(array_map(get_class(...), Exceptions::reported()))->toBe($reported);
})->with([
    'too many requests' => [429, 'import.errors.site_refusing', [ImportSiteRefusingException::class]],
    'forbidden' => [403, 'import.errors.site_refusing', [ImportSiteRefusingException::class]],
    'not found' => [404, 'import.errors.unsupported', []],
    'gone' => [410, 'import.errors.unsupported', []],
]);
