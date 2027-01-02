<?php

use App\Actions\Analytics\RefreshAnalyticsDayAction;
use App\Actions\Analytics\RefreshAnalyticsGameCellsAction;
use App\Actions\Analytics\RefreshAnalyticsMomentsAction;
use App\Actions\Auth\ScreenRegistrationAction;
use App\Actions\Engagement\RecordEngagementFactAction;
use App\Actions\Games\ApplyGameTrafficAction;
use App\Actions\Games\ChangeGameStatusAction;
use App\Actions\Games\CreateContentSetAction;
use App\Actions\Games\PublishGameVersionAction;
use App\Actions\Media\SaveMediaStoreAction;
use App\Actions\Push\CreatePushKeysAction;
use App\Actions\Push\PlanDailyPushesAction;
use App\Actions\Push\SetPushModeAction;
use App\Actions\Rating\SaveRatingScaleAction;
use App\Actions\Settings\UpdateProjectLocaleSettingsAction;
use App\Actions\Studio\ApplyStudioDiscussionGenerationAction;
use App\Actions\Studio\ApproveStudioPlanAction;
use App\Actions\Studio\DispatchDueStudioActionsAction;
use App\Actions\Studio\RequestStudioDiscussionGenerationAction;
use App\Actions\Studio\RequestStudioImageAnalysisAction;
use App\Actions\Studio\RequestStudioSampleImportAction;
use App\Actions\Studio\SaveStudioDiscussionTreeAction;
use App\Actions\Studio\SaveStudioVotesAction;
use App\Actions\Studio\UpdateStudioPlanAction;
use App\Actions\Traffic\LinkAccountBrowserAction;
use App\Actions\Traffic\SaveTrafficPricesAction;
use App\Actions\Translations\AskAboutSiteTextAction;
use App\Actions\Translations\ReadProjectTranslationGenerationAction;
use App\Actions\Translations\StartProjectTranslationGenerationAction;
use App\Actions\Translations\SuggestSiteTextChangeAction;
use App\Actions\Translations\UpdateProjectTranslationAction;
use App\Data\Studio\SavedStudioDiscussion;
use App\Data\Studio\SavedStudioVotes;
use App\Data\Studio\StudioDiscussionData;
use App\Data\Studio\StudioDiscussionGenerationData;
use App\Data\Studio\StudioDiscussionNodeData;
use App\Data\Studio\StudioPlanData;
use App\Data\Studio\StudioVoteData;
use App\Data\Studio\StudioVotesData;
use App\Enums\AccountSignupMethod;
use App\Enums\AccountSignupPlace;
use App\Enums\AnalyticsStep;
use App\Enums\BuiltInGoal;
use App\Enums\CommentStatus;
use App\Enums\EngagementSignal;
use App\Enums\FunnelOrder;
use App\Enums\FunnelStepType;
use App\Enums\FunnelWindow;
use App\Enums\GameAccountOutcome;
use App\Enums\GameAttemptStatus;
use App\Enums\GameAudience;
use App\Enums\GameEventType;
use App\Enums\GameFlowStepType;
use App\Enums\GameStatus;
use App\Enums\GameVersionStatus;
use App\Enums\MediaKind;
use App\Enums\MediaResizeMode;
use App\Enums\MediaStatus;
use App\Enums\MediaStoreProvider;
use App\Enums\MediaTool;
use App\Enums\MediaType;
use App\Enums\MediaVariantName;
use App\Enums\MediaVisibility;
use App\Enums\PostStatus;
use App\Enums\PushKind;
use App\Enums\PushMode;
use App\Enums\ReportStatus;
use App\Enums\StudioActionStatus;
use App\Enums\StudioActionType;
use App\Enums\StudioDiscussionGenerationMode;
use App\Enums\StudioPlanPublicationMode;
use App\Enums\TrafficChannel;
use App\Enums\TrafficDevice;
use App\Enums\TrafficEvent;
use App\Enums\TrafficPostbackSkip;
use App\Enums\TrafficPostbackStatus;
use App\Enums\TrafficSpendOrigin;
use App\Enums\VoteType;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Exceptions\Studio\CannotManageStudioPlanException;
use App\Exceptions\Translations\CannotGenerateTranslationsException;
use App\Exceptions\Translations\CannotSuggestSiteTextChangeException;
use App\Filament\Pages\Analytics\AnalyticsReadCache;
use App\Filament\Support\ReportPeriodMemory;
use App\Jobs\Studio\AnalyzeStudioPlanImageJob;
use App\Jobs\Studio\ExecuteStudioActionJob;
use App\Jobs\Studio\GenerateStudioDiscussionJob;
use App\Jobs\Studio\ReadStudioSampleImportPieceJob;
use App\Jobs\Translations\GenerateProjectTranslationChunkJob;
use App\Livewire\Admin\StudioPlanDiscussionEditor;
use App\Livewire\Admin\StudioPlanDiscussionVotesEditor;
use App\Livewire\Admin\StudioPlanPostVotesEditor;
use App\Livewire\Admin\StudioPlanTextSuggestionsCard;
use App\Livewire\Games\PlayGame;
use App\Models\AccountAttribution;
use App\Models\AccountBrowser;
use App\Models\AnalyticsDirtyGameDay;
use App\Models\AnalyticsGameCell;
use App\Models\AnalyticsMoment;
use App\Models\AnalyticsRollupState;
use App\Models\Category;
use App\Models\Comment;
use App\Models\EngagementChallenge;
use App\Models\EngagementFact;
use App\Models\EngagementLadderStep;
use App\Models\EngagementXpRule;
use App\Models\Funnel;
use App\Models\Game;
use App\Models\GameAnswer;
use App\Models\GameAssignment;
use App\Models\GameAttempt;
use App\Models\GameContentSet;
use App\Models\GameEmailCapture;
use App\Models\GameEvent;
use App\Models\GameFlow;
use App\Models\GameFlowStep;
use App\Models\GameResultProfile;
use App\Models\GameRound;
use App\Models\GameRoundOption;
use App\Models\GameRoundPersonaPick;
use App\Models\GameTrafficPeriod;
use App\Models\GameVersion;
use App\Models\GameVersionContentSet;
use App\Models\MediaAsset;
use App\Models\MediaStore;
use App\Models\MediaVariant;
use App\Models\PersonaProfile;
use App\Models\Post;
use App\Models\PostRatingTotal;
use App\Models\PostVote;
use App\Models\ProjectSettings;
use App\Models\ProjectTranslationSource;
use App\Models\PushDelivery;
use App\Models\PushMessage;
use App\Models\PushSetting;
use App\Models\PushSubscription;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Models\RatingScale;
use App\Models\RatingVote;
use App\Models\Report;
use App\Models\SiteTextSuggestion;
use App\Models\StudioAction;
use App\Models\StudioPlan;
use App\Models\StudioPlanDiscussionGeneration;
use App\Models\StudioPlanImageAnalysis;
use App\Models\StudioPlanTextGeneration;
use App\Models\StudioSample;
use App\Models\StudioSampleImport;
use App\Models\Tag;
use App\Models\TrafficCampaign;
use App\Models\TrafficChanceRun;
use App\Models\TrafficConversion;
use App\Models\TrafficGoalChance;
use App\Models\TrafficPostback;
use App\Models\TrafficPostbackRule;
use App\Models\TrafficPriceSet;
use App\Models\TrafficSetting;
use App\Models\TrafficSource;
use App\Models\TrafficSpendDay;
use App\Models\TrafficSpendDayCountry;
use App\Models\TrafficStepChance;
use App\Models\TrafficVisit;
use App\Models\TrafficVisitPost;
use App\Models\TrafficVisitStay;
use App\Models\TranslationAiProviderCall;
use App\Models\User;
use App\Models\UserActivityDay;
use App\Models\WaitingVote;
use App\Queries\Analytics\AnalyticsRollupGate;
use App\Queries\Games\GameDraftQuery;
use App\Queries\Games\GameTrafficQuery;
use App\Services\Media\AvifEncoding;
use App\Services\Media\Classification\ClassificationInput;
use App\Services\Media\Classification\ClassificationResult;
use App\Services\Media\Classification\MediaContentClassifier;
use App\Services\Media\Exceptions\MediaToolTimedOutException;
use App\Services\Media\GeneratedMediaVariant;
use App\Services\Media\ImageVariantProcessor;
use App\Services\Media\MediaLocation;
use App\Services\Media\MediaReferenceChecker;
use App\Services\Media\MediaStorage;
use App\Services\Media\MediaStoreDisks;
use App\Services\Media\MediaStoreRequest;
use App\Services\Media\MediaToolResult;
use App\Services\Media\MediaToolRunner;
use App\Services\Media\MediaVariantSpecification;
use App\Services\Media\NormalizedImage;
use App\Services\Media\StoredMedia;
use App\Services\Media\VideoProbeResult;
use App\Support\Analytics\AnalyticsFilter;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Analytics\AnalyticsSource;
use App\Support\Analytics\AnalyticsVisitRow;
use App\Support\Analytics\CampaignKey;
use App\Support\Analytics\Funnels\FunnelAudience;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Analytics\Funnels\FunnelStep;
use App\Support\Analytics\JourneyTimeline;
use App\Support\Assets\InlineStyles;
use App\Support\Auth\GoogleIdTokenVerifier;
use App\Support\Auth\GoogleSignInButton;
use App\Support\Auth\RecentConfirmation;
use App\Support\Auth\RegistrationFormStamp;
use App\Support\Engagement\Conditions\EngagementCondition;
use App\Support\Engagement\EngagementSubject;
use App\Support\Engagement\StreakSettings;
use App\Support\Games\Drafts\ContentSetReport;
use App\Support\Games\Flow\FlowStepDraft;
use App\Support\Games\Flow\GameFlowValidator;
use App\Support\Games\Publishing\VersionSnapshotBuilder;
use App\Support\Games\Results\ResultProfileCoverage;
use App\Support\Games\Snapshot\GameVersionSnapshot;
use App\Support\Games\Traffic\TrafficScope;
use App\Support\Geo\GeoDatabaseLocator;
use App\Support\Geo\Networks\AddressRanges;
use App\Support\Geo\Networks\HostingAsnList;
use App\Support\Import\Dns\HostResolver;
use App\Support\Import\ImportFetchPolicy;
use App\Support\Import\ImportHttpTransport;
use App\Support\Import\ImportTransportResponse;
use App\Support\Import\ResolvedImportTarget;
use App\Support\LiveUpdates\LiveUpdates;
use App\Support\Locale\LanguagePrefix;
use App\Support\Locale\LanguageRules;
use App\Support\Locale\LocaleManager;
use App\Support\Media\ImageUploadStorer;
use App\Support\Media\MediaAssetCreator;
use App\Support\Media\MediaStoreDraft;
use App\Support\Push\Base64Url;
use App\Support\Push\P256;
use App\Support\Seo\AdultContent;
use App\Support\Seo\SearchableEditions;
use App\Support\Settings\PresetSettingsBuilder;
use App\Support\Settings\ProjectSettingsManager;
use App\Support\Studio\StudioBoostThread;
use App\Support\Studio\StudioExecutionSwitch;
use App\Support\StudioAi\StudioClock;
use App\Support\StudioAi\StudioSampleFile;
use App\Support\Traffic\Capture\ArrivalToken;
use App\Support\Traffic\Capture\TrafficArrival;
use App\Support\TranslationEngine\Contracts\TranslationProvider;
use App\Support\TranslationEngine\Data\TranslationBatchRequest;
use App\Support\TranslationEngine\Data\TranslationItem;
use App\Support\TranslationEngine\Data\TranslationProviderCall;
use App\Support\TranslationEngine\Data\TranslationProviderLimits;
use App\Support\TranslationEngine\Data\TranslationProviderResponse;
use App\Support\TranslationEngine\Enums\TranslationDataClassification;
use App\Support\TranslationEngine\Enums\TranslationErrorCode;
use App\Support\TranslationEngine\Exceptions\TranslationProviderException;
use App\Support\Translations\Generation\ProjectTranslationGenerationPlan;
use App\Support\Translations\Generation\ProjectTranslationSourceFingerprint;
use App\Support\Translations\SiteText;
use App\Support\Translations\SiteTextCatalog;
use App\Support\Translations\TranslationCatalogInspector;
use Carbon\CarbonImmutable;
use Database\Factories\StudioPlanImageAnalysisFactory;
use Database\Factories\StudioPlanTextGenerationFactory;
use Database\Seeders\GamesDemoSeeder;
use Dom\Element;
use Dom\HTMLDocument;
use Firebase\JWT\JWT;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware as GuzzleMiddleware;
use Illuminate\Cache\ArrayStore;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Laravel\Nightwatch\Events\IngestingEvents as NightwatchIngestingEvents;
use Laravel\Socialite\Two\User as SocialiteUser;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Monolog\Handler\TestHandler;
use Pest\Browser\Playwright\Client;
use Pest\Browser\ServerManager;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\ExpectationFailedException;
use Sentry\ClientBuilder as SentryClientBuilder;
use Sentry\Event as SentryEvent;
use Sentry\EventType as SentryEventType;
use Sentry\Laravel\Integration as SentryLaravelIntegration;
use Sentry\State\HubInterface as SentryHubInterface;
use Sentry\Transport\Result as SentryTransportResult;
use Sentry\Transport\ResultStatus as SentryResultStatus;
use Sentry\Transport\TransportInterface as SentryTransportInterface;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;
use Tests\Browser\Support\TimeLimitedPlaywrightConnection;
use Tests\Fixtures\S3InMemory;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature', 'Browser');

// Feature tests assert on the HTML the server renders, never on the compiled
// CSS and JavaScript it links to, so they render the page without Vite: no
// manifest has to be built first, and their CI jobs need not wait for one. The
// Browser suite is the one that loads the built assets in a real browser, and
// it still renders through Vite.
pest()->beforeEach(function (): void {
    $this->withoutVite();
})->in('Feature');

// Demo seeders seed mt_rand() so that every run draws the same people. Faker
// seeds it anew, at random, whenever one of its generators is freed, and the
// one an earlier test left behind can be freed while a seeder is drawing: it
// is freed before the test begins instead.
pest()->beforeEach(function (): void {
    gc_collect_cycles();
})->in('Feature/Seeders');

// A Browser test fails on any JavaScript error any page it opened raised,
// whether or not it asserts on that page: see watchBrowserJavaScriptErrors().
// The server the browser talks to is kept from corrupting a reused connection:
// see keepBodilessResponsesOffKeepAliveConnections(); and from handing one
// request what another left behind: see forgetRequestStateAfterEachRequest().
// Nothing asked of the browser waits forever: see limitBrowserActions().
// Where each worker is, for a run that hangs: see traceBrowserTest().
pest()->beforeEach(function (): void {
    traceBrowserTest('start '.static::class.'::'.$this->name().' '.$this->dataName());
    limitBrowserActions();
    keepBodilessResponsesOffKeepAliveConnections($this->app);
    forgetRequestStateAfterEachRequest($this->app);
    $this->browserJavaScriptErrors = watchBrowserJavaScriptErrors($this->app);
})->afterEach(function (): void {
    try {
        assertNoBrowserJavaScriptErrors($this->browserJavaScriptErrors);
    } finally {
        traceBrowserTest('end');
    }
})->in('Browser');

/**
 * A HostResolver test double that never touches real DNS — shared by every
 * Import test file that needs UrlImportValidator to resolve a hostname to a
 * specific IP without depending on that hostname actually existing on the
 * public internet. See the block comment above the image-marker helpers for
 * why a bare function/class needed by more than one test file has to live
 * here rather than in any single one of them (Pest's --parallel runner
 * assigns whole files to separate workers).
 */
final class FakeHostResolver implements HostResolver
{
    /**
     * @param  array<string, list<string>>  $hostToIps
     */
    public function __construct(private readonly array $hostToIps) {}

    public function resolve(string $host): array
    {
        return $this->hostToIps[$host] ?? [];
    }
}

/**
 * Binds a FakeHostResolver so UrlImportValidator (and everything built on
 * it — SafeImportHttpClient, the import adapters/actions/Livewire
 * components) never performs a real DNS lookup in tests. Defaults cover the
 * handful of hostnames the wider Import test suite fetches through
 * Http::fake(); pass $extraHostToIps to add or override entries for a
 * specific test.
 *
 * @param  array<string, list<string>>  $extraHostToIps
 */
function bindFakeHostResolver(array $extraHostToIps = []): void
{
    $defaults = [
        'example.com' => ['93.184.216.34'],
        'cdn.example.com' => ['93.184.216.35'],
        'www.instagram.com' => ['157.240.2.174'],
    ];

    app()->instance(HostResolver::class, new FakeHostResolver($extraHostToIps + $defaults));
}

/** Makes these the sites the administrators blocked links from, as Project settings keeps them. */
function blockImportsFrom(string ...$domains): void
{
    $settings = ProjectSettings::query()->first();
    $settings !== null
        ? $settings->update(['blocked_import_domains' => $domains])
        : ProjectSettings::factory()->create(['blocked_import_domains' => $domains]);
    app(ProjectSettingsManager::class)->flush();
}

/**
 * A loopback HTTP server (PHP's built-in one on 127.0.0.1, a free port) whose
 * router answers by `?mode=`: echo the Host header, stream without end, send
 * past a cap and then hold the connection, start a short answer and then hold
 * the connection, send an oversized Content-Length, or sleep. The only way to exercise real curl end to end — the pin, on_headers
 * and the progress abort — which Http::fake() bypasses entirely: the import
 * transport and the postback deliverer both test against it.
 *
 * @return array{0: resource, 1: int, 2: string} process handle, port, docroot
 */
function startLoopbackFixtureServer(): array
{
    $docroot = sys_get_temp_dir().'/import-transport-fixture-'.uniqid('', true);
    mkdir($docroot, 0o755, true);

    file_put_contents($docroot.'/router.php', <<<'PHP'
<?php
$mode = $_GET['mode'] ?? 'echo';

switch ($mode) {
    case 'echo':
        header('Content-Type: text/plain');
        echo 'Host header seen: ' . ($_SERVER['HTTP_HOST'] ?? '(none)');
        break;

    case 'big-stream':
        header('Content-Type: application/octet-stream');
        $chunk = str_repeat('A', 65536);
        for ($i = 0; $i < 100000; $i++) { // ~6.5 GB if never aborted
            echo $chunk;
            if (connection_aborted()) {
                exit;
            }
            flush();
        }
        break;

    case 'stalled-oversized-stream':
        header('Content-Type: application/octet-stream');
        echo str_repeat('A', 300000);
        flush();
        sleep(20);
        break;

    case 'stalled-short-answer':
        header('Content-Type: text/plain');
        header('Content-Length: 100');
        echo 'OK';
        flush();
        sleep(20);
        break;

    case 'oversized-content-length':
        header('Content-Length: 999999999');
        header('Content-Type: application/octet-stream');
        echo str_repeat('A', 1024);
        flush();
        sleep(20);
        break;

    case 'oversized-content-length-error':
        http_response_code(500);
        header('Content-Length: 999999999');
        header('Content-Type: text/html');
        echo str_repeat('A', 1024);
        flush();
        sleep(20);
        break;

    case 'sleep-forever':
        sleep(30);
        echo 'done';
        break;

    default:
        http_response_code(404);
}
PHP);

    // Binding a probe socket to port 0 asks the OS to hand back a genuinely
    // free ephemeral port, closed immediately after -- unlike random_int()
    // over a fixed range, this can't collide with something else already
    // listening on the machine (another test worker, a local dev service).
    $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

    if ($probe === false) {
        throw new RuntimeException("Failed to reserve a loopback port: {$errstr}");
    }

    $port = (int) explode(':', stream_socket_get_name($probe, false))[1];
    fclose($probe);

    // stdout/stderr redirected to /dev/null rather than pipes: nothing in
    // this fixture ever reads from $pipes, and the built-in server writes
    // an access-log line per request to stderr -- left as pipes, that
    // output would sit in the OS pipe buffer until it fills and the child
    // process blocks trying to write more, hanging the fixture instead of
    // just discarding output nothing needs.
    $process = proc_open(
        [PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $docroot],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
    );

    if ($process === false) {
        throw new RuntimeException('Failed to start the loopback fixture server.');
    }

    // Give the built-in server a moment to bind before the first request.
    $deadline = microtime(true) + 3.0;

    while (microtime(true) < $deadline) {
        $conn = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);

        if ($conn !== false) {
            fclose($conn);

            return [$process, $port, $docroot];
        }

        usleep(50_000);
    }

    throw new RuntimeException('Loopback fixture server never started listening.');
}

function stopLoopbackFixtureServer(array $server): void
{
    [$process, , $docroot] = $server;

    proc_terminate($process);
    proc_close($process);

    // Best-effort — this is a throwaway temp docroot, not user data.
    @unlink($docroot.'/router.php');
    @rmdir($docroot);
}

/**
 * An ImportHttpTransport test double that returns a scripted sequence of
 * responses (one per call to get()) and records every ResolvedImportTarget
 * it was actually invoked with — shared by every SafeImportHttpClient-level
 * test that needs precise, per-hop control over what the "network" returns
 * without going through Http::fake() (which bypasses PinnedImportHttpTransport
 * entirely and can't simulate hop-by-hop transport behavior). A scripted
 * entry may be an ImportTransportResponse, or a Closure(ResolvedImportTarget,
 * ImportFetchPolicy): ImportTransportResponse for a hop that needs to throw
 * (e.g. simulating a connect timeout on one specific hop).
 */
final class ScriptedImportHttpTransport implements ImportHttpTransport
{
    /** @var list<ResolvedImportTarget> */
    public array $calls = [];

    /**
     * @param  list<ImportTransportResponse|Closure>  $responses
     */
    public function __construct(private array $responses) {}

    public function get(ResolvedImportTarget $target, ImportFetchPolicy $policy): ImportTransportResponse
    {
        $this->calls[] = $target;

        $next = array_shift($this->responses);

        if ($next === null) {
            throw new RuntimeException('ScriptedImportHttpTransport: no more scripted responses.');
        }

        if ($next instanceof Closure) {
            return $next($target, $policy);
        }

        return $next;
    }

    /**
     * The same script, for a download: the response's body is written to
     * $path (a redirect's too, as a sink would, and the next hop's replaces
     * it), and the response handed back carries none.
     */
    public function download(ResolvedImportTarget $target, ImportFetchPolicy $policy, string $path): ImportTransportResponse
    {
        $response = $this->get($target, $policy);
        file_put_contents($path, $response->body);

        return new ImportTransportResponse($response->status, $response->headers, '');
    }
}

/**
 * The single committed source of truth for which infrastructure CLIs must
 * stay executable — also read (independently, at runtime) by both
 * deploy-staging.yml and release.yml, so the allowlist enforced by
 * InfrastructureScriptExecutableModesTest, DeployStagingWorkflowTest and
 * ProductionReleaseWorkflowTest can never drift from what the artifact-build
 * workflows actually verify.
 *
 * @return list<string>
 */
function requiredCliManifestNames(): array
{
    $manifestPath = base_path('infrastructure/config/required-clis.txt');
    $contents = file_get_contents($manifestPath);

    if ($contents === false) {
        throw new RuntimeException("could not read the required-CLI manifest: {$manifestPath}");
    }

    $lines = preg_split('/\R/', $contents);

    return array_values(array_filter(array_map('trim', $lines), fn (string $line): bool => $line !== ''));
}

/** WCAG 2 relative luminance of a #rrggbb colour. */
function wcagRelativeLuminance(string $hex): float
{
    $channels = array_map(function (string $pair): float {
        $channel = hexdec($pair) / 255;

        return $channel <= 0.04045 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4;
    }, str_split(ltrim($hex, '#'), 2));

    return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
}

/** WCAG 2 contrast ratio between two #rrggbb colours. */
function wcagContrastRatio(string $foreground, string $background): float
{
    $lighter = max(wcagRelativeLuminance($foreground), wcagRelativeLuminance($background));
    $darker = min(wcagRelativeLuminance($foreground), wcagRelativeLuminance($background));

    return ($lighter + 0.05) / ($darker + 0.05);
}

/*
|--------------------------------------------------------------------------
| Scope guards: what a change added, and what it deliberately did not
|--------------------------------------------------------------------------
|
| A scope guard answers two questions about one body of work: does the end
| state look the way it should, and did this branch stay inside its own
| boundary. The second half needs a diff, so these helpers resolve the
| revision a branch is measured against and read files as of it.
|
| They live here, once, because every guard needs the identical answer.
| Copies of them drifted apart across three separate guard files before this.
*/

/**
 * Every operational file a rejected architecture could sneak back into.
 *
 * @return list<string>
 */
function operationalFiles(): array
{
    $configFiles = [];

    $tree = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(base_path('infrastructure/config'), FilesystemIterator::SKIP_DOTS),
    );

    foreach ($tree as $entry) {
        if ($entry->isFile()) {
            $configFiles[] = $entry->getPathname();
        }
    }

    return array_values(array_filter(array_merge(
        glob(base_path('.github/workflows/*.yml')) ?: [],
        glob(base_path('.github/actions/*/action.yml')) ?: [],
        glob(base_path('infrastructure/scripts/*')) ?: [],
        $configFiles,
    ), 'is_file'));
}

/**
 * What no operational file may say, so recovery and restore never automate DNS
 * or a CDN: a DNS provider's or CDN's name, a DNS record API, a forced
 * certificate renewal. The scope guards of recovery and restore ask it of
 * every file of operationalFiles().
 *
 * One file is let off one word: infrastructure/config/trusted-proxies.json
 * names cloudflare as the proxy whose published, read-only lists of address
 * ranges Nginx trusts its header from, and those lists' addresses. It changes
 * no DNS and calls no API, and the scripts that read it never name the
 * provider themselves: they take it, and its addresses, from that file. Every
 * other word stays forbidden in it too.
 *
 * @return list<string>
 */
function operationalFileForbiddenWords(string $path): array
{
    $words = ['cloudflare', 'route53', 'dns_record', 'certbot --force-renewal'];

    if (realpath($path) === realpath(base_path('infrastructure/config/trusted-proxies.json'))) {
        return array_values(array_diff($words, ['cloudflare']));
    }

    return $words;
}

/**
 * Is this run measuring a `develop → main` promotion?
 *
 * Every diff-based scope guard asks "what did THIS change touch", and answers it
 * by diffing against the base. That question only has a meaning when the base is
 * the branch the work was cut from. A promotion into `main` compares against a
 * branch hundreds of commits behind, so the "change" becomes the whole history
 * of develop and the guards report everything as newly touched — which is a
 * property of the comparison, not a defect in the code.
 *
 * Those guards already skip when there is no base at all (a push event). A
 * promotion is the same situation for the same reason, so it resolves to no base
 * and they skip identically, rather than each guard needing to know about it.
 */
function branchIsPromotionToMain(): bool
{
    return getenv('GITHUB_BASE_REF') === 'main';
}

/**
 * The revision this branch is measured against: the pull request's own base
 * commit in CI, `origin/develop` locally, or null when neither is available —
 * which a promotion into `main` also resolves to, see above.
 */
function branchBaseRevision(): ?string
{
    if (branchIsPromotionToMain()) {
        return null;
    }

    $baseSha = getenv('BASE_SHA');

    if (is_string($baseSha) && $baseSha !== '' && gitSucceeds(['cat-file', '-e', $baseSha.'^{commit}'])) {
        return $baseSha;
    }

    return gitSucceeds(['rev-parse', '--verify', 'origin/develop']) ? 'origin/develop' : null;
}

/**
 * @param  list<string>  $arguments
 */
function gitSucceeds(array $arguments): bool
{
    // Every argument is escaped individually: BASE_SHA is an environment
    // value and this runs through a shell.
    $command = 'cd '.escapeshellarg(base_path()).' && git '
        .implode(' ', array_map('escapeshellarg', $arguments))
        .' >/dev/null 2>&1; echo $?';

    return trim((string) shell_exec($command)) === '0';
}

/** @return list<string> */
function branchChangedFiles(): array
{
    $baseline = trim((string) shell_exec(
        'cd '.escapeshellarg(base_path()).' && git diff --name-only '
            .escapeshellarg((string) branchBaseRevision()).' HEAD 2>/dev/null'
    ));

    return $baseline === '' ? [] : explode("\n", $baseline);
}

/**
 * The changed files whose CODE actually changed — a file this branch touched
 * only in comments is not in the list.
 *
 * The "these files stay untouched" guards exist to protect behaviour: a script
 * accepted on real hardware must not be quietly edited by a later slice. What
 * they are not for is freezing prose. A repository-wide comment cleanup
 * legitimately rewrites a line in `backup` or `common` without changing a
 * single thing either one does, and a guard that fires on that is measuring
 * bytes where it means to measure behaviour — which trains people to widen it,
 * and then it stops catching the real edit too.
 *
 * @return list<string>
 */
function branchChangedCodeFiles(): array
{
    return array_values(array_filter(
        branchChangedFiles(),
        static function (string $path): bool {
            $diff = branchFileDiff($path);
            $changed = array_merge($diff['added'], $diff['removed']);

            return $changed !== [] && sourceCodeLines($changed) !== [];
        },
    ));
}

/**
 * The lines that are not blank and not a whole-line comment.
 *
 * Deliberately only `#` and `//`. A leading `*` is a comment continuation in
 * PHP but a `case` arm in shell, and every file these guards protect is a
 * shell script or a `#`-commented config — so treating `*` as prose here would
 * hide exactly the kind of change they exist to catch.
 *
 * @param  list<string>  $lines
 * @return list<string>
 */
function sourceCodeLines(array $lines): array
{
    return array_values(array_filter(
        array_map('trim', $lines),
        static fn (string $line): bool => $line !== ''
            && ! str_starts_with($line, '#')
            && ! str_starts_with($line, '//'),
    ));
}

/**
 * The lines this branch adds to, and removes from, one file.
 *
 * `-U0` so the hunks carry no context: every `+` really is an addition. This is
 * what lets a scope guard say "exactly this much changed, and nothing else"
 * about a file it deliberately touches, instead of the blunter "this file did
 * not change at all".
 *
 * @return array{added: list<string>, removed: list<string>}
 */
function branchFileDiff(string $path): array
{
    $diff = (string) shell_exec(
        'cd '.escapeshellarg(base_path()).' && git diff -U0 '
            .escapeshellarg((string) branchBaseRevision()).' HEAD -- '.escapeshellarg($path).' 2>/dev/null'
    );

    $added = [];
    $removed = [];

    foreach (explode("\n", $diff) as $line) {
        if (str_starts_with($line, '+++') || str_starts_with($line, '---')) {
            continue;
        }

        if (str_starts_with($line, '+')) {
            $added[] = mb_substr($line, 1);
        } elseif (str_starts_with($line, '-')) {
            $removed[] = mb_substr($line, 1);
        }
    }

    return ['added' => $added, 'removed' => $removed];
}

/**
 * One file as this branch has it committed.
 *
 * These guards describe the branch, not the working tree — that is what a diff
 * against the base measures, and what CI reviews. Reading the file from HEAD
 * too keeps both halves of an assertion talking about the same thing, instead
 * of comparing a committed diff against uncommitted edits.
 */
function committedFile(string $path): string
{
    return (string) shell_exec(
        'cd '.escapeshellarg(base_path()).' && git show HEAD:'.escapeshellarg($path).' 2>/dev/null'
    );
}

/**
 * One file as the base revision has it, so a diff-bounded guard can say where a
 * REMOVED line used to live, not only where an added one landed.
 */
function baseRevisionFile(string $path): string
{
    return (string) shell_exec(
        'cd '.escapeshellarg(base_path()).' && git show '
            .escapeshellarg((string) branchBaseRevision().':'.$path).' 2>/dev/null'
    );
}

/**
 * The body of one shell function, so an ordering assertion is about what
 * actually runs rather than about where things happen to be declared. Every one
 * of these scripts defines its helpers above its pipeline, so a whole-file
 * position comparison would routinely say the opposite of the truth.
 */
function shellFunctionBody(string $source, string $name): string
{
    $start = mb_strpos($source, "\n{$name}() {\n");

    expect($start)->not->toBeFalse("{$name} is not defined");

    $end = mb_strpos($source, "\n}\n", $start);

    expect($end)->not->toBeFalse("{$name} has no closing brace");

    return mb_substr($source, $start, $end - $start);
}

/**
 * One source file with its comment and blank lines removed, so a
 * forbidden-construct scan reasons about code rather than about prose.
 *
 * Every guard that greps a script, a wrapper, an action or a workflow for
 * something it must never contain needs this, and for one specific reason: the
 * files most likely to be scanned for `eval` / `bash -c` / a legacy flag are
 * exactly the files that legitimately DOCUMENT not using it. A naive whole-file
 * grep turns "no eval, no bash -c, no string-built command" in a header comment
 * into a violation — the real incident
 * install-target-perimeter's own verify_wrapper_static_contract was hardened
 * against, and one that has since been rediscovered in four separate test
 * files.
 *
 * `#` is the comment marker in every format this is used on: shell scripts,
 * YAML actions and YAML workflows alike.
 */
function executableSourceLines(string $source): string
{
    return implode("\n", array_filter(
        preg_split('/\R/', $source),
        static fn (string $line): bool => $line !== '' && ! str_starts_with(ltrim($line), '#'),
    ));
}

/**
 * The public site's stylesheets, as paths under resources/ in name order:
 * every file of resources/css but the administration's own
 * (resources/css/filament), which a visitor is never served. Read from the
 * folder rather than listed, so a rule split off into a file of its own stays
 * under the guards that scan them; plain PHP, so a dataset can name them
 * before the application is booted.
 *
 * @return list<string>
 */
function publicStylesheets(): array
{
    return array_values(array_filter(stylesheets(), fn (string $path): bool => ! str_starts_with($path, 'css/filament/')));
}

/**
 * Every stylesheet under resources/css, the administration's included, by
 * its path under resources/ ("css/game/versus.css"), sorted: the one list the
 * stylesheet guards read, so none of them sees a file another misses.
 *
 * @return list<string>
 */
function stylesheets(): array
{
    $resources = dirname(__DIR__).'/resources';
    $sheets = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($resources.'/css', FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'css') {
            $sheets[] = substr(str_replace('\\', '/', $file->getPathname()), strlen($resources) + 1);
        }
    }

    sort($sheets);

    return $sheets;
}

/**
 * The administration's component stylesheets — the kit's building blocks and
 * the screens' own rules — by their path under resources/, in the order
 * components.css imports them, which is the order their rules apply in.
 *
 * @return list<string>
 */
function adminComponentStylesheets(): array
{
    preg_match_all(
        "/^@import\s+'\.\/([^']+)';$/m",
        (string) file_get_contents(resource_path('css/filament/admin/components.css')),
        $imports,
    );

    return array_map(fn (string $path): string => 'css/filament/admin/'.$path, $imports[1]);
}

/** Every rule of the administration's component stylesheets, one file after another in the order they apply. */
function adminComponentRules(): string
{
    return implode("\n", array_map(
        fn (string $path): string => (string) file_get_contents(resource_path($path)),
        adminComponentStylesheets(),
    ));
}

/**
 * The lowest PHP release the hosts may run — PHP_MIN_VERSION, as
 * install-bootstrap-runtime declares it. Read from the script so the runtime
 * installer's fixtures and Composer's PHP requirement follow one number when
 * it is raised.
 */
function phpSecurityFloor(): string
{
    preg_match(
        '/^PHP_MIN_VERSION="([^"]+)"$/m',
        (string) file_get_contents(base_path('infrastructure/scripts/install-bootstrap-runtime')),
        $floor,
    );

    expect($floor[1] ?? null)->not->toBeNull('install-bootstrap-runtime no longer declares PHP_MIN_VERSION');

    return $floor[1];
}

/**
 * The lowest nginx package the hosts may run — NGINX_MIN_PACKAGE_VERSION, an
 * Ubuntu package revision, as install-bootstrap-runtime declares it. Read from
 * the script so the fixtures follow one number when it is raised.
 */
function nginxSecurityFloor(): string
{
    preg_match(
        '/^NGINX_MIN_PACKAGE_VERSION="([^"]+)"$/m',
        (string) file_get_contents(base_path('infrastructure/scripts/install-bootstrap-runtime')),
        $floor,
    );

    expect($floor[1] ?? null)->not->toBeNull('install-bootstrap-runtime no longer declares NGINX_MIN_PACKAGE_VERSION');

    return $floor[1];
}

/**
 * The sourced libraries under infrastructure/scripts: never executed
 * directly, so they must stay non-executable. Kept here beside
 * requiredCliManifestNames() so the CLI allowlist and the library exemption
 * have one definition between every test that reasons about either.
 *
 * @return list<string>
 */
function sourcedLibraryNames(): array
{
    return ['common', 'restore-common', 'smtp-submission', 'public-smtp-port', 'mail-inbound-host', 'recovery-outbound-hold', 'nginx-config-analysis'];
}

/**
 * Scripts under infrastructure/scripts/ that are REPOSITORY tooling: run from a
 * checkout by a developer or by CI, and deliberately never installed onto a host.
 *
 * The third category, and it exists because the first two could not honestly hold
 * one. A required CLI is installed on every host; a sourced library is installed
 * and read by those CLIs. `render-environment-templates` is neither — and its
 * absence from a host is a SAFETY property, not an omission: it generates the
 * committed environment templates, and a generator reachable on a host would be a
 * way for tooling to write a target's canonical shared/.env, which is the
 * operator's to own.
 *
 * `mail-routing` is the second, for a plainer reason: it validates the reviewed
 * mail routing policy and renders the plan the mail gateway follows. It
 * describes and installs nothing; the gateway installer runs it from the same
 * temporary bundle it arrived in, never from an installed copy.
 *
 * `mail-identity` is the third, for the same reason: it judges the reviewed host
 * and target mail identity, the DKIM keys it names, and public DNS against both.
 * It installs nothing, and runs from a trusted bundle or checkout.
 *
 * `mail-inbound` is another of them: it judges the reviewed inbound mail
 * contract against the routing plan and the host's outbound identity, renders
 * the inbound plan and its DNS, and judges one recipient address. It installs,
 * opens and receives nothing, and runs from a checkout.
 *
 * `install-mail-inbound` — the store inbound mail is delivered to — and
 * `activate-mail-inbound`, the guarded opening of public SMTP on the host's one
 * Postfix. Host bootstrap never runs them: inbound mail reaches a host only
 * through Activate tits.guru inbound SMTP, which uploads its own trusted
 * bundle, and the read-only infrastructure verification runs the activation's
 * --verify from its bundle. The gateway's installer reads `mail-inbound` from
 * its bundle, as it reads `mail-routing`, once a host records inbound mail.
 *
 * `prepare-public-https` takes that site on to HTTPS and, at GO LIVE, to the
 * public. It runs only from the same kind of bundle, by its own workflows, and
 * sources prepare-public-http from it.
 *
 * `prepare-public-http`, the public HTTP site of a planned production target,
 * runs only from the trusted bundle its own workflows upload: host bootstrap
 * never runs it, and it reads `mail-inbound` from that bundle for the MX host
 * names whose HTTP-01 route it must keep.
 *
 * `activate-mail-outbound` and `send-mail-canary` run only from a trusted bundle
 * uploaded by their own workflows: the activation copies that bundle's whole
 * infrastructure/ tree to judge the pre-activation state with it, and both
 * compose mail-routing and mail-identity, which a host never has installed.
 *
 * `compare-dns-zones` runs from a checkout, anywhere: it asks two DNS providers
 * about a domain before its name servers change, and no host has a part in it.
 *
 * `watch-media-copy` asks Backblaze about a site's media copy from GitHub, and
 * is of no use on the host it watches: whoever has taken that would stop it.
 *
 * `install-host-nginx` runs only as a slice of Prepare Host, from the bundle
 * that carries the nginx release its runner resolved, and `nginx-org-release`,
 * which it sources, resolves that release on the runner: neither is of use
 * from an installed copy, which would carry no release.
 *
 * So a script listed here must stay out of required-clis.txt and out of the
 * operational bundle, and the guards that inventory infrastructure/scripts/ know
 * to expect exactly that rather than reporting it as unclassified.
 *
 * @return list<string>
 */
function repositoryOnlyScriptNames(): array
{
    return ['activate-mail-inbound', 'activate-mail-outbound', 'compare-dns-zones', 'install-host-nginx', 'install-mail-inbound', 'install-mail-inbound-monitor', 'install-mail-inbound-tls', 'mail-identity', 'mail-inbound', 'mail-routing', 'nginx-org-release', 'prepare-public-http', 'prepare-public-https', 'release-recovered-outbound', 'render-environment-templates', 'send-mail-canary', 'verify-infrastructure', 'watch-media-copy'];
}

/**
 * A correctly normalized release-tree fixture: every manifested CLI present
 * and executable, every sourced library present, readable and non-executable,
 * the manifest itself copied verbatim from the real committed one. Shared by
 * InfrastructureScriptExecutableModesTest (testing verify-required-clis and
 * deploy directly) and DeployStagingWorkflowTest/ProductionReleaseWorkflowTest
 * (testing that each workflow correctly delegates to it).
 */
function releaseCliFixture(array $cliNames): string
{
    $root = sys_get_temp_dir().'/release-cli-exec-check-'.uniqid('', true);

    mkdir($root.'/infrastructure/scripts', 0o755, true);
    mkdir($root.'/infrastructure/config', 0o755, true);
    copy(base_path('infrastructure/config/required-clis.txt'), $root.'/infrastructure/config/required-clis.txt');

    foreach ($cliNames as $name) {
        file_put_contents($root.'/infrastructure/scripts/'.$name, "#!/usr/bin/env bash\n");
        chmod($root.'/infrastructure/scripts/'.$name, 0o755);
    }

    foreach (sourcedLibraryNames() as $library) {
        file_put_contents($root.'/infrastructure/scripts/'.$library, "#!/usr/bin/env bash\n");
        chmod($root.'/infrastructure/scripts/'.$library, 0o644);
    }

    return $root;
}

/**
 * An in-memory Sentry transport: every event the SDK decides to send lands in
 * $events instead of on the network. Shared by every Sentry test file (see the
 * block comment above the image-marker helpers for why a helper used by more
 * than one test file has to live here rather than in any single one of them).
 */
final class RecordingSentryTransport implements SentryTransportInterface
{
    /** @var list<SentryEvent> */
    public array $events = [];

    public function send(SentryEvent $event): SentryTransportResult
    {
        $this->events[] = $event;

        return new SentryTransportResult(SentryResultStatus::success(), $event);
    }

    public function close(?int $timeout = null): SentryTransportResult
    {
        return new SentryTransportResult(SentryResultStatus::success());
    }

    /** @return list<SentryEvent> */
    public function errorEvents(): array
    {
        return array_values(array_filter(
            $this->events,
            static fn (SentryEvent $event): bool => $event->getType() === SentryEventType::event(),
        ));
    }
}

/**
 * Rebuilds the Sentry client the application is already using, from the
 * application's own config/sentry.php, with only the transport replaced — so
 * tests exercise our real options (release, environment, sampling, PII, SQL
 * bindings) and our real scope, and never open a socket to sentry.io.
 *
 * The hub instance itself is kept and only re-bound to the new client, so the
 * scope App\Providers\ObservabilityServiceProvider configured at boot (the
 * deployment_target/commit tags) survives.
 *
 * @param  array<string, mixed>  $config  config overrides applied before the client is built
 */
function fakeSentryTransport(array $config = []): RecordingSentryTransport
{
    config(array_merge(['sentry.dsn' => 'https://recorder@sentry.invalid/1'], $config));

    $transport = new RecordingSentryTransport;

    /** @var SentryClientBuilder $builder */
    $builder = app(SentryClientBuilder::class);
    $builder->setTransport($transport);

    // The PHP SDK's default integrations install process-global error and
    // exception handlers. The Laravel service provider strips exactly those in
    // production; here we build without them entirely and add back only the
    // Laravel integration that shapes events, so a test client can never take
    // over PHPUnit's own handlers.
    $builder->getOptions()->setDefaultIntegrations(false);
    $builder->getOptions()->setIntegrations([new SentryLaravelIntegration]);

    app(SentryHubInterface::class)->bindClient($builder->getClient());

    return $transport;
}

/**
 * Captures the records Nightwatch is about to transmit, and stops it.
 *
 * `IngestingEvents` is the package's own public event, dispatched through
 * `Event::until()` with the exact serialized payloads immediately before they
 * are written to the agent socket — and a listener returning `false` halts
 * that write. So this both reads what would really be sent (not a
 * reconstruction of it) and guarantees a test never opens a socket, needs an
 * agent, or consumes account quota.
 *
 * Shared by every Nightwatch ingest test (see the block comment above the
 * image-marker helpers for why a helper used by more than one test file has to
 * live here rather than in any single one of them).
 */
final class RecordingNightwatchIngest
{
    /** @var list<array<string, mixed>> */
    public array $records = [];

    public function __invoke(NightwatchIngestingEvents $event): bool
    {
        foreach ($event->records as $record) {
            $this->records[] = $record;
        }

        return false;
    }

    /**
     * The records exactly as they would go on the wire.
     *
     * Nightwatch defers some fields (the user ID, for one) behind a
     * JsonSerializable LazyValue that only resolves during encoding, so the
     * raw array is not yet what would be sent. Round-tripping through
     * json_encode reproduces `Payload::json`'s own step and is therefore the
     * only faithful thing to assert against.
     *
     * @return list<array<string, mixed>>
     */
    public function wire(): array
    {
        return json_decode($this->encoded(), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return list<array<string, mixed>> */
    public function ofType(string $type): array
    {
        return array_values(array_filter(
            $this->wire(),
            static fn (array $record): bool => ($record['t'] ?? null) === $type,
        ));
    }

    /** The whole capture as one string, for "this value appears nowhere" assertions. */
    public function encoded(): string
    {
        return (string) json_encode(
            $this->records,
            JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }
}

/**
 * Registers the recorder above and returns it. Nightwatch flushes its buffer
 * on `Nightwatch::digest()`, which is the public way to make a test's events
 * arrive at a deterministic point.
 */
function captureNightwatchIngest(): RecordingNightwatchIngest
{
    $recorder = new RecordingNightwatchIngest;

    Event::listen(NightwatchIngestingEvents::class, $recorder);

    return $recorder;
}

/**
 * The executable source of a PHP file with every comment removed — shared by
 * the observability guards that assert a file never shells out to Git and
 * never special-cases a deployment target. Those files document both rules at
 * length, and prose about a rule must never be mistaken for a breach of it.
 * (See the block comment above the image-marker helpers for why a helper used
 * by more than one test file has to live here.)
 */
function phpSourceWithoutComments(string $relativePath): string
{
    return collect(token_get_all(File::get(base_path($relativePath))))
        ->reject(fn (array|string $token): bool => is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true))
        ->map(fn (array|string $token): string => is_array($token) ? $token[1] : $token)
        ->implode('');
}

/**
 * A minimal NormalizedImage fixture shared by every Media test that needs
 * one to hand to MediaStorage::storeNormalized() without running a real
 * image through GdImageIngestor first.
 */
function normalizedFixture(string $bytes = 'normalized-jpeg-bytes'): NormalizedImage
{
    return new NormalizedImage(
        bytes: $bytes,
        mimeType: 'image/jpeg',
        extension: 'jpg',
        byteSize: strlen($bytes),
        width: 800,
        height: 600,
    );
}

/**
 * A top-level comment with as many replies, a minute apart, oldest first: a thread longer than the first replies a
 * post shows of it (CommentListQuery::FIRST_REPLIES), for the tests of "Show more replies" and of a reply a link
 * points at, in the component and in the browser.
 *
 * @return array{0: Comment, 1: Collection<int, Comment>}
 */
function threadWithReplies(Post $post, int $replies, string $label = 'Reply'): array
{
    $root = Comment::factory()->for($post)->create(['created_at' => now()->subDay()]);
    $list = collect(range(1, $replies))->map(fn (int $n): Comment => Comment::factory()->for($post)->create([
        'parent_id' => $root->id,
        'body' => "{$label} number {$n}.",
        'created_at' => now()->subHours(20)->addMinutes($n),
    ]));

    return [$root, $list];
}

/**
 * What a section answered "Show more replies" with (CommentsSection::showAllReplies()): the thread's replies, drawn
 * for the section's script to put into the page, not a new drawing of the section.
 */
function repliesAnswer(Testable $section): string
{
    return (string) ($section->effects['returns'][0] ?? '');
}

/**
 * Create two configurable Rating Groups used by feed filter tests.
 */
function seedFeedFilterGroups(): void
{
    $type = RatingGroup::factory()->create(['key' => 'type', 'sort_order' => 10]);
    RatingOption::factory()->create(['rating_group_id' => $type->id, 'key' => 'type_a', 'sort_order' => 10]);
    RatingOption::factory()->create(['rating_group_id' => $type->id, 'key' => 'type_b', 'sort_order' => 20]);

    $attribute = RatingGroup::factory()->create(['key' => 'attribute', 'sort_order' => 20]);
    RatingOption::factory()->create(['rating_group_id' => $attribute->id, 'key' => 'attribute_a', 'sort_order' => 10]);
    RatingOption::factory()->create(['rating_group_id' => $attribute->id, 'key' => 'attribute_b', 'sort_order' => 20]);
    RatingOption::factory()->create(['rating_group_id' => $attribute->id, 'key' => 'attribute_c', 'sort_order' => 30]);
    RatingOption::factory()->create(['rating_group_id' => $attribute->id, 'key' => 'attribute_d', 'sort_order' => 40]);
    RatingOption::factory()->create(['rating_group_id' => $attribute->id, 'key' => 'attribute_other', 'sort_order' => 50]);
}

/**
 * The cookies page as the repository ships it, without the row of one cookie: what a project stored before the
 * migration that adds that row ran.
 */
function cookiesPageWithoutRow(string $cookie): string
{
    return implode("\n", array_filter(
        explode("\n", (string) config('static-pages.defaults.cookies.en.content')),
        fn (string $line): bool => ! str_starts_with($line, "| {$cookie} |"),
    ));
}

/**
 * A rating question with $own options of its own, labelled "1" to "$own" and
 * ordered so: the line 0–$own a regional scale's options lie over
 * (docs/rating/configurable-voting.md, "Regional scales").
 */
function ratingQuestionWithOwnOptions(int $own = 10): RatingGroup
{
    $group = RatingGroup::factory()->create();

    foreach (range(1, $own) as $n) {
        RatingOption::factory()->for($group, 'group')->create(['key' => "own_{$n}", 'label' => (string) $n, 'sort_order' => $n * 10]);
    }

    return $group;
}

/**
 * A regional scale of $group saved as the admin would, its options splitting
 * the question's own evenly.
 *
 * @param  list<string>  $labels
 * @param  list<string>  $countries
 */
function evenRegionalScale(RatingGroup $group, array $labels, array $countries = ['DE'], string $name = 'Europe'): RatingScale
{
    $length = $group->lineLength();
    $options = array_map(fn (string $label, int $index): array => [
        'label' => $label,
        'to' => round($length * ($index + 1) / count($labels), 4),
    ], $labels, array_keys($labels));

    return app(SaveRatingScaleAction::class)->handle(User::factory()->admin()->create(), $group, null, [
        'name' => $name,
        'countries' => $countries,
        'options' => $options,
    ]);
}

/**
 * The following image-marker helpers are shared across multiple Media test
 * files (GdImageIngestorTest, GdImageVariantProcessorTest, and everything
 * that generates fixture bytes for MediaVariantGenerator/Writer/Job/Command
 * tests). They live here — not as bare functions inside any one of those
 * files — because Pest's parallel runner (`--parallel`, used in CI) assigns
 * whole test files to separate worker processes; a bare function declared in
 * file A is not visible to file B when they land in different workers, which
 * only surfaces as an "undefined function" failure under --parallel, not
 * under a normal sequential run. Everything in this file, by contrast, is
 * part of Pest's own bootstrap and is loaded by every worker.
 */

/**
 * Distinct marker colors in each corner: TL=red, TR=green, BL=blue,
 * BR=white — lets orientation tests assert on physical pixel positions, not
 * just reported dimensions.
 *
 * Each color fills its whole quarter of the picture, not one pixel: a JPEG
 * encoder smears a lone pixel into its neighbours, and how far depends on the
 * build of the codec, so a single red pixel read back as red on one machine
 * and as something else on another. A quarter of one color reads back as that
 * color at its corner whatever the codec.
 */
function makeMarkerImage(int $width, int $height): GdImage
{
    $im = imagecreatetruecolor($width, $height);
    $halfW = intdiv($width, 2);
    $halfH = intdiv($height, 2);

    imagefilledrectangle($im, 0, 0, $halfW - 1, $halfH - 1, imagecolorallocate($im, 255, 0, 0));
    imagefilledrectangle($im, $halfW, 0, $width - 1, $halfH - 1, imagecolorallocate($im, 0, 255, 0));
    imagefilledrectangle($im, 0, $halfH, $halfW - 1, $height - 1, imagecolorallocate($im, 0, 0, 255));
    imagefilledrectangle($im, $halfW, $halfH, $width - 1, $height - 1, imagecolorallocate($im, 255, 255, 255));

    return $im;
}

function markerCornerColor(GdImage $im, int $x, int $y): string
{
    $rgb = imagecolorsforindex($im, imagecolorat($im, $x, $y));

    return match (true) {
        $rgb['red'] > 200 && $rgb['green'] < 50 && $rgb['blue'] < 50 => 'RED',
        $rgb['green'] > 200 && $rgb['red'] < 50 && $rgb['blue'] < 50 => 'GREEN',
        $rgb['blue'] > 200 && $rgb['red'] < 50 && $rgb['green'] < 50 => 'BLUE',
        $rgb['red'] > 200 && $rgb['green'] > 200 && $rgb['blue'] > 200 => 'WHITE',
        default => 'OTHER',
    };
}

/** @return array{tl: string, tr: string, bl: string, br: string, width: int, height: int} */
function markerCorners(string $bytes): array
{
    $im = imagecreatefromstring($bytes);
    $w = imagesx($im);
    $h = imagesy($im);

    return [
        'tl' => markerCornerColor($im, 0, 0),
        'tr' => markerCornerColor($im, $w - 1, 0),
        'bl' => markerCornerColor($im, 0, $h - 1),
        'br' => markerCornerColor($im, $w - 1, $h - 1),
        'width' => $w,
        'height' => $h,
    ];
}

function jpegMarkerBytes(int $width = 20, int $height = 10, int $quality = 90): string
{
    $im = makeMarkerImage($width, $height);
    ob_start();
    imagejpeg($im, null, $quality);

    return ob_get_clean();
}

/** @param 'png'|'webp' $format */
function markerBytesWithAlpha(string $format, int $width = 20, int $height = 10): string
{
    $im = imagecreatetruecolor($width, $height);
    imagealphablending($im, false);
    imagesavealpha($im, true);
    imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
    imagesetpixel($im, 0, 0, imagecolorallocatealpha($im, 255, 0, 0, 0));
    imagesetpixel($im, $width - 1, 0, imagecolorallocatealpha($im, 0, 255, 0, 0));
    imagesetpixel($im, 0, $height - 1, imagecolorallocatealpha($im, 0, 0, 255, 0));
    ob_start();

    match ($format) {
        'png' => imagepng($im),
        'webp' => imagewebp($im),
    };

    return ob_get_clean();
}

/**
 * Solid corner BLOCKS on a black ground, sized to the image rather than
 * filling quarters as makeMarkerImage() above does — a resize's
 * interpolation and JPEG's lossy compression both blur an edge, and a block
 * that scales with the image survives even an aggressive downscale (e.g.
 * 4000x500 -> 640x80, ~0.16x, exercised in GdImageVariantProcessorTest).
 */
function containResizeMarkerBytes(int $width, int $height): string
{
    return solidCornerBlockJpeg($width, $height, 0, 0, $width, $height);
}

/**
 * Places the four marker color blocks at the region that will become a
 * CoverSquare crop's four corners, rather than the source image's own
 * absolute corners — lets a crop+resize be verified with the same
 * markerCorners() reader above.
 */
function coverSquareCropMarkerBytes(int $width, int $height): string
{
    $cropSize = min($width, $height);
    $cropX = intdiv($width - $cropSize, 2);
    $cropY = intdiv($height - $cropSize, 2);

    return solidCornerBlockJpeg($width, $height, $cropX, $cropY, $cropSize, $cropSize);
}

/**
 * Generalizes coverSquareCropMarkerBytes() to an arbitrary (non-square)
 * target aspect ratio — places the four marker color blocks at the region
 * that will become a Cover crop's four corners for the given targetWidth /
 * targetHeight ratio, mirroring GdImageVariantProcessor::planCover()'s own
 * math so a test failure here means the two have diverged.
 */
function coverCropMarkerBytes(int $width, int $height, int $targetWidth, int $targetHeight): string
{
    $targetRatio = $targetWidth / $targetHeight;
    $srcRatio = $width / $height;

    if ($srcRatio > $targetRatio) {
        $cropHeight = $height;
        $cropWidth = (int) round($height * $targetRatio);
    } else {
        $cropWidth = $width;
        $cropHeight = (int) round($width / $targetRatio);
    }

    $cropX = intdiv($width - $cropWidth, 2);
    $cropY = intdiv($height - $cropHeight, 2);

    return solidCornerBlockJpeg($width, $height, $cropX, $cropY, $cropWidth, $cropHeight);
}

function solidCornerBlockJpeg(int $width, int $height, int $regionX, int $regionY, int $regionW, int $regionH): string
{
    $blockW = max(4, (int) round($regionW * 0.15));
    $blockH = max(4, (int) round($regionH * 0.15));

    $im = imagecreatetruecolor($width, $height);
    imagefill($im, 0, 0, imagecolorallocate($im, 0, 0, 0));

    $red = imagecolorallocate($im, 255, 0, 0);
    $green = imagecolorallocate($im, 0, 255, 0);
    $blue = imagecolorallocate($im, 0, 0, 255);
    $white = imagecolorallocate($im, 255, 255, 255);

    imagefilledrectangle($im, $regionX, $regionY, $regionX + $blockW - 1, $regionY + $blockH - 1, $red);
    imagefilledrectangle($im, $regionX + $regionW - $blockW, $regionY, $regionX + $regionW - 1, $regionY + $blockH - 1, $green);
    imagefilledrectangle($im, $regionX, $regionY + $regionH - $blockH, $regionX + $blockW - 1, $regionY + $regionH - 1, $blue);
    imagefilledrectangle($im, $regionX + $regionW - $blockW, $regionY + $regionH - $blockH, $regionX + $regionW - 1, $regionY + $regionH - 1, $white);

    ob_start();
    imagejpeg($im, null, 90);

    return ob_get_clean();
}

function variantSpec(
    MediaVariantName $name = MediaVariantName::PostFeed640,
    int $maxWidth = 640,
    int $maxHeight = 1280,
    MediaResizeMode $mode = MediaResizeMode::Contain,
    int $quality = 82,
    ?string $outputMimeType = null,
    ?MediaVariantName $alternativeOf = null,
): MediaVariantSpecification {
    return new MediaVariantSpecification($name, $maxWidth, $maxHeight, $mode, $quality, $outputMimeType, $alternativeOf);
}

/**
 * An ImageVariantProcessor test double that never decodes, resizes or
 * encodes anything: it records the name of every spec it is asked to
 * generate and returns a few placeholder bytes sized to the spec's bounds.
 * Shared by the MediaVariantGenerator, GenerateMediaVariantsJob and
 * media:generate-variants tests that check which variants get generated,
 * skipped or regenerated, not what their pixels look like — real GD output
 * is covered by GdImageVariantProcessorTest and by the end-to-end tests
 * each of those files keeps on the real processor. The master is never
 * read, so a test using this double can store any bytes as the master.
 * Pass $failOnceFor to make the first request for that variant throw.
 */
final class RecordingImageVariantProcessor implements ImageVariantProcessor
{
    /** @var list<string> */
    public array $invoked = [];

    /**
     * @param  list<MediaVariantName>  $heavierThanWebp  AVIF copies made larger than the WebP they copy; every
     *                                                   other copy comes out smaller
     */
    public function __construct(private ?MediaVariantName $failOnceFor = null, private array $heavierThanWebp = []) {}

    public function generate(string $masterBytes, string $mimeType, MediaVariantSpecification $specification): GeneratedMediaVariant
    {
        $this->invoked[] = $specification->name->value;

        if ($specification->name === $this->failOnceFor) {
            $this->failOnceFor = null;

            throw new RuntimeException("Simulated {$specification->name->value} generation failure.");
        }

        $outputMimeType = $specification->outputMimeType ?? $mimeType;
        // "<name>-bytes" of a copy is longer than its WebP's, so a copy is
        // smaller only as "avif".
        $bytes = $outputMimeType === 'image/avif' && ! in_array($specification->name, $this->heavierThanWebp, true)
            ? 'avif'
            : "{$specification->name->value}-bytes";

        return new GeneratedMediaVariant(
            bytes: $bytes,
            mimeType: $outputMimeType,
            extension: match ($outputMimeType) {
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'image/webp' => 'webp',
                'image/avif' => 'avif',
            },
            byteSize: strlen($bytes),
            width: $specification->maxWidth,
            height: $specification->maxHeight,
        );
    }
}

/**
 * Binds a RecordingImageVariantProcessor in place of the real GD processor
 * and returns it, so the test can read back which specs were requested.
 * Bind it before resolving MediaVariantGenerator (or running the job or
 * command): the writer takes the processor in its constructor.
 */
function bindRecordingImageVariantProcessor(?MediaVariantName $failOnceFor = null, MediaVariantName ...$heavierThanWebp): RecordingImageVariantProcessor
{
    $processor = new RecordingImageVariantProcessor($failOnceFor, array_values($heavierThanWebp));

    app()->instance(ImageVariantProcessor::class, $processor);

    return $processor;
}

/**
 * Turns the AVIF copies on, which tests otherwise make none of (TestCase),
 * whatever this PHP's GD can write: for a test whose processor encodes
 * nothing (RecordingImageVariantProcessor), or that only reads variant rows.
 * Bind it before resolving the registry, the generator or a command.
 */
function withAvifCopies(): void
{
    app()->instance(AvifEncoding::class, new AvifEncoding(available: true));
}

/**
 * Turns the AVIF copies on for a test that encodes them with GD itself, and
 * skips the test where this PHP's GD cannot write AVIF — CI's build may not.
 */
function withGdAvifEncoder(): void
{
    if (! withAvifCopiesWhereGdCan()) {
        test()->markTestSkipped('This PHP\'s GD cannot write AVIF (no imageavif(), or gd_info() reports no AVIF Support): the AVIF copies are never made here.');
    }
}

/**
 * Turns the AVIF copies on where this PHP's GD can write them, and says
 * whether it did: for a test that should hold either way — a page's layout,
 * drawn in a <picture> or as the <img> alone.
 */
function withAvifCopiesWhereGdCan(): bool
{
    if (! (new AvifEncoding)->available()) {
        return false;
    }

    withAvifCopies();

    return true;
}

/**
 * A Ready post asset on the faked public disk, for the media:generate-variants
 * and media:backfill-variants tests. The master is a placeholder by default:
 * the tests that generate post variants bind RecordingImageVariantProcessor,
 * since they check which assets and variants a command picks, not the
 * pixels, and that double never reads the master. Pass real image bytes for
 * a test that runs the GD processor.
 */
function createReadyPostAsset(int $width = 2400, int $height = 1600, string $path = 'posts/2026/08/master.jpg', string $masterBytes = 'master-bytes'): MediaAsset
{
    $asset = MediaAsset::factory()->postImage()->dimensions($width, $height)->create(['path' => $path]);
    Storage::disk($asset->disk)->put($asset->path, $masterBytes);

    return $asset;
}

/** A post asset with the variants every upload had before the 960 and the AVIF copies, their files on disk. */
function postAssetWithEarlierVariants(string $path = 'posts/2026/08/earlier.jpg'): MediaAsset
{
    $asset = createReadyPostAsset(path: $path);

    foreach ([MediaVariantName::PostFeed640, MediaVariantName::PostFeed1280, MediaVariantName::PostDetail1920, MediaVariantName::OpenGraph] as $name) {
        $variant = MediaVariant::factory()->named($name)->create(['media_asset_id' => $asset->id]);
        Storage::disk($variant->disk)->put($variant->path, 'variant');
    }

    return $asset;
}

/**
 * A probe of a clip every video upload limit accepts, with the given fields
 * changed — for the policy, transcoder and processor tests.
 */
function acceptableVideoProbe(array $changes = []): VideoProbeResult
{
    return new VideoProbeResult(...$changes + [
        'formatName' => 'mov,mp4,m4a,3gp,3g2,mj2',
        'durationMs' => 15_000,
        'width' => 1080,
        'height' => 1920,
        'rotation' => 0,
        'frameRate' => 30.0,
        'videoCodec' => 'h264',
        'audioCodec' => 'aac',
        'videoStreamCount' => 1,
        'audioStreamCount' => 1,
        'otherStreamCount' => 0,
    ]);
}

/**
 * What the embed widget's endpoint returns for a post with one photo,
 * trimmed to the fields the adapter reads.
 *
 * @param  array<string, mixed>  $overrides
 */
function xSyndicatedPost(array $overrides = []): string
{
    return json_encode(array_replace([
        '__typename' => 'Tweet',
        'id_str' => '440322224407314432',
        'text' => "If only Bradley's arm was longer. Best photo ever. #oscars http://t.co/C9U5NOtGap",
        'user' => ['name' => 'The Ellen Show', 'screen_name' => 'TheEllenShow'],
        'mediaDetails' => [[
            'type' => 'photo',
            'indices' => [59, 81],
            'media_url_https' => 'https://pbs.twimg.com/media/BhxWutnCEAAtEQ6.jpg',
        ]],
    ], $overrides), JSON_THROW_ON_ERROR);
}

/**
 * ffprobe's JSON for one file, shaped the way the real tool prints it.
 *
 * @param  list<array<string, mixed>>  $streams
 * @param  array<string, mixed>  $format
 */
function ffprobeJson(array $streams, array $format = []): string
{
    return (string) json_encode([
        'streams' => $streams,
        'format' => $format + ['format_name' => 'mov,mp4,m4a,3gp,3g2,mj2', 'duration' => '14.960000'],
    ]);
}

/**
 * What ffprobe answers for an acceptable upload: a portrait H.264 clip of
 * 15 s with sound, or — $gif — a short animated GIF. $format overrides
 * fields of the format (a longer duration, another container).
 *
 * @param  array<string, mixed>  $format
 */
function acceptableFfprobeResult(array $format = [], bool $gif = false): MediaToolResult
{
    $streams = $gif
        ? [['codec_type' => 'video', 'codec_name' => 'gif', 'width' => 480, 'height' => 270, 'avg_frame_rate' => '10/1']]
        : [
            ['codec_type' => 'video', 'codec_name' => 'h264', 'width' => 1080, 'height' => 1920, 'avg_frame_rate' => '30/1'],
            ['codec_type' => 'audio', 'codec_name' => 'aac'],
        ];

    return new MediaToolResult(0, ffprobeJson($streams, $format + ($gif ? ['format_name' => 'gif', 'duration' => '2.400000'] : ['duration' => '15.000000'])), '');
}

/** yt-dlp's JSON for a page with one video. */
function ytDlpVideoJson(array $changes = []): string
{
    return (string) json_encode($changes + [
        '_type' => 'video',
        'extractor_key' => 'RedGifs',
        'title' => 'A loop',
        'duration' => 12.4,
        'filesize_approx' => 4_000_000,
        // As RedGifs gives them: MP4s with no codec named at all.
        'formats' => [['format_id' => 'sd', 'ext' => 'mp4', 'url' => 'https://media.redgifs.com/a-mobile.mp4'], ['format_id' => 'hd', 'ext' => 'mp4', 'url' => 'https://media.redgifs.com/a.mp4']],
    ]);
}

/**
 * A runner standing in for yt-dlp and ffprobe: yt-dlp "downloads" a file to
 * the place its -o names; ffprobe answers as for an acceptable clip.
 */
function ytDlpStandIn(?string $probeJson = null, bool $downloads = true, string $probeError = 'ERROR: [Instagram] ABC123: There is no video in this post', int $downloadExit = 0, string $downloadError = '', string $probeWarning = ''): object
{
    $runner = new class($probeJson, $downloads, $probeError, $downloadExit, $downloadError, $probeWarning) implements MediaToolRunner
    {
        /** @var list<array{tool: MediaTool, arguments: list<string>}> */
        public array $calls = [];

        public function __construct(private ?string $probeJson, private bool $downloads, private string $probeError, private int $downloadExit, private string $downloadError, private string $probeWarning) {}

        public function run(MediaTool $tool, array $arguments, int $timeoutSeconds): MediaToolResult
        {
            $this->calls[] = ['tool' => $tool, 'arguments' => $arguments];

            if ($tool === MediaTool::YtDlp && in_array('--dump-single-json', $arguments, true)) {
                // No JSON: yt-dlp failing, by default as it does for a post
                // with no video in it.
                // A run that answered may still have warned on stderr.
                return new MediaToolResult($this->probeJson === null ? 1 : 0, (string) $this->probeJson, $this->probeJson === null ? $this->probeError : $this->probeWarning);
            }

            if ($tool === MediaTool::YtDlp) {
                $template = $arguments[array_search('-o', $arguments, true) + 1];

                if ($this->downloads && $this->downloadExit === 0) {
                    file_put_contents(str_replace('%(ext)s', 'mp4', $template), 'the video bytes');
                }

                return new MediaToolResult($this->downloadExit, '', $this->downloadError);
            }

            return acceptableFfprobeResult();
        }
    };

    app()->instance(MediaToolRunner::class, $runner);

    return $runner;
}

/**
 * An upload whose contents a type check reads as the video or GIF it says
 * it is — enough for validation; ffprobe itself is faked by the test.
 */
function fakeVideoUpload(string $name = 'clip.mp4'): UploadedFile
{
    $contents = str_ends_with($name, '.gif')
        ? "GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xff\xff\xff!\xf9\x04\x01\x00\x00\x00\x00,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00;"
        : "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom".str_repeat("\x00", 64);

    return UploadedFile::fake()->createWithContent($name, $contents);
}

/**
 * The RATEGURU_REAL_FFMPEG tests' gate: skipped unless that flag is set (CI's
 * PostgreSQL job sets it, with the pinned ffmpeg build installed), otherwise a
 * fresh scratch directory for the test's files. Shared by every test file
 * that runs the real ffmpeg/ffprobe.
 */
function requireRealFfmpeg(): string
{
    if (getenv('RATEGURU_REAL_FFMPEG') !== '1') {
        test()->markTestSkipped('RATEGURU_REAL_FFMPEG=1 runs it: it needs ffmpeg and ffprobe on PATH');
    }

    $dir = sys_get_temp_dir().'/real-ffmpeg-'.bin2hex(random_bytes(6));
    mkdir($dir, 0o755);

    return $dir;
}

/** @param  list<string>  $arguments */
function realFfmpeg(array $arguments): Process
{
    $process = new Process(['ffmpeg', '-hide_banner', '-loglevel', 'error', '-y', ...$arguments], null, null, null, 120);
    $process->run();

    return $process;
}

/** @param  list<string>  $arguments */
function makeWithRealFfmpeg(array $arguments): void
{
    $process = realFfmpeg($arguments);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
}

/**
 * A MediaToolRunner that runs nothing: it records every call — the tool, its
 * arguments and its timeout — and answers each with the next queued result,
 * or a clean exit with no output once the queue is empty. For tests of what
 * the media pipeline asks ffmpeg/ffprobe and how it reads the answer; what
 * the real tools do is covered by the RATEGURU_REAL_FFMPEG tests.
 */
final class RecordingMediaToolRunner implements MediaToolRunner
{
    /** @var list<array{tool: MediaTool, arguments: list<string>, timeout: int}> */
    public array $calls = [];

    /** @param  list<MediaToolResult|Closure(list<string>, int): MediaToolResult>  $results  a closure answers, given the run's arguments and timeout, after doing what happens meanwhile */
    public function __construct(private array $results = []) {}

    public function run(MediaTool $tool, array $arguments, int $timeoutSeconds): MediaToolResult
    {
        $this->calls[] = ['tool' => $tool, 'arguments' => $arguments, 'timeout' => $timeoutSeconds];

        $next = array_shift($this->results);

        return ($next instanceof Closure ? $next($arguments, $timeoutSeconds) : $next) ?? new MediaToolResult(0, '', '');
    }
}

/**
 * Binds a RecordingMediaToolRunner answering with $results, in order, and
 * returns it so the test can read back what was run.
 *
 * @param  list<MediaToolResult|Closure(list<string>, int): MediaToolResult>  $results
 */
function bindRecordingMediaToolRunner(array $results = []): RecordingMediaToolRunner
{
    $runner = new RecordingMediaToolRunner($results);

    app()->instance(MediaToolRunner::class, $runner);

    return $runner;
}

/**
 * Makes every media release fail as a lost database connection would, at
 * the reference check: what a write that releases a photo in its own
 * transaction must survive by rolling the whole transaction back.
 */
function failingMediaReleases(): void
{
    app()->instance(MediaReferenceChecker::class, new class extends MediaReferenceChecker
    {
        public function referencedAssetIds(Collection $assetIds): Collection
        {
            throw new RuntimeException('Simulated release failure.');
        }
    });
}

/**
 * A soft-deleted MediaAsset, with a master file and two variant files all
 * physically present, whose deleted_at is 19 days in the past — past the
 * 7-day default purge grace period and safely purgeable. Shared by
 * MediaLifecycleServicePurgeTest and MediaPurgeCommandTest (see the
 * block comment above image-marker helpers for why a shared bare function
 * used by more than one test file must live here, not in either file).
 * Requires the caller to have already called Storage::fake('public').
 *
 * Leaves Carbon test time frozen at 2026-01-20 12:00:00 when it returns —
 * callers must reset it themselves (e.g. `afterEach(fn () =>
 * Carbon::setTestNow())`) rather than assuming "now" is real wall-clock
 * time for the rest of the test.
 */
function createPurgeableAsset(): MediaAsset
{
    Carbon::setTestNow(Carbon::parse('2026-01-01 12:00:00'));
    $asset = MediaAsset::factory()->postImage()->create(['path' => 'posts/master.jpg']);
    Storage::disk('public')->put($asset->path, 'master-bytes');

    foreach ([MediaVariantName::PostFeed640, MediaVariantName::PostDetail1920] as $name) {
        $variant = MediaVariant::factory()->named($name)->create([
            'media_asset_id' => $asset->id,
            'disk' => 'public',
            'path' => "posts/master/{$name->value}.jpg",
        ]);
        Storage::disk('public')->put($variant->path, "{$name->value}-bytes");
    }

    $asset->delete();
    Carbon::setTestNow(Carbon::parse('2026-01-20 12:00:00')); // 19 days later, past the 7-day default grace

    return $asset->fresh();
}

/**
 * Builds a failed_jobs row in Laravel's real payload shape — the "command"
 * field is genuine serialize() output (never unserialize()'d by anything
 * under test), so these fixtures exercise FailedMediaJobReader's actual
 * regex-based extraction the same way a real queue worker failure would
 * populate the table. Shared by FailedMediaJobReaderTest and
 * MediaAuditServiceTest (see the block comment above image-marker helpers
 * for why a shared bare function used by more than one test file must live
 * here, not in either file).
 */
function insertFailedJobRow(string $jobClass, ?string $command, string $exception = "RuntimeException: boom\n#0 somewhere", ?string $failedAt = null): string
{
    $uuid = (string) Str::uuid();

    $payload = [
        'uuid' => $uuid,
        'displayName' => $jobClass,
        'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
        'maxTries' => 3,
        'data' => [
            'commandName' => $jobClass,
            'command' => $command,
        ],
    ];

    DB::table('failed_jobs')->insert([
        'uuid' => $uuid,
        'connection' => 'sync',
        'queue' => 'default',
        'payload' => json_encode($payload),
        'exception' => $exception,
        'failed_at' => $failedAt ?? now(),
    ]);

    return $uuid;
}

/**
 * Shared by MediaAspectRatioBrowserTest and ResponsiveMediaBrowserTest — see
 * the block comment above for why cross-file browser-test helpers live here
 * rather than as a bare function in either file.
 *
 * Several contexts (drawer, fullscreen, non-first feed cards) render
 * loading="lazy". Reading naturalWidth/naturalHeight before the browser has
 * actually decoded the image would yield 0/0 → a NaN ratio that fails the
 * assertion regardless of fit, nondeterministically depending on load
 * timing (worse under CI's --parallel, where workers compete for CPU).
 * `complete` can turn true slightly before pixel decoding has actually
 * finished, so each poll also awaits image.decode() itself (Pest's
 * $page->script() awaits a returned Promise, same as Playwright's
 * page.evaluate) rather than trusting the synchronous flags alone.
 */
function waitForImageLoaded(mixed $page, string $selector, float $timeoutSeconds = 5.0): void
{
    $deadline = microtime(true) + $timeoutSeconds;

    while (microtime(true) < $deadline) {
        $loaded = $page->script(<<<JS
            (async () => {
                const img = document.querySelector('{$selector}');
                if (!img || !img.complete || img.naturalWidth === 0) {
                    return false;
                }
                try {
                    await img.decode();
                } catch (e) {
                    return false;
                }
                return true;
            })()
        JS);

        if ($loaded) {
            return;
        }

        // As short as waitForScript()'s, and on the event loop like it: the
        // image is served by this same process.
        browserTestPause(0.025);
    }

    throw new RuntimeException("Image [{$selector}] did not finish loading within {$timeoutSeconds}s.");
}

/**
 * Compares the rendered <img> box ratio against the image's own natural
 * ratio. object-fit: cover would force the box toward the *container's*
 * ratio instead, so a mismatch here is exactly what would catch a
 * regression back to cropping.
 *
 * @return array{naturalWidth: int, naturalHeight: int, width: float, height: float, ratioDiff: float}
 */
function imageFitGeometry(mixed $page, string $selector): array
{
    waitForImageLoaded($page, $selector);

    $geometry = $page->script(<<<JS
        (() => {
            const img = document.querySelector('{$selector}');
            const rect = img.getBoundingClientRect();
            return {
                naturalWidth: img.naturalWidth,
                naturalHeight: img.naturalHeight,
                width: rect.width,
                height: rect.height,
            };
        })()
    JS);

    $naturalRatio = $geometry['naturalWidth'] / $geometry['naturalHeight'];
    $renderedRatio = $geometry['width'] / $geometry['height'];

    $geometry['ratioDiff'] = abs($naturalRatio - $renderedRatio);

    return $geometry;
}

/**
 * Waits until the page is laid out at the size resize() asked for, loaded and
 * with its fonts in — the state a layout measurement after a resize needs.
 * The new size is in place by the time resize() returns; a font still on its
 * way would change how wide the text is.
 */
function waitForViewportSize(mixed $page, int $width, int $height): void
{
    waitForScript($page, "window.innerWidth === {$width} && window.innerHeight === {$height} && document.readyState === 'complete' && document.fonts.status === 'loaded'");
}

/**
 * Waits until the page has the sliding post-detail panel a selected post
 * opens in below the desktop breakpoint: overlay mode's panel, or the one
 * split view loads lazily, in a request of its own after the page. Until that
 * one has arrived it ignores a selected post, so the post never opens.
 */
function waitForPostDetailOverlay(mixed $page): void
{
    waitForScript($page, 'document.querySelector(\'[data-testid="post-detail-overlay"]\') !== null');
}

/**
 * Waits until the post-detail panel has slid away. Its focus trap lets go on a
 * tick of its own and hands the focus back to what opened the panel; a key
 * sent to another element before that lands on the element the focus goes
 * back to instead.
 */
function waitForPostDetailOverlayClosed(mixed $page): void
{
    waitForScript($page, <<<'JS'
        (() => {
            const panel = document.querySelector('[data-testid="post-detail-overlay"]');

            return ! panel
                || (panel.classList.contains('ltr:translate-x-full')
                    && panel.getAnimations().every((animation) => animation.playState === 'finished'));
        })()
    JS);
}

/**
 * Waits until the post-detail panel is open and has stopped sliding in — the
 * state its geometry is measured in.
 */
function waitForPostDetailOverlayOpen(mixed $page): void
{
    waitForScript($page, <<<'JS'
        (() => {
            const panel = document.querySelector('[data-testid="post-detail-overlay"]');

            return Boolean(panel)
                && panel.classList.contains('translate-x-0')
                && panel.getAnimations().every((animation) => animation.playState === 'finished');
        })()
    JS);
}

/** Opens a post in the overlay panel at a laptop's size, from its card's keyboard. */
function openPostInOverlay(mixed $page, Post $post): void
{
    $page->keys('[data-testid="post-card"][data-post-id="'.$post->id.'"] [data-testid="post-card-link"]', 'Enter');
    waitForPostDetailOverlayOpen($page);
}

/**
 * Opens the menu drawer with the header's menu button and waits until it has
 * stopped sliding in — the state its geometry is measured in.
 */
function openMobileNav(mixed $page): void
{
    $page->click('[data-testid="mobile-nav-trigger"]');

    waitForScript($page, <<<'JS'
        (() => {
            const panel = document.querySelector('[data-testid="mobile-nav-panel"]');

            return panel.checkVisibility() && panel.getAnimations().every((animation) => animation.playState === 'finished');
        })()
    JS);
}

/*
|--------------------------------------------------------------------------
| Restore Target Data — Restore Target Data harness
|--------------------------------------------------------------------------
|
| Shared by FetchBackupTest, VerifyBackupTest, RestoreDatabaseTest,
| RestoreStorageTest, RestoreServerPrimitivesScopeTest and the four
| restore-target files (RestoreTargetTest, RestoreTargetRuntimeQuiesceTest,
| RestoreTargetCodeAlignmentHoldTest, RestoreTargetInspectTest) — files that
| all need the same scratch target tree, the same parity registry, the same
| backup fixtures and the same self-contained stub host tooling. A helper used
| by more than one test file has to live here rather than in any single one of
| them (see the block comment above the image-marker helpers).
|
| Every test below executes the REAL shipped scripts under
| infrastructure/scripts — never a reimplementation of their logic — with each
| host dependency supplied through the gated RATEGURU_* test-override
| contract, exactly the way BackupTest/RestoreTest already do.
*/

/** The immutable release identity the fixture target is "serving". */
const FIXTURE_RELEASE = 'v1.4.0-20260101-000000-a81d7f2';

const FIXTURE_SOURCE_SHA = 'a81d7f2c3b4a5968778899aabbccddeeff001122';

/** A different, equally valid release/commit pair, for code-mismatch tests. */
const FIXTURE_OTHER_RELEASE = 'v1.5.0-20260202-000000-b92e8a3';

const FIXTURE_OTHER_SOURCE_SHA = 'b92e8a3d4c5a6a79889900bbccddeeff11223344';

function restoreScratchDir(): string
{
    $dir = sys_get_temp_dir().'/rateguru-restore-'.uniqid('', true).'-'.getmypid();

    foreach (['', '/bin', '/pg'] as $sub) {
        expect(@mkdir($dir.$sub, 0o755, true))->toBeTrue("could not create scratch directory: {$dir}{$sub}");
    }

    return $dir;
}

/**
 * A config file evaluated as a host without these environment variables
 * would evaluate it — gone from $_SERVER, $_ENV and the process environment
 * (getenv), every place Laravel's Env repository reads — and with $set given
 * on top. Everything is put back afterwards, whatever the file did.
 *
 * @param  list<string>  $keys
 * @param  array<string, string>  $set
 * @return array<string, mixed>
 */
function configFileWithEnvironment(string $file, array $keys, array $set = []): array
{
    $saved = [];

    foreach (array_unique([...$keys, ...array_keys($set)]) as $key) {
        $saved[$key] = [$_SERVER[$key] ?? null, $_ENV[$key] ?? null, getenv($key)];
        unset($_SERVER[$key], $_ENV[$key]);
        putenv($key);
    }

    foreach ($set as $key => $value) {
        $_SERVER[$key] = $_ENV[$key] = $value;
    }

    try {
        return require base_path("config/{$file}.php");
    } finally {
        foreach ($saved as $key => [$server, $env, $put]) {
            unset($_SERVER[$key], $_ENV[$key]);

            if ($server !== null) {
                $_SERVER[$key] = $server;
            }
            if ($env !== null) {
                $_ENV[$key] = $env;
            }
            if ($put !== false) {
                putenv("{$key}={$put}");
            }
        }
    }
}

/**
 * A fresh, uniquely named directory under the system temp directory, holding
 * the given subdirectories ('' is the directory itself). The test owns it and
 * removes it with removeScratchDir().
 *
 * @param  list<string>  $subdirectories
 */
function makeScratchDir(string $prefix, array $subdirectories = [''], int $mode = 0o755): string
{
    $dir = sys_get_temp_dir().'/'.$prefix.'-'.bin2hex(random_bytes(6));

    foreach ($subdirectories as $sub) {
        expect(@mkdir($dir.$sub, $mode, true))->toBeTrue("could not create scratch directory: {$dir}{$sub}");
    }

    return $dir;
}

function removeScratchDir(string $dir): void
{
    exec('rm -rf '.escapeshellarg($dir));
}

/**
 * Whether this test process runs as root — its effective uid, which is what a
 * script's root gate reads. getmyuid() is not that: it is the owner of the
 * running PHP file.
 */
function testProcessIsRoot(): bool
{
    return posix_geteuid() === 0;
}

/**
 * Copies a prepared scratch directory into another one, as though the
 * preparation had been run there.
 *
 * Preparing a simulated host is often most of what a test costs — a whole
 * provision, restore or recovery run — while the state it leaves never varies.
 * A test file can build it once into a template and give every test a copy.
 * But the simulated hosts record absolute paths: ownership and type tables, the
 * stubs' logs, release links, generated configuration. So every text file and
 * every link that names $template is rewritten to name $scratch, and then the
 * copy is checked. A file or link that still named $template would let a test
 * read or write the template instead of its own host, so that fails the test.
 * The path is also matched as JSON writes it (`\/tmp\/…`): registries and
 * reports built with json_encode() carry it escaped.
 */
function copyScratchTemplate(string $template, string $scratch): void
{
    exec('cp -a '.escapeshellarg($template.'/.').' '.escapeshellarg($scratch).' 2>&1', $output, $status);
    expect($status)->toBe(0, "could not copy {$template} into {$scratch}: ".implode("\n", $output));

    $entries = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($scratch, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    );

    $forms = [$template => $scratch, str_replace('/', '\\/', $template) => str_replace('/', '\\/', $scratch)];

    $namesTemplate = function (string $path) use ($template, $forms): bool {
        if (is_link($path)) {
            return str_starts_with((string) readlink($path), $template);
        }

        if (! is_file($path)) {
            return false;
        }

        $contents = (string) file_get_contents($path);

        foreach (array_keys($forms) as $form) {
            if (str_contains($contents, $form)) {
                return true;
            }
        }

        return false;
    };

    foreach ($entries as $entry) {
        $path = $entry->getPathname();

        if (! $namesTemplate($path)) {
            continue;
        }

        if (is_link($path)) {
            $target = (string) readlink($path);
            unlink($path);
            symlink($scratch.substr($target, strlen($template)), $path);
        } else {
            file_put_contents($path, strtr((string) file_get_contents($path), $forms));
        }
    }

    $stale = [];

    foreach ($entries as $entry) {
        if ($namesTemplate($entry->getPathname())) {
            $stale[] = $entry->getPathname();
        }
    }

    expect($stale)->toBe([], "the copy still names the template it came from ({$template})");
}

/**
 * A simulated host of KIND for OPTIONS: what BUILD makes, the first time a
 * worker asks for one; a copy of it every time after.
 *
 * Preparing a host is often most of what a test costs — the mail gateway's
 * real installer, run once or three times — while the host it leaves never
 * varies for the same options. So the first host a worker builds for a set of
 * options is kept as a template, and every later one is a copy:
 * copyScratchTemplate() rewrites the absolute paths the host records and
 * proves none still names the template, and the host's own description is
 * moved with it.
 *
 * What a file cannot carry (a running process) is not kept. REVIVE gives a
 * copy what it needs of that, or returns null when it cannot; the host is then
 * built afresh, so a copy is only ever a faster way to the same host. BUILD's
 * host must hold everything it is under its `scratch` directory.
 *
 * @param  array<string, mixed>  $options
 * @param  Closure(): array<string, mixed>  $build
 * @param  (Closure(array<string, mixed>): (array<string, mixed>|null))|null  $revive
 * @return array<string, mixed>
 */
function scratchHostFromTemplate(string $kind, array $options, Closure $build, ?Closure $revive = null): array
{
    /** @var array<string, array{0: string, 1: array<string, mixed>}> $templates */
    static $templates = [];

    $key = $kind."\0".serialize($options);

    if (isset($templates[$key])) {
        [$directory, $template] = $templates[$key];
        $scratch = makeScratchDir($kind);
        copyScratchTemplate($directory, $scratch);
        $host = scratchHostRelocated($template, $directory, $scratch);
        $host = $revive === null ? $host : $revive($host);

        if ($host !== null) {
            return $host;
        }

        removeScratchDir($scratch);
    }

    $host = $build();

    if (! isset($templates[$key])) {
        $directory = makeScratchDir($kind.'-template');
        register_shutdown_function(fn () => removeScratchDir($directory));
        copyScratchTemplate($host['scratch'], $directory);
        $templates[$key] = [$directory, scratchHostRelocated($host, $host['scratch'], $directory)];
    }

    return $host;
}

/**
 * A host's description with its paths moved from FROM to TO, its environment
 * included, and nothing a file cannot carry: the resources of a process it
 * started are left out.
 *
 * @param  array<array-key, mixed>  $host
 * @return array<array-key, mixed>
 */
function scratchHostRelocated(array $host, string $from, string $to): array
{
    $relocated = [];

    foreach ($host as $name => $value) {
        if (is_string($value)) {
            $relocated[$name] = strtr($value, [$from => $to]);
        } elseif (is_array($value)) {
            $relocated[$name] = scratchHostRelocated($value, $from, $to);
        } elseif (! is_resource($value) && gettype($value) !== 'resource (closed)') {
            $relocated[$name] = $value;
        }
    }

    return $relocated;
}

function infraScript(string $name): string
{
    return base_path('infrastructure/scripts/'.$name);
}

/**
 * A copy of a shipped script with two — and only two — mechanical rewrites,
 * so the real pipeline runs end to end without being root:
 *
 *   * every root-only `install -o root -g root` uses this process's own
 *     uid/gid instead;
 *   * `require_root` becomes a no-op, but ONLY when RGTEST_BYPASS_ROOT=true is
 *     explicitly set in the environment.
 *
 * Every line of restore logic under test is byte-identical to what ships. The
 * production root gate itself is proven separately, against the unpatched
 * script, by the "requires root" test in each file.
 */
function patchedInfraScript(string $scratch, string $name): string
{
    $path = $scratch.'/patched-'.$name;

    if (file_exists($path)) {
        return $path;
    }

    $source = File::get(infraScript($name));
    $source = str_replace('-o root', '-o '.getmyuid(), $source);
    $source = str_replace('-g root', '-g '.getmygid(), $source);

    // Anchored on the LAST library the script sources, so this works for the
    // restore primitives (common + restore-common) and for a script that
    // sources common alone — require_root only exists once the library
    // defining it has been loaded.
    $source = preg_replace(
        '/^(source "\$\{[A-Z_]*COMMON_FILE\}"\n)(?![\s\S]*^source "\$\{[A-Z_]*COMMON_FILE\}"\n)/m',
        "$1\nif [[ \"\${RGTEST_BYPASS_ROOT:-false}\" == true ]]; then require_root() { :; }; fi\n",
        $source,
        1,
    );

    file_put_contents($path, $source);
    chmod($path, 0o755);

    return $path;
}

function writeExecutable(string $path, string $body): string
{
    file_put_contents($path, $body);
    chmod($path, 0o755);

    return $path;
}

/**
 * A wrapper around one of the simulated host's executables that runs it
 * unchanged and then, when one of its arguments is exactly $argument (on every
 * call when $argument is null), runs the Bash in $hook.
 *
 * A failure handler is only exercised by a failure that lands at the right
 * moment, and the moment is usually "after this step and before that one":
 * a cron.d that stops accepting the scheduler entry once it has been moved
 * out, a guard that can no longer be re-labelled once the data is staged. The
 * step the moment follows is nearly always a call to one of these tools, so
 * the hook rides on that call instead of on a modified copy of the script
 * under test.
 *
 * The wrapper exits with the wrapped executable's own status, so the tool
 * still succeeds or fails exactly as the test configured it. Written beside
 * the executable it wraps, as <name>-hooked.
 */
function executableWithHook(string $executable, ?string $argument, string $hook): string
{
    $match = $argument === null
        ? 'matched=true'
        : 'matched=false; for argument in "$@"; do [[ "${argument}" == '.escapeshellarg($argument).' ]] && matched=true; done';

    return writeExecutable($executable.'-hooked', implode("\n", [
        '#!/usr/bin/env bash',
        escapeshellarg($executable).' "$@"',
        'status=$?',
        $match,
        'if [[ "${matched}" == true ]]; then',
        $hook,
        'fi',
        'exit "${status}"',
        '',
    ]));
}

/**
 * A host-global deployment.conf pointing PHP_BIN at the scratch php stub.
 * common validates and sources this file; it is never the installed default
 * path, so no root ownership is demanded of it.
 */
function deploymentConfFixture(string $scratch): string
{
    $path = $scratch.'/deployment.conf';

    file_put_contents($path, implode("\n", [
        "RELEASE_ID_REGEX='^v[0-9]+\\.[0-9]+\\.[0-9]+-[0-9]{8}-[0-9]{6}-[0-9a-f]{7,40}\$'",
        'PHP_BIN='.$scratch.'/bin/php',
        'PHP_FPM_SERVICE=php-noop-fpm',
        '',
    ]));

    return $path;
}

/**
 * The committed `targets` validator's source with its active allowlist
 * replaced by exactly these target IDs, for a scratch registry whose active
 * targets are fixtures. The committed declaration must be found, so a change
 * to it fails here rather than turning the patch into a silent no-op.
 */
function targetsSourceAllowingActive(string $source, string ...$targetIds): string
{
    $declaration = 'ACTIVE_ALLOWLIST=(staging-main tits-guru)';

    expect(substr_count($source, $declaration))->toBe(1, 'the targets validator no longer declares its active allowlist as: '.$declaration);

    return str_replace($declaration, 'ACTIVE_ALLOWLIST=('.implode(' ', $targetIds).')', $source);
}

/**
 * The committed registry, decoded, with these targets' lifecycles replaced —
 * e.g. ['tits-guru' => 'planned'] for the shape a planned production target
 * has, which a test of a refusal needs now that every committed target is
 * active. Nothing else about any target changes.
 *
 * @param  array<string, string>  $lifecycles
 * @return array<string, mixed>
 */
function committedRegistryWithLifecycles(array $lifecycles): array
{
    $registry = json_decode(File::get(base_path('infrastructure/config/deployment-targets.json')), true, 512, JSON_THROW_ON_ERROR);

    foreach ($lifecycles as $targetId => $lifecycle) {
        expect($registry['targets'])->toHaveKey($targetId);
        $registry['targets'][$targetId]['lifecycle'] = $lifecycle;
    }

    return $registry;
}

/**
 * The committed registry as it was before tits-guru's activation: tits-guru
 * planned. Every mail world these tests simulate — the held gateway, the
 * outbound activation, the inbound receiver — was entered while tits-guru was
 * planned, and a held target that is active is not a valid routing at all.
 *
 * @return array<string, mixed>
 */
function preActivationRegistry(): array
{
    return committedRegistryWithLifecycles(['tits-guru' => 'planned']);
}

/**
 * Write a mutated copy of the committed registry and return its path.
 *
 * The mutation is a jq program applied to the real file, so every negative case
 * starts from a registry that is otherwise valid — proving the specific rule
 * under test is what rejects it.
 *
 * The jq exit code is asserted: a failed mutation would otherwise leave an
 * empty file behind and every "rejected" assertion would pass for the wrong
 * reason.
 *
 * Caller owns the returned path and should unlink it.
 */
function buildMutatedRegistry(string $jqProgram): string
{
    $path = sys_get_temp_dir().'/target-registry-'.uniqid().'.json';

    $build = sprintf(
        'jq %s %s > %s',
        escapeshellarg($jqProgram),
        escapeshellarg(base_path('infrastructure/config/deployment-targets.json')),
        escapeshellarg($path),
    );

    exec($build.' 2>&1', $buildOutput, $buildExit);

    // The caller never learns the path of one that could not be built, so it is taken away here.
    if ($buildExit !== 0 || (int) @filesize($path) === 0) {
        @unlink($path);
    }

    expect($buildExit)->toBe(
        0,
        "could not build mutated registry with [{$jqProgram}]:\n".implode("\n", $buildOutput),
    );
    expect(is_file($path))->toBeTrue("mutation produced an empty registry: {$jqProgram}");

    return $path;
}

/**
 * preActivationRegistry() as a file, written once per process: the default
 * registry of the operations suites, whose planned target is tits-guru — the
 * target every operation must refuse — and whose active target is staging-main.
 */
function preActivationRegistryPath(): string
{
    static $path = null;

    if ($path === null || ! is_file($path)) {
        $path = writeCommittedRegistryWithLifecycles(
            sys_get_temp_dir().'/rateguru-pre-activation-registry-'.getmypid().'-'.bin2hex(random_bytes(4)).'.json',
            ['tits-guru' => 'planned'],
        );
        $written = $path;
        register_shutdown_function(static fn () => @unlink($written));
    }

    return $path;
}

/**
 * committedRegistryWithLifecycles() written to $path, formatted the way the
 * committed registry is. Returns $path.
 *
 * @param  array<string, string>  $lifecycles
 */
function writeCommittedRegistryWithLifecycles(string $path, array $lifecycles): string
{
    file_put_contents($path, json_encode(committedRegistryWithLifecycles($lifecycles), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

    return $path;
}

/**
 * A registry declaring one fully valid, lifecycle=active `parity-target`
 * whose paths all live inside the scratch tree, plus the patched `targets`
 * validator that accepts it (the shipped validator allows only its reviewed
 * targets to be active).
 *
 * @return array{0: string, 1: string} [registryPath, targetsCliPath]
 */
function parityRegistryFixture(string $scratch, array $options = []): array
{
    // Memoised per scratch directory and option set. Every infrastructure
    // script invocation resolves this fixture, and a full restore or recovery
    // makes six or seven of them — so re-writing both files and re-running the
    // registry validator on each call was paying for the same answer dozens of
    // times per test.
    static $cache = [];

    $key = $scratch.'|'.md5(serialize($options));

    if (isset($cache[$key])) {
        return $cache[$key];
    }

    $account = trim((string) shell_exec('id -un'));
    $group = trim((string) shell_exec('id -gn'));

    $patched = File::get(base_path('infrastructure/scripts/targets'));
    $patched = targetsSourceAllowingActive($patched, 'parity-target');
    $patched = str_replace('elif [[ "${application_root}" != /home/www/rateguru/* ]]; then', 'elif false; then', $patched);
    $patched = str_replace('elif [[ "${incoming}" != /home/* ]]; then', 'elif false; then', $patched);
    $patched = str_replace('if [[ "${code_group}" == "${runtime_group}" ]]; then', 'if false; then', $patched);
    $patched = str_replace('if [[ "${code_group}" == "${runtime_user}" ]]; then', 'if false; then', $patched);

    $targetsPath = writeExecutable($scratch.'/parity-targets', $patched);

    $registry = [
        'schema_version' => 1,
        'targets' => [
            'parity-target' => [
                'id' => 'parity-target',
                'lifecycle' => $options['lifecycle'] ?? 'active',
                // An active production parity-target's mail goes out signed
                // (recoveryMaterialMailWorld), so its DKIM key is part of its
                // recovery material.
                'environment_class' => $options['environment_class'] ?? 'staging',
                'application_root' => $scratch.'/target',
                'runtime_user' => $account,
                'runtime_group' => $group,
                'deploy_user' => 'parity-deploy',
                'code_group' => $group,
                'incoming_artifacts' => $scratch.'/incoming',
                'release_retention' => 5,
                'database' => [
                    'name' => $options['database'] ?? 'parity_db',
                    'application_role' => $options['role'] ?? 'parity_app',
                ],
                'health' => ['url' => 'http://127.0.0.1/', 'host_header' => 'parity.internal'],
                'public_hostnames' => ['parity.example'],
                'backup' => [
                    'namespace' => $options['namespace'] ?? 'parity',
                    'local_retention_days' => 14,
                    'offsite_retention_days' => 30,
                    'minimum_retained_backups' => 2,
                ],
                'php_fpm' => ['pool' => 'parity-pool', 'socket' => '/run/php/parity.sock'],
                'supervisor' => ['program' => 'parity-queue', 'queue' => 'parity'],
                'scheduler' => ['name' => 'parity-scheduler'],
                'nginx' => ['site_name' => 'parity-site', 'internal_hostname' => 'parity.internal'],
                'environment_template' => 'infrastructure/templates/environment/staging.env.example',
            ],
            'planned-target' => [
                'id' => 'planned-target',
                'lifecycle' => 'planned',
                'environment_class' => 'production',
                'application_root' => $scratch.'/planned',
                // Distinct identities from parity-target: the registry
                // validator rejects two targets sharing a runtime user,
                // runtime group or code group. Nothing ever uses these — a
                // planned target is rejected before any identity is read.
                'runtime_user' => 'planned-runtime',
                'runtime_group' => 'planned-runtime',
                'deploy_user' => 'planned-deploy',
                'code_group' => 'planned-code',
                'incoming_artifacts' => $scratch.'/planned-incoming',
                'release_retention' => 5,
                'database' => ['name' => 'planned_db', 'application_role' => 'planned_app'],
                'health' => ['url' => 'http://127.0.0.1/', 'host_header' => 'planned.internal'],
                'public_hostnames' => ['planned.example'],
                'backup' => [
                    'namespace' => 'planned',
                    'local_retention_days' => 14,
                    'offsite_retention_days' => 30,
                    'minimum_retained_backups' => 2,
                ],
                'php_fpm' => ['pool' => 'planned-pool', 'socket' => '/run/php/planned.sock'],
                'supervisor' => ['program' => 'planned-queue', 'queue' => 'planned'],
                'scheduler' => ['name' => 'planned-scheduler'],
                'nginx' => ['site_name' => 'planned-site', 'internal_hostname' => 'planned.internal'],
                'environment_template' => 'infrastructure/templates/environment/tits-guru.env.example',
            ],
        ],
    ];

    $registryPath = $scratch.'/registry.json';
    file_put_contents($registryPath, json_encode($registry, JSON_PRETTY_PRINT));

    exec(escapeshellarg($targetsPath).' validate --file '.escapeshellarg($registryPath).' 2>&1', $out, $exit);
    expect($exit)->toBe(0, "parity registry fixture failed validation:\n".implode("\n", $out));

    return $cache[$key] = [$registryPath, $targetsPath];
}

/**
 * A `KEY=VALUE` file — an environment template, or a service's env file — as an
 * ordered map, ignoring blank and commented lines. Values are returned verbatim
 * (trailing CR stripped), quotes included.
 *
 * @return array<string, string>
 */
function envFileValues(string $path): array
{
    $full = base_path($path);

    expect(File::exists($full))->toBeTrue("missing env file: {$path}");

    $out = [];

    foreach (preg_split('/\R/', File::get($full)) as $line) {
        $trimmed = trim($line);

        if ($trimmed === '' || str_starts_with($trimmed, '#') || ! str_contains($trimmed, '=')) {
            continue;
        }

        [$key, $value] = explode('=', $trimmed, 2);
        $out[trim($key)] = rtrim($value, "\r");
    }

    return $out;
}

/*
|--------------------------------------------------------------------------
| The staging mail-capture slice on a simulated host
|--------------------------------------------------------------------------
|
| install-mail-capture, status-mail-capture and verify-mail-capture ask the
| host the same questions — systemctl, ss, the two HTTP APIs, journalctl — so
| their tests answer them from one set of stubs on PATH. Every answer comes
| from a plain file in the workspace's state directory, every state-changing
| call writes those files back, and every call is logged to state/calls.
*/

/**
 * A throwaway workspace: command stubs in bin/, the files that drive them in
 * state/. The test owns it and removes it with removeScratchDir($root).
 *
 * The stubs and the files they read:
 *
 *   systemctl   <unit>.active / .sub / .enabled / .nrestarts / .result /
 *               .exec_status; fail_<verb>_<unit> makes that verb fail;
 *               <unit>.nrestarts_step makes NRestarts climb on every read (a
 *               restart loop); <unit>.stops lists units that go down with it.
 *   ss          listeners — one "host:port" per line.
 *   curl        apis — an API answers while one of its endpoints is listed;
 *               messages-<port> — "<id> <subject>" per stored message;
 *               messages-body-<port> — a raw body for GET /api/v1/messages;
 *               downloads/<archive> — what a release download receives.
 *   nginx       nginx_invalid makes `nginx -t` fail.
 *   journalctl  journal-<unit> — what the unit's journal holds.
 *   sleep       nothing: the scripts' bounded waits run without waiting.
 *
 * @return array{root:string, bin:string, state:string}
 */
function mailCaptureStubWorkspace(): array
{
    $root = makeScratchDir('mail-capture-host', ['', '/bin', '/state', '/state/downloads'], 0o700);
    $bin = $root.'/bin';
    $state = $root.'/state';

    $systemctl = <<<'SH'
#!/usr/bin/env bash
set -uo pipefail
state_dir="${STUB_STATE_DIR}"
printf '%s\n' "systemctl $*" >>"${state_dir}/calls"
read_state() { cat "${state_dir}/$1" 2>/dev/null || printf '%s' "$2"; }

cmd="${1:-}"
shift || true

unit="" quiet=false
for arg in "$@"; do
    case "${arg}" in
        --quiet) quiet=true ;;
        --*) ;;
        *) [[ -n "${unit}" ]] || unit="${arg}" ;;
    esac
done

case "${cmd}" in
    show)
        prop=""
        for arg in "$@"; do
            case "${arg}" in --property=*) prop="${arg#--property=}" ;; esac
        done
        case "${prop}" in
            ActiveState) read_state "${unit}.active" inactive ;;
            SubState) read_state "${unit}.sub" dead ;;
            Result) read_state "${unit}.result" success ;;
            ExecMainStatus) read_state "${unit}.exec_status" 0 ;;
            NRestarts)
                count="$(read_state "${unit}.nrestarts" 0)"
                # A ".nrestarts_step" marker makes the counter climb on every
                # read: that is a service restarting under the caller.
                if [[ -f "${state_dir}/${unit}.nrestarts_step" ]]; then
                    printf '%s' "$((count + 1))" >"${state_dir}/${unit}.nrestarts"
                fi
                printf '%s' "${count}"
                ;;
            *) printf '' ;;
        esac
        printf '\n'
        ;;
    is-enabled)
        current="$(read_state "${unit}.enabled" not-found)"
        [[ "${quiet}" == true ]] || printf '%s\n' "${current}"
        [[ "${current}" == enabled || "${current}" == enabled-runtime ]] || exit 1
        ;;
    is-active)
        current="$(read_state "${unit}.active" inactive)"
        [[ "${quiet}" == true ]] || printf '%s\n' "${current}"
        [[ "${current}" == active ]] || exit 3
        ;;
    enable)
        [[ ! -f "${state_dir}/fail_enable_${unit}" ]] || exit 1
        printf 'enabled' >"${state_dir}/${unit}.enabled"
        ;;
    disable)
        [[ ! -f "${state_dir}/fail_disable_${unit}" ]] || exit 1
        printf 'disabled' >"${state_dir}/${unit}.enabled"
        ;;
    mask)
        printf 'masked' >"${state_dir}/${unit}.enabled"
        ;;
    restart|start)
        if [[ -f "${state_dir}/fail_restart_${unit}" ]]; then
            printf 'failed' >"${state_dir}/${unit}.active"
            printf 'failed' >"${state_dir}/${unit}.sub"
            exit 1
        fi
        printf 'active' >"${state_dir}/${unit}.active"
        printf 'running' >"${state_dir}/${unit}.sub"
        ;;
    stop)
        [[ ! -f "${state_dir}/fail_stop_${unit}" ]] || exit 1
        for stopped in "${unit}" $(cat "${state_dir}/${unit}.stops" 2>/dev/null); do
            printf 'inactive' >"${state_dir}/${stopped}.active"
            printf 'dead' >"${state_dir}/${stopped}.sub"
        done
        ;;
    reload)
        [[ ! -f "${state_dir}/fail_reload_${unit}" ]] || exit 1
        ;;
    *) ;;
esac
exit 0
SH;

    $ss = <<<'SH'
#!/usr/bin/env bash
set -uo pipefail
while read -r hostport; do
    [[ -n "${hostport}" ]] || continue
    printf 'LISTEN 0 4096 %s 0.0.0.0:*\n' "${hostport}"
done <"${STUB_STATE_DIR}/listeners"
exit 0
SH;

    // Mailpit (8025) names a message's identifier "ID" and deletes by
    // {"IDs": [...]}; Mailtrap Local (3550) uses "id" and {"ids": [...]}. The
    // stub keeps the two dialects apart, so a cleanup that used the wrong key
    // would leave its messages behind.
    $curl = <<<'SH'
#!/usr/bin/env bash
set -uo pipefail
state_dir="${STUB_STATE_DIR}"
printf '%s\n' "curl $*" >>"${state_dir}/calls"

url="" output="" method="GET" data="" previous=""
for arg in "$@"; do
    case "${previous}" in
        --output) output="${arg}" ;;
        -X) method="${arg}" ;;
        -d) data="${arg}" ;;
    esac
    case "${arg}" in http://*|https://*) url="${arg}" ;; esac
    previous="${arg}"
done

if [[ -n "${output}" ]]; then
    served="${state_dir}/downloads/${url##*/}"
    [[ -f "${served}" ]] || exit 22
    cp "${served}" "${output}"
    exit 0
fi

base="${url%%/api/*}"
grep -Fq "${base}/" "${state_dir}/apis" 2>/dev/null || exit 7

port="${base##*:}"
store="${state_dir}/messages-${port}"
id_key="id"
[[ "${port}" != 8025 ]] || id_key="ID"

case "${method} ${url#"${base}"}" in
    "GET /api/v1/search?query="*)
        token="${url#*query=}"
        separator=""
        printf '{"messages":['
        if [[ -f "${store}" ]]; then
            while read -r id subject; do
                [[ "${subject}" == "${token}" ]] || continue
                printf '%s{"%s":"%s"}' "${separator}" "${id_key}" "${id}"
                separator=","
            done <"${store}"
        fi
        printf ']}\n'
        ;;
    "GET /api/v1/messages")
        if [[ -f "${state_dir}/messages-body-${port}" ]]; then
            cat "${state_dir}/messages-body-${port}"
            exit 0
        fi
        count=0
        [[ ! -f "${store}" ]] || count="$(wc -l <"${store}")"
        printf '{"messages_count":%d,"total":%d}\n' "${count}" "${count}"
        ;;
    "DELETE /api/v1/messages")
        printf '%s %s\n' "${port}" "${data}" >>"${state_dir}/deletions"
        ids=" $(jq -r ".${id_key}s[]?" <<<"${data}" 2>/dev/null | tr '\n' ' ') "
        if [[ -f "${store}" ]]; then
            while read -r id subject; do
                [[ "${ids}" == *" ${id} "* ]] || printf '%s %s\n' "${id}" "${subject}"
            done <"${store}" >"${store}.kept"
            mv "${store}.kept" "${store}"
        fi
        ;;
    *)
        printf '{}\n'
        ;;
esac
exit 0
SH;

    $nginx = <<<'SH'
#!/usr/bin/env bash
set -uo pipefail
printf '%s\n' "nginx $*" >>"${STUB_STATE_DIR}/calls"
if [[ -f "${STUB_STATE_DIR}/nginx_invalid" ]]; then
    printf 'nginx: configuration file test failed\n' >&2
    exit 1
fi
printf 'nginx: configuration file test is successful\n'
exit 0
SH;

    $journalctl = <<<'SH'
#!/usr/bin/env bash
set -uo pipefail
printf '%s\n' "journalctl $*" >>"${STUB_STATE_DIR}/calls"
unit="" previous=""
for arg in "$@"; do
    [[ "${previous}" != -u ]] || unit="${arg}"
    previous="${arg}"
done
cat "${STUB_STATE_DIR}/journal-${unit}" 2>/dev/null
exit 0
SH;

    $sleep = <<<'SH'
#!/usr/bin/env bash
printf '%s\n' "sleep $*" >>"${STUB_STATE_DIR}/calls"
exit 0
SH;

    foreach (['systemctl' => $systemctl, 'ss' => $ss, 'curl' => $curl, 'nginx' => $nginx, 'journalctl' => $journalctl, 'sleep' => $sleep] as $name => $body) {
        writeExecutable($bin.'/'.$name, rtrim($body, "\n")."\n");
    }

    foreach (['calls', 'listeners', 'apis'] as $file) {
        file_put_contents($state.'/'.$file, '');
    }

    return ['root' => $root, 'bin' => $bin, 'state' => $state];
}

/**
 * All four loopback listeners up and both HTTP APIs answering — what two
 * serving services look like from outside, whatever systemd says.
 */
function mailCaptureServingEndpoints(string $state): void
{
    file_put_contents(
        $state.'/listeners',
        "127.0.0.2:3535\n127.0.0.1:3550\n127.0.0.1:1025\n127.0.0.1:8025\n",
    );
    file_put_contents(
        $state.'/apis',
        "http://127.0.0.1:3550/api/v1/version\nhttp://127.0.0.1:8025/api/v1/info\n",
    );
}

/**
 * Record the state of two enabled, active, serving mail-capture services.
 */
function mailCaptureHealthyState(string $state): void
{
    foreach (['staging-mailtrap-local.service', 'staging-mailpit.service'] as $unit) {
        file_put_contents($state.'/'.$unit.'.active', 'active');
        file_put_contents($state.'/'.$unit.'.sub', 'running');
        file_put_contents($state.'/'.$unit.'.enabled', 'enabled');
        file_put_contents($state.'/'.$unit.'.nrestarts', '0');
    }

    mailCaptureServingEndpoints($state);
}

/**
 * Run a command with the workspace's stubs first on PATH.
 *
 * @param  list<string>  $command
 * @param  array<string, string>  $env
 * @return array{exit:int, output:string}
 */
function mailCaptureRun(array $workspace, array $command, array $env = []): array
{
    $environment = array_merge(getenv(), [
        'STUB_STATE_DIR' => $workspace['state'],
        'PATH' => $workspace['bin'].':'.(getenv('PATH') ?: '/usr/bin:/bin'),
        // Deterministic stubs: the bounded waits only need to be non-zero.
        'MAIL_CAPTURE_RUNTIME_WAIT' => '1',
        'MAIL_CAPTURE_STABILITY_WAIT' => '1',
    ], $env);

    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $workspace['root'], $environment);
    expect($process)->not->toBeFalse('could not start '.implode(' ', $command));

    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    return ['exit' => proc_close($process), 'output' => rtrim($output, "\n")];
}

/** Every stubbed command the workspace has seen, in order. */
function mailCaptureCalls(array $workspace): array
{
    return array_values(array_filter(explode("\n", (string) file_get_contents($workspace['state'].'/calls'))));
}

/**
 * status-mail-capture against the workspace's stubs, reading the host files
 * from $fsRoot through the gated seam.
 *
 * @return array{exit:int, output:string}
 */
function mailCaptureStatus(array $workspace, string $fsRoot): array
{
    return mailCaptureRun($workspace, ['bash', infraScript('status-mail-capture')], [
        'RATEGURU_ALLOW_TEST_OVERRIDES' => 'true',
        'RATEGURU_MAILCAPTURE_FS_ROOT' => $fsRoot,
    ]);
}

/*
|--------------------------------------------------------------------------
| The mail routing CLI, as its tests and the mail gateway's tests drive it
|--------------------------------------------------------------------------
|
| MailRoutingPolicyTest proves the policy; MailGatewayTest renders Postfix
| from the plans it produces. Both run the shipped mail-routing script the
| same way, with the same synthetic demo-shop target, so the runner lives
| here once.
*/

function mailRoutingScript(): string
{
    return base_path('infrastructure/scripts/mail-routing');
}

/**
 * A synthetic production brand's policy. Its identity, its domains and its port
 * appear nowhere in the shipped implementation or the committed configuration.
 *
 * @return array<string, mixed>
 */
function mailRoutingDemoShopPolicy(): array
{
    return [
        'submission' => ['host' => '127.0.0.1', 'port' => 2599],
        'delivery_mode' => 'held',
        'mail_domain' => 'demo-shop.example',
        'default_from' => 'hello@demo-shop.example',
        'bounce_domain' => 'bounce.demo-shop.example',
        'reply_domain' => 'reply.demo-shop.example',
    ];
}

/**
 * The synthetic production brand's policy, delivered outbound by direct SMTP:
 * the same reviewed identity as its held policy, plus its transport kind.
 *
 * @return array<string, mixed>
 */
function mailRoutingDemoShopOutboundPolicy(): array
{
    return [
        ...mailRoutingDemoShopPolicy(),
        'delivery_mode' => 'outbound',
        'outbound' => ['kind' => 'direct'],
    ];
}

/*
|--------------------------------------------------------------------------
| The mail identity CLI and the material it judges
|--------------------------------------------------------------------------
|
| MailIdentityTest proves infrastructure/scripts/mail-identity itself;
| InstallTargetPrerequisitesTest installs the DKIM keys it judges, and
| ConfigureRateGuruTargetActionTest stages them. All three need the same real
| keys and the same synthetic demo-shop identity, so they live here once.
*/

function mailIdentityScript(): string
{
    return base_path('infrastructure/scripts/mail-identity');
}

/**
 * A real key of one kind, generated once per test process by OpenSSL itself, so
 * every verdict is checked against genuine material rather than a shape a test
 * invented. Kinds: rsa2048, rsa2048-pkcs1, rsa3072, rsa1024, ec, ed25519,
 * encrypted, public, certificate, key-and-certificate, junk.
 */
function mailIdentityKey(string $kind): string
{
    static $dir = null;

    if ($dir === null) {
        // Removed when the test process ends, with every key made into it.
        $dir = makeScratchDir('mail-identity-keys', [''], 0o700);
        register_shutdown_function(static fn () => removeScratchDir($dir));
    }

    $path = "{$dir}/{$kind}.pem";

    if (is_file($path)) {
        return $path;
    }

    $openssl = static function (string $arguments) use ($kind): void {
        exec('openssl '.$arguments.' 2>&1', $output, $status);
        expect($status)->toBe(0, "openssl could not make the {$kind} test key:\n".implode("\n", $output));
    };

    $rsa = static fn (int $bits, string $to) => $openssl('genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:'.$bits.' -out '.escapeshellarg($to));

    match ($kind) {
        'rsa2048' => $rsa(2048, $path),
        'rsa3072' => $rsa(3072, $path),
        'rsa1024' => $rsa(1024, $path),
        'rsa2048-pkcs1' => $openssl('rsa -in '.escapeshellarg(mailIdentityKey('rsa2048')).' -traditional -out '.escapeshellarg($path)),
        'ec' => $openssl('genpkey -algorithm EC -pkeyopt ec_paramgen_curve:P-256 -out '.escapeshellarg($path)),
        'ed25519' => $openssl('genpkey -algorithm ED25519 -out '.escapeshellarg($path)),
        'encrypted' => $openssl('genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:2048 -aes256 -pass pass:a-passphrase -out '.escapeshellarg($path)),
        'public' => $openssl('pkey -in '.escapeshellarg(mailIdentityKey('rsa2048')).' -pubout -out '.escapeshellarg($path)),
        'certificate' => $openssl('req -x509 -key '.escapeshellarg(mailIdentityKey('rsa2048')).' -subj /CN=mail-identity-test -days 1 -out '.escapeshellarg($path)),
        'key-and-certificate' => file_put_contents($path, file_get_contents(mailIdentityKey('rsa2048')).file_get_contents(mailIdentityKey('certificate'))),
        'junk' => file_put_contents($path, "this is not a key\n"),
    };

    chmod($path, 0o600);

    return $path;
}

/**
 * The base64 SubjectPublicKeyInfo of a private key, derived by PHP's own
 * OpenSSL binding — an independent witness for what mail-identity derives.
 */
function mailIdentityPublicKey(string $privateKeyPath): string
{
    $key = openssl_pkey_get_private((string) file_get_contents($privateKeyPath));
    expect($key)->not->toBeFalse('PHP could not read the test key');

    $pem = openssl_pkey_get_details($key)['key'];

    return preg_replace('/-----[^-]+-----|\s+/', '', $pem);
}

function mailIdentityScratch(): string
{
    return makeScratchDir('mail-identity', ['', '/bin', '/fs', '/dns', '/config']);
}

/**
 * Stubs for dig and ip, and the environment that points mail-identity at them
 * and at the scratch filesystem root.
 *
 * $answers maps "TYPE name" to a list of rdata strings exactly as dig prints
 * them, or to ['exit' => N] for a resolver that never answered, or to
 * ['status' => 'SERVFAIL', ...rdata] for one that answered with a failure. A
 * name with no entry is NXDOMAIN. $ipv4 is the source address of this host's
 * route to the Internet; null means the host has no route at all.
 *
 * Such an answer is public DNS: both public resolvers, 1.1.1.1 and 8.8.8.8,
 * give it — and so does the host's own resolver, the one a query without an
 * `@server` reaches. "@RESOLVER TYPE name" replaces the answer of that one
 * resolver alone, where RESOLVER is 1.1.1.1, 8.8.8.8 or `default` for the
 * host's own; "@RESOLVER *" answers every question put to it. Any other
 * `@server` is refused, and every query is logged to dns/queries.log as
 * "RESOLVER TYPE name". With STUB_DIG_IGNORES_SERVER set, dig drops the
 * `@server` it was given and asks the host's own resolver, the way code that
 * never named one would.
 *
 * The same environment stands in for the signing verifier readiness asks
 * (verify-mail-signing --read-only): on this simulated host no signer is
 * installed, so it refuses, until mailIdentitySigningVerdict() says otherwise.
 *
 * @param  array<string, list<string>|array<string, mixed>>  $answers
 * @return array<string, string>
 */
function mailIdentityDnsHost(string $scratch, array $answers, ?string $ipv4 = '203.0.113.10'): array
{
    // Each call states the whole DNS: no answer from an earlier call survives
    // it. The query log does.
    foreach (glob("{$scratch}/dns/*") ?: [] as $earlier) {
        if (basename($earlier) !== 'queries.log') {
            is_dir($earlier) ? File::deleteDirectory($earlier) : unlink($earlier);
        }
    }

    foreach ($answers as $question => $answer) {
        $dir = "{$scratch}/dns";

        if (str_starts_with($question, '@')) {
            [$resolver, $question] = explode(' ', substr($question, 1), 2);
            expect(['1.1.1.1', '8.8.8.8', 'default'])->toContain($resolver);

            $dir .= "/{$resolver}";
            @mkdir($dir, 0o755, true);
        }

        [$type, $name] = explode(' ', $question, 2) + [1 => ''];

        $lines = isset($answer['exit'])
            ? ["exit {$answer['exit']}"]
            : ['status '.($answer['status'] ?? 'NOERROR'), ...array_values(array_filter($answer, 'is_int', ARRAY_FILTER_USE_KEY))];

        file_put_contents($dir.'/'.($type === '*' ? '_every_question' : "{$type}_{$name}"), implode("\n", $lines)."\n");
    }

    file_put_contents($scratch.'/bin/dig', <<<'STUB'
        #!/bin/bash
        type="${@: -2:1}"
        name="${@: -1}"
        resolver=default
        for argument in "$@"; do
            case "${argument}" in
                @*)
                    [[ "${resolver}" == default ]] || { echo ';; stub dig: more than one @server' >&2; exit 64; }
                    resolver="${argument#@}"
                    ;;
            esac
        done
        [[ -z "${STUB_DIG_IGNORES_SERVER:-}" ]] || resolver=default
        printf '%s %s %s\n' "${resolver}" "${type}" "${name}" >> "${STUB_DNS}/queries.log"
        case "${resolver}" in
            1.1.1.1|8.8.8.8|default) ;;
            *) echo ";; stub dig: no such resolver in this test: ${resolver}" >&2; exit 64 ;;
        esac
        answer="${STUB_DNS}/${type}_${name}"
        [[ ! -f "${STUB_DNS}/${resolver}/${type}_${name}" ]] || answer="${STUB_DNS}/${resolver}/${type}_${name}"
        [[ ! -f "${STUB_DNS}/${resolver}/_every_question" ]] || answer="${STUB_DNS}/${resolver}/_every_question"
        status=NXDOMAIN
        if [[ -f "${answer}" ]]; then
            first="$(head -n 1 "${answer}")"
            case "${first}" in
                exit\ *) echo ';; connection timed out; no servers could be reached'; exit "${first#exit }" ;;
                status\ *) status="${first#status }" ;;
            esac
        fi
        printf ';; Got answer:\n;; ->>HEADER<<- opcode: QUERY, status: %s, id: 4242\n;; flags: qr rd ra; QUERY: 1, ANSWER: 1, AUTHORITY: 0, ADDITIONAL: 1\n\n;; OPT PSEUDOSECTION:\n; EDNS: version: 0, flags:; udp: 1232\n;; ANSWER SECTION:\n' "${status}"
        if [[ -f "${answer}" ]]; then
            tail -n +2 "${answer}" | while IFS= read -r rdata; do
                [[ -n "${rdata}" ]] && printf '%s.\t300\tIN\t%s\t%s\n' "${name}" "${type}" "${rdata}"
            done
        fi
        exit 0
        STUB."\n");

    $route = $ipv4 === null
        ? "#!/bin/bash\necho 'RTNETLINK answers: Network is unreachable' >&2\nexit 2\n"
        : "#!/bin/bash\nprintf '1.1.1.1 via 203.0.113.1 dev eth0 src %s uid 0\\n    cache\\n' '{$ipv4}'\n";
    file_put_contents($scratch.'/bin/ip', $route);

    file_put_contents($scratch.'/bin/verify-mail-signing', <<<'STUB'
        #!/bin/bash
        printf '%s\n' "$*" >> "${STUB_SIGNING}/calls.log"
        if [[ "$(cat "${STUB_SIGNING}/verdict" 2>/dev/null)" == pass ]]; then
            echo "  PASS the signer and the gateway's wiring of this target (simulated)"
            exit 0
        fi
        echo "  FAIL the signer: install-mail-signing --verify --target ${3:-} (exit 1) — no signer on this simulated host"
        exit 1
        STUB."\n");

    @mkdir($scratch.'/signing', 0o755, true);

    chmod($scratch.'/bin/dig', 0o755);
    chmod($scratch.'/bin/ip', 0o755);
    chmod($scratch.'/bin/verify-mail-signing', 0o755);

    return [
        'RATEGURU_MAILIDENTITY_DIG_BIN' => $scratch.'/bin/dig',
        'RATEGURU_MAILIDENTITY_IP_BIN' => $scratch.'/bin/ip',
        'RATEGURU_MAILIDENTITY_FS_ROOT' => $scratch.'/fs',
        'RATEGURU_MAILIDENTITY_SIGNING_VERIFIER_BIN' => $scratch.'/bin/verify-mail-signing',
        'STUB_DNS' => $scratch.'/dns',
        'STUB_SIGNING' => $scratch.'/signing',
    ];
}

/**
 * What the simulated signing verifier of mailIdentityDnsHost() answers: pass
 * when a signer and its wiring would verify, refuse otherwise.
 */
function mailIdentitySigningVerdict(string $scratch, bool $passes): void
{
    @mkdir($scratch.'/signing', 0o755, true);
    file_put_contents($scratch.'/signing/verdict', $passes ? "pass\n" : "fail\n");
}

/**
 * Every call the simulated signing verifier received, as its argument list.
 *
 * @return list<string>
 */
function mailIdentitySigningCalls(string $scratch): array
{
    return array_values(array_filter(explode("\n", (string) @file_get_contents($scratch.'/signing/calls.log'))));
}

/**
 * Every query the dig stub of mailIdentityDnsHost() received, in order, as
 * "RESOLVER TYPE name".
 *
 * @return list<string>
 */
function mailIdentityDnsQueries(string $scratch): array
{
    return array_values(array_filter(explode("\n", (string) @file_get_contents($scratch.'/dns/queries.log'))));
}

/** Install KIND as TARGET's key for SELECTOR under the scratch root. */
function mailIdentityInstallKey(string $scratch, string $target, string $selector, string $kind = 'rsa2048'): string
{
    $dir = "{$scratch}/fs/etc/opendkim/keys/{$target}";
    @mkdir($dir, 0o700, true);
    copy(mailIdentityKey($kind), "{$dir}/{$selector}.private");
    chmod("{$dir}/{$selector}.private", 0o600);

    return "{$dir}/{$selector}.private";
}

/**
 * The DNS a correctly published tits.guru answers, with the DKIM value split
 * into the chunks a DNS provider serves a long TXT record in.
 *
 * @return array<string, list<string>>
 */
function mailIdentityGoodDns(string $publicKey, string $ipv4 = '203.0.113.10', string $domain = 'tits.guru', string $selector = 'rg1', string $mta = 'mta1.tits.guru'): array
{
    $octets = explode('.', $ipv4);
    $chunks = str_split('v=DKIM1; k=rsa; p='.$publicKey, 200);

    return [
        "A {$mta}" => [$ipv4],
        'PTR '.implode('.', array_reverse($octets)).'.in-addr.arpa' => ["{$mta}."],
        "TXT {$domain}" => ["\"v=spf1 ip4:{$ipv4} -all\"", '"site-verification=abc123"'],
        "TXT {$selector}._domainkey.{$domain}" => ['"'.implode('" "', $chunks).'"'],
        "TXT _dmarc.{$domain}" => ['"v=DMARC1; p=none; adkim=s; aspf=s"'],
    ];
}

/** The base64 body lines of a PEM file — what must never appear in any output. */
function mailIdentityKeyBodyLines(string $path): array
{
    return array_values(array_filter(
        preg_split('/\R/', (string) file_get_contents($path)),
        static fn (string $line): bool => $line !== '' && ! str_starts_with($line, '-----'),
    ));
}

/**
 * No line of the key file reached OUTPUT. The public modulus is the one part a
 * private key shares with its public key — and a PKCS#1 key encodes it at the
 * same base64 alignment as the published DKIM value — so a line that is part of
 * the public key is public, and is skipped.
 */
function expectNoKeyMaterial(string $output, string $keyPath): void
{
    $public = openssl_pkey_get_private((string) file_get_contents($keyPath)) === false
        ? ''
        : mailIdentityPublicKey($keyPath);

    foreach (mailIdentityKeyBodyLines($keyPath) as $line) {
        $probe = substr($line, 0, 24);

        if ($public !== '' && str_contains($public, $probe)) {
            continue;
        }

        expect(str_contains($output, $probe))->toBeFalse('private key material reached the output');
    }

    expect($output)->not->toContain('PRIVATE KEY');
}

/**
 * The four reviewed configuration files mail identity is judged from, written
 * into DIR: the committed ones — the registry as preActivationRegistry() has
 * it unless `registry` is given — plus, unless `demo-shop` is false, the
 * synthetic demo-shop target in the registry, in mail routing (`mode` held or
 * outbound), and in mail identity (`identity`, or none when null). `policy`
 * ({routing, outbound}, such as mailPreActivationPolicy()) stands in for the
 * committed routing policy and host contract; `outbound` replaces the host
 * contract. Returns the matching FILES arguments.
 *
 * @param  array{demo-shop?: bool, mode?: string, identity?: array<string, mixed>|null, policy?: array{routing: array<string, mixed>, outbound: array<string, mixed>}, outbound?: array<string, mixed>, registry?: array<string, mixed>}  $options
 * @return list<string>
 */
function mailIdentityFixtureConfig(string $dir, array $options = []): array
{
    @mkdir($dir, 0o755, true);

    $read = static fn (string $name): array => json_decode(File::get(base_path("infrastructure/config/{$name}")), true, 512, JSON_THROW_ON_ERROR);

    $registry = $options['registry'] ?? preActivationRegistry();
    $routing = $options['policy']['routing'] ?? $read('mail-routing.json');
    $identity = $read('mail-identity.json');
    $outbound = $options['outbound'] ?? $options['policy']['outbound'] ?? $read('mail-outbound.json');

    if ($options['demo-shop'] ?? true) {
        if (! isset($options['registry'])) {
            $registry = mailRoutingDemoShopRegistry();
        }

        $routing['targets']['demo-shop'] = ($options['mode'] ?? 'held') === 'outbound'
            ? mailRoutingDemoShopOutboundPolicy()
            : mailRoutingDemoShopPolicy();

        $demoIdentity = array_key_exists('identity', $options) ? $options['identity'] : mailIdentityDemoShopIdentity();

        if ($demoIdentity !== null) {
            $identity['targets']['demo-shop'] = $demoIdentity;
        }
    }

    foreach (['deployment-targets' => $registry, 'mail-routing' => $routing, 'mail-identity' => $identity, 'mail-outbound' => $outbound] as $name => $data) {
        file_put_contents("{$dir}/{$name}.json", mailRoutingJson($data));
    }

    return [
        '--identity', "{$dir}/mail-identity.json",
        '--routing', "{$dir}/mail-routing.json",
        '--registry', "{$dir}/deployment-targets.json",
        '--outbound', "{$dir}/mail-outbound.json",
    ];
}

/** @return array<string, mixed> */
function mailIdentityDemoShopIdentity(): array
{
    return [
        'dkim' => ['selector' => 'shop2026', 'algorithm' => 'rsa-sha256', 'minimum_key_bits' => 2048],
        'dmarc' => ['policy' => 'none', 'adkim' => 'strict', 'aspf' => 'strict'],
    ];
}

/**
 * Run the shipped mail-identity CLI with the test overrides on. stdout and
 * stderr are kept apart: a verdict must never smuggle key material into either.
 *
 * @param  list<string>  $arguments
 * @param  array<string, string>  $environment
 * @return array{status: int, stdout: string, stderr: string}
 */
function mailIdentityRun(array $arguments, array $environment = []): array
{
    $process = proc_open(
        ['bash', mailIdentityScript(), ...$arguments],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        [
            'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
            'HOME' => sys_get_temp_dir(),
            'RATEGURU_ALLOW_TEST_OVERRIDES' => 'true',
            ...$environment,
        ],
    );

    expect($process)->not->toBeFalse('could not start mail-identity');

    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return ['status' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
}

/**
 * Two synthetic production brands delivered outbound by direct SMTP, beside the
 * committed targets — tits-guru among them, outbound too: demo-shop on 2599
 * and demo-books on 2598, each with its own registry entry and its own
 * identity. Neither appears in any committed file or in the implementation.
 *
 * @return array{policy: array<string, mixed>, registry: array<string, mixed>}
 */
function mailRoutingTwoOutboundTargets(): array
{
    $rename = static fn (array $data): array => json_decode(
        str_replace(['demo-shop', 'demo_shop'], ['demo-books', 'demo_books'], json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );

    $registry = mailRoutingDemoShopRegistry();
    $registry['targets']['demo-books'] = $rename(provisionDemoTarget());

    $policy = json_decode(File::get(base_path('infrastructure/config/mail-routing.json')), true, 512, JSON_THROW_ON_ERROR);
    $policy['targets']['demo-shop'] = mailRoutingDemoShopOutboundPolicy();
    $policy['targets']['demo-books'] = $rename(mailRoutingDemoShopOutboundPolicy());
    $policy['targets']['demo-books']['submission']['port'] = 2598;

    return ['policy' => $policy, 'registry' => $registry];
}

/**
 * The pre-activation registry (preActivationRegistry(): tits-guru planned) plus
 * the synthetic demo-shop target — the mail world these tests simulate.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function mailRoutingDemoShopRegistry(array $overrides = []): array
{
    return json_decode(provisionRegistryJson($overrides, null, ['tits-guru' => 'planned']), true, 512, JSON_THROW_ON_ERROR);
}

function mailRoutingJson(array $data): string
{
    return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
}

/**
 * Run the shipped CLI. A policy or registry given here is written to a scratch
 * file and passed with --file / --registry; one left null is the committed
 * file, reached through the script's own defaults. A string policy is written
 * verbatim, for documents that are not a valid policy to begin with.
 *
 * stdout and stderr are kept apart: a refusal must print nothing on stdout,
 * and a plan must be nothing but JSON.
 *
 * @param  list<string>  $arguments
 * @param  array<string, mixed>|string|null  $policy
 * @param  array<string, mixed>|null  $registry
 * @return array{status: int, stdout: string, stderr: string}
 */
function mailRoutingRun(array $arguments, array|string|null $policy = null, ?array $registry = null, ?string $script = null): array
{
    $scratch = sys_get_temp_dir().'/mail-routing-'.bin2hex(random_bytes(6));

    expect(@mkdir($scratch, 0o755, true))->toBeTrue("could not create scratch directory: {$scratch}");

    try {
        if ($policy !== null) {
            file_put_contents($scratch.'/mail-routing.json', is_string($policy) ? $policy : mailRoutingJson($policy));
            $arguments = [...$arguments, '--file', $scratch.'/mail-routing.json'];
        }

        if ($registry !== null) {
            file_put_contents($scratch.'/deployment-targets.json', mailRoutingJson($registry));
            $arguments = [...$arguments, '--registry', $scratch.'/deployment-targets.json'];
        }

        $process = proc_open(
            ['bash', $script ?? mailRoutingScript(), ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $scratch,
            ['PATH' => getenv('PATH') ?: '/usr/bin:/bin', 'HOME' => $scratch],
        );

        expect($process)->not->toBeFalse('could not start mail-routing');

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['status' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
    } finally {
        exec('rm -rf '.escapeshellarg($scratch));
    }
}

/**
 * The committed mail routing policy, decoded.
 *
 * @return array<string, mixed>
 */
function mailRoutingPolicy(): array
{
    return json_decode(File::get(base_path('infrastructure/config/mail-routing.json')), true, 512, JSON_THROW_ON_ERROR);
}

/**
 * DOCUMENT with dot-path changes applied: `set` replaces or adds a value,
 * `forget` removes one. Shared by every test that varies a committed JSON
 * contract one path at a time.
 *
 * @param  array<string, mixed>  $document
 * @param  array<string, mixed>  $set
 * @param  list<string>  $forget
 * @return array<string, mixed>
 */
function withDotPaths(array $document, array $set = [], array $forget = []): array
{
    foreach ($set as $path => $value) {
        data_set($document, $path, $value);
    }

    foreach ($forget as $path) {
        Arr::forget($document, $path);
    }

    return $document;
}

/**
 * The committed policy — or BASE — with dot-path changes applied.
 *
 * @param  array<string, mixed>  $set
 * @param  list<string>  $forget
 * @param  array<string, mixed>|null  $base
 * @return array<string, mixed>
 */
function mailRoutingPolicyWith(array $set = [], array $forget = [], ?array $base = null): array
{
    return withDotPaths($base ?? mailRoutingPolicy(), $set, $forget);
}

/**
 * One target's listener in a rendered routing plan.
 *
 * @return array<string, mixed>
 */
function mailRoutingListener(array $plan, string $identity): array
{
    $matches = array_values(array_filter(
        $plan['listeners'],
        static fn (array $listener): bool => $listener['identity'] === $identity,
    ));

    expect(count($matches))->toBe(1, "expected exactly one listener for {$identity}");

    return $matches[0];
}

/**
 * The rendered plan, decoded — after proving the render succeeded cleanly.
 *
 * @param  array<string, mixed>|string|null  $policy
 * @param  array<string, mixed>|null  $registry
 * @return array<string, mixed>
 */
function mailRoutingPlan(array|string|null $policy = null, ?array $registry = null): array
{
    return json_decode(mailRoutingPlanJson($policy, $registry), true, 512, JSON_THROW_ON_ERROR);
}

/**
 * The rendered plan exactly as the CLI printed it on stdout — after proving the
 * render succeeded and wrote nothing on stderr, so a diagnostic can never end
 * up inside a plan file a test hands on. Rendered against
 * preActivationRegistry() unless a registry is given.
 *
 * @param  array<string, mixed>|string|null  $policy
 * @param  array<string, mixed>|null  $registry
 */
function mailRoutingPlanJson(array|string|null $policy = null, ?array $registry = null): string
{
    // The registry a simulated gateway is given by default, so a plan computed
    // here is the plan that gateway records.
    $run = mailRoutingRun(['render-plan'], $policy, $registry ?? preActivationRegistry());

    expect($run['status'])->toBe(0, "render-plan failed:\n".$run['stderr']);
    expect($run['stderr'])->toBe('', 'render-plan wrote diagnostics on success');

    return $run['stdout'];
}

/*
|--------------------------------------------------------------------------
| The simulated mail gateway host
|--------------------------------------------------------------------------
|
| install-mail-gateway runs for real against FS_ROOT and stubs for its
| package manager, systemd, ss and Postfix's own tools. The MailGateway*Test
| files prove the installer on it; the MailOutboundActivation*Test and
| MailCanary*Test files run the activation and the canary against the same
| real installer on it.
| The postconf stub reads back what the rendered files say; it is a test
| double, not Postfix.
*/

function mailGatewayScript(string $name = 'install-mail-gateway'): string
{
    return base_path('infrastructure/scripts/'.$name);
}

function mailGatewayScratch(): string
{
    $dir = sys_get_temp_dir().'/mail-gateway-'.bin2hex(random_bytes(6));

    foreach (['', '/bin', '/fs', '/log', '/state', '/toggles'] as $sub) {
        expect(@mkdir($dir.$sub, 0o755, true))->toBeTrue("could not create {$dir}{$sub}");
    }

    return $dir;
}

/**
 * A simulated host and the stubs that stand in for its package manager,
 * systemd, ss and Postfix's own tools.
 *
 * Options:
 *   package        'absent' (default) | 'installed' | 'partial'
 *   marker         null (default) | 'installing' | 'installed'
 *   postfixDir     true to create /etc/postfix with no package (an unmanaged leftover)
 *   otherMta       a package name providing mail-transport-agent
 *   ownPolicyRc    true to give the host its own /usr/sbin/policy-rc.d
 *   listeners      extra TCP listeners on the host (default: Mailpit's 127.0.0.1:1025)
 *   policy         a mail routing policy (default: the pre-activation one,
 *                  mailPreActivationPolicy() — tits-guru held; null: none, so
 *                  the installer reads its own bundle's)
 *   registry       a deployment registry (default: the pre-activation one,
 *                  preActivationRegistry() — tits-guru planned; null: its own
 *                  bundle's)
 *   outbound       a host outbound contract (default: the pre-activation one —
 *                  direct delivery disabled; null: its own bundle's)
 *   identity       a mail identity contract instead of the committed one
 *   signer         false to leave the DKIM signer's endpoint unheard on the host
 *
 * The signer's endpoint is the one the real install-mail-signing prints, and by
 * default something listens on it, as on a host where the signer is installed.
 *
 * Its bundle requests the pre-activation documents unless told otherwise: a
 * gateway's first recorded policy is always the inert one, and only
 * activate-mail-outbound crosses from it to the committed request
 * (mailCommittedPolicy()), which a test passes explicitly.
 *
 * @return array{scratch: string, fs: string, env: array<string, string>}
 */
function mailGatewayHost(array $options = []): array
{
    if (! array_key_exists('policy', $options)) {
        $options['policy'] = mailPreActivationPolicy()['routing'];
    }

    if (! array_key_exists('outbound', $options)) {
        $options['outbound'] = mailPreActivationPolicy()['outbound'];
    }

    if (! array_key_exists('registry', $options)) {
        $options['registry'] = preActivationRegistry();
    }

    $scratch = mailGatewayScratch();
    $fs = $scratch.'/fs';
    $state = $scratch.'/state';

    $package = $options['package'] ?? 'absent';
    if ($package === 'installed') {
        file_put_contents($state.'/pkg-status', 'install ok installed');
        file_put_contents($state.'/pkg-version', '3.6.4-1ubuntu1.4');
        touch($state.'/units-exist');
        touch($state.'/postfix.service.enabled');
        @mkdir($fs.'/etc/postfix', 0o755, true);
        file_put_contents($fs.'/etc/postfix/main.cf', "# a Postfix main.cf\n");
        file_put_contents($fs.'/etc/postfix/master.cf', "smtp      inet  n       -       y       -       -       smtpd\n");
    } elseif ($package === 'partial') {
        file_put_contents($state.'/pkg-status', 'install ok half-configured');
    }

    if (($options['marker'] ?? null) !== null) {
        @mkdir($fs.'/var/lib/rateguru-mail-gateway', 0o755, true);
        file_put_contents($fs.'/var/lib/rateguru-mail-gateway/ownership', "owner=rateguru\ncomponent=mail-gateway\nstate={$options['marker']}\n");
    }

    if ($options['postfixDir'] ?? false) {
        @mkdir($fs.'/etc/postfix', 0o755, true);
        file_put_contents($fs.'/etc/postfix/main.cf', "# somebody else's\n");
    }

    $packages = "bash\tinstall ok installed\t\n";
    if (isset($options['otherMta'])) {
        $packages .= "{$options['otherMta']}\tinstall ok installed\tmail-transport-agent\n";
    }
    file_put_contents($state.'/packages.tsv', $packages);

    if ($options['ownPolicyRc'] ?? false) {
        @mkdir($fs.'/usr/sbin', 0o755, true);
        file_put_contents($fs.'/usr/sbin/policy-rc.d', "#!/bin/sh\n# the host's own\nexit 101\n");
        chmod($fs.'/usr/sbin/policy-rc.d', 0o755);
    }

    $listeners = $options['listeners'] ?? ['127.0.0.1:1025'];
    if ($options['signer'] ?? true) {
        $listeners[] = '127.0.0.1:8891';
    }
    file_put_contents($state.'/listeners', implode("\n", $listeners)."\n");

    $stubs = [
        'dpkg-query' => <<<'STUB'
            #!/bin/bash
            if [[ "$*" == *'${Package}'* ]]; then cat "${STUB_STATE}/packages.tsv"; exit 0; fi
            if [[ "$*" == *'${Version}'* ]]; then cat "${STUB_STATE}/pkg-version" 2>/dev/null; exit 0; fi
            if [[ -f "${STUB_STATE}/pkg-status" ]]; then cat "${STUB_STATE}/pkg-status"; exit 0; fi
            echo "dpkg-query: no packages found matching postfix" >&2
            exit 1
            STUB,
        'apt-get' => <<<'STUB'
            #!/bin/bash
            printf 'apt-get %s [DEBIAN_FRONTEND=%s]\n' "$*" "${DEBIAN_FRONTEND:-}" >> "${STUB_LOG}/mutations.log"
            [[ "$1" == install ]] || exit 0
            policy="${STUB_FS}/usr/sbin/policy-rc.d"
            if [[ -f "${policy}" ]] && grep -q 'rateguru-mail-gateway' "${policy}" && grep -qx 'exit 101' "${policy}"; then
                echo "service starts suppressed during install" >> "${STUB_LOG}/apt-suppression.log"
            else
                echo "service starts NOT suppressed during install" >> "${STUB_LOG}/apt-suppression.log"
            fi
            [[ -e "${STUB_TOGGLES}/apt-fail" ]] && exit 100
            printf 'install ok installed' > "${STUB_STATE}/pkg-status"
            printf '3.6.4-1ubuntu1.4' > "${STUB_STATE}/pkg-version"
            # Preseeded "No configuration": the package installs its master.cf
            # and writes no main.cf of its own.
            mkdir -p "${STUB_FS}/etc/postfix"
            printf 'smtp      inet  n       -       y       -       -       smtpd\n' > "${STUB_FS}/etc/postfix/master.cf"
            touch "${STUB_STATE}/units-exist" "${STUB_STATE}/postfix.service.enabled"
            STUB,
        'dpkg' => <<<'STUB'
            #!/bin/bash
            printf 'dpkg %s\n' "$*" >> "${STUB_LOG}/mutations.log"
            STUB,
        'debconf-set-selections' => <<<'STUB'
            #!/bin/bash
            echo "debconf-set-selections" >> "${STUB_LOG}/mutations.log"
            cat >> "${STUB_LOG}/debconf.log"
            STUB,
        'systemctl' => <<<'STUB'
            #!/bin/bash
            # Run in an environment of its own, as Certbot runs its hooks, it finds the
            # simulated host beside itself.
            here="$(cd "$(dirname "$0")/.." && pwd)"
            : "${STUB_STATE:=${here}/state}" "${STUB_LOG:=${here}/log}" "${STUB_TOGGLES:=${here}/toggles}" "${STUB_FS:=${here}/fs}"
            S="${STUB_STATE}"
            case "$1" in
                is-enabled|is-active|show) printf 'systemctl %s\n' "$*" >> "${STUB_LOG}/reads.log" ;;
                *) printf 'systemctl %s\n' "$*" >> "${STUB_LOG}/mutations.log" ;;
            esac
            case "$1" in
                is-active)
                    unit="${@: -1}"
                    if [[ -e "${S}/${unit}.active" ]]; then [[ "$2" == --quiet ]] || echo active; exit 0; fi
                    [[ "$2" == --quiet ]] || echo inactive
                    exit 3 ;;
                is-enabled)
                    [[ -e "${S}/units-exist" ]] || { echo "Failed to get unit file state for $2" >&2; exit 1; }
                    if [[ -e "${S}/$2.enabled" ]]; then echo enabled; exit 0; fi
                    echo disabled; exit 1 ;;
                show)
                    case "$3" in
                        --property=ActiveState) [[ -e "${S}/$2.active" ]] && echo active || echo inactive ;;
                        --property=SubState) [[ -e "${S}/$2.active" ]] && echo running || echo dead ;;
                        --property=NRestarts) cat "${S}/$2.nrestarts" 2>/dev/null || echo 0 ;;
                    esac
                    exit 0 ;;
                enable) touch "${S}/$2.enabled" ;;
                disable) rm -f "${S}/$2.enabled" ;;
                mask) touch "${S}/$2.masked" ;;
                start|restart)
                    [[ -e "${STUB_TOGGLES}/start-fail" ]] && exit 1
                    touch "${S}/$2.active"
                    # The inbound store's volume appears in the kernel's mount table.
                    if [[ "$2" == 'var-lib-rateguru\x2dmail\x2dinbound-store.mount' ]]; then
                        printf '36 25 7:0 / %s rw,nosuid,nodev,noexec,relatime - ext4 /dev/loop0 rw\n' "${STUB_FS}/var/lib/rateguru-mail-inbound/store" > "${S}/mountinfo"
                    fi ;;
                stop)
                    rm -f "${S}/$2.active"
                    [[ "$2" != 'var-lib-rateguru\x2dmail\x2dinbound-store.mount' ]] || : > "${S}/mountinfo" ;;
                reload)
                    [[ -e "${STUB_TOGGLES}/reload-fail" ]] && exit 1
                    [[ -e "${S}/$2.active" ]] || exit 1 ;;
            esac
            exit 0
            STUB,
        // Every listener on the host, and Postfix's own from its installed
        // master.cf while it runs — held by its master, pid 4000.
        'ss' => <<<'STUB'
            #!/bin/bash
            [[ -e "${STUB_TOGGLES}/ss-fail" ]] && exit 1
            sed '/^$/d; s/^/LISTEN 0 100 /; s/$/ 0.0.0.0:*/' "${STUB_STATE}/listeners"
            if [[ -e "${STUB_STATE}/postfix@-.service.active" && -f "${STUB_FS}/etc/postfix/master.cf" ]]; then
                awk '/^[^#[:space:]]/ && $2 == "inet" { print "LISTEN 0 100 " $1 " 0.0.0.0:* users:((\"master\",pid=4000,fd=13))" }' "${STUB_FS}/etc/postfix/master.cf"
            fi
            STUB,
        // A test double that reads the files back, not Postfix.
        'postconf' => <<<'STUB'
            #!/bin/bash
            printf 'postconf %s\n' "$*" >> "${STUB_LOG}/reads.log"
            dir="${STUB_FS}/etc/postfix"
            if [[ "$1" == -c ]]; then dir="$2"; shift 2; fi
            case "$1" in
                -n)
                    [[ -e "${STUB_TOGGLES}/postconf-warn" ]] && echo "postconf: warning: simulated unused parameter" >&2
                    exit 0 ;;
                -M)
                    # As postconf -M prints a service: its eight fields, then its
                    # arguments, a spawn(8) service's continued onto one line;
                    # with NAME/TYPE, that service alone.
                    [[ -e "${STUB_TOGGLES}/postconf-fatal" ]] && { echo "postconf: fatal: bad field count" >&2; exit 1; }
                    awk -v want="${2:-}" '
                        function flush() { if (line != "" && (want == "" || want == name "/" type)) print line; line = "" }
                        /^[^#[:space:]]/ {
                            flush(); name = $1; type = $2
                            line = $1 " " $2 " " $3 " " $4 " " $5 " " $6 " " $7 " " $8
                            for (i = 9; i <= NF; i++) line = line " " $i
                            next
                        }
                        /^[[:space:]]+[^-#[:space:]]/ && line != "" { for (i = 1; i <= NF; i++) line = line " " $i }
                        END { flush() }
                    ' "${dir}/master.cf"
                    exit 0 ;;
                -h)
                    value="$(awk -v k="$2" 'index($0, k " = ") == 1 { v = substr($0, length(k) + 4); found = 1 } $0 == k " =" { v = ""; found = 1 } END { if (found) print v; else print "\001" }' "${dir}/main.cf")"
                    if [[ "${value}" == $'\001' ]]; then
                        # A parameter main.cf leaves unset: Postfix's own default.
                        case "$2" in
                            maximal_queue_lifetime) cat "${STUB_STATE}/queue-lifetime" 2>/dev/null || echo 5d ;;
                            *) echo ;;
                        esac
                    else
                        printf '%s\n' "${value}"
                    fi
                    exit 0 ;;
                -P)
                    spec="$2"; svc="${spec%%/*}"; rest="${spec#*/}"; type="${rest%%/*}"; param="${rest#*/}"
                    awk -v s="${svc}" -v t="${type}" -v p="${param}" -v spec="${spec}" '
                        /^[^#[:space:]]/ { inside = ($1 == s && $2 == t); next }
                        inside && $1 == "-o" && index($2, p "=") == 1 { print spec " = " substr($2, length(p) + 2) }
                    ' "${dir}/master.cf"
                    exit 0 ;;
            esac
            STUB,
        'postfix' => <<<'STUB'
            #!/bin/bash
            printf 'postfix %s\n' "$*" >> "${STUB_LOG}/reads.log"
            [[ -e "${STUB_TOGGLES}/postfix-check-fail" ]] && { echo "postfix: fatal: simulated" >&2; exit 1; }
            exit 0
            STUB,
        // A regexp-table lookup the way postmap -q answers one: the result of
        // the first pattern that matches, case-insensitive unless the pattern
        // carries the i flag. A test double, not Postfix.
        'postmap' => <<<'STUB'
            #!/bin/bash
            [[ "$1" == -c ]] && shift 2
            [[ "$1" == -q && "${3:-}" == regexp:* ]] || exit 64
            key="$2"; table="${3#regexp:}"
            [[ -f "${table}" ]] || { echo "postmap: fatal: open ${table}: No such file or directory" >&2; exit 1; }
            while IFS= read -r line; do
                [[ -z "${line}" || "${line}" == \#* ]] && continue
                delim="${line:0:1}"; rest="${line:1}"
                pattern="${rest%%"${delim}"*}"; after="${rest#*"${delim}"}"
                flags="${after%% *}"; result="${after#* }"
                if [[ "${flags}" == *i* ]]; then shopt -u nocasematch; else shopt -s nocasematch; fi
                if [[ "${key}" =~ ${pattern} ]]; then printf '%s\n' "${result}"; exit 0; fi
            done < "${table}"
            exit 1
            STUB,
    ];

    foreach ($stubs as $name => $body) {
        file_put_contents($scratch.'/bin/'.$name, $body."\n");
        chmod($scratch.'/bin/'.$name, 0o755);
    }

    $env = [
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
        'HOME' => $scratch,
        'RATEGURU_ALLOW_TEST_OVERRIDES' => 'true',
        'RATEGURU_MAILGW_EUID' => '0',
        'RATEGURU_MAILGW_FS_ROOT' => $fs,
        'RATEGURU_MAILGW_FILE_OWNER' => trim((string) shell_exec('id -un')),
        'RATEGURU_MAILGW_FILE_GROUP' => trim((string) shell_exec('id -gn')),
        'RATEGURU_MAILGW_RUNTIME_WAIT' => '1',
        'RATEGURU_MAILGW_STABILITY_WAIT' => '1',
        'RATEGURU_MAILGW_SYSTEMCTL_BIN' => $scratch.'/bin/systemctl',
        'RATEGURU_MAILGW_APT_GET_BIN' => $scratch.'/bin/apt-get',
        'RATEGURU_MAILGW_DPKG_BIN' => $scratch.'/bin/dpkg',
        'RATEGURU_MAILGW_DPKG_QUERY_BIN' => $scratch.'/bin/dpkg-query',
        'RATEGURU_MAILGW_DEBCONF_SET_SELECTIONS_BIN' => $scratch.'/bin/debconf-set-selections',
        'RATEGURU_MAILGW_POSTCONF_BIN' => $scratch.'/bin/postconf',
        'RATEGURU_MAILGW_POSTFIX_BIN' => $scratch.'/bin/postfix',
        'RATEGURU_MAILGW_POSTMAP_BIN' => $scratch.'/bin/postmap',
        'RATEGURU_MAILGW_SS_BIN' => $scratch.'/bin/ss',
        'STUB_STATE' => $state,
        'STUB_LOG' => $scratch.'/log',
        'STUB_TOGGLES' => $scratch.'/toggles',
        'STUB_FS' => $fs,
    ];

    foreach (['policy' => 'RATEGURU_MAILGW_POLICY_FILE', 'registry' => 'RATEGURU_MAILGW_REGISTRY_FILE', 'outbound' => 'RATEGURU_MAILGW_OUTBOUND_FILE', 'identity' => 'RATEGURU_MAILGW_IDENTITY_FILE'] as $option => $variable) {
        if (isset($options[$option])) {
            file_put_contents($scratch."/{$option}.json", mailRoutingJson($options[$option]));
            $env[$variable] = $scratch."/{$option}.json";
        }
    }

    return ['scratch' => $scratch, 'fs' => $fs, 'env' => $env];
}

/** @return array{0: int, 1: string} */
function mailGatewayRun(array $host, string $mode, array $env = [], string $script = 'install-mail-gateway'): array
{
    $process = proc_open(
        ['bash', mailGatewayScript($script), $mode],
        [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
        $host['scratch'],
        [...$host['env'], ...$env],
    );

    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    return [proc_close($process), $output];
}

function mailGatewayLog(array $host, string $name): string
{
    $path = $host['scratch'].'/log/'.$name;

    return is_file($path) ? (string) file_get_contents($path) : '';
}

/**
 * Every path and its content under the simulated host, so a mode that must not
 * mutate can be proved not to have.
 *
 * @return array<string, string>
 */
function mailGatewayTree(array $host): array
{
    $tree = [];

    foreach (File::allFiles($host['fs'], true) as $file) {
        $tree[$file->getRelativePathname()] = hash_file('sha256', $file->getPathname());
    }

    ksort($tree);

    return $tree;
}

function mailGatewayCleanup(array $host): void
{
    exec('rm -rf '.escapeshellarg($host['scratch']));
}

/**
 * install-mail-gateway --policy-digest on the simulated host: the SHA-256 of
 * the policy SCRIPT's bundle requests, of the recorded one, and where an
 * authorization belongs.
 *
 * @return array{requested: array{plan: string, outbound: string}, recorded: ?array{plan: string, outbound: string}, authorization: string}
 */
function mailGatewayPolicyDigest(array $host, array $env = [], ?string $script = null): array
{
    $process = proc_open(
        ['bash', $script ?? mailGatewayScript(), '--policy-digest'],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $host['scratch'],
        [...$host['env'], ...$env],
    );
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect(proc_close($process))->toBe(0, "install-mail-gateway --policy-digest failed:\n{$stderr}");

    return json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
}

/**
 * Write the one-use transition authorization activate-mail-outbound writes:
 * DIRECTION of TARGET, from the policy the host recorded to the one SCRIPT's
 * bundle requests — root-only, as the installer requires. $changes replaces
 * fields of the document, to forge a wrong one.
 *
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed> the document written
 */
function mailGatewayAuthorize(array $host, string $direction, string $target, array $changes = [], array $env = [], ?string $script = null): array
{
    $digest = mailGatewayPolicyDigest($host, $env, $script);
    expect($digest['recorded'])->not->toBeNull('there is no recorded policy to authorize a transition from');

    $now = time();
    $document = array_replace_recursive([
        'kind' => 'rateguru-mail-gateway-transition-authorization',
        'schema_version' => 1,
        'target' => $target,
        'direction' => $direction,
        'from' => $digest['recorded'],
        'to' => $digest['requested'],
        'nonce' => bin2hex(random_bytes(16)),
        'created_at' => $now,
        'expires_at' => $now + 900,
    ], $changes);

    file_put_contents($digest['authorization'], json_encode($document, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
    chmod($digest['authorization'], 0o600);

    return $document;
}

/**
 * The host outbound contract as mail-outbound.json spells it.
 *
 * @return array<string, mixed>
 */
function mailGatewayOutboundContract(mixed $enabled = true, mixed $hostname = 'mta1.example.net'): array
{
    return ['schema_version' => 1, 'direct' => ['enabled' => $enabled, 'mta_hostname' => $hostname]];
}

/**
 * The pre-activation host contract — direct delivery disabled — as a file,
 * written once per test process.
 */
function mailGatewayPreActivationOutboundFile(): string
{
    static $path = null;

    if ($path === null) {
        $dir = makeScratchDir('mail-gateway-outbound', ['']);
        register_shutdown_function(static fn () => removeScratchDir($dir));

        $path = $dir.'/mail-outbound.json';
        file_put_contents($path, mailRoutingJson(mailPreActivationPolicy()['outbound']));
    }

    return $path;
}

/**
 * The signing plan the real mail-identity CLI renders from the pre-activation
 * contracts: tits-guru, held, and nothing else. Rendered once per test process.
 */
function mailGatewayPreActivationSigningPlan(): string
{
    static $path = null;

    if ($path === null) {
        $dir = makeScratchDir('mail-gateway-signing', ['']);
        register_shutdown_function(static fn () => removeScratchDir($dir));

        $run = mailIdentityRun(['render-signing-plan', ...mailIdentityFixtureConfig($dir.'/config', ['demo-shop' => false, 'policy' => mailPreActivationPolicy()])]);
        expect($run['status'])->toBe(0, $run['stderr']);

        $path = $dir.'/signing-plan.json';
        file_put_contents($path, $run['stdout']);
    }

    return $path;
}

/**
 * The shipped renderer, sourced: plan file, outbound contract (the
 * pre-activation one when none is given), signing plan (the pre-activation one
 * when none is given) and the signer's milter endpoint (the one
 * install-mail-signing prints) in, main.cf and master.cf out.
 *
 * @return array{status: int, output: string, main: string, master: string, policies: array<string, string>}
 */
function mailGatewayRenderPlanFile(string $scratch, string $plan, ?string $outbound = null, ?string $signing = null, ?string $milter = null): array
{
    $out = $scratch.'/render-'.bin2hex(random_bytes(3));
    @mkdir($out, 0o700, true);

    $output = [];
    $status = 0;
    exec('bash -c '.escapeshellarg('source '.escapeshellarg(mailGatewayScript()).' && render_gateway_config '
        .escapeshellarg($plan).' '.escapeshellarg($outbound ?? mailGatewayPreActivationOutboundFile()).' '
        .escapeshellarg($signing ?? mailGatewayPreActivationSigningPlan()).' '
        .escapeshellarg($milter ?? trim((string) shell_exec('bash '.escapeshellarg(mailGatewayScript('install-mail-signing')).' --milter-endpoint'))).' '
        .escapeshellarg($out)).' 2>&1', $output, $status);

    $policies = [];
    foreach (glob($out.'/rateguru-from-*.regexp') ?: [] as $policy) {
        $policies[basename($policy)] = (string) file_get_contents($policy);
    }

    return [
        'status' => $status,
        'output' => implode("\n", $output),
        'main' => is_file($out.'/main.cf') ? (string) file_get_contents($out.'/main.cf') : '',
        'master' => is_file($out.'/master.cf') ? (string) file_get_contents($out.'/master.cf') : '',
        'policies' => $policies,
    ];
}

/**
 * Render the gateway for a policy, registry, host outbound contract and signing
 * plan — the pre-activation ones when null: the gateway a host accepted before
 * tits-guru's activation, and still runs until activate-mail-outbound crosses
 * it to the committed request.
 *
 * @param  array<string, mixed>|null  $signing
 * @return array{main: string, master: string, policies: array<string, string>, plan: array<string, mixed>}
 */
function mailGatewayRender(?array $policy = null, ?array $registry = null, ?array $outbound = null, ?array $signing = null, ?string $milter = null): array
{
    $scratch = mailGatewayScratch();

    try {
        // Exactly what the CLI printed on stdout, which mailRoutingPlanJson()
        // has already proved came with an empty stderr.
        $plan = $scratch.'/plan.json';
        file_put_contents($plan, mailRoutingPlanJson($policy ?? mailPreActivationPolicy()['routing'], $registry));

        $contract = null;
        if ($outbound !== null) {
            $contract = $scratch.'/mail-outbound.json';
            file_put_contents($contract, mailRoutingJson($outbound));
        }

        $signingPlan = null;
        if ($signing !== null) {
            $signingPlan = $scratch.'/signing-plan.json';
            file_put_contents($signingPlan, mailRoutingJson($signing));
        }

        $render = mailGatewayRenderPlanFile($scratch, $plan, $contract, $signingPlan, $milter);

        expect($render['status'])->toBe(0, "render_gateway_config failed:\n".$render['output']);

        return [
            'main' => $render['main'],
            'master' => $render['master'],
            'policies' => $render['policies'],
            'plan' => json_decode((string) file_get_contents($plan), true, 512, JSON_THROW_ON_ERROR),
        ];
    } finally {
        exec('rm -rf '.escapeshellarg($scratch));
    }
}

/**
 * main.cf as name => value, the way Postfix reads `name = value` lines.
 *
 * @return array<string, string>
 */
function mailGatewayMainParameters(string $main): array
{
    $parameters = [];

    foreach (preg_split('/\R/', $main) as $line) {
        if (preg_match('/^([a-z0-9_]+) =(?: (.*))?$/', $line, $matches)) {
            $parameters[$matches[1]] = $matches[2] ?? '';
        }
    }

    return $parameters;
}

/**
 * master.cf as a list of services, each with its eight fields and its -o
 * overrides.
 *
 * @return list<array{name: string, type: string, command: string, options: array<string, string>}>
 */
function mailGatewayMasterServices(string $master): array
{
    $services = [];

    foreach (preg_split('/\R/', $master) as $line) {
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }

        if (preg_match('/^\s+-o\s+([a-z0-9_]+)=(.*)$/', $line, $matches)) {
            $services[count($services) - 1]['options'][$matches[1]] = $matches[2];

            continue;
        }

        $fields = preg_split('/\s+/', trim($line));
        expect(count($fields))->toBe(8, "master.cf service line does not have eight fields: {$line}");

        $services[] = ['name' => $fields[0], 'type' => $fields[1], 'command' => $fields[7], 'options' => []];
    }

    return $services;
}

/**
 * The pre-activation policy — tits-guru held — with the synthetic demo-shop
 * target's policy added.
 *
 * @return array<string, mixed>
 */
function mailGatewayDemoShopPolicy(): array
{
    $policy = mailPreActivationPolicy()['routing'];
    $policy['targets']['demo-shop'] = mailRoutingDemoShopPolicy();

    return $policy;
}

/**
 * The committed mail identity contract, with the synthetic demo-shop target's
 * identity beside tits-guru's.
 *
 * @return array<string, mixed>
 */
function mailGatewayIdentityWithDemoShop(): array
{
    $identity = json_decode(File::get(base_path('infrastructure/config/mail-identity.json')), true, 512, JSON_THROW_ON_ERROR);
    $identity['targets']['demo-shop'] = mailIdentityDemoShopIdentity();

    return $identity;
}

/**
 * The signing plan the real mail-identity CLI renders for these contracts.
 *
 * @param  array<string, mixed>  $policy
 * @param  array<string, mixed>  $registry
 * @param  array<string, mixed>  $outbound
 * @param  array<string, mixed>  $identity
 * @return array<string, mixed>
 */
function mailGatewaySigningPlanFor(array $policy, array $registry, array $outbound, array $identity): array
{
    $dir = makeScratchDir('mail-gateway-signing', ['']);

    try {
        foreach (['mail-routing' => $policy, 'deployment-targets' => $registry, 'mail-outbound' => $outbound, 'mail-identity' => $identity] as $name => $data) {
            file_put_contents("{$dir}/{$name}.json", mailRoutingJson($data));
        }

        $run = mailIdentityRun(['render-signing-plan',
            '--identity', "{$dir}/mail-identity.json", '--routing', "{$dir}/mail-routing.json",
            '--registry', "{$dir}/deployment-targets.json", '--outbound', "{$dir}/mail-outbound.json"]);
        expect($run['status'])->toBe(0, $run['stderr']);

        return json_decode($run['stdout'], true, 512, JSON_THROW_ON_ERROR);
    } finally {
        removeScratchDir($dir);
    }
}

/** Point the simulated host's bundle at another routing policy and host contract. */
function mailGatewayRequest(array $host, array $request): void
{
    file_put_contents($host['scratch'].'/policy.json', mailRoutingJson($request['routing']));
    file_put_contents($host['scratch'].'/outbound.json', mailRoutingJson($request['outbound']));
}

/**
 * A host whose gateway was applied from the pre-activation policy — tits-guru
 * held, direct delivery disabled — with its bundle's two documents in files a
 * test can change. It is what the shared host recorded before tits-guru's
 * activation, whatever the repository requests now.
 */
function mailGatewayEstablishedHost(array $options = []): array
{
    return scratchHostFromTemplate('mail-gateway', $options, function () use ($options): array {
        $held = mailPreActivationPolicy();
        $host = mailGatewayHost(['policy' => $held['routing'], 'outbound' => $held['outbound'], ...$options]);

        [$status, $log] = mailGatewayRun($host, '--apply');
        expect($status)->toBe(0, $log);

        return $host;
    });
}

function mailGatewayApplied(array $host, string $name = 'applied-plan.json'): string
{
    return $host['fs'].'/var/lib/rateguru-mail-gateway/'.$name;
}

/** The gateway files and the recorded policy, for proving nothing changed. */
function mailGatewayMutableState(array $host): array
{
    return array_filter(mailGatewayTree($host), static fn (string $path): bool => ! str_starts_with($path, 'var/backups/'), ARRAY_FILTER_USE_KEY);
}

/** The tits-guru delivery mode the host's recorded policy says. */
function mailGatewayRecordedMode(array $host): string
{
    return collect(json_decode(File::get(mailGatewayApplied($host)), true)['listeners'])->firstWhere('identity', 'tits-guru')['delivery_mode'];
}

/**
 * staging-main's slice of the installed master.cf: its listener and its
 * capture transport, exactly as master.cf holds them.
 *
 * @return list<array<string, mixed>>
 */
function mailGatewayStagingCapture(array $host): array
{
    $services = collect(mailGatewayMasterServices(File::get($host['fs'].'/etc/postfix/master.cf')))->keyBy('name');

    return [$services['127.0.0.1:2525'], $services['rateguru-capture-staging-main']];
}

/*
|--------------------------------------------------------------------------
| The recovery-time outbound hold
|--------------------------------------------------------------------------
|
| infrastructure/scripts/recovery-outbound-hold's marker, written the way a
| recovery preparation writes it — in the gateway's state directory under a
| simulated host's FS, owned by the test's own user as it is by root on a
| host — and a replacement host the recovery prepared: nothing installed yet,
| its bundle requesting the committed policy (tits-guru active and outbound,
| direct delivery enabled), and tits-guru's outbound mail held.
*/

function recoveryOutboundHoldDir(string $fs): string
{
    return $fs.'/var/lib/rateguru-mail-gateway/recovery-outbound-holds';
}

/**
 * A sound marker for TARGET, with CHANGES over it.
 *
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function recoveryOutboundHoldDocument(string $target = 'tits-guru', array $changes = []): array
{
    return array_replace([
        'hold' => 'recovery-outbound',
        'schema_version' => 1,
        'target' => $target,
        'backup' => '20261020-030000',
        'operation' => null,
        'state' => 'held',
        'placed_at' => '2026-10-20T09:00:00Z',
        'released_at' => null,
        'released_address' => null,
    ], $changes);
}

/**
 * TARGET's marker written under FS. A string CONTENT is written verbatim.
 *
 * @param  array<string, mixed>|string  $changes
 */
function recoveryOutboundHoldWrite(string $fs, string $target = 'tits-guru', array|string $changes = [], int $mode = 0o600): string
{
    $dir = recoveryOutboundHoldDir($fs);

    if (! is_dir(dirname($dir))) {
        mkdir(dirname($dir), 0o755, true);
    }

    if (! is_dir($dir)) {
        mkdir($dir, 0o700);
    }

    chmod($dir, 0o700);

    $path = "{$dir}/{$target}.json";
    file_put_contents($path, is_string($changes)
        ? $changes
        : json_encode(recoveryOutboundHoldDocument($target, $changes), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
    chmod($path, $mode);

    return $path;
}

/** @return array<string, mixed>|null TARGET's marker under FS, or null when there is none. */
function recoveryOutboundHoldRead(string $fs, string $target = 'tits-guru'): ?array
{
    $path = recoveryOutboundHoldDir($fs)."/{$target}.json";

    return is_file($path) ? json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR) : null;
}

/**
 * A replacement host a clean-host recovery prepared, before its gateway was
 * installed: its bundle requests the committed policy, and tits-guru's
 * outbound mail is held by a marker with CHANGES over it — none when null.
 *
 * @param  array<string, mixed>|null  $hold
 */
function mailGatewayRecoveredHost(?array $hold = [], array $options = []): array
{
    $committed = mailCommittedPolicy();
    $host = mailGatewayHost([
        'policy' => $committed['routing'],
        'outbound' => $committed['outbound'],
        'registry' => committedRegistryWithLifecycles([]),
        ...$options,
    ]);

    if ($hold !== null) {
        recoveryOutboundHoldWrite($host['fs'], 'tits-guru', $hold);
    }

    return $host;
}

/*
|--------------------------------------------------------------------------
| The fake mail gateway: one loopback SMTP listener and its queue
|--------------------------------------------------------------------------
|
| MailSigningTest submits the signing acceptance's probes to it, and the
| MailCanary*Test files the canary. It behaves like the gateway's signed
| listener: a From outside tits.guru is refused at the end of the data, and an
| accepted message gets a queue ID, its headers (with the `signature` toggle
| prepended) and a queue entry the stubbed postqueue, postcat and postsuper
| see. Toggles are files under STATE/toggles: refuse-rcpt, accept-foreign,
| tempfail-foreign, signature, queue (the queue an accepted message lands in),
| no-queue-id, and delivery — sent, bounced or expired (logged for its queue
| ID and gone from the queue), deferred (logged and left in the deferred
| queue) or none (left in the active queue, nothing logged). The log lines go
| to STATE/journal, recipient included, as Postfix's own do.
*/

function mailGatewayFakeListenerSource(): string
{
    return <<<'PHP'
        <?php
        $state = $argv[1];
        $server = stream_socket_server('tcp://127.0.0.1:'.(int) ($argv[2] ?? 0), $errno, $error);
        if ($server === false) { fwrite(STDERR, $error); exit(1); }
        echo parse_url('tcp://'.stream_socket_get_name($server, false), PHP_URL_PORT), "\n";
        fflush(STDOUT);
        stream_set_blocking(STDIN, false);
        $toggle = static fn (string $name): ?string => is_file("{$state}/toggles/{$name}") ? (string) file_get_contents("{$state}/toggles/{$name}") : null;

        while (true) {
            $read = [$server, STDIN]; $write = null; $except = null;
            if (@stream_select($read, $write, $except, 1) === false) { break; }
            // Its test stops it by closing this pipe, and a test process that died
            // closes it too. A non-blocking pipe only reports its end once it is
            // read: without the read, select() would return at once, forever.
            if (in_array(STDIN, $read, true)) { fread(STDIN, 8192); if (feof(STDIN)) { break; } }
            if (! in_array($server, $read, true)) { continue; }

            $client = @stream_socket_accept($server, 5);
            if ($client === false) { continue; }
            $say = static function (string $line) use ($client): void { fwrite($client, $line."\r\n"); };
            $log = static fn (string $line) => file_put_contents("{$state}/smtp.log", $line."\n", FILE_APPEND);

            $say('220 mail-gateway.rateguru.invalid ESMTP');
            $rcpt = '';
            while (($line = fgets($client)) !== false) {
                $line = rtrim($line, "\r\n");
                $log($line);
                $verb = strtoupper(substr($line, 0, 4));
                if ($verb === 'EHLO') { $say('250-mail-gateway.rateguru.invalid'); $say('250 8BITMIME'); }
                elseif ($verb === 'MAIL') { $say('250 2.1.0 Ok'); }
                elseif ($verb === 'RCPT') {
                    if ($toggle('refuse-rcpt') !== null) { $say('554 5.7.1 refused'); continue; }
                    preg_match('/<([^>]*)>/', $line, $m); $rcpt = $m[1] ?? ''; $say('250 2.1.5 Ok');
                }
                elseif ($verb === 'DATA') {
                    $say('354 End data with <CR><LF>.<CR><LF>');
                    $message = '';
                    while (($data = fgets($client)) !== false) {
                        if (rtrim($data, "\r\n") === '.') { break; }
                        $message .= $data;
                    }
                    $headers = substr($message, 0, (int) strpos($message, "\r\n\r\n"));
                    preg_match('/^From:(.*)$/mi', str_replace("\r", '', $headers), $from);
                    $ours = preg_match('/^\s*(?:"[^"<>@,]*"\s*|[^"<>@,]+)?<?[A-Za-z0-9._%+-]+@tits\.guru>?\s*$/i', $from[1] ?? '') === 1;
                    if (! $ours && $toggle('accept-foreign') === null) {
                        $say($toggle('tempfail-foreign') !== null ? '451 4.7.1 Service unavailable - try again later' : '550 5.7.1 RateGuru mail gateway: the From header must be exactly one address in the reviewed sender domain');
                        continue;
                    }
                    $id = strtoupper(bin2hex(random_bytes(5)));
                    $signature = $toggle('signature');
                    file_put_contents("{$state}/headers-{$id}", ($signature !== null ? $signature : '').str_replace("\r\n", "\n", $headers)."\n");
                    $queue = trim($toggle('queue') ?? 'hold');
                    $delivery = $toggle('delivery') === null ? null : trim((string) $toggle('delivery'));
                    if ($delivery !== null && $delivery !== 'none') {
                        // What the gateway's own smtp client logs for this queue ID, the
                        // recipient included — exactly what a canary must never repeat.
                        $dsn = ['sent' => '2.0.0', 'bounced' => '5.1.1', 'deferred' => '4.4.1', 'expired' => '4.4.1'][$delivery] ?? '';
                        file_put_contents("{$state}/journal", "{$id}: to=<{$rcpt}>, relay=mx.receiver.example[192.0.2.25]:25, delay=0.4, delays=0.1/0/0.2/0.1, dsn={$dsn}, status={$delivery} (simulated reply naming <{$rcpt}>)\n", FILE_APPEND);
                        $queue = $delivery === 'deferred' ? 'deferred' : null;
                    } elseif ($delivery === 'none') {
                        $queue = 'active';
                    }
                    if ($queue !== null) {
                        file_put_contents("{$state}/queue", "{$id}\t{$queue}\t{$rcpt}\n", FILE_APPEND);
                    }
                    $say($toggle('no-queue-id') !== null ? '250 2.0.0 Ok' : "250 2.0.0 Ok: queued as {$id}");
                }
                elseif ($verb === 'QUIT') { $say('221 2.0.0 Bye'); break; }
                else { $say('502 5.5.2 Error'); }
            }
            fclose($client);
        }
        PHP;
}

/**
 * Start the fake listener on a free loopback port, its state in STATE.
 *
 * @return array{server: resource, pipes: array<int, resource>, port: int}
 */
function mailGatewayStartFakeListener(string $scratch, string $state): array
{
    $listener = mailGatewayStartFakeListenerOn($scratch, $state, 0);

    expect($listener)->not->toBeNull('the fake mail gateway listener did not start');

    return $listener;
}

/**
 * Start the fake listener on PORT (0: any free one), its state in STATE; null
 * when PORT was asked for and something else holds it.
 *
 * @return array{server: resource, pipes: array<int, resource>, port: int}|null
 */
function mailGatewayStartFakeListenerOn(string $scratch, string $state, int $port): ?array
{
    @mkdir($state.'/toggles', 0o755, true);
    file_put_contents($scratch.'/fake-postfix.php', mailGatewayFakeListenerSource());

    $server = proc_open([PHP_BINARY, $scratch.'/fake-postfix.php', $state, (string) $port], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $listening = (int) trim((string) fgets($pipes[1]));

    if ($listening === 0 || ($port !== 0 && $listening !== $port)) {
        mailGatewayStopFakeListener(['server' => $server, 'pipes' => $pipes]);

        return null;
    }

    return ['server' => $server, 'pipes' => $pipes, 'port' => $listening];
}

/** @param  array{server: resource, pipes: array<int, resource>}  $listener */
function mailGatewayStopFakeListener(array $listener): void
{
    fclose($listener['pipes'][0]);
    proc_terminate($listener['server']);
    proc_close($listener['server']);
}

/**
 * postqueue, postcat and postsuper stubs in BIN that see only the fake queue
 * in STUB_STATE/queue ("ID<TAB>QUEUE<TAB>RECIPIENT" per line) and log every
 * call to STUB_LOG/queue.log. postqueue cannot read the queue — it fails, as
 * when the mail system is down — while STUB_STATE/postqueue-fails exists, or
 * STUB_STATE/postqueue-fails-after-delete once postsuper has deleted anything.
 */
function mailGatewayFakeQueueTools(string $bin): void
{
    $tools = [
        'postqueue' => <<<'STUB'
            #!/bin/bash
            printf 'postqueue %s\n' "$*" >> "${STUB_LOG}/queue.log"
            [[ "$1" == -j ]] || exit 1
            if [[ -e "${STUB_STATE}/postqueue-fails" ]] || { [[ -e "${STUB_STATE}/postqueue-fails-after-delete" ]] && [[ -e "${STUB_STATE}/deleted" ]]; }; then
                echo 'postqueue: fatal: Queue report unavailable - mail system is down' >&2
                exit 69
            fi
            while IFS=$'\t' read -r id queue rcpt; do
                [[ -n "${id}" ]] || continue
                printf '{"queue_name": "%s", "queue_id": "%s", "sender": "", "recipients": [{"address": "%s"}]}\n' "${queue}" "${id}" "${rcpt}"
            done < "${STUB_STATE}/queue"
            STUB,
        'postcat' => <<<'STUB'
            #!/bin/bash
            printf 'postcat %s\n' "$*" >> "${STUB_LOG}/queue.log"
            [[ "$1" == -h && "$2" == -q && -n "${3:-}" ]] || exit 1
            cat "${STUB_STATE}/headers-$3" 2>/dev/null || exit 1
            STUB,
        'postsuper' => <<<'STUB'
            #!/bin/bash
            printf 'postsuper %s\n' "$*" >> "${STUB_LOG}/queue.log"
            [[ "$1" == -d && -n "${2:-}" ]] || exit 1
            touch "${STUB_STATE}/deleted"
            awk -F'\t' -v id="$2" -v queue="${3:-}" '!($1 == id && (queue == "" || $2 == queue))' "${STUB_STATE}/queue" > "${STUB_STATE}/queue.next" \
                && mv "${STUB_STATE}/queue.next" "${STUB_STATE}/queue"
            STUB,
    ];

    foreach ($tools as $name => $body) {
        file_put_contents($bin.'/'.$name, $body."\n");
        chmod($bin.'/'.$name, 0o755);
    }
}

/*
|--------------------------------------------------------------------------
| The trusted bundle an activation runs from, and the host it activates
|--------------------------------------------------------------------------
|
| activate-mail-outbound copies the trusted infrastructure/ tree it runs from,
| so its tests run it from a bundle of their own: scratch/bundle holds the
| REAL activate-mail-outbound, send-mail-canary, smtp-submission,
| mail-routing, mail-identity, targets and install-mail-gateway (as
| install-mail-gateway.real, behind a thin wrapper that logs each call and
| can make one fail), with the four reviewed documents, and stubs for the
| signer's installer and the signing verifier. Every copy of the bundle the
| activation makes carries the same tools, so each judges its own documents.
|
| The host is mailGatewayHost()'s simulated Postfix host, on which the real
| gateway records its applied policy, refuses the activation boundary and
| consumes the activation's authorizations. mail-identity's DNS, address and
| key are mailIdentityDnsHost()'s, with tits-guru's real key and correct
| public DNS. host/calls.log is every gateway, signer and signing-verifier
| call, with the tits-guru delivery mode of the bundle it came from.
|
| Toggles (files under host/toggles): gateway-apply-fails-MODE (the installer
| refuses, changing nothing), gateway-apply-breaks-MODE (it installs, then
| fails), gateway-verify-fails-MODE, leak-direct-route (staging's listener is
| given tits-guru's direct route after an outbound apply), signer-down,
| readonly-signing-fails (verify-mail-signing --read-only refuses, so
| readiness does), e2e-foreign-accepted, e2e-exits-nonzero (the acceptance
| prints a passing result but exits 1).
*/

/**
 * The wrapper around the real gateway, and the stubs of the signer's installer
 * and the signing verifier, by name.
 *
 * @return array<string, string>
 */
function mailActivationOwnerStubs(): array
{
    return [
        'install-mail-gateway' => <<<'STUB'
            #!/bin/bash
            here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
            mode="$(jq -r '.targets["tits-guru"].delivery_mode' "${here}/../config/mail-routing.json")"
            printf 'install-mail-gateway %s [%s]\n' "$*" "${mode}" >> "${STUB_HOST}/calls.log"
            toggle() { [[ -f "${STUB_HOST}/toggles/$1" ]]; }
            case "${1:-}" in
                --apply)
                    if toggle "gateway-apply-fails-${mode}"; then
                        echo "  CONFLICT the installer refused (simulated) — nothing was changed"
                        exit 1
                    fi
                    bash "${here}/install-mail-gateway.real" "$@"
                    status=$?
                    if (( status == 0 )) && [[ "${mode}" == outbound ]] && toggle leak-direct-route; then
                        sed -e 's#content_filter=rateguru-capture-staging-main:\[127\.0\.0\.1\]:1025#content_filter=rateguru-outbound-tits-guru:#' \
                            "${STUB_FS}/etc/postfix/master.cf" > "${STUB_FS}/etc/postfix/master.cf.next" \
                            && mv "${STUB_FS}/etc/postfix/master.cf.next" "${STUB_FS}/etc/postfix/master.cf"
                    fi
                    if (( status == 0 )) && toggle "gateway-apply-breaks-${mode}"; then
                        echo "  ERROR the installer failed after installing (simulated)"
                        exit 1
                    fi
                    exit "${status}"
                    ;;
                --verify)
                    if toggle "gateway-verify-fails-${mode}"; then
                        echo "  DRIFT the gateway does not verify (simulated)"
                        exit 1
                    fi
                    ;;
            esac
            exec bash "${here}/install-mail-gateway.real" "$@"
            STUB,
        'install-mail-signing' => <<<'STUB'
            #!/bin/bash
            [[ "${1:-}" == --milter-endpoint ]] || printf 'install-mail-signing %s\n' "$*" >> "${STUB_HOST}/calls.log"
            case "${1:-}" in
                --milter-endpoint) echo 'inet:127.0.0.1:8891'; exit 0 ;;
                --verify)
                    if [[ -f "${STUB_HOST}/toggles/signer-down" ]]; then
                        echo "  FAIL opendkim.service is not running (simulated)"
                        exit 1
                    fi
                    echo "  PASS the signer runs on 127.0.0.1:8891 and reads the key (simulated)"
                    exit 0
                    ;;
            esac
            exit 64
            STUB,
        'verify-mail-signing' => <<<'STUB'
            #!/bin/bash
            here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
            mode="$(jq -r '.targets["tits-guru"].delivery_mode' "${here}/../config/mail-routing.json")"
            printf 'verify-mail-signing %s [%s]\n' "$*" "${mode}" >> "${STUB_HOST}/calls.log"
            toggle() { [[ -f "${STUB_HOST}/toggles/$1" ]]; }
            refuse() {
                echo "  FAIL $1"
                printf 'RATEGURU_MAIL_SIGNING_RESULT={"target":"%s","mode":"e2e","status":"fail","foreign_from_rejected":%s,"queue_id":null,"held":false,"removed":false,"signature":null}\n' "${3:-}" "$2"
                exit 1
            }
            case "${1:-}" in
                --read-only)
                    "${here}/install-mail-gateway" --verify >/dev/null 2>&1 || { echo "  FAIL the gateway's wiring (simulated)"; exit 1; }
                    toggle signer-down && { echo "  FAIL the signer is not running (simulated)"; exit 1; }
                    toggle readonly-signing-fails && { echo "  FAIL the signer cannot read the key (simulated)"; exit 1; }
                    echo "  PASS the signer and the gateway's wiring (simulated)"
                    exit 0
                    ;;
                --e2e)
                    target="${3:-}"
                    [[ "${mode}" == held ]] || refuse "${target}'s mail is ${mode}, not held — nothing was submitted" false "${target}"
                    "${here}/install-mail-gateway" --verify >/dev/null 2>&1 || refuse "the read-only signing contract does not hold — nothing was submitted" false "${target}"
                    toggle e2e-foreign-accepted && refuse "the held listener ACCEPTED a message whose From is outside tits.guru (simulated)" false "${target}"
                    echo "  PASS a foreign From refused; the probe signed, held and removed (simulated)"
                    printf 'RATEGURU_MAIL_SIGNING_RESULT={"target":"%s","mode":"e2e","status":"pass","foreign_from_rejected":true,"queue_id":"E2E0000001","held":true,"removed":true,"signature":{"d":"tits.guru","s":"rg1","a":"rsa-sha256"}}\n' "${target}"
                    toggle e2e-exits-nonzero && exit 1
                    exit 0
                    ;;
            esac
            exit 64
            STUB,
    ];
}

/**
 * The mail routing policy and host outbound contract the repository commits,
 * as arrays — what every bundle built from it requests.
 *
 * @return array{routing: array<string, mixed>, outbound: array<string, mixed>}
 */
function mailCommittedPolicy(): array
{
    return [
        'routing' => json_decode(File::get(base_path('infrastructure/config/mail-routing.json')), true, 512, JSON_THROW_ON_ERROR),
        'outbound' => json_decode(File::get(base_path('infrastructure/config/mail-outbound.json')), true, 512, JSON_THROW_ON_ERROR),
    ];
}

/**
 * The routing policy and host contract that request tits-guru's activation:
 * the committed ones, tits-guru's submission moved to PORT when one is given.
 *
 * @return array{routing: array<string, mixed>, outbound: array<string, mixed>}
 */
function mailActivationRequest(?int $port = null): array
{
    $request = mailCommittedPolicy();

    if ($port !== null) {
        $request['routing']['targets']['tits-guru']['submission']['port'] = $port;
    }

    return $request;
}

/**
 * The pre-activation state: the activation request with exactly its three
 * changes undone — tits-guru held, no outbound route, direct delivery disabled
 * — and every other field as requested. It is what a host recorded before
 * activate-mail-outbound crossed it, and what a held simulated host starts
 * from; never a second copy of the production documents.
 *
 * @return array{routing: array<string, mixed>, outbound: array<string, mixed>}
 */
function mailPreActivationPolicy(?int $port = null): array
{
    $policy = mailActivationRequest($port);
    $policy['routing']['targets']['tits-guru']['delivery_mode'] = 'held';
    unset($policy['routing']['targets']['tits-guru']['outbound']);
    $policy['outbound']['direct']['enabled'] = false;

    return $policy;
}

/**
 * A scratch checkout of the infrastructure tree under SCRATCH whose mail
 * routing policy and host contract are the pre-activation ones — the
 * repository before tits-guru's activation was requested, and so before its
 * lifecycle was: tits-guru is planned there. Returns its root.
 */
function mailPreActivationCheckout(string $scratch): string
{
    $repo = provisionRepo($scratch, json_encode(preActivationRegistry(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    $policy = mailPreActivationPolicy();

    file_put_contents($repo.'/infrastructure/config/mail-routing.json', mailRoutingJson($policy['routing']));
    file_put_contents($repo.'/infrastructure/config/mail-outbound.json', mailRoutingJson($policy['outbound']));

    return $repo;
}

/**
 * Write a bundle of the real tools and the stubs into ROOT, with DOCUMENTS.
 *
 * @param  array<string, array<string, mixed>>  $documents
 */
function mailActivationBundle(string $root, array $documents): void
{
    @mkdir($root.'/infrastructure/scripts', 0o755, true);
    @mkdir($root.'/infrastructure/config', 0o755, true);

    foreach (['activate-mail-outbound', 'send-mail-canary', 'smtp-submission', 'public-smtp-port', 'mail-inbound-host', 'recovery-outbound-hold', 'mail-routing', 'mail-identity', 'targets', 'install-mail-gateway'] as $name) {
        $copy = $name === 'install-mail-gateway' ? 'install-mail-gateway.real' : $name;
        copy(base_path('infrastructure/scripts/'.$name), "{$root}/infrastructure/scripts/{$copy}");
        chmod("{$root}/infrastructure/scripts/{$copy}", in_array($name, sourcedLibraryNames(), true) ? 0o644 : 0o755);
    }

    foreach (mailActivationOwnerStubs() as $name => $body) {
        file_put_contents("{$root}/infrastructure/scripts/{$name}", $body."\n");
        chmod("{$root}/infrastructure/scripts/{$name}", 0o755);
    }

    foreach ($documents as $name => $data) {
        file_put_contents("{$root}/infrastructure/config/{$name}", mailRoutingJson($data));
    }
}

/**
 * A trusted bundle and the simulated host it activates.
 *
 * Options:
 *   requested  true (default): the bundle holds the committed documents, which
 *              request tits-guru's activation; false: it holds the
 *              pre-activation documents (mailPreActivationPolicy()), which
 *              request none
 *   routing    a routing policy for the bundle instead
 *   outbound   a host contract for the bundle instead
 *   registry   a registry for the bundle instead
 *   installed  'held' (default): the host's gateway was applied from the
 *              pre-activation documents, and records them; 'outbound': then
 *              activated to the bundle's request through an authorization; or
 *              an array {routing, outbound} it was applied from instead
 *   listeners  the host's other TCP listeners (default: 127.0.0.1:1025)
 *   port       tits-guru's submission port, everywhere
 *   toggles    list of toggle names
 *   queue      lines already in the queue, "ID<TAB>QUEUE<TAB>RECIPIENT"
 *   dns        DNS answers instead of the correct ones
 *   listener   true: tits-guru's submission endpoint is a running fake gateway
 *              listener (mailGatewayStartFakeListener) whose state is the
 *              host's — what a canary is sent to
 *
 * Stop it with mailActivationCleanup().
 *
 * @return array{scratch: string, bundle: string, host: string, state: string, log: string, fs: string, key: string, env: array<string, string>, listener: ?array}
 */
function mailActivationHost(array $options = []): array
{
    $toggles = $options['toggles'] ?? [];
    unset($options['toggles']);

    // A copy listens where its template's fake gateway did: that port is in
    // every document and in the configuration rendered from them.
    $host = scratchHostFromTemplate('mail-activation', $options, fn (): array => mailActivationHostBuilt($options), function (array $host): ?array {
        if ($host['listener'] === null) {
            return $host;
        }

        $host['listener'] = mailGatewayStartFakeListenerOn($host['scratch'], $host['state'], $host['listener']['port']);

        return $host['listener'] === null ? null : $host;
    });

    // Only now: a toggle describes the host from here on, not how it was set up.
    foreach ($toggles as $toggle) {
        touch("{$host['host']}/toggles/{$toggle}");
    }

    return $host;
}

/**
 * The host mailActivationHost() describes, built from nothing: its options
 * without the toggles, which describe the host from then on.
 *
 * @param  array<string, mixed>  $options
 * @return array{scratch: string, bundle: string, host: string, state: string, log: string, fs: string, key: string, env: array<string, string>, listener: ?array}
 */
function mailActivationHostBuilt(array $options): array
{
    // Every bundle's gateway reads that bundle's own documents.
    $gateway = mailGatewayHost(['listeners' => $options['listeners'] ?? ['127.0.0.1:1025'], 'policy' => null, 'outbound' => null]);
    $scratch = $gateway['scratch'];
    $fs = $gateway['fs'];
    $state = $scratch.'/state';

    foreach (['/host/toggles', '/run', '/capsules', '/tmp', '/dns', '/no-wait'] as $sub) {
        @mkdir($scratch.$sub, 0o755, true);
    }

    $listener = null;
    if ($options['listener'] ?? false) {
        $listener = mailGatewayStartFakeListener($scratch, $state);
        $options['port'] = $listener['port'];
    }

    $port = $options['port'] ?? null;
    $committed = static fn (string $name): array => json_decode(File::get(base_path("infrastructure/config/{$name}")), true, 512, JSON_THROW_ON_ERROR);
    $preActivation = mailPreActivationPolicy($port);

    $request = ($options['requested'] ?? true) ? mailActivationRequest($port) : $preActivation;
    $documents = [
        // The outbound activation is the launch's first mail step, taken while
        // tits-guru is still planned — the registry its bundles carry.
        'deployment-targets.json' => $options['registry'] ?? preActivationRegistry(),
        'mail-routing.json' => $options['routing'] ?? $request['routing'],
        'mail-outbound.json' => $options['outbound'] ?? $request['outbound'],
        'mail-identity.json' => $committed('mail-identity.json'),
    ];
    mailActivationBundle($scratch.'/bundle', $documents);

    file_put_contents($state.'/queue', implode('', array_map(static fn (string $line): string => $line."\n", $options['queue'] ?? ["FOREIGN0001\tdeferred\tsomeone@example.net"])));
    mailGatewayFakeQueueTools($scratch.'/bin');
    file_put_contents($scratch.'/bin/journalctl', <<<'STUB'
        #!/bin/bash
        printf 'journalctl %s\n' "$*" >> "${STUB_LOG}/queue.log"
        cat "${STUB_STATE}/journal" 2>/dev/null
        exit 0
        STUB."\n");
    chmod($scratch.'/bin/journalctl', 0o755);
    file_put_contents($scratch.'/no-wait/sleep', "#!/bin/sh\nexit 0\n");
    chmod($scratch.'/no-wait/sleep', 0o755);

    $key = mailIdentityInstallKey($scratch, 'tits-guru', 'rg1');
    $dns = mailIdentityDnsHost($scratch, $options['dns'] ?? mailIdentityGoodDns(mailIdentityPublicKey($key)));
    // Readiness asks the signing verifier of the bundle it runs from.
    unset($dns['RATEGURU_MAILIDENTITY_SIGNING_VERIFIER_BIN']);

    $env = [
        ...$gateway['env'],
        'PATH' => $scratch.'/no-wait:'.(getenv('PATH') ?: '/usr/bin:/bin'),
        'TMPDIR' => $scratch.'/tmp',
        'RATEGURU_MAILACTIVATE_EUID' => '0',
        'RATEGURU_MAILACTIVATE_RUN_ROOT' => $scratch.'/run',
        'RATEGURU_MAILACTIVATE_STATE_ROOT' => $scratch.'/capsules',
        'RATEGURU_MAILACTIVATE_POSTQUEUE_BIN' => $scratch.'/bin/postqueue',
        'RATEGURU_MAILACTIVATE_POSTCONF_BIN' => $scratch.'/bin/postconf',
        'RATEGURU_MAILACTIVATE_SS_BIN' => $scratch.'/bin/ss',
        // The port judge reads the simulated host's master.cf and records, never this machine's.
        'RATEGURU_MAILACTIVATE_FS_ROOT' => $fs,
        'RATEGURU_MAILCANARY_EUID' => '0',
        'RATEGURU_MAILCANARY_FILE_OWNER_UID' => (string) posix_getuid(),
        'RATEGURU_MAILCANARY_POSTQUEUE_BIN' => $scratch.'/bin/postqueue',
        'RATEGURU_MAILCANARY_POSTSUPER_BIN' => $scratch.'/bin/postsuper',
        'RATEGURU_MAILCANARY_JOURNALCTL_BIN' => $scratch.'/bin/journalctl',
        'RATEGURU_MAILCANARY_DELIVERY_WINDOW' => '3',
        'RATEGURU_MAILCANARY_POLL_INTERVAL' => '1',
        'STUB_HOST' => $scratch.'/host',
        ...$dns,
    ];

    $host = [
        'scratch' => $scratch, 'bundle' => $scratch.'/bundle', 'host' => $scratch.'/host', 'state' => $state,
        'log' => $scratch.'/log', 'fs' => $fs, 'key' => $key, 'env' => $env, 'listener' => $listener,
    ];

    // The gateway the host starts with, applied by the real installer from a
    // bundle of its own — and, for an activated host, crossed to the request
    // with the authorization activate-mail-outbound would write.
    $installed = $options['installed'] ?? 'held';
    $start = is_array($installed) ? $installed : $preActivation;
    $apply = static function (array $docs) use ($host, $scratch, $documents): void {
        $root = $scratch.'/installed';
        File::deleteDirectory($root);
        mailActivationBundle($root, [...$documents, 'mail-routing.json' => $docs['routing'], 'mail-outbound.json' => $docs['outbound']]);
        [$status, $output] = mailActivationRun(['bundle' => $root] + $host, ['--apply'], [], 'install-mail-gateway');
        expect($status)->toBe(0, "the simulated host could not be given its starting gateway:\n{$output}");
    };

    $apply($start);

    if ($installed === 'outbound') {
        mailGatewayAuthorize($host, 'activate', 'tits-guru', [], [], $scratch.'/bundle/infrastructure/scripts/install-mail-gateway.real');
        $apply(['routing' => $documents['mail-routing.json'], 'outbound' => $documents['mail-outbound.json']]);
    }

    File::deleteDirectory($scratch.'/installed');
    @unlink($host['host'].'/calls.log');
    file_put_contents($host['log'].'/mutations.log', '');

    return $host;
}

function mailActivationCleanup(array $host): void
{
    if ($host['listener'] !== null) {
        mailGatewayStopFakeListener($host['listener']);
    }

    removeScratchDir($host['scratch']);
}

/** A recipient file holding CONTENT, readable by its owner alone. */
function mailCanaryRecipientFile(array $host, string $content, int $mode = 0o600): string
{
    $path = $host['scratch'].'/recipient';
    file_put_contents($path, $content);
    chmod($path, $mode);

    return $path;
}

/** The machine-readable result line a canary printed, or null. */
function mailCanaryResult(string $output): ?array
{
    return preg_match_all('/^RATEGURU_MAIL_CANARY_RESULT=(\{.*\})$/m', $output, $m) === 1 ? json_decode($m[1][0], true) : null;
}

/**
 * Run one of the bundle's scripts against the simulated host.
 *
 * @return array{0: int, 1: string}
 */
function mailActivationRun(array $host, array $arguments, array $env = [], string $script = 'activate-mail-outbound'): array
{
    $process = proc_open(
        ['bash', "{$host['bundle']}/infrastructure/scripts/{$script}", ...$arguments],
        [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
        $host['scratch'],
        [...$host['env'], ...$env],
    );

    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    return [proc_close($process), $output];
}

/** The machine-readable result line an activation printed, or null. */
function mailActivationResult(string $output): ?array
{
    return preg_match_all('/^RATEGURU_MAIL_OUTBOUND_ACTIVATION_RESULT=(\{.*\})$/m', $output, $m) === 1 ? json_decode($m[1][0], true) : null;
}

/**
 * Every owner call the simulated host received, in order.
 *
 * @return list<string>
 */
function mailActivationCalls(array $host): array
{
    return array_values(array_filter(explode("\n", (string) @file_get_contents($host['host'].'/calls.log'))));
}

/** The tits-guru delivery mode the simulated host's gateway records as applied. */
function mailActivationInstalledMode(array $host): string
{
    $plan = json_decode((string) file_get_contents($host['fs'].'/var/lib/rateguru-mail-gateway/applied-plan.json'), true);

    return collect($plan['listeners'])->firstWhere('identity', 'tits-guru')['delivery_mode'];
}

/** The capsule directory of tits-guru's activation on the simulated host. */
function mailActivationCapsule(array $host): string
{
    return $host['scratch'].'/capsules/tits-guru';
}

/*
|--------------------------------------------------------------------------
| The inbound mail contract's CLI
|--------------------------------------------------------------------------
|
| infrastructure/scripts/mail-inbound run against the committed contract or
| fixture documents: MailInboundTest proves the contract with it, and the
| gateway's and the activation's tests read the plan it renders.
*/

function mailInboundScript(): string
{
    return base_path('infrastructure/scripts/mail-inbound');
}

/** @return array<string, mixed> */
function mailInboundContract(): array
{
    return json_decode(File::get(base_path('infrastructure/config/mail-inbound.json')), true, 512, JSON_THROW_ON_ERROR);
}

/**
 * The committed contract — or BASE — with dot-path changes applied.
 *
 * @param  array<string, mixed>  $set
 * @param  list<string>  $forget
 * @param  array<string, mixed>|null  $base
 * @return array<string, mixed>
 */
function mailInboundContractWith(array $set = [], array $forget = [], ?array $base = null): array
{
    return withDotPaths($base ?? mailInboundContract(), $set, $forget);
}

/**
 * Run the shipped CLI. Each document given is written to a scratch file and
 * passed with its own flag; one left out is the committed file, reached
 * through the script's defaults. A string document is written verbatim, for
 * one that is not a valid contract to begin with.
 *
 * stdout and stderr are kept apart: a refusal must print nothing on stdout,
 * and a plan or verdict must be nothing but JSON.
 *
 * @param  list<string>  $arguments
 * @param  array<string, array<string, mixed>|string>  $documents  keyed inbound, routing, registry, outbound, identity
 * @return array{status: int, stdout: string, stderr: string}
 */
function mailInboundRun(array $arguments, array $documents = [], ?string $script = null): array
{
    $scratch = makeScratchDir('mail-inbound');

    try {
        foreach ($documents as $name => $document) {
            expect(['inbound', 'routing', 'registry', 'outbound', 'identity'])->toContain($name);

            file_put_contents("{$scratch}/{$name}.json", is_string($document) ? $document : mailRoutingJson($document));
            $arguments = [...$arguments, "--{$name}", "{$scratch}/{$name}.json"];
        }

        $process = proc_open(
            ['bash', $script ?? mailInboundScript(), ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $scratch,
            ['PATH' => getenv('PATH') ?: '/usr/bin:/bin', 'HOME' => $scratch],
        );

        expect($process)->not->toBeFalse('could not start mail-inbound');

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['status' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
    } finally {
        removeScratchDir($scratch);
    }
}

/**
 * A command's JSON, decoded — after proving it succeeded cleanly.
 *
 * @param  list<string>  $arguments
 * @param  array<string, array<string, mixed>|string>  $documents
 * @return array<string, mixed>
 */
function mailInboundJson(array $arguments, array $documents = []): array
{
    $run = mailInboundRun($arguments, $documents);

    expect($run['status'])->toBe(0, $run['stderr']);
    expect($run['stderr'])->toBe('');

    return json_decode($run['stdout'], true, 512, JSON_THROW_ON_ERROR);
}

/*
|--------------------------------------------------------------------------
| The simulated inbound host
|--------------------------------------------------------------------------
|
| Inbound mail is received by the host's one Postfix, so its simulated host is
| the gateway's (mailGatewayHost): the REAL install-mail-gateway, with its stubs
| for systemd, ss and Postfix's own tools — test doubles that read back what
| was rendered, not Postfix. To it come a trusted bundle of the real scripts
| and documents, and stubs for the inbound store's tools (the account, the
| volume, the mount, the sysctl), openssl, ip and the packet filter. A host in
| a given inbound state is reached by the real transitions: the authorization
| activate-mail-inbound writes, consumed by the real gateway. A fake SMTP
| listener (mailInboundFakeListenerSource) answers every probe of the
| activation from the configuration the real gateway rendered, so a proof that
| passes has judged the real render.
|
| The MailGatewayInbound*Test files prove the gateway's inbound part on it, the
| MailInboundStoreTest file the store, the MailInboundActivation*Test files the
| activation, and MailPublicSmtpPortTest the one judge of port 25. That the
| render behaves on a real Postfix is MailInboundRealPostfixTest's.
*/

/** The scripts a trusted inbound bundle carries. */
function mailInboundBundleScripts(): array
{
    return [
        'install-mail-gateway', 'install-mail-inbound', 'install-mail-inbound-monitor', 'install-mail-inbound-tls', 'activate-mail-inbound', 'mail-inbound', 'mail-inbound-host',
        'public-smtp-port', 'recovery-outbound-hold', 'smtp-submission', 'mail-routing', 'mail-identity', 'targets',
    ];
}

/**
 * The documents of an inbound bundle: the committed identity and inbound
 * contract, and the registry, routing policy and host contract a gateway first
 * records (preActivationRegistry, mailPreActivationPolicy) — inbound mail is
 * the same on either side of the outbound activation.
 *
 * @return array<string, array<string, mixed>>
 */
function mailInboundDocuments(?array $inbound = null): array
{
    $committed = static fn (string $name): array => json_decode(File::get(base_path("infrastructure/config/{$name}")), true, 512, JSON_THROW_ON_ERROR);
    $held = mailPreActivationPolicy();

    return [
        'deployment-targets.json' => preActivationRegistry(),
        'mail-routing.json' => $held['routing'],
        'mail-outbound.json' => $held['outbound'],
        'mail-identity.json' => $committed('mail-identity.json'),
        'mail-inbound.json' => $inbound ?? $committed('mail-inbound.json'),
    ];
}

/** Write a trusted inbound bundle into ROOT: the real scripts, DOCUMENTS, and the signer's endpoint. */
function mailInboundBundle(string $root, array $documents): string
{
    @mkdir($root.'/infrastructure/scripts', 0o755, true);
    @mkdir($root.'/infrastructure/config', 0o755, true);

    foreach (mailInboundBundleScripts() as $name) {
        copy(base_path('infrastructure/scripts/'.$name), "{$root}/infrastructure/scripts/{$name}");
        chmod("{$root}/infrastructure/scripts/{$name}", in_array($name, sourcedLibraryNames(), true) ? 0o644 : 0o755);
    }

    // The signer's installer says where it listens, and nothing else is asked
    // of it here.
    file_put_contents("{$root}/infrastructure/scripts/install-mail-signing", "#!/bin/bash\n[[ \"\${1:-}\" == --milter-endpoint ]] && { echo 'inet:127.0.0.1:8891'; exit 0; }\nexit 64\n");
    chmod("{$root}/infrastructure/scripts/install-mail-signing", 0o755);

    foreach ($documents as $name => $data) {
        file_put_contents("{$root}/infrastructure/config/{$name}", mailRoutingJson($data));
    }

    return $root;
}

/** @return array<string, string> */
function mailInboundStubs(): array
{
    return [
        // The account database: the store's own entry, and every other account
        // in passwd and shadow.
        'getent' => <<<'STUB'
            #!/bin/bash
            S="${STUB_STATE}"
            case "$1:${2:-}" in
                passwd:rateguru-mail-inbound) [[ -e "${S}/store-user" ]] || exit 2; cat "${S}/store-user" ;;
                passwd:) cat "${S}/passwd" 2>/dev/null; cat "${S}/store-user" 2>/dev/null; exit 0 ;;
                passwd:*) grep "^$2:" "${S}/passwd" 2>/dev/null || exit 2 ;;
                shadow:*) grep "^$2:" "${S}/shadow" 2>/dev/null || exit 2 ;;
                *) exit 2 ;;
            esac
            STUB,
        'useradd' => <<<'STUB'
            #!/bin/bash
            printf 'useradd %s\n' "$*" >> "${STUB_LOG}/mutations.log"
            [[ -e "${STUB_TOGGLES}/useradd-fail" ]] && exit 1
            name="${@: -1}"
            if [[ "${name}" == rateguru-mail-inbound ]]; then
                printf 'rateguru-mail-inbound:x:4321:4321:RateGuru inbound mail store:/nonexistent:/usr/sbin/nologin\n' > "${STUB_STATE}/store-user"
                exit 0
            fi
            home="" shell="" comment=""
            while [[ $# -gt 1 ]]; do
                case "$1" in
                    --home-dir) home="$2"; shift 2 ;;
                    --shell) shell="$2"; shift 2 ;;
                    --comment) comment="$2"; shift 2 ;;
                    *) shift ;;
                esac
            done
            printf '%s:x:4400:4400:%s:%s:%s\n' "${name}" "${comment}" "${home}" "${shell}" >> "${STUB_STATE}/passwd"
            printf '%s:!:20000:0:99999:7:::\n' "${name}" >> "${STUB_STATE}/shadow"
            STUB,
        // visudo -cqf FILE: the rule parses, unless a toggle says it does not.
        'visudo' => <<<'STUB'
            #!/bin/bash
            printf 'visudo %s\n' "$*" >> "${STUB_LOG}/reads.log"
            [[ -e "${STUB_TOGGLES}/visudo-fail" ]] && { echo "visudo: syntax error" >&2; exit 1; }
            exit 0
            STUB,
        'fallocate' => <<<'STUB'
            #!/bin/bash
            printf 'fallocate %s\n' "$*" >> "${STUB_LOG}/mutations.log"
            dd if=/dev/zero of="$3" bs=1 count=0 seek="$2" 2>/dev/null
            STUB,
        'mkfs.ext4' => <<<'STUB'
            #!/bin/bash
            printf 'mkfs.ext4 %s\n' "$*" >> "${STUB_LOG}/mutations.log"
            STUB,
        // The store volume is mounted while its mount unit is active.
        'findmnt' => <<<'STUB'
            #!/bin/bash
            [[ -e "${STUB_STATE}/var-lib-rateguru\x2dmail\x2dinbound-store.mount.active" ]] || exit 1
            case "$*" in
                *TARGET*) echo "${STUB_FS}/var/lib/rateguru-mail-inbound/store" ;;
                *) cat "${STUB_STATE}/mount-options" 2>/dev/null || echo 'ext4 rw,nosuid,nodev,noexec,relatime rgmailin' ;;
            esac
            STUB,
        'df' => <<<'STUB'
            #!/bin/bash
            case "$*" in
                *rateguru-mail-inbound/store*--output=avail*|*--output=avail*rateguru-mail-inbound/store*) printf 'Avail\n%s\n' "$(cat "${STUB_STATE}/store-free" 2>/dev/null || echo 1000000000)" ;;
                *--output=avail*) printf 'Avail\n%s\n' "$(cat "${STUB_STATE}/free")" ;;
                *--output=used*) printf 'Used\n4096\n' ;;
            esac
            STUB,
        'sysctl' => <<<'STUB'
            #!/bin/bash
            case "$1" in
                -n) cat "${STUB_STATE}/nonlocal-bind" 2>/dev/null || echo 0 ;;
                -q) printf 'sysctl %s\n' "$*" >> "${STUB_LOG}/mutations.log"
                    [[ -e "${STUB_TOGGLES}/sysctl-fail" ]] && exit 1
                    echo 1 > "${STUB_STATE}/nonlocal-bind" ;;
            esac
            STUB,
        // openssl's verdicts on the simulated certificate: what the certificate
        // a test wrote says of itself (mailInboundTestCertificate) — its names,
        // its days left, whether it chains to a trusted authority, the key it
        // belongs to — or, for one that says nothing, the toggles. A toggle
        // refuses either.
        'openssl' => <<<'STUB'
            #!/bin/bash
            # Run in an environment of its own, as Certbot runs its hooks, it finds the
            # simulated host beside itself.
            here="$(cd "$(dirname "$0")/.." && pwd)"
            : "${STUB_STATE:=${here}/state}" "${STUB_LOG:=${here}/log}" "${STUB_TOGGLES:=${here}/toggles}" "${STUB_FS:=${here}/fs}"
            input="" previous=""
            for argument in "$@"; do
                [[ "${previous}" == -in ]] && input="${argument}"
                previous="${argument}"
            done
            [[ "$1" == verify ]] && input="${@: -1}"
            card="$(grep -m 1 -o 'rateguru-test-certificate .*' "${input}" 2>/dev/null || true)"
            field() { sed -n "s/.* $1=\([^ ]*\).*/\1/p" <<<" ${card}"; }
            case "$1 $*" in
                *-checkend*)
                    [[ -e "${STUB_TOGGLES}/tls-expiring" ]] && exit 1
                    [[ -z "${card}" ]] || (( $(field days) * 86400 > ${@: -1} )) || exit 1
                    exit 0 ;;
                verify*)
                    [[ -e "${STUB_TOGGLES}/tls-untrusted" ]] && exit 2
                    [[ -z "${card}" || "$(field trusted)" == yes ]] || { echo "error 20 at 0 depth lookup: unable to get local issuer certificate" >&2; exit 2; }
                    echo "fullchain.pem: OK"; exit 0 ;;
                *-checkhost*)
                    name="${@: -1}"
                    if [[ -e "${STUB_TOGGLES}/tls-wrong-name" ]] || { [[ -n "${card}" ]] && [[ ",$(field names)," != *",${name},"* ]]; }; then
                        echo "Hostname ${name} does NOT match certificate"
                    else
                        echo "Hostname ${name} does match certificate"
                    fi
                    exit 0 ;;
                *-pubkey*) [[ -n "${card}" ]] && echo "PUBLIC KEY $(field key)" || echo "PUBLIC KEY A" ;;
                pkey*)
                    id="$(sed -n 's/^rateguru-test-key id=\([^ ]*\).*/\1/p' "${input}" 2>/dev/null)"
                    if [[ -n "${id}" ]]; then echo "PUBLIC KEY ${id}"
                    elif [[ -e "${STUB_TOGGLES}/tls-key-mismatch" ]]; then echo "PUBLIC KEY B"
                    else echo "PUBLIC KEY A"; fi ;;
                "x509 x509 -in ${input} -noout") grep -q -- '-----BEGIN CERTIFICATE-----' "${input}" 2>/dev/null || exit 1 ;;
            esac
            exit 0
            STUB,
        // Certbot is installed, and never run: anything asked of it is logged,
        // and refused.
        'certbot' => <<<'STUB'
            #!/bin/bash
            # Run in an environment of its own, as Certbot runs its hooks, it finds the
            # simulated host beside itself.
            here="$(cd "$(dirname "$0")/.." && pwd)"
            : "${STUB_STATE:=${here}/state}" "${STUB_LOG:=${here}/log}" "${STUB_TOGGLES:=${here}/toggles}" "${STUB_FS:=${here}/fs}"
            printf 'certbot %s\n' "$*" >> "${STUB_LOG}/mutations.log"
            exit 1
            STUB,
        // install(1) and mv(1) as the deploy hook runs them — the real ones,
        // unless a toggle says otherwise: every install fails; the move of the
        // staged certificate into place fails (never a move of the previous pair
        // back); or, right after the staged key has been moved into place, the
        // hook itself is killed outright (tls-mv-kill) or terminated (tls-mv-term).
        'tls-install' => <<<'STUB'
            #!/bin/bash
            # Run in an environment of its own, as Certbot runs its hooks, it finds the
            # simulated host beside itself.
            here="$(cd "$(dirname "$0")/.." && pwd)"
            : "${STUB_STATE:=${here}/state}" "${STUB_LOG:=${here}/log}" "${STUB_TOGGLES:=${here}/toggles}" "${STUB_FS:=${here}/fs}"
            [[ -e "${STUB_TOGGLES}/tls-install-fail" && "$1" != -d ]] && { echo "install: simulated failure" >&2; exit 1; }
            exec install "$@"
            STUB,
        'tls-mv' => <<<'STUB'
            #!/bin/bash
            # Run in an environment of its own, as Certbot runs its hooks, it finds the
            # simulated host beside itself.
            here="$(cd "$(dirname "$0")/.." && pwd)"
            : "${STUB_STATE:=${here}/state}" "${STUB_LOG:=${here}/log}" "${STUB_TOGGLES:=${here}/toggles}" "${STUB_FS:=${here}/fs}"
            from="${@: -2:1}"
            if [[ -e "${STUB_TOGGLES}/tls-mv-fail" && "${from}" == */.tls-incoming.*/fullchain.pem ]]; then
                echo "mv: simulated failure" >&2
                exit 1
            fi
            mv "$@"
            status=$?
            if [[ "${from}" == */.tls-incoming.*/privkey.pem ]]; then
                [[ -e "${STUB_TOGGLES}/tls-mv-kill" ]] && kill -KILL "${PPID}"
                [[ -e "${STUB_TOGGLES}/tls-mv-term" ]] && kill -TERM "${PPID}"
            fi
            exit "${status}"
            STUB,
        'ip' => <<<'STUB'
            #!/bin/bash
            address="$(cat "${STUB_STATE}/address")"
            case "$*" in
                *"route get"*) [[ -n "${address}" ]] || exit 1; printf '1.1.1.1 via 10.0.0.1 dev eth0 src %s uid 0\n    cache\n' "${address}" ;;
                *"addr show"*)
                    printf '1: lo    inet 127.0.0.1/8 scope host lo\n'
                    [[ -n "${address}" && ! -e "${STUB_TOGGLES}/address-gone" ]] && printf '2: eth0    inet %s/24 brd 0.0.0.0 scope global eth0\n' "${address}"
                    exit 0 ;;
            esac
            STUB,
        'ufw' => <<<'STUB'
            #!/bin/bash
            S="${STUB_STATE}"
            case "$1" in
                status)
                    if [[ "$(cat "${S}/ufw")" == active ]]; then
                        printf 'Status: active\n\nTo                         Action      From\n--                         ------      ----\n'
                        cat "${S}/ufw-rules"
                    else
                        echo 'Status: inactive'
                    fi ;;
                allow)
                    printf 'ufw %s\n' "$*" >> "${STUB_LOG}/mutations.log"
                    [[ -e "${STUB_TOGGLES}/ufw-fail" ]] && exit 1
                    # allow in proto tcp to ADDRESS port 25 comment COMMENT
                    printf '%s 25/tcp                    ALLOW       Anywhere                   # %s\n' "$6" "${@: -1}" >> "${S}/ufw-rules" ;;
                delete)
                    printf 'ufw %s\n' "$*" >> "${STUB_LOG}/mutations.log"
                    [[ -e "${STUB_TOGGLES}/ufw-delete-fail" ]] && exit 1
                    # delete allow in proto tcp to ADDRESS port 25 comment COMMENT
                    grep -v "^$7 25/tcp .*# ${@: -1}\$" "${S}/ufw-rules" > "${S}/ufw-rules.new" || true
                    mv "${S}/ufw-rules.new" "${S}/ufw-rules" ;;
            esac
            STUB,
        'nft' => "#!/bin/bash\ncat \"\${STUB_STATE}/filter\"",
        'iptables-save' => "#!/bin/bash\ncat \"\${STUB_STATE}/filter\"",
        'iptables-legacy-save' => "#!/bin/bash\nexit 0",
        // postqueue -j: the shared queue's listing, one JSON object a line.
        'postqueue' => <<<'STUB'
            #!/bin/bash
            [[ -e "${STUB_TOGGLES}/postqueue-fail" ]] && exit 1
            cat "${STUB_STATE}/queue" 2>/dev/null
            exit 0
            STUB,
        // postcat -e -q ID: one queued message's envelope records — and nothing
        // else: asked for anything but the envelope, it refuses.
        'postcat' => <<<'STUB'
            #!/bin/bash
            printf 'postcat %s\n' "$*" >> "${STUB_LOG}/reads.log"
            [[ -e "${STUB_TOGGLES}/postcat-fail" ]] && { echo "postcat: fatal: simulated" >&2; exit 1; }
            [[ "$#" == 3 && "$1" == -e && "$2" == -q ]] || { echo "postcat: only the envelope (-e -q ID) is simulated" >&2; exit 64; }
            cat "${STUB_STATE}/envelopes/$3" 2>/dev/null || { echo "postcat: fatal: open queue file $3: No such file or directory" >&2; exit 1; }
            STUB,
    ];
}

/** A public key the host's root already holds: never a monitor's. */
const MAIL_MONITOR_BOOTSTRAP_KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIBootstrapKeyOfRootOnTheSimulatedHost0000000';

/** The monitor's own public key, as ssh-keygen writes it. */
const MAIL_MONITOR_KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIMonitorKeyOfItsOwnOnTheSimulatedHost0000000 rateguru-mail-monitor';

/**
 * Install the monitor's access on HOST through the activation, as the install
 * workflow does. @return array{0: int, 1: string, 2: ?array}
 */
function mailInboundMonitorInstalled(array $host, string $key = MAIL_MONITOR_KEY): array
{
    [$status, $output] = mailInboundHostRun($host, 'activate-mail-inbound', ['--install-monitor', '--target', 'tits-guru', '--monitor-public-key', $key]);

    return [$status, $output, mailInboundResult($output)];
}

/**
 * Run the installed monitor on HOST as its forced command would: no argument.
 *
 * @return array{0: int, 1: string, 2: ?array}
 */
function mailInboundMonitorRun(array $host, array $arguments = []): array
{
    [$status, $output] = mailInboundHostRunProgram($host, $host['fs'].'/usr/local/libexec/rateguru-mail-inbound-monitor', $arguments);
    $line = collect(preg_split('/\R/', $output))->first(static fn (string $line): bool => str_starts_with($line, 'RATEGURU_MAIL_INBOUND_MONITOR_RESULT='));

    return [$status, $output, $line === null ? null : json_decode(substr($line, strlen('RATEGURU_MAIL_INBOUND_MONITOR_RESULT=')), true)];
}

/** What stands in for private key material: no output may ever contain it. */
const MAIL_TLS_KEY_SECRET = 'PRIVATE-KEY-MATERIAL-that-is-never-printed';

/**
 * A certificate for the simulated openssl, which judges it by what it says of
 * itself: CARD's names (comma-separated), days left, whether it chains to a
 * trusted authority, and the key it belongs to.
 */
function mailInboundTestCertificate(array $card = []): string
{
    $card += ['names' => 'mx1.tits.guru', 'days' => 89, 'trusted' => 'yes', 'key' => 'k1', 'serial' => 1];

    return "-----BEGIN CERTIFICATE-----\nrateguru-test-certificate names={$card['names']} days={$card['days']} trusted={$card['trusted']} key={$card['key']} serial={$card['serial']}\n-----END CERTIFICATE-----\n"
        ."-----BEGIN CERTIFICATE-----\nan intermediate certificate\n-----END CERTIFICATE-----\n";
}

/** A private key for the simulated openssl: its public half is named ID. */
function mailInboundTestKey(string $id = 'k1'): string
{
    return "-----BEGIN PRIVATE KEY-----\nrateguru-test-key id={$id}\n".MAIL_TLS_KEY_SECRET."-{$id}\n-----END PRIVATE KEY-----\n";
}

/**
 * Certbot's lineage NAME on HOST, as Certbot lays it out: VERSION of the pair
 * in archive/ — the certificate CARD describes (mailInboundTestCertificate;
 * its key k<VERSION> unless CARD names one), the private key KEY (the
 * certificate's own unless given), 0600 — live/ linking to it, relatively,
 * the renewal configuration and Certbot's timer enabled. A later VERSION is a
 * renewal: the live links move to it and the earlier files stay.
 */
function mailInboundCertbotLineage(array $host, int $version = 1, array $card = [], ?string $key = null, string $name = 'mx1.tits.guru'): void
{
    $root = $host['fs'].'/etc/letsencrypt';

    foreach (['', '/live', '/archive', "/live/{$name}", "/archive/{$name}", '/renewal'] as $directory) {
        @mkdir($root.$directory, 0o755, true);
    }
    chmod($root.'/live', 0o700);
    chmod($root.'/archive', 0o700);

    $card += ['key' => 'k'.$version, 'serial' => $version];
    $files = [
        'cert' => mailInboundTestCertificate($card),
        'chain' => "-----BEGIN CERTIFICATE-----\nan intermediate certificate\n-----END CERTIFICATE-----\n",
        'fullchain' => mailInboundTestCertificate($card),
        'privkey' => mailInboundTestKey($key ?? $card['key']),
    ];

    foreach ($files as $part => $content) {
        $archived = "{$root}/archive/{$name}/{$part}{$version}.pem";
        file_put_contents($archived, $content);
        chmod($archived, $part === 'privkey' ? 0o600 : 0o644);

        $live = "{$root}/live/{$name}/{$part}.pem";
        @unlink($live);
        symlink("../../archive/{$name}/{$part}{$version}.pem", $live);
    }

    file_put_contents("{$root}/renewal/{$name}.conf", implode("\n", [
        'version = 5.0.0',
        "archive_dir = /etc/letsencrypt/archive/{$name}",
        "cert = /etc/letsencrypt/live/{$name}/cert.pem",
        "privkey = /etc/letsencrypt/live/{$name}/privkey.pem",
        "chain = /etc/letsencrypt/live/{$name}/chain.pem",
        "fullchain = /etc/letsencrypt/live/{$name}/fullchain.pem",
        '',
        '[renewalparams]',
        'authenticator = webroot',
        'webroot_path = /var/www/html,',
        '',
    ]));

    touch($host['state'].'/units-exist');
    touch($host['state'].'/certbot.timer.enabled');
}

/**
 * Run the installed deploy hook on HOST as Certbot runs it after renewing the
 * lineage whose live directory is RENEWED: RENEWED_LINEAGE in an environment
 * of its own. With ARGUMENTS, one of its read-only modes instead.
 *
 * @return array{0: int, 1: string}
 */
function mailInboundDeployHook(array $host, ?string $renewed = null, array $arguments = []): array
{
    $hook = $host['fs'].'/etc/letsencrypt/renewal-hooks/deploy/rateguru-mail-inbound-tls';
    $env = ['PATH' => getenv('PATH') ?: '/usr/bin:/bin', 'RENEWED_LINEAGE' => $renewed ?? $host['fs'].'/etc/letsencrypt/live/mx1.tits.guru', 'RENEWED_DOMAINS' => 'mx1.tits.guru'];
    $process = proc_open(['bash', $hook, ...$arguments], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $host['scratch'], $env);
    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    return [proc_close($process), $output];
}

/**
 * Certbot renews mx1.tits.guru on HOST: VERSION of the pair (as
 * mailInboundCertbotLineage), then the deploy hook.
 *
 * @return array{0: int, 1: string}
 */
function mailInboundCertbotRenewal(array $host, int $version, array $card = [], ?string $key = null): array
{
    mailInboundCertbotLineage($host, $version, $card, $key);

    return mailInboundDeployHook($host);
}

/** Where install-mail-inbound-tls installs Certbot's deploy hook, and the pair it installs. */
const MAIL_TLS_HOOK = '/etc/letsencrypt/renewal-hooks/deploy/rateguru-mail-inbound-tls';
const MAIL_TLS_CERT = '/etc/rateguru-mail-inbound/tls/fullchain.pem';
const MAIL_TLS_KEY = '/etc/rateguru-mail-inbound/tls/privkey.pem';

/** install-mail-inbound-tls --MODE --target tits-guru on HOST. @return array{0: int, 1: string} */
function mailInboundTlsRun(array $host, string $mode, array $env = []): array
{
    return mailInboundHostRun($host, 'install-mail-inbound-tls', ["--{$mode}", '--target', 'tits-guru'], $env);
}

/** The archived file of VERSION of the lineage's PART, as Certbot keeps it. */
function mailInboundTlsArchived(array $host, string $part, int $version): string
{
    return (string) file_get_contents($host['fs']."/etc/letsencrypt/archive/mx1.tits.guru/{$part}{$version}.pem");
}

/** What identifies an installed file on disk, without reading it: rewritten, it changes. */
function mailInboundTlsIdentity(array $host, string $path): string
{
    clearstatcache();
    $file = $host['fs'].$path;

    return is_link($file) ? 'link' : (file_exists($file) ? fileinode($file).':'.filemtime($file).':'.substr(sprintf('%o', fileperms($file)), -4) : 'absent');
}

/** PATH's permission bits on HOST, as four octal digits. */
function mailInboundTlsMode(array $host, string $path): string
{
    clearstatcache();

    return substr(sprintf('%o', fileperms($host['fs'].$path)), -4);
}

/** Every request made of systemd that could change anything: the mutations log's systemctl lines. */
function mailInboundTlsSystemdRequests(array $host): array
{
    return array_values(array_filter(
        preg_split('/\R/', mailInboundLog($host, 'mutations.log')),
        static fn (string $line): bool => str_starts_with($line, 'systemctl '),
    ));
}

/** Empty HOST's logs, so a test sees what one run alone asked for. */
function mailInboundTlsResetLogs(array $host): void
{
    foreach (['mutations.log', 'reads.log'] as $name) {
        file_put_contents($host['log'].'/'.$name, '');
    }
}

/** The installed pair is exactly VERSION of the lineage: the same bytes, regular files, 0644 and 0600. */
function mailInboundTlsExpectInstalled(array $host, int $version): void
{
    foreach ([MAIL_TLS_CERT => ['fullchain', '0644'], MAIL_TLS_KEY => ['privkey', '0600']] as $path => [$part, $mode]) {
        expect(is_link($host['fs'].$path))->toBeFalse("{$path} is a link");
        expect(is_file($host['fs'].$path))->toBeTrue("{$path} is not a regular file");
        expect(mailInboundFile($host, $path))->toBe(mailInboundTlsArchived($host, $part, $version), "{$path} is not version {$version} of the lineage");
        expect(mailInboundTlsMode($host, $path))->toBe($mode, "{$path} has the wrong mode");
    }
}

/** The one staging directory — the journal — the deploy hook left beside the installed pair. */
function mailInboundTlsJournal(array $host): string
{
    $journals = glob($host['fs'].'/etc/rateguru-mail-inbound/.tls-incoming.*', GLOB_NOSORT) ?: [];
    expect($journals)->toHaveCount(1);

    return $journals[0];
}

/** No staging directory of the deploy hook's is left beside the installed pair. */
function mailInboundTlsNoStaging(array $host): void
{
    expect(glob($host['fs'].'/etc/rateguru-mail-inbound/.tls-incoming.*', GLOB_NOSORT) ?: [])->toBe([]);
}

/**
 * Put MESSAGES in the simulated host's shared queue, each with the envelope
 * Postfix records for it: ['id', 'queue' (deferred), 'age' (seconds since it
 * was accepted, 0), 'to' (support@tits.guru), 'reason' (a delay reason, none),
 * 'via' (inbound)]. VIA is the listener that accepted it, as Postfix records it
 * in the envelope: 'inbound' — 127.0.0.1:2580; 'public' — the public address,
 * port 25; 'submission' — 127.0.0.1:2526, with that listener's content filter;
 * 'local' — no listener at all, as for mail Postfix makes itself.
 *
 * @param  list<array<string, mixed>>  $messages
 */
function mailInboundQueued(array $host, array $messages): void
{
    @mkdir($host['state'].'/envelopes', 0o755, true);

    foreach ($messages as $message) {
        $id = $message['id'];
        $to = $message['to'] ?? 'support@tits.guru';
        $recipient = ['address' => $to] + (isset($message['reason']) ? ['delay_reason' => $message['reason']] : []);

        file_put_contents($host['state'].'/queue', json_encode([
            'queue_name' => $message['queue'] ?? 'deferred',
            'queue_id' => $id,
            'arrival_time' => time() - ($message['age'] ?? 0),
            'message_size' => 512,
            'forced_expire' => false,
            'sender' => 'someone@sender.example',
            'recipients' => [$recipient],
        ])."\n", FILE_APPEND);

        $listener = match ($message['via'] ?? 'inbound') {
            'inbound' => ['named_attribute: server_address=127.0.0.1', 'named_attribute: server_port=2580'],
            'public' => ['named_attribute: server_address=1.2.3.4', 'named_attribute: server_port=25'],
            'submission' => ['content_filter: rateguru-outbound-tits-guru:', 'named_attribute: server_address=127.0.0.1', 'named_attribute: server_port=2526'],
            'local' => [],
        };

        file_put_contents($host['state'].'/envelopes/'.$id, implode("\n", [
            '*** ENVELOPE RECORDS '.($message['queue'] ?? 'deferred').'/'.$id.' ***',
            'message_size:             512             184               1               0             512               0',
            'named_attribute: log_ident='.$id,
            'named_attribute: rewrite_context=remote',
            'sender: someone@sender.example',
            ...$listener,
            'original_recipient: '.$to,
            'recipient: '.$to,
            '*** HEADER EXTRACTED '.$id.' ***',
        ])."\n");
    }
}

/**
 * A simulated host for inbound mail: the real gateway installed from a
 * trusted bundle, and the inbound state INSTALLED reached by the real
 * transitions.
 *
 * Options:
 *   installed  'absent' (default) | 'disabled' | 'enabled'
 *   inbound    an inbound contract for the bundle instead of the committed one
 *   store      false: no store is created, even for an installed state
 *   tls        false: no certificate is installed (default: one, valid unless a toggle says otherwise)
 *   address    the host's public IPv4 address (default 1.2.3.4)
 *   free       free bytes on the host file systems (default 100 GiB)
 *   ufw        'active' | 'inactive' (default) | 'absent'
 *   ufwRules   ufw's own rules besides RateGuru's
 *   filter     the packet filter's listing (nft, iptables-save): default nothing drops
 *
 * Built once per worker for each set of options and copied for every test.
 *
 * @return array{scratch: string, fs: string, state: string, log: string, bundle: string, toggles: string, env: array<string, string>}
 */
function mailInboundHost(array $options = []): array
{
    return scratchHostFromTemplate('mail-inbound', $options, fn (): array => mailInboundHostBuilt($options));
}

function mailInboundHostBuilt(array $options): array
{
    $gateway = mailGatewayHost(['policy' => null, 'outbound' => null]);
    $scratch = $gateway['scratch'];
    $fs = $gateway['fs'];
    $state = $scratch.'/state';

    foreach (['/run', '/tmp'] as $sub) {
        @mkdir($scratch.$sub, 0o755, true);
    }
    touch($scratch.'/run/host-infrastructure.lock');

    $bundle = mailInboundBundle($scratch.'/bundle', mailInboundDocuments($options['inbound'] ?? null));

    foreach (mailInboundStubs() as $name => $body) {
        if ($name === 'ufw' && ($options['ufw'] ?? 'inactive') === 'absent') {
            continue;
        }
        file_put_contents($scratch.'/bin/'.$name, $body."\n");
        chmod($scratch.'/bin/'.$name, 0o755);
    }

    file_put_contents($state.'/address', ($options['address'] ?? '1.2.3.4')."\n");
    file_put_contents($state.'/free', (string) ($options['free'] ?? 107374182400));
    file_put_contents($state.'/filter', $options['filter'] ?? '');
    file_put_contents($state.'/ufw', $options['ufw'] ?? 'inactive');
    file_put_contents($state.'/ufw-rules', $options['ufwRules'] ?? '');
    file_put_contents($state.'/queue', '');
    file_put_contents($state.'/mountinfo', '');
    // The host's other accounts, each with a key of its own.
    file_put_contents($state.'/passwd', "root:x:0:0:root:/root:/bin/bash\ndeploy-rateguru-staging:x:1001:1001::/home/deploy-rateguru-staging:/bin/bash\n");
    file_put_contents($state.'/shadow', "root:*:20000:0:99999:7:::\n");
    @mkdir($fs.'/root/.ssh', 0o700, true);
    file_put_contents($fs.'/root/.ssh/authorized_keys', MAIL_MONITOR_BOOTSTRAP_KEY." bootstrap\n");
    @mkdir($fs.'/var/spool/postfix', 0o755, true);

    // The host's one Postfix runs in its own unit: the ss stub names it as
    // the holder of every listener its master.cf declares.
    @mkdir($fs.'/proc/4000', 0o755, true);
    file_put_contents($fs.'/proc/4000/cgroup', "0::/system.slice/system-postfix.slice/postfix@-.service\n");

    if ($options['tls'] ?? true) {
        @mkdir($fs.'/etc/rateguru-mail-inbound/tls', 0o755, true);
        file_put_contents($fs.'/etc/rateguru-mail-inbound/tls/fullchain.pem', "-----BEGIN CERTIFICATE-----\nnot a real certificate\n-----END CERTIFICATE-----\n");
        file_put_contents($fs.'/etc/rateguru-mail-inbound/tls/privkey.pem', "-----BEGIN PRIVATE KEY-----\nnot a real key\n-----END PRIVATE KEY-----\n");
        chmod($fs.'/etc/rateguru-mail-inbound/tls/privkey.pem', 0o600);
    }

    $me = trim((string) shell_exec('id -un'));
    $group = trim((string) shell_exec('id -gn'));

    $env = [
        ...$gateway['env'],
        'TMPDIR' => $scratch.'/tmp',
        'RATEGURU_MAILGW_GETENT_BIN' => $scratch.'/bin/getent',
        'RATEGURU_MAILINBOUND_EUID' => '0',
        'RATEGURU_MAILINBOUND_FS_ROOT' => $fs,
        'RATEGURU_MAILINBOUND_FILE_OWNER' => $me,
        'RATEGURU_MAILINBOUND_FILE_GROUP' => $group,
        'RATEGURU_MAILINBOUND_STORE_OWNER' => $me,
        'RATEGURU_MAILINBOUND_STORE_GROUP' => $group,
        'RATEGURU_MAILINBOUND_TLS_TRUST_STORE' => $scratch.'/trust.pem',
        'RATEGURU_MAILINBOUNDACTIVATE_EUID' => '0',
        'RATEGURU_MAILINBOUNDACTIVATE_FS_ROOT' => $fs,
        'RATEGURU_MAILINBOUNDACTIVATE_RUN_ROOT' => $scratch.'/run',
        'RATEGURU_MAILINBOUNDACTIVATE_PROBE_WAIT' => '2',
    ];

    foreach (['SYSTEMCTL' => 'systemctl', 'GETENT' => 'getent', 'USERADD' => 'useradd', 'FALLOCATE' => 'fallocate', 'MKFS' => 'mkfs.ext4', 'FINDMNT' => 'findmnt', 'DF' => 'df', 'OPENSSL' => 'openssl', 'SYSCTL' => 'sysctl'] as $tool => $name) {
        $env["RATEGURU_MAILINBOUND_{$tool}_BIN"] = $scratch.'/bin/'.$name;
    }

    foreach (['SS' => 'ss', 'IP' => 'ip', 'UFW' => 'ufw', 'NFT' => 'nft', 'IPTABLES_SAVE' => 'iptables-save', 'IPTABLES_LEGACY_SAVE' => 'iptables-legacy-save', 'POSTQUEUE' => 'postqueue', 'POSTCAT' => 'postcat', 'POSTCONF' => 'postconf', 'DF' => 'df'] as $tool => $name) {
        $env["RATEGURU_MAILINBOUNDACTIVATE_{$tool}_BIN"] = $scratch.'/bin/'.$name;
    }
    $env['RATEGURU_MAILINBOUNDACTIVATE_MOUNTINFO'] = $state.'/mountinfo';

    // The TLS installer, and what the deploy hook it renders runs: the hook
    // finds every other program on the PATH this suite runs with.
    $env += [
        'RATEGURU_MAILINBOUNDTLS_EUID' => '0',
        'RATEGURU_MAILINBOUNDTLS_FS_ROOT' => $fs,
        'RATEGURU_MAILINBOUNDTLS_FILE_OWNER' => $me,
        'RATEGURU_MAILINBOUNDTLS_FILE_GROUP' => $group,
        'RATEGURU_MAILINBOUNDTLS_TRUST_STORE' => $scratch.'/trust.pem',
        'RATEGURU_MAILINBOUNDTLS_HOOK_PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    foreach (['CERTBOT' => 'certbot', 'OPENSSL' => 'openssl', 'SYSTEMCTL' => 'systemctl', 'INSTALL' => 'tls-install', 'MV' => 'tls-mv'] as $tool => $name) {
        $env["RATEGURU_MAILINBOUNDTLS_{$tool}_BIN"] = $scratch.'/bin/'.$name;
    }

    // The monitor's installer, and what the monitor it renders runs.
    $env += [
        'RATEGURU_MAILMONITOR_EUID' => '0',
        'RATEGURU_MAILMONITOR_FS_ROOT' => $fs,
        'RATEGURU_MAILMONITOR_FILE_OWNER' => $me,
        'RATEGURU_MAILMONITOR_FILE_GROUP' => $group,
        'RATEGURU_MAILMONITOR_MOUNTINFO' => $state.'/mountinfo',
    ];
    foreach (['GETENT' => 'getent', 'USERADD' => 'useradd', 'VISUDO' => 'visudo', 'POSTQUEUE' => 'postqueue', 'POSTCAT' => 'postcat', 'POSTCONF' => 'postconf', 'DF' => 'df'] as $tool => $name) {
        $env["RATEGURU_MAILMONITOR_{$tool}_BIN"] = $scratch.'/bin/'.$name;
    }

    $host = ['scratch' => $scratch, 'fs' => $fs, 'state' => $state, 'log' => $scratch.'/log', 'bundle' => $bundle, 'toggles' => $scratch.'/toggles', 'env' => $env];

    // The gateway, installed by its own installer from the bundle.
    [$status, $output] = mailInboundHostRun($host, 'install-mail-gateway', ['--apply']);
    expect($status)->toBe(0, "the simulated host could not be given its gateway:\n{$output}");

    $installed = $options['installed'] ?? 'absent';
    if ($installed !== 'absent') {
        if ($options['store'] ?? true) {
            [$status, $output] = mailInboundHostRun($host, 'install-mail-inbound', ['--apply']);
            expect($status)->toBe(0, "the simulated host could not be given its store:\n{$output}");
        }
        mailInboundTransition($host, 'install');
        if ($installed === 'enabled') {
            mailInboundTransition($host, 'enable', $options['address'] ?? '1.2.3.4');
            file_put_contents($state.'/ufw-rules', ($options['address'] ?? '1.2.3.4')." 25/tcp                    ALLOW       Anywhere                   # rateguru-mail-inbound\n", FILE_APPEND);
        }
    }

    foreach (['mutations.log', 'reads.log'] as $name) {
        file_put_contents($host['log'].'/'.$name, '');
    }

    return $host;
}

/**
 * Run PROGRAM, a file of the simulated host, with bash, as the host would.
 *
 * @return array{0: int, 1: string}
 */
function mailInboundHostRunProgram(array $host, string $program, array $arguments = []): array
{
    $process = proc_open(['bash', $program, ...$arguments], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $host['scratch'], $host['env']);
    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    return [proc_close($process), $output];
}

/**
 * Run one of the bundle's scripts against the simulated host.
 *
 * @return array{0: int, 1: string}
 */
function mailInboundHostRun(array $host, string $script, array $arguments, array $env = []): array
{
    $process = proc_open(
        ['bash', "{$host['bundle']}/infrastructure/scripts/{$script}", ...$arguments],
        [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
        $host['scratch'],
        [...$host['env'], ...$env],
    );

    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    return [proc_close($process), $output];
}

function mailInboundCleanup(array $host): void
{
    removeScratchDir($host['scratch']);
}

/** The gateway's apply on HOST. @return array{0: int, 1: string} */
function mailGatewayInboundApply(array $host): array
{
    return mailInboundHostRun($host, 'install-mail-gateway', ['--apply']);
}

/**
 * The one-use authorization activate-mail-inbound writes for DIRECTION
 * (install | enable | disable), from the state the host records, with CHANGES
 * applied to it.
 */
function mailInboundAuthorize(array $host, string $direction, ?string $address = null, array $changes = [], ?int $mode = 0o600): string
{
    [$from, $to] = ['install' => ['absent', 'disabled'], 'enable' => ['disabled', 'enabled'], 'disable' => ['enabled', 'disabled']][$direction] ?? ['disabled', 'enabled'];
    $recorded = mailInboundApplied($host);
    $now = time();

    $authorization = withDotPaths([
        'kind' => 'rateguru-mail-gateway-inbound-transition-authorization',
        'schema_version' => 1,
        'direction' => $direction,
        'from' => ['public_smtp' => $from, 'address' => $direction === 'disable' ? ($recorded['address'] ?? null) : null],
        'to' => ['public_smtp' => $to, 'address' => $direction === 'enable' ? $address : null],
        'nonce' => bin2hex(random_bytes(16)),
        'created_at' => $now,
        'expires_at' => $now + 900,
    ], $changes);

    $path = $host['fs'].'/var/lib/rateguru-mail-gateway/inbound-transition-authorization.json';
    file_put_contents($path, json_encode($authorization));
    if ($mode !== null) {
        chmod($path, $mode);
    }

    return $path;
}

/** DIRECTION made by the real gateway with its authorization; it must succeed. */
function mailInboundTransition(array $host, string $direction, ?string $address = null): string
{
    mailInboundAuthorize($host, $direction, $address);
    [$status, $output] = mailInboundHostRun($host, 'install-mail-gateway', ['--apply']);
    expect($status)->toBe(0, "the {$direction} transition failed:\n{$output}");

    return $output;
}

/** The gateway's recorded inbound state, decoded, or null. */
function mailInboundApplied(array $host): ?array
{
    $path = $host['fs'].'/var/lib/rateguru-mail-gateway/applied-inbound.json';

    return is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
}

function mailInboundLog(array $host, string $name): string
{
    $path = $host['log'].'/'.$name;

    return is_file($path) ? (string) file_get_contents($path) : '';
}

function mailInboundFile(array $host, string $path): string
{
    return (string) @file_get_contents($host['fs'].$path);
}

/** @return array<string, string> */
function mailInboundMainParameters(string $main): array
{
    $parameters = [];

    foreach (preg_split('/\R/', $main) as $line) {
        if (preg_match('/^([a-z_]+) = ?(.*)$/', $line, $match)) {
            $parameters[$match[1]] = $match[2];
        }
    }

    return $parameters;
}

/**
 * Every master.cf service: its fields and its -o overrides.
 *
 * @return array<string, array{type: string, maxproc: string, command: string, options: array<string, string>}>
 */
function mailInboundServices(string $master): array
{
    $services = [];
    $current = null;

    foreach (preg_split('/\R/', $master) as $line) {
        if (preg_match('/^([^#\s]\S*)\s+(\S+)\s+\S+\s+\S+\s+\S+\s+\S+\s+(\S+)\s+(\S+)/', $line, $match)) {
            $current = "{$match[1]}/{$match[2]}";
            $services[$current] = ['type' => $match[2], 'maxproc' => $match[3], 'command' => $match[4], 'options' => [], 'args' => ''];
        } elseif ($current !== null && preg_match('/^\s+-o\s+([a-z_]+)=(.*)$/', $line, $match)) {
            $services[$current]['options'][$match[1]] = $match[2];
        } elseif ($current !== null && preg_match('/^\s+(\S.*)$/', $line, $match)) {
            // A command's own arguments, continued: spawn(8)'s user= and argv=.
            $services[$current]['args'] = trim($services[$current]['args'].' '.$match[1]);
        } elseif (! preg_match('/^\s/', $line)) {
            $current = null;
        }
    }

    return $services;
}

/**
 * The fake SMTP listener every probe of the activation talks to: it answers
 * from the configuration the REAL gateway rendered — the inbound loopback
 * listener's overrides, the rewrite service's origin, main.cf's domains and the
 * recipient table — and stores what it accepts into the store, unless a
 * toggle says otherwise.
 */
function mailInboundFakeListenerSource(): string
{
    return <<<'PHP'
        <?php
        [$fs, $toggles] = [$argv[1], $argv[2]];
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($server === false) { fwrite(STDERR, $error); exit(1); }
        echo parse_url('tcp://'.stream_socket_get_name($server, false), PHP_URL_PORT), "\n";
        fflush(STDOUT);
        stream_set_blocking(STDIN, false);
        $on = static fn (string $name): bool => is_file("{$toggles}/{$name}");

        while (true) {
            $read = [$server, STDIN]; $write = null; $except = null;
            if (@stream_select($read, $write, $except, 1) === false) { continue; }
            if (in_array(STDIN, $read, true)) { fread(STDIN, 8192); if (feof(STDIN)) { break; } }
            if (! in_array($server, $read, true)) { continue; }

            $client = @stream_socket_accept($server, 5);
            if ($client === false) { continue; }
            $say = static function (string $line) use ($client): void { fwrite($client, $line."\r\n"); };

            // What the gateway rendered.
            $main = [];
            foreach (preg_split('/\R/', (string) @file_get_contents("{$fs}/etc/postfix/main.cf")) as $line) {
                if (preg_match('/^([a-z_]+) = ?(.*)$/', $line, $m)) { $main[$m[1]] = $m[2]; }
            }
            $services = []; $current = null;
            foreach (preg_split('/\R/', (string) @file_get_contents("{$fs}/etc/postfix/master.cf")) as $line) {
                if (preg_match('/^([^#\s]\S*)\s+(\S+)\s/', $line, $m)) { $current = $m[1]; $services[$current] = []; }
                elseif ($current !== null && preg_match('/^\s+-o\s+([a-z_]+)=(.*)$/', $line, $m)) { $services[$current][$m[1]] = $m[2]; }
            }
            $inbound = [];
            foreach ($services as $name => $options) {
                if (str_starts_with($name, '127.0.0.1:') && isset($options['rewrite_service_name'])) { $inbound = $options; }
            }
            $public = null;
            foreach ($services as $name => $options) {
                if (str_ends_with($name, ':25')) { $public = $options; }
            }
            $origin = $services['rateguru-inbound-rewrite']['myorigin'] ?? 'unqualified.invalid';
            $table = [];
            foreach (preg_split('/\R/', (string) @file_get_contents("{$fs}/etc/postfix/rateguru-inbound-recipients.regexp")) as $line) {
                if (preg_match('#^/(.*)/ (\S+)$#', $line, $m)) { $table[] = [$m[1], $m[2]]; }
            }
            $domains = array_filter(array_map('trim', explode(',', $main['virtual_mailbox_domains'] ?? '')));
            $limit = (int) ($inbound['smtpd_recipient_limit'] ?? 1000);

            $say('220 '.($inbound['myhostname'] ?? ($main['myhostname'] ?? 'receiver')).' ESMTP');
            $recipients = [];
            // As smtpd_hard_error_limit does: past this many refused recipients
            // in one session, the session ends. Off unless a toggle sets it.
            $errors = 0;
            $hardErrorLimit = is_file("{$toggles}/hard-error-limit") ? (int) file_get_contents("{$toggles}/hard-error-limit") : PHP_INT_MAX;
            while (($line = fgets($client)) !== false) {
                $line = rtrim($line, "\r\n");
                $verb = strtoupper(substr($line, 0, 4));
                if ($verb === 'EHLO') {
                    $say('250-'.($inbound['myhostname'] ?? 'receiver'));
                    if (! $on('no-size') && isset($inbound['message_size_limit'])) { $say('250-SIZE '.$inbound['message_size_limit']); }
                    if (($public['smtpd_tls_security_level'] ?? '') === 'may' && ! $on('no-starttls')) { $say('250-STARTTLS'); }
                    if ($on('offer-auth')) { $say('250-AUTH PLAIN'); }
                    if ($on('offer-etrn')) { $say('250-ETRN'); }
                    $say('250 8BITMIME');
                } elseif ($verb === 'MAIL') {
                    $recipients = [];
                    // The activation asks every submission listener for its own
                    // sender, as rateguru-inbound-proof@ that sender's domain.
                    $outbound = str_contains($line, 'rateguru-inbound-proof@');
                    $say(($outbound && $on('outbound-refused')) || $on('mail-refused') ? '451 4.3.0 Error: simulated' : '250 2.1.0 Ok');
                } elseif ($verb === 'RCPT') {
                    preg_match('/<([^>]*)>/', $line, $m);
                    $rcpt = strtolower($m[1] ?? '');
                    if (! str_contains($rcpt, '@')) { $rcpt .= '@'.$origin; }
                    if (count($recipients) >= $limit) { $say('452 4.5.3 Error: too many recipients'); continue; }
                    $mailbox = null;
                    foreach ($table as [$pattern, $box]) {
                        if (preg_match('/'.$pattern.'/i', $rcpt)) { $mailbox = $box; break; }
                    }
                    $domain = substr($rcpt, strpos($rcpt, '@') + 1);
                    if ($mailbox !== null || $on('accept-all')) {
                        $recipients[] = [$rcpt, $mailbox ?? 'targets/unknown/'];
                        $say('250 2.1.5 Ok');
                    } elseif (++$errors > $hardErrorLimit) {
                        $say('421 4.7.0 Error: too many errors');
                        break;
                    } elseif (! in_array($domain, $domains, true)) {
                        $say("554 5.7.1 <{$rcpt}>: Relay access denied");
                    } else {
                        $say("550 5.1.1 <{$rcpt}>: Recipient address rejected: User unknown in virtual mailbox table");
                    }
                } elseif ($verb === 'RSET') {
                    $recipients = [];
                    $say('250 2.0.0 Ok');
                } elseif ($verb === 'DATA') {
                    if ($recipients === []) { $say('554 5.5.1 Error: no valid recipients'); continue; }
                    $say('354 End data with <CR><LF>.<CR><LF>');
                    $message = '';
                    while (($data = fgets($client)) !== false) {
                        if (rtrim($data, "\r\n") === '.') { break; }
                        $message .= $data;
                    }
                    $id = strtoupper(bin2hex(random_bytes(5)));
                    if (! $on('no-store')) {
                        foreach ($recipients as [$rcpt, $box]) {
                            $dir = "{$fs}/var/lib/rateguru-mail-inbound/store/{$box}new";
                            @mkdir($dir, 0o700, true);
                            file_put_contents("{$dir}/".microtime(true).".{$id}.fake", "Delivered-To: {$rcpt}\n".str_replace("\r\n", "\n", $message));
                        }
                    }
                    $say("250 2.0.0 Ok: queued as {$id}");
                } elseif ($verb === 'QUIT') { $say('221 2.0.0 Bye'); break; }
                else { $say('502 5.5.2 Error'); }
            }
            fclose($client);
        }
        PHP;
}

/** Start the fake listener for HOST, and point every probe of the activation at it. */
function mailInboundStartFakeListener(array &$host): array
{
    file_put_contents($host['scratch'].'/fake-listener.php', mailInboundFakeListenerSource());

    $server = proc_open([PHP_BINARY, $host['scratch'].'/fake-listener.php', $host['fs'], $host['toggles']], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    expect($server)->not->toBeFalse('could not start the fake listener');
    $port = (int) trim((string) fgets($pipes[1]));
    expect($port)->toBeGreaterThan(0);

    $host['env']['RATEGURU_MAILINBOUNDACTIVATE_PROBE_PORT'] = (string) $port;

    return ['process' => $server, 'pipes' => $pipes, 'port' => $port];
}

function mailInboundStopFakeListener(array $listener): void
{
    fclose($listener['pipes'][0]);
    foreach ([1, 2] as $i) {
        if (is_resource($listener['pipes'][$i])) {
            fclose($listener['pipes'][$i]);
        }
    }
    proc_terminate($listener['process']);
    proc_close($listener['process']);
}

/** The machine-readable result line an activation printed, or null. */
function mailInboundResult(string $output): ?array
{
    preg_match_all('/^RATEGURU_MAIL_INBOUND_ACTIVATION_RESULT=(.*)$/m', $output, $matches);

    return count($matches[1]) === 1 ? json_decode($matches[1][0], true) : null;
}

/**
 * A host for the activation, and the fake listener its probes talk to. Stop
 * with mailInboundActivationCleanup().
 *
 * @return array{host: array, listener: array}
 */
function mailInboundActivationHost(array $options = []): array
{
    $toggles = $options['toggles'] ?? [];
    unset($options['toggles']);

    $host = mailInboundHost($options);
    $listener = mailInboundStartFakeListener($host);

    foreach ($toggles as $toggle) {
        touch($host['toggles'].'/'.$toggle);
    }

    return ['host' => $host, 'listener' => $listener];
}

function mailInboundActivationCleanup(array $setup): void
{
    mailInboundStopFakeListener($setup['listener']);
    mailInboundCleanup($setup['host']);
}

/** @return array{0: int, 1: string, 2: ?array} */
function mailInboundActivationRun(array $setup, string $mode, string $target = 'tits-guru', array $env = []): array
{
    [$status, $output] = mailInboundHostRun($setup['host'], 'activate-mail-inbound', ["--{$mode}", '--target', $target], $env);

    return [$status, $output, mailInboundResult($output)];
}

/** An activated host, proved. */
function mailInboundActivated(array $setup): void
{
    [$status, $output, $result] = mailInboundActivationRun($setup, 'apply');
    expect($status)->toBe(0, $output);
    expect($result)->toMatchArray(['status' => 'pass', 'state' => 'enabled-verified', 'public_smtp' => 'enabled']);
}

/** No listener on TCP 25 is rendered on the simulated host. */
function mailInboundPort25Closed(array $setup): bool
{
    return preg_match('/^\S+:25\s+inet\s/m', mailInboundFile($setup['host'], '/etc/postfix/master.cf')) === 0;
}

/**
 * The outbound part of the rendered configuration — everything but the
 * inbound settings and comments, and the gateway's recorded policy — so a
 * test proves it did not change.
 */
function mailInboundOutboundConfiguration(array $host): string
{
    $main = array_filter(preg_split('/\R/', mailInboundFile($host, '/etc/postfix/main.cf')), static fn (string $line): bool => $line !== '' && ! str_starts_with($line, '#') && ! preg_match('/^virtual_/', $line));
    $master = [];
    $inbound = false;
    foreach (preg_split('/\R/', mailInboundFile($host, '/etc/postfix/master.cf')) as $line) {
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        if (! str_starts_with($line, ' ')) {
            $name = strtok($line, " \t");
            $inbound = str_starts_with($name, '127.0.0.1:2580') || str_ends_with($name, ':25') || str_starts_with($name, 'rateguru-inbound-') || $name === 'virtual';
        }
        if (! $inbound) {
            $master[] = $line;
        }
    }

    return implode("\n", [...$main, '--- master.cf', ...$master, mailInboundFile($host, '/var/lib/rateguru-mail-gateway/applied-plan.json'), mailInboundFile($host, '/var/lib/rateguru-mail-gateway/applied-outbound.json')]);
}

/**
 * The keys a template declares, in FILE ORDER.
 *
 * Section comments and the blank lines between them are layout, not content,
 * so they are dropped — a template may be grouped and annotated freely. What
 * survives is the ordered list of variables, which is the thing a reviewer
 * actually has to read.
 */
function environmentTemplateKeys(string $path): array
{
    return collect(preg_split('/\R/', File::get(base_path($path))))
        ->map(fn (string $line): string => ltrim($line))
        ->reject(fn (string $line): bool => $line === '' || str_starts_with($line, '#'))
        ->filter(fn (string $line): bool => str_contains($line, '='))
        ->map(fn (string $line): string => rtrim((string) strstr($line, '=', true)))
        ->values()
        ->all();
}

/**
 * A runtime .env that satisfies the environment contract: every key the
 * committed template declares, with the given values substituted in.
 *
 * Built FROM the template rather than from a list kept here, which is the whole
 * point — deploy and configure refuse when a key the template declares is
 * absent from the runtime file, so a fixture carrying its own hand-written key
 * list would start failing the moment a key is added and would teach whoever
 * fixed it to copy the list again. There is one list of keys and it is the
 * template.
 *
 * @param  array<string, string>  $values  keys to give a concrete value
 */
function contractSatisfyingEnvironment(array $values = [], string $template = 'staging'): string
{
    $path = base_path("infrastructure/templates/environment/{$template}.env.example");

    $lines = [];

    foreach (preg_split('/\R/', (string) file_get_contents($path)) as $line) {
        $trimmed = ltrim($line);

        if ($trimmed === '' || str_starts_with($trimmed, '#') || ! str_contains($trimmed, '=')) {
            continue;
        }

        $key = rtrim(strstr($trimmed, '=', true) ?: '');

        $lines[] = $key.'='.($values[$key] ?? substr(strstr($trimmed, '=') ?: '=', 1));
    }

    return implode("\n", $lines)."\n";
}

/**
 * The scratch target tree a live restore acts on: an immutable release under
 * releases/, a current symlink, shared/.env, the shared storage layout deploy
 * itself creates, and the lock/deployment directories.
 */
function targetTreeFixture(string $scratch, array $options = []): string
{
    $root = $scratch.'/target';
    $release = $options['release'] ?? FIXTURE_RELEASE;
    $sourceSha = $options['source_sha'] ?? FIXTURE_SOURCE_SHA;

    mkdir($root.'/releases/'.$release, 0o755, true);
    mkdir($root.'/shared/storage/app/public', 0o755, true);
    mkdir($root.'/shared/storage/framework', 0o755, true);
    mkdir($root.'/locks', 0o755, true);
    mkdir($root.'/deployments', 0o755, true);
    mkdir($root.'/incoming', 0o755, true);

    file_put_contents(
        $root.'/releases/'.$release.'/release.json',
        json_encode(['project' => 'rateguru', 'release' => $release, 'source_sha' => $sourceSha], JSON_PRETTY_PRINT),
    );
    file_put_contents($root.'/releases/'.$release.'/artisan', "<?php\n");

    if (($options['current'] ?? true) === true) {
        symlink($root.'/releases/'.$release, $root.'/current');
    }

    file_put_contents($root.'/shared/.env', contractSatisfyingEnvironment([
        'APP_ENV' => 'staging',
        'DB_CONNECTION' => 'pgsql',
        'DB_HOST' => '127.0.0.1',
        'DB_PORT' => '5432',
        'DB_DATABASE' => $options['database'] ?? 'parity_db',
        'DB_USERNAME' => $options['role'] ?? 'parity_app',
        'DB_PASSWORD' => 's3cr3t-not-logged',
    ]));

    file_put_contents($root.'/shared/storage/app/live-marker.txt', "live\n");
    file_put_contents($root.'/shared/storage/app/public/live-public.txt', "live public\n");

    return $root;
}

/**
 * The host-scope logical names the committed vhosts derive for a target whose
 * site is the staging one — the vocabulary a schema 3 backup's recovery
 * material is written in, in the order install-target-prerequisites lists it.
 *
 * @return list<string>
 */
/**
 * Runs a bash body with `common` sourced, the way every operational script
 * has it: the deployment.conf template and the committed registry stand in
 * for the installed ones, and test overrides are enabled. `fail` exits the
 * shell it runs in, so a refusal is observed from a subshell: `( fn ) || …`.
 *
 * @return array{0: int, 1: string}
 */
function commonFunctionHarness(string $scratch, string $body, array $env = []): array
{
    $harness = $scratch.'/common-harness-'.uniqid('', true).'.sh';
    file_put_contents($harness, "set -Eeuo pipefail\nsource ".escapeshellarg(base_path('infrastructure/scripts/common'))."\n".$body."\n");

    $descriptors = [1 => ['pipe', 'w'], 2 => ['redirect', 1]];
    $process = proc_open(['bash', $harness], $descriptors, $pipes, null, array_merge([
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
        'HOME' => getenv('HOME') ?: '/tmp',
        'RATEGURU_ALLOW_TEST_OVERRIDES' => 'true',
        'RATEGURU_DEPLOYMENT_CONF_FILE' => base_path('infrastructure/templates/deployment.conf.example'),
        'RATEGURU_TARGET_REGISTRY_FILE' => base_path('infrastructure/config/deployment-targets.json'),
        'RATEGURU_TARGETS_CLI' => base_path('infrastructure/scripts/targets'),
    ], $env));

    expect($process)->not->toBeFalse();

    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    return [proc_close($process), $output];
}

function recoveryMaterialNames(): array
{
    return [
        'basic-auth',
        'tls-certificate',
        'tls-private-key',
        'nginx-tls-options',
        'tls-dhparams',
        'mail-tls-certificate',
        'mail-tls-private-key',
    ];
}

/**
 * The default recovery material of a schema 3 fixture: every host-scope
 * logical name, with deliberately unlike-real content that a test can prove
 * never leaks into a log.
 *
 * @return array<string, string>
 */
function recoveryMaterialMembers(): array
{
    $members = [];

    foreach (recoveryMaterialNames() as $name) {
        $members[$name] = "material-{$name}-never-logged\n";
    }

    return $members;
}

/**
 * Builds recovery-material.tar.gz at $path exactly the way backup writes it:
 * named top-level regular files from a fixed directory, no directory entry,
 * no path prefix, no link.
 *
 * @param  array<string, string>  $members  logical name => content
 */
function buildRecoveryMaterialArchive(string $path, array $members): void
{
    $stage = $path.'.material-src';
    mkdir($stage, 0o700, true);

    $names = array_keys($members);
    sort($names);

    foreach ($members as $name => $content) {
        file_put_contents($stage.'/'.$name, $content);
        chmod($stage.'/'.$name, 0o600);
    }

    $quoted = implode(' ', array_map('escapeshellarg', $names));

    exec('tar -C '.escapeshellarg($stage).' -czf '.escapeshellarg($path).' -- '.$quoted.' 2>&1', $out, $exit);
    exec('rm -rf '.escapeshellarg($stage));

    expect($exit)->toBe(0, "could not build the recovery material archive:\n".implode("\n", $out));
}

/**
 * The bytes of a recovery material archive built WRONG on purpose, so a test
 * can prove the archive-as-data rules: 'link' (a symbolic link named $name),
 * 'nested' (sub/$name), 'traversal' (../$name, kept with -P), 'directory'
 * (a directory entry), 'hardlink' ($name plus a hard link to it), 'fifo'
 * (a FIFO named $name), 'duplicate' ($name listed twice), 'empty'.
 */
function recoveryMaterialArchiveBytes(string $shape, string $name = 'basic-auth', array $others = []): string
{
    $stage = sys_get_temp_dir().'/recovery-material-shape-'.uniqid('', true);
    mkdir($stage.'/sub', 0o700, true);
    $archive = $stage.'.tar.gz';
    $quoted = escapeshellarg($name);

    // Plain regular members beside the wrong one, so a judge that checks the
    // vocabulary first still reaches the shape under test.
    $prelude = '';
    $more = '';

    foreach ($others as $other) {
        $prelude .= 'printf x > '.escapeshellarg($stage.'/'.$other).' && ';
        $more .= ' '.escapeshellarg($other);
    }

    $command = $prelude.match ($shape) {
        'link' => 'ln -s /etc/hosts '.escapeshellarg($stage.'/'.$name).' && tar -C '.escapeshellarg($stage).' -czf '.escapeshellarg($archive).' -- '.$quoted.$more,
        'nested' => 'printf x > '.escapeshellarg($stage.'/sub/'.$name).' && tar -C '.escapeshellarg($stage).' -czf '.escapeshellarg($archive).' -- sub/'.$name.$more,
        'traversal' => 'printf x > '.escapeshellarg($stage.'/'.$name).' && tar -P -C '.escapeshellarg($stage.'/sub').' -czf '.escapeshellarg($archive).' -- ../'.$name.str_replace(" '", " '../", $more),
        'directory' => 'printf x > '.escapeshellarg($stage.'/sub/'.$name).' && tar -C '.escapeshellarg($stage).' -czf '.escapeshellarg($archive).' -- sub'.$more,
        'hardlink' => 'printf x > '.escapeshellarg($stage.'/'.$name).' && ln '.escapeshellarg($stage.'/'.$name).' '.escapeshellarg($stage.'/tls-dhparams').' && tar -C '.escapeshellarg($stage).' -czf '.escapeshellarg($archive).' -- '.$quoted.' tls-dhparams'.$more,
        'fifo' => 'mkfifo '.escapeshellarg($stage.'/'.$name).' && tar -C '.escapeshellarg($stage).' -czf '.escapeshellarg($archive).' -- '.$quoted.$more,
        'duplicate' => 'printf x > '.escapeshellarg($stage.'/'.$name).' && tar -C '.escapeshellarg($stage).' -czf '.escapeshellarg($archive).' -- '.$quoted.' '.$quoted.$more,
        'empty' => 'tar -czf '.escapeshellarg($archive).' -T /dev/null',
        default => throw new InvalidArgumentException("unknown archive shape: {$shape}"),
    };

    exec($command.' 2>&1', $out, $exit);
    expect($exit)->toBe(0, "could not build the {$shape} archive:\n".implode("\n", $out));

    $bytes = file_get_contents($archive);
    exec('rm -rf '.escapeshellarg($stage).' '.escapeshellarg($archive));

    return $bytes;
}

/**
 * Writes recovery-material.tar.gz into $dir the way a schema 3 backup fixture
 * carries it, from the same options every fixture builder accepts:
 * `omit_recovery_material` suppresses it, `recovery_material_bytes` wins over
 * `recovery_material` (a logical name => content map), and the default is
 * every host-scope name. Returns whether the archive was written, so the
 * caller checksums it exactly when it exists.
 */
function maybeWriteRecoveryMaterial(string $dir, array $options): bool
{
    if (! empty($options['omit_recovery_material'])) {
        return false;
    }

    if (array_key_exists('recovery_material_bytes', $options)) {
        file_put_contents($dir.'/recovery-material.tar.gz', $options['recovery_material_bytes']);

        return true;
    }

    buildRecoveryMaterialArchive($dir.'/recovery-material.tar.gz', $options['recovery_material'] ?? recoveryMaterialMembers());

    return true;
}

/**
 * Everything the REAL install-target-prerequisites needs to capture, list or
 * judge parity-target's recovery material without a real host: a scratch
 * checkout carrying the parity registry, the committed vhosts under the
 * target's own site name and the mail contracts the recovery scope's DKIM row
 * is decided by (recoveryMaterialMailWorld), and a scratch filesystem root
 * where every host-scope prerequisite is present with the mode the table
 * declares. An active production target's mail goes out signed, so its DKIM
 * key is part of its recovery scope.
 *
 * Used by the backup, restore-test, verify-backup and recovery suites, so the
 * vocabulary those scripts capture in and check against is the shipped
 * installer's own — never a stub's idea of it.
 *
 * @return array<string, string>
 */
function recoveryMaterialPrerequisitesEnv(string $scratch, string $registryPath, string $targetsPath): array
{
    $repoRoot = $scratch.'/prereq-checkout';

    if (! is_dir($repoRoot.'/infrastructure/config/nginx')) {
        mkdir($repoRoot.'/infrastructure/config/nginx', 0o755, true);
        copy(base_path('infrastructure/config/nginx/rateguru-staging'), $repoRoot.'/infrastructure/config/nginx/parity-site');

        foreach (['mailpit-staging', 'mailtrap-local-staging'] as $vhost) {
            copy(base_path('infrastructure/config/nginx/'.$vhost), $repoRoot.'/infrastructure/config/nginx/'.$vhost);
        }
    }

    // Refreshed on every call: a later call with different registry options
    // must not keep judging against the first registry it copied.
    copy($registryPath, $repoRoot.'/infrastructure/config/deployment-targets.json');

    $fsRoot = $scratch.'/prereq-host';

    if (! is_dir($fsRoot)) {
        recoveryMaterialHostFixture($fsRoot);
    }

    return recoveryMaterialMailWorld($scratch, $repoRoot.'/infrastructure/config', $registryPath, $targetsPath) + [
        'RATEGURU_PREREQUISITES_BIN' => infraScript('install-target-prerequisites'),
        'RATEGURU_TARGETPREREQ_REPO_ROOT' => $repoRoot,
        'RATEGURU_TARGETPREREQ_TARGETS_CLI_BIN' => $targetsPath,
        'RATEGURU_TARGETPREREQ_EUID' => '0',
        'RATEGURU_TARGETPREREQ_FS_ROOT' => $fsRoot,
        'RATEGURU_TARGETPREREQ_ENFORCE_OWNERSHIP' => 'false',
    ];
}

/**
 * The mail judge a recovery-scope run consults, laid out the way the
 * installed operational bundle carries it: copies of the shipped
 * mail-identity and mail-routing beside the world's own targets CLI — which
 * accepts its scratch registry — and the three mail contracts in CONFIG_DIR,
 * written for every target REGISTRY declares, the way the committed ones
 * treat staging-main and tits-guru. A staging target's mail is captured and a
 * planned production target's held: neither carries a DKIM key in its
 * recovery scope. An ACTIVE production target's mail goes out signed under the
 * committed tits-guru identity (selector rg1) — the routing policy accepts no
 * other route for one — so its key at /etc/opendkim/keys/<target>/rg1.private
 * is part of its recovery material.
 *
 * @return array<string, string>
 */
function recoveryMaterialMailWorld(string $scratch, string $configDir, string $registryPath, string $targetsPath): array
{
    $bin = $scratch.'/prereq-bundle-bin';
    @mkdir($bin, 0o755, true);
    @mkdir($configDir, 0o755, true);

    foreach (['mail-identity', 'mail-routing'] as $tool) {
        copy(base_path('infrastructure/scripts/'.$tool), $bin.'/'.$tool);
        chmod($bin.'/'.$tool, 0o755);
    }

    copy($targetsPath, $bin.'/targets');
    chmod($bin.'/targets', 0o755);

    $read = static fn (string $name): array => json_decode(File::get(base_path("infrastructure/config/{$name}")), true, 512, JSON_THROW_ON_ERROR);
    $committedRouting = $read('mail-routing.json');
    $committedIdentity = $read('mail-identity.json');
    $registry = json_decode(File::get($registryPath), true, 512, JSON_THROW_ON_ERROR);

    $routing = ['schema_version' => $committedRouting['schema_version'], 'targets' => []];
    $identity = ['schema_version' => $committedIdentity['schema_version'], 'targets' => []];
    $signed = [];
    $port = 2525;

    foreach ($registry['targets'] as $id => $target) {
        if ($target['environment_class'] === 'production') {
            $policy = [
                'submission' => ['host' => '127.0.0.1', 'port' => $port],
                'delivery_mode' => 'held',
                'mail_domain' => "{$id}.example",
                'default_from' => "noreply@{$id}.example",
                'bounce_domain' => "bounce.{$id}.example",
                'reply_domain' => "reply.{$id}.example",
            ];

            if ($target['lifecycle'] === 'active') {
                $policy['delivery_mode'] = 'outbound';
                $policy['outbound'] = ['kind' => 'direct'];
                $identity['targets'][$id] = $committedIdentity['targets']['tits-guru'];
                $signed[] = $id;
            }
        } else {
            $policy = $committedRouting['targets']['staging-main'];
            $policy['submission']['port'] = $port;
        }

        $routing['targets'][$id] = $policy;
        $port++;
    }

    // The host contract's reviewed MTA name, with direct delivery on exactly
    // when some target's mail goes out.
    $outbound = $read('mail-outbound.json');
    $outbound['direct']['enabled'] = $signed !== [];

    // An identity contract with no target is an empty JSON object, never [].
    $identity['targets'] = $identity['targets'] === [] ? new stdClass : $identity['targets'];

    foreach (['mail-routing' => $routing, 'mail-identity' => $identity, 'mail-outbound' => $outbound] as $name => $data) {
        file_put_contents("{$configDir}/{$name}.json", mailRoutingJson($data));
    }

    return ['RATEGURU_TARGETPREREQ_MAIL_IDENTITY_BIN' => $bin.'/mail-identity'];
}

/**
 * A scratch filesystem root holding every host-scope prerequisite the
 * committed staging vhosts reference, as plain regular files with the mode
 * install-target-prerequisites declares — what a live host looks like to
 * `--capture`.
 *
 * @return array<string, string> logical name => the content planted for it
 */
function recoveryMaterialHostFixture(string $fsRoot): array
{
    $destinations = [
        'basic-auth' => ['/etc/nginx/rateguru-staging.htpasswd', 0o640],
        'tls-certificate' => ['/etc/letsencrypt/live/rateguru.staging.myprojects.pp.ua/fullchain.pem', 0o644],
        'tls-private-key' => ['/etc/letsencrypt/live/rateguru.staging.myprojects.pp.ua/privkey.pem', 0o600],
        'nginx-tls-options' => ['/etc/letsencrypt/options-ssl-nginx.conf', 0o644],
        'tls-dhparams' => ['/etc/letsencrypt/ssl-dhparams.pem', 0o644],
        'mail-tls-certificate' => ['/etc/letsencrypt/live/staging-mail-capture/fullchain.pem', 0o644],
        'mail-tls-private-key' => ['/etc/letsencrypt/live/staging-mail-capture/privkey.pem', 0o600],
    ];

    $planted = [];

    foreach ($destinations as $name => [$destination, $mode]) {
        $path = $fsRoot.$destination;

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0o755, true);
        }

        $planted[$name] = "host-{$name}-never-logged\n";
        file_put_contents($path, $planted[$name]);
        chmod($path, $mode);
    }

    return $planted;
}

/**
 * A target's DKIM private key installed on a scratch host the way the
 * prerequisite table expects it: /etc/opendkim/keys/<target>/rg1.private, a
 * real key of KIND (mailIdentityKey), signing-ready (0640 in 0750 directories)
 * unless other modes are given. Returns the key's path.
 */
function recoveryMaterialPlantDkimKey(string $fsRoot, string $target, string $kind = 'rsa2048', int $keyMode = 0o640, int $dirMode = 0o750): string
{
    $dir = $fsRoot.'/etc/opendkim/keys/'.$target;
    @mkdir($dir, $dirMode, true);
    chmod($fsRoot.'/etc/opendkim/keys', $dirMode);
    chmod($dir, $dirMode);

    $key = $dir.'/rg1.private';
    copy(mailIdentityKey($kind), $key);
    chmod($key, $keyMode);

    return $key;
}

/**
 * The SHA-256 of a private key's public half — the DER SubjectPublicKeyInfo
 * the DKIM record's p= value encodes — derived by PHP's own OpenSSL binding:
 * an independent witness for the fingerprint a backup records.
 */
function dkimPublicKeySha256(string $privateKeyPath): string
{
    return hash('sha256', base64_decode(mailIdentityPublicKey($privateKeyPath), true));
}

/**
 * A real, on-disk backup directory in exactly the shape
 * infrastructure/scripts/backup produces: a genuine gzip storage archive, the
 * checksummed files of its schema, and a genuine SHA256SUMS computed with real
 * sha256sum, so every checksum check downstream is a real check.
 *
 * Schema 2 (seven files) by default. `'schema' => 3` or `4`, or an explicit
 * schema 3 or 4 manifest, adds recovery-material.tar.gz — built from
 * `recovery_material` (logical name => content, defaulting to every host-scope
 * name), or from raw `recovery_material_bytes` for a malformed archive — and
 * checksums it in the position backup writes it. A schema 4 manifest records
 * `dkim_public_key_sha256` (null unless given). `omit_recovery_material`
 * builds a manifest whose archive is missing, for the refusal that must catch
 * it.
 */
function buildBackupFixture(string $namespaceRoot, string $timestamp, array $options = []): string
{
    $dir = $namespaceRoot.'/'.$timestamp;
    mkdir($dir, 0o755, true);

    file_put_contents($dir.'/database.dump', $options['dump'] ?? "FAKE-PG-CUSTOM-DUMP\n");

    $stage = $dir.'.src';
    mkdir($stage.'/app/public', 0o755, true);
    file_put_contents($stage.'/app/restored-marker.txt', "restored\n");
    file_put_contents($stage.'/app/public/restored-public.txt', "restored public\n");

    if (isset($options['archive_builder'])) {
        $options['archive_builder']($stage);
    }

    exec('tar -C '.escapeshellarg($stage).' -czf '.escapeshellarg($dir.'/storage-app.tar.gz').' '.($options['archive_member'] ?? 'app').' 2>&1');
    exec('rm -rf '.escapeshellarg($stage));

    if (isset($options['storage_archive_bytes'])) {
        file_put_contents($dir.'/storage-app.tar.gz', $options['storage_archive_bytes']);
    }

    // A live restore never applies this file, so its default content is
    // deliberately unlike any real .env. A host recovery COMPARES it against
    // the prepared host's own shared/.env and refuses on a difference, so that
    // fixture passes the identical bytes through this option.
    file_put_contents(
        $dir.'/environment.env',
        $options['environment'] ?? "APP_ENV=staging\nDB_PASSWORD=from-backup-never-applied\n",
    );
    file_put_contents($dir.'/server-configuration.tar.gz', "fake server configuration snapshot\n");

    $releaseJson = array_key_exists('release_json', $options)
        ? $options['release_json']
        : ['project' => 'rateguru', 'release' => FIXTURE_RELEASE, 'source_sha' => FIXTURE_SOURCE_SHA];

    file_put_contents(
        $dir.'/release.json',
        is_string($releaseJson) ? $releaseJson : json_encode($releaseJson, JSON_PRETTY_PRINT),
    );

    $schema = $options['schema'] ?? null;

    $manifest = array_key_exists('manifest', $options)
        ? $options['manifest']
        : backupManifestFixture(match ($schema) {
            3 => ['manifest_schema_version' => 3],
            4 => ['manifest_schema_version' => 4, 'dkim_public_key_sha256' => $options['dkim_public_key_sha256'] ?? null],
            default => [],
        });

    // Schema 3 and 4 carry recovery material; the manifest decides which a
    // fixture is, whether it came from the options or was given whole.
    $carriesRecoveryMaterial = in_array($schema, [3, 4], true)
        || (is_array($manifest) && in_array($manifest['manifest_schema_version'] ?? null, [3, 4], true));

    if ($manifest !== null) {
        file_put_contents($dir.'/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT));
    }

    $files = ['database.dump', 'storage-app.tar.gz', 'environment.env', 'release.json', 'server-configuration.tar.gz'];

    if ($carriesRecoveryMaterial && maybeWriteRecoveryMaterial($dir, $options)) {
        $files[] = 'recovery-material.tar.gz';
    }

    if ($manifest !== null) {
        $files[] = 'manifest.json';
    }

    $lines = [];
    foreach ($files as $file) {
        $lines[] = hash_file('sha256', $dir.'/'.$file).'  '.$file;
    }

    foreach ($options['extra_sha_lines'] ?? [] as $extra) {
        $lines[] = $extra;
    }

    file_put_contents($dir.'/SHA256SUMS', implode("\n", $lines)."\n");

    if (! empty($options['corrupt_after_checksum'])) {
        file_put_contents($dir.'/database.dump', "TAMPERED\n");
    }

    return $dir;
}

/** @return array<string, mixed> */
function backupManifestFixture(array $overrides = []): array
{
    return array_merge([
        'manifest_schema_version' => 2,
        'project' => 'rateguru',
        'selector' => 'target',
        'target' => 'parity-target',
        'environment' => 'staging',
        'backup_namespace' => 'parity',
        'created_at' => '2026-01-01T00:00:00Z',
        'hostname' => 'test-host',
        'database' => 'parity_db',
        'release' => FIXTURE_RELEASE,
        'postgres_version' => 'pg_dump (PostgreSQL) 18.4',
        'php_version' => '8.5.0',
    ], $overrides);
}

/**
 * A file-backed fake PostgreSQL: one file per database under $scratch/pg/db,
 * holding "<owner> <allowconn>". The psql/createdb/dropdb/pg_restore stubs
 * below read and mutate it, so a rename swap, a connection barrier and a drop
 * are all genuinely observable across separate script invocations — which is
 * what makes the activation/compensation tests real rather than rigged.
 */
function installFakePostgres(string $scratch, array $options = []): void
{
    $catalog = $scratch.'/pg/db';
    @mkdir($catalog, 0o755, true);

    foreach ($options['databases'] ?? ['parity_db' => 'parity_app'] as $name => $owner) {
        file_put_contents($catalog.'/'.$name, $owner." t\n");
    }

    writeExecutable($scratch.'/bin/runuser', "#!/usr/bin/env bash\nshift 2; shift\nexec \"\$@\"\n");

    writeExecutable($scratch.'/bin/psql', <<<'BASH'
#!/usr/bin/env bash
set -uo pipefail
catalog="${RGTEST_PG_CATALOG}"
printf '%s\n' "psql $*" >> "${RGTEST_PSQL_LOG}"

cmd=""
for arg in "$@"; do
    case "${arg}" in
        --command=*) cmd="${arg#--command=}" ;;
    esac
done

db_owner() { [[ -f "${catalog}/$1" ]] && awk '{print $1}' "${catalog}/$1"; }
db_allow() { [[ -f "${catalog}/$1" ]] && awk '{print $2}' "${catalog}/$1"; }

if [[ "${cmd}" =~ SELECT\ 1\ FROM\ pg_database\ WHERE\ datname\ =\ \'([a-z0-9_]+)\' ]]; then
    [[ -f "${catalog}/${BASH_REMATCH[1]}" ]] && printf '1\n'
    exit 0
fi

if [[ "${cmd}" =~ pg_get_userbyid\(datdba\)\ FROM\ pg_database\ WHERE\ datname\ =\ \'([a-z0-9_]+)\' ]]; then
    db_owner "${BASH_REMATCH[1]}"
    exit 0
fi

if [[ "${cmd}" =~ SELECT\ datallowconn\ FROM\ pg_database\ WHERE\ datname\ =\ \'([a-z0-9_]+)\' ]]; then
    db_allow "${BASH_REMATCH[1]}"
    exit 0
fi

if [[ "${cmd}" =~ SELECT\ 1\ FROM\ pg_roles\ WHERE\ rolname\ =\ \'([a-z0-9_]+)\' ]]; then
    grep -qx "${BASH_REMATCH[1]}" "${RGTEST_PG_ROLES}" && printf '1\n'
    exit 0
fi

if [[ "${cmd}" == *"rolcanlogin"* ]]; then
    printf '%s\n' "${RGTEST_ROLE_CANLOGIN:-t}"
    exit 0
fi

if [[ "${cmd}" == *"rolsuper"* ]]; then
    printf '%s\n' "${RGTEST_ROLE_ELEVATED:-}"
    exit 0
fi

if [[ "${cmd}" =~ ALTER\ DATABASE\ \"([a-z0-9_]+)\"\ WITH\ ALLOW_CONNECTIONS\ (true|false) ]]; then
    name="${BASH_REMATCH[1]}"
    value="${BASH_REMATCH[2]}"
    [[ -f "${catalog}/${name}" ]] || { printf 'ERROR: no such database %s\n' "${name}" >&2; exit 1; }
    flag=t
    [[ "${value}" == false ]] && flag=f
    printf '%s %s\n' "$(db_owner "${name}")" "${flag}" > "${catalog}/${name}"
    exit 0
fi

# The row counts a database holds follow it through a rename, exactly as
# they do in PostgreSQL. Without this the counts would be keyed to a name
# rather than to a database, and the staged swap — whose whole point is that
# one name comes to mean a different database — would be unobservable.
move_counts() {
    local from="$1" to="$2" dir
    for dir in "${RGTEST_PG_TABLE_COUNTS:-}" "${RGTEST_PG_MIGRATION_COUNTS:-}"; do
        [[ -n "${dir}" ]] || continue
        [[ -f "${dir}/${from}" ]] || continue
        mv "${dir}/${from}" "${dir}/${to}"
    done
}

if [[ "${cmd}" =~ ALTER\ DATABASE\ \"([a-z0-9_]+)\"\ RENAME\ TO\ \"([a-z0-9_]+)\" ]]; then
    from="${BASH_REMATCH[1]}"
    to="${BASH_REMATCH[2]}"
    if [[ -n "${RGTEST_RENAME_FAIL:-}" ]] && [[ "${RGTEST_RENAME_FAIL}" == "${from}->${to}" ]]; then
        printf 'ERROR: injected rename failure\n' >&2
        exit 1
    fi
    if [[ -n "${RGTEST_RENAME_FAIL_TO_PREFIX:-}" ]] && [[ "${to}" == "${RGTEST_RENAME_FAIL_TO_PREFIX}"* ]]; then
        printf 'ERROR: injected rename failure\n' >&2
        exit 1
    fi
    [[ -f "${catalog}/${from}" ]] || { printf 'ERROR: no such database %s\n' "${from}" >&2; exit 1; }
    [[ ! -f "${catalog}/${to}" ]] || { printf 'ERROR: database %s already exists\n' "${to}" >&2; exit 1; }
    mv "${catalog}/${from}" "${catalog}/${to}"
    move_counts "${from}" "${to}"
    exit 0
fi

if [[ "${cmd}" == *"pg_terminate_backend"* ]]; then
    exit 0
fi

queried_database() {
    local arg
    for arg in "$@"; do
        case "${arg}" in --dbname=*) printf '%s' "${arg#--dbname=}" ;; esac
    done
}

# A per-database count file wins over the flat default when one exists, so a
# fixture can hold an EMPTY prepared database and a populated restored one at
# the same time. With neither directory set, behaviour is exactly the flat
# default it always was.
count_for() {
    local dir="$1" fallback="$2" database
    database="$(queried_database "${@:3}")"

    if [[ -n "${dir}" ]] && [[ -n "${database}" ]] && [[ -f "${dir}/${database}" ]]; then
        cat "${dir}/${database}"

        return 0
    fi

    printf '%s\n' "${fallback}"
}

if [[ "${cmd}" == *"information_schema.tables"* ]]; then
    count_for "${RGTEST_PG_TABLE_COUNTS:-}" "${RGTEST_TABLE_COUNT:-42}" "$@"
    exit 0
fi

if [[ "${cmd}" == *"public.migrations"* ]]; then
    count_for "${RGTEST_PG_MIGRATION_COUNTS:-}" "${RGTEST_MIGRATION_COUNT:-17}" "$@"
    exit 0
fi

if [[ "${cmd}" == "SELECT 1;" ]]; then
    printf '1\n'
    exit 0
fi

# The superuser creating a dump's extension in the database restored into.
if [[ "${cmd}" =~ ^CREATE\ EXTENSION\ IF\ NOT\ EXISTS\ ([a-z0-9_]+)\ WITH\ SCHEMA\ public\;$ ]]; then
    [[ "${RGTEST_CREATE_EXTENSION_EXIT:-0}" == 0 ]] || { printf 'ERROR: extension "%s" is not available\n' "${BASH_REMATCH[1]}" >&2; exit 1; }
    exit 0
fi

printf 'ERROR: unhandled SQL in fake psql: %s\n' "${cmd}" >&2
exit 1
BASH);

    writeExecutable($scratch.'/bin/createdb', <<<'BASH'
#!/usr/bin/env bash
set -uo pipefail
printf '%s\n' "createdb $*" >> "${RGTEST_CREATEDB_LOG}"
[[ "${RGTEST_CREATEDB_EXIT:-0}" == 0 ]] || exit "${RGTEST_CREATEDB_EXIT}"
owner=""
name=""
for arg in "$@"; do
    case "${arg}" in
        --owner=*) owner="${arg#--owner=}" ;;
        --template=*) ;;
        -*) ;;
        *) name="${arg}" ;;
    esac
done
[[ -n "${name}" ]] || exit 1
[[ ! -f "${RGTEST_PG_CATALOG}/${name}" ]] || exit 1
printf '%s t\n' "${owner}" > "${RGTEST_PG_CATALOG}/${name}"
BASH);

    writeExecutable($scratch.'/bin/dropdb', <<<'BASH'
#!/usr/bin/env bash
set -uo pipefail
printf '%s\n' "dropdb $*" >> "${RGTEST_DROPDB_LOG}"
for arg in "$@"; do
    case "${arg}" in
        -*) ;;
        *) rm -f "${RGTEST_PG_CATALOG}/${arg}" ;;
    esac
done
BASH);

    writeExecutable($scratch.'/bin/pg_restore', <<<'BASH'
#!/usr/bin/env bash
set -uo pipefail
printf '%s\n' "pg_restore $*" >> "${RGTEST_PG_RESTORE_LOG}"
if [[ -n "${PGPASSWORD:-}" ]]; then
    printf 'pgpassword-present\n' >> "${RGTEST_PG_RESTORE_LOG}"
fi

# --list reads the dump named as an argument and prints its table of
# contents: the fixture's (RGTEST_DUMP_TOC, a file), or one without
# extensions, the shape every backup had before the application used one.
if [[ " $* " == *" --list "* ]]; then
    if [[ -n "${RGTEST_DUMP_TOC:-}" ]]; then
        cat "${RGTEST_DUMP_TOC}"
    else
        printf ';\n; Archive created at 2026-11-21 03:00:00 UTC\n;\n215; 1259 16390 TABLE public migrations\n216; 1259 16395 TABLE public users\n'
    fi
    exit "${RGTEST_PG_RESTORE_LIST_EXIT:-0}"
fi

# --use-list: keep the list it was handed, so a test can read what was left out.
for arg in "$@"; do
    case "${arg}" in
        --use-list=*) cp "${arg#--use-list=}" "${RGTEST_PG_RESTORE_LOG}.list" ;;
    esac
done

cat >/dev/null

status="${RGTEST_PG_RESTORE_EXIT:-0}"

# A successful restore gives the target database the row counts the dump
# carried, so "the staged database holds the backup's data" is observable
# rather than assumed. Only when the fixture asked for per-database counts.
if [[ "${status}" == 0 ]]; then
    database=""
    for arg in "$@"; do
        case "${arg}" in --dbname=*) database="${arg#--dbname=}" ;; esac
    done

    if [[ -n "${database}" ]]; then
        [[ -z "${RGTEST_PG_TABLE_COUNTS:-}" ]] \
            || printf '%s\n' "${RGTEST_RESTORED_TABLE_COUNT:-42}" > "${RGTEST_PG_TABLE_COUNTS}/${database}"
        [[ -z "${RGTEST_PG_MIGRATION_COUNTS:-}" ]] \
            || printf '%s\n' "${RGTEST_RESTORED_MIGRATION_COUNT:-17}" > "${RGTEST_PG_MIGRATION_COUNTS}/${database}"
    fi
fi

exit "${status}"
BASH);

    file_put_contents($scratch.'/pg/roles', implode("\n", $options['roles'] ?? ['parity_app'])."\n");

    foreach (['psql', 'createdb', 'dropdb', 'pg_restore'] as $log) {
        touch($scratch.'/'.$log.'.log');
    }
}

/** @return array<string, string> */
function fakePostgresEnv(string $scratch): array
{
    return [
        'RGTEST_PG_CATALOG' => $scratch.'/pg/db',
        'RGTEST_PG_ROLES' => $scratch.'/pg/roles',
        'RGTEST_PSQL_LOG' => $scratch.'/psql.log',
        'RGTEST_CREATEDB_LOG' => $scratch.'/createdb.log',
        'RGTEST_DROPDB_LOG' => $scratch.'/dropdb.log',
        'RGTEST_PG_RESTORE_LOG' => $scratch.'/pg_restore.log',
        'RATEGURU_CREATEDB_BIN' => $scratch.'/bin/createdb',
        'RATEGURU_DROPDB_BIN' => $scratch.'/bin/dropdb',
        'RATEGURU_PG_RESTORE_BIN' => $scratch.'/bin/pg_restore',
        'RATEGURU_PSQL_BIN' => $scratch.'/bin/psql',
        'RATEGURU_RESTORE_RUNUSER_BIN' => $scratch.'/bin/runuser',
    ];
}

/** The baseline environment every Restore Target Data script invocation needs. */
function infraScriptEnv(string $scratch, string $registryPath, string $targetsPath, array $overrides = []): array
{
    return array_merge([
        'PATH' => $scratch.'/bin:'.(getenv('PATH') ?: '/usr/bin:/bin'),
        'HOME' => getenv('HOME') ?: '/tmp',
        'RATEGURU_ALLOW_TEST_OVERRIDES' => 'true',
        'RATEGURU_COMMON_FILE' => infraScript('common'),
        // The machine's lock, in this test's own scratch: a target operation holds
        // it shared for its whole run, and never on the real host path.
        'RATEGURU_HOST_LOCK_ROOT' => $scratch,
        // The patched copy: restore-common's own workspace/history creation
        // uses `install -o root -g root`, which needs real root. Only that is
        // rewritten; every line of logic under test is byte-identical.
        'RATEGURU_RESTORE_COMMON_FILE' => patchedInfraScript($scratch, 'restore-common'),
        'RATEGURU_DEPLOYMENT_CONF_FILE' => deploymentConfFixture($scratch),
        'RATEGURU_TARGET_REGISTRY_FILE' => $registryPath,
        'RATEGURU_TARGETS_CLI' => $targetsPath,
        'RATEGURU_BACKUP_BASE' => $scratch.'/backups',
        'RATEGURU_RUN_ROOT' => $scratch.'/run',
        'RATEGURU_RESTORE_HISTORY_ROOT' => $scratch.'/restores',
        'RATEGURU_RESTORE_CRON_D_ROOT' => $scratch.'/cron.d',
        'RATEGURU_RESTORE_WEB_GROUP' => trim((string) shell_exec('id -gn')),
        'RGTEST_BYPASS_ROOT' => 'true',
    ], $overrides);
}

/**
 * @param  array<string, string>  $env
 * @return array{0: int, 1: string}
 */
function runInfraScript(string $scriptPath, array $arguments, array $env): array
{
    $descriptors = [1 => ['pipe', 'w'], 2 => ['redirect', 1]];
    $process = proc_open(array_merge(['bash', $scriptPath], $arguments), $descriptors, $pipes, null, $env);

    expect($process)->not->toBeFalse('could not start the script under test');

    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    return [proc_close($process), $output];
}

/**
 * The GitHub Environment values one recovery workflow actually reads, by kind.
 *
 * Derived from the workflow source rather than restated, so a value that is
 * added, removed or moved between a variable and a secret is a change every
 * test and every document that names the set has to answer for.
 *
 * @return array{vars: list<string>, secrets: list<string>, all: list<string>}
 */
function recoveryValuesRead(string $workflow): array
{
    $source = File::get(base_path('.github/workflows/'.$workflow));

    $byKind = static function (string $kind) use ($source): array {
        preg_match_all('/\b'.$kind.'\.((?:RECOVERY|DEPLOY)_[A-Z_]+)\b/', $source, $matches);

        $names = array_values(array_unique($matches[1]));
        sort($names);

        return $names;
    };

    $vars = $byKind('vars');
    $secrets = $byKind('secrets');

    $all = array_values(array_unique([...$vars, ...$secrets]));
    sort($all);

    return ['vars' => $vars, 'secrets' => $secrets, 'all' => $all];
}

/**
 * One composite action step's `run:` body, executed for real.
 *
 * A transport step is ordinary Bash under `set -Eeuo pipefail`, and the way it
 * treats a remote failure — what it captures, what it prints, what it exits
 * with — is behaviour, not text. Running the step against a stub `ssh` is the
 * only way to prove it, and it is exactly how the diagnostics of a failed
 * remote invocation got lost once already.
 *
 * @param  array<string, string>  $env
 * @return array{exit: int, output: string}
 */
function runActionStep(string $actionPath, string $stepName, array $env): array
{
    // The steps are written for the ubuntu-24.04 runner and use Bash 4+ parameter
    // expansion (${array[@]@Q}). macOS ships Bash 3.2 as /bin/bash, which
    // cannot execute them faithfully — skipping is honest there; CI runs it.
    exec('bash -c \'echo "${BASH_VERSINFO[0]}"\' 2>/dev/null', $probe, $probeStatus);

    if ($probeStatus !== 0 || (int) ($probe[0] ?? 0) < 4) {
        test()->markTestSkipped('needs Bash 4+; this host offers '.($probe[0] ?? 'no bash'));
    }

    $action = Yaml::parseFile(base_path($actionPath));

    $step = collect($action['runs']['steps'] ?? [])
        ->first(static fn (array $candidate): bool => ($candidate['name'] ?? '') === $stepName);

    expect($step)->not->toBeNull("{$actionPath} has no step named {$stepName}");

    // GitHub defines every variable a step declares under `env:`, including
    // the ones whose value is empty — an unset optional input is empty, not
    // absent, and a step reading it under `set -u` depends on that. PHP's
    // proc_open drops an empty value entirely, so those are declared in the
    // script instead of being passed through the process environment.
    $empty = array_filter($env, static fn (string $value): bool => $value === '');

    $preamble = implode('', array_map(
        static fn (string $name): string => 'export '.$name."=''\n",
        array_keys($empty),
    ));

    $script = tempnam(sys_get_temp_dir(), 'rateguru-action-step-');
    file_put_contents($script, "#!/usr/bin/env bash\n".$preamble.($step['run'] ?? ''));

    [$exit, $output] = runInfraScript($script, [], array_diff_key($env, $empty));

    unlink($script);

    return ['exit' => $exit, 'output' => $output];
}

/**
 * The `ssh` a transport step meets in these tests: it records its argv, writes
 * whatever the case needs to stdout and stderr, and exits with the status the
 * case needs. Nothing connects anywhere.
 */
function sshStub(string $scratch): string
{
    @mkdir($scratch.'/bin', 0o755, true);
    touch($scratch.'/ssh.log');

    foreach (['ssh', 'scp'] as $name) {
        writeExecutable($scratch.'/bin/'.$name, <<<'BASH'
#!/usr/bin/env bash
set -uo pipefail
printf '%s\n' "$(basename -- "$0") $*" >> "${RGTEST_SSH_LOG}"

[[ -z "${RGTEST_SSH_STDOUT:-}" ]] || printf '%s\n' "${RGTEST_SSH_STDOUT}"
[[ -z "${RGTEST_SSH_STDERR:-}" ]] || printf '%s\n' "${RGTEST_SSH_STDERR}" >&2

exit "${RGTEST_SSH_EXIT:-0}"
BASH);
    }

    return $scratch.'/bin/ssh';
}

/**
 * The runner-side environment a transport step runs in: the GitHub files it
 * appends to, a scratch RUNNER_TEMP, and a PATH whose ssh is the stub.
 *
 * @param  array<string, string>  $overrides
 * @return array<string, string>
 */
function actionStepEnv(string $scratch, array $overrides = []): array
{
    sshStub($scratch);

    foreach (['github-output', 'github-step-summary'] as $file) {
        touch($scratch.'/'.$file);
    }

    return array_merge([
        'PATH' => $scratch.'/bin:'.(getenv('PATH') ?: '/usr/bin:/bin'),
        'HOME' => getenv('HOME') ?: '/tmp',
        'RUNNER_TEMP' => $scratch,
        'GITHUB_OUTPUT' => $scratch.'/github-output',
        'GITHUB_STEP_SUMMARY' => $scratch.'/github-step-summary',
        'RGTEST_SSH_LOG' => $scratch.'/ssh.log',
    ], $overrides);
}

/**
 * Sources a script (so its functions exist without main() running) and
 * executes an arbitrary body against them — the technique BackupTest and
 * RestoreTest already use for coverage that must bypass require_root.
 *
 * @param  array<string, string>  $env
 * @return array{0: int, 1: string}
 */
function runInfraHarness(string $scratch, string $scriptPath, string $body, array $env): array
{
    $harness = $scratch.'/harness-'.uniqid('', true).'.sh';
    file_put_contents($harness, "set -Eeuo pipefail\nsource ".escapeshellarg($scriptPath)."\n".$body."\n");

    return runInfraScript($harness, [], $env);
}

/** Extracts every operation ID a script printed, newest last. */
function operationIdsIn(string $output): array
{
    preg_match_all('/\b(\d{8}-\d{6}-[0-9a-f]{6})\b/', $output, $matches);

    return array_values(array_unique($matches[1]));
}

/**
 * A restore operation workspace with a state document in a chosen phase, and
 * a real staged backup inside it — the exact shape restore-target hands the
 * restore-database/restore-storage primitives.
 *
 * @param  array<string, string>  $state
 */
function restoreWorkspaceFixture(string $scratch, string $operationId, array $state = [], array $backupOptions = []): string
{
    $workspace = $scratch.'/run/restores/parity-target/'.$operationId;
    mkdir($workspace.'/selected-backup', 0o700, true);
    chmod($workspace, 0o700);

    $backup = buildBackupFixture($scratch.'/source-'.$operationId, '20260115-120000', $backupOptions);

    foreach (scandir($backup) as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        copy($backup.'/'.$entry, $workspace.'/selected-backup/'.$entry);
    }

    file_put_contents($workspace.'/state.json', json_encode(array_merge([
        'operation_id' => $operationId,
        'target' => 'parity-target',
        'environment' => 'staging',
        'backup_namespace' => 'parity',
        'source' => 'local',
        'backup' => '20260115-120000',
        'status' => 'running',
        'phase' => 'backup-verified',
    ], $state), JSON_PRETTY_PRINT));
    chmod($workspace.'/state.json', 0o600);

    return $workspace;
}

/** @return array<string, mixed> */
function restoreOperationState(string $workspace): array
{
    return json_decode(File::get($workspace.'/state.json'), true);
}

/** The database names restore-database derives for a given operation. */
function stagedDatabaseName(string $operationId): string
{
    return 'rateguru_rst_parity_'.str_replace('-', '_', $operationId);
}

function preRestoreDatabaseName(string $operationId): string
{
    return 'rateguru_pre_parity_'.str_replace('-', '_', $operationId);
}

/** Every database the fake catalog currently holds. */
function fakePostgresDatabases(string $scratch): array
{
    $entries = array_values(array_diff(scandir($scratch.'/pg/db'), ['.', '..']));
    sort($entries);

    return $entries;
}

/** Advances an operation's recorded phase, the way restore-target does. */
function setRestoreOperationPhase(string $workspace, string $phase): void
{
    $state = restoreOperationState($workspace);
    $state['phase'] = $phase;

    file_put_contents($workspace.'/state.json', json_encode($state, JSON_PRETTY_PRINT));
}

/** An activated host, with tits-guru's listener running and DELIVERY its outcome. */
function mailCanaryHost(?string $delivery = 'sent', array $options = []): array
{
    $host = mailActivationHost(['installed' => 'outbound', 'listener' => true, ...$options]);

    if ($delivery !== null) {
        file_put_contents($host['state'].'/toggles/delivery', $delivery);
    }

    return $host;
}

/** @return array{0: int, 1: string} */
function mailCanarySend(array $host, string $file, string $mode = 'send', array $env = []): array
{
    return mailActivationRun($host, ["--{$mode}", '--target', 'tits-guru', '--recipient-file', $file], $env, 'send-mail-canary');
}

/** The local part never reaches anything the tooling prints. */
function mailCanaryExpectNoRecipient(string $output): void
{
    expect(str_contains(strtolower($output), 'alice.smith'))->toBeFalse('the recipient\'s local part reached the output');
}

const MAIL_CANARY_RECIPIENT = 'alice.smith@mailbox.example-receiver.net';

/*
|--------------------------------------------------------------------------
| restore-target harness
|--------------------------------------------------------------------------
|
| The fixture, the run and the observers the four restore-target test files
| share: RestoreTargetTest (the whole restore), RestoreTargetRuntimeQuiesceTest,
| RestoreTargetCodeAlignmentHoldTest and RestoreTargetInspectTest.
*/

function restoreTargetScript(): string
{
    return base_path('infrastructure/scripts/restore-target');
}

/**
 * The full fixture: target tree, fake catalog, cron entry, local backup to
 * restore from, and the emergency-backup template the `backup` stub copies.
 *
 * @return array<string, string>
 */
function restoreTargetFixture(string $scratch, array $options = []): array
{
    targetTreeFixture($scratch, [
        'source_sha' => $options['current_source_sha'] ?? FIXTURE_SOURCE_SHA,
        'release' => $options['current_release'] ?? FIXTURE_RELEASE,
    ]);
    installFakePostgres($scratch, $options['postgres'] ?? []);
    installTargetRuntimeStubs($scratch);

    // The backup being restored from, and a byte-identical template the
    // emergency `backup` stub copies into place as the new latest backup.
    buildBackupFixture($scratch.'/backups/parity', '20260115-120000', $options['backup'] ?? []);
    buildBackupFixture($scratch.'/emergency-src', '20260116-090000');
    exec('mv '.escapeshellarg($scratch.'/emergency-src/20260116-090000').' '.escapeshellarg($scratch.'/emergency-template'));

    if (($options['scheduler'] ?? true) === true) {
        mkdir($scratch.'/cron.d', 0o755, true);
        file_put_contents(
            $scratch.'/cron.d/parity-scheduler',
            "* * * * * runtime cd /target/current && php artisan schedule:run\n",
        );
    }

    [$registryPath, $targetsPath] = parityRegistryFixture($scratch);

    return ['registry' => $registryPath, 'targets' => $targetsPath];
}

/**
 * @return array{exit: int, output: string}
 */
function restoreTargetRun(string $scratch, array $arguments, array $envOverrides = []): array
{
    [$command, $env] = restoreTargetCommand($scratch, $arguments, $envOverrides);

    [$exit, $output] = runInfraScript($command[1], array_slice($command, 2), $env);

    return ['exit' => $exit, 'output' => $output];
}

/**
 * The command and environment restoreTargetRun runs, built but not run, so a
 * concurrency test can start the same restore in the background.
 *
 * @return array{0: list<string>, 1: array<string, string>}
 */
function restoreTargetCommand(string $scratch, array $arguments, array $envOverrides = []): array
{
    [$registryPath, $targetsPath] = parityRegistryFixture($scratch);

    $env = infraScriptEnv($scratch, $registryPath, $targetsPath, array_merge(
        fakePostgresEnv($scratch),
        targetRuntimeEnv($scratch),
        [
            'RATEGURU_RESTORE_FETCH_BACKUP_BIN' => patchedInfraScript($scratch, 'fetch-backup'),
            'RATEGURU_RESTORE_VERIFY_BACKUP_BIN' => patchedInfraScript($scratch, 'verify-backup'),
            'RATEGURU_RESTORE_DATABASE_BIN' => patchedInfraScript($scratch, 'restore-database'),
            'RATEGURU_RESTORE_STORAGE_BIN' => patchedInfraScript($scratch, 'restore-storage'),
        ],
        $envOverrides,
    ));

    return [array_merge(['bash', patchedInfraScript($scratch, 'restore-target')], $arguments), $env];
}

function restoreTargetApply(string $scratch, array $envOverrides = []): array
{
    return restoreTargetRun($scratch, [
        '--apply', '--target', 'parity-target', '--source', 'local', '--backup', '20260115-120000',
    ], $envOverrides);
}

/** @return list<array<string, mixed>> */
function restoreTargetHistory(string $scratch): array
{
    $path = $scratch.'/restores/restore-history.jsonl';

    if (! is_file($path)) {
        return [];
    }

    return array_map(
        static fn (string $line): array => json_decode($line, true),
        array_values(array_filter(preg_split('/\R/', trim(File::get($path))))),
    );
}

function restoreTargetStorage(string $scratch): string
{
    return $scratch.'/target/shared/storage';
}

function restoreTargetMaintenanceActive(string $scratch): bool
{
    return is_file(restoreTargetStorage($scratch).'/framework/down');
}

function restoreTargetQueueState(string $scratch): string
{
    return trim(File::get($scratch.'/supervisor-state'));
}

function restoreTargetSchedulerPresent(string $scratch): bool
{
    return is_file($scratch.'/cron.d/parity-scheduler');
}

/** Runs an apply that ends held, and returns its operation ID. */
function restoreTargetHeldOperation(string $scratch): string
{
    $result = restoreTargetApply($scratch);
    expect($result['exit'])->toBe(0, $result['output']);
    expect($result['output'])->toContain('CODE ALIGNMENT: REQUIRED');

    $operations = operationIdsIn($result['output']);
    expect($operations)->toHaveCount(1);

    return $operations[0];
}

/**
 * A target whose code does not match the backup, restored from it and held for
 * code alignment in $scratch — the state every test of the hold, of --resume
 * and of --inspect starts from — and the operation that holds it.
 *
 * Getting there is a whole --apply: stage, verify, quiesce, the emergency
 * backup, both swaps. That is 1.3–2 s, most of what each of those tests costs,
 * and its result never varies. So a worker holds a target once, into a
 * template of its own, and every later call copies the template into the
 * test's scratch directory: about 40 ms, the registry included.
 *
 * copyScratchTemplate() rewrites the absolute paths the operation recorded and
 * proves none still names the template. `cp -a` keeps the hard links between
 * the staged backup and the backup it was staged from, inside each copy and
 * never across into the template. The registry is then written again, exactly
 * as restoreTargetFixture() writes it, so the copy holds what a fresh fixture
 * would rather than a rewritten one.
 * Every copy carries the same operation ID and the template's timestamps;
 * nothing compares either to the clock.
 */
function restoreTargetHeldForCodeAlignment(string $scratch): string
{
    static $template = null;

    if ($template === null) {
        $directory = restoreScratchDir();
        register_shutdown_function(fn () => removeScratchDir($directory));

        restoreTargetFixture($directory, [
            'current_release' => FIXTURE_OTHER_RELEASE,
            'current_source_sha' => FIXTURE_OTHER_SOURCE_SHA,
        ]);

        $template = [$directory, restoreTargetHeldOperation($directory)];
    }

    [$directory, $operation] = $template;

    copyScratchTemplate($directory, $scratch);
    parityRegistryFixture($scratch);

    return $operation;
}

/** Deploys the aligned release, the way the controlled alignment deploy would. */
function restoreTargetAlignCode(string $scratch): void
{
    $aligned = $scratch.'/target/releases/'.FIXTURE_RELEASE;
    mkdir($aligned, 0o755, true);
    file_put_contents($aligned.'/artisan', "<?php\n");
    file_put_contents(
        $aligned.'/release.json',
        json_encode(['project' => 'rateguru', 'release' => FIXTURE_RELEASE, 'source_sha' => FIXTURE_SOURCE_SHA]),
    );

    unlink($scratch.'/target/current');
    symlink($aligned, $scratch.'/target/current');
}

/** The marker restore-target writes for a held target. */
function restoreGuardFile(string $scratch): string
{
    return $scratch.'/run/restores/parity-target/restore-guard';
}

/**
 * Builds a tar.gz from an explicit entry spec, so an archive containing a
 * symlink, hardlink, device node, FIFO, absolute path or `..` component can
 * be constructed exactly — none of which a filesystem-based `tar -c` can
 * reliably produce on every platform this suite runs on.
 *
 * @param  list<array{name: string, type: string, link?: string}>  $entries
 */
function buildArchiveFixture(string $path, array $entries): void
{
    $python = <<<'PY'
import io, json, sys, tarfile

spec = json.loads(sys.argv[2])

with tarfile.open(sys.argv[1], "w:gz") as tf:
    for entry in spec:
        info = tarfile.TarInfo(entry["name"])
        kind = entry["type"]

        if kind == "dir":
            info.type = tarfile.DIRTYPE
            info.mode = 0o755
        elif kind == "file":
            info.type = tarfile.REGTYPE
            info.mode = 0o644
            info.size = 1
        elif kind == "symlink":
            info.type = tarfile.SYMTYPE
            info.linkname = entry.get("link", "/etc/passwd")
        elif kind == "hardlink":
            info.type = tarfile.LNKTYPE
            info.linkname = entry.get("link", "app/regular.txt")
        elif kind == "fifo":
            info.type = tarfile.FIFOTYPE
        elif kind == "chardev":
            info.type = tarfile.CHRTYPE
            info.devmajor, info.devminor = 1, 3
        elif kind == "blockdev":
            info.type = tarfile.BLKTYPE
            info.devmajor, info.devminor = 8, 0
        else:
            raise SystemExit("unknown entry type: " + kind)

        if info.type == tarfile.REGTYPE:
            tf.addfile(info, io.BytesIO(b"x"))
        else:
            tf.addfile(info)
PY;

    $script = sys_get_temp_dir().'/rateguru-archive-'.uniqid('', true).'.py';
    file_put_contents($script, $python);

    exec(
        'python3 '.escapeshellarg($script).' '.escapeshellarg($path).' '.escapeshellarg(json_encode($entries)).' 2>&1',
        $output,
        $exit,
    );

    unlink($script);

    expect($exit)->toBe(0, "could not build the archive fixture:\n".implode("\n", $output));
}

/**
 * The target-runtime stubs a full restore-target run needs: this target's own
 * Supervisor program, its Laravel maintenance mode, the existing `backup` and
 * `restore-test` implementations it reuses for the emergency backup, the
 * health check, and pgrep for the scheduler barrier.
 *
 * Each records what it was asked to do, so a test can assert BOTH the runtime
 * state that resulted and the fact that nothing global was ever touched.
 */
function installTargetRuntimeStubs(string $scratch): void
{
    writeExecutable($scratch.'/bin/supervisorctl', <<<'BASH'
#!/usr/bin/env bash
set -uo pipefail
printf '%s\n' "supervisorctl $*" >> "${RGTEST_SUPERVISOR_LOG}"

action="${1:-}"
group="${2:-}"

# Supervisor's own status exit codes, from supervisor 4.2.1
# (supervisorctl.py LSBStatusExitStatuses, states.py STOPPED_STATES):
#
#   0  every matched process is in a running-ish state
#   3  at least one matched process is STOPPED, EXITED, FATAL or UNKNOWN
#   4  upcheck() failed, or a name matched nothing
#
# Modelling this faithfully is the point: the stub used to exit 0 for every
# status, which is why a real staging restore — where a correctly STOPPED queue
# reports rc 3 — was not caught here first.
supervisor_status_rc() {
    local rc=0 state

    for state in "$@"; do
        case "${state}" in
            STOPPED|EXITED|FATAL|UNKNOWN) rc=3 ;;
        esac
    done

    printf '%s\n' "${rc}"
}

# The PRE_DEPLOY shape a prepared, never-deployed host is in: the program
# configuration is installed, and its group has not been added to the running
# Supervisor because `supervisorctl update` was deferred. supervisorctl answers
# every request about such a group on STDOUT with exit 4, and `update` is what
# adds it (starting it, because the committed program sets autostart=true).
group_absent() {
    [[ -n "${RGTEST_SUPERVISOR_GROUP_ABSENT:-}" ]] && [[ -e "${RGTEST_SUPERVISOR_GROUP_ABSENT}" ]]
}

no_such_group() {
    printf '%s: ERROR (no such group)\n' "${group%:*}"
    exit 4
}

case "${action}" in
    reread)
        exit "${RGTEST_SUPERVISOR_REREAD_EXIT:-0}"
        ;;
    update)
        [[ "${RGTEST_SUPERVISOR_UPDATE_EXIT:-0}" == 0 ]] || exit "${RGTEST_SUPERVISOR_UPDATE_EXIT}"

        if group_absent; then
            rm -f "${RGTEST_SUPERVISOR_GROUP_ABSENT}"
            printf '%s\n' "${RGTEST_SUPERVISOR_UPDATE_STATE:-RUNNING}" > "${RGTEST_SUPERVISOR_STATE}"
        fi
        ;;
    status)
        group_absent && no_such_group

        # An observation failure that is NOT a process state: supervisord
        # unreachable, or the group unknown. do_status overrides the exit
        # status to 4 for both.
        if [[ -n "${RGTEST_SUPERVISOR_STATUS_FAILURE:-}" ]]; then
            printf '%s\n' "${RGTEST_SUPERVISOR_STATUS_FAILURE}" >&2
            exit "${RGTEST_SUPERVISOR_STATUS_FAILURE_RC:-4}"
        fi

        # Arbitrary stdout, for the malformed / wrong-group cases.
        if [[ -n "${RGTEST_SUPERVISOR_STATUS_STDOUT:-}" ]]; then
            printf '%s\n' "${RGTEST_SUPERVISOR_STATUS_STDOUT}"
            exit "${RGTEST_SUPERVISOR_STATUS_RC:-0}"
        fi

        state="$(cat "${RGTEST_SUPERVISOR_STATE}")"

        # A worker that comes back AFTER it was stopped. Without a way to model
        # it, "something started the queue between the hold and the final
        # proof" — the exact hazard a last-moment runtime proof exists for — is
        # untestable.
        #
        # Anchored on the stop rather than on a raw call count, so a test does
        # not have to know how many times an operation happens to read the
        # group: RGTEST_SUPERVISOR_FLIP_AFTER_STOP=1 means the FIRST read after
        # the stop still sees it stopped (the confirmation the stop itself
        # waits for) and every read after that sees it back. Unset, nothing
        # changes.
        if [[ -n "${RGTEST_SUPERVISOR_FLIP_AFTER_STOP:-}" ]] \
            && [[ -f "${RGTEST_SUPERVISOR_STATE}.stopped" ]]
        then
            observed=$(( $(cat "${RGTEST_SUPERVISOR_STATE}.stopped") + 1 ))
            printf '%s\n' "${observed}" > "${RGTEST_SUPERVISOR_STATE}.stopped"

            if (( observed > RGTEST_SUPERVISOR_FLIP_AFTER_STOP )); then
                state="${RGTEST_SUPERVISOR_FLIP_STATE:-RUNNING}"
            fi
        fi

        printf '%-40s %s   pid 4242, uptime 0:10:00\n' "${group%:*}:${group%:*}_00" "${state}"

        # A second process in the same group, so a MIXED group (one RUNNING,
        # one FATAL) can be exercised the way a real crash-looping worker
        # presents. Empty means a single-process group.
        second="$(cat "${RGTEST_SUPERVISOR_SECOND_STATE}" 2>/dev/null || true)"
        if [[ -n "${second}" ]]; then
            printf '%-40s %s   pid 4243, uptime 0:00:01\n' "${group%:*}:${group%:*}_01" "${second}"
        fi

        exit "$(supervisor_status_rc "${state}" ${second:+"${second}"})"
        ;;
    stop)
        group_absent && no_such_group

        # supervisorctl stop takes the whole group down, second process included.
        # RGTEST_SUPERVISOR_STOP_STATE models a stop that TOOK EFFECT but landed
        # somewhere other than STOPPED — the state a confirmation timeout sees.
        printf '%s\n' "${RGTEST_SUPERVISOR_STOP_STATE:-STOPPED}" > "${RGTEST_SUPERVISOR_STATE}"
        # Opens the post-stop observation window RGTEST_SUPERVISOR_FLIP_AFTER_STOP counts in.
        printf '0\n' > "${RGTEST_SUPERVISOR_STATE}.stopped"
        [[ -z "$(cat "${RGTEST_SUPERVISOR_SECOND_STATE}" 2>/dev/null || true)" ]] \
            || printf '%s\n' "${RGTEST_SUPERVISOR_STOP_STATE:-STOPPED}" > "${RGTEST_SUPERVISOR_SECOND_STATE}"
        ;;
    start)
        group_absent && no_such_group

        # RGTEST_SUPERVISOR_START_STATE models a start that TOOK EFFECT but has
        # not reached RUNNING — STARTING, or a worker crash-looping in BACKOFF.
        printf '%s\n' "${RGTEST_SUPERVISOR_START_STATE:-RUNNING}" > "${RGTEST_SUPERVISOR_STATE}"
        [[ -z "$(cat "${RGTEST_SUPERVISOR_SECOND_STATE}" 2>/dev/null || true)" ]] \
            || printf '%s\n' "${RGTEST_SUPERVISOR_START_STATE:-RUNNING}" > "${RGTEST_SUPERVISOR_SECOND_STATE}"
        ;;
    *)
        exit 1
        ;;
esac
BASH);

    writeExecutable($scratch.'/bin/php', <<<'BASH'
#!/usr/bin/env bash
set -uo pipefail
printf '%s\n' "php $*" >> "${RGTEST_PHP_LOG}"

case "${2:-}" in
    down)
        [[ "${RGTEST_ARTISAN_DOWN_EXIT:-0}" == 0 ]] || exit "${RGTEST_ARTISAN_DOWN_EXIT}"
        printf '{"time":0}\n' > "${RGTEST_MAINTENANCE_FLAG}"
        ;;
    up)
        [[ "${RGTEST_ARTISAN_UP_EXIT:-0}" == 0 ]] || exit "${RGTEST_ARTISAN_UP_EXIT}"
        # RGTEST_ARTISAN_UP_INEFFECTIVE models `artisan up` reporting success
        # while the target stays down.
        [[ -n "${RGTEST_ARTISAN_UP_INEFFECTIVE:-}" ]] || rm -f "${RGTEST_MAINTENANCE_FLAG}"
        ;;
    schedule:interrupt)
        exit "${RGTEST_SCHEDULE_INTERRUPT_EXIT:-0}"
        ;;
    *)
        ;;
esac
BASH);

    writeExecutable($scratch.'/bin/backup-stub', <<<'BASH'
#!/usr/bin/env bash
set -uo pipefail
printf '%s\n' "backup $*" >> "${RGTEST_BACKUP_LOG}"
[[ "${RGTEST_BACKUP_EXIT:-0}" == 0 ]] || exit "${RGTEST_BACKUP_EXIT}"

mkdir -p "${RGTEST_BACKUP_NAMESPACE_ROOT}"

# "none" is the explicit "this backup run produced nothing" case: an empty
# environment value cannot express it, since a shell default would take over.
ids="${RGTEST_EMERGENCY_BACKUP_IDS:-20260116-090000}"

if [[ "${ids}" != none ]]; then
    for stamp in ${ids}; do
        cp -a "${RGTEST_BACKUP_TEMPLATE}" "${RGTEST_BACKUP_NAMESPACE_ROOT}/${stamp}"
    done
fi
BASH);

    writeExecutable($scratch.'/bin/restore-test-stub', <<<'BASH'
#!/usr/bin/env bash
set -uo pipefail
printf '%s\n' "restore-test $*" >> "${RGTEST_RESTORE_TEST_LOG}"
exit "${RGTEST_RESTORE_TEST_EXIT:-0}"
BASH);

    writeExecutable($scratch.'/bin/health-check-stub', <<<'BASH'
#!/usr/bin/env bash
set -uo pipefail
printf '%s\n' "health-check $*" >> "${RGTEST_HEALTH_CHECK_LOG}"
exit "${RGTEST_HEALTH_CHECK_EXIT:-0}"
BASH);

    // Nothing is running by default: pgrep exits 1 when no process matches.
    writeExecutable($scratch.'/bin/pgrep', <<<'BASH'
#!/usr/bin/env bash
set -uo pipefail
printf '%s\n' "pgrep $*" >> "${RGTEST_PGREP_LOG}"
# RGTEST_BACKGROUND_TASK: two the schedule left running, each in its shell, until
# the first is ended; the other is at schedule:finish by itself.
if [[ -n "${RGTEST_BACKGROUND_TASK:-}" && ! -e "${RGTEST_PGREP_LOG}.ended" ]]; then
    case "$3 $4 ${5:-}${6:-}" in
        "-f artisan'? schedule:"*) printf '4321\n4322\n'; exit 0 ;;
        '-P 4321,4322 ') printf '5001\n5002\n'; exit 0 ;;
        '-P 4321,4322 -fschedule:finish') [[ "${RGTEST_BACKGROUND_TASK}" == unknown ]] && exit 3; echo 5002; exit 0 ;;
    esac
fi
exit "${RGTEST_PGREP_EXIT:-1}"
BASH);

    writeExecutable($scratch.'/bin/kill', <<<'BASH'
#!/usr/bin/env bash
set -uo pipefail
printf '%s\n' "kill $*" >> "${RGTEST_PGREP_LOG}"
[[ "$*" == '-TERM 5001' ]] || exit 1
[[ "${RGTEST_BACKGROUND_TASK:-}" == stubborn ]] || touch "${RGTEST_PGREP_LOG}.ended"
BASH);

    file_put_contents($scratch.'/supervisor-state', "RUNNING\n");
    file_put_contents($scratch.'/supervisor-second-state', '');

    foreach (['supervisor', 'php', 'backup', 'restore-test', 'health-check', 'pgrep'] as $log) {
        touch($scratch.'/'.$log.'.log');
    }
}

/**
 * An rclone stub that serves exactly one fixed remote directory tree from
 * disk, and records every argument vector it was given — so a test can prove
 * the remote path was composed from the registry and the fixed bucket rather
 * than from anything a caller supplied.
 *
 * Shared: fetch-backup's own offsite staging and the host recovery that drives
 * it both need the identical fake remote, and two copies would drift into
 * disagreeing about what a remote path even looks like.
 */
function offsiteRcloneStub(string $scratch): string
{
    return writeExecutable($scratch.'/bin/rclone', <<<'BASH'
#!/usr/bin/env bash
set -uo pipefail
printf '%s\n' "rclone $*" >> "${RGTEST_RCLONE_LOG}"

# rclone --config X copy SOURCE DEST [flags...]
# rclone --config X copyto SOURCE_FILE DEST_FILE [flags...]
source_path=""
dest_path=""
seen_copy=false
copy_verb=""
positional=0
while [[ $# -gt 0 ]]; do
    case "$1" in
        copy|copyto) seen_copy=true; copy_verb="$1"; shift ;;
        --config) shift 2 ;;
        # `--stats 10s` takes a value; every other flag rclone is given here
        # is a bare switch. Counting positionals rather than taking "the last
        # bare token" is what keeps a flag value out of the destination path.
        --stats) shift 2 ;;
        --*) shift ;;
        *)
            if [[ "${seen_copy}" == true ]] && (( positional < 2 )); then
                if (( positional == 0 )); then source_path="$1"; else dest_path="$1"; fi
                positional=$(( positional + 1 ))
            fi
            shift
            ;;
    esac
done

[[ "${seen_copy}" == true ]] || exit 1

# A relative destination means the argument parsing above mistook a flag
# VALUE for a path — which would silently copy a backup into whatever
# directory the test runner happened to be in. Fail loudly instead.
[[ "${dest_path}" == /* ]] || {
    printf 'ERROR: stub refuses a relative destination: %s\n' "${dest_path}" >&2
    exit 1
}

local_source="${RGTEST_REMOTE_ROOT}/${source_path}"

if [[ "${copy_verb}" == copyto ]]; then
    # One object to one local file, exactly as B2 answers copyto: a missing
    # object is an error, never an empty file.
    if [[ ! -f "${local_source}" ]]; then
        printf 'ERROR: remote object not found: %s\n' "${source_path}" >&2
        exit 1
    fi

    cp "${local_source}" "${dest_path}"
    exit $?
fi

if [[ ! -d "${local_source}" ]]; then
    printf 'ERROR: remote directory not found: %s\n' "${source_path}" >&2
    exit 1
fi

cp -a "${local_source}/." "${dest_path}/"
BASH);
}

/*
|--------------------------------------------------------------------------
| Host recovery fixtures
|--------------------------------------------------------------------------
|
| A recovery starts where a restore cannot: on a PREPARED but EMPTY target —
| the PRE_DEPLOY state Prepare Host produces, with no current, no previous, no
| releases, an empty database and a storage root whose `app` tree does not
| exist yet because the host layout leaves Laravel's descendants to the
| deployment pipeline.
*/

/**
 * The environment file a prepared host carries, and — byte for byte — the
 * `environment.env` its backup must contain. The recovery refuses on any
 * difference, so a fixture that let the two drift would exercise the refusal
 * instead of the recovery.
 */
function preparedEnvironmentContents(array $options = []): string
{
    return implode("\n", [
        'APP_ENV=staging',
        'DB_CONNECTION=pgsql',
        'DB_HOST=127.0.0.1',
        'DB_PORT=5432',
        'DB_DATABASE='.($options['database'] ?? 'parity_db'),
        'DB_USERNAME='.($options['role'] ?? 'parity_app'),
        'DB_PASSWORD=s3cr3t-not-logged',
        '',
    ]);
}

/**
 * A prepared, EMPTY replacement target: exactly what prepare-host leaves
 * behind, and nothing a deployment would have added.
 */
function preparedTargetTreeFixture(string $scratch, array $options = []): string
{
    $root = $scratch.'/target';

    mkdir($root.'/releases', 0o755, true);
    mkdir($root.'/shared/storage', 0o755, true);
    mkdir($root.'/locks', 0o755, true);
    mkdir($root.'/deployments', 0o755, true);
    mkdir($root.'/incoming', 0o755, true);

    file_put_contents($root.'/shared/.env', $options['environment'] ?? preparedEnvironmentContents($options));

    // The host layout stops at shared/storage: shared/storage/app is created
    // by the first deployment, and its absence is the normal prepared shape.
    if (($options['storage_app'] ?? false) === true) {
        mkdir($root.'/shared/storage/app', 0o2710, true);
    }

    return $root;
}

/**
 * The prepare-host stub a recovery runs its own prepared-host verification
 * through. Records its argv, and fails on demand so the "this machine is not
 * prepared" refusal can be exercised without a real bootstrap.
 */
function installFakePrepareHost(string $scratch): string
{
    touch($scratch.'/prepare-host.log');

    return writeExecutable($scratch.'/bin/prepare-host-stub', <<<'BASH'
#!/usr/bin/env bash
set -uo pipefail
printf '%s
' "prepare-host $*" >> "${RGTEST_PREPARE_HOST_LOG}"
[[ "${RGTEST_PREPARE_HOST_EXIT:-0}" == 0 ]] || {
    printf 'SLICE bootstrap — FAIL
' >&2
    exit "${RGTEST_PREPARE_HOST_EXIT}"
}
printf 'TARGET PREPARED: YES
'
BASH);
}

/**
 * A real offsite remote for the recovery to download from: one backup, in the
 * exact layout the fixed remote path composes, whose environment.env matches
 * the prepared host's shared/.env byte for byte.
 */
function recoveryOffsiteBackupFixture(string $scratch, string $backupId = '20260115-023000', array $options = []): string
{
    $remoteRoot = $scratch.'/remote/rateguru-b2:rateguru-database-backups/rateguru/parity';
    @mkdir($remoteRoot, 0o755, true);

    // A clean-host recovery requires a schema 3 backup — the one that carries
    // the recovery material Prepare Host was fed — so that is what a recovery
    // fixture is unless a test asks for an older one on purpose.
    return buildBackupFixture($remoteRoot, $backupId, array_merge([
        'environment' => preparedEnvironmentContents(),
        'schema' => 3,
    ], $options));
}

/**
 * The host-scope logical names of a production parity-target: it has no
 * committed vhost of its own, so its host scope is the shared mail-capture
 * vhosts' material alone, in the order the prerequisite table lists it.
 *
 * @return list<string>
 */
function recoveryMaterialProductionNames(): array
{
    return ['mail-basic-auth', 'mail-tls-certificate', 'mail-tls-private-key', 'mail-nginx-tls-options', 'mail-tls-dhparams'];
}

/**
 * A schema 4 offsite backup of an active production parity-target, whose mail
 * goes out signed (parityRegistryFixture with environment_class production):
 * its recovery material carries the production host scope and KEY as
 * mail-dkim-private-key, and its manifest records KEY's public fingerprint.
 * MANIFEST overrides and MEMBERS (logical name => content, or null to drop
 * one) let a test make any part of it wrong.
 *
 * @param  array<string, mixed>  $manifest
 * @param  array<string, string|null>  $members
 */
function recoveryOffsiteSignedBackupFixture(string $scratch, string $keyPath, array $manifest = [], array $members = [], string $backupId = '20260115-023000'): string
{
    $material = [];

    foreach (recoveryMaterialProductionNames() as $name) {
        $material[$name] = "material-{$name}-never-logged\n";
    }

    $material['mail-dkim-private-key'] = File::get($keyPath);

    foreach ($members as $name => $content) {
        if ($content === null) {
            unset($material[$name]);
        } else {
            $material[$name] = $content;
        }
    }

    return recoveryOffsiteBackupFixture($scratch, $backupId, [
        'manifest' => backupManifestFixture(array_merge([
            'manifest_schema_version' => 4,
            'environment' => 'production',
            'dkim_public_key_sha256' => dkimPublicKeySha256($keyPath),
        ], $manifest)),
        'recovery_material' => $material,
    ]);
}

/**
 * Every override a recover-host invocation needs on top of infraScriptEnv:
 * the four backup primitives it drives (patched, so they run without root),
 * the prepare-host verification it delegates to, the fake offsite remote, and
 * the per-database row counts that make "empty" and "restored" distinguishable.
 *
 * @return array<string, string>
 */
function recoveryEnv(string $scratch): array
{
    @mkdir($scratch.'/pg/tables', 0o755, true);
    @mkdir($scratch.'/pg/migrations', 0o755, true);

    [$registryPath, $targetsPath] = parityRegistryFixture($scratch);

    return recoveryMaterialPrerequisitesEnv($scratch, $registryPath, $targetsPath) + [
        'RATEGURU_RECOVERY_HISTORY_ROOT' => $scratch.'/recoveries',
        // The recovery outbound hold: its one definition, where it lives on
        // the simulated machine and the owner it is judged against; and the
        // reviewed mail routing that says whether the target's mail goes out
        // directly — the mail world's own judge and policy, beside the patched
        // targets that accept this scratch registry.
        'RATEGURU_RECOVERY_OUTBOUND_HOLD_LIBRARY' => infraScript('recovery-outbound-hold'),
        'RATEGURU_RECOVER_OUTBOUND_HOLD_DIR' => recoveryOutboundHoldDir($scratch),
        'RATEGURU_RECOVER_OUTBOUND_HOLD_OWNER' => trim((string) shell_exec('id -un')),
        'RATEGURU_RECOVER_MAIL_ROUTING_CLI' => $scratch.'/prereq-bundle-bin/mail-routing',
        'RATEGURU_RECOVER_MAIL_ROUTING_POLICY' => $scratch.'/prereq-checkout/infrastructure/config/mail-routing.json',
        'RATEGURU_RECOVER_PREPARE_HOST_BIN' => $scratch.'/bin/prepare-host-stub',
        'RATEGURU_RECOVER_SUPERVISOR_CONF_D' => $scratch.'/supervisor-conf.d',
        'RGTEST_PREPARE_HOST_LOG' => $scratch.'/prepare-host.log',

        'RATEGURU_RESTORE_FETCH_BACKUP_BIN' => patchedInfraScript($scratch, 'fetch-backup'),
        'RATEGURU_RESTORE_VERIFY_BACKUP_BIN' => patchedInfraScript($scratch, 'verify-backup'),
        'RATEGURU_RESTORE_DATABASE_BIN' => patchedInfraScript($scratch, 'restore-database'),
        'RATEGURU_RESTORE_STORAGE_BIN' => patchedInfraScript($scratch, 'restore-storage'),

        'RATEGURU_RCLONE_BIN' => $scratch.'/bin/rclone',
        'RATEGURU_RCLONE_CONFIG' => $scratch.'/rclone.conf',
        'RGTEST_RCLONE_LOG' => $scratch.'/rclone.log',
        'RGTEST_REMOTE_ROOT' => $scratch.'/remote',

        'RGTEST_PG_TABLE_COUNTS' => $scratch.'/pg/tables',
        'RGTEST_PG_MIGRATION_COUNTS' => $scratch.'/pg/migrations',
    ];
}

/** The recovery guard document, or null when the target carries none. */
function recoveryGuard(string $scratch): ?array
{
    $path = $scratch.'/run/recoveries/parity-target/recovery-guard';

    return File::exists($path) ? json_decode(File::get($path), true) : null;
}

/** @return array<string, mixed> */
function recoveryOperationState(string $scratch, string $operationId): array
{
    return json_decode(File::get($scratch.'/run/recoveries/parity-target/'.$operationId.'/state.json'), true);
}

/** @return array<string, string> */
function targetRuntimeEnv(string $scratch): array
{
    return [
        'RGTEST_SUPERVISOR_LOG' => $scratch.'/supervisor.log',
        'RGTEST_SUPERVISOR_STATE' => $scratch.'/supervisor-state',
        'RGTEST_SUPERVISOR_SECOND_STATE' => $scratch.'/supervisor-second-state',
        // Its EXISTENCE means "this group is not loaded in the running
        // Supervisor"; no file, no change to any other test.
        'RGTEST_SUPERVISOR_GROUP_ABSENT' => $scratch.'/supervisor-group-absent',
        'RGTEST_PHP_LOG' => $scratch.'/php.log',
        'RGTEST_MAINTENANCE_FLAG' => $scratch.'/target/shared/storage/framework/down',
        'RGTEST_BACKUP_LOG' => $scratch.'/backup.log',
        'RGTEST_BACKUP_TEMPLATE' => $scratch.'/emergency-template',
        'RGTEST_BACKUP_NAMESPACE_ROOT' => $scratch.'/backups/parity',
        'RGTEST_RESTORE_TEST_LOG' => $scratch.'/restore-test.log',
        'RGTEST_HEALTH_CHECK_LOG' => $scratch.'/health-check.log',
        'RGTEST_PGREP_LOG' => $scratch.'/pgrep.log',
        'RATEGURU_RESTORE_PGREP_BIN' => $scratch.'/bin/pgrep',
        'RATEGURU_RESTORE_KILL_BIN' => $scratch.'/bin/kill',
        'RATEGURU_RESTORE_SUPERVISORCTL_BIN' => $scratch.'/bin/supervisorctl',
        'RATEGURU_RESTORE_BACKUP_BIN' => $scratch.'/bin/backup-stub',
        'RATEGURU_RESTORE_RESTORE_TEST_BIN' => $scratch.'/bin/restore-test-stub',
        'RATEGURU_RESTORE_HEALTH_CHECK_BIN' => $scratch.'/bin/health-check-stub',
        'RATEGURU_RESTORE_QUEUE_WAIT_ATTEMPTS' => '3',
        'RATEGURU_RESTORE_QUEUE_RETRY_DELAY' => '0',
        'RATEGURU_RESTORE_SCHEDULER_WAIT_ATTEMPTS' => '3',
        'RATEGURU_RESTORE_SCHEDULER_RETRY_DELAY' => '0',
    ];
}

// =============================================================================
// GitHub Actions job gating
// =============================================================================

/**
 * Tokenize one GitHub Actions expression.
 *
 * @return list<array{kind: string, value: string}>
 */
function githubExpressionTokens(string $expression): array
{
    $source = trim($expression);

    if (preg_match('/^\$\{\{(.*)\}\}$/s', $source, $matches) === 1) {
        $source = trim($matches[1]);
    }

    $tokens = [];
    $length = strlen($source);
    $offset = 0;

    while ($offset < $length) {
        $character = $source[$offset];

        if (ctype_space($character)) {
            $offset++;

            continue;
        }

        // Single-quoted string, with '' as the escape for a literal quote.
        if ($character === "'") {
            $offset++;
            $literal = '';

            while ($offset < $length) {
                if ($source[$offset] === "'") {
                    if (($source[$offset + 1] ?? '') === "'") {
                        $literal .= "'";
                        $offset += 2;

                        continue;
                    }

                    $offset++;
                    break;
                }

                $literal .= $source[$offset];
                $offset++;
            }

            $tokens[] = ['kind' => 'string', 'value' => $literal];

            continue;
        }

        foreach (['&&', '||', '==', '!='] as $operator) {
            if (substr($source, $offset, 2) === $operator) {
                $tokens[] = ['kind' => 'operator', 'value' => $operator];
                $offset += 2;

                continue 2;
            }
        }

        if ($character === '!' || $character === '(' || $character === ')') {
            $tokens[] = ['kind' => 'operator', 'value' => $character];
            $offset++;

            continue;
        }

        // A path or a function name. Job identifiers carry hyphens, so a
        // hyphen is part of a name here and never a minus: these expressions
        // do no arithmetic.
        if (preg_match('/[A-Za-z_][A-Za-z0-9_.\-]*/A', $source, $matches, 0, $offset) === 1) {
            $tokens[] = ['kind' => 'name', 'value' => $matches[0]];
            $offset += strlen($matches[0]);

            continue;
        }

        throw new RuntimeException("unsupported character '{$character}' at offset {$offset} of: {$expression}");
    }

    return $tokens;
}

/**
 * Evaluate one GitHub Actions expression against a context, and return the
 * value it produces — a string, or a bool for the status functions.
 *
 * The subset is the one job gates are written in: `&&`, `||`, `!`, `==`, `!=`,
 * parentheses, single-quoted strings, the four status functions, and property
 * paths under `needs`. `&&` and `||` return an OPERAND rather than a boolean,
 * exactly as GitHub does, because that is what makes an empty-string operand
 * behave the way it does in a real run.
 *
 * @param  array{needs?: array<string, array{result?: string, outputs?: array<string, string>}>, always?: bool, cancelled?: bool, success?: bool, failure?: bool}  $context
 */
function githubExpressionValue(string $expression, array $context): bool|string
{
    $tokens = githubExpressionTokens($expression);
    $position = 0;

    $peek = static function () use (&$tokens, &$position): ?array {
        return $tokens[$position] ?? null;
    };

    $truthy = static function (bool|string $value): bool {
        // GitHub coerces a string to a boolean by emptiness, and the empty
        // string is exactly what an undeclared `needs.<job>` produces.
        return is_bool($value) ? $value : $value !== '';
    };

    $parseOr = null;

    $parsePrimary = function () use (&$peek, &$position, &$parseOr, $context, $expression): bool|string {
        $token = $peek();

        if ($token === null) {
            throw new RuntimeException("expression ends early: {$expression}");
        }

        if ($token['kind'] === 'operator' && $token['value'] === '(') {
            $position++;
            $value = $parseOr();

            $closing = $peek();

            if ($closing === null || $closing['value'] !== ')') {
                throw new RuntimeException("unbalanced parentheses in: {$expression}");
            }

            $position++;

            return $value;
        }

        if ($token['kind'] === 'string') {
            $position++;

            return $token['value'];
        }

        if ($token['kind'] !== 'name') {
            throw new RuntimeException("unexpected '{$token['value']}' in: {$expression}");
        }

        $position++;
        $name = $token['value'];

        $next = $peek();

        if ($next !== null && $next['kind'] === 'operator' && $next['value'] === '(') {
            $position++;

            $closing = $peek();

            if ($closing === null || $closing['value'] !== ')') {
                throw new RuntimeException("only zero-argument functions are supported: {$expression}");
            }

            $position++;

            if (! array_key_exists($name, $context)) {
                throw new RuntimeException("the scenario does not say what {$name}() is: {$expression}");
            }

            return (bool) $context[$name];
        }

        // `needs.<job>.result` and `needs.<job>.outputs.<name>`. Anything a
        // scenario has no value for is the empty string, which is what GitHub
        // produces for an unset output and for a job that is not needed.
        $path = explode('.', $name);

        $value = $context;

        foreach ($path as $segment) {
            if (! is_array($value) || ! array_key_exists($segment, $value)) {
                return '';
            }

            $value = $value[$segment];
        }

        return is_array($value) ? '' : (string) $value;
    };

    $parseUnary = function () use (&$peek, &$position, &$parseUnary, $parsePrimary, $truthy): bool|string {
        $token = $peek();

        if ($token !== null && $token['kind'] === 'operator' && $token['value'] === '!') {
            $position++;

            return ! $truthy($parseUnary());
        }

        return $parsePrimary();
    };

    $parseComparison = function () use (&$peek, &$position, $parseUnary): bool|string {
        $left = $parseUnary();

        $token = $peek();

        if ($token !== null && $token['kind'] === 'operator' && in_array($token['value'], ['==', '!='], true)) {
            $position++;
            $right = $parseUnary();

            $equal = is_bool($left) || is_bool($right)
                ? $left === $right
                : (string) $left === (string) $right;

            return $token['value'] === '==' ? $equal : ! $equal;
        }

        return $left;
    };

    $parseAnd = function () use (&$peek, &$position, $parseComparison, $truthy): bool|string {
        $value = $parseComparison();

        while (($token = $peek()) !== null && $token['kind'] === 'operator' && $token['value'] === '&&') {
            $position++;
            $right = $parseComparison();

            // GitHub returns the first falsy operand, or the last one.
            $value = $truthy($value) ? $right : $value;
        }

        return $value;
    };

    $parseOr = function () use (&$peek, &$position, $parseAnd, $truthy): bool|string {
        $value = $parseAnd();

        while (($token = $peek()) !== null && $token['kind'] === 'operator' && $token['value'] === '||') {
            $position++;
            $right = $parseAnd();

            $value = $truthy($value) ? $value : $right;
        }

        return $value;
    };

    $result = $parseOr();

    if ($position !== count($tokens)) {
        throw new RuntimeException("trailing input in: {$expression}");
    }

    return $result;
}

/**
 * Every job a workflow job transitively depends on.
 *
 * @param  array<string, array>  $jobs
 * @return list<string>
 */
function githubJobAncestors(array $jobs, string $job): array
{
    $ancestors = [];
    $queue = (array) data_get($jobs, $job.'.needs', []);

    while ($queue !== []) {
        $name = array_shift($queue);

        if (in_array($name, $ancestors, true)) {
            continue;
        }

        $ancestors[] = $name;

        foreach ((array) data_get($jobs, $name.'.needs', []) as $parent) {
            $queue[] = $parent;
        }
    }

    return $ancestors;
}

/**
 * Run a workflow's job graph on paper and report what each job's `result`
 * would be.
 *
 * The rule this models is the one that is easy to get wrong and expensive to
 * discover in production: a job with no `if:` carries GitHub's implicit
 * `success()`, and at job level that is not "the jobs I need succeeded" — it
 * is "no job anywhere in my ancestry failed or was skipped". A legitimately
 * skipped stage therefore withholds every unconditioned job downstream of it,
 * however many successful jobs stand in between. A job that names its own
 * condition is judged by that condition alone.
 *
 * @param  array  $workflow  the parsed workflow
 * @param  array<string, string>  $outcomes  what a job reports IF it runs; success by default
 * @param  array<string, array<string, string>>  $outputs  outputs by job, for the gates that read them
 * @return array<string, string> each job's result: success, failure, cancelled or skipped
 */
function githubWorkflowJobResults(array $workflow, array $outcomes = [], array $outputs = [], bool $runCancelled = false): array
{
    $jobs = (array) data_get($workflow, 'jobs', []);

    $results = [];
    $pending = array_keys($jobs);

    while ($pending !== []) {
        $progressed = false;

        foreach ($pending as $index => $name) {
            $needs = (array) data_get($jobs, $name.'.needs', []);

            foreach ($needs as $dependency) {
                if (! array_key_exists($dependency, $results)) {
                    continue 2;
                }
            }

            unset($pending[$index]);
            $progressed = true;

            $ancestors = githubJobAncestors($jobs, $name);

            $ancestorsSucceeded = true;
            $ancestorFailed = false;

            foreach ($ancestors as $ancestor) {
                if (($results[$ancestor] ?? '') !== 'success') {
                    $ancestorsSucceeded = false;
                }

                if (($results[$ancestor] ?? '') === 'failure') {
                    $ancestorFailed = true;
                }
            }

            $condition = data_get($jobs, $name.'.if');

            if ($condition === null) {
                $results[$name] = $ancestorsSucceeded ? ($outcomes[$name] ?? 'success') : 'skipped';

                continue;
            }

            $needsContext = [];

            foreach ($needs as $dependency) {
                $result = $results[$dependency] ?? '';

                $needsContext[$dependency] = [
                    'result' => $result,
                    // A job that did not run published nothing. Handing a
                    // skipped job's declared outputs to a downstream gate
                    // would let a scenario pass on a value GitHub would have
                    // delivered as the empty string.
                    'outputs' => $result === 'success' ? ($outputs[$dependency] ?? []) : [],
                ];
            }

            $runs = githubExpressionValue((string) $condition, [
                'needs' => $needsContext,
                'always' => true,
                'cancelled' => $runCancelled,
                'success' => $ancestorsSucceeded,
                'failure' => $ancestorFailed,
            ]);

            $results[$name] = (is_bool($runs) ? $runs : $runs !== '')
                ? ($outcomes[$name] ?? 'success')
                : 'skipped';
        }

        if (! $progressed) {
            throw new RuntimeException('the workflow job graph has a cycle: '.implode(', ', $pending));
        }
    }

    return $results;
}

/**
 * One recovery workflow, parsed and raw.
 *
 * Shared because two files ask about the same two documents from opposite
 * directions: one asserts the policy those workflows implement, the other
 * states the disaster-recovery contract they are one surface of.
 *
 * @return array{0: array, 1: string}
 */
function recoverWorkflow(string $file): array
{
    $path = base_path(".github/workflows/{$file}");

    expect(File::exists($path))->toBeTrue("{$file} is missing");

    $source = File::get($path);

    return [Yaml::parse($source), $source];
}

/**
 * A Socialite user shaped like what the Google or Facebook provider returns,
 * for Socialite::fake(). Every attribute a test does not name gets a stable
 * default, and extra keys (Google's `email_verified` and `hd`) land in the
 * raw provider payload exactly where Socialite puts them.
 *
 * @param  array<string, mixed>  $attributes
 */
function fakeSocialiteUser(array $attributes = []): SocialiteUser
{
    return SocialiteUser::fake(array_merge([
        'id' => 'provider-user-1',
        'nickname' => null,
        'name' => 'Ivan Moroz',
        'email' => 'ivan@example.com',
        'avatar' => null,
    ], $attributes));
}

/**
 * The RSA key pair Google's sign-in tokens are signed with in tests, made once
 * a process (making one takes a moment), with the public half as Google
 * publishes its keys — a JWK under a key ID.
 *
 * @return array{private: OpenSSLAsymmetricKey, jwk: array<string, string>}
 */
function googleSigningKey(string $kid = 'test-key-1'): array
{
    static $keys = [];

    if (! isset($keys[$kid])) {
        $private = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $details = openssl_pkey_get_details($private);
        $encode = fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');

        $keys[$kid] = ['private' => $private, 'jwk' => ['kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'kid' => $kid, 'n' => $encode($details['rsa']['n']), 'e' => $encode($details['rsa']['e'])]];
    }

    return $keys[$kid];
}

/**
 * An ID token as Google's own sign-in button hands the page: signed with the
 * test key, for the test client, about a Gmail address, carrying the nonce
 * given — each claim overridable, null leaving it out.
 *
 * @param  array<string, mixed>  $claims
 */
function googleIdToken(string $nonce, array $claims = [], string $kid = 'test-key-1'): string
{
    $claims = array_filter([
        'iss' => 'https://accounts.google.com',
        'aud' => 'testing-google-client-id',
        'azp' => 'testing-google-client-id',
        'sub' => 'google-subject-1',
        'email' => 'tapper@gmail.com',
        'email_verified' => true,
        'name' => 'Tap Per',
        'nonce' => $nonce,
        'iat' => now()->getTimestamp(),
        'exp' => now()->addHour()->getTimestamp(),
        ...$claims,
    ], fn (mixed $value): bool => $value !== null);

    return JWT::encode($claims, googleSigningKey($kid)['private'], 'RS256', $kid);
}

/** The nonce the session gave its pages, as the page hands it to Google's sign-in button. */
function oneTapNonce(): string
{
    return app(GoogleSignInButton::class)->nonce(session()->driver());
}

/** Google's published signing keys, answered by the faked HTTP client: the test key, or those named. */
function fakeGoogleSigningKeys(string ...$kids): void
{
    Http::fake([
        // A fresh answer each time: a response's body is read once.
        GoogleIdTokenVerifier::KEYS_URL => fn () => Http::response(['keys' => array_map(fn (string $kid): array => googleSigningKey($kid)['jwk'], $kids === [] ? ['test-key-1'] : $kids)], 200, ['Cache-Control' => 'public, max-age=19000']),
    ]);
}

/** Where every connect and disconnect lands: the profile's Connected accounts card. */
function connectedAccountsUrl(): string
{
    return route('profile.edit').'#connected-accounts';
}

/**
 * Signs in as $user, confirms it is them (RecentConfirmation) and presses
 * Connect for $provider on the Connected accounts card — the only start that
 * lets a later callback attach an identity to a signed-in account. Returns
 * the test case for the callback.
 */
function startConnectingProvider(User $user, string $provider): TestCase
{
    $test = test()->actingAs($user)->withSession(recentlyConfirmedSession());
    $test->post(route('profile.connected-accounts.store', ['provider' => $provider]))->assertRedirect();

    return $test;
}

/** Makes every mail fail to send, as a mail server that is down does. */
function useFailingMailServer(): void
{
    Mail::extend('failing', fn () => new class extends AbstractTransport
    {
        protected function doSend(SentMessage $message): void
        {
            throw new TransportException('The mail server is down.');
        }

        public function __toString(): string
        {
            return 'failing';
        }
    });
    config(['mail.mailers.failing' => ['transport' => 'failing'], 'mail.default' => 'failing']);
}

/**
 * Switches Google and Facebook sign-in on or off in Project settings, as an
 * administrator does.
 *
 * @param  array<string, bool>  $providers
 */
function switchSignInProviders(array $providers): void
{
    (ProjectSettings::query()->find(1) ?? ProjectSettings::factory()->create())
        ->update(['sign_in_providers' => $providers]);
    app(ProjectSettingsManager::class)->flush();
}

/**
 * The session of someone who confirmed a moment ago that they hold the
 * account (RecentConfirmation): the changes that ask for that proof go
 * through with it.
 *
 * @return array<string, int>
 */
function recentlyConfirmedSession(): array
{
    return [RecentConfirmation::SESSION_KEY => now()->getTimestamp()];
}

/**
 * The callback URL a provider redirects back to, carrying the query a
 * completed consent produces. Override or add parameters through $query —
 * an OAuth `error`, or `code => null` for a callback without a code.
 *
 * @param  array<string, string|null>  $query
 */
function socialCallbackUrl(string $provider, array $query = []): string
{
    $query = array_filter(
        array_merge(['code' => 'fake-authorization-code', 'state' => 'fake-state'], $query),
        static fn (?string $value): bool => $value !== null,
    );

    return '/auth/'.$provider.'/callback?'.http_build_query($query);
}

/**
 * The marker fields the authentication modal adds to a login, registration
 * or reset-link post — and to a provider link — so a test can act "from the
 * modal, opened on this page".
 *
 * @return array{_auth_surface: string, _auth_mode: string, _auth_return_to: string}
 */
function authModalFields(string $mode, string $returnTo = '/'): array
{
    return [
        '_auth_surface' => 'modal',
        '_auth_mode' => $mode,
        '_auth_return_to' => $returnTo,
    ];
}

/**
 * Return paths the modal's marker field must never be allowed to follow:
 * every one of them has to end on the safe fallback instead.
 */
dataset('hostile return paths', [
    'absolute https' => ['https://evil.example'],
    'absolute http' => ['http://evil.example/posts/1'],
    'protocol relative' => ['//evil.example'],
    'backslash pair' => ['\\\\evil.example'],
    'slash then backslash' => ['/\\evil.example'],
    'javascript scheme' => ['javascript:alert(1)'],
    'data scheme' => ['data:text/html,<script>alert(1)</script>'],
    'header injection' => ["/posts/1\r\nLocation: https://evil.example"],
    'relative path' => ['posts/123'],
]);

/**
 * The authentication modal as the page rendered it, for assertions that must
 * not be satisfied by markup elsewhere on the page.
 */
function authModalElement(string $html): DOMElement
{
    $document = new DOMDocument;
    @$document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);

    $node = (new DOMXPath($document))->query('//*[@data-testid="auth-modal-root"]')->item(0);

    expect($node)->toBeInstanceOf(DOMElement::class, 'the page rendered no authentication modal');

    return $node;
}

/**
 * Asserts that a Livewire component refuses to mount because the model it
 * was asked for does not exist for this visitor.
 *
 * What a refusal looks like depends on Livewire's test harness, not on the
 * component: it reports a missing model as a 404 response, where releases
 * before 4.4.7 let the ModelNotFoundException itself through. Both are the
 * same refusal, and a visitor sees a 404 page either way.
 *
 * @param  class-string  $component
 * @param  array<string, mixed>  $parameters
 */
function expectLivewireModelNotFound(string $component, array $parameters): void
{
    try {
        Livewire::test($component, $parameters)->assertNotFound();
    } catch (ModelNotFoundException $exception) {
        expect($exception)->toBeInstanceOf(ModelNotFoundException::class);
    }
}

/** A rendered page as a DOM document, its markup read as UTF-8 and its errors ignored. */
function pageDocument(string $html): DOMDocument
{
    $document = new DOMDocument;
    @$document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);

    return $document;
}

/**
 * The sign-in screen's first step in a browser: the email typed, Continue
 * pressed, and the screen on the step the email needs — `password`,
 * `register` or `provider` — once the server has answered. The screen is the
 * dialog's (`modal`) or a standalone page's (`page`).
 */
function continueWithEmail(mixed $page, string $email, string $step, string $surface = 'modal'): mixed
{
    $page->type('[data-testid="'.$surface.'-email-first-email"]', $email)
        ->click('[data-testid="'.$surface.'-email-first-continue"]');

    waitForScript($page, "document.querySelector('[data-testid=\"{$surface}-email-first\"]').dataset.emailFirstStep", $step);

    return $page;
}

/**
 * Waits for the page to reach a state instead of guessing how long that takes.
 *
 * A fixed pause is a bet on the speed of the machine: fine on a laptop, lost
 * on a CI runner that is busy with the rest of the suite. This polls the
 * expression until it evaluates to the expected value, and fails with the
 * last value it saw when the time runs out.
 *
 * A script that throws because what it reads is not there yet, Alpine before
 * it has loaded say, is not ready rather than failed: the browser plugin gives
 * up on one after its own five seconds, which a busy runner can outlast.
 */
function waitForScript(mixed $page, string $expression, mixed $expected = true, float $timeoutSeconds = 10.0): void
{
    $deadline = microtime(true) + $timeoutSeconds;
    $actual = null;
    $scriptError = null;

    do {
        try {
            $actual = $page->script($expression);
            $scriptError = null;
        } catch (ExpectationFailedException $failure) {
            if (preg_match('/^(?:Reference|Type)Error: /', $failure->getMessage()) !== 1) {
                throw $failure;
            }

            $scriptError = strtok($failure->getMessage(), "\n");
        }

        if ($scriptError === null && $actual === $expected) {
            break;
        }

        // Short, because every wait ends up to one interval after the state is
        // reached, and a suite waits a few hundred times.
        browserTestPause(0.025);
    } while (microtime(true) < $deadline);

    $outcome = "[{$expression}] did not become ".var_export($expected, true)." within {$timeoutSeconds}s";

    if ($scriptError !== null || $actual !== $expected) {
        $outcome .= waitForScriptDiagnosis($page);
    }

    expect($scriptError)->toBeNull("{$outcome}: {$scriptError}");
    expect($actual)->toBe($expected, $outcome);
}

/**
 * Nothing when the page is no wider than the screen; otherwise how much wider,
 * the elements that reach furthest past its right edge (by test id, or tag and
 * first classes), and a screenshot under tests/Browser/Screenshots, which CI
 * uploads when the job fails — so a page too wide on another machine names
 * what pushed it, not only that something did.
 */
function pageWiderThanScreen(mixed $page): string
{
    // A page a form's redirect has just brought in is measured once it has loaded, as a visitor first sees it, not
    // with half its styles. The site's own are in the page (App\Support\Assets\InlineStyles); a stylesheet it still
    // links (the administration's, or any through Vite's dev server) arrives after the DOM, and a browser paints the
    // page only once it has.
    waitForScript($page, "document.readyState === 'complete' && [...document.querySelectorAll('link[rel=\"stylesheet\"]')].every(link => link.sheet)", true, 10.0);

    $wider = (string) $page->script(<<<'JS'
        (() => {
            const screen = window.innerWidth;
            const page = document.documentElement.scrollWidth;
            if (page <= screen) return '';
            const past = [];
            for (const element of document.querySelectorAll('body *')) {
                const box = element.getBoundingClientRect();
                if (box.width === 0 || box.right <= screen + 0.5) continue;
                const id = element.getAttribute('data-testid');
                const classes = typeof element.className === 'string' ? element.className.trim().split(/\s+/).filter(Boolean).slice(0, 3) : [];
                past.push([Math.round(box.right), id ? `[data-testid=${id}]` : [element.tagName.toLowerCase(), ...classes].join('.')]);
            }
            past.sort((a, b) => b[0] - a[0]);
            const widest = [...document.querySelectorAll('body *')].reduce((best, element) => element.getBoundingClientRect().right > (best?.getBoundingClientRect().right ?? 0) ? element : best, null);
            const style = (element) => {
                const computed = getComputedStyle(element);
                return `${element.tagName.toLowerCase()} width ${computed.width}, min-width ${computed.minWidth}, transform ${computed.transform}, animation ${computed.animationName}, display ${computed.display}, overflow-x ${computed.overflowX}`;
            };
            // The page's own top-level blocks, where they stand now: what sits beside or pushes the rest.
            const boxes = [...document.body.querySelectorAll(':scope > *, :scope > * > *')].filter(element => element.getBoundingClientRect().width > 0)
                .slice(0, 12).map(element => {
                    const box = element.getBoundingClientRect();
                    const id = element.getAttribute('data-testid') || element.id;
                    const name = id ? `#${id}` : [element.tagName.toLowerCase(), ...(typeof element.className === 'string' ? element.className.trim().split(/\s+/).filter(Boolean).slice(0, 2) : [])].join('.');
                    return `${name} ${Math.round(box.left)}–${Math.round(box.right)} ${getComputedStyle(element).position}`;
                });
            return `${page}px wide on a ${screen}px screen: ` + past.slice(0, 8).map(([right, name]) => `${name} to ${right}px`).join('; ')
                + (widest ? `; widest is ${style(widest)}; its parent ${style(widest.parentElement)}` : '')
                + `; body's blocks: ${boxes.join(', ')}; body padding ${getComputedStyle(document.body).padding}, html scrollLeft ${document.documentElement.scrollLeft}`;
        })()
        JS);

    if ($wider === '') {
        return '';
    }

    // Wider for a moment, while something moves in, or for good: measured again as it would settle.
    $widths = [];
    foreach ([100_000, 200_000, 400_000, 800_000] as $wait) {
        usleep($wait);
        $widths[] = $page->script('document.documentElement.scrollWidth');
    }
    $wider .= '; then '.implode(', ', $widths).'px at 0.1, 0.3, 0.7 and 1.5 s';

    try {
        $name = 'wide-'.Str::slug(Str::limit((string) test()->name(), 80, '')).'-'.substr(md5((string) microtime(true)), 0, 6);
        $page->screenshot(true, $name);
        $wider .= "; screenshot tests/Browser/Screenshots/{$name}.png";
    } catch (Throwable) {
        // The widths above already say what is too wide.
    }

    return $wider;
}

/**
 * What a page that never reached its state can still tell about itself, for
 * waitForScript()'s failure: which of the site's scripts and stylesheets never
 * loaded (watchBrowserJavaScriptErrors() keeps them on the page), and a
 * screenshot under tests/Browser/Screenshots, which CI uploads when the job
 * fails. Nothing it reads can hide the failure it explains.
 */
function waitForScriptDiagnosis(mixed $page): string
{
    $diagnosis = '';

    try {
        $failed = $page->script("(window.__rgFailedLoads ?? []).join(', ')");
        $diagnosis .= is_string($failed) && $failed !== '' ? "; never loaded: {$failed}" : '; every script and stylesheet loaded';
    } catch (Throwable) {
        $diagnosis .= '; the page could not be read';
    }

    try {
        $name = 'wait-'.Str::slug(Str::limit((string) test()->name(), 80, '')).'-'.substr(md5((string) microtime(true)), 0, 6);
        $page->screenshot(true, $name);
        $diagnosis .= "; screenshot tests/Browser/Screenshots/{$name}.png";
    } catch (Throwable) {
        // A page that cannot be drawn is already said by the failure itself.
    }

    return $diagnosis;
}

/**
 * Submits a modal form and waits until the server's answer has replaced the
 * page. A failed submission comes back to the very same URL with the dialog
 * open again, so the URL and the dialog cannot tell the two pages apart: a
 * marker on window can, because only the old document carries it.
 */
function submitAndWaitForNewPage(mixed $page, string $submit): mixed
{
    return clickAndWaitForNewPage($page, $submit);
}

/**
 * Presses what loads another page — a plain link, a form's button — and waits
 * until that page has loaded whole, its scripts run. Its styles come in the
 * page itself, so it is on screen, buttons and all, before those buttons
 * listen: a press as soon as the address has changed can be lost.
 */
function clickAndWaitForNewPage(mixed $page, string $selector): mixed
{
    $page->script('window.__rgPageBeforeSubmit = true');
    $page->click($selector);

    waitForScript($page, 'window.__rgPageBeforeSubmit !== true && document.readyState === "complete"');

    return $page;
}

/**
 * Presses a button the page answers by itself: waits for what the answer brings
 * and proves that no new page came with it. A value on window survives only as
 * long as the document does.
 */
function pressAndStayOnThePage(mixed $page, string $button, string $brings): mixed
{
    $page->script('window.__rgSameDocument = true');
    $page->click($button);

    waitForScript($page, $brings, true);
    expect($page->script('window.__rgSameDocument === true'))->toBeTrue();

    return $page;
}

/**
 * Opens the upload form from the header and returns once the server has
 * answered the opening. Opening asks the server to reset the form, and
 * Livewire sends that request a few milliseconds after the click with every
 * field changed by then: a value typed first — as Playwright types, at once —
 * goes along, is reset, and comes back wiped. No one types that fast; a test
 * waits instead.
 */
function openUploadForm(mixed $page): mixed
{
    $page->script("() => { window.__rgUploadFormAnswers = 0; Livewire.interceptMessage(({ message, onFinish }) => message.component.name === 'feed.upload-post-form' && onFinish(() => window.__rgUploadFormAnswers++)); return true; }");
    $page->click('[data-testid="open-upload-button"]');

    waitForScript($page, 'window.__rgUploadFormAnswers > 0');

    return $page;
}

/**
 * A script that makes the page's next Livewire call to this method fail on its
 * way, as a dropped connection would, and lets every other request through: a
 * page sends others meanwhile (its traffic signals), which a blanket failure
 * would catch instead.
 */
function failNextLivewireCall(string $method): string
{
    return <<<JS
        (() => {
            const send = window.fetch;
            window.fetch = (input, init = {}) => {
                const url = String(input?.url ?? input);
                if (url.includes('/livewire') && String(init.body ?? '').includes('"method":"{$method}"')) {
                    window.fetch = send;
                    return Promise.reject(new TypeError('offline'));
                }
                return send(input, init);
            };
        })()
    JS;
}

/**
 * Closes a page dialog with Escape and waits until it is gone. Alpine attaches
 * its own handler to a closing transition's promise only on the next frame: a
 * dialog opened again before then cancels that transition and rejects the
 * promise unhandled (`{isFromCancelledTransition: true}`, which the JavaScript
 * error watcher reports as `[object Object]`), and on a slow runner the next
 * step can come that soon.
 */
function closePageDialog(mixed $page, string $dialog): mixed
{
    $page->keys("{$dialog} [data-testid=\"modal-close\"]", 'Escape');

    waitForScript($page, "document.querySelector('{$dialog} [data-testid=\"modal-close\"]')?.checkVisibility() !== true");

    return $page;
}

/**
 * Opens the header's notification bell and waits until its list is there: the
 * header's bell asks for its list the first time it is opened
 * (NotificationBell::$listShown), so nothing in it can be read the moment it
 * is clicked.
 */
function openNotificationBell(mixed $page): mixed
{
    $page->click('[data-testid="notification-bell"] > button');

    waitForScript($page, "!! document.querySelector('[data-testid=\"notifications-dropdown\"]')?.checkVisibility() && ! document.querySelector('[data-testid=\"notifications-loading\"]')");

    return $page;
}

/**
 * Runs $assertions until they pass, and lets their last failure through once
 * $timeoutSeconds have gone by — waitForScript() for a state that is easier to
 * say in PHP than in one JavaScript expression.
 *
 * Only for a state the step before produces. An assertion that already held
 * before that step passes at once, before the step has taken effect: what it
 * waits for must be something the page did not show until then.
 */
function eventually(callable $assertions, float $timeoutSeconds = 5.0): mixed
{
    $deadline = microtime(true) + $timeoutSeconds;

    while (true) {
        try {
            return $assertions();
        } catch (AssertionFailedError $failure) {
            if (microtime(true) >= $deadline) {
                throw $failure;
            }

            browserTestPause(0.025);
        }
    }
}

/**
 * Has the browser give up on whatever a test asks of it after so many
 * milliseconds: a click on an element that never appears fails where it is,
 * with a screenshot, instead of holding the suite until its job is stopped.
 * The plugin tries such a click once more, so it takes twice as long.
 *
 * The browser plugin sends its limit in each message's parameters. Playwright
 * reads it from the message's metadata since 1.62 and takes no limit from the
 * parameters, so nothing the plugin asks for ever ends by itself. The limit
 * here is longer than the plugin's own five seconds: the suite has long run
 * without one, and only what would never end is to fail by it.
 *
 * Fixed in the plugin's 5.x, which needs Pest 5, and proposed for its 4.x:
 * https://github.com/pestphp/pest-plugin-browser/pull/292. Once the installed
 * plugin sends the limit in the metadata, this can go.
 */
function limitBrowserActions(int $milliseconds = 30_000): void
{
    // The first test of a process gets here before the plugin has connected; once connected, this does nothing.
    Client::instance()->connectTo(ServerManager::instance()->playwright()->url());

    $held = new ReflectionProperty(Client::class, 'websocketConnection');
    $connection = $held->getValue(Client::instance());

    $held->setValue(Client::instance(), new TimeLimitedPlaywrightConnection(
        $connection instanceof TimeLimitedPlaywrightConnection ? $connection->connection : $connection,
        $milliseconds,
    ));
}

/**
 * Sends every response that cannot have a body (204, 304) with
 * "Connection: close", for the rest of the test.
 *
 * The browser plugin serves the application through amphp/http-server. Its
 * HTTP/1.1 driver frames any response without a Content-Length as chunked,
 * one that cannot have a body included, and writes the terminating chunk after
 * the headers. Chromium takes such a response as complete at its headers and
 * puts the connection back in its pool. When it sends the next request on that
 * connection before those five bytes arrive, the next response reads as
 * starting with them: the navigation ends on Chromium's error page with
 * net::ERR_INVALID_HTTP_RESPONSE, although the server answered it. A response
 * that closes its connection is never chunked, and its connection is never
 * reused.
 *
 * The defect is https://github.com/amphp/http-server/issues/393. Once the
 * installed amphp/http-server no longer chunk-encodes these responses, this
 * can go.
 */
function keepBodilessResponsesOffKeepAliveConnections(Application $app): void
{
    $app['events']->listen(RequestHandled::class, function (RequestHandled $event): void {
        if (in_array($event->response->getStatusCode(), [204, 304], true)) {
            $event->response->headers->set('Connection', 'close');
        }
    });
}

/**
 * Forgets what each request kept, once it is done, for the rest of the test:
 * - the container's scoped instances (TrafficArrival, SignupOrigin, the
 *   project settings, the log context);
 * - Livewire's state, and what the packages that hook into it kept: Filament's
 *   panel origin check, Livewire's persistent middleware.
 *
 * The browser plugin serves every request in this one process and container.
 * It flushes Livewire's state as it starts on a request, then lets its event
 * loop run before handling it. Another request waiting meanwhile, such as a
 * live preview frame's own Livewire update, is handled whole inside that turn.
 *
 * What that request kept was still there for the first one. Filament's
 * ValidatePanelOrigin then compared an admin page's update with the public
 * frame's context and answered 404, which Livewire draws over the page as its
 * error modal. A server that gives each request a process of its own never
 * keeps any of this.
 *
 * Forgotten as the request terminates, after its terminable middleware and
 * deferred callbacks, as Octane does. What each request sets again for itself
 * stays as the last one left it: the current panel and tenant, the auth
 * guard's user, the URL generator.
 */
function forgetRequestStateAfterEachRequest(Application $app): void
{
    $app->terminating(function () use ($app): void {
        Livewire::flushState();
        $app->forgetScopedInstances();
    });
}

/**
 * Collects every uncaught JavaScript error, unhandled promise rejection and
 * console.error() call of any page served to the browser, for the rest of the
 * test. Alpine and Livewire report what they catch through console.error(),
 * and the suite is clean of it, so it counts as a failure as well.
 *
 * The browser plugin's own assertNoJavaScriptErrors() reads one page's record:
 * a navigation starts a new one, a test has to remember to ask, and an
 * unhandled rejection never makes it into the record at all. This works from
 * the server's side instead. Every HTML page the application under test sends
 * — it runs in this process — gets a small reporter at the top of its <head>,
 * which posts each error to a route that exists only for this test.
 *
 * @return ArrayObject<string, array<string, string>>
 */
function watchBrowserJavaScriptErrors(Application $app): ArrayObject
{
    $errors = new ArrayObject;

    // Keyed by the report's own ID: a report resent as a beacon after its fetch
    // was cut short by a navigation may arrive twice, and counts once.
    $app['router']->post('__browser-test/javascript-errors', function (Request $request) use ($errors) {
        $errors[(string) $request->input('id')] = array_map('strval', $request->only(['kind', 'message', 'source', 'page']));

        return response()->noContent();
    });

    $reporter = <<<'HTML'
        <script>
        (() => {
            const endpoint = '/__browser-test/javascript-errors';

            // A report that does not get through is not dropped. A refused or
            // failed fetch is sent again as a beacon, which the browser
            // delivers even while the page unloads; what neither can send is
            // kept on the page, where a debugging session can find it.
            const report = (kind, message, source) => {
                const body = JSON.stringify({ id: crypto.randomUUID(), kind, message: String(message), source: String(source ?? ''), page: location.pathname + location.search });
                const resend = () => {
                    if (! navigator.sendBeacon(endpoint, new Blob([body], { type: 'application/json' }))) {
                        (window.__rgUndeliveredJavaScriptErrors ??= []).push(body);
                    }
                };

                fetch(endpoint, { method: 'POST', keepalive: true, headers: { 'Content-Type': 'application/json' }, body })
                    .then((response) => response.ok || resend(), resend);
            };

            window.addEventListener('error', (event) => report('error', event.message, `${event.filename}:${event.lineno}:${event.colno}`));

            // A script or stylesheet of this site that never loaded — a request
            // the network dropped — named for what it is: the ReferenceErrors
            // that follow it would not say which file was missing. A failed
            // load does not bubble, so it is caught on its way down; it is
            // also kept on the page for waitForScript() to read when it gives up.
            window.addEventListener('error', (event) => {
                const target = event.target;
                const url = target instanceof HTMLScriptElement ? target.src : (target instanceof HTMLLinkElement && target.rel === 'stylesheet' ? target.href : '');

                if (url !== '' && new URL(url, location.href).origin === location.origin) {
                    (window.__rgFailedLoads ??= []).push(url);
                    report('failed load', 'did not load', url);
                }
            }, true);
            window.addEventListener('unhandledrejection', (event) => report('unhandledrejection', event.reason?.stack ?? event.reason?.message ?? event.reason, ''));

            const consoleError = console.error;
            console.error = (...args) => {
                report('console.error', args.map(String).join(' '), '');
                consoleError.apply(console, args);
            };
        })();
        </script>
        HTML;

    $app['events']->listen(RequestHandled::class, function (RequestHandled $event) use ($reporter): void {
        $response = $event->response;

        if (! str_contains((string) $response->headers->get('Content-Type'), 'text/html')) {
            return;
        }

        // The whole opening tag, attributes included (<head prefix="og: …">),
        // and never <header>.
        $content = (string) $response->getContent();

        if (preg_match('/<head(?=[\s>])[^>]*>/i', $content, $head, PREG_OFFSET_CAPTURE) === 1) {
            $response->setContent(substr_replace($content, $reporter, $head[0][1] + strlen($head[0][0]), 0));
        }
    });

    return $errors;
}

/**
 * Fails the test with every JavaScript error watchBrowserJavaScriptErrors()
 * collected.
 *
 * A report is sent the instant its error happens, but the server only answers
 * while the test lets the event loop run, and the test cannot ask a page what
 * it still has in flight. So this waits until the reports stop coming: at
 * least $quietSeconds with none arriving, and never longer than $maxSeconds.
 *
 * @param  ArrayObject<string, array<string, string>>  $errors
 */
function assertNoBrowserJavaScriptErrors(ArrayObject $errors, float $quietSeconds = 0.075, float $maxSeconds = 1.0): void
{
    $start = microtime(true);
    $seen = count($errors);
    $lastArrival = $start;

    do {
        browserTestPause(0.025);

        if (count($errors) !== $seen) {
            $seen = count($errors);
            $lastArrival = microtime(true);
        }
    } while (microtime(true) - $lastArrival < $quietSeconds && microtime(true) - $start < $maxSeconds);

    $reported = array_map(
        fn (array $error): string => "{$error['kind']} on {$error['page']}: {$error['message']} ({$error['source']})",
        array_values($errors->getArrayCopy()),
    );

    expect($reported)->toBe([], 'the pages this test opened raised JavaScript errors');
}

/**
 * Writes a line — a test starting, a test ending — to this worker's own file
 * in the directory BROWSER_TEST_TRACE_DIR names, and does nothing without it.
 * CI names one: a Browser run that hangs prints only the progress dots, which
 * say neither which test nor which worker, and its watchdog reads these files
 * to name the test each worker started and never finished. The lines come
 * from the Browser hooks, inside the test case's own set-up and tear-down: a
 * worker whose last line is an old `end` is stuck between two tests.
 */
function traceBrowserTest(string $line): void
{
    $directory = getenv('BROWSER_TEST_TRACE_DIR');

    if (! is_string($directory) || $directory === '') {
        return;
    }

    file_put_contents(
        $directory.'/'.getmypid().'.log',
        (new DateTimeImmutable)->format('H:i:s.v').' '.$line."\n",
        FILE_APPEND,
    );
}

/**
 * Holds the page for $seconds to prove that $what does NOT happen in that time,
 * and returns the page.
 *
 * The one fixed pause the Browser suite allows (BrowserTestWaitingTest keeps it
 * that way). A state the page reaches can be waited for — waitForScript(),
 * eventually() — but absence has no event: a request not sent, focus not moved,
 * a toast not taken away while it is read. The pause is the window in which it
 * would have shown, so its length belongs in a comment beside the call, and
 * $what names what the test would have seen.
 */
function proveNothingHappensFor(mixed $page, float $seconds, string $what): mixed
{
    if (trim($what) === '') {
        throw new InvalidArgumentException('Say what must not happen during the pause.');
    }

    browserTestPause($seconds);

    return $page;
}

/**
 * Sends the page to $url, as following a link would, and returns once the call
 * that did it has returned.
 *
 * The plugin retries every page call that fails, for up to five seconds. A
 * call whose page navigates away before it returns fails with "Execution
 * context was destroyed", so a navigation started inside that call is started
 * again on every retry: a probe counted 454 requests for the page in those
 * five seconds, and the page never finished loading. navigate() is a call
 * retried the same way. This schedules the navigation for after the call has
 * returned, so it happens exactly once. Wait for the page it lands on.
 */
function navigatePageTo(mixed $page, string $url): mixed
{
    $page->script('() => { setTimeout(() => { location.href = '.json_encode($url).'; }, 0); return true; }');

    return $page;
}

/**
 * Lets $seconds go by without stopping the application under test.
 *
 * The browser plugin serves the application from this same PHP process, on its
 * event loop. usleep() would stop that loop with everything else, so a request
 * the page sent meanwhile — a Livewire update, a save — would wait for the next
 * call into the browser to be answered; a wait that only reads the database
 * would never see it answered at all. Amp's delay() lets the loop, and with it
 * the server, run while this waits.
 */
function browserTestPause(float $seconds): void
{
    \Amp\delay($seconds);
}

/**
 * Resizes the viewport and returns the page once it is laid out at the new
 * size, instead of pausing for long enough to be fairly sure.
 *
 * The window reports the size once the browser has applied it. Whatever
 * listens for it runs in the next rendering frame — resize events and media
 * query listeners come before that frame's animation callbacks — so once two
 * frames have gone by, those listeners have had their turn as well.
 */
function resizeAndSettle(mixed $page, int $width, int $height): mixed
{
    $page = $page->resize($width, $height);

    waitForScript($page, "window.innerWidth === {$width} && window.innerHeight === {$height}");

    return waitForTwoFrames($page);
}

/**
 * Returns the page once two rendering frames have gone by, so whatever it put
 * off to its next frame — focus moved once Alpine has drawn the rows again,
 * say — has had its turn: for a test that a thing did not happen.
 */
function waitForTwoFrames(mixed $page): mixed
{
    $page->script('new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(() => resolve(true))))');

    return $page;
}

/**
 * A report on this post, comment or person: open, with no message, unless
 * the attributes say otherwise.
 */
function reportOn(Model $target, array $attributes = []): Report
{
    return Report::factory()->create(['target_type' => $target::class, 'target_id' => $target->getKey(), 'status' => ReportStatus::Open, 'message' => null, ...$attributes]);
}

/**
 * The row a moderation list — Posts, Comments or Reports — draws for this record, as
 * its view data holds it, or null when the list does not show the record.
 *
 * @return array<string, mixed>|null
 */
function listedRow(Testable $page, Model $record): ?array
{
    return collect($page->viewData('rows'))->firstWhere('id', $record->getKey());
}

/**
 * The sidebar as rendered: section label => [destination label => href].
 *
 * @return array<string, array<string, string>>
 */
function adminShellNavigation(string $html): array
{
    $dom = new DOMDocument;
    @$dom->loadHTML($html);
    $xpath = new DOMXPath($dom);
    $sections = [];

    foreach ($xpath->query('//nav[@aria-label="Admin navigation"]//div[contains(@class, "rg-admin-nav-section")]') as $section) {
        $label = trim((string) $xpath->query('.//p[contains(@class, "rg-admin-nav-section__label")]', $section)->item(0)?->textContent);

        foreach ($xpath->query('.//a[contains(@class, "rg-admin-nav-item")]', $section) as $link) {
            $name = trim((string) $xpath->query('.//span[contains(@class, "rg-admin-nav-item__label")]', $link)->item(0)?->textContent);
            $sections[$label][$name] = (string) $link->getAttribute('href');
        }
    }

    return $sections;
}

/**
 * Opens an Admin v2 editor — a screen saved from the top bar — at this size,
 * once Livewire, and with it Alpine, has started on it: until then the top
 * bar does not know what is unsaved.
 */
function visitAdminEditor(string $url, int $width = 1440, int $height = 900): mixed
{
    $page = visit($url)->resize($width, $height);

    waitForScript($page, '!! window.Livewire && window.Livewire.all().length > 0');

    return $page;
}

/**
 * The statement, for a page's script, that the document is held still now:
 * overflow hidden on the root or the body, however it got there.
 */
function adminPageScrollLocked(): string
{
    return "[document.documentElement, document.body].some((element) => getComputedStyle(element).overflowY === 'hidden')";
}

/**
 * Asserts that a person can scroll this admin page now — once every dialog
 * and drawer over it has gone — and leaves it scrolled back to the top.
 *
 * The page must be taller than the window, with no overflow hidden on the
 * document, and End pressed on the page must move it down. The key is what
 * proves it: a lock left on the document stops a person's scroll, by wheel or
 * keyboard, where window.scrollTo() would still move the page.
 */
function assertAdminPageScrolls(mixed $page): void
{
    $page->script('window.scrollTo(0, 0); document.activeElement?.blur()');

    expect($page->script('({ taller: document.documentElement.scrollHeight > document.documentElement.clientHeight, locked: '.adminPageScrollLocked().', overlays: document.querySelectorAll(".rg-admin-dialog-layer, .rg-admin-drawer-layer").length })'))
        ->toBe(['taller' => true, 'locked' => false, 'overlays' => 0]);

    // By its selector: a bare "body" would be looked for as text.
    $page->keys('html > body', 'End');
    waitForScript($page, 'window.scrollY > 0', true, 3.0);
    $page->script('window.scrollTo(0, 0)');
}

/**
 * The button of a day in a date range field's calendar (x-admin.ui.date-range-field)
 * under the given selector, the calendar moved a month at a time until the
 * day is shown — as a phone's single month, or a day months away, needs.
 *
 * The period picker fits its calendar's months to its room as it opens, but
 * a calendar drawn in place fits them again a frame after its size changes:
 * one month can become two, the first of them a month earlier. So each look
 * first waits for the days shown to hold still for three frames — the size
 * noticed in one, the months fitted in the next — and a day is never looked
 * for, nor a month paged, in months about to move: a button found in them
 * could be gone, or another day's, by the time the click lands. Then a day within the months shown may still not
 * be drawn, and a step button may be hidden or disabled for a frame: both
 * are waited for, and after each step the months are, before the calendar is
 * read again. One script reads the calendar and takes the step, so nothing
 * changes between the two. It clicks the step itself: the browser plugin's
 * click waits with no end on a disabled one — the month past the last a
 * range may reach — which is how this once hung the CI Browser suite. The
 * whole lookup has ten seconds, its steps included; a day it can't reach in
 * them fails, saying which days the calendar shows.
 */
function dateRangeDayButton(mixed $page, string $calendar, CarbonImmutable $day): string
{
    $stamp = $day->startOfDay()->getTimestamp() * 1000;
    $button = "{$calendar} [data-day=\"{$stamp}\"]";
    $days = "[...document.querySelectorAll('{$calendar} [data-day]')].map((day) => Number(day.dataset.day))";
    // "drawn"; "paged <the first day shown before the step>"; or why the day is not there yet, which is waited out.
    // $mayStep is a script's true or false: whether a month may still be paged.
    $look = fn (string $mayStep): string => <<<JS
        (async () => {
            const months = () => {
                const days = {$days}

                return days.length + ' ' + Math.min(...days) + ' ' + Math.max(...days)
            }
            const before = months()

            for (let frame = 0; frame < 3; frame++) {
                await new Promise((resolve) => requestAnimationFrame(resolve))

                if (months() !== before) {
                    return 'the months moved'
                }
            }

            const days = {$days}

            if (days.length === 0) {
                return 'no days drawn'
            }

            if (document.querySelector('{$button}') !== null) {
                return 'drawn'
            }

            const first = Math.min(...days)
            const last = Math.max(...days)
            const shown = 'it shows ' + new Date(first).toISOString().slice(0, 10) + ' to ' + new Date(last).toISOString().slice(0, 10)

            if (first <= {$stamp} && {$stamp} <= last) {
                return shown + ', the day not drawn yet'
            }

            if (! {$mayStep}) {
                return shown + ', with every step taken it may'
            }

            const label = first > {$stamp} ? 'Previous month' : 'Next month'
            const step = [...document.querySelectorAll('{$calendar} [aria-label="' + label + '"]')]
                .find((button) => button.getClientRects().length > 0 && ! button.disabled)

            if (step === undefined) {
                return shown + ', with no ' + label + ' to take'
            }

            step.click()

            return 'paged ' + first
        })()
        JS;

    // One time for the whole lookup, the steps' renders within it.
    $steps = 0;
    $deadline = microtime(true) + 10.0;

    do {
        $state = $page->script($look($steps < 24 ? 'true' : 'false'));

        if ($state === 'drawn') {
            return $button;
        }

        if (is_string($state) && str_starts_with($state, 'paged ')) {
            $steps++;
            traceBrowserTest("date range: month {$steps}, looking for {$day->toDateString()}");

            // The months move in the calendar's next render: read again once they have.
            while (microtime(true) < $deadline && $page->script("Math.min(...{$days}) === ".substr($state, 6)) === true) {
                browserTestPause(0.025);
            }

            continue;
        }

        browserTestPause(0.025);
    } while (microtime(true) < $deadline);

    // A last look, without a step: the time may have run out just as a step brought the day.
    $state = $page->script($look('false'));

    if ($state === 'drawn') {
        return $button;
    }

    expect($state)->toBe('drawn', "The calendar under {$calendar} never showed {$day->toDateString()}".waitForScriptDiagnosis($page));

    return $button;
}

/**
 * Opens a report's chain on the Reports screen, wide enough for it to dock
 * beside the list, and waits until it is there.
 */
function openReportChain(int $reportId): mixed
{
    $page = visitAdminEditor('/admin/reports?report='.$reportId);

    waitForScript($page, "document.getElementById('rg-admin-report-panel-title')?.textContent.trim()", 'Report #'.$reportId);

    return $page;
}

/** Confirms the dialog on screen, with this reason when one is given, and waits for it to close. */
function confirmAdminDialog(mixed $page, ?string $reason = null): mixed
{
    waitForScript($page, "document.querySelector('.rg-admin-dialog') !== null");

    if ($reason !== null) {
        $page->type('#rg-admin-moderation-reason', $reason);
        waitForScript($page, "! document.querySelector('.rg-admin-dialog .rg-admin-button--primary, .rg-admin-dialog .rg-admin-button--danger').disabled");
    }

    $page->click('.rg-admin-dialog .rg-admin-button--primary, .rg-admin-dialog .rg-admin-button--danger');
    waitForScript($page, "document.querySelector('.rg-admin-dialog') === null");

    return $page;
}

/**
 * What the top bar of an Admin v2 editor says now: whether it shows unsaved
 * changes, and whether Discard and Save can be pressed.
 *
 * @return array{unsaved: bool, discard: bool, save: bool}
 */
function adminEditorTopBar(mixed $page): array
{
    return $page->script(<<<'JS'
        (() => {
            const bar = document.querySelector('.rg-admin-topbar__editor')
            const [discard, save] = bar.querySelectorAll('button')

            return {
                unsaved: getComputedStyle(bar.querySelector('.rg-admin-topbar__unsaved')).display !== 'none',
                discard: ! discard.disabled,
                save: ! save.disabled,
            }
        })()
    JS);
}

/**
 * A script reading what the Content Studio editor's media card says of its
 * analysis on the one line it is folded to — what is on screen only, the
 * words for a phase it is not in left out.
 */
function studioAnalysisLine(): string
{
    return "document.querySelector('[data-testid=\"studio-analysis-state\"]')?.innerText.trim() ?? ''";
}

/** Chooses the option at this place in this list of the Content Studio editor's Post text card ('titles' or 'descriptions'). */
function useSuggestion(mixed $page, string $kind, int $index): void
{
    $page->script("document.querySelectorAll('[data-suggestion-list=\"{$kind}\"] .rg-admin-studio__suggestion')[{$index}].click()");
}

/**
 * The languages the product offers, read from config/locales.php — the one
 * place a language is declared. A test reads its languages from here, or from
 * representativeLocales(), rather than spelling out a list, so declaring a
 * language puts it through every test it concerns without editing one.
 *
 * It reads the file rather than going through config() because Pest collects
 * datasets before the application boots, and `->with(supportedLocales())` is
 * the usual way a test asks for "every language".
 *
 * @return list<string>
 */
function supportedLocales(): array
{
    return array_keys(localesConfig()['supported']);
}

/**
 * config/locales.php as the file declares it, read directly for the same
 * reason supportedLocales() is: datasets are collected before the application
 * boots.
 *
 * @return array<string, mixed>
 */
function localesConfig(): array
{
    return require dirname(__DIR__).'/config/locales.php';
}

/**
 * Every supported language except English, the reference the others are
 * translated from.
 *
 * @return list<string>
 */
function translatedLocales(): array
{
    return array_values(array_diff(supportedLocales(), ['en']));
}

/**
 * The installed languages read right to left — the ones config/locales.php
 * declares `'direction' => 'rtl'` — in config order. Read from the file for
 * the same reason supportedLocales() is, so a test about a right-to-left page
 * takes its language from here rather than naming one.
 *
 * @return list<string>
 */
function rightToLeftLocales(): array
{
    return array_keys(array_filter(
        localesConfig()['supported'],
        fn (array $info): bool => ($info['direction'] ?? null) === 'rtl',
    ));
}

/**
 * The installed languages besides English read left to right, in config
 * order: an ordinary language beside a right-to-left one, in a test about
 * direction.
 *
 * @return list<string>
 */
function leftToRightTranslatedLocales(): array
{
    return array_values(array_diff(translatedLocales(), rightToLeftLocales()));
}

/**
 * The languages a behaviour test runs for when only data differs from one
 * language to the next: the default, which every other language is checked
 * against; the first translated language, an ordinary one; and every language
 * LanguageRules gives a rule of its own — a plural rule, its dates, the tag a
 * translator is asked for, what a browser may send for it — the only
 * languages whose code path differs.
 *
 * Every other installed language runs exactly the code the first translated
 * one does, with its own text and label in it. That text is checked for every
 * language without a request: by TranslationParityTest (every key, nothing
 * blank, the same placeholders), by LanguageRulesTest, and by the contracts
 * beside the behaviour tests that need one. A language joins this set the
 * moment LanguageRules gives it a rule, when its code path starts to differ, so
 * declaring one still edits no test.
 *
 * @return list<string>
 */
function representativeLocales(): array
{
    $ruled = [
        ...array_keys(LanguageRules::PLURAL_RULES),
        ...array_keys(LanguageRules::DATE_LOCALES),
        ...array_keys(LanguageRules::TRANSLATION_LOCALES),
        ...array_keys(LanguageRules::BROWSER_VARIANTS),
        ...array_values(LanguageRules::BROWSER_ALIASES),
    ];

    return array_values(array_intersect(supportedLocales(), [localesConfig()['default'], ...array_slice(translatedLocales(), 0, 1), ...$ruled]));
}

/**
 * representativeLocales() without English, for a test about a translated
 * language.
 *
 * @return list<string>
 */
function representativeTranslatedLocales(): array
{
    return array_values(array_diff(representativeLocales(), ['en']));
}

/**
 * A notification's email as the recipient reads it: the subject, and the body
 * rendered through the application's mail templates.
 *
 * @return array{subject: string, body: string}
 */
function renderedMail(object $notification, User $user): array
{
    $mail = $notification->toMail($user);
    $rendered = $mail->render();

    return [
        'subject' => (string) $mail->subject,
        'body' => is_string($rendered) ? $rendered : (string) $rendered->toHtml(),
    ];
}

/**
 * The built-in static pages as a project that has translated them stores
 * them: the English the repository ships, and a made-up translation of every
 * field in each of these languages — "[ru] About RateGuru". The repository
 * ships its pages in English alone; their translations are each project's.
 *
 * @param  list<string>  $locales
 * @return array<string, array<string, array<string, string>>>
 */
function staticPagesTranslatedInto(array $locales): array
{
    $pages = [];

    foreach (config('static-pages.defaults') as $page => $byLocale) {
        $pages[$page] = ['en' => $byLocale['en']];

        foreach ($locales as $locale) {
            $pages[$page][$locale] = array_map(fn (string $text): string => "[{$locale}] {$text}", $byLocale['en']);
        }
    }

    return $pages;
}

/**
 * Makes the repository ship a made-up translation — "[ru] General" — of every
 * preset value and static page field in these languages. The repository ships
 * its project content in English alone; this is for what reads repository
 * translations whatever it finds, such as the backfill.
 *
 * @param  list<string>  $locales
 */
function shipRepositoryContentTranslatedInto(array $locales): void
{
    $translate = function (mixed $value) use (&$translate, $locales): mixed {
        if (! is_array($value)) {
            return $value;
        }

        // A value per language: the English the repository ships, then the made-up translations.
        if (array_keys($value) === ['en'] && (is_string($value['en']) || $value['en'] === null)) {
            foreach ($locales as $locale) {
                $value[$locale] = $value['en'] === null ? null : "[{$locale}] {$value['en']}";
            }

            return $value;
        }

        return array_map($translate, $value);
    };

    config([
        'project_presets' => $translate(config('project_presets')),
        'static-pages.defaults' => staticPagesTranslatedInto($locales),
    ]);
}

/**
 * A well-formed language code the product will never offer, for tests about
 * what happens to an unsupported locale. Deliberately not a real language: a
 * real one ("de") is exactly what may be added to config/locales.php next, and
 * the test proving it is refused would then fail for the wrong reason.
 */
function unsupportedLocale(): string
{
    return 'xx';
}

/**
 * A project without the pushes' shipped texts, for a test that counts every
 * piece of project content there is: the migration gives every project those
 * ten fields, already translated into every language
 * (docs/architecture/push.md, "Texts"), and their own tests count them.
 */
function withoutShippedPushTexts(): void
{
    PushMessage::query()->delete();
}

/** The one row of a kind's push texts. */
function pushMessage(PushKind $kind): PushMessage
{
    return PushMessage::query()->where('kind', $kind->value)->sole();
}

/**
 * Web push with keys made and the mode set, as an administrator saves them
 * (docs/architecture/push.md) — On by default.
 */
function pushReady(PushMode $mode = PushMode::On): PushSetting
{
    $admin = User::factory()->admin()->create();
    $settings = app(CreatePushKeysAction::class)->handle($admin, PushSetting::current()->lock_version);

    return app(SetPushModeAction::class)->handle($admin, $mode, $settings->lock_version);
}

/**
 * A subscription as a browser's push manager hands it to the page: a push
 * service's address, a real P-256 key and an auth secret.
 *
 * @return array{endpoint: string, expirationTime: null, keys: array{p256dh: string, auth: string}}
 */
function browserPushSubscription(string $endpoint = 'https://fcm.googleapis.com/fcm/send/site-browser'): array
{
    return ['endpoint' => $endpoint, 'expirationTime' => null, 'keys' => ['p256dh' => Base64Url::encode(P256::generate()['public_raw']), 'auth' => Base64Url::encode(random_bytes(16))]];
}

/** The daily push planned at this moment, in UTC (docs/architecture/push.md, "The daily push"): the pushes queued. */
function planDailyPushesAt(string $utc): int
{
    test()->travelTo(CarbonImmutable::parse($utc, 'UTC'));

    return app(PlanDailyPushesAction::class)->handle(CarbonImmutable::now());
}

/** A guest's device subscribed in the browser holding this visitor token, in UTC and seen on the morning the tests plan. */
function guestPushDevice(string $browser, array $attributes = []): PushSubscription
{
    return PushSubscription::factory()->create(['visitor_hash' => browserHashOf($browser), 'timezone' => 'UTC', 'last_seen_at' => CarbonImmutable::parse('2026-12-12 10:00', 'UTC'), ...$attributes]);
}

/**
 * Installing the site offered in this mode, on these kinds of device — every
 * kind when none are named (docs/architecture/push.md, "Installing the app").
 *
 * @param  list<string>|null  $platforms
 */
function offerInstalling(PushMode $mode = PushMode::On, ?array $platforms = null): void
{
    // The one row is row 1, whatever the sequence says.
    (PushSetting::query()->find(1) ?? (new PushSetting)->forceFill(['id' => 1, 'mode' => PushMode::Off, 'lock_version' => 1]))
        ->forceFill(['install_mode' => $mode, 'install_platforms' => $platforms])->save();
}

/**
 * Two installed languages other than English, for tests that need distinct
 * roles — one offered, one withheld; a project default that is not the
 * technical fallback. Taken from config/locales.php like everything else, so
 * the tests keep meaning the same thing whichever languages are installed.
 *
 * @return array{0: string, 1: string}
 */
function twoTranslatedLocales(): array
{
    $locales = translatedLocales();

    if (count($locales) < 2) {
        throw new RuntimeException('These tests need at least two installed languages besides English.');
    }

    return [$locales[0], $locales[1]];
}

/**
 * A published post whose image has these generated variants, with the asset
 * and its variants loaded — the shape the presenter is handed in a list.
 *
 * @param  array<string, array{0: int, 1: int}>  $variantDimensionsByName  keyed by MediaVariantName::value
 */
function postWithVariants(array $variantDimensionsByName): Post
{
    $asset = MediaAsset::factory()->postImage()->dimensions(2400, 1600)->create();

    foreach ($variantDimensionsByName as $name => $dimensions) {
        MediaVariant::factory()->named(MediaVariantName::from($name))->create([
            'media_asset_id' => $asset->id,
            'width' => $dimensions[0],
            'height' => $dimensions[1],
        ]);
    }

    return Post::factory()->published()->create(['image_asset_id' => $asset->id])
        ->load('imageAsset.variants');
}

/**
 * A Ready video's asset on the public disk with the named variants — the
 * poster's pictures and the renditions — and no post: what a Content Studio
 * draft holds once processed. videoPostWithPosterVariants() puts it in a post.
 */
function videoAssetWithPosterVariants(array $attributes = [], MediaVariantName ...$names): MediaAsset
{
    $asset = MediaAsset::factory()->postImage()->dimensions(1080, 1920)->create($attributes + [
        'media_type' => MediaType::Video,
        'mime_type' => 'video/mp4',
        'extension' => 'mp4',
        'has_audio' => true,
        'duration_ms' => 15_000,
        'path' => 'media/post-videos/2026/11/'.Str::uuid().'.mp4',
    ]);
    Storage::disk('public')->put($asset->path, 'mp4');

    foreach ($names as $name) {
        $video = in_array($name, [MediaVariantName::Video720, MediaVariantName::Video480], true);
        // A rendition has no image specification to be made from.
        $variant = ($video ? MediaVariant::factory() : MediaVariant::factory()->named($name))->create([
            'media_asset_id' => $asset->id,
            'width' => $name === MediaVariantName::Video480 ? 480 : ($video ? 720 : 640),
            'height' => $name === MediaVariantName::Video480 ? 852 : ($video ? 1280 : 1138),
            ...($video ? ['name' => $name, 'mime_type' => 'video/mp4', 'extension' => 'mp4', 'path' => preg_replace('/\.mp4$/', '', $asset->path).'/'.$name->value.'.mp4'] : []),
        ]);
        Storage::disk('public')->put($variant->path, $video ? 'mp4' : 'webp');
    }

    return $asset->load('variants');
}

/**
 * A published video post whose asset is its MP4 master (on disk), with these
 * variants — poster image variants, video renditions — each on disk too.
 * $attributes override the asset's (media_type, has_audio, status, ...).
 */
function videoPostWithPosterVariants(array $attributes = [], MediaVariantName ...$names): Post
{
    return Post::factory()->published()->create(['image_asset_id' => videoAssetWithPosterVariants($attributes, ...$names)->id])->load('imageAsset.variants');
}

/** The public URL of one of a postWithVariants() post's variants. */
function variantUrl(Post $post, MediaVariantName $name): string
{
    return Storage::disk('public')->url($post->imageAsset->variants->firstWhere('name', $name)->path);
}

/** Puts the files of these variants on disk; a variant row without its file is stale. */
function storeVariantFiles(Post $post, MediaVariantName ...$names): Post
{
    foreach ($names as $name) {
        Storage::disk('public')->put($post->imageAsset->variants->firstWhere('name', $name)->path, 'image');
    }

    return $post;
}

/** The committed Nginx vhost of the staging target. */
function stagingVhost(): string
{
    return File::get(base_path('infrastructure/config/nginx/rateguru-staging'));
}

/** The staging vhost's public HTTPS server block, where visitors arrive. */
function stagingPublicServerBlock(): string
{
    expect(preg_match('/^server \{\n(?:(?!^\}).)*?listen 443 ssl.*?^\}/ms', stagingVhost(), $matches))
        ->toBe(1, 'the staging vhost has no public HTTPS server block');

    return $matches[0];
}

/**
 * The body of an Nginx server block's location with this plain prefix, at the
 * block's own indentation: what is inside its braces, nested locations and all.
 */
function nginxLocationBody(string $block, string $prefix): string
{
    expect(preg_match('#^    location '.preg_quote($prefix, '#').' \{\n(.*?)^    \}#ms', $block, $location))
        ->toBe(1, "no location {$prefix} in the server block");

    return $location[1];
}

/** How every site this repository renders tells a browser it answers over HTTP/3, on every answer. */
const NGINX_ALT_SVC = "add_header Alt-Svc 'h3=\":443\"; ma=86400' always;";

/**
 * Why an Nginx server block does not speak HTTP/3 the way every site this
 * repository renders does, a line each; none when it does. A plain QUIC
 * listener on *:443 and [::]:443 — the socket's options, reuseport above all,
 * are the host's one QUIC listener's (install-quic-listener), never a site's —
 * http3 on, and Alt-Svc on every answer. Nginx gives a level the add_header
 * directives of the level above only when it has none of its own, so the
 * server and every location with an add_header of its own say it.
 *
 * @return list<string>
 */
function nginxHttp3Problems(string $server): array
{
    $code = executableSourceLines($server);
    $problems = [];

    foreach (['listen 443 quic;', 'listen [::]:443 quic;', 'http3 on;'] as $directive) {
        if (preg_match('/^\s*'.preg_quote($directive, '/').'$/m', $code) !== 1) {
            $problems[] = "no {$directive}";
        }
    }
    if (preg_match('/^\s*listen [^;]*\bquic\b[^;]*\b(reuseport|default_server|default)\b/m', $code) === 1) {
        $problems[] = 'a QUIC listener gives the socket an option of its own';
    }

    // Each level that opens a block, by its line, with the add_header lines it gives itself.
    $levels = [];
    $open = [];
    foreach (explode("\n", $code) as $number => $line) {
        $line = trim($line);
        if (str_ends_with($line, '{')) {
            $open[] = $number;
            $levels[$number] = ['line' => $line, 'headers' => []];
        } elseif ($line === '}') {
            array_pop($open);
        } elseif (str_starts_with($line, 'add_header ') && $open !== []) {
            $levels[end($open)]['headers'][] = $line;
        }
    }
    foreach ($levels as $level) {
        if (($level['headers'] !== [] || str_starts_with($level['line'], 'server')) && ! in_array(NGINX_ALT_SVC, $level['headers'], true)) {
            $problems[] = "{$level['line']} gives no Alt-Svc";
        }
    }

    return $problems;
}

/**
 * A site of this repository's, as the render before HTTP/3 wrote it: its QUIC
 * listeners and http3 with their comment, the server's Alt-Svc with the one
 * that says why, and each location's Alt-Svc taken out — what a host holds
 * before the change, for the change to find.
 */
function nginxWithoutHttp3(string $site): string
{
    return (string) preg_replace([
        '/^    # HTTP\/3, over QUIC .*?^    http3 on;\n/ms',
        '/^    # A browser that reads it .*?^    add_header Alt-Svc .*?;\n\n/ms',
        '/^        add_header Alt-Svc .*;\n/m',
    ], '', $site);
}

/**
 * Makes the project offer these installed languages through the same action
 * the Languages page uses — so a test cannot set up a state the application
 * itself would refuse. English, the default, is always among them.
 *
 * @param  list<string>  $enabled
 */
function offerLocales(array $enabled): void
{
    app(UpdateProjectLocaleSettingsAction::class)->handle(array_values(array_unique([config('locales.default'), ...$enabled])));
}

/**
 * Makes the project offer every installed language, for a test that puts each
 * one through what a visitor or a reader gets. A project that never chose
 * offers only the languages enabled by default, and a language a release adds
 * is not among them — but what such a test checks is that a language works
 * once it is offered, which has to hold from the day the language is
 * installed, before anyone enables it.
 */
function offerEveryInstalledLocale(): void
{
    offerLocales(supportedLocales());
}

/**
 * Makes the project offer every installed language except these — the usual
 * way a test withholds a language. English, the default, is offered whatever
 * is passed.
 */
function offerEveryInstalledLocaleExcept(string ...$withheld): void
{
    offerLocales(array_values(array_diff(supportedLocales(), $withheld)));
}

/** Request headers for a browser asking for these languages. */
function acceptLanguage(string $header): array
{
    return ['Accept-Language' => $header];
}

/**
 * Request headers for a browser that states no language. Test requests
 * otherwise carry Symfony's default `Accept-Language: en-us,en;q=0.5`, which
 * answers before the project default ever could.
 */
function noBrowserLanguage(): array
{
    return acceptLanguage('');
}

/**
 * Every translatable project setting translated into these languages, as the
 * `{field}_translations` attributes of a settings row.
 *
 * @param  list<string>  $locales
 * @return array<string, array<string, string>>
 */
function projectSettingsTranslationsIn(array $locales): array
{
    $attributes = [];

    foreach (PresetSettingsBuilder::TRANSLATABLE as $field) {
        $attributes["{$field}_translations"] = collect($locales)->mapWithKeys(fn (string $locale): array => [$locale => "{$field} in {$locale}"])->all();
    }

    return $attributes;
}

/**
 * A fresh, empty directory for one test's own language catalogs. The file
 * that uses it removes it again with removeCatalogScratchDirectory($this) in
 * its afterEach.
 */
function catalogScratchDirectory(): string
{
    $root = sys_get_temp_dir().'/rateguru-catalogs-'.uniqid('', true);
    File::ensureDirectoryExists($root);
    test()->catalogScratchDirectory = $root;

    return $root;
}

/**
 * Takes the test case itself: test() hands back a proxy that forwards reads
 * and writes but answers isset() with false, so a check through it would
 * never find the directory.
 */
function removeCatalogScratchDirectory(TestCase $test): void
{
    if (isset($test->catalogScratchDirectory)) {
        File::deleteDirectory($test->catalogScratchDirectory);
    }
}

/** A translator's suggestion for one line, made on the text the line has now unless a fingerprint is given. */
function suggestFor(User $author, string $key, string $locale, string $kind, mixed $text, ?string $why = null, ?string $fingerprint = null): SiteTextSuggestion
{
    return app(SuggestSiteTextChangeAction::class)->handle(
        $author, $key, $locale, $kind, $text, $why,
        $fingerprint ?? app(SiteTextCatalog::class)->find($key, $locale)->fingerprint(),
    );
}

/** A translator's question about one line, asked on the text the line has now. */
function askAbout(User $translator, string $key, string $locale, mixed $question): SiteTextSuggestion
{
    return app(AskAboutSiteTextAction::class)->handle($translator, $key, $locale, $question, siteText($key, $locale)->fingerprint());
}

/** Why an action on the site's own text refused — the reason it gave — or null when it did not. */
function siteTextRefusal(Closure $attempt): ?string
{
    try {
        $attempt();
    } catch (CannotSuggestSiteTextChangeException $exception) {
        return $exception->reason;
    }

    return null;
}

/** One line of the site's own text in one language, as the catalogs read it now; it has to be there. */
function siteText(string $key, string $locale): SiteText
{
    return app(SiteTextCatalog::class)->find($key, $locale) ?? throw new RuntimeException("No site text [{$key}] in [{$locale}].");
}

/**
 * Language catalogs built for the case — lines by language and catalog, and
 * the languages given a JSON catalog — and an inspector reading them, so what
 * a test proves is caught, or shown, comes from exactly what it wrote and not
 * from today's catalogs. The file that uses it removes them again with
 * removeCatalogScratchDirectory($this) in its afterEach.
 */
function catalogFixture(array $locales, array $json = []): TranslationCatalogInspector
{
    $root = catalogScratchDirectory();

    foreach ($locales as $locale => $catalogs) {
        File::ensureDirectoryExists("{$root}/{$locale}");

        foreach ($catalogs as $catalog => $lines) {
            File::put("{$root}/{$locale}/{$catalog}.php", '<?php return '.var_export($lines, true).';');
        }
    }

    foreach ($json as $locale) {
        File::put("{$root}/{$locale}.json", '{}');
    }

    return new TranslationCatalogInspector($root);
}

/**
 * Points the inspector at a copy of the catalogs with one of this language's
 * files removed — a broken release on a server.
 */
function breakCatalogsOf(string $locale): void
{
    $root = catalogScratchDirectory();
    File::copyDirectory(lang_path(), $root);
    File::delete("{$root}/{$locale}/ui.php");

    app()->instance(TranslationCatalogInspector::class, new TranslationCatalogInspector($root));
}

/** The languages the project offers, read afresh. */
function offeredLocales(): array
{
    app(ProjectSettingsManager::class)->flush();

    return app(LocaleManager::class)->enabledCodes();
}

/**
 * The project's settings row with every translatable field — its static pages
 * included — translated into these languages.
 */
function settingsTranslatedInto(array $locales): void
{
    $attributes = projectSettingsTranslationsIn($locales);

    foreach (PresetSettingsBuilder::TRANSLATABLE as $field) {
        $attributes[$field] = "{$field} text";
    }

    $attributes['static_pages'] = staticPagesTranslatedInto(array_values(array_diff($locales, ['en'])));

    ProjectSettings::query()->update(collect($attributes)->map(fn (mixed $value): mixed => is_array($value) ? json_encode($value) : $value)->all());
    app(ProjectSettingsManager::class)->flush();
}

/**
 * Installs made-up languages after the real ones until there are this many,
 * each with a copy of a real translation's catalogs, and one of them broken —
 * the scale the screen has to hold, from a fixture rather than from real
 * catalogs. Returns every installed code in config order.
 *
 * @return list<string>
 */
function installLanguagesUpTo(int $total): array
{
    $root = catalogScratchDirectory();
    File::copyDirectory(lang_path(), $root);
    [$source] = twoTranslatedLocales();
    $supported = config('locales.supported');

    for ($i = 0; count($supported) < $total; $i++) {
        $code = 'x'.chr(97 + intdiv($i, 26)).chr(97 + $i % 26);
        File::copyDirectory("{$root}/{$source}", "{$root}/{$code}");
        $supported[$code] = ['label' => 'Language '.strtoupper($code), 'native' => 'Native '.strtoupper($code), 'flag' => '🏳️', 'enabled_by_default' => false];
    }

    File::delete("{$root}/".array_key_last($supported).'/ui.php');
    config(['locales.supported' => $supported]);
    app()->instance(TranslationCatalogInspector::class, new TranslationCatalogInspector($root));

    return array_keys($supported);
}

/** A category in the project's content that no language translates. */
function untranslatedCategory(string $name = 'Georgian food'): Category
{
    return Category::factory()->create(['slug' => Str::slug($name), 'name' => $name, 'name_translations' => null, 'is_active' => true]);
}

/**
 * A category whose translation into $locale was saved by Translation Center's
 * writer from the English $was, and whose English is $now since: an outdated
 * translation, still stored.
 */
function outdatedCategory(string $locale, string $translation = 'Willkommen', string $was = 'Welcome', string $now = 'Hello'): Category
{
    $category = untranslatedCategory($was);
    app(UpdateProjectTranslationAction::class)->handle(User::factory()->admin()->create(), "categories:{$category->id}:name", $locale, $translation);
    $category->update(['name' => $now]);

    return $category->fresh();
}

/**
 * What is recorded of the English a language's translation of a unit was
 * made from, or null when nothing is.
 *
 * @return array{fingerprint: string, reference: string}|null
 */
function translationSourceOf(string $unit, string $locale): ?array
{
    return ProjectTranslationSource::query()->where('unit_id', $unit)->where('locale', $locale)->first()?->only(['fingerprint', 'reference']);
}

/** Records that a language's translation of a unit was made from this English. */
function recordTranslationMadeFrom(string $unit, string $locale, string $english): void
{
    ProjectTranslationSource::query()->create([
        'unit_id' => $unit,
        'locale' => $locale,
        'reference' => $english,
        'fingerprint' => ProjectTranslationSourceFingerprint::for($unit, $english),
    ]);
}

/**
 * The fingerprint of the English Translation Center drew a unit's row with —
 * what the browser sends back with every save of a text.
 */
function translationCenterFingerprint(Testable $page, string $unit): string
{
    return collect($page->viewData('rows'))->firstWhere('id', $unit)['fingerprint'];
}

/**
 * Counts, from here on, every Livewire update the page sends — through the
 * fetch Livewire calls, and through the browser's own record of requests, so
 * the proof does not rest on how Livewire happens to send them. What each
 * fetch carried is kept too (livewireRequestBodiesSinceWatching()).
 *
 * The browser records a request when it finishes, so the record is read by
 * when each one started: a request the page sent while it was still loading
 * (Filament's notifications pull theirs from the server as they start) can
 * finish after this, and was not sent from here on.
 */
function watchLivewireUpdates(mixed $page): void
{
    $page->script(<<<'JS'
        (() => {
            // Where Livewire sends its requests, as Livewire itself reads it: from its own script
            // tag (the admin panel), or from the settings the site's layouts give its bundle.
            const uri = document.querySelector('[data-update-uri]')?.getAttribute('data-update-uri') ?? window.livewireScriptConfig.uri
            const fetch = window.fetch

            window.livewireUri = uri
            window.livewireFetches = 0
            window.livewireBodies = []
            window.livewireWatchedFrom = performance.now()
            window.notReloaded = true
            window.fetch = function (input, ...rest) {
                if (String(input?.url ?? input).startsWith(uri)) {
                    window.livewireFetches++
                    window.livewireBodies.push(String(rest[0]?.body ?? ''))
                }

                return fetch.call(this, input, ...rest)
            }
        })()
    JS);
}

/** What the page has sent to Livewire since watchLivewireUpdates(), and whether it is still the same page. */
function livewireUpdatesSinceWatching(mixed $page): array
{
    return $page->script(<<<'JS'
        (() => ({
            fetches: window.livewireFetches ?? null,
            requests: performance.getEntriesByType('resource').filter((entry) => entry.name.startsWith(window.livewireUri) && entry.startTime >= window.livewireWatchedFrom).length,
            sameDocument: window.notReloaded === true,
        }))()
    JS);
}

/**
 * What each Livewire update the page has sent since watchLivewireUpdates() carried, as sent, in the order sent: for
 * a test to say what a request was for.
 *
 * @return list<string>
 */
function livewireRequestBodiesSinceWatching(mixed $page): array
{
    return $page->script('window.livewireBodies ?? []');
}

/**
 * Runs $test with Vite put back and pointed at a dev server, which needs no
 * manifest. Feature tests otherwise render without Vite (above); through the
 * dev server a page names each script and stylesheet it loads as
 * http://vite.test/<entry>, for a test to find where the page loads it.
 */
function throughViteDevServer(Closure $test): mixed
{
    $hotFile = tempnam(sys_get_temp_dir(), 'vite-hot-');
    file_put_contents($hotFile, 'http://vite.test');

    try {
        test()->withVite();
        Vite::useHotFile($hotFile);

        return $test();
    } finally {
        unlink($hotFile);
    }
}

/**
 * A release's build in a public/ of the test's own, with Vite put back to read it: $files by path under public/
 * ('build/assets/app-1.css' => 'body{}'), and a manifest naming each entry's file under build/
 * ('resources/css/app.css' => 'assets/app-1.css'). The stylesheets a page writes in are compiled into $compiled
 * (inlineStylesCompiledIn()), a scratch directory unless named.
 *
 * @param  array<string, string>  $entries
 * @param  array<string, string>  $files
 * @return array{public: string, compiled: string} the public directory, and where the stylesheets are compiled
 */
function useBuiltFiles(array $entries, array $files, ?string $compiled = null): array
{
    $public = makeScratchDir('built-files', ['', '/build/assets']);

    foreach ($files as $path => $contents) {
        file_put_contents("{$public}/{$path}", $contents);
    }

    $manifest = [];

    foreach ($entries as $entry => $file) {
        $manifest[$entry] = ['file' => $file, 'src' => $entry, 'isEntry' => true];
    }

    file_put_contents($public.'/build/manifest.json', json_encode($manifest));

    app()->usePublicPath($public);
    test()->withVite();

    return ['public' => $public, 'compiled' => inlineStylesCompiledIn($compiled)];
}

/**
 * The stylesheets a page writes in (App\Support\Assets\InlineStyles) compiled into $directory, a scratch directory
 * unless named, rather than beside the checkout's compiled views.
 *
 * @return string the directory
 */
function inlineStylesCompiledIn(?string $directory = null): string
{
    $directory ??= makeScratchDir('inline-styles');
    app()->instance(InlineStyles::class, new InlineStyles($directory));

    return $directory;
}

/**
 * The site's stylesheets the head of a page's $html writes in, in order; and
 * the ones it links, by address.
 *
 * @return array{styles: list<string>, sheets: list<string>}
 */
function pageStylesIn(string $html): array
{
    $head = HTMLDocument::createFromString($html)->head;

    return [
        'styles' => array_map(fn (Element $style): string => $style->textContent, iterator_to_array($head?->querySelectorAll('style[data-site-styles]') ?? [], false)),
        'sheets' => array_map(fn (Element $link): string => (string) $link->getAttribute('href'), iterator_to_array($head?->querySelectorAll('link[rel="stylesheet"]') ?? [], false)),
    ];
}

/**
 * A rendered page, queryable: a Livewire component under test, or the HTML of
 * a plain response.
 */
function livewireDom(Testable|string $page): DOMXPath
{
    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="utf-8"?>'.($page instanceof Testable ? $page->html() : $page));

    return new DOMXPath($dom);
}

/**
 * The outer HTML of the first element an XPath query finds, or null — without
 * Livewire's morph markers and the whitespace between tags, so an assertion
 * can name a button by its exact text.
 */
function livewireFragment(Testable|string $page, string $query): ?string
{
    $node = livewireDom($page)->query($query)->item(0);

    if ($node === null) {
        return null;
    }

    $html = str_replace(['<!--[if BLOCK]><![endif]-->', '<!--[if ENDBLOCK]><![endif]-->'], '', (string) $node->ownerDocument->saveHTML($node));

    return (string) preg_replace(['/>\s+/', '/\s+</'], ['>', '<'], $html);
}

/**
 * Stored values that are not a translation (TranslatableField::isPresent()):
 * completeness counts each as missing, and a visitor gets the fallback for
 * each — the two sides of the same rule, tested with the same values.
 */
dataset('not a translation', [
    'null' => [null],
    'empty' => [''],
    'spaces' => ['   '],
    'tabs and newlines' => ["\t\n"],
    'a number' => [42],
    'a boolean' => [true],
    'a list' => [['Desserts']],
]);

/**
 * The inclusive upper bound each protocol-accepting site declares for a
 * deployment protocol version.
 *
 * Three files accept a protocol version and none can share a runtime constant
 * with the others: `deploy` and `install-target-operations` are separate bash
 * programs (the installer deliberately never sources `common`), and the build is
 * YAML. So the literal is written three times and read back here, because three
 * independent ceilings would be three different contracts — and the one that
 * matters is whichever is lowest, silently.
 *
 * @return array<string, int|null> null where the declaration could not be found
 */
function deploymentProtocolMaxDeclarations(): array
{
    $sites = [
        'deploy' => [
            'infrastructure/scripts/deploy',
            '/^DEPLOYMENT_PROTOCOL_MAX=([0-9]+)$/m',
        ],
        'install-target-operations' => [
            'infrastructure/scripts/install-target-operations',
            '/^DEPLOYMENT_PROTOCOL_MAX=([0-9]+)$/m',
        ],
        'build-rateguru' => [
            '.github/actions/build-rateguru/action.yml',
            '/^\s*protocol_max=([0-9]+)$/m',
        ],
    ];

    $found = [];

    foreach ($sites as $name => [$path, $pattern]) {
        $found[$name] = preg_match($pattern, File::get(base_path($path)), $matches) === 1
            ? (int) $matches[1]
            : null;
    }

    return $found;
}

/**
 * The committed deployment protocol contract, decoded.
 *
 * @return array<string, mixed>
 */
function deploymentProtocolContract(): array
{
    return json_decode(
        File::get(base_path('infrastructure/config/deployment-protocol.json')),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );
}

/**
 * The branch each operational workflow's PRIVILEGED TOOLING checkout must come
 * from — the control-plane contract, as a closed map.
 *
 *   develop  integration branch, and staging's source
 *   main     the production control plane
 *
 * Production operational workflows take their tooling from main because the
 * `production-tits-guru` GitHub Environment allows `main` and `v*` only, and
 * deliberately not `develop`. A production workflow pointed at develop simply
 * cannot run — and should not, because privileged production tooling has to be
 * promoted through a develop -> main pull request before it may act on
 * production. Staging stays on develop, which is the whole point of develop.
 *
 * This says nothing about APPLICATION code. A new release reaches production
 * only through a `v*` tag whose commit is contained in main; main's HEAD is
 * never deployed as an application.
 *
 * Closed on purpose: a new operational workflow has to be classified here
 * deliberately, and ProductionControlPlaneTest proves the map covers every
 * operational workflow in the repository and matches the YAML.
 *
 * @return array<string, string>
 */
function trustedToolingRefs(): array
{
    return [
        // Production control plane.
        'configure-tits-guru.yml' => 'main',
        'provision-tits-guru.yml' => 'main',
        // tits-guru's outbound mail: the activation, its initial-launch
        // rollback, and the first real delivery.
        'activate-tits-guru-mail.yml' => 'main',
        'rollback-tits-guru-mail-activation.yml' => 'main',
        'send-tits-guru-mail-canary.yml' => 'main',
        // and its release on a machine a clean-host recovery prepared, once
        // the machine is adopted and public DNS names it.
        'release-tits-guru-recovered-outbound.yml' => 'main',
        // tits-guru's inbound SMTP: its guarded opening, verification and
        // closing.
        'activate-tits-guru-inbound-smtp.yml' => 'main',
        'verify-tits-guru-inbound-smtp.yml' => 'main',
        'rollback-tits-guru-inbound-smtp.yml' => 'main',
        // and the read-only health check of its inbound mail, and the one-time
        // installation of the monitor access that check uses.
        'check-tits-guru-inbound-mail-health.yml' => 'main',
        'install-tits-guru-inbound-mail-monitor.yml' => 'main',
        // and the installation of its public listener's certificate, from the
        // Certbot lineage on the host, with the hook that keeps it renewed.
        'install-tits-guru-inbound-mail-tls.yml' => 'main',
        // tits-guru's public HTTP site, ready for its certificate: its
        // preparation, read-only verification and rollback.
        'prepare-tits-guru-public-http.yml' => 'main',
        'verify-tits-guru-public-http.yml' => 'main',
        'rollback-tits-guru-public-http.yml' => 'main',
        // and over HTTPS: tls-ready, its verification and rollback, GO LIVE,
        // closing it to the public again, and a live site's render refreshed.
        'prepare-tits-guru-https.yml' => 'main',
        'verify-tits-guru-https.yml' => 'main',
        'rollback-tits-guru-https.yml' => 'main',
        'go-live-tits-guru.yml' => 'main',
        'close-tits-guru-public-site.yml' => 'main',
        'refresh-tits-guru-public-site.yml' => 'main',
        'prepare-production-host.yml' => 'main',
        'repair-production.yml' => 'main',
        'restore-production.yml' => 'main',
        'recover-production.yml' => 'main',
        'rollback-production.yml' => 'main',
        'verify-production-infrastructure.yml' => 'main',
        'verify-production-mail-signing.yml' => 'main',
        // Integration and staging.
        'deploy-staging.yml' => 'develop',
        'prepare-staging-host.yml' => 'develop',
        'repair-staging.yml' => 'develop',
        'restore-staging.yml' => 'develop',
        'recover-staging.yml' => 'develop',
        'rollback-staging.yml' => 'develop',
        'verify-staging-infrastructure.yml' => 'develop',
        // It reaches no host: a site's media copy at Backblaze, watched from outside.
        'watch-media-copy.yml' => 'develop',
    ];
}

/**
 * The trusted tooling ref for one workflow, by file name or path.
 */
function trustedToolingRef(string $workflow): string
{
    $name = basename($workflow);
    $refs = trustedToolingRefs();

    // toHaveKey's second argument is an expected VALUE, not a message.
    expect(array_key_exists($name, $refs))
        ->toBeTrue("{$name} is not classified in trustedToolingRefs() — classify it as 'main' (production control plane) or 'develop' (integration and staging)");

    return $refs[$name];
}

/**
 * A step's `uses:` with its commit SHA replaced by `<sha>`, so a list of the
 * actions a workflow runs can be compared exactly without naming the commit
 * Dependabot moves every few weeks. A ref that is not a full SHA (a tag, a
 * branch) is left as it is, so an unpinned action still fails the comparison.
 */
function withoutPinnedSha(string $uses): string
{
    return preg_replace('/@[0-9a-f]{40}$/', '@<sha>', $uses);
}

/*
|--------------------------------------------------------------------------
| recover-host harness
|--------------------------------------------------------------------------
|
| The script, the run, the composed fixture, the apply and the simulated
| recovery deployment the three recover-host test files share:
| RecoverHostPreconditionsTest (what a recovery refuses before it starts),
| RecoverHostTest (the apply, its hold, its guard and its compensation) and
| RecoverHostResumeTest (--inspect, --resume and --verify); and the applied
| and completed hosts, built once per worker, that the tests whose subject
| comes after the apply start from.
*/

function recoverHostScript(): string
{
    return base_path('infrastructure/scripts/recover-host');
}

/**
 * @return array{exit: int, output: string}
 */
function recoverHostRun(string $scratch, array $arguments, array $envOverrides = []): array
{
    [$registryPath, $targetsPath] = parityRegistryFixture($scratch);

    $env = infraScriptEnv($scratch, $registryPath, $targetsPath, array_merge(
        fakePostgresEnv($scratch),
        targetRuntimeEnv($scratch),
        recoveryEnv($scratch),
        $envOverrides,
    ));

    [$exit, $output] = runInfraScript(patchedInfraScript($scratch, 'recover-host'), $arguments, $env);

    return ['exit' => $exit, 'output' => $output];
}

/**
 * A prepared, EMPTY replacement host with one exact offsite backup waiting for
 * it: the only starting state a recovery accepts.
 */
function recoveryFixture(string $scratch, array $options = []): void
{
    preparedTargetTreeFixture($scratch, $options);
    installFakePostgres($scratch, $options);
    installTargetRuntimeStubs($scratch);
    installFakePrepareHost($scratch);
    offsiteRcloneStub($scratch);

    file_put_contents($scratch.'/rclone.conf', "[rateguru-b2]\ntype = b2\n");
    touch($scratch.'/rclone.log');

    @mkdir($scratch.'/cron.d', 0o755, true);
    file_put_contents($scratch.'/cron.d/parity-scheduler', "* * * * * root true\n");

    // A prepared host's queue program is registered but has no application to
    // run: the committed program keeps autostart=true and crash-loops until a
    // deployment exists. FATAL is what that looks like, and it is not RUNNING.
    file_put_contents($scratch.'/supervisor-state', ($options['queue_state'] ?? 'FATAL')."\n");

    // Prepare Host installs the target's Supervisor program configuration and
    // validates it; whether its GROUP is loaded into the running Supervisor is
    // a separate question, and on a freshly prepared host it is not
    // ('queue_group_absent'), because activation is deferred until a release
    // exists.
    @mkdir($scratch.'/supervisor-conf.d', 0o755, true);

    if (($options['queue_config'] ?? true) === true) {
        file_put_contents($scratch.'/supervisor-conf.d/parity-queue.conf', "[program:parity-queue]\nautostart=true\n");
    }

    if (($options['queue_group_absent'] ?? false) === true) {
        touch($scratch.'/supervisor-group-absent');
    }

    // The prepared database exists and is EMPTY.
    @mkdir($scratch.'/pg/tables', 0o755, true);
    @mkdir($scratch.'/pg/migrations', 0o755, true);
    file_put_contents($scratch.'/pg/tables/parity_db', ($options['prepared_tables'] ?? 0)."\n");
    file_put_contents($scratch.'/pg/migrations/parity_db', "0\n");

    recoveryOffsiteBackupFixture($scratch, $options['backup'] ?? '20260115-023000', $options['backup_options'] ?? []);
}

/**
 * Runs a full --apply against the parity target. The operation ID the run
 * generated is in its output: see recoveryOperationIdIn().
 *
 * @return array{exit: int, output: string}
 */
function recoveryApply(string $scratch, array $envOverrides = [], string $backupId = '20260115-023000'): array
{
    return recoverHostRun($scratch, [
        '--apply', '--target', 'parity-target', '--backup', $backupId,
    ], $envOverrides);
}

/** The operation ID from a run's machine-readable RATEGURU_RECOVER_RESULT line. */
function recoveryOperationIdIn(string $output): string
{
    expect(preg_match('/RATEGURU_RECOVER_RESULT=(\{.*\})/', $output, $matches))
        ->toBe(1, "no machine-readable recovery result in:\n".$output);

    return json_decode($matches[1], true)['operation'];
}

/** Simulates the controlled recovery deployment: a release, and current. */
function deployRecoveredRelease(string $scratch, string $sourceSha = FIXTURE_SOURCE_SHA, string $release = FIXTURE_RELEASE): void
{
    $root = $scratch.'/target';
    mkdir($root.'/releases/'.$release, 0o755, true);

    file_put_contents(
        $root.'/releases/'.$release.'/release.json',
        json_encode(['project' => 'rateguru', 'release' => $release, 'source_sha' => $sourceSha]),
    );

    symlink($root.'/releases/'.$release, $root.'/current');
}

/**
 * recoveryFixture() with $fixtureOptions, then a plain recoveryApply(): the
 * held, awaiting-code host every test of --inspect, --resume and --verify
 * starts from, and the result of the apply that left it there.
 *
 * The apply is a full recover-host --apply, about 1.3 s and most of what each
 * of those tests costs, and the host it leaves never varies. So a worker
 * applies once per option set, into a template of its own, and every later
 * call copies the template into the test's scratch directory: about 15 ms.
 * Only for a test whose apply is setup; a test about the apply runs its own.
 *
 * Every copy carries the operation ID and the timestamps of that one apply.
 * Each test owns its copy, and none compares them with another test's.
 *
 * @return array{exit: int, output: string}
 */
function recoveryApplied(string $scratch, array $fixtureOptions = []): array
{
    static $templates = [];

    $key = serialize($fixtureOptions);

    if (! isset($templates[$key])) {
        $directory = restoreScratchDir();
        register_shutdown_function(fn () => removeScratchDir($directory));

        recoveryFixture($directory, $fixtureOptions);

        $applied = recoveryApply($directory);
        expect($applied['exit'])->toBe(0, $applied['output']);

        $templates[$key] = [$directory, $applied];
    }

    [$directory, $applied] = $templates[$key];

    return copyRecoveryTemplate($directory, $scratch, $applied)[0];
}

/**
 * recoveryApplied(), the controlled recovery deployment, then a plain
 * --resume: the completed recovery every test of --verify, and of what a
 * finished recovery answers, starts from, and the results of the apply and
 * the resume.
 *
 * The resume is another recover-host run, about 0.6 s on top of the apply,
 * and the host it leaves never varies either. So a worker resumes once, from
 * a copy of the applied template, and every later call copies the result.
 *
 * @return array{0: array{exit: int, output: string}, 1: array{exit: int, output: string}} [applied, resumed]
 */
function recoveryResumed(string $scratch): array
{
    static $template = null;

    if ($template === null) {
        $directory = restoreScratchDir();
        register_shutdown_function(fn () => removeScratchDir($directory));

        $applied = recoveryApplied($directory);
        $operation = recoveryOperationIdIn($applied['output']);

        deployRecoveredRelease($directory);

        $resumed = recoverHostRun($directory, ['--resume', '--target', 'parity-target', '--operation', $operation]);
        expect($resumed['exit'])->toBe(0, $resumed['output']);

        $template = [$directory, $applied, $resumed];
    }

    [$directory, $applied, $resumed] = $template;

    return copyRecoveryTemplate($directory, $scratch, $applied, $resumed);
}

/**
 * copyScratchTemplate() for a recovery host, and the results of the runs that
 * built it, re-addressed to $scratch.
 *
 * Resolving the run environment afterwards writes the parity registry and the
 * copy the prerequisites check reads for $scratch, exactly as the next
 * recover-host run would, so the copied host starts in the state a fresh one
 * reaches before its first run.
 *
 * @param  array{exit: int, output: string}  ...$results
 * @return list<array{exit: int, output: string}>
 */
function copyRecoveryTemplate(string $template, string $scratch, array ...$results): array
{
    copyScratchTemplate($template, $scratch);
    recoveryEnv($scratch);

    return array_map(
        fn (array $result): array => [
            'exit' => $result['exit'],
            'output' => str_replace($template, $scratch, $result['output']),
        ],
        $results,
    );
}

/*
|--------------------------------------------------------------------------
| provision-target harness
|--------------------------------------------------------------------------
|
| The simulated host that provision-target and every installer it delegates
| to run against, shared by ProvisionTargetTest (the operation),
| ProvisionTargetPreconditionsTest (what it refuses before mutating anything),
| ProvisionTargetConfigureHandoffTest (what each mode answers once the
| operator has written shared/.env) and ProvisionTargetMalformedEnvTest (a
| shared/.env that is not a regular file):
| the run and its logs; the fixture registry — one active staging target and
| two planned production ones, among them the synthetic `demo-shop` brand;
| the logging stubs that do the real work inside the scratch directory; the
| fixture filesystem with its owner table and its staging neighbour.
*/

function provisionScript(): string
{
    return base_path('infrastructure/scripts/provision-target');
}

function provisionScratchDir(): string
{
    $dir = sys_get_temp_dir().'/provision-target-'.uniqid('', true).'-'.getmypid();

    foreach (['', '/bin', '/fs', '/log', '/svc', '/toggles'] as $sub) {
        expect(@mkdir($dir.$sub, 0o755, true))->toBeTrue("could not create scratch directory: {$dir}{$sub}");
    }

    return $dir;
}

function provisionCleanup(string $dir): void
{
    exec('rm -rf '.escapeshellarg($dir));
}

function provisionWriteStub(string $path, string $content): void
{
    file_put_contents($path, $content);
    chmod($path, 0o755);
}

/**
 * @param  list<string>  $arguments
 * @param  array<string, string>  $env
 * @return array{0: int, 1: string}
 */
function provisionRun(array $arguments, array $env, ?string $script = null): array
{
    // The scratch bundle, not the repository's own copy. provision-target
    // resolves its library, its registry and every installer relative to
    // itself, so running the repository's copy against a fixture registry
    // would test a bundle nobody ships: half this file, half that one. The
    // fixture names its bundle, and this is a harness detail rather than
    // something the script reads, so it never reaches the subprocess.
    $script ??= $env['RATEGURU_PROVISION_BUNDLE_SCRIPT'] ?? provisionScript();
    unset($env['RATEGURU_PROVISION_BUNDLE_SCRIPT']);

    $descriptors = [1 => ['pipe', 'w'], 2 => ['redirect', 1]];
    $process = proc_open(
        array_merge(['bash', $script], $arguments),
        $descriptors,
        $pipes,
        null,
        $env,
    );

    expect($process)->not->toBeFalse('could not start the provision-target subprocess');

    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    return [proc_close($process), $output];
}

function provisionLog(string $scratch, string $name): string
{
    $path = $scratch.'/log/'.$name;

    return is_file($path) ? (string) file_get_contents($path) : '';
}

/**
 * A synthetic production brand whose every identity, path, pool, socket,
 * program, queue, scheduler and site name is unique and appears nowhere in
 * this repository.
 *
 * @return array<string, mixed>
 */
function provisionDemoTarget(): array
{
    return [
        'id' => 'demo-shop',
        'lifecycle' => 'planned',
        'environment_class' => 'production',
        'application_root' => '/home/www/rateguru/production/demo-shop',
        'runtime_user' => 'rateguru-demo-shop',
        'runtime_group' => 'rateguru-demo-shop',
        'deploy_user' => 'deploy-rateguru-demo-shop',
        'code_group' => 'rateguru-demo-shop-code',
        'incoming_artifacts' => '/home/deploy-rateguru-demo-shop/incoming',
        'release_retention' => 10,
        'database' => ['name' => 'rateguru_demo_shop', 'application_role' => 'rateguru_demo_shop_app'],
        'health' => ['url' => 'http://127.0.0.1/', 'host_header' => 'demo-shop.internal'],
        // Present in the registry and deliberately never rendered anywhere:
        // provisioning must not be able to put a target on the public internet.
        'public_hostnames' => ['demo-shop.example'],
        'backup' => [
            'namespace' => 'demo-shop',
            'local_retention_days' => 30,
            'offsite_retention_days' => 90,
            'minimum_retained_backups' => 2,
        ],
        'php_fpm' => ['pool' => 'rateguru-demo-shop', 'socket' => '/run/php/rateguru-demo-shop.sock'],
        'supervisor' => ['program' => 'rateguru-demo-shop-queue', 'queue' => 'rateguru-demo-shop'],
        'scheduler' => ['name' => 'rateguru-demo-shop-scheduler'],
        'nginx' => ['site_name' => 'rateguru-demo-shop', 'internal_hostname' => 'demo-shop.internal'],
        'environment_template' => 'infrastructure/templates/environment/demo-shop.env.example',
    ];
}

/**
 * The fixture registry: the committed one plus demo-shop — with the committed
 * targets' lifecycles replaced by $lifecycles, as committedRegistryWithLifecycles().
 *
 * @param  array<string, mixed>  $overrides  dot-free key => value applied to demo-shop
 * @param  array<string, string>  $lifecycles
 */
function provisionRegistryJson(array $overrides = [], ?string $lifecycle = null, array $lifecycles = []): string
{
    $registry = committedRegistryWithLifecycles($lifecycles);

    $demo = provisionDemoTarget();

    foreach ($overrides as $key => $value) {
        $demo[$key] = $value;
    }

    if ($lifecycle !== null) {
        $demo['lifecycle'] = $lifecycle;
    }

    $registry['targets']['demo-shop'] = $demo;

    return json_encode($registry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
}

/**
 * A scratch copy of the whole infrastructure tree, so the shipped orchestrator
 * and the shipped installers run from one trusted bundle whose registry is the
 * fixture's.
 */
function provisionRepo(string $scratch, string $registryJson, bool $widenActiveAllowlist = false): string
{
    $repo = $scratch.'/repo';

    if (! is_dir($repo)) {
        @mkdir($repo, 0o755, true);
        exec('cp -R '.escapeshellarg(base_path('infrastructure')).' '.escapeshellarg($repo.'/infrastructure').' 2>&1', $out, $code);
        expect($code)->toBe(0, 'could not copy the infrastructure tree: '.implode("\n", $out));
    }

    file_put_contents($repo.'/infrastructure/config/deployment-targets.json', $registryJson);

    // The shipped validator allows only its reviewed targets to be active.
    // The activation-parity test needs one more, so it widens the allowlist
    // in this scratch copy only — the shipped rule is asserted in its own
    // test.
    $targets = $repo.'/infrastructure/scripts/targets';
    $source = File::get(base_path('infrastructure/scripts/targets'));

    if ($widenActiveAllowlist) {
        $source = str_replace(
            '[[ "${lifecycle}" == "active" ]] && ! active_allowed "${target_id}"',
            'false',
            $source,
        );
        expect($source)->toContain("if false; then\n        problem \"\${target_id}: lifecycle=active is currently allowed");
    }

    file_put_contents($targets, $source);
    chmod($targets, 0o755);

    return $repo;
}

function provisionWriteStubs(string $scratch): void
{
    // stat: type from the real scratch filesystem (with a type-table override
    // so a plain fixture file can present as a socket), owner/group from the
    // fixture ownership table, mode real.
    provisionWriteStub($scratch.'/bin/stat', <<<'STUB'
        #!/bin/bash
        path="${!#}"
        if [[ -L "${path}" ]]; then ftype="symbolic link"
        elif [[ -d "${path}" ]]; then ftype="directory"
        elif [[ -S "${path}" ]]; then ftype="socket"
        elif [[ -f "${path}" ]]; then
            ftype="regular file"
            row_t="$(PATH="${STUB_REAL_PATH}" awk -F'|' -v p="${path}" '$1 == p && $2 == "TYPE" { print $3; exit }' "${STUB_TYPE_TABLE}" 2>/dev/null)"
            [[ -n "${row_t}" ]] && ftype="${row_t}"
        elif [[ -e "${path}" ]]; then ftype="other"
        else exit 1; fi
        mode="$(PATH="${STUB_REAL_PATH}" stat -c '%a' -- "${path}" 2>/dev/null)" \
            || mode="$(PATH="${STUB_REAL_PATH}" stat -f '%Mp%Lp' "${path}" 2>/dev/null)" || exit 1
        mode="$(printf '%o' $(( 8#${mode} )))"
        row="$(PATH="${STUB_REAL_PATH}" awk -F'|' -v p="${path}" '$1 == p && $2 != "TYPE" { print $2 "|" $3; found = 1; exit } END { exit !found }' "${STUB_OWNER_TABLE}" 2>/dev/null)" || row=""
        if [[ -z "${row}" ]]; then
            row="$(PATH="${STUB_REAL_PATH}" stat -c '%U|%G' -- "${path}" 2>/dev/null)" \
                || row="$(PATH="${STUB_REAL_PATH}" stat -f '%Su|%Sg' "${path}" 2>/dev/null)" || exit 1
        fi
        printf '%s|%s|%s\n' "${ftype}" "${row}" "${mode}"
        STUB);

    // chown: records the invocation and upserts the ownership row for exactly
    // the path given — never recursive, exactly like the real tool.
    provisionWriteStub($scratch.'/bin/chown', <<<'STUB'
        #!/bin/bash
        printf 'chown %s\n' "$*" >> "${STUB_LOG}/chown.log"
        owner_group=""; path=""
        for arg in "$@"; do
            case "${arg}" in
                --) ;;
                -*) ;;
                *) if [[ -z "${owner_group}" ]]; then owner_group="${arg}"; else path="${arg}"; fi ;;
            esac
        done
        owner="${owner_group%%:*}"; group="${owner_group##*:}"
        tmp="${STUB_OWNER_TABLE}.tmp"
        PATH="${STUB_REAL_PATH}" awk -F'|' -v p="${path}" '$1 != p' "${STUB_OWNER_TABLE}" > "${tmp}" 2>/dev/null || : > "${tmp}"
        printf '%s|%s|%s\n' "${path}" "${owner}" "${group}" >> "${tmp}"
        PATH="${STUB_REAL_PATH}" mv "${tmp}" "${STUB_OWNER_TABLE}"
        exit 0
        STUB);

    provisionWriteStub($scratch.'/bin/chmod', <<<'STUB'
        #!/bin/bash
        printf 'chmod %s\n' "$*" >> "${STUB_LOG}/chmod.log"
        PATH="${STUB_REAL_PATH}" chmod "$@"
        STUB);

    provisionWriteStub($scratch.'/bin/install', <<<'STUB'
        #!/bin/bash
        printf 'install %s\n' "$*" >> "${STUB_LOG}/install.log"
        PATH="${STUB_REAL_PATH}" install "$@"
        STUB);

    // groupadd/useradd/usermod: mutate the fixture group/passwd files the way
    // the real shadow tools mutate /etc — never deleting, never renumbering.
    provisionWriteStub($scratch.'/bin/groupadd', <<<'STUB'
        #!/bin/bash
        printf 'groupadd %s\n' "$*" >> "${STUB_LOG}/identity.log"
        name="${!#}"
        if PATH="${STUB_REAL_PATH}" grep -q "^${name}:" "${STUB_GROUP_FILE}"; then exit 9; fi
        max="$(PATH="${STUB_REAL_PATH}" awk -F: 'BEGIN { m = 4999 } $3 > m && $3 < 60000 { m = $3 } END { print m }' "${STUB_GROUP_FILE}")"
        printf '%s:x:%s:\n' "${name}" "$((max + 1))" >> "${STUB_GROUP_FILE}"
        exit 0
        STUB);

    provisionWriteStub($scratch.'/bin/useradd', <<<'STUB'
        #!/bin/bash
        printf 'useradd %s\n' "$*" >> "${STUB_LOG}/identity.log"
        login="${!#}"
        gid_name=""; home=""; shell=""; prev=""
        for arg in "$@"; do
            case "${prev}" in
                --gid) gid_name="${arg}" ;;
                --home-dir) home="${arg}" ;;
                --shell) shell="${arg}" ;;
            esac
            prev="${arg}"
        done
        if PATH="${STUB_REAL_PATH}" grep -q "^${login}:" "${STUB_PASSWD_FILE}"; then exit 9; fi
        gid="$(PATH="${STUB_REAL_PATH}" awk -F: -v g="${gid_name}" '$1 == g { print $3; exit }' "${STUB_GROUP_FILE}")"
        [[ -n "${gid}" ]] || exit 6
        max="$(PATH="${STUB_REAL_PATH}" awk -F: 'BEGIN { m = 4999 } $3 > m && $3 < 60000 { m = $3 } END { print m }' "${STUB_PASSWD_FILE}")"
        printf '%s:x:%s:%s::%s:%s\n' "${login}" "$((max + 1))" "${gid}" "${home}" "${shell}" >> "${STUB_PASSWD_FILE}"
        exit 0
        STUB);

    provisionWriteStub($scratch.'/bin/usermod', <<<'STUB'
        #!/bin/bash
        printf 'usermod %s\n' "$*" >> "${STUB_LOG}/identity.log"
        login="${!#}"
        groups=""; prev=""
        for arg in "$@"; do
            if [[ "${prev}" == "--groups" || "${prev}" == "-G" ]]; then groups="${arg}"; fi
            prev="${arg}"
        done
        tmp="${STUB_GROUP_FILE}.tmp"
        PATH="${STUB_REAL_PATH}" awk -F: -v OFS=: -v g="${groups}" -v u="${login}" '
            $1 == g {
                if ($4 == "") { $4 = u }
                else if (index("," $4 ",", "," u ",") == 0) { $4 = $4 "," u }
            }
            { print }
        ' "${STUB_GROUP_FILE}" > "${tmp}"
        PATH="${STUB_REAL_PATH}" mv "${tmp}" "${STUB_GROUP_FILE}"
        exit 0
        STUB);

    // systemctl: stateful. A reload respawns the simulated Nginx workers with
    // whatever supplementary groups www-data holds AT THAT MOMENT, which is
    // exactly why a reload is what fixes stale workers on a real host.
    provisionWriteStub($scratch.'/bin/systemctl', <<<'STUB'
        #!/bin/bash
        printf 'systemctl %s\n' "$*" >> "${STUB_LOG}/systemctl.log"
        respawn_nginx_workers() {
            gids="$(PATH="${STUB_REAL_PATH}" awk -F: -v u=www-data '
                $1 == u { own = $3 }
                ($4 ~ ("(^|,)" u "(,|$)")) { extra = extra " " $3 }
                END { printf "%s%s", own, extra }
            ' "${STUB_GROUP_FILE}")"
            PATH="${STUB_REAL_PATH}" rm -rf "${STUB_FS}/proc"
            : > "${STUB_FS}/nginx-worker-pids.txt"
            for pid in 9001 9002; do
                PATH="${STUB_REAL_PATH}" mkdir -p "${STUB_FS}/proc/${pid}"
                printf 'Name:\tnginx\nGroups:\t%s \n' "${gids}" > "${STUB_FS}/proc/${pid}/status"
                printf '%s\n' "${pid}" >> "${STUB_FS}/nginx-worker-pids.txt"
            done
        }
        # PHP-FPM creates a pool's socket when it loads that pool's configuration,
        # and never before — and drops the socket of a pool whose configuration is
        # gone. The fixture used to place the sockets itself, which is a state no
        # host can be in — a socket for a pool that does not exist yet — and it meant
        # a verification could pass without anything having produced them.
        #
        # So a reload RECONCILES: after it, the sockets under /run/php are exactly
        # the ones the installed pools declare. Creating without removing would have
        # left a socket behind for a pool somebody deleted, which is the same kind of
        # impossible state in the other direction — a verification passing on
        # evidence of a pool that no longer exists.
        #
        # /run/php is PHP-FPM's own directory here, so the reconciliation is scoped
        # to it: table rows for anything outside it are never touched.
        sync_fpm_sockets() {
            local conf listen owner group mode declared socket
            PATH="${STUB_REAL_PATH}" mkdir -p "${STUB_FS}/run/php"
            declared=""
            for conf in "${STUB_FS}"/etc/php/*/fpm/pool.d/*.conf; do
                [[ -f "${conf}" ]] || continue
                listen="$(PATH="${STUB_REAL_PATH}" sed -n 's/^[[:space:]]*listen[[:space:]]*=[[:space:]]*//p' "${conf}" | PATH="${STUB_REAL_PATH}" head -n 1)"
                [[ "${listen}" == /run/php/*.sock ]] || continue
                owner="$(PATH="${STUB_REAL_PATH}" sed -n 's/^[[:space:]]*listen\.owner[[:space:]]*=[[:space:]]*//p' "${conf}" | PATH="${STUB_REAL_PATH}" head -n 1)"
                group="$(PATH="${STUB_REAL_PATH}" sed -n 's/^[[:space:]]*listen\.group[[:space:]]*=[[:space:]]*//p' "${conf}" | PATH="${STUB_REAL_PATH}" head -n 1)"
                mode="$(PATH="${STUB_REAL_PATH}" sed -n 's/^[[:space:]]*listen\.mode[[:space:]]*=[[:space:]]*//p' "${conf}" | PATH="${STUB_REAL_PATH}" head -n 1)"
                PATH="${STUB_REAL_PATH}" touch "${STUB_FS}${listen}"
                PATH="${STUB_REAL_PATH}" chmod "${mode:-0660}" "${STUB_FS}${listen}"
                # The stat stub reads the type from this table for regular files,
                # and the owner from the owner table, so both have to say socket.
                PATH="${STUB_REAL_PATH}" grep -v "^${STUB_FS}${listen}|" "${STUB_TYPE_TABLE}" > "${STUB_TYPE_TABLE}.tmp" 2>/dev/null || : > "${STUB_TYPE_TABLE}.tmp"
                printf '%s|TYPE|socket\n' "${STUB_FS}${listen}" >> "${STUB_TYPE_TABLE}.tmp"
                PATH="${STUB_REAL_PATH}" mv "${STUB_TYPE_TABLE}.tmp" "${STUB_TYPE_TABLE}"
                PATH="${STUB_REAL_PATH}" grep -v "^${STUB_FS}${listen}|" "${STUB_OWNER_TABLE}" > "${STUB_OWNER_TABLE}.tmp" 2>/dev/null || : > "${STUB_OWNER_TABLE}.tmp"
                printf '%s|%s|%s\n' "${STUB_FS}${listen}" "${owner:-www-data}" "${group:-www-data}" >> "${STUB_OWNER_TABLE}.tmp"
                PATH="${STUB_REAL_PATH}" mv "${STUB_OWNER_TABLE}.tmp" "${STUB_OWNER_TABLE}"
                declared="${declared} ${STUB_FS}${listen}"
            done

            # Whatever is left in /run/php that no installed pool declares is the
            # socket of a pool that is gone, and a reload is where PHP-FPM unlinks it.
            for socket in "${STUB_FS}"/run/php/*.sock; do
                [[ -e "${socket}" ]] || continue
                case " ${declared} " in
                    *" ${socket} "*) continue ;;
                esac
                PATH="${STUB_REAL_PATH}" rm -f "${socket}"
                PATH="${STUB_REAL_PATH}" grep -v "^${socket}|" "${STUB_TYPE_TABLE}" > "${STUB_TYPE_TABLE}.tmp" 2>/dev/null || : > "${STUB_TYPE_TABLE}.tmp"
                PATH="${STUB_REAL_PATH}" mv "${STUB_TYPE_TABLE}.tmp" "${STUB_TYPE_TABLE}"
                PATH="${STUB_REAL_PATH}" grep -v "^${socket}|" "${STUB_OWNER_TABLE}" > "${STUB_OWNER_TABLE}.tmp" 2>/dev/null || : > "${STUB_OWNER_TABLE}.tmp"
                PATH="${STUB_REAL_PATH}" mv "${STUB_OWNER_TABLE}.tmp" "${STUB_OWNER_TABLE}"
            done
        }
        cmd=""; unit=""
        for arg in "$@"; do
            case "${arg}" in
                --quiet) ;;
                *) if [[ -z "${cmd}" ]]; then cmd="${arg}"; else unit="${arg}"; fi ;;
            esac
        done
        unit="${unit%.service}"
        case "${cmd}" in
            is-enabled) [[ -e "${STUB_SVC_STATE}/${unit}.enabled" ]] ;;
            is-active)  [[ -e "${STUB_SVC_STATE}/${unit}.active" ]] ;;
            enable)  touch "${STUB_SVC_STATE}/${unit}.enabled" ;;
            disable) rm -f "${STUB_SVC_STATE}/${unit}.enabled" ;;
            start)
                touch "${STUB_SVC_STATE}/${unit}.active"
                if [[ "${unit}" == nginx ]]; then respawn_nginx_workers; fi
                if [[ "${unit}" == *fpm* ]]; then sync_fpm_sockets; fi
                if [[ "${unit}" == postgresql ]]; then touch "${STUB_SVC_STATE}/postgresql@18-main.active"; fi
                ;;
            stop)
                rm -f "${STUB_SVC_STATE}/${unit}.active"
                if [[ "${unit}" == *fpm* ]]; then PATH="${STUB_REAL_PATH}" rm -f "${STUB_FS}"/run/php/*.sock; fi
                ;;
            reload|restart)
                [[ -e "${STUB_SVC_STATE}/${unit}.active" ]] || exit 1
                # A reload that fails loads nothing, so it creates no socket.
                [[ -e "${STUB_TOGGLES}/${unit}-reload-fail" ]] && exit 1
                if [[ "${unit}" == nginx ]]; then respawn_nginx_workers; fi
                if [[ "${unit}" == *fpm* ]]; then sync_fpm_sockets; fi
                ;;
            *) exit 0 ;;
        esac
        STUB);

    provisionWriteStub($scratch.'/bin/pgrep', <<<'STUB'
        #!/bin/bash
        [[ -s "${STUB_FS}/nginx-worker-pids.txt" ]] || exit 1
        PATH="${STUB_REAL_PATH}" cat "${STUB_FS}/nginx-worker-pids.txt"
        STUB);

    foreach (['nginx' => 'nginx', 'sshd' => 'sshd', 'php-fpm8.5' => 'php-fpm'] as $bin => $log) {
        provisionWriteStub($scratch.'/bin/'.$bin, <<<STUB
            #!/bin/bash
            printf '{$log} %s\\n' "\$*" >> "\${STUB_LOG}/{$log}.log"
            [[ -e "\${STUB_TOGGLES}/{$log}-t-fail" ]] && exit 1
            exit 0
            STUB);
    }

    provisionWriteStub($scratch.'/bin/supervisorctl', <<<'STUB'
        #!/bin/bash
        printf 'supervisorctl %s\n' "$*" >> "${STUB_LOG}/supervisorctl.log"
        case "${1:-}" in
            reread)
                [[ -e "${STUB_TOGGLES}/supervisor-reread-fail" ]] && { echo "ERROR: CANT_REREAD bad config"; exit 0; }
                echo "No config updates to processes"
                ;;
            status)
                echo "${2:-unknown}: ERROR (no such process)"
                exit 1
                ;;
        esac
        exit 0
        STUB);

    // One stub per child installer the services installer coordinates but
    // this operation does not exercise directly. Each answers verify from its
    // own compliance toggle and records every invocation, so a test can prove
    // both what was asked and what was never asked.
    foreach ([
        'runtime-installer', 'operations-installer', 'perimeter-installer',
        'media-fetch-installer', 'nginx-brotli-installer', 'trusted-proxies-installer', 'quic-listener-installer', 'public-storage-installer', 'file-host-installer', 'mail-capture-installer', 'verify-mail-capture',
        'nightwatch-installer', 'mail-signing-installer', 'mail-gateway-installer',
    ] as $child) {
        provisionWriteStub($scratch.'/bin/'.$child, <<<'STUB'
            #!/bin/bash
            me="$(basename "$0")"
            printf '%s %s\n' "${me}" "$*" >> "${STUB_LOG}/children.log"
            case "$*" in
                # The closed allowlist question, answered the way the real
                # installer answers it: staging-main records a deployment
                # marker, and no other target does.
                *--supports-deployment-marker*)
                    [[ "$*" == *"--target staging-main"* ]] && exit 0
                    exit 1
                    ;;
                *--check*)
                    [[ -e "${STUB_TOGGLES}/${me}-check-fail" ]] && exit 1
                    exit 0
                    ;;
                *--apply*)
                    [[ -e "${STUB_TOGGLES}/${me}-apply-fail" ]] && exit 1
                    touch "${STUB_TOGGLES}/${me}-compliant"
                    exit 0
                    ;;
                *)
                    [[ -e "${STUB_TOGGLES}/${me}-compliant" ]] && exit 0
                    exit 1
                    ;;
            esac
            STUB);
    }

    writePostgresSettingsStubs($scratch);
}

function provisionOwnerTableAdd(string $scratch, string $physical, string $owner, string $group): void
{
    $table = $scratch.'/fs/owner-table.txt';
    $rows = array_filter(
        explode("\n", (string) @file_get_contents($table)),
        fn (string $row): bool => $row !== '' && ! str_starts_with($row, $physical.'|'),
    );
    $rows[] = "{$physical}|{$owner}|{$group}";
    file_put_contents($table, implode("\n", $rows)."\n");
}

/**
 * @return array<string, array{0: string, 1: string}> physical => [owner, group]
 */
function provisionOwnerTableRows(string $scratch): array
{
    $rows = [];

    foreach (explode("\n", (string) @file_get_contents($scratch.'/fs/owner-table.txt')) as $line) {
        if ($line === '') {
            continue;
        }

        [$path, $owner, $group] = explode('|', $line);
        $rows[$path] = [$owner, $group];
    }

    return $rows;
}

/**
 * The host roots install-bootstrap-host-layout treats as prerequisites in
 * every target-scoped run: logical path => [owner, group, mode].
 *
 * @return array<string, array{0: string, 1: string, 2: int}>
 */
function provisionHostRoots(): array
{
    return [
        '/home/www/rateguru' => ['root', 'root', 0o755],
        '/home/www/rateguru/config' => ['root', 'root', 0o755],
        '/home/www/rateguru/bin' => ['root', 'root', 0o755],
        '/home/www/rateguru/backups' => ['root', 'root', 0o700],
        '/home/www/rateguru/run' => ['root', 'root', 0o700],
        '/var/log/rateguru' => ['root', 'root', 0o750],
    ];
}

/**
 * The active staging neighbour, built exactly as a converged host has it, so
 * "provisioning a new target changed nothing about the live one" is proved
 * against real state rather than against absence.
 */
function provisionBuildStagingNeighbour(string $scratch): void
{
    $fs = $scratch.'/fs';
    $root = $fs.'/home/www/rateguru/staging';

    foreach ([
        '/releases/20240101120000', '/shared/storage/logs', '/shared/storage/app/public',
        '/locks', '/deployments',
    ] as $sub) {
        @mkdir($root.$sub, 0o755, true);
    }

    chmod($root.'/releases', 0o2750);
    chmod($root.'/shared', 0o2770);
    chmod($root.'/shared/storage', 0o2770);
    chmod($root.'/shared/storage/logs', 0o2770);
    chmod($root.'/locks', 0o2750);
    chmod($root.'/deployments', 0o2750);

    file_put_contents($root.'/shared/.env', "APP_KEY=base64:STAGING-ENV-SENTINEL\n");
    file_put_contents($root.'/shared/storage/app/public/upload.jpg', 'STAGING-UPLOAD-SENTINEL');
    file_put_contents($root.'/shared/storage/logs/laravel.log', "STAGING-LOG-SENTINEL\n");
    file_put_contents($root.'/releases/20240101120000/artisan', "<?php // STAGING-RELEASE-SENTINEL\n");
    symlink($root.'/releases/20240101120000', $root.'/current');
    symlink($root.'/releases/20240101120000', $root.'/previous');

    @mkdir($fs.'/home/deploy-rateguru-staging/.ssh', 0o700, true);
    @mkdir($fs.'/home/deploy-rateguru-staging/incoming', 0o750, true);
    file_put_contents($fs.'/home/deploy-rateguru-staging/.ssh/authorized_keys', "ssh-ed25519 AAAA-STAGING-KEY sentinel\n");

    foreach ([
        '/etc/nginx/sites-available/rateguru-staging' => 'infrastructure/config/nginx/rateguru-staging',
        '/etc/php/8.5/fpm/pool.d/rateguru-staging.conf' => 'infrastructure/config/php-fpm/rateguru-staging.conf',
        '/etc/supervisor/conf.d/rateguru-staging-queue.conf' => 'infrastructure/config/supervisor/rateguru-staging-queue.conf',
        '/etc/cron.d/rateguru-staging-scheduler' => 'infrastructure/config/cron/rateguru-staging-scheduler',
    ] as $installed => $committed) {
        copy(base_path($committed), $fs.$installed);
        chmod($fs.$installed, 0o644);
        provisionOwnerTableAdd($scratch, $fs.$installed, 'root', 'root');
    }

    symlink('/etc/nginx/sites-available/rateguru-staging', $fs.'/etc/nginx/sites-enabled/rateguru-staging');

}

/**
 * Build the simulated host and return the environment provision-target and
 * every installer it delegates to run against.
 *
 * Options:
 *   registry:             JSON override for the whole fixture registry
 *   demoOverrides:        dot-free key => value applied to the demo-shop entry
 *   demoLifecycle:        lifecycle override for demo-shop
 *   widenActiveAllowlist: allow more than one active target in the scratch
 *                         validator (activation-parity scenario only)
 *   euid:                 string (default '0')
 *   passwdExtra:          extra fixture /etc/passwd lines
 *   groupExtra:           extra fixture /etc/group lines
 *   omitHostRoots:        list<string> host roots NOT created
 *
 * @param  array<string, mixed>  $options
 * @return array<string, string>
 */
function provisionFixture(string $scratch, array $options = []): array
{
    $fs = $scratch.'/fs';

    $registryJson = $options['registry']
        ?? provisionRegistryJson($options['demoOverrides'] ?? [], $options['demoLifecycle'] ?? null);

    $repo = provisionRepo($scratch, $registryJson, (bool) ($options['widenActiveAllowlist'] ?? false));

    foreach ([
        '/home', '/var/log', '/etc/nginx/sites-available', '/etc/nginx/sites-enabled',
        '/etc/php/8.5/fpm/pool.d', '/etc/supervisor/conf.d', '/etc/cron.d',
        '/etc/ssh/sshd_config.d', '/etc/postgresql/18/main/conf.d', '/usr/bin', '/run/php', '/var/backups',
    ] as $sub) {
        @mkdir($fs.$sub, 0o755, true);
    }

    touch($fs.'/usr/bin/php8.5');

    file_put_contents($fs.'/owner-table.txt', '');
    file_put_contents($fs.'/type-table.txt', '');

    $omitted = $options['omitHostRoots'] ?? [];

    foreach (provisionHostRoots() as $logical => [$owner, $group, $mode]) {
        if (in_array($logical, $omitted, true)) {
            continue;
        }

        @mkdir($fs.$logical, 0o755, true);
        chmod($fs.$logical, $mode);
        provisionOwnerTableAdd($scratch, $fs.$logical, $owner, $group);
    }

    // The shared namespace every production target sits in. Host
    // infrastructure: root-owned and traversable, so a runtime user can reach
    // its own tree through it. `legacyNamespace` reproduces the state a real
    // host that predates the multi-target registry is actually in, where this
    // directory was ONE production application's root.
    @mkdir($fs.'/home/www/rateguru/production', 0o755, true);

    if ($options['legacyNamespace'] ?? false) {
        chmod($fs.'/home/www/rateguru/production', 0o2750);
        provisionOwnerTableAdd($scratch, $fs.'/home/www/rateguru/production', 'deploy-rateguru', 'rateguru-production-code');
    } else {
        provisionOwnerTableAdd($scratch, $fs.'/home/www/rateguru/production', 'root', 'root');
    }

    file_put_contents($fs.'/etc-passwd', implode("\n", array_merge([
        'root:x:0:0:root:/root:/bin/bash',
        'www-data:x:33:33::/var/www:/usr/sbin/nologin',
        'postgres:x:110:118::/var/lib/postgresql:/bin/bash',
        'rateguru-staging:x:5001:5001::/home/www/rateguru/staging:/usr/sbin/nologin',
        'deploy-rateguru-staging:x:5002:5002::/home/deploy-rateguru-staging:/bin/bash',
    ], $options['passwdExtra'] ?? []))."\n");

    file_put_contents($fs.'/etc-group', implode("\n", array_merge([
        'root:x:0:',
        'www-data:x:33:',
        'postgres:x:118:',
        'rateguru-staging:x:5001:',
        'deploy-rateguru-staging:x:5002:',
        'rateguru-staging-code:x:5010:rateguru-staging,deploy-rateguru-staging,www-data',
    ], $options['groupExtra'] ?? []))."\n");

    provisionWriteStubs($scratch);
    provisionBuildStagingNeighbour($scratch);

    // The host's installed runtime registry. A prepared host has the same
    // revision the trusted bundle carries; the tests that matter here are the
    // ones that make it differ.
    @mkdir($fs.'/home/www/rateguru/etc', 0o755, true);
    file_put_contents(
        $fs.'/home/www/rateguru/etc/deployment-targets.json',
        $options['installedRegistryJson'] ?? File::get($repo.'/infrastructure/config/deployment-targets.json'),
    );

    // The demo pool's socket, as a running PHP-FPM would present it.

    // Nginx workers that predate every RateGuru code group — the state a real
    // host is in before its first reload.
    @mkdir($fs.'/proc/4101', 0o755, true);
    file_put_contents($fs.'/proc/4101/status', "Name:\tnginx\nGroups:\t33 \n");
    file_put_contents($fs.'/nginx-worker-pids.txt', "4101\n");

    // Every base host service is already enabled and running: provisioning
    // runs on a prepared host and never starts one.
    foreach (['ssh', 'cron', 'nginx', 'postgresql', 'postgresql@18-main', 'redis-server', 'supervisor', 'php8.5-fpm'] as $unit) {
        touch($scratch.'/svc/'.$unit.'.enabled');
        touch($scratch.'/svc/'.$unit.'.active');
    }

    // The host-wide children a target-scoped run never converges are already
    // compliant, so their state can never be mistaken for something this
    // operation did.
    foreach ([
        'runtime-installer', 'operations-installer', 'perimeter-installer',
        'media-fetch-installer', 'nginx-brotli-installer', 'trusted-proxies-installer', 'quic-listener-installer', 'public-storage-installer', 'file-host-installer', 'mail-capture-installer', 'verify-mail-capture',
        'nightwatch-installer',
    ] as $child) {
        touch($scratch.'/toggles/'.$child.'-compliant');
    }

    $realPath = getenv('PATH') ?: '/usr/bin:/bin';

    $env = [
        'PATH' => $realPath,
        'HOME' => getenv('HOME') ?: '/tmp',
        'RATEGURU_ALLOW_TEST_OVERRIDES' => 'true',

        // The orchestrator, run from the scratch bundle. There is deliberately
        // no seam for the library or the registry it resolves: it reads the
        // `common` and the `config/deployment-targets.json` beside itself, so
        // the bundle under test is the one that decides what provisioning
        // means.
        'RATEGURU_PROVISION_BUNDLE_SCRIPT' => $repo.'/infrastructure/scripts/provision-target',
        'RATEGURU_DEPLOYMENT_CONF_FILE' => base_path('infrastructure/templates/deployment.conf.example'),

        // The host's installed operational bundle, as a prerequisite rather
        // than as an implementation: a verify gate that answers from its own
        // compliance toggle, and the runtime registry it would have installed.
        'RATEGURU_PROVISION_OPERATIONS_BIN' => $scratch.'/bin/operations-installer',
        'RATEGURU_PROVISION_INSTALLED_REGISTRY' => $options['installedRegistry'] ?? $fs.'/home/www/rateguru/etc/deployment-targets.json',
        'RATEGURU_TARGET_REGISTRY_FILE' => $repo.'/infrastructure/config/deployment-targets.json',
        'RATEGURU_TARGETS_CLI' => $repo.'/infrastructure/scripts/targets',
        'RATEGURU_PROVISION_EUID' => $options['euid'] ?? '0',
        // The machine's lock. Targets share a host, so an apply claims it for
        // the whole run; the fixture points it at the simulated host's own
        // run root rather than the real one.
        'RATEGURU_HOST_LOCK_ROOT' => $options['lockRoot'] ?? $fs.'/home/www/rateguru/run',
        'RATEGURU_PROVISION_FS_ROOT' => $fs,
        'RATEGURU_PROVISION_RUNTIME_BIN' => $scratch.'/bin/runtime-installer',
        'RATEGURU_PROVISION_HOSTLAYOUT_BIN' => $repo.'/infrastructure/scripts/install-bootstrap-host-layout',
        'RATEGURU_PROVISION_SERVICES_BIN' => $repo.'/infrastructure/scripts/install-bootstrap-services',

        // The real host-layout installer, against the simulated host.
        'RATEGURU_HOSTLAYOUT_EUID' => '0',
        'RATEGURU_HOSTLAYOUT_FS_ROOT' => $fs,
        'RATEGURU_HOSTLAYOUT_PASSWD_FILE' => $fs.'/etc-passwd',
        'RATEGURU_HOSTLAYOUT_GROUP_FILE' => $fs.'/etc-group',
        'RATEGURU_HOSTLAYOUT_SOURCE_REGISTRY' => $repo.'/infrastructure/config/deployment-targets.json',
        'RATEGURU_HOSTLAYOUT_STAT_BIN' => $scratch.'/bin/stat',
        'RATEGURU_HOSTLAYOUT_INSTALL_BIN' => $scratch.'/bin/install',
        'RATEGURU_HOSTLAYOUT_CHOWN_BIN' => $scratch.'/bin/chown',
        'RATEGURU_HOSTLAYOUT_CHMOD_BIN' => $scratch.'/bin/chmod',
        'RATEGURU_HOSTLAYOUT_GROUPADD_BIN' => $scratch.'/bin/groupadd',
        'RATEGURU_HOSTLAYOUT_USERADD_BIN' => $scratch.'/bin/useradd',
        'RATEGURU_HOSTLAYOUT_USERMOD_BIN' => $scratch.'/bin/usermod',

        // The real services installer, against the same simulated host.
        'RATEGURU_BOOTSTRAPSVC_EUID' => '0',
        'RATEGURU_BOOTSTRAPSVC_FS_ROOT' => $fs,
        'RATEGURU_BOOTSTRAPSVC_PASSWD_FILE' => $fs.'/etc-passwd',
        'RATEGURU_BOOTSTRAPSVC_GROUP_FILE' => $fs.'/etc-group',
        'RATEGURU_BOOTSTRAPSVC_SOURCE_REGISTRY' => $repo.'/infrastructure/config/deployment-targets.json',
        'RATEGURU_BOOTSTRAPSVC_PGREP_BIN' => $scratch.'/bin/pgrep',
        'RATEGURU_BOOTSTRAPSVC_NGINX_WORKER_WAIT_ATTEMPTS' => '2',
        'RATEGURU_BOOTSTRAPSVC_RUNTIME_INSTALLER_BIN' => $scratch.'/bin/runtime-installer',
        'RATEGURU_BOOTSTRAPSVC_HOSTLAYOUT_INSTALLER_BIN' => $repo.'/infrastructure/scripts/install-bootstrap-host-layout',
        'RATEGURU_BOOTSTRAPSVC_OPERATIONS_INSTALLER_BIN' => $scratch.'/bin/operations-installer',
        'RATEGURU_BOOTSTRAPSVC_PERIMETER_INSTALLER_BIN' => $scratch.'/bin/perimeter-installer',
        'RATEGURU_BOOTSTRAPSVC_MEDIA_FETCH_INSTALLER_BIN' => $scratch.'/bin/media-fetch-installer',
        'RATEGURU_BOOTSTRAPSVC_NGINX_BROTLI_INSTALLER_BIN' => $scratch.'/bin/nginx-brotli-installer',
        'RATEGURU_BOOTSTRAPSVC_TRUSTED_PROXIES_INSTALLER_BIN' => $scratch.'/bin/trusted-proxies-installer',
        'RATEGURU_BOOTSTRAPSVC_QUIC_LISTENER_INSTALLER_BIN' => $scratch.'/bin/quic-listener-installer',
        'RATEGURU_BOOTSTRAPSVC_PUBLIC_STORAGE_INSTALLER_BIN' => $scratch.'/bin/public-storage-installer',
        'RATEGURU_BOOTSTRAPSVC_FILE_HOST_INSTALLER_BIN' => $scratch.'/bin/file-host-installer',
        'RATEGURU_BOOTSTRAPSVC_NIGHTWATCH_INSTALLER_BIN' => $scratch.'/bin/nightwatch-installer',
        'RATEGURU_BOOTSTRAPSVC_MAIL_CAPTURE_INSTALLER_BIN' => $scratch.'/bin/mail-capture-installer',
        'RATEGURU_BOOTSTRAPSVC_VERIFY_MAIL_CAPTURE_BIN' => $scratch.'/bin/verify-mail-capture',
        // Present so that a target-scoped run touching the host-global mail
        // signer or gateway would be recorded, not silently run the real
        // installer.
        'RATEGURU_BOOTSTRAPSVC_MAIL_SIGNING_INSTALLER_BIN' => $scratch.'/bin/mail-signing-installer',
        'RATEGURU_BOOTSTRAPSVC_MAIL_GATEWAY_INSTALLER_BIN' => $scratch.'/bin/mail-gateway-installer',
        'RATEGURU_BOOTSTRAPSVC_SYSTEMCTL_BIN' => $scratch.'/bin/systemctl',
        'RATEGURU_BOOTSTRAPSVC_NGINX_BIN' => $scratch.'/bin/nginx',
        'RATEGURU_BOOTSTRAPSVC_SSHD_BIN' => $scratch.'/bin/sshd',
        'RATEGURU_BOOTSTRAPSVC_RUNUSER_BIN' => $scratch.'/bin/pg-runuser',
        'RATEGURU_BOOTSTRAPSVC_PSQL_BIN' => $scratch.'/bin/pg-psql',
        'RATEGURU_BOOTSTRAPSVC_POSTGRES_SERVER_BIN' => $scratch.'/bin/pg-postgres',
        'RATEGURU_BOOTSTRAPSVC_PHP_FPM_BIN' => $scratch.'/bin/php-fpm8.5',
        'RATEGURU_BOOTSTRAPSVC_SUPERVISORCTL_BIN' => $scratch.'/bin/supervisorctl',
        'RATEGURU_BOOTSTRAPSVC_STAT_BIN' => $scratch.'/bin/stat',
        'RATEGURU_BOOTSTRAPSVC_INSTALL_BIN' => $scratch.'/bin/install',
        'RATEGURU_BOOTSTRAPSVC_CHOWN_BIN' => $scratch.'/bin/chown',
        'RATEGURU_BOOTSTRAPSVC_CHMOD_BIN' => $scratch.'/bin/chmod',
        'RATEGURU_BOOTSTRAPSVC_SOCKET_WAIT_ATTEMPTS' => '1',
        'RATEGURU_BOOTSTRAPSVC_QUEUE_WAIT_ATTEMPTS' => '1',
        'RATEGURU_BOOTSTRAPSVC_STABILITY_WAIT' => '0',
        'RATEGURU_BOOTSTRAPSVC_RETRY_DELAY' => '0',

        'STUB_LOG' => $scratch.'/log',
        'STUB_REAL_PATH' => $realPath,
        'STUB_OWNER_TABLE' => $fs.'/owner-table.txt',
        'STUB_TYPE_TABLE' => $fs.'/type-table.txt',
        'STUB_PASSWD_FILE' => $fs.'/etc-passwd',
        'STUB_GROUP_FILE' => $fs.'/etc-group',
        'STUB_SVC_STATE' => $scratch.'/svc',
        'STUB_TOGGLES' => $scratch.'/toggles',
        'STUB_FS' => $fs,
    ];

    // The sockets of the pools this host already has, produced the way a host
    // produces them: by loading the installed pool configuration. The base
    // services above are marked active by touching their state files, which does
    // not go through the stub, so the first load is performed explicitly here.
    //
    // It matters that this is a RELOAD and not a `touch`: a fixture that places
    // the sockets itself describes a host that cannot exist — a pool socket with
    // no pool — and lets a post-apply verification pass without anything having
    // created one.
    provisionReloadPhpFpm($env);

    return $env;
}

/**
 * Runs the fixture's own systemctl stub, so service state changes the harness
 * needs go through the same code path a run under test would use.
 *
 * @param  array<string, string>  $env
 */
function provisionReloadPhpFpm(array $env): void
{
    // Into a log of its own, deliberately. Tests read ${STUB_LOG}/systemctl.log to
    // assert what the RUN did — "check mode reloads nothing" among them — and the
    // fixture's own setup is not something the run did. Writing there would make
    // every such assertion fail on the harness rather than on the code.
    $setupLog = $env['STUB_LOG'].'/fixture-setup';
    @mkdir($setupLog, 0o755, true);

    $process = proc_open(
        [$env['RATEGURU_BOOTSTRAPSVC_SYSTEMCTL_BIN'], 'reload', 'php8.5-fpm'],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        ['STUB_LOG' => $setupLog] + $env + ['PATH' => $env['STUB_REAL_PATH']],
    );

    if ($process === false) {
        throw new RuntimeException('the fixture could not run its own systemctl stub');
    }

    $output = (string) stream_get_contents($pipes[1]).(string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);

    if ($status !== 0) {
        throw new RuntimeException("the fixture's php-fpm reload failed ({$status}): {$output}");
    }
}

/**
 * Everything about `demo-shop` a converged host would have, for the
 * idempotency and drift scenarios that start from an already-provisioned
 * target rather than an empty one.
 */
function provisionSnapshotDemoState(string $scratch): array
{
    $fs = $scratch.'/fs';
    $snapshot = [];

    foreach ([
        '/home/www/rateguru/production/demo-shop',
        '/home/deploy-rateguru-demo-shop',
        '/etc/nginx/sites-available/rateguru-demo-shop',
        '/etc/nginx/sites-enabled/rateguru-demo-shop',
        '/etc/php/8.5/fpm/pool.d/rateguru-demo-shop.conf',
        '/etc/supervisor/conf.d/rateguru-demo-shop-queue.conf',
        '/etc/cron.d/rateguru-demo-shop-scheduler',
    ] as $logical) {
        $snapshot += provisionTreeSnapshot($fs.$logical);
    }

    return $snapshot;
}

/**
 * Content + structure snapshot for mutation-free proofs.
 *
 * @return array<string, string>
 */
function provisionTreeSnapshot(string $path): array
{
    if (! file_exists($path) && ! is_link($path)) {
        return [];
    }

    if (is_link($path)) {
        return [$path => 'link:'.readlink($path)];
    }

    if (is_file($path)) {
        return [$path => md5_file($path).':'.substr(sprintf('%o', fileperms($path)), -4)];
    }

    $snapshot = [$path => 'dir:'.substr(sprintf('%o', fileperms($path)), -4)];

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    );

    foreach ($iterator as $entry) {
        $entryPath = $entry->getPathname();

        if (is_link($entryPath)) {
            $snapshot[$entryPath] = 'link:'.readlink($entryPath);
        } elseif ($entry->isFile()) {
            $snapshot[$entryPath] = md5_file($entryPath).':'.substr(sprintf('%o', fileperms($entryPath)), -4);
        } else {
            $snapshot[$entryPath] = 'dir:'.substr(sprintf('%o', fileperms($entryPath)), -4);
        }
    }

    ksort($snapshot);

    return $snapshot;
}

/**
 * One counter out of the report's SUMMARY block.
 *
 * Reads the summary rather than counting item lines, because the summary is the
 * number the exit status is derived from — and because an item line's label can
 * appear inside indented child output too.
 */
function provisionSummaryCount(string $output, string $label): int
{
    $summary = substr($output, (int) strrpos($output, 'SUMMARY'));

    expect(preg_match('/^'.preg_quote($label, '/').': (\d+)$/m', $summary, $matches))
        ->toBe(1, "the report must carry a {$label} counter:\n{$summary}");

    return (int) $matches[1];
}

/**
 * `demo-shop` freshly provisioned into $scratch — the state every test of the
 * hand-off to Configure starts from, as does every test of what a provisioned
 * target does next — and the environment that points at it.
 *
 * Getting there is a full `--apply`, which is most of what each of those tests
 * cost, and its result never varies. So a worker provisions it once, into a
 * template of its own, and every later call copies the template into the
 * test's scratch directory: 30 ms instead of 2–3 s.
 *
 * copyScratchTemplate() rewrites the absolute paths the simulated host records
 * and proves none still names the template; the environment is rewritten here.
 *
 * @return array<string, string>
 */
function provisionDemoShopProvisioned(string $scratch): array
{
    static $template = null;

    if ($template === null) {
        $directory = provisionScratchDir();
        $environment = provisionFixture($directory);

        [$exit, $output] = provisionRun(['--apply', '--target', 'demo-shop'], $environment);
        expect($exit)->toBe(0, $output);

        register_shutdown_function(fn () => provisionCleanup($directory));
        $template = [$directory, $environment];
    }

    [$directory, $environment] = $template;

    copyScratchTemplate($directory, $scratch);

    return array_map(
        fn (string $value): string => str_replace($directory, $scratch, $value),
        $environment,
    );
}

/**
 * A provisioned target, then the canonical environment file an operator writes
 * before Configure — the exact state the real run was in.
 */
function provisionWithCanonicalEnv(string $scratch): array
{
    $env = provisionDemoShopProvisioned($scratch);

    $root = $scratch.'/fs/home/www/rateguru/production/demo-shop';
    @mkdir($root.'/shared', 0o755, true);
    file_put_contents($root.'/shared/.env', "APP_KEY=base64:OPERATOR-WROTE-THIS\n");

    return [$env, $root];
}

/**
 * A provisioned target whose shared/.env path is NOT the regular file
 * configure-target requires: the two shapes an operator actually produces by
 * accident, or that a half-finished recovery leaves behind.
 *
 * @return array{0: array<string, string>, 1: string}
 */
function provisionWithMalformedEnv(string $scratch, string $shape): array
{
    $env = provisionDemoShopProvisioned($scratch);

    $root = $scratch.'/fs/home/www/rateguru/production/demo-shop';
    @mkdir($root.'/shared', 0o755, true);

    match ($shape) {
        'directory' => mkdir($root.'/shared/.env', 0o755, true),
        'dangling symlink' => symlink($root.'/shared/.env.that-was-never-created', $root.'/shared/.env'),
    };

    return [$env, $root];
}

/*
|--------------------------------------------------------------------------
| install-target-perimeter renderers
|--------------------------------------------------------------------------
|
| The sudoers rule and the backup cron are both rendered from the registry
| by install-target-perimeter, and both are tested the same way: the
| shipped renderer, sourced, driven by a registry (and, for the cron, a
| schedule file) the test supplies. Running the real implementation is the
| point — a reimplementation here would prove only that two copies agree.
*/

function perimeterRegistry(): array
{
    return json_decode(File::get(base_path('infrastructure/config/deployment-targets.json')), true, 512, JSON_THROW_ON_ERROR);
}

function perimeterBackupSchedules(): array
{
    return json_decode(File::get(base_path('infrastructure/config/backup-schedules.json')), true, 512, JSON_THROW_ON_ERROR);
}

/**
 * Source install-target-perimeter with its registry and schedule file
 * pointed at the given fixtures, then run $call. Output is stdout and stderr
 * together, so a refusal's message is in it.
 *
 * @return array{0: int, 1: string}
 */
function perimeterRun(string $call, array $registry, ?array $schedules = null, string $prelude = ''): array
{
    $scratch = sys_get_temp_dir().'/perimeter-render-'.uniqid('', true);
    @mkdir($scratch, 0o755, true);

    $encode = fn (array $data): string => json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

    file_put_contents($scratch.'/registry.json', $encode($registry));
    file_put_contents($scratch.'/backup-schedules.json', $encode($schedules ?? perimeterBackupSchedules()));

    $harness = $scratch.'/render.sh';
    file_put_contents($harness, implode("\n", [
        'set -Eeuo pipefail',
        'source '.escapeshellarg(base_path('infrastructure/scripts/install-target-perimeter')),
        'SRC_REGISTRY='.escapeshellarg($scratch.'/registry.json'),
        'SRC_BACKUP_SCHEDULES='.escapeshellarg($scratch.'/backup-schedules.json'),
        $prelude,
        $call,
        '',
    ]));

    $descriptors = [1 => ['pipe', 'w'], 2 => ['redirect', 1]];
    $process = proc_open(['bash', $harness], $descriptors, $pipes, $scratch, [
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
        'HOME' => getenv('HOME') ?: '/tmp',
    ]);

    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $exit = proc_close($process);

    exec('rm -rf '.escapeshellarg($scratch));

    return [$exit, $output];
}

function perimeterRender(array $registry, string $renderer = 'render_sudoers_candidate', ?array $schedules = null): string
{
    return perimeterRun($renderer, $registry, $schedules)[1];
}

/**
 * The operational (runnable) lines of a cron file: everything that is not
 * blank, a comment, or an environment assignment.
 *
 * @return list<string>
 */
function cronOperationalLines(string $cron): array
{
    return array_values(array_filter(
        preg_split('/\R/', $cron),
        fn (string $line): bool => ! preg_match('/^\s*(#|$)|^[A-Za-z_][A-Za-z0-9_]*=/', $line),
    ));
}

/*
|--------------------------------------------------------------------------
| The deploy script, as its tests drive it
|--------------------------------------------------------------------------
|
| DeployTest proves the deployment pipeline; DeployRecoveryFailureTest proves
| what its recovery does when recovery itself goes wrong. Both build the same
| scratch target, artifact and parity registry, stub the same host tools and
| run the shipped script the same way, so the harness lives here once. See
| DeployTest's file comment for how the real script is driven without root.
*/

function deployOpsScript(): string
{
    return base_path('infrastructure/scripts/deploy');
}

function deployOpsCommonFile(): string
{
    return base_path('infrastructure/scripts/common');
}

function deployOpsTargetsCli(): string
{
    return base_path('infrastructure/scripts/targets');
}

function deployOpsRegistryPath(): string
{
    return preActivationRegistryPath();
}

function deployOpsDeploymentConfPath(): string
{
    return base_path('infrastructure/templates/deployment.conf.example');
}

function deployOpsDeploymentProtocolPath(): string
{
    return base_path('infrastructure/config/deployment-protocol.json');
}

/**
 * What the committed contract says this tooling supports. Read, never pinned to
 * a literal: these tests assert the handshake's behaviour, and raising the
 * protocol is a deliberate separate decision that must not be able to break
 * them by surprise.
 */
function deployOpsSupportedProtocol(): int
{
    return (int) data_get(
        json_decode(File::get(deployOpsDeploymentProtocolPath()), true, 512, JSON_THROW_ON_ERROR),
        'tooling.supported',
    );
}

function deployOpsScratchDir(): string
{
    return makeScratchDir('deploy-ops', ['', '/bin']);
}

function deployOpsCleanup(string $dir): void
{
    removeScratchDir($dir);
}

/**
 * Run a bash script as a real subprocess with an explicit environment (never
 * inherited shell exports). fd 2 is redirected onto fd 1 at the descriptor
 * level so there is only one stream to drain.
 *
 * @param  array<string, string>  $env
 * @return array{0: int, 1: string}
 */
function deployOpsExec(string $scriptPath, array $env): array
{
    $descriptors = [1 => ['pipe', 'w'], 2 => ['redirect', 1]];
    $process = proc_open(['bash', $scriptPath], $descriptors, $pipes, null, $env);

    expect($process)->not->toBeFalse('could not start harness process');

    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    $exit = proc_close($process);

    return [$exit, $output];
}

/**
 * Sources the real deploy script (BASH_SOURCE[0] != $0 here, so main() never
 * auto-runs — see the file-level docblock above) then runs $body, which can
 * call parse_deploy_args/resolve_target/perform_deploy/main directly.
 *
 * @param  array<string, string>  $env
 * @return array{0: int, 1: string}
 */
function deployOpsRunHarness(string $scratch, string $body, array $env = []): array
{
    $harnessPath = deployOpsWriteHarness($scratch, $body);

    $defaultEnv = [
        'PATH' => $scratch.'/bin:'.(getenv('PATH') ?: '/usr/bin:/bin'),
        'HOME' => getenv('HOME') ?: '/tmp',
    ];

    return deployOpsExec($harnessPath, array_merge($defaultEnv, $env));
}

/** Writes the harness deployOpsRunHarness runs, and returns its path. */
function deployOpsWriteHarness(string $scratch, string $body): string
{
    $harnessPath = $scratch.'/harness.sh';
    file_put_contents($harnessPath, "set -Eeuo pipefail\n".'source '.escapeshellarg(deployOpsScript())."\n".$body."\n");

    return $harnessPath;
}

/**
 * @param  array<string, string>  $overrides
 * @return array<string, string>
 */
function deployOpsBaseEnv(string $scratch, array $overrides = []): array
{
    return array_merge([
        'PATH' => $scratch.'/bin:'.(getenv('PATH') ?: '/usr/bin:/bin'),
        'HOME' => getenv('HOME') ?: '/tmp',
        'RATEGURU_ALLOW_TEST_OVERRIDES' => 'true',
        'RATEGURU_COMMON_FILE' => deployOpsCommonFile(),
        // The machine's lock, in this test's own scratch: a target operation holds
        // it shared for its whole run, and never on the real host path.
        'RATEGURU_HOST_LOCK_ROOT' => $scratch,
        'RATEGURU_DEPLOYMENT_CONF_FILE' => deployOpsDeploymentConfPath(),
        'RATEGURU_TARGET_REGISTRY_FILE' => deployOpsRegistryPath(),
        'RATEGURU_TARGETS_CLI' => deployOpsTargetsCli(),
        // The trusted protocol contract an installed bundle would carry. The
        // committed file itself, never a fixture copy: deploy refuses to run
        // without it, and a hand-written stand-in could drift from the contract
        // the installer actually installs.
        'RATEGURU_DEPLOYMENT_PROTOCOL_FILE' => deployOpsDeploymentProtocolPath(),
        // The supervisor-activation wait tuning, shrunk so an
        // activation that will never reach RUNNING fails immediately
        // instead of sleeping through the production retry budget.
        'RATEGURU_DEPLOY_QUEUE_WAIT_ATTEMPTS' => '1',
        'RATEGURU_DEPLOY_QUEUE_RETRY_DELAY' => '0',
    ], $overrides);
}

/**
 * A stub matching health-check's real --target CLI shape closely enough for
 * deploy's own purposes: logs its argv, exits 0 (or 1 to simulate a failed
 * post-switch health check).
 */
function deployOpsHealthCheckStub(string $scratch, string $logFile, bool $fail = false): string
{
    $path = $scratch.'/bin/health-check-stub-'.uniqid('', true);
    $exitCode = $fail ? 1 : 0;
    file_put_contents($path, "#!/usr/bin/env bash\n"
        .'echo "$*" >> '.escapeshellarg($logFile)."\n"
        ."exit {$exitCode}\n");
    chmod($path, 0o755);

    return $path;
}

function deployOpsVerifyRequiredClisStub(string $scratch, string $logFile): string
{
    $path = $scratch.'/bin/verify-required-clis-stub';
    file_put_contents($path, "#!/usr/bin/env bash\n"
        .'echo "$*" >> '.escapeshellarg($logFile)."\n"
        ."exit 0\n");
    chmod($path, 0o755);

    return $path;
}

/**
 * PATH-shadowed stubs for systemctl, runuser and supervisorctl — real
 * fixtures use numeric uid/gid strings as RUNTIME_USER, which real runuser
 * cannot resolve to a real account and does not need to: this stub drops
 * "-u VALUE --" and execs the remaining command directly as the current
 * (test) user.
 *
 * supervisorctl is stateful, mirroring the technique
 * InstallBootstrapServicesTest already established: `status` answers from a
 * queue-running state file, `update`/`start` create it (unless the
 * activation-fail toggle simulates a worker that never reaches RUNNING),
 * `stop` removes it, and every invocation is logged so tests can assert
 * exactly which supervisor commands a deployment ran — or that it ran none.
 * The reread-fail, update-fail and stop-fail toggles make that one command
 * itself fail, the way supervisorctl does when supervisord rejects it.
 */
function deployOpsInstallCoreStubs(string $scratch): void
{
    file_put_contents($scratch.'/bin/systemctl', "#!/usr/bin/env bash\n"
        .'echo "systemctl $*" >> '.escapeshellarg($scratch.'/systemctl.log')."\n"
        ."exit 0\n");
    chmod($scratch.'/bin/systemctl', 0o755);

    file_put_contents($scratch.'/bin/runuser', "#!/usr/bin/env bash\n"
        .'echo "runuser $*" >> '.escapeshellarg($scratch.'/runuser.log')."\n"
        .'shift 2; shift'."\n"
        .'exec "$@"'."\n");
    chmod($scratch.'/bin/runuser', 0o755);

    $stateDir = $scratch.'/supervisor-state';

    if (! is_dir($stateDir)) {
        expect(@mkdir($stateDir, 0o755, true))->toBeTrue("could not create supervisor state directory: {$stateDir}");
    }

    file_put_contents($scratch.'/bin/supervisorctl', "#!/usr/bin/env bash\n"
        .'echo "supervisorctl $*" >> '.escapeshellarg($scratch.'/supervisorctl.log')."\n"
        .'state='.escapeshellarg($stateDir)."\n"
        .<<<'STUB'
        case "${1:-}" in
            status)
                # Group-aware on purpose: answering for any requested group
                # would let deploy query the wrong program (e.g. a
                # hard-coded name) and still look healthy.
                if [[ "${2:-}" != "parity-queue:*" ]]; then
                    echo "${2:-}: ERROR (no such process)"
                    exit 1
                fi
                # status-sequence models real Supervisor state transitions:
                # one line consumed per status call, the final line sticky.
                # This is what reproduces the STARTING race that a single
                # immediate check would fail on.
                if [[ -s "${state}/status-sequence" ]]; then
                    next="$(head -n 1 "${state}/status-sequence")"
                    if (( $(wc -l < "${state}/status-sequence") > 1 )); then
                        tail -n +2 "${state}/status-sequence" > "${state}/seq.tmp"
                        mv "${state}/seq.tmp" "${state}/status-sequence"
                    fi
                    # Exit 0 even for non-RUNNING states, so the caller's own
                    # state classification is what decides — not our exit code.
                    echo "parity-queue:parity-queue_00   ${next}   pid 321, uptime 0:00:01"
                    exit 0
                fi
                if [[ -e "${state}/queue-running" ]]; then
                    # drop-after-status simulates a worker that is RUNNING when
                    # the pre-deploy snapshot reads it and gone by the time the
                    # transition re-checks it.
                    [[ -e "${state}/drop-after-status" ]] && rm -f "${state}/queue-running"
                    echo "parity-queue:parity-queue_00   RUNNING   pid 123, uptime 0:05:00"
                    exit 0
                fi
                echo "parity-queue:*: ERROR (no such process)"
                exit 1
                ;;
            reread)
                if [[ -e "${state}/reread-fail" ]]; then
                    echo "error: <class 'xmlrpc.client.Fault'>, <Fault 92: 'CANT_REREAD'>"
                    exit 2
                fi
                echo "parity-queue: available"
                exit 0
                ;;
            update|start)
                if [[ "${1}" == update ]] && [[ -e "${state}/update-fail" ]]; then
                    echo "ERROR: parity-queue: could not be added"
                    exit 2
                fi
                if [[ ! -e "${state}/activation-fail" ]]; then
                    touch "${state}/queue-running"
                fi
                exit 0
                ;;
            stop)
                if [[ -e "${state}/stop-fail" ]]; then
                    echo "parity-queue:parity-queue_00: ERROR (abnormal termination)"
                    exit 1
                fi
                rm -f "${state}/queue-running"
                exit 0
                ;;
        esac
        exit 0
        STUB."\n");
    chmod($scratch.'/bin/supervisorctl', 0o755);
}

/**
 * Write a scripted Supervisor status sequence: one state per call, the last
 * line sticky. Models the real STARTING -> RUNNING promotion the committed
 * program's startsecs=3 produces.
 *
 * @param  list<string>  $states
 */
function deployOpsSupervisorStatusSequence(string $scratch, array $states): void
{
    file_put_contents($scratch.'/supervisor-state/status-sequence', implode("\n", $states)."\n");
}

/**
 * The supervisorctl invocations a run performed (empty when the stub was
 * never reached).
 *
 * @return list<string>
 */
function deployOpsSupervisorctlLog(string $scratch): array
{
    $path = $scratch.'/supervisorctl.log';

    if (! is_file($path)) {
        return [];
    }

    return array_values(array_filter(explode("\n", trim((string) file_get_contents($path)))));
}

/**
 * A php stub whose `artisan queue:restart` fails while every other artisan
 * command succeeds — the "restart signal cannot be written" case.
 */
function deployOpsFailingQueueRestartPhpBin(string $scratch): string
{
    $path = $scratch.'/bin/fake-php-queue-fail';
    file_put_contents($path, "#!/usr/bin/env bash\n"
        .'echo "php $*" >> '.escapeshellarg($scratch.'/artisan.log')."\n"
        ."for arg in \"\$@\"; do\n"
        ."    if [[ \"\${arg}\" == 'queue:restart' ]]; then exit 1; fi\n"
        ."done\n"
        ."exit 0\n");
    chmod($path, 0o755);

    return $path;
}

/**
 * A minimal release directory containing artisan, for exercising the queue
 * transition directly without running deploy's full Laravel preparation
 * (whose `install -g www-data` needs a membership CI does not have).
 */
function deployOpsReleaseDirWithArtisan(string $scratch): string
{
    $dir = $scratch.'/release-'.uniqid('', true);
    expect(@mkdir($dir, 0o755, true))->toBeTrue("could not create release directory: {$dir}");
    file_put_contents($dir.'/artisan', "#!/usr/bin/env php\n<?php // fixture artisan\n");

    return $dir;
}

/**
 * A scratch target root + a separate incoming-artifacts directory + a real
 * .tar.gz built with real tar/sha256sum (portable, no stubbing needed). Pass
 * $laravel=true to additionally include artisan and the required-CLI
 * manifest verify-required-clis (stubbed elsewhere) would otherwise expect.
 *
 * $release controls the ARTIFACT-OWNED environment contract inside the tarball,
 * which is what an ordinary deploy now judges the host's .env against:
 *
 *   'contract' => false      the artifact carries no target registry at all,
 *                            which is what an artifact built before the feature
 *                            looks like (the default, and what every older test
 *                            in this file relies on)
 *   'contract' => 'declared' the artifact declares and ships a template
 *   'keys'                   extra keys that template requires on top of the
 *                            committed staging set
 *   'declared'               override the declared path, to build the unsafe
 *                            declarations the resolver must refuse
 *   'ship'                   false to declare a template and not ship it
 *   'registry'               raw registry contents, for a malformed one
 *
 * $release also controls the artifact's release.json, which is where the
 * deployment protocol handshake reads the minimum protocol the release requires:
 *
 *   (absent)                 no release.json at all — a legacy artifact, which
 *                            is what every older test in this file builds
 *   'protocol' => 1          release.json declaring deployment_protocol_min: 1
 *   'protocol' => 'omitted'  a release.json with no deployment_protocol_min, the
 *                            other legacy shape
 *   'protocol' => '"1"'      raw JSON for the field, to build the non-integer
 *                            declarations the gate must refuse
 *   'release_json'           raw release.json contents, for a malformed one
 *   'artifact_contract'      a deployment-protocol.json to put INSIDE the
 *                            artifact, which deploy must never treat as
 *                            authority over what the host supports
 *
 * @return array{root: string, incoming: string, artifact: string, checksum: string}
 */
function deployOpsBuildFixture(string $scratch, bool $laravel = false, array $release = []): array
{
    $id = uniqid('', true);
    $root = $scratch.'/target-'.$id;
    $incoming = $scratch.'/incoming-'.$id;

    foreach ([
        $root.'/releases',
        $root.'/deployments',
        $root.'/locks',
        $root.'/shared/storage',
        $incoming,
    ] as $dir) {
        expect(@mkdir($dir, 0o755, true))->toBeTrue("could not create fixture directory: {$dir}");
    }
    file_put_contents($root.'/shared/.env', contractSatisfyingEnvironment());

    $artifactSrc = $scratch.'/artifact-src-'.$id;
    mkdir($artifactSrc.'/public', 0o755, true);
    file_put_contents($artifactSrc.'/public/index.php', "<?php // fixture\n");

    $tarEntries = 'public';

    if ($laravel) {
        file_put_contents($artifactSrc.'/artisan', "#!/usr/bin/env php\n<?php // fixture artisan\n");
        mkdir($artifactSrc.'/infrastructure/config', 0o755, true);
        mkdir($artifactSrc.'/infrastructure/scripts', 0o755, true);
        file_put_contents($artifactSrc.'/infrastructure/config/required-clis.txt', "targets\n");
        file_put_contents($artifactSrc.'/infrastructure/scripts/targets', "#!/usr/bin/env bash\nexit 0\n");
        chmod($artifactSrc.'/infrastructure/scripts/targets', 0o755);
        file_put_contents($artifactSrc.'/infrastructure/scripts/common', "#!/usr/bin/env bash\n");
        chmod($artifactSrc.'/infrastructure/scripts/common', 0o644);
        $tarEntries = 'public artisan infrastructure';
    }

    // The artifact-owned environment contract. Absent by default: an artifact
    // that declares nothing is exactly what a pre-feature one is, and deploy
    // must keep deploying it.
    if (($release['contract'] ?? false) !== false) {
        @mkdir($artifactSrc.'/infrastructure/config', 0o755, true);

        $declared = $release['declared'] ?? 'infrastructure/templates/environment/staging.env.example';

        file_put_contents(
            $artifactSrc.'/infrastructure/config/deployment-targets.json',
            $release['registry'] ?? json_encode(
                ['targets' => ['parity-target' => ['environment_template' => $declared]]],
                JSON_PRETTY_PRINT,
            ),
        );

        if (($release['ship'] ?? true) === true) {
            $shipAt = $artifactSrc.'/'.$declared;

            @mkdir(dirname($shipAt), 0o755, true);

            // Built FROM the committed template, so the fixture cannot drift
            // from the real key set.
            $template = File::get(base_path('infrastructure/templates/environment/staging.env.example'));

            foreach ($release['keys'] ?? [] as $key) {
                $template .= $key."=\n";
            }

            file_put_contents($shipAt, $template);
        }

        $tarEntries = $laravel ? 'public artisan infrastructure' : 'public infrastructure';
    }

    // The artifact's own release.json, PRESENT by default — every artifact the
    // build has ever produced carries one, and `deploy` refuses an artifact
    // without one both at the protocol gate and, for a controlled alignment, at
    // the identity check. A fixture without it would be a shape that does not
    // exist. 'release_json' => false builds that shape deliberately, for the
    // tests that prove the refusal.
    if (($release['release_json'] ?? null) !== false) {
        $metadata = is_string($release['release_json'] ?? null)
            ? $release['release_json']
            : null;

        if ($metadata === null) {
            $fields = ['"project": "rateguru"', '"release": "v0.0.0-20260101-000000-abc0000"'];

            // 'omitted' is the legacy shape: an object with no declaration. The
            // default carries the protocol this tooling supports, which is what
            // a freshly built artifact declares.
            $protocol = $release['protocol'] ?? deployOpsSupportedProtocol();

            if ($protocol !== 'omitted') {
                $fields[] = '"deployment_protocol_min": '.$protocol;
            }

            $metadata = '{'.implode(', ', $fields).'}';
        }

        file_put_contents($artifactSrc.'/release.json', $metadata);
        $tarEntries .= ' release.json';
    }

    // A protocol contract carried inside the artifact. deploy must ignore it
    // entirely: an artifact may state what it requires, never what the host
    // supports.
    if (isset($release['artifact_contract'])) {
        @mkdir($artifactSrc.'/infrastructure/config', 0o755, true);
        file_put_contents(
            $artifactSrc.'/infrastructure/config/deployment-protocol.json',
            $release['artifact_contract'],
        );

        if (! str_contains($tarEntries, 'infrastructure')) {
            $tarEntries .= ' infrastructure';
        }
    }

    $artifact = $incoming.'/release.tar.gz';
    exec('tar -C '.escapeshellarg($artifactSrc)." -czf {$artifact} {$tarEntries} 2>&1", $tarOutput, $tarExit);
    expect($tarExit)->toBe(0, "failed to build fixture artifact:\n".implode("\n", $tarOutput));

    exec('cd '.escapeshellarg($incoming).' && sha256sum '.escapeshellarg(basename($artifact)).' > '.escapeshellarg(basename($artifact).'.sha256').' 2>&1', $shaOutput, $shaExit);
    expect($shaExit)->toBe(0, "failed to build fixture checksum:\n".implode("\n", $shaOutput));

    return ['root' => $root, 'incoming' => $incoming, 'artifact' => $artifact, 'checksum' => $artifact.'.sha256'];
}

/**
 * A scratch, writable copy of the real committed deployment.conf.example,
 * verbatim. Formerly rewrote STAGING_ROOT/STAGING_RUNTIME_USER/
 * STAGING_CODE_GROUP/STAGING_DEPLOY_USER/STAGING_INCOMING_ARTIFACTS to point
 * at each fixture's own paths — but the template no longer carries any
 * target-specific field at all (see
 * infrastructure/templates/deployment.conf.example's own header comment):
 * every one of those values now comes exclusively from the target registry,
 * via deployOpsParityRegistry(), which already derives them from the
 * fixture's own root/incoming plus the current account/group. Still returns
 * a fresh scratch copy (rather than the template path itself) so callers
 * that mutate it afterward — e.g. the Laravel-prep test's own PHP_BIN
 * override — never touch the repository's own source file.
 */
function deployOpsDeploymentConfForFixture(string $scratch): string
{
    $path = $scratch.'/deployment-'.uniqid('', true).'.conf';
    file_put_contents($path, File::get(deployOpsDeploymentConfPath()));

    return $path;
}

/**
 * A registry + patched `targets` validator declaring a single, fully valid
 * `parity-target` with lifecycle=active pointing at the fixture's own
 * application root — the same technique CleanupTest.php established.
 * runtime_user/deploy_user/
 * runtime_group/code_group are the current test process's own account/
 * primary group name (deployOpsCurrentAccount()/deployOpsCurrentGroup()) —
 * the registry is the only source of these values in target mode now;
 * deployment.conf no longer carries any target-specific field at all (see
 * deployOpsDeploymentConfForFixture()).
 *
 * @return array{0: string, 1: string} [registryPath, targetsCliPath]
 */
function deployOpsParityRegistry(string $scratch, array $fixture): array
{
    $account = deployOpsCurrentAccount();
    $group = deployOpsCurrentGroup();

    // Four constraints the committed `targets` validator enforces as
    // production safety rails, relaxed only in this throwaway, test-only
    // copy — the same technique CleanupTest.php already established for
    // application_root/ACTIVE_ALLOWLIST: (1) application_root and
    // (2) incoming_artifacts must otherwise live under /home/www/rateguru
    // and /home respectively, which a scratch fixture can't satisfy;
    // (3) code_group must otherwise differ from runtime_group, and
    // (4) code_group must otherwise differ from the runtime user's own
    // name — both real registry-modeling rules this fixture doesn't need to
    // honor. It just needs one group name the test process can chown to
    // without root, and reusing the test's own account/primary-group for
    // both runtime_user and code_group is fine here (that modeling rule is
    // already covered elsewhere, e.g. DeploymentTargetRegistryTest.php).
    // Constraint (4) only surfaces where a host's own account/primary-group
    // pair happen to share a name — e.g. GitHub Actions' `runner` user,
    // whose primary group is also named `runner` — so this was missed
    // locally (this machine's account and primary group differ) until CI
    // caught it.
    $patchedTargets = targetsSourceAllowingActive(File::get(deployOpsTargetsCli()), 'parity-target');
    $patchedTargets = str_replace(
        'elif [[ "${application_root}" != /home/www/rateguru/* ]]; then',
        'elif false; then',
        $patchedTargets,
    );
    $patchedTargets = str_replace(
        'elif [[ "${incoming}" != /home/* ]]; then',
        'elif false; then',
        $patchedTargets,
    );
    $patchedTargets = str_replace(
        'if [[ "${code_group}" == "${runtime_group}" ]]; then',
        'if false; then',
        $patchedTargets,
    );
    $patchedTargets = str_replace(
        'if [[ "${code_group}" == "${runtime_user}" ]]; then',
        'if false; then',
        $patchedTargets,
    );

    $targetsPath = $scratch.'/parity-targets';
    file_put_contents($targetsPath, $patchedTargets);
    chmod($targetsPath, 0o755);

    $registry = [
        'schema_version' => 1,
        'targets' => [
            'parity-target' => [
                'id' => 'parity-target',
                'lifecycle' => 'active',
                'environment_class' => 'staging',
                'application_root' => $fixture['root'],
                'runtime_user' => $account,
                'runtime_group' => $group,
                'deploy_user' => $account,
                'code_group' => $group,
                'incoming_artifacts' => $fixture['incoming'],
                'release_retention' => 5,
                'database' => ['name' => 'parity_db', 'application_role' => 'parity_app'],
                'health' => ['url' => 'http://127.0.0.1/', 'host_header' => 'parity.internal'],
                'public_hostnames' => ['parity.example', 'parity-secondary.example'],
                'backup' => ['namespace' => 'parity', 'local_retention_days' => 1, 'offsite_retention_days' => 1, 'minimum_retained_backups' => 2],
                'php_fpm' => ['pool' => 'parity', 'socket' => '/run/php/parity.sock'],
                'supervisor' => ['program' => 'parity-queue', 'queue' => 'parity'],
                'scheduler' => ['name' => 'parity-scheduler'],
                'nginx' => ['site_name' => 'parity', 'internal_hostname' => 'parity.internal'],
                'environment_template' => 'infrastructure/templates/environment/staging.env.example',
            ],
        ],
    ];

    $registryPath = $scratch.'/parity-registry.json';
    file_put_contents($registryPath, json_encode($registry, JSON_PRETTY_PRINT));

    exec(escapeshellarg($targetsPath).' validate --file '.escapeshellarg($registryPath).' 2>&1', $validateOutput, $validateExit);
    expect($validateExit)->toBe(0, "parity-target fixture failed validation:\n".implode("\n", $validateOutput));

    return [$registryPath, $targetsPath];
}

/**
 * The current test process's real username/primary group name — via `id`,
 * not PHP's posix_* extension (not guaranteed enabled everywhere). Used as
 * RUNTIME_USER/DEPLOY_ACCOUNT/CODE_GROUP so chown/install succeed without
 * root, and because the target registry validator requires account-name-
 * shaped strings (a raw numeric uid fails is_safe_account_name).
 */
function deployOpsCurrentAccount(): string
{
    exec('id -un', $output);

    return trim($output[0] ?? '');
}

function deployOpsCurrentGroup(): string
{
    exec('id -gn', $output);

    return trim($output[0] ?? '');
}

/**
 * Runs one full, real deployment (extraction, symlinks, ownership/mode
 * normalization, verify-required-clis, atomic switch, health-check, history)
 * against a fresh fixture, via --target parity-target. $artifact, when given,
 * rewrites the fixture's artifact and its checksum before deploy sees them.
 *
 * @param  (callable(array{root: string, incoming: string, artifact: string, checksum: string}): void)|null  $artifact
 * @return array{exit: int, output: string, fixture: array, healthCheckLog: string, verifyCliLog: string, releaseId: string}
 */
function deployOpsRunFullDeployment(string $scratch, ?bool $failHealthCheck = false, ?callable $artifact = null): array
{
    $deployment = deployOpsFullDeployment($scratch, $failHealthCheck, $artifact);

    [$exit, $output] = deployOpsExec($deployment['harness'], $deployment['env']);

    return [
        'exit' => $exit,
        'output' => $output,
        'fixture' => $deployment['fixture'],
        'healthCheckLog' => $deployment['healthCheckLog'],
        'verifyCliLog' => $deployment['verifyCliLog'],
        'releaseId' => $deployment['releaseId'],
    ];
}

/**
 * Everything deployOpsRunFullDeployment runs, built but not run: the harness,
 * its environment, and what it deploys. A concurrency test starts it in the
 * background instead (heldRunStart), with $envOverrides pointing it at a shared
 * lock root and a gated health check.
 *
 * @param  array<string, string>  $envOverrides
 * @return array{harness: string, env: array<string, string>, fixture: array<string, mixed>, healthCheckLog: string, verifyCliLog: string, releaseId: string}
 */
function deployOpsFullDeployment(string $scratch, ?bool $failHealthCheck = false, ?callable $artifact = null, array $envOverrides = []): array
{
    $fixture = deployOpsBuildFixture($scratch);

    if ($artifact !== null) {
        $artifact($fixture);
    }

    $confPath = deployOpsDeploymentConfForFixture($scratch);
    deployOpsInstallCoreStubs($scratch);
    [$registryPath, $targetsPath] = deployOpsParityRegistry($scratch, $fixture);

    $healthCheckLog = $scratch.'/health-check-'.uniqid('', true).'.log';
    touch($healthCheckLog);
    $healthCheckStub = deployOpsHealthCheckStub($scratch, $healthCheckLog, $failHealthCheck ?? false);

    $verifyCliLog = $scratch.'/verify-cli-'.uniqid('', true).'.log';
    touch($verifyCliLog);
    $verifyCliStub = deployOpsVerifyRequiredClisStub($scratch, $verifyCliLog);

    $releaseId = 'v1.0.0-2026010'.random_int(1, 9).'-000000-abc'.random_int(1000, 9999);

    $env = deployOpsBaseEnv($scratch, array_merge([
        'RATEGURU_DEPLOYMENT_CONF_FILE' => $confPath,
        'RATEGURU_TARGET_REGISTRY_FILE' => $registryPath,
        'RATEGURU_TARGETS_CLI' => $targetsPath,
        'RATEGURU_HEALTH_CHECK_BIN' => $healthCheckStub,
        'RATEGURU_VERIFY_REQUIRED_CLIS_BIN' => $verifyCliStub,
    ], $envOverrides));

    $harness = deployOpsWriteHarness(
        $scratch,
        "parse_deploy_args --target parity-target --release {$releaseId} --artifact {$fixture['artifact']}\nresolve_target\nperform_deploy",
    );

    return [
        'harness' => $harness,
        'env' => $env,
        'fixture' => $fixture,
        'healthCheckLog' => $healthCheckLog,
        'verifyCliLog' => $verifyCliLog,
        'releaseId' => $releaseId,
    ];
}

/** @return list<array<string, mixed>> */
function deployOpsHistory(string $root): array
{
    $raw = trim((string) @file_get_contents($root.'/deployments/history.jsonl'));

    if ($raw === '') {
        return [];
    }

    return array_map(
        fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
        array_values(array_filter(explode("\n", $raw))),
    );
}

/*
|--------------------------------------------------------------------------
| Held runs: a real operation stopped inside its locked region
|--------------------------------------------------------------------------
|
| A lock is only proved by two operations that are genuinely in flight at the
| same time. A held run is a real operational script started in the
| background, whose stub child — reached only after the operation has taken
| its locks — announces itself and then waits to be released. While it waits,
| a second real operation is run against it; then the first is released and
| must finish exactly as it would have alone.
|
| The gate is a path prefix: "<gate>.reached" holds the stub's PID once it is
| reached, and "<gate>.release" lets it go. The wait is bounded, so a test that
| forgets to release a gate fails instead of hanging the suite.
*/

/**
 * A stub that announces it has been reached, waits for its release, then
 * execs $then with its own arguments — or exits 0 when there is none.
 */
function heldRunGateStub(string $path, string $gate, ?string $then = null): string
{
    file_put_contents($path, "#!/usr/bin/env bash\n"
        .'printf "%s\n" "$$" > '.escapeshellarg($gate.'.reached.tmp')."\n"
        .'mv '.escapeshellarg($gate.'.reached.tmp').' '.escapeshellarg($gate.'.reached')."\n"
        .'for _ in $(seq 1 1200); do'."\n"
        .'    [[ -e '.escapeshellarg($gate.'.release').' ]] && break'."\n"
        .'    sleep 0.05'."\n"
        .'done'."\n"
        .'[[ -e '.escapeshellarg($gate.'.release').' ]] || { echo "held-run gate never released: '.$gate.'" >&2; exit 1; }'."\n"
        .($then === null ? "exit 0\n" : 'exec '.escapeshellarg($then).' "$@"'."\n"));
    chmod($path, 0o755);

    return $path;
}

/**
 * Starts $command in the background with exactly $env, its output going to a
 * file beside the gate.
 *
 * @param  list<string>  $command
 * @param  array<string, string>  $env
 * @return array{process: resource, output: string, gate: string}
 */
function heldRunStart(array $command, array $env, string $gate): array
{
    $output = $gate.'.out';
    $process = proc_open($command, [1 => ['file', $output, 'w'], 2 => ['redirect', 1]], $pipes, null, $env);

    expect($process)->not->toBeFalse('could not start the held run');

    return ['process' => $process, 'output' => $output, 'gate' => $gate];
}

/**
 * Waits until the run has reached its gate — inside every lock it takes — or
 * fails with its output if it ended first.
 *
 * @param  array{process: resource, output: string, gate: string}  $run
 */
function heldRunAwait(array $run, float $timeout = 60.0): void
{
    $deadline = microtime(true) + $timeout;

    while (! is_file($run['gate'].'.reached')) {
        if (! proc_get_status($run['process'])['running']) {
            throw new RuntimeException("the held run ended before it reached its gate:\n".(string) @file_get_contents($run['output']));
        }

        if (microtime(true) > $deadline) {
            proc_terminate($run['process'], 9);

            throw new RuntimeException("the held run did not reach its gate within {$timeout}s:\n".(string) @file_get_contents($run['output']));
        }

        usleep(20_000);
    }
}

/**
 * Releases the gate and waits for the run to finish.
 *
 * @param  array{process: resource, output: string, gate: string}  $run
 * @return array{0: int, 1: string}
 */
function heldRunRelease(array $run, float $timeout = 120.0): array
{
    touch($run['gate'].'.release');

    return heldRunFinish($run, $timeout);
}

/**
 * Waits for the run to end on its own. The exit code is read from the first
 * status that reports it stopped: once PHP has seen that, proc_close can no
 * longer report it.
 *
 * @param  array{process: resource, output: string, gate: string}  $run
 * @return array{0: int, 1: string}
 */
function heldRunFinish(array $run, float $timeout = 120.0): array
{
    $deadline = microtime(true) + $timeout;

    while (($status = proc_get_status($run['process']))['running']) {
        if (microtime(true) > $deadline) {
            proc_terminate($run['process'], 9);

            throw new RuntimeException("the held run did not finish within {$timeout}s:\n".(string) @file_get_contents($run['output']));
        }

        usleep(20_000);
    }

    proc_close($run['process']);

    return [$status['exitcode'], (string) @file_get_contents($run['output'])];
}

/** The PID of the gate stub a held run is waiting in. */
function heldRunGatePid(array $run): int
{
    return (int) trim((string) file_get_contents($run['gate'].'.reached'));
}

/**
 * What the host-infrastructure lock in $root would grant right now, asked from
 * a separate process with non-blocking flock: 'free' (exclusive is available),
 * 'shared' (only shared holders) or 'exclusive' (an exclusive holder).
 */
function hostInfrastructureLockState(string $root): string
{
    $probe = 'exec 9>>"$1"; if flock -n -x 9; then echo free; elif flock -n -s 9; then echo shared; else echo exclusive; fi';

    return trim((string) shell_exec('bash -c '.escapeshellarg($probe).' _ '.escapeshellarg($root.'/host-infrastructure.lock')));
}

/*
|--------------------------------------------------------------------------
| install-bootstrap-services against a simulated host
|--------------------------------------------------------------------------
|
| InstallBootstrapServicesTest proves the service installer's contract;
| InstallBootstrapServicesRollbackTest proves what a failed apply puts back.
| Both run the shipped script against the same fixture filesystem root and the
| same stateful stubs, described in InstallBootstrapServicesTest's file
| comment, so the host is built here once.
*/

function bsvcScript(): string
{
    return base_path('infrastructure/scripts/install-bootstrap-services');
}

function bsvcScratchDir(): string
{
    return makeScratchDir('bootstrap-services', ['', '/bin', '/fs', '/log', '/svc', '/toggles']);
}

function bsvcCleanup(string $dir): void
{
    removeScratchDir($dir);
}

/**
 * @param  list<string>  $arguments
 * @param  array<string, string>  $env
 * @return array{0: int, 1: string}
 */
/**
 * Runs the installer — the shipped one, or the copy at $script, for a test
 * that needs the committed sources beside it changed.
 */
function bsvcRun(array $arguments, array $env, ?string $script = null): array
{
    $descriptors = [1 => ['pipe', 'w'], 2 => ['redirect', 1]];
    $process = proc_open(
        array_merge(['bash', $script ?? bsvcScript()], $arguments),
        $descriptors,
        $pipes,
        null,
        $env,
    );

    expect($process)->not->toBeFalse('could not start install-bootstrap-services subprocess');

    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    $exit = proc_close($process);

    return [$exit, $output];
}

function bsvcWriteStub(string $path, string $content): void
{
    file_put_contents($path, $content);
    chmod($path, 0o755);
}

function bsvcLog(string $scratch, string $name): string
{
    $path = $scratch.'/log/'.$name;

    return is_file($path) ? (string) file_get_contents($path) : '';
}

function bsvcWriteStubs(string $scratch): void
{
    // stat: layered — type from the real scratch filesystem (with a
    // type-table override so a plain fixture file can present as a socket),
    // owner/group from the fixture ownership table, mode real.
    bsvcWriteStub($scratch.'/bin/stat', <<<'STUB'
        #!/bin/bash
        path="${!#}"
        if [[ -L "${path}" ]]; then ftype="symbolic link"
        elif [[ -d "${path}" ]]; then ftype="directory"
        elif [[ -S "${path}" ]]; then ftype="socket"
        elif [[ -f "${path}" ]]; then
            ftype="regular file"
            row_t="$(PATH="${STUB_REAL_PATH}" awk -F'|' -v p="${path}" '$1 == p && $2 == "TYPE" { print $3; exit }' "${STUB_TYPE_TABLE}" 2>/dev/null)"
            [[ -n "${row_t}" ]] && ftype="${row_t}"
        elif [[ -e "${path}" ]]; then ftype="other"
        else exit 1; fi
        mode="$(PATH="${STUB_REAL_PATH}" stat -c '%a' -- "${path}" 2>/dev/null)" \
            || mode="$(PATH="${STUB_REAL_PATH}" stat -f '%Mp%Lp' "${path}" 2>/dev/null)" || exit 1
        mode="$(printf '%o' $(( 8#${mode} )))"
        row="$(PATH="${STUB_REAL_PATH}" awk -F'|' -v p="${path}" '$1 == p && $2 != "TYPE" { print $2 "|" $3; found = 1; exit } END { exit !found }' "${STUB_OWNER_TABLE}" 2>/dev/null)" || row=""
        if [[ -z "${row}" ]]; then
            row="$(PATH="${STUB_REAL_PATH}" stat -c '%U|%G' -- "${path}" 2>/dev/null)" \
                || row="$(PATH="${STUB_REAL_PATH}" stat -f '%Su|%Sg' "${path}" 2>/dev/null)" || exit 1
        fi
        printf '%s|%s|%s\n' "${ftype}" "${row}" "${mode}"
        STUB);

    // chown: records the invocation and upserts the ownership row for the
    // exact path given — never recursive.
    bsvcWriteStub($scratch.'/bin/chown', <<<'STUB'
        #!/bin/bash
        printf 'chown %s\n' "$*" >> "${STUB_LOG}/chown.log"
        owner_group=""; path=""
        for arg in "$@"; do
            case "${arg}" in
                --) ;;
                -*) ;;
                *) if [[ -z "${owner_group}" ]]; then owner_group="${arg}"; else path="${arg}"; fi ;;
            esac
        done
        owner="${owner_group%%:*}"; group="${owner_group##*:}"
        tmp="${STUB_OWNER_TABLE}.tmp"
        PATH="${STUB_REAL_PATH}" awk -F'|' -v p="${path}" '$1 != p' "${STUB_OWNER_TABLE}" > "${tmp}" 2>/dev/null || : > "${tmp}"
        printf '%s|%s|%s\n' "${path}" "${owner}" "${group}" >> "${tmp}"
        PATH="${STUB_REAL_PATH}" mv "${tmp}" "${STUB_OWNER_TABLE}"
        exit 0
        STUB);

    bsvcWriteStub($scratch.'/bin/chmod', <<<'STUB'
        #!/bin/bash
        printf 'chmod %s\n' "$*" >> "${STUB_LOG}/chmod.log"
        PATH="${STUB_REAL_PATH}" chmod "$@"
        STUB);

    bsvcWriteStub($scratch.'/bin/install', <<<'STUB'
        #!/bin/bash
        printf 'install %s\n' "$*" >> "${STUB_LOG}/install.log"
        PATH="${STUB_REAL_PATH}" install "$@"
        STUB);

    // systemctl: stateful — enabled/active per unit as files under the
    // service-state directory; every invocation is logged.
    bsvcWriteStub($scratch.'/bin/systemctl', <<<'STUB'
        #!/bin/bash
        printf 'systemctl %s\n' "$*" >> "${STUB_LOG}/systemctl.log"
        # A real reload replaces workers, so the replacements are created
        # with whatever supplementary groups the account now has. Unless the
        # reload-keeps-workers-stale toggle models a host where that failed.
        respawn_nginx_workers() {
            [[ -f "${STUB_FS}/nginx-fresh-worker-gids.txt" ]] || return 0
            if [[ -e "${STUB_TOGGLES}/nginx-reload-keeps-stale-workers" ]]; then return 0; fi
            gids="$(PATH="${STUB_REAL_PATH}" cat "${STUB_FS}/nginx-fresh-worker-gids.txt")"
            PATH="${STUB_REAL_PATH}" rm -rf "${STUB_FS}/proc"
            : > "${STUB_FS}/nginx-worker-pids.txt"
            for pid in 9001 9002; do
                PATH="${STUB_REAL_PATH}" mkdir -p "${STUB_FS}/proc/${pid}"
                printf 'Name:\tnginx\nGroups:\t%s \n' "${gids}" > "${STUB_FS}/proc/${pid}/status"
                printf '%s\n' "${pid}" >> "${STUB_FS}/nginx-worker-pids.txt"
            done
        }
        cmd=""; unit=""
        for arg in "$@"; do
            case "${arg}" in
                --quiet) ;;
                *) if [[ -z "${cmd}" ]]; then cmd="${arg}"; else unit="${arg}"; fi ;;
            esac
        done
        unit="${unit%.service}"
        case "${cmd}" in
            is-enabled) [[ -e "${STUB_SVC_STATE}/${unit}.enabled" ]] ;;
            is-active)  [[ -e "${STUB_SVC_STATE}/${unit}.active" ]] ;;
            enable)  touch "${STUB_SVC_STATE}/${unit}.enabled" ;;
            disable) rm -f "${STUB_SVC_STATE}/${unit}.enabled" ;;
            start)
                [[ -e "${STUB_TOGGLES}/${unit}-start-fail" ]] && exit 1
                touch "${STUB_SVC_STATE}/${unit}.active"
                if [[ "${unit}" == nginx ]]; then respawn_nginx_workers; fi
                # The umbrella starts the cluster, as postgresql.service does.
                if [[ "${unit}" == postgresql ]]; then touch "${STUB_SVC_STATE}/postgresql@18-main.active"; fi
                ;;
            stop)    rm -f "${STUB_SVC_STATE}/${unit}.active" ;;
            reload|restart)
                # A restart that fails leaves the unit stopped.
                if [[ "${cmd}" == restart && -e "${STUB_TOGGLES}/${unit}-restart-fail" ]]; then
                    rm -f "${STUB_SVC_STATE}/${unit}.active"
                    exit 1
                fi
                [[ -e "${STUB_SVC_STATE}/${unit}.active" ]] || exit 1
                if [[ "${unit}" == nginx ]]; then respawn_nginx_workers; fi
                ;;
            *) exit 0 ;;
        esac
        STUB);

    // pgrep: the PIDs of the simulated running www-data nginx workers.
    bsvcWriteStub($scratch.'/bin/pgrep', <<<'STUB'
        #!/bin/bash
        printf 'pgrep %s\n' "$*" >> "${STUB_LOG}/pgrep.log"
        [[ -s "${STUB_FS}/nginx-worker-pids.txt" ]] || exit 1
        PATH="${STUB_REAL_PATH}" cat "${STUB_FS}/nginx-worker-pids.txt"
        STUB);

    // nginx / sshd / php-fpm: config tests whose verdict a toggle controls.
    // "<name>-unfit-module" stands for a module the installed binary refuses
    // to load: the test fails until something takes the toggle away.
    foreach (['nginx' => 'nginx', 'sshd' => 'sshd', 'php-fpm8.5' => 'php-fpm'] as $bin => $log) {
        bsvcWriteStub($scratch.'/bin/'.$bin, <<<STUB
            #!/bin/bash
            printf '{$log} %s\\n' "\$*" >> "\${STUB_LOG}/{$log}.log"
            [[ -e "\${STUB_TOGGLES}/{$log}-t-fail" ]] && exit 1
            [[ -e "\${STUB_TOGGLES}/{$log}-unfit-module" ]] && exit 1
            # A site whose installed file is damaged fails the test, as Nginx would, until the committed one replaces it.
            [[ "{$log}" == nginx ]] && grep -qs 'DAMAGED' "\${STUB_FS}/etc/nginx/sites-available/rateguru-staging" && exit 1
            exit 0
            STUB);
    }

    // supervisorctl: reread validates (toggle-driven), status answers from
    // the queue-running toggle, update/start flip it on.
    bsvcWriteStub($scratch.'/bin/supervisorctl', <<<'STUB'
        #!/bin/bash
        printf 'supervisorctl %s\n' "$*" >> "${STUB_LOG}/supervisorctl.log"
        case "${1:-}" in
            reread)
                [[ -e "${STUB_TOGGLES}/supervisor-reread-fail" ]] && { echo "ERROR: CANT_REREAD bad config"; exit 0; }
                echo "No config updates to processes"
                ;;
            status)
                if [[ -e "${STUB_TOGGLES}/queue-running" ]]; then
                    echo "rateguru-staging-queue:rateguru-staging-queue_00   RUNNING   pid 123, uptime 0:05:00"
                else
                    echo "rateguru-staging-queue:*: ERROR (no such process)"
                    exit 1
                fi
                ;;
            update|start)
                touch "${STUB_TOGGLES}/queue-running"
                ;;
        esac
        exit 0
        STUB);

    // One stub per child installer: logs the invocation, answers verify
    // from its own "<name>-compliant" toggle, and lets apply either fail
    // (via "<name>-apply-fail") or converge (creating the toggle). The
    // mail-capture apply also satisfies verify-mail-capture, mirroring the
    // real ownership relation between the two. An executable
    // "<name>-apply-hook" runs first: whatever else happens to the host while
    // that child applies, for a test that needs the host to change underneath
    // a running apply.
    foreach ([
        'runtime-installer', 'hostlayout-installer', 'operations-installer',
        'perimeter-installer', 'media-fetch-installer', 'nginx-brotli-installer', 'trusted-proxies-installer', 'quic-listener-installer', 'public-storage-installer', 'file-host-installer', 'mail-capture-installer',
        'verify-mail-capture', 'nightwatch-installer', 'mail-signing-installer',
        'mail-gateway-installer',
    ] as $child) {
        bsvcWriteStub($scratch.'/bin/'.$child, <<<'STUB'
            #!/bin/bash
            me="$(basename "$0")"
            printf '%s %s\n' "${me}" "$*" >> "${STUB_LOG}/children.log"
            # One toggle for each of the two hosts its --host names.
            [[ "${me}" == file-host-installer && "$*" =~ --host\ (media|static) ]] && host="${BASH_REMATCH[1]}" && me="${me}-${host}"
            case "$*" in
                # The closed allowlist question, answered the way the real
                # installer answers it: staging-main records a deployment
                # marker, and no other target does.
                *--supports-deployment-marker*)
                    [[ "$*" == *"--target staging-main"* ]] && exit 0
                    exit 1
                    ;;
                # The mail signer's and the mail gateway's plan question, which
                # no other child is asked: it passes unless the toggle says the
                # plan is refused.
                *--check*)
                    [[ -e "${STUB_TOGGLES}/${me}-check-fail" ]] && exit 1
                    exit 0
                    ;;
                *--apply*)
                    [[ -x "${STUB_TOGGLES}/${me}-apply-hook" ]] && "${STUB_TOGGLES}/${me}-apply-hook"
                    [[ -e "${STUB_TOGGLES}/${me}-apply-fail" ]] && exit 1
                    # The QUIC listener's own nginx -t: every site installed beside it is tested with it.
                    if [[ "${me}" == quic-listener-installer ]] && ! "$(dirname "$0")/nginx" -t; then exit 1; fi
                    touch "${STUB_TOGGLES}/${me}-compliant"
                    if [[ "${me}" == mail-capture-installer ]]; then
                        touch "${STUB_TOGGLES}/verify-mail-capture-compliant"
                        touch "${STUB_SVC_STATE}/staging-mailpit.enabled" "${STUB_SVC_STATE}/staging-mailpit.active"
                        touch "${STUB_SVC_STATE}/staging-mailtrap-local.enabled" "${STUB_SVC_STATE}/staging-mailtrap-local.active"
                    fi
                    exit 0
                    ;;
                # The narrow mode of the brotli installer and the file hosts': the
                # latter has nothing to take out here. The former takes out a brotli the
                # installed nginx would refuse — here, the module toggle the
                # nginx stub fails its test on.
                *--disable-unfit*)
                    [[ -e "${STUB_TOGGLES}/${me}-disable-unfit-fail" ]] && exit 1
                    [[ "${me}" == nginx-brotli-installer ]] && rm -f "${STUB_TOGGLES}/nginx-unfit-module"
                    exit 0
                    ;;
                *)
                    # The brotli installer names the state it verified, as the
                    # real one does, for the coordinator to carry into its report.
                    if [[ "${me}" == nginx-brotli-installer ]]; then
                        [[ -e "${STUB_TOGGLES}/${me}-compliant" ]] && { echo 'BROTLI enabled — stub'; exit 0; }
                        echo 'BROTLI not as this bundle leaves it — --apply makes it enabled'
                        exit 1
                    fi
                    # The file hosts', likewise.
                    if [[ "${me}" == file-host-installer-* ]]; then
                        [[ -e "${STUB_TOGGLES}/${me}-waiting" ]] && { echo "FILE-HOST ${host} waiting — stub"; exit 0; }
                        [[ -e "${STUB_TOGGLES}/${me}-compliant" ]] && { echo "FILE-HOST ${host} enabled — stub"; exit 0; }
                        echo "FILE-HOST ${host} not as --apply leaves it"
                        exit 1
                    fi
                    [[ -e "${STUB_TOGGLES}/${me}-compliant" ]] && exit 0
                    exit 1
                    ;;
            esac
            STUB);
    }

    writePostgresSettingsStubs($scratch);
}

/**
 * The PostgreSQL cluster install-bootstrap-services asks about RateGuru's
 * settings, as three stubs: runuser (runs the command it is given), the
 * server binary's `postgres -C` parse (fails when the postgres-config-fail
 * toggle exists; `-C shared_preload_libraries` prints the value the installed
 * settings file gives it) and psql. psql reports a setting waiting for a
 * restart while the postgres-pending toggle exists and systemctl has not
 * restarted the cluster (the settings the toggle names, shared_buffers when
 * it is empty), work_mem not loaded while postgres-unloaded exists and no
 * reload has run (or the settings it names, until a restart: a library's
 * placeholders), work_mem overridden by a later file while
 * postgres-overridden exists, the settings postgres-rejected names refused,
 * fails a LOAD while postgres-load-fail exists, and fails outright while
 * postgres-unreachable exists. Every call is logged to postgres.log.
 */
function writePostgresSettingsStubs(string $scratch): void
{
    $stubs = [
        'pg-runuser' => <<<'STUB'
            #!/bin/bash
            shift 3
            exec "$@"
            STUB,
        'pg-postgres' => <<<'STUB'
            #!/bin/bash
            printf 'postgres %s\n' "$*" >> "${STUB_LOG}/postgres.log"
            [[ ! -e "${STUB_TOGGLES}/postgres-config-fail" ]] || exit 1
            if [[ "$*" == *"-C shared_preload_libraries"* ]]; then
                sed -n "s/^shared_preload_libraries = '\(.*\)'$/\1/p" \
                    "${RATEGURU_BOOTSTRAPSVC_FS_ROOT}/etc/postgresql/18/main/conf.d/70-rateguru.conf" 2>/dev/null
            fi
            exit 0
            STUB,
        'pg-psql' => <<<'STUB'
            #!/bin/bash
            cmd=""
            for arg in "$@"; do
                case "${arg}" in --command=*) cmd="${arg#--command=}" ;; esac
            done
            printf 'psql %s\n' "${cmd}" >> "${STUB_LOG}/postgres.log"
            [[ -e "${STUB_TOGGLES}/postgres-unreachable" ]] && exit 2
            restarted=false
            if [[ -f "${STUB_LOG}/systemctl.log" ]]; then
                while IFS= read -r line; do
                    [[ "${line}" == "systemctl restart postgresql@18-main" ]] && restarted=true
                done < "${STUB_LOG}/systemctl.log"
            fi
            reloaded=false
            if [[ -f "${STUB_LOG}/postgres.log" ]]; then
                while IFS= read -r line; do
                    [[ "${line}" == "psql SELECT pg_reload_conf();" ]] && reloaded=true
                done < "${STUB_LOG}/postgres.log"
            fi
            case "${cmd}" in
                *"f.error IS NOT NULL"*)
                    if [[ -s "${STUB_TOGGLES}/postgres-rejected" ]]; then cat "${STUB_TOGGLES}/postgres-rejected"; else printf '\n'; fi
                    ;;
                *"s.sourcefile"*)
                    if [[ -s "${STUB_TOGGLES}/postgres-unloaded" && "${restarted}" == false ]]; then cat "${STUB_TOGGLES}/postgres-unloaded"
                    elif [[ -e "${STUB_TOGGLES}/postgres-unloaded" && ! -s "${STUB_TOGGLES}/postgres-unloaded" && "${reloaded}" == false ]]; then printf 'work_mem\n'
                    else printf '\n'; fi
                    ;;
                *pending_restart*)
                    if [[ -s "${STUB_TOGGLES}/postgres-pending" && "${restarted}" == false ]]; then
                        cat "${STUB_TOGGLES}/postgres-pending"
                    elif [[ -e "${STUB_TOGGLES}/postgres-pending" && "${restarted}" == false ]]; then
                        printf 'shared_buffers\n'
                    else
                        printf '\n'
                    fi
                    ;;
                *pg_file_settings*)
                    if [[ -e "${STUB_TOGGLES}/postgres-overridden" ]]; then printf 'work_mem\n'; else printf '\n'; fi
                    ;;
                *pg_reload_conf*) printf 't\n' ;;
                *pg_conf_load_time*)
                    # When the cluster last read its files: moves with every reload and restart, unless the toggle
                    # holds it, as a postmaster that has not got to the signal yet.
                    reads=0
                    if [[ ! -e "${STUB_TOGGLES}/postgres-reload-unseen" ]]; then
                        reads=$(grep -c '^psql SELECT pg_reload_conf();$' "${STUB_LOG}/postgres.log" 2>/dev/null || true)
                        [[ "${restarted}" == true ]] && reads=$((reads + 100))
                    fi
                    printf '2026-01-01 00:00:00+00 #%s\n' "${reads}"
                    ;;
                "LOAD '"*) [[ ! -e "${STUB_TOGGLES}/postgres-load-fail" ]] || exit 3 ;;
                "SELECT 1;") printf '1\n' ;;
                *) exit 1 ;;
            esac
            STUB,
    ];

    foreach ($stubs as $name => $content) {
        file_put_contents($scratch.'/bin/'.$name, $content."\n");
        chmod($scratch.'/bin/'.$name, 0o755);
    }
}

/**
 * The managed service files: logical destination => committed source.
 *
 * @return array<string, string>
 */
function bsvcManagedFiles(): array
{
    return [
        '/etc/ssh/sshd_config.d/70-rateguru-deploy.conf' => base_path('infrastructure/config/ssh/70-rateguru-deploy.conf'),
        '/etc/postgresql/18/main/conf.d/70-rateguru.conf' => base_path('infrastructure/config/postgresql/70-rateguru.conf'),
        '/etc/nginx/sites-available/rateguru-staging' => base_path('infrastructure/config/nginx/rateguru-staging'),
        '/etc/php/8.5/fpm/pool.d/rateguru-staging.conf' => base_path('infrastructure/config/php-fpm/rateguru-staging.conf'),
        '/etc/supervisor/conf.d/rateguru-staging-queue.conf' => base_path('infrastructure/config/supervisor/rateguru-staging-queue.conf'),
        '/etc/cron.d/rateguru-staging-scheduler' => base_path('infrastructure/config/cron/rateguru-staging-scheduler'),
    ];
}

/** @return list<string> */
function bsvcExternalPrerequisitePaths(): array
{
    return [
        '/etc/nginx/rateguru-staging.htpasswd',
        '/etc/letsencrypt/live/rateguru.staging.myprojects.pp.ua/fullchain.pem',
        '/etc/letsencrypt/live/rateguru.staging.myprojects.pp.ua/privkey.pem',
        '/etc/letsencrypt/live/staging-mail-capture/fullchain.pem',
        '/etc/letsencrypt/live/staging-mail-capture/privkey.pem',
        '/etc/letsencrypt/options-ssl-nginx.conf',
        '/etc/letsencrypt/ssl-dhparams.pem',
    ];
}

function bsvcOwnerTableAdd(string $scratch, string $physical, string $owner, string $group): void
{
    $table = $scratch.'/fs/owner-table.txt';
    $rows = array_filter(
        explode("\n", (string) @file_get_contents($table)),
        fn (string $row): bool => $row !== '' && ! str_starts_with($row, $physical.'|'),
    );
    $rows[] = "{$physical}|{$owner}|{$group}";
    file_put_contents($table, implode("\n", $rows)."\n");
}

/**
 * Build a fully simulated host and return the environment to run the
 * script against it.
 *
 * Options:
 *   profile:          'clean' (PRE_DEPLOY, nothing the service installer
 *                     owns installed yet, base services stopped) |
 *                     'compliant' (DEPLOYED, everything
 *                     installed and running)
 *   current:          'absent' | 'valid' | 'dangling' | 'outside' | 'wrongtype'
 *                     (defaults: clean => absent, compliant => valid)
 *   omitExternal:     list<string> external-prerequisite paths NOT created
 *   euid:             string (default '0')
 *
 * @param  array<string, mixed>  $options
 * @return array<string, string>
 */
function bsvcFixture(string $scratch, array $options = []): array
{
    $fs = $scratch.'/fs';
    $profile = $options['profile'] ?? 'clean';

    foreach ([
        '/etc/nginx/sites-available', '/etc/nginx/sites-enabled',
        '/etc/php/8.5/fpm/pool.d', '/etc/supervisor/conf.d',
        '/etc/cron.d', '/etc/ssh/sshd_config.d', '/etc/postgresql/18/main/conf.d',
        '/home/www/rateguru/staging/shared/storage',
        '/home/www/rateguru/staging/releases',
        '/usr/bin', '/run/php',
    ] as $sub) {
        @mkdir($fs.$sub, 0o755, true);
    }

    touch($fs.'/usr/bin/php8.5');

    // External prerequisites (presence only — sentinel content proves the
    // installer never prints or copies it anywhere).
    $omitted = $options['omitExternal'] ?? [];

    foreach (bsvcExternalPrerequisitePaths() as $path) {
        if (in_array($path, $omitted, true)) {
            continue;
        }

        @mkdir(dirname($fs.$path), 0o755, true);
        file_put_contents($fs.$path, 'SECRET-SENTINEL-'.md5($path)."\n");
    }

    // Fixture passwd: the install-bootstrap-host-layout accounts exist.
    // Group database: the code group's GID is what an Nginx worker must
    // carry in its supplementary groups.
    file_put_contents($fs.'/etc-group', implode("\n", [
        'root:x:0:',
        'www-data:x:33:',
        'rateguru-staging:x:5001:',
        'rateguru-staging-code:x:5010:rateguru-staging,deploy-rateguru-staging,www-data',
    ])."\n");

    // Simulated running Nginx workers. `nginxWorkers` maps PID => list of
    // supplementary GIDs, so a test can model workers that predate the
    // code-group membership (the clean-VPS state) as easily as current ones.
    $workers = $options['nginxWorkers'] ?? ['4101' => ['33', '5010'], '4102' => ['33', '5010']];

    foreach ($workers as $pid => $gids) {
        @mkdir($fs.'/proc/'.$pid, 0o755, true);
        file_put_contents(
            $fs.'/proc/'.$pid.'/status',
            "Name:\tnginx\nUid:\t33\t33\t33\t33\nGroups:\t".implode(' ', $gids)." \n",
        );
    }

    file_put_contents($fs.'/nginx-worker-pids.txt', implode("\n", array_keys($workers))."\n");
    file_put_contents($fs.'/nginx-fresh-worker-gids.txt', ($options['nginxFreshWorkerGids'] ?? '33 5010')."\n");

    file_put_contents($fs.'/etc-passwd', implode("\n", [
        'root:x:0:0:root:/root:/bin/bash',
        'rateguru-staging:x:5001:5001::/home/www/rateguru/staging:/usr/sbin/nologin',
        'deploy-rateguru-staging:x:5002:5002::/home/deploy-rateguru-staging:/bin/bash',
    ])."\n");

    file_put_contents($fs.'/owner-table.txt', '');
    file_put_contents($fs.'/type-table.txt', '');

    // The PHP-FPM pool socket exists as soon as the pool runs; presenting a
    // plain fixture file as a socket via the type table.
    touch($fs.'/run/php/rateguru-staging.sock');
    chmod($fs.'/run/php/rateguru-staging.sock', 0o660);
    file_put_contents($fs.'/type-table.txt', $fs."/run/php/rateguru-staging.sock|TYPE|socket\n", FILE_APPEND);
    bsvcOwnerTableAdd($scratch, $fs.'/run/php/rateguru-staging.sock', 'www-data', 'www-data');

    // Deployment state.
    $current = $options['current'] ?? ($profile === 'compliant' ? 'valid' : 'absent');
    $staging = $fs.'/home/www/rateguru/staging';

    switch ($current) {
        case 'valid':
            @mkdir($staging.'/releases/20240101120000', 0o755, true);
            symlink($staging.'/releases/20240101120000', $staging.'/current');
            break;
        case 'dangling':
            symlink($staging.'/releases/never-deployed', $staging.'/current');
            break;
        case 'outside':
            @mkdir($staging.'/rogue-release', 0o755, true);
            symlink($staging.'/rogue-release', $staging.'/current');
            break;
        case 'wrongtype':
            @mkdir($staging.'/current', 0o755, true);
            break;
    }

    bsvcWriteStubs($scratch);

    if ($profile === 'compliant') {
        // Managed files installed byte-identical, root:root 0644; enabled
        // link present; logs dir present with the runtime ownership.
        foreach (bsvcManagedFiles() as $logical => $src) {
            copy($src, $fs.$logical);
            chmod($fs.$logical, 0o644);
            bsvcOwnerTableAdd($scratch, $fs.$logical, 'root', 'root');
        }

        symlink('/etc/nginx/sites-available/rateguru-staging', $fs.'/etc/nginx/sites-enabled/rateguru-staging');

        @mkdir($staging.'/shared/storage/logs', 0o755, true);
        chmod($staging.'/shared/storage/logs', 0o2770);
        bsvcOwnerTableAdd($scratch, $staging.'/shared/storage/logs', 'rateguru-staging', 'rateguru-staging');

        foreach ([
            'ssh', 'cron', 'nginx', 'postgresql', 'postgresql@18-main', 'redis-server', 'supervisor',
            'php8.5-fpm', 'staging-mailpit', 'staging-mailtrap-local',
        ] as $unit) {
            touch($scratch.'/svc/'.$unit.'.enabled');
            touch($scratch.'/svc/'.$unit.'.active');
        }

        foreach ([
            'runtime-installer', 'hostlayout-installer', 'operations-installer',
            'perimeter-installer', 'media-fetch-installer', 'nginx-brotli-installer', 'trusted-proxies-installer', 'quic-listener-installer', 'public-storage-installer', 'file-host-installer-media', 'file-host-installer-static', 'verify-mail-capture',
            'nightwatch-installer', 'mail-signing-installer', 'mail-gateway-installer',
        ] as $child) {
            touch($scratch.'/toggles/'.$child.'-compliant');
        }

        touch($scratch.'/toggles/queue-running');
    } else {
        // Clean host: only ssh runs (a VPS always has it), and only the
        // runtime and host-layout prerequisite verifies pass.
        touch($scratch.'/svc/ssh.enabled');
        touch($scratch.'/svc/ssh.active');
        touch($scratch.'/toggles/runtime-installer-compliant');
        touch($scratch.'/toggles/hostlayout-installer-compliant');
    }

    return [
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
        'HOME' => getenv('HOME') ?: '/tmp',
        'RATEGURU_ALLOW_TEST_OVERRIDES' => 'true',
        'RATEGURU_BOOTSTRAPSVC_EUID' => $options['euid'] ?? '0',
        'RATEGURU_BOOTSTRAPSVC_FS_ROOT' => $fs,
        // The host as these tests model it: staging-main active, tits-guru
        // planned — the target its provisioning tests provision.
        'RATEGURU_BOOTSTRAPSVC_SOURCE_REGISTRY' => preActivationRegistryPath(),
        'RATEGURU_BOOTSTRAPSVC_PASSWD_FILE' => $fs.'/etc-passwd',
        'RATEGURU_BOOTSTRAPSVC_GROUP_FILE' => $fs.'/etc-group',
        'RATEGURU_BOOTSTRAPSVC_PGREP_BIN' => $scratch.'/bin/pgrep',
        'RATEGURU_BOOTSTRAPSVC_NGINX_WORKER_WAIT_ATTEMPTS' => '2',
        'RATEGURU_BOOTSTRAPSVC_RUNTIME_INSTALLER_BIN' => $scratch.'/bin/runtime-installer',
        'RATEGURU_BOOTSTRAPSVC_HOSTLAYOUT_INSTALLER_BIN' => $scratch.'/bin/hostlayout-installer',
        'RATEGURU_BOOTSTRAPSVC_OPERATIONS_INSTALLER_BIN' => $scratch.'/bin/operations-installer',
        'RATEGURU_BOOTSTRAPSVC_PERIMETER_INSTALLER_BIN' => $scratch.'/bin/perimeter-installer',
        'RATEGURU_BOOTSTRAPSVC_MEDIA_FETCH_INSTALLER_BIN' => $scratch.'/bin/media-fetch-installer',
        'RATEGURU_BOOTSTRAPSVC_NGINX_BROTLI_INSTALLER_BIN' => $scratch.'/bin/nginx-brotli-installer',
        'RATEGURU_BOOTSTRAPSVC_TRUSTED_PROXIES_INSTALLER_BIN' => $scratch.'/bin/trusted-proxies-installer',
        'RATEGURU_BOOTSTRAPSVC_QUIC_LISTENER_INSTALLER_BIN' => $scratch.'/bin/quic-listener-installer',
        'RATEGURU_BOOTSTRAPSVC_PUBLIC_STORAGE_INSTALLER_BIN' => $scratch.'/bin/public-storage-installer',
        'RATEGURU_BOOTSTRAPSVC_FILE_HOST_INSTALLER_BIN' => $scratch.'/bin/file-host-installer',
        'RATEGURU_BOOTSTRAPSVC_NIGHTWATCH_INSTALLER_BIN' => $scratch.'/bin/nightwatch-installer',
        'RATEGURU_BOOTSTRAPSVC_MAIL_CAPTURE_INSTALLER_BIN' => $scratch.'/bin/mail-capture-installer',
        'RATEGURU_BOOTSTRAPSVC_VERIFY_MAIL_CAPTURE_BIN' => $scratch.'/bin/verify-mail-capture',
        'RATEGURU_BOOTSTRAPSVC_MAIL_SIGNING_INSTALLER_BIN' => $scratch.'/bin/mail-signing-installer',
        'RATEGURU_BOOTSTRAPSVC_MAIL_GATEWAY_INSTALLER_BIN' => $scratch.'/bin/mail-gateway-installer',
        'RATEGURU_BOOTSTRAPSVC_SYSTEMCTL_BIN' => $scratch.'/bin/systemctl',
        'RATEGURU_BOOTSTRAPSVC_NGINX_BIN' => $scratch.'/bin/nginx',
        'RATEGURU_BOOTSTRAPSVC_SSHD_BIN' => $scratch.'/bin/sshd',
        'RATEGURU_BOOTSTRAPSVC_RUNUSER_BIN' => $scratch.'/bin/pg-runuser',
        'RATEGURU_BOOTSTRAPSVC_PSQL_BIN' => $scratch.'/bin/pg-psql',
        'RATEGURU_BOOTSTRAPSVC_POSTGRES_SERVER_BIN' => $scratch.'/bin/pg-postgres',
        'RATEGURU_BOOTSTRAPSVC_PHP_FPM_BIN' => $scratch.'/bin/php-fpm8.5',
        'RATEGURU_BOOTSTRAPSVC_SUPERVISORCTL_BIN' => $scratch.'/bin/supervisorctl',
        'RATEGURU_BOOTSTRAPSVC_STAT_BIN' => $scratch.'/bin/stat',
        'RATEGURU_BOOTSTRAPSVC_INSTALL_BIN' => $scratch.'/bin/install',
        'RATEGURU_BOOTSTRAPSVC_CHOWN_BIN' => $scratch.'/bin/chown',
        'RATEGURU_BOOTSTRAPSVC_CHMOD_BIN' => $scratch.'/bin/chmod',
        'RATEGURU_BOOTSTRAPSVC_SOCKET_WAIT_ATTEMPTS' => '1',
        'RATEGURU_BOOTSTRAPSVC_QUEUE_WAIT_ATTEMPTS' => '1',
        'RATEGURU_BOOTSTRAPSVC_STABILITY_WAIT' => '0',
        'RATEGURU_BOOTSTRAPSVC_RETRY_DELAY' => '0',
        'STUB_LOG' => $scratch.'/log',
        'STUB_REAL_PATH' => getenv('PATH') ?: '/usr/bin:/bin',
        'STUB_OWNER_TABLE' => $fs.'/owner-table.txt',
        'STUB_TYPE_TABLE' => $fs.'/type-table.txt',
        'STUB_SVC_STATE' => $scratch.'/svc',
        'STUB_TOGGLES' => $scratch.'/toggles',
        'STUB_FS' => $fs,
    ];
}

/**
 * The systemctl mutations (everything except is-enabled/is-active probes).
 *
 * @return list<string>
 */
function bsvcSystemctlMutations(string $scratch): array
{
    $lines = array_filter(explode("\n", bsvcLog($scratch, 'systemctl.log')));

    return array_values(array_filter(
        $lines,
        fn (string $line): bool => ! str_contains($line, 'is-enabled') && ! str_contains($line, 'is-active'),
    ));
}

/*
|--------------------------------------------------------------------------
| Translation engine
|--------------------------------------------------------------------------
|
| Shared by the engine's unit tests (items, batches, chunking, prompts) and
| its feature tests (service, router, OpenAI provider). No test reaches a real
| provider: the OpenAI tests run under Http::fake() with stray requests
| prevented, and the service tests use ScriptedTranslationProvider.
|
*/

/**
 * The API key the OpenAI tests configure. Deliberately not shaped like a real
 * OpenAI key, so no secret scanner ever mistakes a fixture for a credential —
 * and distinctive, so a test can prove it never appears where it must not.
 */
const TRANSLATION_TEST_API_KEY = 'translation-test-credential-never-real-4f1c';

/**
 * One valid item — a category name — with any named argument replaced.
 *
 * @param  array<string, mixed>  $overrides  TranslationItem constructor arguments by name
 */
function translationItem(array $overrides = []): TranslationItem
{
    return new TranslationItem(...array_replace([
        'id' => 'categories:17:name',
        'sourceLocale' => 'en',
        'sourceText' => 'Dogs',
        'contentType' => 'category.name',
        'multiline' => false,
        'context' => 'The category name shown on posts.',
        'maxLength' => 80,
        'placeholders' => [],
        'existingTranslations' => [],
    ], $overrides));
}

/**
 * $count short, distinct items with the ids item:1 … item:N, in that order.
 *
 * @param  array<string, mixed>  $overrides  applied to every item
 * @return list<TranslationItem>
 */
function translationItems(int $count, array $overrides = []): array
{
    return array_map(
        static fn (int $number): TranslationItem => translationItem(array_replace([
            'id' => "item:{$number}",
            'sourceText' => "Text number {$number}",
        ], $overrides)),
        $count > 0 ? range(1, $count) : [],
    );
}

/**
 * A batch into German of public project content, by default of one item.
 *
 * @param  list<TranslationItem>|null  $items
 * @param  array<array-key, string>  $glossary
 */
function translationBatch(
    ?array $items = null,
    string $targetLocale = 'de',
    TranslationDataClassification $classification = TranslationDataClassification::PublicContent,
    array $glossary = [],
): TranslationBatchRequest {
    return new TranslationBatchRequest($targetLocale, $classification, $items ?? [translationItem()], $glossary);
}

/**
 * Routes the engine to OpenAI with the test key and the given settings
 * replaced — so a test reads as "OpenAI, configured", whatever .env holds.
 *
 * @param  array<string, mixed>  $overrides  keys of translation.providers.openai
 */
function configureOpenAiTranslation(array $overrides = []): void
{
    config(['translation.default' => 'openai']);

    foreach (array_replace(['api_key' => TRANSLATION_TEST_API_KEY], $overrides) as $key => $value) {
        config(["translation.providers.openai.{$key}" => $value]);
    }
}

/**
 * A completed Responses API body whose assistant message carries this
 * output_text — after a reasoning item, as real responses often are, so a
 * parser that assumed output[0].content[0] would miss it.
 *
 * @param  array<string, mixed>  $overrides  top-level keys replaced or added
 * @return array<string, mixed>
 */
function openAiResponseBody(string $outputText, array $overrides = []): array
{
    return array_replace([
        'id' => 'resp_translation_test',
        'object' => 'response',
        'status' => 'completed',
        'model' => 'gpt-6-luna-2026-09-01',
        'output' => [
            ['type' => 'reasoning', 'id' => 'rs_test', 'summary' => []],
            [
                'type' => 'message',
                'id' => 'msg_test',
                'status' => 'completed',
                'role' => 'assistant',
                'content' => [
                    ['type' => 'output_text', 'text' => $outputText, 'annotations' => []],
                ],
            ],
        ],
        'usage' => ['input_tokens' => 120, 'output_tokens' => 30, 'total_tokens' => 150],
    ], $overrides);
}

/**
 * A Responses API body carrying these translations as its structured output.
 *
 * @param  list<array{id: string, text: string}>  $translations
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function openAiTranslationsBody(array $translations, array $overrides = []): array
{
    return openAiResponseBody(json_encode(['translations' => $translations], JSON_THROW_ON_ERROR), $overrides);
}

/**
 * The translation document a recorded request sent the model, decoded.
 *
 * @return array{target_locale: string, glossary: array<string, string>, items: list<array<string, mixed>>}
 */
function sentTranslationPayload(HttpClientRequest $request): array
{
    return json_decode($request->data()['input'][0]['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
}

/**
 * An Http::fake() responder playing OpenAI: every item a request carries comes
 * back, by id, translated by $translate — "[de] <source text>" by default.
 *
 * @param  (Closure(array<string, mixed>, string): string)|null  $translate  item payload and target locale to translation
 */
function openAiTranslatingResponder(?Closure $translate = null): Closure
{
    $translate ??= static fn (array $item, string $targetLocale): string => "[{$targetLocale}] {$item['source_text']}";

    return static function (HttpClientRequest $request) use ($translate) {
        $payload = sentTranslationPayload($request);

        return Http::response(openAiTranslationsBody(array_map(
            static fn (array $item): array => ['id' => $item['id'], 'text' => $translate($item, $payload['target_locale'])],
            $payload['items'],
        )), 200, ['x-request-id' => 'req_translation_test']);
    };
}

/**
 * A provider that answers each request with whatever its script says, and
 * records what it was sent. $respond gets the request and its 1-based call
 * number, and returns a response or throws TranslationProviderException.
 */
final class ScriptedTranslationProvider implements TranslationProvider
{
    /** @var list<TranslationBatchRequest> */
    public array $received = [];

    /** @param  Closure(TranslationBatchRequest, int): TranslationProviderResponse  $respond */
    public function __construct(
        private readonly Closure $respond,
        private readonly TranslationProviderLimits $limits = new TranslationProviderLimits(50, 60_000),
        private readonly string $name = 'scripted',
    ) {}

    /** A provider that translates every item it is sent as "[target] source". */
    public static function translating(?TranslationProviderLimits $limits = null, string $name = 'scripted'): self
    {
        return new self(
            static fn (TranslationBatchRequest $request): TranslationProviderResponse => scriptedTranslationResponse(
                $request,
                array_map(
                    static fn (TranslationItem $item): array => ['id' => $item->id, 'text' => "[{$request->targetLocale}] {$item->sourceText}"],
                    $request->items,
                ),
            ),
            $limits ?? new TranslationProviderLimits(50, 60_000),
            $name,
        );
    }

    public function name(): string
    {
        return $this->name;
    }

    public function limits(): TranslationProviderLimits
    {
        return $this->limits;
    }

    public function translateBatch(TranslationBatchRequest $request): TranslationProviderResponse
    {
        $this->received[] = $request;

        return ($this->respond)($request, count($this->received));
    }

    /** @return list<int> the number of items in each request, in order */
    public function chunkSizes(): array
    {
        return array_map(static fn (TranslationBatchRequest $request): int => count($request->items), $this->received);
    }
}

/**
 * What a scripted provider returns for a request: these translations, from
 * one successful call carrying the request's items.
 *
 * @param  list<array{id: string, text: string}>  $translations
 */
function scriptedTranslationResponse(TranslationBatchRequest $request, array $translations): TranslationProviderResponse
{
    return new TranslationProviderResponse(
        $translations,
        TranslationProviderCall::succeeded('scripted', 'scripted-model', $request->itemIds(), 1, 'scripted-request', 200, 10, 5, 15),
    );
}

/**
 * Makes a scripted provider the default, registered the way any provider is —
 * a driver class under a name in translation.providers — and accepting every
 * data classification unless $settings says otherwise.
 *
 * @param  array<string, mixed>  $settings  keys of its registry entry
 */
function useScriptedTranslationProvider(ScriptedTranslationProvider $provider, string $name = 'scripted', array $settings = []): ScriptedTranslationProvider
{
    config([
        'translation.default' => $name,
        "translation.providers.{$name}" => array_replace([
            'driver' => ScriptedTranslationProvider::class,
            'allowed_classifications' => array_map(
                static fn (TranslationDataClassification $classification): string => $classification->value,
                TranslationDataClassification::cases(),
            ),
        ], $settings),
    ]);

    // A closure binding, because the router passes the registry name as a
    // parameter and the container builds afresh, past any instance binding,
    // whenever it is given parameters.
    app()->bind(ScriptedTranslationProvider::class, static fn (): ScriptedTranslationProvider => $provider);

    return $provider;
}

/**
 * A provider whose every request fails with this code, as a provider call
 * that came to nothing does — recorded, and failing its items.
 */
function failingTranslationProvider(TranslationErrorCode $code): ScriptedTranslationProvider
{
    return new ScriptedTranslationProvider(
        static fn (TranslationBatchRequest $request): TranslationProviderResponse => throw new TranslationProviderException(
            $code,
            TranslationProviderCall::failed('scripted', 'scripted-model', $request->itemIds(), 3, $code),
        ),
    );
}

/**
 * A provider that answers its requests in turn: the nth request gets the nth
 * answer — a text for every item it carries, or a code it fails with. The
 * last answer repeats once the list runs out.
 *
 * @param  list<string|TranslationErrorCode>  $answers
 */
function answeringTranslationProvider(array $answers): ScriptedTranslationProvider
{
    return new ScriptedTranslationProvider(
        static function (TranslationBatchRequest $request, int $call) use ($answers): TranslationProviderResponse {
            $answer = $answers[min($call, count($answers)) - 1];

            if ($answer instanceof TranslationErrorCode) {
                throw new TranslationProviderException(
                    $answer,
                    TranslationProviderCall::failed('scripted', 'scripted-model', $request->itemIds(), 3, $answer),
                );
            }

            return scriptedTranslationResponse($request, array_map(
                static fn (TranslationItem $item): array => ['id' => $item->id, 'text' => $answer],
                $request->items,
            ));
        },
    );
}

/**
 * Whether a string, or any string inside an array, contains $needle. Objects
 * are not entered: the question is what a frame's own arguments carry.
 */
function translationValueContains(mixed $value, string $needle): bool
{
    if (is_string($value)) {
        return str_contains($value, $needle);
    }

    if (is_array($value)) {
        foreach ($value as $key => $element) {
            if ((is_string($key) && str_contains($key, $needle)) || translationValueContains($element, $needle)) {
                return true;
            }
        }
    }

    return false;
}

/*
|--------------------------------------------------------------------------
| Background translation generation
|--------------------------------------------------------------------------
|
| Generate missing plans, stores and queues; its jobs call the translation
| engine later. Tests fake the queue, then run the collected jobs the way a
| worker would — so "the request did not call a provider" and "the job did"
| are both observable. The draft store is the application's array store
| (tests/TestCase.php), so no test needs Redis.
|
*/

/** Starts Generate missing as this administrator, the way Translation Center does. */
function startTranslationGeneration(User $admin, string $locale): array
{
    return app(StartProjectTranslationGenerationAction::class)->handle($admin, $locale);
}

/**
 * Why a background generation operation was refused — its reason, or with
 * $withMessage the reason and the message an administrator reads, as
 * "reason: message" — or null when it was not.
 */
function generationRefusal(Closure $operation, bool $withMessage = false): ?string
{
    try {
        $operation();
    } catch (CannotGenerateTranslationsException $exception) {
        return $withMessage ? $exception->reason.': '.$exception->getMessage() : $exception->reason;
    }

    return null;
}

/** The administrator's background generation for a language, as Translation Center reads it. */
function translationGenerationOf(User $admin, string $locale): ?array
{
    return app(ReadProjectTranslationGenerationAction::class)->handle($admin, $locale);
}

/**
 * Runs every chunk job the faked queue has collected, each once, as a worker
 * would — or only the ones $which selects — and returns how many ran.
 *
 * @param  (Closure(GenerateProjectTranslationChunkJob): bool)|null  $which
 */
function runTranslationGenerationJobs(?Closure $which = null): int
{
    $jobs = Queue::pushed(GenerateProjectTranslationChunkJob::class, $which)->values()->all();

    foreach ($jobs as $job) {
        app()->call([$job, 'handle']);
    }

    return count($jobs);
}

/**
 * Runs the queued generation jobs, then has PAGE read what they produced at
 * once instead of at its next poll, up to a second later. The page polls at
 * once whenever its tab becomes visible again, so it is told that.
 */
function runTranslationGenerationJobsAndPoll(mixed $page): int
{
    $ran = runTranslationGenerationJobs();

    $page->script("() => { document.dispatchEvent(new Event('visibilitychange')); return true; }");

    return $ran;
}

/** One item of a generation summary, by unit id. */
function translationGenerationItem(array $generation, string $unit): ?array
{
    return collect($generation['items'] ?? [])->firstWhere('unit', $unit);
}

/**
 * What every Translation Center Browser test starts from: an administrator
 * signed in, two translated languages of which only the first is offered, and
 * three categories and a tag to translate — Dogs, Cats and the tag missing,
 * Birds stored in both. Leaves on TEST the two languages (target, other), the
 * records (dogs, cats, birds, tag), and unit, which names a record's row.
 */
function setUpTranslationCenterScreen(TestCase $test): void
{
    ProjectSettings::factory()->create();
    $test->actingAs(User::factory()->admin()->create());
    [$test->target, $test->other] = twoTranslatedLocales();
    offerLocales([$test->target]);
    $test->dogs = Category::factory()->create(['slug' => 'dogs', 'name' => 'Dogs', 'name_translations' => null, 'is_active' => true]);
    $test->cats = Category::factory()->create(['slug' => 'cats', 'name' => 'Cats', 'name_translations' => null, 'is_active' => true]);
    $test->birds = Category::factory()->create(['slug' => 'birds', 'name' => 'Birds', 'name_translations' => [$test->target => 'Птицы', $test->other => 'Птици'], 'is_active' => true]);
    $test->tag = Tag::factory()->create(['slug' => 'zoomies', 'name' => 'zoomies', 'name_translations' => null]);
    $test->unit = fn (Category|Tag $record): string => ($record instanceof Tag ? 'tags' : 'categories').":{$record->id}:name";
}

/** Whether the page would ask before it is left: it cancels the beforeunload event. */
function pageAsksBeforeLeaving(mixed $page): bool
{
    return $page->script("(() => { const event = new Event('beforeunload', { cancelable: true }); window.dispatchEvent(event); return event.defaultPrevented })()");
}

/**
 * Whether a click with a modifier key on $link — a script expression for the
 * element — is left to the browser, to open the address in a new tab. What
 * the page did with the click is read after its own handlers; the browser is
 * then stopped from following the link itself.
 */
function modifiedClickLeftToBrowser(mixed $page, string $link): bool
{
    $page->script("document.addEventListener('click', (event) => { window.rgPrevented = event.defaultPrevented; event.preventDefault() }, { once: true })");
    $page->script("{$link}.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true, metaKey: true }))");

    return $page->script('window.rgPrevented') === false;
}

/** What the screen shows right now. */
function translationScreen(mixed $page): array
{
    return $page->script(<<<'JS'
        (() => {
            const visible = (el) => !! el && getComputedStyle(el).display !== 'none' && el.getBoundingClientRect().width > 0
            // Two strips are drawn, plain and with sparkles; at most one shows.
            const strip = [...document.querySelectorAll('.rg-admin-notice--strip')].find(visible)

            return {
                rows: [...document.querySelectorAll('[role="table"] [role="row"][data-unit]')].filter((row) => visible(row)).map((row) => row.dataset.unit),
                count: document.querySelector('.rg-admin-toolbar__count')?.textContent.trim() ?? null,
                stats: [...document.querySelectorAll('.rg-admin-stats .rg-admin-stat')].map((stat) => stat.innerText.replace(/\s+/g, ' ').trim()),
                strip: strip ? strip.innerText.replace(/\s+/g, ' ').trim() : null,
                stripKind: strip?.closest('[data-strip]')?.dataset.strip ?? null,
                search: location.search,
                dialog: visible(document.querySelector('.rg-admin-dialog')),
                drawer: visible(document.querySelector('.rg-admin-drawer')),
                focused: document.activeElement?.id || document.activeElement?.innerText?.trim() || null,
                overflow: document.documentElement.scrollWidth > window.innerWidth,
                toasts: [...document.querySelectorAll('.rg-admin-toast-stack .rg-admin-toast__text')].map((toast) => toast.textContent.trim()),
            }
        })()
    JS);
}

/** One row as the browser shows it: its state badge, note, field and error. */
function translationRowState(mixed $page, string $unit): array
{
    return $page->script(sprintf(<<<'JS'
        (() => {
            const row = document.querySelector('[data-unit="%s"]')
            const visible = (el) => !! el && getComputedStyle(el).display !== 'none'
            const field = row.querySelector('input, textarea')

            return {
                state: [...row.querySelectorAll('.rg-admin-translation-row__state .rg-admin-badge')].filter(visible).map((badge) => badge.textContent.trim()),
                note: row.querySelector('.rg-admin-translation-row__note').textContent.trim(),
                value: field.value,
                changed: (field.closest('.rg-admin-input') ?? field).className.includes('changed'),
                invalid: field.getAttribute('aria-invalid'),
                describedBy: field.getAttribute('aria-describedby'),
                error: visible(row.querySelector('.rg-admin-error')) ? row.querySelector('.rg-admin-error').textContent.trim() : null,
                counter: row.querySelector('.rg-admin-translation-row__counter').textContent.trim(),
                canSave: ! [...row.querySelectorAll('button')].find((button) => button.textContent.trim().startsWith('Save') && ! button.textContent.includes('next')).disabled,
                discard: visible([...row.querySelectorAll('button')].find((button) => button.textContent.trim().startsWith('Discard'))),
            }
        })()
    JS, $unit));
}

/**
 * Opens Translation Center at one size once the screen has started: Alpine has
 * drawn it and lifted x-cloak, and what init() leaves for the next tick — the
 * filters written back to the URL, a link to one item followed — has run.
 */
function visitTranslationCenter(string $url, int $width, int $height): mixed
{
    return waitForTranslationCenter(visit($url)->resize($width, $height));
}

/**
 * Waits until a translation screen already visited is ready: Alpine started,
 * nothing hidden by x-cloak, the fonts in. For a test that must look at the
 * page before that — what it shows for a moment only.
 */
function waitForTranslationCenter(mixed $page): mixed
{
    // Said by what is not ready yet, so a page that never gets there fails naming it.
    waitForScript($page, <<<'JS'
        (async () => {
            if (! document.querySelector('.rg-admin-translation-center')?._x_dataStack) {
                return 'Alpine has not started the screen'
            }

            // A tick asked for now runs after the one init() asked for.
            await Alpine.nextTick()

            if (document.querySelector('[x-cloak]') !== null) {
                return 'an x-cloak element is still hidden'
            }

            return document.fonts.status === 'loaded' ? 'ready' : 'the fonts are still loading'
        })()
    JS, 'ready');

    return $page;
}

/** Types into one row's field. */
function typeTranslation(mixed $page, string $unit, string $text): void
{
    $selector = "[data-unit=\"{$unit}\"] input, [data-unit=\"{$unit}\"] textarea";
    $page->click($selector)->typeSlowly($selector, $text, 10);

    waitForTranslationDraft($page, $unit, $text);
}

/** Waits for a row to hold what was typed as its draft: the text in the field, the row marked Edited · not saved. */
function waitForTranslationDraft(mixed $page, string $unit, string $text): void
{
    waitForScript($page, sprintf(<<<'JS'
        (() => {
            const row = document.querySelector('[data-unit="%s"]')
            const edited = [...row.querySelectorAll('.rg-admin-translation-row__state .rg-admin-badge')].find((badge) => badge.textContent.trim() === 'Edited · not saved')

            return row.querySelector('input, textarea').value.includes(%s) && getComputedStyle(edited).display !== 'none'
        })()
    JS, $unit, json_encode($text)));
}

/** Opens the target language list with a click. */
function openTranslationTargetList(mixed $page): void
{
    $page->click('#rg-admin-translation-target-trigger');

    waitForTranslationTargetList($page, open: true);
}

/**
 * Waits for the target language list to be open — drawn, focus in its search —
 * or closed — hidden, focus back on its trigger. Alpine moves the focus and
 * shows or hides the list at different moments, the list on the next frame.
 */
function waitForTranslationTargetList(mixed $page, bool $open): void
{
    waitForScript($page, sprintf(
        "document.activeElement?.id === %s && (getComputedStyle(document.getElementById('rg-admin-translation-target-popover')).display === 'none') === %s",
        json_encode($open ? 'rg-admin-translation-target-search' : 'rg-admin-translation-target-trigger'),
        $open ? 'false' : 'true',
    ));
}

/**
 * Waits for the screen to be drawn afresh on another target language: the
 * server has answered, the URL names the language, and the new screen has
 * started and handed focus back to where the language was chosen.
 */
function waitForTranslationTarget(mixed $page, string $code): void
{
    waitForScript($page, sprintf(<<<'JS'
        (() => {
            const root = document.querySelector('.rg-admin-translation-center')

            return !! root?._x_dataStack
                && Alpine.$data(root).locale === %1$s
                && new URLSearchParams(location.search).get('locale') === %1$s
                && ! ('rgAdminTranslationCenterRefocus' in window)
        })()
    JS, json_encode($code)));
}

/** Clicks one of a row's buttons by its visible label. */
function clickRowButton(mixed $page, string $unit, string $label): void
{
    $page->script(sprintf(
        "[...document.querySelectorAll('[data-unit=\"%s\"] button')].find((button) => button.firstChild.textContent.trim() === %s || button.innerText.trim().startsWith(%s)).click()",
        $unit,
        json_encode($label),
        json_encode($label),
    ));
}

/** One row's AI side as the browser shows it. */
function translationAiState(mixed $page, string $unit): array
{
    return $page->script(sprintf(<<<'JS'
        (() => {
            const row = document.querySelector('[data-unit="%s"]')
            const visible = (el) => !! el && getComputedStyle(el).display !== 'none'
            const field = row.querySelector('input, textarea')
            const frame = field.closest('.rg-admin-input') ?? field
            const target = row.querySelector('.rg-admin-translation-row__target')
            const buttons = [...row.querySelectorAll('button')]
            const ai = buttons.find((button) => button.querySelector('.rg-admin-icon') && ['AI translate', 'Suggest alternative', 'Regenerate'].includes(button.querySelector('span')?.textContent.trim()))
            const save = buttons.find((button) => button.innerText.trim().startsWith('Save') && ! button.innerText.includes('next'))
            // What the info tokens resolve to here, to compare the field and cell against.
            const probe = (token) => {
                const swatch = row.appendChild(document.createElement('span'))
                swatch.style.background = `var(${token})`
                const colour = getComputedStyle(swatch).backgroundColor
                swatch.remove()

                return colour
            }

            return {
                state: [...row.querySelectorAll('.rg-admin-translation-row__state .rg-admin-badge')].filter(visible).map((badge) => badge.textContent.trim()),
                note: visible(row.querySelector('.rg-admin-translation-row__note')) ? row.querySelector('.rg-admin-translation-row__note').textContent.trim() : null,
                generating: visible(row.querySelector('.rg-admin-translation-row__generating')),
                value: field.value,
                readonly: field.readOnly,
                busy: target.getAttribute('aria-busy'),
                infoField: getComputedStyle(frame).backgroundColor === probe('--rg-admin-status-info-field') && frame.className.includes('--info'),
                infoCell: getComputedStyle(target).backgroundColor === probe('--rg-admin-status-info-cell'),
                ai: visible(ai) ? ai.querySelector('span').textContent.trim() : null,
                aiDisabled: ai?.getAttribute('aria-disabled') ?? null,
                canSave: ! save.disabled,
                describedBy: field.getAttribute('aria-describedby'),
            }
        })()
    JS, $unit));
}

/**
 * Puts the page's Livewire requests behind a gate: held until released, or
 * failed as a dropped connection would fail them.
 */
function gateLivewireRequests(mixed $page): void
{
    $page->script(<<<'JS'
        (() => {
            // Where Livewire sends its requests, as Livewire itself reads it: from its own script
            // tag (the admin panel), or from the settings the site's layouts give its bundle.
            const uri = document.querySelector('[data-update-uri]')?.getAttribute('data-update-uri') ?? window.livewireScriptConfig.uri
            const fetch = window.fetch
            const gate = window.livewireGate = { hold: false, fail: false, waiting: [] }

            window.fetch = function (input, ...rest) {
                if (String(input?.url ?? input).startsWith(uri)) {
                    if (gate.fail) {
                        return Promise.reject(new TypeError('Failed to fetch'))
                    }

                    if (gate.hold) {
                        return new Promise((resolve, reject) => gate.waiting.push(() => fetch.call(this, input, ...rest).then(resolve, reject)))
                    }
                }

                return fetch.call(this, input, ...rest)
            }

            window.releaseLivewire = () => {
                gate.hold = false
                gate.waiting.splice(0).forEach((go) => go())
            }
        })()
    JS);
}

/**
 * Holds back the replies to the page's Livewire requests that call $method on the component named $component: each
 * request is sent, and the server answers it, but the page is handed the reply only once released
 * (`window.releaseLivewireReplies()`) — a reply that comes later than another sent after it, as two requests side
 * by side can. `window.heldLivewireReplies()` counts the requests held as they are sent;
 * `window.answeredLivewireReplies()` those the server has answered, so what a held reply says is settled before a
 * test writes anything after it.
 */
function holdLivewireReplies(mixed $page, string $component, string $method): void
{
    $page->script(sprintf(<<<'JS'
        (() => {
            const uri = document.querySelector('[data-update-uri]')?.getAttribute('data-update-uri') ?? window.livewireScriptConfig.uri
            const fetch = window.fetch
            const held = []
            let answered = 0
            let holding = true

            window.fetch = function (input, ...rest) {
                const reply = fetch.call(this, input, ...rest)
                const calls = String(input?.url ?? input).startsWith(uri)
                    ? (JSON.parse(String(rest[0]?.body ?? '{}')).components ?? [])
                        .filter((component) => JSON.parse(component.snapshot).memo.name === %s)
                        .flatMap((component) => component.calls ?? [])
                    : []

                if (holding && calls.some((call) => call.method === %s)) {
                    // Answered only when the server answered: a request the network refused was never rendered,
                    // and is caught here so it raises no unhandled rejection.
                    reply.then(() => answered++, () => {})

                    return new Promise((resolve, reject) => held.push(() => reply.then(resolve, reject)))
                }

                return reply
            }

            window.heldLivewireReplies = () => held.length
            window.answeredLivewireReplies = () => answered
            window.releaseLivewireReplies = () => {
                holding = false
                held.splice(0).forEach((hand) => hand())
            }
        })()
    JS, json_encode($component), json_encode($method)));
}

/** The id of one row's field. */
function translationFieldId(mixed $page, string $unit): string
{
    return (string) $page->script("document.querySelector('[data-unit=\"{$unit}\"] input, [data-unit=\"{$unit}\"] textarea').id");
}

/**
 * A Generate missing plan for $locale of $chunks provider requests of
 * $itemsPerChunk items each — public content, the shape the planner makes —
 * for putting a background generation in the store without a catalog.
 */
function translationGenerationPlan(string $locale, int $chunks = 2, int $itemsPerChunk = 3): ProjectTranslationGenerationPlan
{
    $requests = [];

    foreach (range(1, $chunks) as $chunk) {
        $requests[] = new TranslationBatchRequest(
            targetLocale: $locale,
            dataClassification: TranslationDataClassification::PublicContent,
            items: array_map(fn (int $item): TranslationItem => new TranslationItem(
                id: "categories:{$chunk}{$item}:name",
                sourceLocale: 'en',
                sourceText: "Category {$chunk}.{$item}",
                contentType: 'categories.name',
                multiline: false,
            ), range(1, $itemsPerChunk)),
        );
    }

    return new ProjectTranslationGenerationPlan($locale, TranslationDataClassification::PublicContent->value, [], 'openai', 50, 60_000, $requests, []);
}

/**
 * A provider call recorded as failed with $code at $at, UTC — one item unless
 * the attributes say otherwise, and an HTTP status when the failure had one.
 */
function failedTranslationAiCall(string $at, TranslationErrorCode $code, ?int $httpStatus = null, array $attributes = []): TranslationAiProviderCall
{
    return TranslationAiProviderCall::factory()->state(['item_count' => $attributes['item_count'] ?? 1])->failedWith($code, $httpStatus)
        ->create(['completed_at' => CarbonImmutable::parse($at, 'UTC'), ...$attributes]);
}

/*
 * --- The public HTTP site of a planned production target ---------------------
 *
 * A simulated host for infrastructure/scripts/prepare-public-http, under one
 * scratch directory: /etc/nginx with the sites a production host carries — the
 * package's default site (default_server, root /var/www/html), the internal
 * site as install-bootstrap-services renders it, and the committed staging and
 * mail capture sites — the ACME webroot, the lock directory and the host's
 * installed registry.
 *
 * Three stand-ins replace what a host provides. nginx prints `nginx -T` from
 * the files as Nginx includes them, and fails `-t` when a toggle says so.
 * systemctl answers is-active, records every other request, and on a reload
 * "loads" the public site's file as it then is. curl answers as Nginx routes:
 * the loaded public site's names get its ACME webroot and its 503, every other
 * name the default site. Real Nginx is proved separately, by
 * tests/Support/real-nginx/scenario.sh.
 */

/** The public site's file and link on the simulated host. */
const PUBLIC_HTTP_FILE = '/etc/nginx/sites-available/rateguru-tits-guru-public';
const PUBLIC_HTTP_LINK = '/etc/nginx/sites-enabled/rateguru-tits-guru-public';

/** The package's default site, as Ubuntu ships it, its comments left out. */
const PUBLIC_HTTP_DEFAULT_SITE = <<<'NGINX'
    server {
        listen 80 default_server;
        listen [::]:80 default_server;

        root /var/www/html;
        index index.html index.htm index.nginx-debian.html;

        server_name _;

        location / {
            try_files $uri $uri/ =404;
        }
    }

    NGINX;

/**
 * The Bash of one function call against a sourced infrastructure script,
 * printed to stdout. @param  array<string, string>  $env
 */
function publicHttpBash(string $script, array $env = []): string
{
    $process = proc_open(['bash', '-c', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), [...$env, 'PATH' => getenv('PATH')]);
    $output = (string) stream_get_contents($pipes[1]);
    $errors = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect(proc_close($process))->toBe(0, $errors);

    return $output;
}

/** tits-guru's internal site, exactly as install-bootstrap-services renders it. */
function publicHttpInternalSite(): string
{
    static $site = null;

    return $site ??= publicHttpBash(<<<'BASH'
        set -Eeuo pipefail
        source infrastructure/scripts/install-bootstrap-services
        registry=infrastructure/config/deployment-targets.json
        TGT_NGINX_SITE[tits-guru]="$(jq -r '.targets["tits-guru"].nginx.site_name' "${registry}")"
        TGT_INTERNAL_HOSTNAME[tits-guru]="$(jq -r '.targets["tits-guru"].nginx.internal_hostname' "${registry}")"
        TGT_ROOT[tits-guru]="$(jq -r '.targets["tits-guru"].application_root' "${registry}")"
        TGT_FPM_SOCKET[tits-guru]="$(jq -r '.targets["tits-guru"].php_fpm.socket' "${registry}")"
        render_nginx_site tits-guru
        BASH);
}

/** The public site prepare-public-http renders for tits-guru from the committed registry. */
function publicHttpRender(): string
{
    static $render = null;

    return $render ??= publicHttpBash(<<<'BASH'
        set -Eeuo pipefail
        source infrastructure/scripts/prepare-public-http
        TARGET_ID=tits-guru
        MODE=check
        load_target
        render_public_site
        BASH);
}

/** @return array<string, string> */
function publicHttpStubs(): array
{
    return [
        // nginx -T prints nginx.conf, then every file it includes — conf.d/*.conf
        // and sites-enabled/*, in glob order, a link read through — under the
        // path it was included by. -t fails on a dangling include, or when told to.
        'nginx' => <<<'STUB'
            #!/bin/bash
            export LC_ALL=C
            fs="${STUB_FS}"
            dump() {
                local entry real target
                printf '# configuration file /etc/nginx/nginx.conf:\n'
                cat "${fs}/etc/nginx/nginx.conf"
                printf '\n'
                for entry in "${fs}"/etc/nginx/conf.d/*.conf "${fs}"/etc/nginx/sites-enabled/*; do
                    [[ -e "${entry}" || -L "${entry}" ]] || continue
                    real="${entry}"
                    if [[ -L "${entry}" ]]; then
                        target="$(readlink "${entry}")"
                        case "${target}" in
                            /*) real="${fs}${target}" ;;
                            *) real="$(dirname "${entry}")/${target}" ;;
                        esac
                    fi
                    [[ -f "${real}" ]] || { echo "nginx: [emerg] open() \"${entry#"${fs}"}\" failed" >&2; return 1; }
                    printf '# configuration file %s:\n' "${entry#"${fs}"}"
                    cat "${real}"
                    printf '\n'
                done
            }
            case "$1" in
                -t)
                    printf 'nginx -t\n' >> "${STUB_LOG}/reads.log"
                    [[ -e "${STUB_TOGGLES}/nginx-t-fail" ]] && { echo "nginx: [emerg] the configuration is refused" >&2; exit 1; }
                    if [[ -e "${STUB_TOGGLES}/nginx-t-fail-with-public" && -L "${fs}/etc/nginx/sites-enabled/rateguru-tits-guru-public" ]]; then
                        echo "nginx: [emerg] the candidate is refused" >&2
                        exit 1
                    fi
                    if [[ -e "${STUB_TOGGLES}/nginx-t-fail-with-https" ]] && grep -q 'listen 443 ssl;' "${fs}/etc/nginx/sites-available/rateguru-tits-guru-public" 2>/dev/null; then
                        echo "nginx: [emerg] the HTTPS candidate is refused" >&2
                        exit 1
                    fi
                    if [[ -e "${STUB_TOGGLES}/nginx-t-fail-without-public" && ! -L "${fs}/etc/nginx/sites-enabled/rateguru-tits-guru-public" ]]; then
                        echo "nginx: [emerg] the configuration without the public site is refused" >&2
                        exit 1
                    fi
                    # The current public-active render alone, by its own word: a live site's refresh refused.
                    if [[ -e "${STUB_TOGGLES}/nginx-t-fail-with-current-render" ]] && grep -qF "return 200 \"${STUB_RENDER_WORD}\\n\";" "${fs}/etc/nginx/sites-available/rateguru-tits-guru-public" 2>/dev/null; then
                        echo "nginx: [emerg] the current render is refused" >&2
                        exit 1
                    fi
                    dump >/dev/null || exit 1
                    echo "nginx: configuration file /etc/nginx/nginx.conf test is successful" >&2
                    ;;
                -T)
                    printf 'nginx -T\n' >> "${STUB_LOG}/reads.log"
                    dump
                    ;;
                *)
                    printf 'nginx %s\n' "$*" >> "${STUB_LOG}/mutations.log"
                    exit 1
                    ;;
            esac
            STUB,
        // A reload loads the public site's file as it is then, if it is linked.
        'systemctl' => <<<'STUB'
            #!/bin/bash
            case "$1" in
                is-active)
                    printf 'systemctl %s\n' "$*" >> "${STUB_LOG}/reads.log"
                    [[ -e "${STUB_TOGGLES}/nginx-inactive" ]] && exit 3
                    exit 0
                    ;;
                reload)
                    printf 'systemctl %s\n' "$*" >> "${STUB_LOG}/mutations.log"
                    [[ "$2" == nginx ]] || exit 1
                    [[ -e "${STUB_TOGGLES}/reload-fail" ]] && exit 1
                    if [[ -e "${STUB_TOGGLES}/reload-fail-once" ]]; then rm -f "${STUB_TOGGLES}/reload-fail-once"; exit 1; fi
                    # A reload the master did not take: the old configuration keeps answering.
                    [[ -e "${STUB_TOGGLES}/reload-ignored" ]] && exit 0
                    if [[ -e "${STUB_TOGGLES}/reload-ignored-after-one" ]]; then
                        [[ -e "${STUB_STATE}/reloaded-once" ]] && exit 0
                        touch "${STUB_STATE}/reloaded-once"
                    fi
                    # For the toggle's milliseconds the configuration before
                    # this reload keeps answering too, as old workers do.
                    if [[ -e "${STUB_TOGGLES}/reload-overlap" ]]; then
                        rm -f "${STUB_STATE}/stale-public" "${STUB_STATE}/overlap-served"
                        [[ ! -f "${STUB_STATE}/live-public" ]] || cp "${STUB_STATE}/live-public" "${STUB_STATE}/stale-public"
                        printf '%s\n' "$(( ${EPOCHREALTIME/./} + $(cat "${STUB_TOGGLES}/reload-overlap") * 1000 ))" > "${STUB_STATE}/overlap-until"
                    fi
                    link="${STUB_FS}/etc/nginx/sites-enabled/rateguru-tits-guru-public"
                    if [[ -L "${link}" && -f "${STUB_FS}$(readlink "${link}")" ]]; then
                        cp "${STUB_FS}$(readlink "${link}")" "${STUB_STATE}/live-public"
                    else
                        rm -f "${STUB_STATE}/live-public"
                    fi
                    ;;
                *)
                    printf 'systemctl %s\n' "$*" >> "${STUB_LOG}/mutations.log"
                    exit 1
                    ;;
            esac
            STUB,
        // Nginx's answer: the loaded public site's names — every name, once it is
        // loaded, when a toggle says it took them all — get its webroot and its
        // 503; every other name the default site, or a redirect for the MX host.
        'curl' => <<<'STUB'
            #!/bin/bash
            out="/dev/null" headers="/dev/null" host="" url="" resolve="" insecure=false
            while [[ $# -gt 0 ]]; do
                case "$1" in
                    --output) out="$2"; shift 2 ;;
                    --dump-header) headers="$2"; shift 2 ;;
                    --header) host="${2#Host: }"; shift 2 ;;
                    --resolve) resolve="$2"; shift 2 ;;
                    --insecure) insecure=true; shift ;;
                    --write-out|--max-time|--noproxy|--cacert) shift 2 ;;
                    --*) shift ;;
                    *) url="$1"; shift ;;
                esac
            done
            scheme="${url%%://*}"
            rest="${url#*://}"
            authority="${rest%%/*}"
            path="/${rest#*/}"
            [[ "${rest}" == */* ]] || path="/"
            if [[ "${scheme}" == https ]]; then
                host="${authority}"
                address="${resolve#*:443:}"
            else
                address="${authority}"
            fi
            printf 'curl %s %s\n' "${host}" "${url}" >> "${STUB_LOG}/reads.log"
            [[ -e "${STUB_TOGGLES}/curl-down" ]] && exit 7
            # Each loopback address answers only while it is up: [::1] not while
            # IPv6 is disabled on lo, as on a host that disables it.
            case "${address}" in
                "[::1]")
                    [[ -e "${STUB_TOGGLES}/ipv6-unreachable" ]] && { echo "curl: (7) Failed to connect to ::1: Connection refused" >&2; exit 7; }
                    [[ "$(cat "${STUB_FS}/proc/sys/net/ipv6/conf/lo/disable_ipv6" 2>/dev/null)" == 1 ]] && { echo "curl: (7) Failed to connect to ::1: Network is unreachable" >&2; exit 7; }
                    ;;
                127.0.0.1)
                    [[ -e "${STUB_TOGGLES}/ipv4-unreachable" ]] && { echo "curl: (7) Failed to connect to 127.0.0.1: Connection refused" >&2; exit 7; }
                    ;;
            esac
            webroot="${STUB_FS}/var/www/html"
            live="${STUB_STATE}/live-public"
            respond() {
                printf 'HTTP/1.1 %s Stub\r\n' "$1" > "${headers}"
                [[ -z "$2" ]] || printf 'Retry-After: %s\r\n' "$2" >> "${headers}"
                [[ -z "$4" ]] || printf 'Location: %s\r\n' "$4" >> "${headers}"
                [[ -z "${5:-}" ]] || printf 'Cache-Control: %s\r\n' "$5" >> "${headers}"
                [[ -z "${6:-}" ]] || printf 'Content-Type: %s\r\n' "$6" >> "${headers}"
                printf '\r\n' >> "${headers}"
                printf '%s' "$3" > "${out}"
                printf '%s' "$1"
            }
            # The internal site: the application, through its PHP-FPM pool, once deployed.
            if [[ "${host}" == *.internal ]]; then
                if [[ -e "${STUB_TOGGLES}/app-down" ]]; then respond 502 "" "Bad Gateway"
                elif [[ -f "${STUB_FS}/home/www/rateguru/production/tits-guru/current/public/index.php" ]]; then respond 200 "" "RateGuru"
                else respond 404 "" "not found"; fi
                exit 0
            fi
            # During a reload's overlap the first connection reaches a new
            # worker, and every one after it an old worker.
            if [[ -f "${STUB_STATE}/overlap-until" ]] && (( ${EPOCHREALTIME/./} < $(cat "${STUB_STATE}/overlap-until") )); then
                if [[ -e "${STUB_STATE}/overlap-served" ]]; then live="${STUB_STATE}/stale-public"; else touch "${STUB_STATE}/overlap-served"; fi
            fi
            ours=false
            if [[ -f "${live}" ]] && { [[ "${scheme}" != https ]] || grep -q 'listen 443 ssl;' "${live}"; }; then
                for name in $(sed -n 's/^ *server_name \(.*\);$/\1/p' "${live}"); do
                    [[ "${name}" != "${host}" ]] || ours=true
                done
                [[ ! -e "${STUB_TOGGLES}/public-takes-every-name" ]] || ours=true
                [[ "${scheme}" != https || ! -e "${STUB_TOGGLES}/https-takes-every-name" ]] || ours=true
            fi
            # HTTPS: the public site with the certificate of its lineage — which a
            # verifying client checks as a browser would — or the site that serves
            # the name, or the default server.
            if [[ "${scheme}" == https ]]; then
                if [[ "${ours}" != true ]]; then
                    case "${host}" in
                        *.staging.myprojects.pp.ua) respond 401 "" "401 ${host}" ;;
                        *) respond 401 "" "401 the default server" ;;
                    esac
                    exit 0
                fi
                if [[ "${insecure}" != true ]]; then
                    card="$(grep -m 1 -o 'rateguru-test-certificate .*' "${STUB_FS}/etc/letsencrypt/live/${host}/fullchain.pem" 2>/dev/null || true)"
                    field() { sed -n "s/.* $1=\([^ ]*\).*/\1/p" <<<" ${card}"; }
                    if [[ -e "${STUB_TOGGLES}/https-untrusted" || -z "${card}" || "$(field trusted)" != yes || "$(field days)" -le 0 || ",$(field names)," != *",${host},"* ]]; then
                        echo "curl: (60) SSL certificate problem" >&2
                        exit 60
                    fi
                fi
                if grep -q 'fastcgi_pass' "${live}"; then
                    # The render's own word: the current render answers it
                    # itself; an earlier one hands it to the application,
                    # which knows no such page.
                    if [[ "${path}" == /.well-known/rateguru-render ]]; then
                        [[ -e "${STUB_TOGGLES}/render-proof-silent" ]] && exit 52
                        # An address that answers once on each loopback address, and never after.
                        if [[ -e "${STUB_TOGGLES}/render-proof-silent-after-one" ]]; then
                            asked="${STUB_STATE}/render-proof-asked-${address//[^0-9A-Za-z.]/_}"
                            [[ -e "${asked}" ]] && exit 52
                            touch "${asked}"
                        fi
                        word="$(sed -n 's/^ *return 200 "\(.*\)\\n";$/\1/p' <(sed -n '/location = \/.well-known\/rateguru-render {/,/}/p' "${live}"))"
                        if [[ -n "${word}" ]]; then
                            if [[ -e "${STUB_TOGGLES}/render-proof-refused" ]]; then respond 403 "" "Forbidden"
                            else respond 200 "" "${word}"$'\n'; fi
                        elif [[ -e "${STUB_TOGGLES}/app-down" ]]; then respond 502 "" "Bad Gateway"
                        else respond 404 "" "not found"; fi
                        exit 0
                    fi
                    # Live updates' address: the render that has them answers a plain request itself.
                    if [[ "${path}" == /live/app/* ]] && grep -q 'location ^~ /live/app/' "${live}"; then
                        respond 426 "" ""
                        exit 0
                    fi
                    [[ -e "${STUB_TOGGLES}/app-down-with-current-render" ]] && grep -qF "return 200 \"${STUB_RENDER_WORD}\\n\";" "${live}" && { respond 502 "" "Bad Gateway"; exit 0; }
                    [[ -e "${STUB_TOGGLES}/app-down" ]] && { respond 502 "" "Bad Gateway"; exit 0; }
                    respond 200 "" "RateGuru"
                else
                    respond 503 3600 $'Service Unavailable\n' "" no-store
                fi
                exit 0
            fi
            if [[ "${ours}" == true ]]; then
                if [[ "${path}" =~ ^/\.well-known/acme-challenge/[A-Za-z0-9_-]+$ ]]; then
                    if [[ -f "${webroot}${path}" ]]; then respond 200 "" "$(cat "${webroot}${path}")"; else respond 404 "" "not found"; fi
                elif [[ "${path}" == /.well-known/acme-challenge/* ]]; then
                    respond 404 "" "not found"
                elif grep -q 'return 301 https://' "${live}"; then
                    respond 301 "" "" "https://${host}${path}"
                else
                    respond 503 3600 $'Service Unavailable\n'
                fi
            elif [[ -e "${STUB_TOGGLES}/mx-redirects" && "${host}" == mx1.* ]]; then
                respond 301 "" "" "https://${host}${path}"
            elif [[ "${path}" == /.well-known/acme-challenge/* ]]; then
                if [[ -f "${webroot}${path}" ]]; then respond 200 "" "$(cat "${webroot}${path}")"; else respond 404 "" "not found"; fi
            else
                respond 200 "" "Welcome to nginx!"
            fi
            STUB,
    ];
}

/**
 * A simulated production host, with OPTIONS:
 *   sites       name => content, replacing the sites-enabled the host carries
 *   registry    the installed registry's JSON (default: the committed one)
 *   ipv6        IPv6 on loopback, as publicHttpIpv6() lays it out (default: available)
 *   quic        the host's one QUIC listener in conf.d (default: there)
 *
 * @return array{scratch: string, fs: string, state: string, log: string, toggles: string, bin: string, run: string, env: array<string, string>}
 */
function publicHttpHost(array $options = []): array
{
    $scratch = makeScratchDir('rateguru-public-http', ['', '/fs', '/state', '/log', '/toggles', '/bin', '/run', '/tmp']);
    $fs = $scratch.'/fs';

    foreach (['/etc/nginx/sites-available', '/etc/nginx/sites-enabled', '/etc/nginx/conf.d', '/etc/nginx/snippets', '/var/www/html', '/proc/sys/net/ipv6/conf/lo', '/proc/net'] as $dir) {
        mkdir($fs.$dir, 0o755, true);
    }

    file_put_contents($fs.'/etc/nginx/nginx.conf', "user www-data;\npid /run/nginx.pid;\n\nevents {\n    worker_connections 768;\n}\n\nhttp {\n    include /etc/nginx/mime.types;\n    default_type application/octet-stream;\n\n    include /etc/nginx/conf.d/*.conf;\n    include /etc/nginx/sites-enabled/*;\n}\n");
    file_put_contents($fs.'/etc/nginx/mime.types', "types {\n    text/html html htm;\n    text/plain txt;\n}\n");
    file_put_contents($fs.'/var/www/html/index.nginx-debian.html', "<h1>Welcome to nginx!</h1>\n");

    $sites = $options['sites'] ?? [
        'default' => PUBLIC_HTTP_DEFAULT_SITE,
        'rateguru-tits-guru' => publicHttpInternalSite(),
        'rateguru-staging' => File::get(base_path('infrastructure/config/nginx/rateguru-staging')),
        'mailpit-staging' => File::get(base_path('infrastructure/config/nginx/mailpit-staging')),
        'mailtrap-local-staging' => File::get(base_path('infrastructure/config/nginx/mailtrap-local-staging')),
    ];

    // The internal site is the provisioned target's own, whatever else a test lays out.
    $sites['rateguru-tits-guru'] ??= publicHttpInternalSite();

    foreach ($sites as $name => $content) {
        file_put_contents($fs.'/etc/nginx/sites-available/'.$name, $content);
        symlink('/etc/nginx/sites-available/'.$name, $fs.'/etc/nginx/sites-enabled/'.$name);
    }

    // The host's one QUIC listener, as Prepare lays it down before any site
    // that speaks HTTP/3.
    if ($options['quic'] ?? true) {
        file_put_contents($fs.'/etc/nginx/conf.d/rateguru-quic.conf', publicHttpQuicListener());
    }

    foreach (publicHttpStubs() as $name => $body) {
        writeExecutable($scratch.'/bin/'.$name, $body);
    }
    // The certificate judge's openssl: the inbound mail TLS tests' own, which
    // judges a test certificate by what it says of itself.
    writeExecutable($scratch.'/bin/openssl', mailInboundStubs()['openssl']);
    file_put_contents($scratch.'/trust.pem', "the trusted certificate authorities\n");

    // The public site was prepared, and taken to HTTPS, while tits-guru was
    // planned: both registries say so unless a test says otherwise.
    file_put_contents($scratch.'/installed-registry.json', $options['registry'] ?? File::get(preActivationRegistryPath()));
    publicHttpIpv6(['fs' => $fs], $options['ipv6'] ?? 'available');
    foreach (['mutations.log', 'reads.log'] as $log) {
        file_put_contents($scratch.'/log/'.$log, '');
    }

    clearstatcache();
    $owner = (string) (posix_getpwuid(fileowner($fs))['name'] ?? '');
    $group = (string) (posix_getgrgid(filegroup($fs))['name'] ?? '');

    return [
        'scratch' => $scratch,
        'fs' => $fs,
        'state' => $scratch.'/state',
        'log' => $scratch.'/log',
        'toggles' => $scratch.'/toggles',
        'bin' => $scratch.'/bin',
        'run' => $scratch.'/run',
        'env' => [
            'PATH' => (string) getenv('PATH'),
            'HOME' => $scratch,
            'TMPDIR' => $scratch.'/tmp',
            'RATEGURU_ALLOW_TEST_OVERRIDES' => 'true',
            'RATEGURU_PUBLICHTTP_EUID' => '0',
            'RATEGURU_PUBLICHTTP_FS_ROOT' => $fs,
            'RATEGURU_PUBLICHTTP_RUN_ROOT' => $scratch.'/run',
            'RATEGURU_PUBLICHTTP_REGISTRY' => preActivationRegistryPath(),
            'RATEGURU_PUBLICHTTP_INSTALLED_REGISTRY' => $scratch.'/installed-registry.json',
            'RATEGURU_PUBLICHTTP_NGINX_BIN' => $scratch.'/bin/nginx',
            'RATEGURU_PUBLICHTTP_SYSTEMCTL_BIN' => $scratch.'/bin/systemctl',
            'RATEGURU_PUBLICHTTP_CURL_BIN' => $scratch.'/bin/curl',
            'RATEGURU_PUBLICHTTP_FILE_OWNER' => $owner,
            'RATEGURU_PUBLICHTTP_FILE_GROUP' => $group,
            'RATEGURU_PUBLICHTTP_PROBE_WAIT' => '1',
            'RATEGURU_PUBLICHTTP_RELOAD_OVERLAP' => '0',
            'RATEGURU_PUBLICHTTPS_OPENSSL_BIN' => $scratch.'/bin/openssl',
            'RATEGURU_PUBLICHTTPS_TRUST_STORE' => $scratch.'/trust.pem',
            'RATEGURU_PUBLICHTTPS_HOOK_PATH' => (string) getenv('PATH'),
            'STUB_FS' => $fs,
            'STUB_STATE' => $scratch.'/state',
            'STUB_LOG' => $scratch.'/log',
            'STUB_TOGGLES' => $scratch.'/toggles',
            // What tells the current public-active render from every earlier one.
            'STUB_RENDER_WORD' => publicHttpsRenderWord(),
        ],
    ];
}

/** The word the current public-active render answers at /.well-known/rateguru-render. */
function publicHttpsRenderWord(): string
{
    static $word = null;

    if ($word === null) {
        expect(preg_match('/^RENDER_PROOF_BODY="([^"]+)"$/m', File::get(infraScript('prepare-public-https')), $found))->toBe(1);
        $word = $found[1];
    }

    return $word;
}

/** The host's one QUIC listener, exactly as install-quic-listener renders it. */
function publicHttpQuicListener(): string
{
    static $listener = null;

    return $listener ??= publicHttpBash(<<<'BASH'
        set -Eeuo pipefail
        source infrastructure/scripts/install-quic-listener
        render_listener
        BASH);
}

/**
 * prepare-public-http --MODE --target TARGET on HOST.
 *
 * @param  array<string, string|null>  $env  null removes a variable
 * @return array{0: int, 1: string}
 */
function publicHttpRun(array $host, string $mode, array $env = [], string $target = 'tits-guru'): array
{
    $environment = array_filter([...$host['env'], ...$env], static fn (?string $value): bool => $value !== null);

    $process = proc_open(
        ['bash', infraScript('prepare-public-http'), "--{$mode}", '--target', $target],
        [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
        $host['scratch'],
        $environment,
    );
    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    return [proc_close($process), $output];
}

/** The one machine-readable result of a run, or null. @return array<string, mixed>|null */
function publicHttpResult(string $output): ?array
{
    preg_match_all('/^RATEGURU_PUBLIC_HTTP_RESULT=(.*)$/m', $output, $matches);
    expect($matches[1])->toHaveCount(1, "expected exactly one result line:\n{$output}");

    return json_decode($matches[1][0], true);
}

/** HOST's stand-ins' log NAME (mutations.log, reads.log). */
function publicHttpLog(array $host, string $name): string
{
    return (string) file_get_contents($host['log'].'/'.$name);
}

/** Empty HOST's logs, so a test sees what one run alone asked for. */
function publicHttpResetLogs(array $host): void
{
    foreach (['mutations.log', 'reads.log'] as $name) {
        file_put_contents($host['log'].'/'.$name, '');
    }
}

/**
 * IPv6 on HOST's loopback, as the kernel reports it in /proc:
 *   available                 disable_ipv6=0, ::1 on lo
 *   disabled                  disable_ipv6=1, no ::1 — a host that turns IPv6 off
 *   enabled-without-address   disable_ipv6=0, no ::1
 *   disabled-with-address     disable_ipv6=1, ::1 still on lo
 *   unreadable                neither file there
 */
function publicHttpIpv6(array $host, string $state): void
{
    $flag = $host['fs'].'/proc/sys/net/ipv6/conf/lo/disable_ipv6';
    $addresses = $host['fs'].'/proc/net/if_inet6';
    $loopback = "00000000000000000000000000000001 01 80 10 80       lo\n";
    $other = "fe80000000000000020c29fffe8b0c45 02 40 20 80     eth0\n";

    [$disable, $list] = match ($state) {
        'available' => ['0', $loopback.$other],
        'disabled' => ['1', ''],
        'enabled-without-address' => ['0', $other],
        'disabled-with-address' => ['1', $loopback],
        'unreadable' => [null, null],
    };

    @unlink($flag);
    @unlink($addresses);
    if ($disable !== null) {
        file_put_contents($flag, $disable."\n");
        file_put_contents($addresses, $list);
    }
}

/** A toggle the stand-ins read. */
function publicHttpToggle(array $host, string $name, bool $on = true): void
{
    $on ? touch($host['toggles'].'/'.$name) : @unlink($host['toggles'].'/'.$name);
}

/**
 * Every entry under HOST's /etc/nginx and /var/www/html but the public site's
 * own two, as content hash, link target or directory.
 *
 * @return array<string, string>
 */
function publicHttpTree(array $host): array
{
    $tree = [];
    $roots = [$host['fs'].'/etc/nginx', $host['fs'].'/var/www/html'];

    foreach ($roots as $root) {
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($entries as $entry) {
            $path = substr($entry->getPathname(), strlen($host['fs']));
            if ($path === PUBLIC_HTTP_FILE || $path === PUBLIC_HTTP_LINK) {
                continue;
            }
            $tree[$path] = $entry->isLink() ? 'link:'.readlink($entry->getPathname()) : ($entry->isDir() ? 'dir' : hash_file('sha256', $entry->getPathname()));
        }
    }

    ksort($tree);

    return $tree;
}

/** The public site of HOST, installed as --apply installs it, and loaded. */
function publicHttpInstalled(array $host): void
{
    [$exit, $output] = publicHttpRun($host, 'apply');
    expect($exit)->toBe(0, $output);
    publicHttpResetLogs($host);
}

function publicHttpCleanup(array $host): void
{
    removeScratchDir($host['scratch']);
}

/*
 * --- The public HTTPS site: tls-ready, and public-active at GO LIVE -----------
 *
 * The same simulated host, with Certbot's lineage of tits.guru laid out as
 * Certbot lays it out (mailInboundCertbotLineage, its test certificates and
 * openssl), Certbot's deploy hook directory beside the inbound mail
 * listener's own hook, and — for GO LIVE — a deployed release and the target's
 * PHP-FPM socket. Real Nginx and real certificates are proved by
 * tests/Support/real-nginx/scenario.sh.
 */

/** The public site's renewal hook on the simulated host, and the inbound mail listener's. */
const PUBLIC_HTTPS_HOOK = '/etc/letsencrypt/renewal-hooks/deploy/rateguru-public-https-tits-guru';
const PUBLIC_HTTPS_MAIL_HOOK = '/etc/letsencrypt/renewal-hooks/deploy/rateguru-mail-inbound-tls';

/**
 * Certbot's lineage of tits.guru on HOST: VERSION of the pair, the certificate
 * CARD describes (mailInboundTestCertificate), its key unless KEY says
 * otherwise, the renewal configuration through the webroot, Certbot's deploy
 * hook directory, and the inbound mail listener's hook in it.
 */
function publicHttpsLineage(array $host, array $card = [], ?string $key = null, int $version = 1): void
{
    mailInboundCertbotLineage($host, $version, $card + ['names' => 'tits.guru'], $key, 'tits.guru');

    $hooks = $host['fs'].'/etc/letsencrypt/renewal-hooks/deploy';
    @mkdir($hooks, 0o755, true);
    chmod($host['fs'].'/etc/letsencrypt/renewal-hooks', 0o755);
    if (! file_exists($host['fs'].PUBLIC_HTTPS_MAIL_HOOK)) {
        writeExecutable($host['fs'].PUBLIC_HTTPS_MAIL_HOOK, "#!/bin/bash\n# the inbound mail listener's own renewal hook\nexit 0\n");
    }
}

/**
 * prepare-public-https --MODE --target TARGET on HOST, with ARGUMENTS after.
 *
 * @param  array<string, string|null>  $env  null removes a variable
 * @return array{0: int, 1: string}
 */
function publicHttpsRun(array $host, string $mode, array $env = [], string $target = 'tits-guru', array $arguments = []): array
{
    $environment = array_filter([...$host['env'], ...$env], static fn (?string $value): bool => $value !== null);

    $process = proc_open(
        ['bash', infraScript('prepare-public-https'), "--{$mode}", '--target', $target, ...$arguments],
        [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
        $host['scratch'],
        $environment,
    );
    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    return [proc_close($process), $output];
}

/** The one machine-readable result of an HTTPS run, or null. @return array<string, mixed>|null */
function publicHttpsResult(string $output): ?array
{
    preg_match_all('/^RATEGURU_PUBLIC_HTTPS_RESULT=(.*)$/m', $output, $matches);
    expect($matches[1])->toHaveCount(1, "expected exactly one result line:\n{$output}");

    return json_decode($matches[1][0], true);
}

/**
 * The public site's STATE render for tits-guru, as prepare-public-https renders
 * it; with RENDER, the earlier public-active render of that name a live site may
 * still hold.
 */
function publicHttpsRender(string $state, string $render = ''): string
{
    static $renders = [];

    return $renders["{$state} {$render}"] ??= publicHttpBash(<<<BASH
        set -Eeuo pipefail
        source infrastructure/scripts/prepare-public-https
        TARGET_ID=tits-guru
        MODE=check
        load_target
        load_https_target
        render_https_site {$state} {$render}
        BASH);
}

/**
 * HOST live, as GO LIVE left it, but holding the earlier public-active RENDER:
 * a site opened before the render it would get today. The environment of an
 * active tits-guru.
 *
 * @return array<string, string>
 */
function publicHttpsLiveWithEarlierRender(array $host, string $render = 'no-http3'): array
{
    publicHttpsTlsReady($host);
    $env = publicHttpsActiveTarget($host);
    publicHttpsDeployed($host);
    [$exit, $output] = publicHttpsRun($host, 'activate', $env, 'tits-guru', ['--confirm-public']);
    expect($exit)->toBe(0, $output);

    // On disk and loaded: Nginx serves it, as it would have since GO LIVE.
    file_put_contents($host['fs'].PUBLIC_HTTP_FILE, publicHttpsRender('public-active', $render));
    copy($host['fs'].PUBLIC_HTTP_FILE, $host['state'].'/live-public');
    publicHttpResetLogs($host);

    return $env;
}

/** HOST in http-acme-ready, as Prepare tits.guru public HTTP leaves it, with the lineage in place. */
function publicHttpsReady(array $host): void
{
    publicHttpsLineage($host);
    publicHttpInstalled($host);
}

/** HOST in tls-ready, as --apply leaves it. */
function publicHttpsTlsReady(array $host): void
{
    publicHttpsReady($host);
    [$exit, $output] = publicHttpsRun($host, 'apply');
    expect($exit)->toBe(0, $output);
    publicHttpResetLogs($host);
}

/**
 * The production release deployed on HOST, as GO LIVE needs it: a release with
 * public/index.php and artisan behind current, and the target's PHP-FPM socket.
 */
function publicHttpsDeployed(array $host): void
{
    $root = $host['fs'].'/home/www/rateguru/production/tits-guru';
    @mkdir($root.'/releases/20261012000000/public', 0o755, true);
    file_put_contents($root.'/releases/20261012000000/public/index.php', "<?php\n");
    file_put_contents($root.'/releases/20261012000000/artisan', "#!/usr/bin/env php\n");
    @unlink($root.'/current');
    symlink($root.'/releases/20261012000000', $root.'/current');

    // A unix socket's path is short on some systems: bound from beside it.
    @mkdir($host['fs'].'/run/php', 0o755, true);
    $cwd = getcwd();
    chdir($host['fs'].'/run/php');
    @unlink('rateguru-tits-guru.sock');
    $server = stream_socket_server('unix://rateguru-tits-guru.sock');
    chdir($cwd);
    expect($server)->not->toBeFalse('could not create the PHP-FPM socket stand-in');
    fclose($server);
}

/**
 * The registries of an activated target: the committed registry, tits-guru
 * lifecycle=active, as the trusted bundle's and as the host's own.
 *
 * @return array<string, string>
 */
function publicHttpsActiveTarget(array $host): array
{
    // The committed registry, which has activated tits-guru, in both places —
    // the trusted bundle's, and the host's own once Prepare has installed it.
    // Copies, so a test that changes one never changes the committed file.
    copy(base_path('infrastructure/config/deployment-targets.json'), $host['scratch'].'/trusted-active-registry.json');
    copy(base_path('infrastructure/config/deployment-targets.json'), $host['scratch'].'/installed-registry.json');

    return [
        'RATEGURU_PUBLICHTTP_REGISTRY' => $host['scratch'].'/trusted-active-registry.json',
    ];
}

/**
 * Run the installed renewal hook on HOST as Certbot runs it after renewing the
 * lineage whose live directory is RENEWED.
 *
 * @return array{0: int, 1: string}
 */
function publicHttpsHook(array $host, string $renewed): array
{
    $process = proc_open(['bash', $host['fs'].PUBLIC_HTTPS_HOOK], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $host['scratch'], [
        'PATH' => (string) getenv('PATH'),
        'RENEWED_LINEAGE' => $renewed,
        'STUB_FS' => $host['fs'], 'STUB_STATE' => $host['state'], 'STUB_LOG' => $host['log'], 'STUB_TOGGLES' => $host['toggles'],
    ]);
    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    return [proc_close($process), $output];
}

/** What identifies a file on HOST, without reading it: rewritten, it changes. */
function publicHttpsIdentity(array $host, string $path): string
{
    clearstatcache();
    $file = $host['fs'].$path;

    return file_exists($file) ? fileinode($file).':'.filemtime($file).':'.substr(sprintf('%o', fileperms($file)), -4).':'.hash_file('sha256', $file) : 'absent';
}

/**
 * Certbot's tree on HOST — every certificate, link, renewal configuration and
 * hook but the public site's own — as content hash, link target or directory.
 *
 * @return array<string, string>
 */
function publicHttpsCertbotTree(array $host): array
{
    $tree = [];
    $root = $host['fs'].'/etc/letsencrypt';

    if (! is_dir($root)) {
        return $tree;
    }

    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($entries as $entry) {
        $path = substr($entry->getPathname(), strlen($host['fs']));
        if ($path === PUBLIC_HTTPS_HOOK) {
            continue;
        }
        $tree[$path] = $entry->isLink() ? 'link:'.readlink($entry->getPathname()) : ($entry->isDir() ? 'dir' : hash_file('sha256', $entry->getPathname()));
    }

    ksort($tree);

    return $tree;
}

/*
|--------------------------------------------------------------------------
| Races between processes on the test's own database
|--------------------------------------------------------------------------
|
| A race between two transactions has to be run by two PROCESSES: the test's
| own connection holds RefreshDatabase's transaction for the whole test, so a
| second connection opened in-process cannot see its rows or waits on its
| locks. Each competitor is a PHP process of its own that commits for real;
| what it commits outlives the test's transaction, so the test removes it
| through committedConnection().
|
*/

/**
 * The database the test itself is using, handed to the subprocesses so they
 * compete in the same place rather than against whatever `.env` happens to say.
 *
 * @return array<string, string>
 */
function racingEnvironment(): array
{
    $name = (string) config('database.default');

    // The database name comes from the LIVE connection, not from config: under
    // --parallel each worker runs against its own database (rateguru_test_test_N)
    // and the connection knows which one, while the configured value is still the
    // base name. A subprocess sent to the base database finds no tables at all.
    //
    // APP_ENV is pinned so the children behave like a deployment rather than
    // inheriting the worker's testing environment.
    // The explicit values come FIRST: PHP's `+` keeps the left operand, so putting
    // the inherited environment first would let the worker's own DB_DATABASE — the
    // base name, not this worker's — override everything resolved here.
    return array_filter([
        'APP_ENV' => 'production',
        'DB_CONNECTION' => $name,
        'DB_HOST' => (string) config("database.connections.{$name}.host"),
        'DB_PORT' => (string) config("database.connections.{$name}.port"),
        'DB_DATABASE' => (string) DB::connection()->getDatabaseName(),
        'DB_USERNAME' => (string) config("database.connections.{$name}.username"),
        'DB_PASSWORD' => (string) config("database.connections.{$name}.password"),
    ], fn (string $value): bool => $value !== '') + array_filter($_SERVER, 'is_string');
}

/**
 * A component's snapshot from a rendered page, as the browser would send it
 * back in a Livewire update.
 */
function pageComponentSnapshot(string $html, string $componentName): string
{
    preg_match_all('/wire:snapshot="([^"]*)"/', $html, $matches);

    foreach ($matches[1] as $attribute) {
        $snapshot = html_entity_decode($attribute, ENT_QUOTES | ENT_HTML5);

        if ((json_decode($snapshot, true)['memo']['name'] ?? null) === $componentName) {
            return $snapshot;
        }
    }

    throw new RuntimeException("the page rendered no [{$componentName}] component");
}

/**
 * Hides the comment as another moderator would, at the moment the action under
 * test locks its moderator's row: after the page's own check that the comment
 * is visible, before the action locks the comment. The returned closure says
 * whether that has happened.
 *
 * @return Closure(): bool
 */
function hideCommentOnceTheModeratorIsLocked(Comment $comment): Closure
{
    $landed = false;

    DB::listen(function (QueryExecuted $query) use ($comment, &$landed): void {
        // Identifier quoting is stripped rather than matched: PostgreSQL quotes
        // "users", MariaDB `users`.
        $sql = strtolower(str_replace(['"', '`'], '', $query->sql));

        if (! $landed && preg_match('/\bfrom users\b/', $sql) === 1 && str_contains($sql, 'for update')) {
            $landed = true;
            DB::table('comments')->where('id', $comment->id)->update(['status' => CommentStatus::Hidden->value]);
        }
    });

    return function () use (&$landed): bool {
        return $landed;
    };
}

/**
 * A connection outside the test's own transaction, for state that was committed
 * by another process and therefore has to be read and removed for real. A
 * second name gives a second, independent session — a competitor that has to
 * wait on the first one's locks.
 */
function committedConnection(string $name = 'committed_peer'): ConnectionInterface
{
    $default = (string) config('database.default');
    $peer = config("database.connections.{$default}");

    // Never a persistent connection. Tests keep one persistent PostgreSQL
    // connection per worker (tests/TestCase.php), and PDO gives every
    // persistent handle with the same DSN and credentials the SAME server
    // connection: a persistent peer would sit inside the test's own
    // transaction, and freeing it would roll that transaction back mid-test.
    $peer['options'] = [PDO::ATTR_PERSISTENT => false] + ($peer['options'] ?? []);

    config(["database.connections.{$name}" => $peer]);
    DB::purge($name);

    return DB::connection($name);
}

/**
 * A scratch directory of its own for one race: its barriers, and a `disk`
 * directory the competitors store their files on. The test removes it when
 * the race is over.
 */
function raceDirectory(string $prefix): string
{
    $directory = sys_get_temp_dir().'/rateguru-'.$prefix.'-race-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($directory.'/disk', 0o700);

    return $directory;
}

/**
 * Removes what the competitors of a Content Studio plan race committed, as
 * they committed it — for real: the plans those users made, and with them
 * their discussions and actions, the photos, the moderation they did, and the
 * users themselves.
 *
 * @param  list<int>  $userIds
 */
function forgetStudioPlanRace(ConnectionInterface $db, array $userIds, string $directory): void
{
    $assetIds = $db->table('media_assets')->whereIn('owner_user_id', $userIds)->pluck('id');

    $db->table('studio_plans')->whereIn('created_by_user_id', $userIds)->delete();
    $db->table('media_assets')->whereIn('id', $assetIds)->delete();
    $db->table('moderation_logs')->whereIn('moderator_id', $userIds)->delete();
    $db->table('users')->whereIn('id', $userIds)->delete();
    File::deleteDirectory($directory);
}

/**
 * One competitor in a race between processes: a PHP process of its own
 * running one action against the test's database, stopped where the race is
 * decided until the other competitor is there too. Nobody sleeps for a
 * guessed length of time, and a peer that never arrives is a loud failure.
 *
 * How the two meet is `$job['sync']`:
 *
 * - `meet` (the default): both announce themselves just before their first
 *   user lock and wait for each other, so both are demonstrably about to lock
 *   before either does. Once its first lock is taken, each waits again —
 *   until the other holds its own first lock, or is seen waiting for this one
 *   (`pg_blocking_pids`). Locking the same row first, the second waits behind
 *   the first and they take turns; locking different rows first, both hold
 *   one and want the other, and PostgreSQL kills one of them with a deadlock.
 * - `lead`: runs until it holds what the race is about — its first
 *   `studio_plans` row lock, or with `hold` set to `release` its release of a
 *   photo — then waits until the follower is seen waiting for it, or has
 *   finished without needing to, and only then goes on to commit.
 * - `follow`: starts its action only once the leader holds.
 * - `solo`: neither waits nor holds — one step of a race played out in turn.
 *
 * The output says `ok`, or `failed:` with the exception's class and message.
 *
 * - `hold` says what the leader holds: its first `studio_plans` lock (`plan`,
 *   the default), its first `studio_plan_actions` lock (`action`), its release
 *   of a photo (`release`), a vote cast (`vote`), a rating option written
 *   (`option`), a user's row written (`user`), a Persona's profile written
 *   (`profile`), a discussion generation claimed by its job (`claim`), a post
 *   or a comment written (`post`, `comment`), a comment deleted, hidden or
 *   restored (`comment-change`) or a report filed (`report`) with its
 *   transaction still open, or — for an executor — the moment
 *   between its committed claim and its run, holding nothing (`run`).
 *   With `die` set, the leader is killed right there instead, as a worker
 *   dies, and its transaction rolled back.
 *
 * @param  array{action: string, admin: int, disk: string, sync?: string, hold?: string, die?: bool, config?: array<string, mixed>, persona?: int, plan?: int, version?: int, title?: string, asset?: int, studio_action?: int, target?: int, post?: int, comment?: int, option?: int, nodes?: list<array<string, mixed>>, votes?: list<array<string, mixed>>, publish_at?: string, personas?: list<int>, generation?: int, attempt?: string, response?: array<string, mixed>}  $job
 * @return array{process: resource, pipes: array<int, resource>}
 */
function lockRaceCompetitor(string $barrierDir, string $label, array $job): array
{
    $script = <<<'PHP'
        <?php
        [$barrierDir, $base, $label, $job] = [$argv[1], $argv[2], $argv[3], json_decode($argv[4], true, flags: JSON_THROW_ON_ERROR)];
        require $base.'/vendor/autoload.php';
        $app = require_once $base.'/bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        // A stored photo lands in the test's scratch directory, and nothing is
        // queued — so photo analysis and text suggestions, switched on here,
        // never send anything.
        config([
            'filesystems.disks.'.config('media.disks.public').'.root' => $job['disk'],
            'queue.connections.null' => ['driver' => 'null'],
            'queue.default' => 'null',
            'content_studio.image_analysis.enabled' => true,
            'content_studio.image_analysis.api_key' => 'race-test-credential-never-real',
        ]);
        // The race's own settings, such as how soon a running action is taken
        // back, or a cache of its own — which the rate limiter, resolved
        // already while the application booted, takes up only once it is
        // resolved again.
        config($job['config'] ?? []);
        $app->forgetInstance(Illuminate\Cache\RateLimiter::class);
        Illuminate\Support\Facades\RateLimiter::clearResolvedInstance(Illuminate\Cache\RateLimiter::class);

        $db = Illuminate\Support\Facades\DB::connection();
        $peer = $label === 'a' ? 'b' : 'a';
        $pid = (int) $db->selectOne('select pg_backend_pid() as pid')->pid;
        // Written whole, then put in place: a file being written is there, empty, before its pid is, and a
        // competitor reading it then would watch backend 0 wait for it, never this one.
        file_put_contents("{$barrierDir}/pid-{$label}.part", (string) $pid);
        rename("{$barrierDir}/pid-{$label}.part", "{$barrierDir}/pid-{$label}");

        $await = static function (Closure $arrived, string $failure): void {
            $deadline = microtime(true) + 20;

            while (microtime(true) < $deadline) {
                if ($arrived()) {
                    return;
                }

                usleep(1000);
            }

            throw new RuntimeException($failure);
        };

        $peerPid = static function () use ($await, $barrierDir, $peer): int {
            $await(fn (): bool => is_file("{$barrierDir}/pid-{$peer}"), 'the other competitor never started');

            return (int) file_get_contents("{$barrierDir}/pid-{$peer}");
        };

        // Whether $waiter is waiting for a lock $holder has.
        $waitsFor = static fn (int $waiter, int $holder): bool => (bool) $db->selectOne('select ? = any(pg_blocking_pids(?)) as blocked', [$holder, $waiter])->blocked;

        $locks = static fn (string $table, string $sql): bool => preg_match('/\bfrom\s+"?'.$table.'"?\s/i', $sql) === 1
            && str_contains(strtolower($sql), 'for update');

        $sync = $job['sync'] ?? 'meet';

        if ($sync === 'meet') {
            $stage = 'before';

            $db->beforeExecuting(function (string $sql) use (&$stage, $locks, $await, $barrierDir, $label, $peer): void {
                if ($stage !== 'before' || ! $locks('users', $sql)) {
                    return;
                }

                $stage = 'locking';
                touch("{$barrierDir}/ready-{$label}");
                $await(fn (): bool => is_file("{$barrierDir}/ready-{$peer}"), 'the other competitor never reached its first user lock');
            });

            $db->listen(function (Illuminate\Database\Events\QueryExecuted $query) use (&$stage, $locks, $await, $barrierDir, $label, $peer, $pid, $peerPid, $waitsFor): void {
                if ($stage !== 'locking' || ! $locks('users', $query->sql)) {
                    return;
                }

                $stage = 'holding';
                touch("{$barrierDir}/holding-{$label}");
                $other = $peerPid();

                $await(
                    fn (): bool => is_file("{$barrierDir}/holding-{$peer}") || $waitsFor($other, $pid),
                    'the other competitor neither took its first user lock nor waited for this one',
                );
            });
        }

        if ($sync === 'lead' && ($job['hold'] ?? null) !== 'run') {
            $held = false;
            $holds = match ($job['hold'] ?? 'plan') {
                'release' => static fn (string $sql): bool => preg_match('/^\s*update\s+"?media_assets"?\s/i', $sql) === 1,
                // A post written, its transaction still open.
                'post' => static fn (string $sql): bool => preg_match('/^\s*insert\s+into\s+"?posts"?\s/i', $sql) === 1,
                // A comment written, its transaction still open.
                'comment' => static fn (string $sql): bool => preg_match('/^\s*insert\s+into\s+"?comments"?\s/i', $sql) === 1,
                // A comment deleted, hidden or restored, its transaction still open.
                'comment-change' => static fn (string $sql): bool => preg_match('/^\s*update\s+"?comments"?\s/i', $sql) === 1,
                // A vote cast — on a post, on a comment, or for a rating option — its transaction still open.
                'vote' => static fn (string $sql): bool => preg_match('/^\s*insert\s+into\s+"?(post|comment|rating)_votes"?\s/i', $sql) === 1,
                // A report filed, its transaction still open.
                'report' => static fn (string $sql): bool => preg_match('/^\s*insert\s+into\s+"?reports"?\s/i', $sql) === 1,
                // A rating option written — archived or deleted, say — its transaction still open.
                'option' => static fn (string $sql): bool => preg_match('/^\s*(update|delete\s+from)\s+"?rating_options"?\s/i', $sql) === 1,
                'action' => static fn (string $sql): bool => $locks('studio_plan_actions', $sql),
                // A user's row written, its transaction still open.
                'user' => static fn (string $sql): bool => preg_match('/^\s*update\s+"?users"?\s/i', $sql) === 1,
                // A discussion generation claimed, committed by its own statement.
                'claim' => static fn (string $sql): bool => preg_match('/^\s*update\s+"?studio_plan_discussion_generations"?\s/i', $sql) === 1,
                // A Persona's profile written, its transaction still open.
                'profile' => static fn (string $sql): bool => preg_match('/^\s*update\s+"?persona_profiles"?\s/i', $sql) === 1,
                default => static fn (string $sql): bool => $locks('studio_plans', $sql),
            };
            $dies = (bool) ($job['die'] ?? false);

            $db->listen(function (Illuminate\Database\Events\QueryExecuted $query) use (&$held, $holds, $dies, $await, $barrierDir, $label, $peer, $pid, $peerPid, $waitsFor): void {
                if ($held || ! $holds($query->sql)) {
                    return;
                }

                $held = true;
                touch("{$barrierDir}/holding-{$label}");

                // A worker killed right there: its connection closes, and PostgreSQL rolls its transaction back.
                if ($dies) {
                    exit(137);
                }

                $other = $peerPid();

                $await(
                    fn (): bool => is_file("{$barrierDir}/done-{$peer}") || $waitsFor($other, $pid),
                    'the follower neither waited for this competitor nor finished',
                );
            });
        }

        if ($sync === 'lead' && ($job['hold'] ?? null) === 'run') {
            // An executor between its claim, committed, and its run: about to
            // lock the action again, holding nothing — until the other has done
            // all it came to do.
            $actionLocks = 0;

            $db->beforeExecuting(function (string $sql) use (&$actionLocks, $locks, $await, $barrierDir, $label, $peer): void {
                if (! $locks('studio_plan_actions', $sql) || ++$actionLocks !== 2) {
                    return;
                }

                touch("{$barrierDir}/holding-{$label}");
                $await(fn (): bool => is_file("{$barrierDir}/done-{$peer}"), 'the follower never finished');
            });
        }

        if ($sync === 'follow') {
            $await(fn (): bool => is_file("{$barrierDir}/holding-{$peer}"), 'the leader never took what the race is about');
        }

        $admin = App\Models\User::query()->findOrFail($job['admin']);
        $plan = isset($job['plan']) ? App\Models\StudioPlan::query()->findOrFail($job['plan']) : null;
        $persona = isset($job['persona']) ? App\Models\User::query()->with('personaProfile')->findOrFail($job['persona']) : null;
        $drawn = $persona !== null ? App\Data\Personas\PersonaData::of($persona, $persona->personaProfile) : null;
        $photo = fn () => Illuminate\Http\UploadedFile::fake()->image('raced.jpg', 64, 64);

        try {
            match ($job['action']) {
                'edit' => app(App\Actions\Personas\UpdatePersonaAction::class)->handle(
                    $admin, $persona, new App\Data\Personas\PersonaData(...[
                        ...get_object_vars($drawn),
                        'bio' => 'Raced',
                        'languages' => $drawn->languages !== [] ? $drawn->languages : ['en'],
                        // A habit its comments are typed in, so a proposal written for it no longer fits.
                        'emojiFrequency' => $drawn->emojiFrequency === App\Enums\PersonaEmojiFrequency::Frequent ? App\Enums\PersonaEmojiFrequency::None : App\Enums\PersonaEmojiFrequency::Frequent,
                    ]), $drawn->fingerprint(),
                ),
                'photo' => app(App\Actions\Personas\SetPersonaAvatarAction::class)->handle(
                    $admin, $persona, $photo(), $drawn->fingerprint(), $persona->avatar_asset_id,
                ),
                'ban' => app(App\Actions\Moderation\BanUserAction::class)->handle($admin, $persona, 'Raced'),
                'limit' => app(App\Actions\Moderation\LimitUserAction::class)->handle($admin, $persona, 'Raced'),
                'restore' => app(App\Actions\Moderation\RestoreUserAccessAction::class)->handle($admin, $persona, 'Raced'),
                'plan-edit' => app(App\Actions\Studio\UpdateStudioPlanAction::class)->handle(
                    $admin, $plan, new App\Data\Studio\StudioPlanData(authorUserId: $plan->author_user_id, title: $job['title']), $job['version'],
                ),
                'plan-author' => app(App\Actions\Studio\UpdateStudioPlanAction::class)->handle(
                    $admin, $plan, new App\Data\Studio\StudioPlanData(authorUserId: $persona->id, title: $plan->title), $job['version'],
                ),
                // A new date for the post, the rest of the draft as it is.
                'plan-date' => app(App\Actions\Studio\UpdateStudioPlanAction::class)->handle(
                    $admin, $plan, new App\Data\Studio\StudioPlanData(
                        authorUserId: $plan->author_user_id,
                        title: $plan->title,
                        publicationMode: App\Enums\StudioPlanPublicationMode::AtDate,
                        publishAt: Carbon\CarbonImmutable::parse($job['publish_at']),
                    ), $job['version'],
                ),
                'plan-photo' => app(App\Actions\Studio\SetStudioPlanImageAction::class)->handle($admin, $plan, $photo(), $job['version']),
                'plan-delete' => app(App\Actions\Studio\DeleteStudioPlanDraftAction::class)->handle($admin, $plan, $job['version']),
                'plan-approve' => app(App\Actions\Studio\ApproveStudioPlanAction::class)->handle($admin, $plan, $job['version']),
                // A draft's whole discussion saved; says the plan's version it left.
                'discussion-save' => fwrite(STDOUT, 'version '.app(App\Actions\Studio\SaveStudioDiscussionTreeAction::class)->handle(
                    $admin, $plan, new App\Data\Studio\StudioDiscussionData(array_map(fn (array $node) => new App\Data\Studio\StudioDiscussionNodeData(...$node), $job['nodes'])), $job['version'],
                )->lockVersion."\n"),
                // A draft's whole set of votes saved; says the plan's version it left.
                'votes-save' => fwrite(STDOUT, 'version '.app(App\Actions\Studio\SaveStudioVotesAction::class)->handle(
                    $admin, $plan, new App\Data\Studio\StudioVotesData(array_map(fn (array $vote) => new App\Data\Studio\StudioVoteData(...$vote), $job['votes'])), $job['version'],
                )->lockVersion."\n"),
                // A whole thread of one comment asked for, its Persona picked by the code; says which generation it was given.
                'discussion-request' => fwrite(STDOUT, 'generation '.app(App\Actions\Studio\RequestStudioDiscussionGenerationAction::class)->handle($admin, $plan, new App\Data\Studio\StudioDiscussionGenerationData(
                    mode: App\Enums\StudioDiscussionGenerationMode::FullDiscussion, expectedLockVersion: $job['version'], commentCount: 1,
                ))->id."\n"),
                // A discussion generation's job, the provider faked: each request it sends leaves a file behind.
                'discussion-job' => (function () use ($job, $barrierDir, $label): void {
                    Illuminate\Support\Facades\Http::fake(function () use ($job, $barrierDir, $label) {
                        touch("{$barrierDir}/http-{$label}-".bin2hex(random_bytes(4)));

                        return Illuminate\Support\Facades\Http::response($job['response']);
                    });
                    app()->call([new App\Jobs\Studio\GenerateStudioDiscussionJob($job['generation'], $job['attempt']), 'handle']);
                })(),
                // A proposal taken into the discussion; says the plan's version it left.
                'discussion-apply' => fwrite(STDOUT, 'version '.app(App\Actions\Studio\ApplyStudioDiscussionGenerationAction::class)->handle($admin, $plan, $job['generation'], $job['version'])->lockVersion."\n"),
                // Content Studio's executor and dispatcher; the executor says what the action became.
                'execute' => fwrite(STDOUT, 'became '.(app(App\Actions\Studio\ExecuteStudioAction::class)->handle((int) $job['studio_action'])?->value ?? 'nothing')."\n"),
                'dispatch' => fwrite(STDOUT, 'dispatched '.json_encode(app(App\Actions\Studio\DispatchDueStudioActionsAction::class)->handle())."\n"),
                // An administrator's operations in the Action queue; each says what it did, or why it did nothing.
                'cancel-action' => fwrite(STDOUT, 'cancelled '.json_encode(app(App\Actions\Studio\CancelStudioActionAction::class)->handle($admin, (int) $job['studio_action']))."\n"),
                'retry-action' => fwrite(STDOUT, 'retried '.app(App\Actions\Studio\RetryStudioActionAction::class)->handle($admin, (int) $job['studio_action'])->id."\n"),
                'stop-plan' => fwrite(STDOUT, 'stopped '.json_encode(app(App\Actions\Studio\StopStudioPlanAction::class)->handle($admin, (int) $job['studio_plan']))."\n"),
                // Recovery sends it again, and a worker runs what it sent.
                'dispatch-execute' => fwrite(STDOUT, 'dispatched '.json_encode(app(App\Actions\Studio\DispatchDueStudioActionsAction::class)->handle())."\n"
                    .'became '.(app(App\Actions\Studio\ExecuteStudioAction::class)->handle((int) $job['studio_action'])?->value ?? 'nothing')."\n"),
                'post-from-asset' => app(App\Actions\Posts\CreatePostAction::class)->handle($persona, new App\Data\Posts\CreatePostData(title: $job['title'], imageAssetId: (int) $job['asset'])),
                // An administrator made a member by an operator — no screen demotes
                // an administrator — on the locked row: no longer one who may approve.
                'demote' => Illuminate\Support\Facades\DB::transaction(fn () => App\Models\User::query()->whereKey($job['target'])->lockForUpdate()->firstOrFail()
                    ->forceFill(['role' => App\Enums\UserRole::User])->save()),
                // An account deleted, on its locked row, as deleting it leaves it: a tombstone.
                'tombstone' => Illuminate\Support\Facades\DB::transaction(fn () => App\Models\User::query()->whereKey($job['target'])->lockForUpdate()->firstOrFail()
                    ->forceFill(['status' => App\Enums\UserStatus::Deleted])->save()),
                'hide-post' => app(App\Actions\Moderation\HidePostAction::class)->handle($admin, App\Models\Post::query()->findOrFail($job['post']), 'Raced'),
                // A member's own comment on a post, or a moderator hiding a comment.
                'comment' => app(App\Actions\Comments\AddCommentAction::class)->handle($admin, App\Models\Post::query()->findOrFail($job['post']), 'Raced'),
                'hide-comment' => app(App\Actions\Comments\HideCommentAction::class)->handle($admin, App\Models\Comment::query()->findOrFail($job['comment']), 'Raced'),
                // A moderator restoring a hidden comment, or a member deleting their own.
                'restore-comment' => app(App\Actions\Comments\RestoreCommentAction::class)->handle($admin, App\Models\Comment::query()->findOrFail($job['comment']), 'Raced'),
                'delete-comment' => app(App\Actions\Comments\DeleteCommentAction::class)->handle($admin, App\Models\Comment::query()->findOrFail($job['comment'])),
                'vote-post' => app(App\Actions\Votes\VotePostAction::class)->handle($admin, App\Models\Post::query()->findOrFail($job['post']), App\Enums\VoteType::Up),
                // A member's report of a post.
                'report-post' => app(App\Actions\Reports\ReportContentAction::class)->handle($admin, App\Models\Post::query()->findOrFail($job['post']), App\Enums\ReportReason::Spam),
                // One user following another.
                'follow' => app(App\Actions\Follows\FollowAuthorAction::class)->handle($admin, App\Models\User::query()->findOrFail($job['target'])),
                // A member's own vote on a comment.
                'vote-comment' => app(App\Actions\Votes\VoteCommentAction::class)->handle($admin, App\Models\Comment::query()->findOrFail($job['comment']), App\Enums\VoteType::Up),
                // An administrator archiving a rating option.
                'archive-option' => app(App\Actions\Rating\ArchiveRatingOptionAction::class)->handle($admin, App\Models\RatingOption::query()->findOrFail($job['option'])),
                // An administrator deleting a rating option.
                'delete-option' => app(App\Actions\Rating\DeleteRatingOptionAction::class)->handle($admin, App\Models\RatingOption::query()->findOrFail($job['option'])),
                // The post's request a stored photo asks for — its analysis and options; says which attempt it was given.
                'plan-analysis' => fwrite(STDOUT, 'attempt '.app(App\Actions\Studio\RequestStudioImageAnalysisAction::class)->handle($admin, $plan, (int) $plan->image_asset_id)->attempt_id."\n"),
                // What Release in Media diagnostics runs.
                'media-release' => app(App\Services\Media\MediaLifecycleService::class)->releaseUnreferenced(collect([(int) $job['asset']])),
            };

            touch("{$barrierDir}/done-{$label}");
            fwrite(STDOUT, "ok\n");
            exit(0);
        } catch (Throwable $e) {
            touch("{$barrierDir}/done-{$label}");
            fwrite(STDOUT, 'failed: '.get_class($e).': '.$e->getMessage()."\n");
            exit(1);
        }
        PHP;

    $scriptPath = $barrierDir."/competitor-{$label}.php";
    file_put_contents($scriptPath, $script);

    $process = proc_open(
        [PHP_BINARY, $scriptPath, $barrierDir, base_path(), $label, json_encode($job, JSON_THROW_ON_ERROR)],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        base_path(),
        racingEnvironment(),
    );

    expect($process)->not->toBeFalse("the {$label} competitor must start");

    return ['process' => $process, 'pipes' => $pipes];
}

/**
 * Waits for every competitor to finish and says how each did.
 *
 * @param  list<array{process: resource, pipes: array<int, resource>}>  $competitors
 * @return array{results: list<array{output: string, stderr: string, status: int}>, report: string}
 */
function finishedRace(array $competitors): array
{
    $results = [];

    foreach ($competitors as $competitor) {
        $output = trim((string) stream_get_contents($competitor['pipes'][1]));
        $stderr = trim((string) stream_get_contents($competitor['pipes'][2]));
        fclose($competitor['pipes'][1]);
        fclose($competitor['pipes'][2]);
        $results[] = ['output' => $output, 'stderr' => $stderr, 'status' => proc_close($competitor['process'])];
    }

    $report = collect($results)
        ->map(fn (array $result, int $index): string => "competitor {$index}: status={$result['status']} {$result['output']} {$result['stderr']}")
        ->implode("\n");

    // Both must have been where the race is decided together, or there was no race.
    expect(preg_match('/never (reached|started|took)|neither/', $report))->toBe(0, "a competitor raced nobody:\n{$report}");

    return ['results' => $results, 'report' => $report];
}

// =============================================================================
// Content Studio photo analysis
// =============================================================================

/**
 * ffmpeg taking frames, as a bound RecordingMediaToolRunner: each of the
 * first $runs runs writes a small real JPEG where it is asked to — its last
 * argument — 36 high and 64 wide, one wider for each run before it, so the
 * frames can be told apart; but those numbered in $failing (from 0) exit as
 * ffmpeg does on a frame it cannot take. Each takes $millisecondsEach on
 * $clock — never longer than its timeout, past which it is stopped, as the
 * real runner stops it, and writes nothing.
 *
 * @param  list<int>  $failing
 */
function bindFrameTakingFfmpeg(array $failing = [], int $millisecondsEach = 0, int $runs = 8, ?StudioClock $clock = null): RecordingMediaToolRunner
{
    return bindRecordingMediaToolRunner(array_map(fn (int $run): Closure => function (array $arguments, int $timeout) use ($run, $failing, $millisecondsEach, $clock): MediaToolResult {
        $clock?->advance(min($millisecondsEach, $timeout * 1000) / 1000);

        if ($millisecondsEach > $timeout * 1000) {
            throw MediaToolTimedOutException::after(MediaTool::Ffmpeg, $timeout);
        }

        if (in_array($run, $failing, true)) {
            return new MediaToolResult(1, '', 'Invalid data found when processing input');
        }

        file_put_contents((string) end($arguments), jpegMarkerBytes(64 + $run, 36));

        return new MediaToolResult(0, '', '');
    }, range(0, $runs - 1)));
}

/** A stopped StudioClock, bound for the job and the frames to count on, for the test to move. */
function stopStudioClock(): StudioClock
{
    $clock = StudioClock::stopped();
    app()->instance(StudioClock::class, $clock);

    return $clock;
}

/**
 * The files the frame runs a RecordingMediaToolRunner recorded were asked to write.
 *
 * @return list<string>
 */
function framePathsAskedOf(RecordingMediaToolRunner $runner): array
{
    return array_map(fn (array $call): string => (string) end($call['arguments']), $runner->calls);
}

/**
 * A Draft whose Ready video — or animated GIF — is stored on the faked
 * public disk, as processing leaves one: its master, and its poster's feed
 * variant as a real JPEG, so a request that falls back to the poster can
 * send it.
 *
 * @param  array<string, mixed>  $asset  the asset's attributes (media_type, duration_ms, has_audio, ...)
 * @param  array<string, mixed>  $plan
 */
function studioPlanWithStoredVideo(array $asset = [], array $plan = []): StudioPlan
{
    $video = videoAssetWithPosterVariants($asset + ['duration_ms' => 24_000], MediaVariantName::PostFeed1280);
    $poster = $video->variants->sole();
    Storage::disk($poster->disk)->put($poster->path, jpegMarkerBytes(36, 64));

    return StudioPlan::factory()->create(['image_asset_id' => $video->id, ...$plan]);
}

/** Never a real key: what the tests switch photo analysis on with. */
const STUDIO_ANALYSIS_TEST_API_KEY = 'studio-analysis-test-credential-never-real-7b2e';

/**
 * Photo analysis switched on with the test key and the given settings
 * replaced — so a test reads as "analysis, configured", whatever .env holds.
 *
 * @param  array<string, mixed>  $overrides  keys of content_studio.image_analysis
 */
function configureStudioImageAnalysis(array $overrides = []): void
{
    foreach (array_replace(['enabled' => true, 'api_key' => STUDIO_ANALYSIS_TEST_API_KEY], $overrides) as $key => $value) {
        config(["content_studio.image_analysis.{$key}" => $value]);
    }
}

/**
 * A completed Responses API body whose structured output is the post written
 * from its photo: the factory's description with what a visitor notices,
 * these fields of it replaced, and one text for each title and description
 * slot — the factory's ten titles and three descriptions unless others are
 * given, slot `t1` first.
 *
 * @param  array<string, mixed>  $fields  description fields replaced
 * @param  array<string, mixed>  $overrides  top-level response keys replaced or added
 * @param  list<string>|null  $titles
 * @param  list<string>|null  $descriptions
 * @return array<string, mixed>
 */
function studioImageDescriptionBody(array $fields = [], array $overrides = [], ?array $titles = null, ?array $descriptions = null): array
{
    return openAiResponseBody(
        json_encode(studioPostAnswer($fields, $titles, $descriptions), JSON_THROW_ON_ERROR),
        array_replace(['id' => 'resp_studio_analysis_test', 'model' => 'gpt-4.1-mini-2025-04-14'], $overrides),
    );
}

/**
 * The structured answer of the post's request, as studioImageDescriptionBody() sends it.
 *
 * @param  array<string, mixed>  $fields
 * @param  list<string>|null  $titles
 * @param  list<string>|null  $descriptions
 * @return array{analysis: array<string, mixed>, titles: list<array{slot: string, text: string}>, descriptions: list<array{slot: string, text: string}>}
 */
function studioPostAnswer(array $fields = [], ?array $titles = null, ?array $descriptions = null): array
{
    $bySlot = fn (string $prefix, array $texts): array => array_map(
        fn (int $index, string $text): array => ['slot' => $prefix.($index + 1), 'text' => $text],
        array_keys($texts),
        $texts,
    );

    return [
        'analysis' => StudioPlanImageAnalysisFactory::description(['viewer_notes' => StudioPlanImageAnalysisFactory::viewerNotes(), ...$fields]),
        'titles' => $bySlot('t', $titles ?? StudioPlanTextGenerationFactory::titles()),
        'descriptions' => $bySlot('d', $descriptions ?? array_slice(StudioPlanTextGenerationFactory::descriptions(), 0, 3)),
    ];
}

/**
 * The analysis a photo asks for when the editor stores it — or, with the
 * attempt on screen as $replacing, Re-run analysis or Try again — for the
 * photo the editor shows: the plan's own unless another is named.
 */
function requestStudioImageAnalysis(User $admin, StudioPlan $plan, ?int $imageAssetId = null, ?string $replacing = null): StudioPlanImageAnalysis
{
    return app(RequestStudioImageAnalysisAction::class)->handle($admin, $plan, $imageAssetId ?? (int) $plan->image_asset_id, $replacing);
}

/** Runs the job of that attempt, as a worker would. */
function runStudioImageAnalysisJob(StudioPlanImageAnalysis $analysis): void
{
    app()->call([new AnalyzeStudioPlanImageJob($analysis->id, $analysis->attempt_id), 'handle']);
}

/**
 * A Draft whose photo is really stored, on the faked public disk: its master
 * and, unless told otherwise, its ~1280 px feed variant — what analysis reads.
 *
 * @param  array<string, mixed>  $attributes
 */
function studioPlanWithStoredPhoto(array $attributes = [], bool $withFeedVariant = true): StudioPlan
{
    $plan = StudioPlan::factory()->withImage()->create($attributes);
    $asset = MediaAsset::query()->findOrFail($plan->image_asset_id);

    Storage::disk($asset->disk)->put($asset->path, jpegMarkerBytes(48, 32));

    if ($withFeedVariant) {
        $variant = MediaVariant::factory()->named(MediaVariantName::PostFeed1280)->create([
            'media_asset_id' => $asset->id,
            'width' => 36,
            'height' => 24,
        ]);

        Storage::disk($variant->disk)->put($variant->path, jpegMarkerBytes(36, 24));
    }

    return $plan;
}

// =============================================================================
// Content Studio post texts and threads
// =============================================================================

/**
 * A Draft with a photo whose analysis has finished — the factory's
 * description, or this one — so post texts may be written for it.
 *
 * @param  array<string, mixed>  $attributes
 * @param  array<string, mixed>|null  $description
 */
function studioPlanWithFinishedAnalysis(array $attributes = [], ?array $description = null): StudioPlan
{
    $plan = StudioPlan::factory()->withImage()->create($attributes);
    StudioPlanImageAnalysis::factory()->forPlan($plan)->completed($description)->create();

    return $plan;
}

// =============================================================================
// Content Studio discussion generation
// =============================================================================

/**
 * Turns discussion generation on: photo analysis's key and settings, with
 * these of its own replaced.
 *
 * @param  array<string, mixed>  $overrides  content_studio.discussion_generation settings
 */
function configureStudioDiscussionGeneration(array $overrides = []): void
{
    configureStudioImageAnalysis();

    foreach ($overrides as $key => $value) {
        config(["content_studio.discussion_generation.{$key}" => $value]);
    }
}

/**
 * A Persona with a profile of its own: these profile fields, the factory's
 * for the rest.
 *
 * @param  array<string, mixed>  $profile
 * @param  array<string, mixed>  $account
 */
function studioPersonaWithProfile(array $profile = [], array $account = []): User
{
    $persona = User::factory()->persona()->create($account);
    PersonaProfile::factory()->create(['user_id' => $persona->id, ...$profile]);

    return $persona->load('personaProfile');
}

/**
 * A Draft a discussion may be written for: a photo whose analysis has
 * finished, and a final title.
 *
 * @param  array<string, mixed>  $attributes
 */
function discussionReadyStudioPlan(array $attributes = []): StudioPlan
{
    return studioPlanWithFinishedAnalysis(['title' => 'A quiet harbour at dawn', ...$attributes]);
}

/**
 * Asks for a discussion generation as an administrator who saw the plan just
 * now would: a whole discussion unless the fields say otherwise.
 *
 * @param  array<string, mixed>  $fields  StudioDiscussionGenerationData's, by name
 */
function requestStudioDiscussion(User $admin, StudioPlan $plan, array $fields = []): StudioPlanDiscussionGeneration
{
    return app(RequestStudioDiscussionGenerationAction::class)->handle($admin, $plan, new StudioDiscussionGenerationData(...[
        'mode' => StudioDiscussionGenerationMode::FullDiscussion,
        'expectedLockVersion' => StudioPlan::query()->findOrFail($plan->id)->lock_version,
        ...$fields,
    ]));
}

/**
 * A discussion saved by hand that a part may be written again from:
 * comment `a` by the first Persona, with replies `a1` by the second and `a2`
 * by the first, then comment `b` by the second — so the request names them
 * existing_1 to existing_4, in that order.
 */
function savedStudioBranchFixture(User $admin, StudioPlan $plan, User $first, User $second): SavedStudioDiscussion
{
    return saveStudioDiscussion($admin, $plan, [
        discussionNode(['key' => 'a', 'personaUserId' => $first->id, 'body' => 'Lovely light.', 'offsetSeconds' => 60]),
        discussionNode(['key' => 'a1', 'parentKey' => 'a', 'personaUserId' => $second->id, 'body' => 'Agreed.', 'offsetSeconds' => 120]),
        discussionNode(['key' => 'a2', 'parentKey' => 'a', 'personaUserId' => $first->id, 'body' => 'Thank you.', 'sortOrder' => 1, 'offsetSeconds' => 180]),
        discussionNode(['key' => 'b', 'personaUserId' => $second->id, 'body' => 'Where is this?', 'sortOrder' => 1, 'offsetSeconds' => 90]),
    ]);
}

/** Runs the job of that generation, as a worker would. */
function runStudioDiscussionJob(StudioPlanDiscussionGeneration $generation): void
{
    app()->call([new GenerateStudioDiscussionJob($generation->id, $generation->attempt_id), 'handle']);
}

/** Takes the generation's proposal into the plan as an administrator who saw the plan just now would. */
function applyStudioDiscussion(User $admin, StudioPlan $plan, StudioPlanDiscussionGeneration $generation): SavedStudioDiscussion
{
    return app(ApplyStudioDiscussionGenerationAction::class)->handle($admin, $plan, $generation->id, StudioPlan::query()->findOrFail($plan->id)->lock_version);
}

/**
 * Whether a dispatch is the plan's editor asking for the thread it confirmed:
 * the Discussion editor's GENERATE_EVENT for this plan, with the word the
 * page kept for it on the server — never `true` or anything else the
 * browser could say (StudioPlanDiscussionEditor::confirmFor()).
 */
function threadAskedConfirmed(int $planId): Closure
{
    return fn (string $event, array $params): bool => ($params['planId'] ?? null) === $planId
        && is_string($params['confirmed'] ?? null)
        && $params['confirmed'] === StudioPlanDiscussionEditor::confirmationFor($planId);
}

/** The Discussion step's editor of this plan, as the plan's editor page draws it. */
function discussionEditor(StudioPlan $plan): Testable
{
    return Livewire::test(StudioPlanDiscussionEditor::class, ['planId' => $plan->id]);
}

/** The Discussion step's Comment votes editor of this plan, as the plan's editor page draws it. */
function discussionVotesEditor(StudioPlan $plan): Testable
{
    return Livewire::test(StudioPlanDiscussionVotesEditor::class, ['planId' => $plan->id]);
}

/** The Post step's Votes editor of this plan, as the plan's editor page draws it. */
function postVotesEditor(StudioPlan $plan): Testable
{
    return Livewire::test(StudioPlanPostVotesEditor::class, ['planId' => $plan->id]);
}

/** The Post step's Generate post and options card of this plan, as its editor draws it — about the media it shows, the plan's own unless another is named, and on the page named, if one is. */
function suggestionsCard(StudioPlan $plan, ?int $shownImageId = null, bool $afterMedia = false, ?Testable $on = null): Testable
{
    return Livewire::test(StudioPlanTextSuggestionsCard::class, ['planId' => $plan->id, 'imageAssetId' => $shownImageId ?? $plan->image_asset_id, 'afterMedia' => $afterMedia, 'pageKey' => $on?->get('pageKey') ?? '']);
}

/**
 * A Draft whose post's request has written its options, in the plan's
 * language: the plan, and the attempt that wrote them.
 *
 * @param  array<string, mixed>  $attributes
 * @return array{0: StudioPlan, 1: string}
 */
function postWrittenPlan(array $attributes = []): array
{
    $plan = studioPlanWithFinishedAnalysis($attributes);
    $attempt = (string) StudioPlanImageAnalysis::query()->where('studio_plan_id', $plan->id)->value('attempt_id');
    StudioPlanTextGeneration::factory()->forPlan($plan)->completed()->create(['attempt_id' => $attempt, 'language' => $plan->language]);

    return [$plan, $attempt];
}

/**
 * Whether a component's last request drew it again — sent its HTML to the
 * browser — rather than only its state: what another editor's write on the
 * Content Studio page costs every editor it changes nothing of.
 */
function drawnAgain(Testable $component): bool
{
    return array_key_exists('html', $component->effects);
}

/**
 * Writes a comment from the Discussion editor's dialog — a new one on the
 * post, or a reply to the saved comment given — as an administrator would.
 */
function commentFromDialog(Testable $editor, User $persona, string $body, ?int $replyTo = null, ?int $seconds = null): Testable
{
    $replyTo !== null ? $editor->call('openReply', $replyTo) : $editor->call('openNew');
    $editor->call('choosePersona', $persona->id)->set('dialogBody', $body);

    if ($seconds !== null) {
        $editor->set('dialogSeconds', $seconds);
    }

    return $editor->call('saveDialog');
}

/**
 * Every comment of the plan's discussion as stored, by id: its parent (null
 * for a comment on the post), Persona, text, place and time.
 *
 * @return array<int, array{0: int|null, 1: int, 2: string, 3: int, 4: int}>
 */
function storedStudioDiscussionNodes(StudioPlan $plan): array
{
    return DB::table('studio_plan_discussion_nodes')->where('studio_plan_id', $plan->id)->orderBy('id')->get()
        ->mapWithKeys(fn ($row): array => [(int) $row->id => [$row->parent_id === null ? null : (int) $row->parent_id, (int) $row->persona_user_id, (string) $row->body, (int) $row->sort_order, (int) $row->offset_seconds]])
        ->all();
}

/**
 * A completed Responses API body whose structured output is this answer.
 *
 * @param  array<string, mixed>  $answer
 * @param  array<string, mixed>  $overrides  top-level response keys replaced or added
 * @return array<string, mixed>
 */
function studioDiscussionBody(array $answer, array $overrides = []): array
{
    return openAiResponseBody(
        json_encode($answer, JSON_THROW_ON_ERROR),
        array_replace(['id' => 'resp_studio_discussion_test', 'model' => 'gpt-4.1-mini-2025-04-14'], $overrides),
    );
}

/**
 * A completed Responses API body whose structured output writes these texts,
 * by slot.
 *
 * @param  array<string, string>  $texts
 * @param  array<string, mixed>  $overrides  top-level response keys replaced or added
 * @return array<string, mixed>
 */
function studioThreadBody(array $texts, array $overrides = []): array
{
    return studioDiscussionBody(
        ['comments' => array_map(fn (string $slot, string $text): array => ['slot' => $slot, 'text' => $text], array_keys($texts), $texts)],
        $overrides,
    );
}

/** Words no two comments of a test thread open with, one after another. */
const STUDIO_THREAD_OPENINGS = [
    'Lovely', 'Gorgeous', 'Stunning', 'Beautiful', 'Wow', 'Damn', 'Perfect', 'Pretty', 'Cute', 'Hot',
    'Nice', 'Great', 'Amazing', 'Sweet', 'Fine', 'Brilliant', 'Superb', 'Charming', 'Divine', 'Radiant',
    'Elegant', 'Graceful', 'Dreamy', 'Sublime', 'Splendid', 'Magnificent', 'Fabulous', 'Marvellous', 'Glorious', 'Wonderful',
    'Delightful', 'Adorable', 'Breathtaking', 'Exquisite', 'Ravishing', 'Dazzling', 'Striking', 'Lush', 'Sultry', 'Fierce',
];

/**
 * A text for every slot a thread request asks for: each from the list, one
 * after another, as the slots come — `Lovely indeed`, `Gorgeous indeed` and so on when
 * none is given — so no two open with the same word.
 *
 * @param  list<string>  $texts
 */
function studioThreadResponder(array $texts = []): Closure
{
    return function (HttpClientRequest $request) use ($texts) {
        $data = studioRequestData($request);
        $written = [];

        foreach ($data['slots'] as $index => $slot) {
            $written[$slot['slot']] = $texts[$index] ?? STUDIO_THREAD_OPENINGS[$index % count(STUDIO_THREAD_OPENINGS)].' indeed';
        }

        return Http::response(studioThreadBody($written));
    };
}

/**
 * OpenAI as Content Studio's tests stand it in when a post is written again
 * in another language: the post's request answers with titles marked with
 * the language the plan has when the request is sent (`ru: Beach zoomies…`),
 * a thread's with a text for every slot.
 */
function answerInPlanLanguage(): void
{
    $thread = studioThreadResponder();

    Http::fake(['api.openai.com/*' => fn (HttpClientRequest $request) => isset(studioRequestData($request)['title_slots'])
        ? Http::response(studioImageDescriptionBody(titles: StudioPlanTextGenerationFactory::titles(StudioPlan::query()->value('language').': ')))
        : $thread($request)]);
}

/**
 * The data a thread request carried, decoded from its block.
 *
 * @return array<string, mixed>
 */
function studioRequestData(HttpClientRequest $request): array
{
    return json_decode(str_replace(["<data>\n", "\n</data>"], '', $request->data()['input'][0]['content'][0]['text']), true, 512, JSON_THROW_ON_ERROR);
}

/**
 * Kept samples in the library: comments unless the fields say otherwise.
 *
 * @param  list<array<string, mixed>>  $samples  each a sample's fields, its text under `text`
 * @return list<StudioSample>
 */
function keptStudioSamples(array $samples): array
{
    return array_map(function (array $fields): StudioSample {
        $text = (string) ($fields['text'] ?? 'Gorgeous smile');
        unset($fields['text']);

        return StudioSample::factory()->text($text)->create($fields);
    }, $samples);
}

// =============================================================================
// Content Studio sample library
// =============================================================================

/**
 * One sample as the model lists it for a piece: a comment in English with
 * these labels unless told otherwise, answering nothing.
 *
 * @param  array<string, mixed>  $fields  fields of the answer's entry replaced
 * @return array{kind: string, text: string, reply_to: int, language: string, intent: list<string>, about: list<string>, form: list<string>, tone: list<string>}
 */
function answeredSample(string $text, string $kind = 'comment', array $fields = []): array
{
    return array_replace([
        'kind' => $kind,
        'text' => $text,
        'reply_to' => -1,
        'language' => 'en',
        'intent' => ['compliment'],
        'about' => ['smile'],
        'form' => ['sentence'],
        'tone' => ['tender'],
    ], $fields);
}

/**
 * A completed Responses API body whose structured output lists these samples.
 *
 * @param  list<array<string, mixed>>  $samples
 * @param  array<string, mixed>  $overrides  top-level response keys replaced or added
 * @return array<string, mixed>
 */
function studioSamplesBody(array $samples, array $overrides = []): array
{
    return openAiResponseBody(
        json_encode(['samples' => $samples], JSON_THROW_ON_ERROR),
        array_replace(['id' => 'resp_studio_samples_test', 'model' => 'gpt-4.1-mini-2025-04-14'], $overrides),
    );
}

/**
 * A file given to the sample library by an administrator, as the page gives
 * it: read by its name and bytes, then queued — on the faked local disk, its
 * jobs on whatever queue the test runs.
 */
function requestStudioSampleImport(User $admin, string $name, string $bytes): StudioSampleImport
{
    $file = StudioSampleFile::named($name, $bytes);

    if (! $file instanceof StudioSampleFile) {
        throw new RuntimeException("The file was refused: {$file->value}.");
    }

    return app(RequestStudioSampleImportAction::class)->handle($admin, $file);
}

/** Runs the job of one part of an import — a piece, or a half of one (`3.1`) — as a worker would. */
function runStudioSampleImportPieceJob(StudioSampleImport $import, string $part = '0'): void
{
    app()->call([new ReadStudioSampleImportPieceJob($import->id, $import->attempt_id, $part), 'handle']);
}

// =============================================================================
// Content Studio approval
// =============================================================================

/**
 * A Draft ready to publish, as the approval preflight asks: an Active Persona
 * as its author, a title, and a Ready post image no post uses, published at
 * once — unless the attributes say otherwise.
 *
 * @param  array<string, mixed>  $attributes
 */
function approvableStudioPlan(array $attributes = []): StudioPlan
{
    return StudioPlan::factory()
        ->authoredBy(User::factory()->persona()->create())
        ->withImage()
        ->create(['title' => 'A quiet harbour at dawn', ...$attributes]);
}

/** Approves the plan as an administrator who saw it just now would. */
function approveStudioPlan(User $admin, StudioPlan $plan): StudioPlan
{
    return app(ApproveStudioPlanAction::class)->handle($admin, $plan, StudioPlan::query()->findOrFail($plan->id)->lock_version);
}

/**
 * One comment of a discussion as an editor hands it in, its fields named as
 * StudioDiscussionNodeData's.
 *
 * @param  array<string, mixed>  $fields
 */
function discussionNode(array $fields = []): StudioDiscussionNodeData
{
    return new StudioDiscussionNodeData(...$fields);
}

/**
 * Saves a plan's whole discussion as an administrator who saw the plan just
 * now would.
 *
 * @param  list<StudioDiscussionNodeData>  $nodes
 */
function saveStudioDiscussion(User $admin, StudioPlan $plan, array $nodes): SavedStudioDiscussion
{
    return app(SaveStudioDiscussionTreeAction::class)->handle($admin, $plan, new StudioDiscussionData($nodes), StudioPlan::query()->findOrFail($plan->id)->lock_version);
}

/** A new date for the plan's post, saved as the editor saves it, the rest of the draft as it is. */
function moveStudioPost(User $admin, StudioPlan $plan, StudioPlanPublicationMode $mode, ?string $publishAt): void
{
    $fresh = StudioPlan::query()->findOrFail($plan->id);

    app(UpdateStudioPlanAction::class)->handle($admin, $plan, new StudioPlanData(
        authorUserId: $fresh->author_user_id,
        title: $fresh->title,
        publicationMode: $mode,
        publishAt: $publishAt !== null ? CarbonImmutable::parse($publishAt) : null,
    ), $fresh->lock_version);
}

/**
 * Another administrator's save of the plan's discussion, from the version
 * the plan has now: every comment kept with its id, this one's text changed.
 */
function rewordStudioComment(User $admin, StudioPlan $plan, int $nodeId, string $body): SavedStudioDiscussion
{
    return saveStudioDiscussion($admin, $plan, array_map(
        fn (StudioDiscussionNodeData $node): StudioDiscussionNodeData => $node->id !== $nodeId ? $node : $node->saying($body),
        StudioDiscussionData::of(StudioPlan::query()->findOrFail($plan->id))->nodes,
    ));
}

/**
 * A save of a Draft's discussion or votes refused, and why: the plan or the
 * administrator (CannotManageStudioPlanException) or the fields
 * (ValidationException). A save that goes through fails the test.
 */
function studioRefusal(Closure $save): Throwable
{
    try {
        $save();
    } catch (CannotManageStudioPlanException|ValidationException $refusal) {
        return $refusal;
    }

    throw new RuntimeException('The save was not refused.');
}

/**
 * One prepared vote as an editor hands it in, its fields named as
 * StudioVoteData's.
 *
 * @param  array<string, mixed>  $fields
 */
function studioVote(array $fields = []): StudioVoteData
{
    return new StudioVoteData(...$fields);
}

/**
 * Saves every vote a plan prepares as an administrator who saw the plan just
 * now would.
 *
 * @param  list<StudioVoteData>  $votes
 */
function saveStudioVotes(User $admin, StudioPlan $plan, array $votes): SavedStudioVotes
{
    return app(SaveStudioVotesAction::class)->handle($admin, $plan, new StudioVotesData($votes), StudioPlan::query()->findOrFail($plan->id)->lock_version);
}

/**
 * An active rating question with active options of its own, two unless said,
 * listed in the order they are shown: the factory's random sort order would
 * put them any way round on a page that lists them.
 *
 * @return array{0: RatingGroup, 1: list<RatingOption>}
 */
function votableRatingQuestion(int $options = 2): array
{
    $group = RatingGroup::factory()->create();

    return [$group, RatingOption::factory()->count($options)->sequence(fn (Sequence $sequence): array => ['sort_order' => $sequence->index])->create(['rating_group_id' => $group->id])->sortBy('id')->values()->all()];
}

/**
 * Every post's answers as the cards read them (post_rating_totals),
 * "post id:question id:option id" => answers, in key order: what
 * countedRatingVotes() gives while the totals are exact.
 *
 * @return array<string, int>
 */
function storedRatingTotals(): array
{
    $totals = PostRatingTotal::query()->get()
        ->mapWithKeys(fn (PostRatingTotal $total): array => ["{$total->post_id}:{$total->rating_group_id}:{$total->rating_option_id}" => $total->votes])
        ->all();
    ksort($totals);

    return $totals;
}

/**
 * Every post's answers counted from the votes themselves, keyed and ordered
 * as storedRatingTotals().
 *
 * @return array<string, int>
 */
function countedRatingVotes(): array
{
    $counted = RatingVote::query()->get()
        ->countBy(fn (RatingVote $vote): string => "{$vote->post_id}:{$vote->rating_group_id}:{$vote->rating_option_id}")
        ->all();
    ksort($counted);

    return $counted;
}

// =============================================================================
// Content Studio comments for a published post
// =============================================================================

/**
 * A post a member published at this moment, with its media — a post Content
 * Studio did not publish — in English unless told otherwise.
 *
 * @param  array<string, mixed>  $attributes
 */
function memberPublishedPost(string $publishedAt = '2026-12-01 00:00:00', array $attributes = []): Post
{
    return Post::factory()->published()->withImage()->create([
        'title' => 'Sunday at the lake',
        'language' => 'en',
        'published_at' => $publishedAt,
        'created_at' => $publishedAt,
        'updated_at' => $publishedAt,
        ...$attributes,
    ])->fresh();
}

/**
 * A comment already under the post, written at that moment — by a member
 * made for it unless another writer is given — or a reply to one.
 */
function postedComment(Post $post, string $at, ?User $by = null, ?Comment $answering = null, string $body = 'Lovely light on the water.'): Comment
{
    return Comment::factory()->create([
        'post_id' => $post->id,
        'user_id' => ($by ?? User::factory()->create())->id,
        'parent_id' => $answering?->id,
        'body' => $body,
        'created_at' => $at,
        'updated_at' => $at,
    ])->fresh();
}

/**
 * A runaway thread under the post: as many comments as the screens draw
 * (StudioBoostThread::MOST_SHOWN), all by one Persona, one a minute from that
 * moment on — so every comment written before it is past the latest drawn.
 */
function runawayThread(Post $post, string $from = '2026-12-01 01:00:00'): void
{
    $writer = User::factory()->persona()->create();

    Comment::query()->insert(array_map(fn (int $minute): array => [
        'post_id' => $post->id,
        'user_id' => $writer->id,
        'body' => 'Comment '.$minute,
        'status' => CommentStatus::Visible->value,
        'created_at' => CarbonImmutable::parse($from)->addMinutes($minute),
        'updated_at' => CarbonImmutable::parse($from)->addMinutes($minute),
    ], range(1, StudioBoostThread::MOST_SHOWN)));
}

/**
 * The Draft of comments for this post (a boost), the analysis of its media
 * finished unless told otherwise.
 *
 * @param  array<string, mixed>  $attributes
 */
function studioBoostOf(Post $post, array $attributes = [], bool $analysed = true): StudioPlan
{
    $plan = StudioPlan::factory()->boosting($post)->create($attributes);

    if ($analysed) {
        StudioPlanImageAnalysis::factory()->forPlan($plan)->completed()->create();
    }

    return $plan->fresh();
}

/**
 * A boost of this post approved with these votes, as an editor hands them
 * in, waiting to be cast — starting ten minutes after the post was
 * published, as the boosts the tests prepare beside it do.
 *
 * @param  list<array<string, mixed>>  $votes
 */
function approvedBoostOf(User $admin, Post $post, array $votes): StudioPlan
{
    $boost = studioBoostOf($post, ['publication_mode' => StudioPlanPublicationMode::AtDate, 'publish_at' => CarbonImmutable::parse($post->published_at)->addMinutes(10)]);
    saveStudioVotes($admin, $boost, array_map(studioVote(...), $votes));

    return approveStudioPlan($admin, $boost);
}

// =============================================================================
// Content Studio execution
// =============================================================================

/**
 * Switches Content Studio's executor on or off, as the project's flag is
 * stored — the switch StudioExecutionSwitch reads afresh every time.
 */
function switchStudioExecution(bool $on): void
{
    DB::transaction(function () use ($on): void {
        $row = app(ProjectSettingsManager::class)->lockedRow();
        $row->forceFill(['feature_flags' => [...($row->feature_flags ?? []), StudioExecutionSwitch::FLAG => $on]])->save();
    });

    app(ProjectSettingsManager::class)->flush();
}

/**
 * The one action approving a complete plan writes — its CreatePost, Pending —
 * approved by an administrator made for it, unless one is given.
 *
 * @param  array<string, mixed>  $planAttributes
 */
function approvedStudioAction(array $planAttributes = [], ?User $admin = null): StudioAction
{
    $plan = approvableStudioPlan($planAttributes);
    approveStudioPlan($admin ?? User::factory()->admin()->create(), $plan);

    return StudioAction::query()->where('studio_plan_id', $plan->id)->sole();
}

/**
 * A complete Draft with a discussion of its own, saved as the editor saves
 * one: comment `c1` with replies `c2` and `c3`, comment `c4` with reply `c5`,
 * and comment `c6`, at 5, 12, 15, 20, 25 and 30 minutes after the post — the
 * comments by the first Persona and the replies by the second, both made for
 * it unless given.
 *
 * @param  array<string, mixed>  $attributes
 * @return array{0: StudioPlan, 1: SavedStudioDiscussion}
 */
function approvableStudioPlanWithDiscussion(array $attributes = [], ?User $commenter = null, ?User $replier = null): array
{
    $plan = approvableStudioPlan($attributes);
    $commenter ??= User::factory()->persona()->create();
    $replier ??= User::factory()->persona()->create();

    $saved = saveStudioDiscussion(User::factory()->admin()->create(), $plan, [
        discussionNode(['key' => 'c1', 'personaUserId' => $commenter->id, 'body' => 'Lovely light on the water.', 'offsetSeconds' => 300]),
        discussionNode(['key' => 'c2', 'parentKey' => 'c1', 'personaUserId' => $replier->id, 'body' => 'Agreed, the mist helps.', 'offsetSeconds' => 720]),
        discussionNode(['key' => 'c3', 'parentKey' => 'c1', 'personaUserId' => $replier->id, 'body' => 'And the boats.', 'sortOrder' => 1, 'offsetSeconds' => 900]),
        discussionNode(['key' => 'c4', 'personaUserId' => $commenter->id, 'body' => 'Where is this?', 'sortOrder' => 1, 'offsetSeconds' => 1200]),
        discussionNode(['key' => 'c5', 'parentKey' => 'c4', 'personaUserId' => $replier->id, 'body' => 'Brittany, I think.', 'offsetSeconds' => 1500]),
        discussionNode(['key' => 'c6', 'personaUserId' => $commenter->id, 'body' => 'Saving this one.', 'sortOrder' => 2, 'offsetSeconds' => 1800]),
    ]);

    return [$plan->fresh(), $saved];
}

/**
 * A plan's actions by what they publish: `post`, and each comment by its key
 * in the discussion saved for it.
 *
 * @return array<string, StudioAction>
 */
function studioActionsByNode(StudioPlan $plan, SavedStudioDiscussion $saved): array
{
    $keys = array_flip($saved->ids);
    $actions = [];

    foreach (StudioAction::query()->where('studio_plan_id', $plan->id)->orderBy('id')->get() as $action) {
        // The votes are studioVoteActions()'.
        if (in_array($action->type, [StudioActionType::CreatePost, StudioActionType::CreateComment, StudioActionType::CreateReply], true)) {
            $actions[$action->type === StudioActionType::CreatePost ? 'post' : $keys[$action->payload['discussion_node_id']]] = $action;
        }
    }

    return $actions;
}

/**
 * A complete Draft with its discussion (approvableStudioPlanWithDiscussion())
 * and votes of every kind prepared on it, saved as the editors save them, by
 * their keys: `postUp` and `postDown` on the post, one and two minutes after
 * it; `ratingUp` and `ratingDown`, each choosing an option of the rating
 * question made for it — the first and the second — one and three minutes
 * after the post; `c1Up` on comment c1 and `c2Down` on reply c2, ten and
 * fifteen minutes after the post. Persona `up` casts the up votes and chooses
 * the first option, Persona `down` the rest; both are made for it unless
 * given, and neither writes a comment.
 *
 * @param  array<string, mixed>  $attributes
 * @return array{plan: StudioPlan, saved: SavedStudioDiscussion, votes: array<string, int>, voters: array{up: User, down: User}, group: RatingGroup, options: list<RatingOption>}
 */
function approvableStudioPlanWithVotes(array $attributes = [], ?User $up = null, ?User $down = null): array
{
    [$plan, $saved] = approvableStudioPlanWithDiscussion($attributes);
    $up ??= User::factory()->persona()->create();
    $down ??= User::factory()->persona()->create();
    [$group, $options] = votableRatingQuestion();

    $votes = saveStudioVotes(User::factory()->admin()->create(), $plan, [
        studioVote(['key' => 'postUp', 'type' => 'vote_post', 'personaUserId' => $up->id, 'voteType' => 'up', 'offsetSeconds' => 60]),
        studioVote(['key' => 'postDown', 'type' => 'vote_post', 'personaUserId' => $down->id, 'voteType' => 'down', 'offsetSeconds' => 120]),
        studioVote(['key' => 'ratingUp', 'type' => 'vote_rating', 'personaUserId' => $up->id, 'ratingOptionId' => $options[0]->id, 'offsetSeconds' => 60, 'sortOrder' => 1]),
        studioVote(['key' => 'ratingDown', 'type' => 'vote_rating', 'personaUserId' => $down->id, 'ratingOptionId' => $options[1]->id, 'offsetSeconds' => 180]),
        studioVote(['key' => 'c1Up', 'type' => 'vote_comment', 'personaUserId' => $up->id, 'voteType' => 'up', 'discussionNodeId' => $saved->ids['c1'], 'offsetSeconds' => 600]),
        studioVote(['key' => 'c2Down', 'type' => 'vote_comment', 'personaUserId' => $down->id, 'voteType' => 'down', 'discussionNodeId' => $saved->ids['c2'], 'offsetSeconds' => 900]),
    ]);

    return ['plan' => $plan->fresh(), 'saved' => $saved, 'votes' => $votes->ids, 'voters' => ['up' => $up, 'down' => $down], 'group' => $group, 'options' => $options];
}

/**
 * A plan's vote actions by the key their prepared vote was saved under
 * (approvableStudioPlanWithVotes()), found by the prepared vote's id their
 * payload keeps.
 *
 * @param  array<string, int>  $votes  the prepared votes' ids by key
 * @return array<string, StudioAction>
 */
function studioVoteActions(StudioPlan $plan, array $votes): array
{
    $keys = array_flip($votes);
    $actions = [];

    foreach (StudioAction::query()->where('studio_plan_id', $plan->id)->whereIn('type', [StudioActionType::VotePost, StudioActionType::VoteComment, StudioActionType::VoteRating])->orderBy('id')->get() as $action) {
        $actions[$keys[$action->payload['studio_plan_vote_id']]] = $action;
    }

    return $actions;
}

/**
 * One round of the dispatcher, and a worker running every job it sent, in
 * order — none when it sent nothing.
 *
 * @return int how many jobs it sent, for the first time or again
 */
function runStudioRound(): int
{
    $round = dispatchDueStudioActions();
    $sent = $round['sent'] + $round['resent'];

    if ($sent === 0) {
        return 0;
    }

    foreach (StudioAction::query()->where('status', StudioActionStatus::Dispatched)->orderBy('id')->pluck('id') as $id) {
        runStudioActionJob((int) $id);
    }

    return $sent;
}

/**
 * One run of `studio:dispatch-due`.
 *
 * @return array{enabled: bool, sent: int, resent: int, exhausted: int}
 */
function dispatchDueStudioActions(): array
{
    return app(DispatchDueStudioActionsAction::class)->handle();
}

/** Runs the job of that action, as a worker would. */
function runStudioActionJob(int $actionId): void
{
    app()->call([new ExecuteStudioActionJob($actionId), 'handle']);
}

/**
 * The jobs of this class the database queue holds — what a test reads where
 * Queue::fake() would not do: the fake records a job the moment it is
 * dispatched, while a job dispatched after the commit reaches the database
 * queue only once the transaction commits, and never when it is rolled back.
 *
 * @param  class-string  $class
 * @return list<object> the jobs, unserialized from their payloads
 */
function queuedJobs(string $class): array
{
    return DB::table('jobs')->orderBy('id')->pluck('payload')
        ->map(fn (string $payload): array => json_decode($payload, true, flags: JSON_THROW_ON_ERROR))
        ->filter(fn (array $payload): bool => $payload['displayName'] === $class)
        ->map(fn (array $payload): object => unserialize($payload['data']['command']))
        ->values()
        ->all();
}

/**
 * The class of every job pushed from now on, recorded as it reaches the
 * queue: unlike the database queue's table, the record is not taken back with
 * a transaction, as a Redis push is not — so a job a rolled-back transaction
 * still pushed is caught.
 *
 * @return ArrayObject<int, string>
 */
function recordQueuedJobClasses(): ArrayObject
{
    $queued = new ArrayObject;

    Event::listen(JobQueued::class, function (JobQueued $event) use ($queued): void {
        $queued[] = is_object($event->job) ? $event->job::class : (string) $event->job;
    });

    return $queued;
}

/**
 * A published post whose picture players can be shown — stored, ready, with
 * its feed-sized web variant — and these site votes.
 */
function gamePost(int $upvotes, int $downvotes): Post
{
    $post = Post::factory()->published()->withImage()->create(['upvotes_count' => $upvotes, 'downvotes_count' => $downvotes]);
    MediaVariant::factory()->named(MediaVariantName::PostFeed640)->create(['media_asset_id' => $post->image_asset_id]);
    MediaVariant::factory()->named(MediaVariantName::PostFeed1280)->create(['media_asset_id' => $post->image_asset_id]);

    return $post->fresh();
}

/**
 * What the demo seeders that play on the demo game find before them, made
 * small: the project settings, the demo administrator, ten published posts
 * with votes enough for the game's rounds, the large dataset's members (by
 * their fill addresses), the demo game itself, TrafficDemoSeeder's PopAds
 * source and visits recorded.
 */
function demoGameWithMembers(int $members = 200): User
{
    ProjectSettings::factory()->create();
    $admin = User::factory()->admin()->create(['email' => 'admin@rateguru.test']);

    foreach ([[900, 100], [850, 150], [800, 200], [750, 250], [700, 300], [400, 600], [350, 650], [300, 700], [250, 750], [200, 800]] as [$up, $down]) {
        gamePost($up, $down);
    }

    for ($n = 1; $n <= $members; $n++) {
        User::factory()->create(['email' => "fill{$n}@demo.test"]);
    }

    test()->seed(GamesDemoSeeder::class);
    TrafficSource::factory()->create(['name' => 'PopAds main', 'link_key' => 'pop', 'preset_key' => 'popads', 'created_by_user_id' => $admin->id]);
    (new TrafficSetting)->forceFill(['id' => 1, 'capture_enabled' => true, 'postbacks_enabled' => false])->save();

    return $admin;
}

/** A sign-up as a person sends it: the stamp the page drew, some seconds ago. */
function screenedSignUp(array $overrides = [], string $page = '/register'): array
{
    $html = test()->get($page)->assertOk()->getContent();

    preg_match('/name="'.RegistrationFormStamp::FIELD.'"\s+value="([^"]+)"/', $html, $stamp);
    test()->travel(10)->seconds();

    return array_merge([
        'name' => 'New Member',
        'email' => 'new@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'age_terms' => '1',
        RegistrationFormStamp::FIELD => $stamp[1] ?? null,
        ScreenRegistrationAction::HONEYPOT_FIELD => '',
    ], $overrides);
}

/** Every cloud store the test connects, kept in one S3InMemory instead of over the network; Cloudflare's cache forgets whatever it is asked to. */
function cloudServiceInMemory(): S3InMemory
{
    Http::fake(['api.cloudflare.com/*' => Http::response(['success' => true])]);
    $cloud = new S3InMemory;
    app()->instance(MediaStoreDisks::class, new class(app(FilesystemManager::class), $cloud) extends MediaStoreDisks
    {
        public function __construct(FilesystemManager $filesystem, private readonly S3InMemory $cloud)
        {
            parent::__construct($filesystem);
        }

        public function open(MediaStore $store, MediaVisibility $visibility, array $options = []): FilesystemAdapter
        {
            return parent::open($store, $visibility, [...$options, 'http_handler' => $this->cloud]);
        }
    });

    return $cloud;
}

/** A Cloudflare R2 connection as an administrator types it. */
function r2Draft(string ...$changes): MediaStoreDraft
{
    return new MediaStoreDraft(...['endpoint' => S3InMemory::R2_ENDPOINT, 'publicBucket' => 'rg-media', 'privateBucket' => 'rg-private', 'publicKey' => 'key-id', 'privateKey' => 'key-id', 'publicSecret' => 'the-secret', 'privateSecret' => 'the-secret', 'cdnZone' => str_repeat('0a', 16), 'cdnToken' => 'cache-token', ...$changes]);
}

/** Connects it, asked without a key and refusing, as a closed bucket does. */
function connectR2(User $admin): MediaStore
{
    return app(SaveMediaStoreAction::class)->handle($admin, MediaStoreProvider::CloudflareR2, r2Draft(), 0);
}

/** The site keeps its media there from now on, as the next request finds it. */
function keepMediaAt(?MediaStoreProvider $provider): void
{
    app(ProjectSettingsManager::class)->lockedRow()->forceFill(['media_store' => $provider?->value, 'media_url' => 'https://media.example.com'])->save();
    app(ProjectSettingsManager::class)->flush();
}

/** A picture an upload stored, with its row. */
function uploadedPicture(User $owner): MediaAsset
{
    $stored = app(ImageUploadStorer::class)->store(UploadedFile::fake()->image('cat.jpg', 900, 700), MediaStoreRequest::forPostImage($owner->id));

    return app(MediaAssetCreator::class)->create($stored, MediaKind::PostImage, $owner);
}

/**
 * What the contact page's form posts, filled in as a person would, ten seconds
 * after it was drawn.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function contactMessage(array $overrides = []): array
{
    preg_match('/name="'.RegistrationFormStamp::FIELD.'"\s+value="([^"]+)"/', test()->get(route('pages.contact'))->assertOk()->getContent(), $stamp);
    test()->travel(10)->seconds();

    return [
        'name' => 'Jane Visitor',
        'email' => 'jane@example.test',
        'subject' => 'A question',
        'message' => 'Is there anybody to answer it?',
        RegistrationFormStamp::FIELD => $stamp[1] ?? null,
        ScreenRegistrationAction::HONEYPOT_FIELD => '',
        ...$overrides,
    ];
}

/** A page as the repository ships it now, before it named the contact form's bot check. */
function pageBeforeContactFormBotCheck(string $page): string
{
    return str_replace([' and on the contact form', ' and the contact form'], '', (string) config("static-pages.defaults.{$page}.en.content"));
}

/** The security channel, swapped for a handler the test can read. */
function fakeSecurityLog(): TestHandler
{
    config(['logging.channels.security' => ['driver' => 'monolog', 'handler' => TestHandler::class]]);

    return Log::channel('security')->getLogger()->getHandlers()[0];
}

/**
 * Every value in the call arguments a failure carries, through its previous
 * exceptions, as the error tracker is sent them. The test client's own calls
 * are left out: they hold the form it was asked to send.
 *
 * @return list<mixed>
 */
function reportedCallArguments(Closure $failing): array
{
    $ignored = ini_set('zend.exception_ignore_args', '0');
    $failure = null;

    try {
        $failing();
    } catch (Throwable $caught) {
        $failure = $caught;
    } finally {
        ini_set('zend.exception_ignore_args', (string) $ignored);
    }

    if ($failure === null) {
        test()->fail('The call was expected to fail.');
    }

    $arguments = [];

    for ($current = $failure; $current !== null; $current = $current->getPrevious()) {
        $application = array_filter(
            $current->getTrace(),
            fn (array $frame): bool => ($frame['class'] ?? null) !== Illuminate\Foundation\Testing\TestCase::class,
        );
        $arguments[] = array_column($application, 'args');
    }

    $values = [];
    array_walk_recursive($arguments, function (mixed $value) use (&$values): void {
        $values[] = $value;
    });

    return $values;
}

/**
 * An anonymous visitor's game of this many rounds, each answered with the
 * first picture, played as far as its Full Result step — in the browser the
 * cookie token names.
 */
function playToResult(string $slug, int $rounds = 1, string $browser = 'ssssssssssssssssssssssssssssssssssssssss'): Testable
{
    $play = Livewire::withCookie((string) config('games.visitor_cookie.name'), $browser)
        ->test(PlayGame::class, ['slug' => $slug])
        ->call('init')->call('continue');

    for ($round = 0; $round < $rounds; $round++) {
        $play->call('choose', 0)->call('next');
    }

    return $play->assertSee('data-testid="game-step-full_result"', false);
}

/**
 * A Draft game whose content set and flow can be published as they are:
 * `$rounds` crowd rounds of published posts the crowd plainly decided (90 %
 * against 60 % of 1 000 votes, option A the pick), the suggested result
 * profiles for them, and the Result First flow — Landing, Game, Full Result.
 *
 * @return array{admin: User, game: Game, set: GameContentSet, flow: GameFlow}
 */
function publishableGameDraft(int $rounds = 3, ?User $admin = null): array
{
    $admin ??= User::factory()->admin()->create();
    $game = Game::factory()->create(['created_by_user_id' => $admin->id, 'updated_by_user_id' => $admin->id]);
    $set = GameContentSet::factory()->create(['game_id' => $game->id]);

    for ($position = 0; $position < $rounds; $position++) {
        $round = GameRound::factory()->create(['content_set_id' => $set->id, 'position' => $position, 'internal_name' => 'Round '.($position + 1)]);
        GameRoundOption::factory()->create(['round_id' => $round->id, 'position' => 0, 'post_id' => gamePost(900, 100)->id]);
        GameRoundOption::factory()->create(['round_id' => $round->id, 'position' => 1, 'post_id' => gamePost(600, 400)->id]);
    }

    $names = ResultProfileCoverage::suggestedNames($rounds);

    foreach (ResultProfileCoverage::suggestedRanges($rounds) as $index => $range) {
        $suggested = ResultProfileCoverage::SUGGESTED[$names[$index]];
        GameResultProfile::factory()->create([
            'content_set_id' => $set->id,
            'position' => $index,
            'key' => Str::slug($suggested['name']),
            'name' => $suggested['name'],
            'description' => $suggested['description'],
            'icon' => $suggested['icon'],
            'min_matches' => $range['min'],
            'max_matches' => $range['max'],
        ]);
    }

    $flow = GameFlow::factory()->create(['game_id' => $game->id]);

    foreach ([GameFlowStepType::Landing, GameFlowStepType::Game, GameFlowStepType::FullResult] as $position => $type) {
        GameFlowStep::factory()->type($type)->create(['flow_id' => $flow->id, 'position' => $position]);
    }

    return ['admin' => $admin, 'game' => $game->fresh(), 'set' => $set->fresh(), 'flow' => $flow->fresh()];
}

/** A copy of the main set — two rounds the crowd decided for A — answered by a Persona: A in as many rounds as it should match. */
function duelSetAnsweredBy(array $draft, string $name, User $persona, int $matches): GameContentSet
{
    $set = app(CreateContentSetAction::class)->handle($draft['admin'], $draft['game'], $name, $draft['set']->id)->fresh();

    foreach ($set->rounds as $index => $round) {
        GameRoundPersonaPick::factory()->create(['round_id' => $round->id, 'persona_user_id' => $persona->id, 'option_position' => $index < $matches ? 0 : 1]);
    }

    return $set;
}

/** A Duel step right after the draft's Full Result, with this ladder (`persona:set` pairs) and these rematch sets. */
function addDuelStep(array $draft, string $rungs, string $rematchSets = ''): GameFlowStep
{
    return GameFlowStep::factory()->create([
        'flow_id' => $draft['flow']->id,
        'position' => 3,
        'type' => GameFlowStepType::Duel,
        'settings' => [...GameFlowStepType::Duel->defaultSettings(), 'rungs' => $rungs, 'rematch_sets' => $rematchSets],
    ]);
}

/**
 * A version of the draft frozen with its Duel — as Publish freezes one, the
 * players' screens aside — its sets' uses recorded with it.
 *
 * @param  array{admin: User, game: Game, set: GameContentSet, flow: GameFlow}  $draft
 */
function frozenDuelVersion(array $draft, int $number = 1): GameVersion
{
    $flow = app(GameDraftQuery::class)->flow($draft['game']->id, $draft['flow']->id);
    $duelSets = array_map(fn (GameContentSet $set): ContentSetReport => ContentSetReport::of($set), app(GameDraftQuery::class)->duelSets($draft['game']->id, $flow));
    $snapshot = VersionSnapshotBuilder::build($draft['game'], ContentSetReport::of($draft['set']->fresh()->load(GameDraftQuery::FROZEN_SET_RELATIONS)), $flow, $duelSets);
    $version = GameVersion::factory()->create([
        'game_id' => $draft['game']->id,
        'number' => $number,
        'status' => GameVersionStatus::Active,
        'content_set_id' => $draft['set']->id,
        'flow_id' => $flow->id,
        'snapshot' => $snapshot->toArray(),
        'snapshot_schema' => GameVersionSnapshot::SCHEMA,
        'published_at' => now(),
    ]);
    $draft['game']->forceFill(['last_version_number' => $number])->save();
    foreach (PublishGameVersionAction::setUses((int) $draft['set']->id, $snapshot) as $use) {
        GameVersionContentSet::query()->create(['version_id' => $version->id, ...$use]);
    }

    return $version;
}

/**
 * A live game whose one version has the draft's Duel, frozen as Publish
 * freezes it, given every visitor of both audiences, the game live and games
 * allowed in Project settings.
 *
 * @param  array{admin: User, game: Game, set: GameContentSet, flow: GameFlow}  $draft
 */
function liveDuelGame(array $draft): GameVersion
{
    return playableVersion($draft, frozenDuelVersion($draft));
}

/** A Duel step with these texts, by key: English, and the translations by language. */
function duelStepHolding(array $texts, array $translations): GameFlowStep
{
    return GameFlowStep::factory()->create([
        'flow_id' => GameFlow::factory(),
        'position' => 0,
        'type' => GameFlowStepType::Duel,
        'settings' => GameFlowStepType::Duel->defaultSettings(),
        'texts' => $texts,
        'texts_translations' => $translations,
    ]);
}

/** A version of a draft whose flow ends in a Duel step with these texts, frozen as Publish freezes it. */
function versionFrozenWithDuelTexts(array $texts, array $translations): GameVersion
{
    $draft = publishableGameDraft(2);
    addDuelStep($draft, '')->forceFill(['texts' => $texts, 'texts_translations' => $translations])->save();

    return frozenDuelVersion($draft);
}

/** The texts of the Duel step a version froze, by key, each by language. */
function frozenDuelTexts(GameVersion $version): array
{
    return collect($version->fresh()->snapshot['flow']['steps'])->firstWhere('type', GameFlowStepType::Duel->value)['texts'];
}

/** Every row a migration that rewords the site's texts in the database may write, as stored. */
function rowsTheRewordingReads(): array
{
    return collect(['push_messages', 'game_flows', 'game_flow_steps', 'game_versions', 'project_translation_sources'])
        ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all()])
        ->all();
}

/** The version's Duel step, its settings changed as given. */
function changeDuelSettings(GameVersion $version, array $settings): void
{
    $snapshot = $version->read()->toArray();

    foreach ($snapshot['flow']['steps'] as $index => $step) {
        if ($step['type'] === 'duel') {
            $snapshot['flow']['steps'][$index] = [...$step, ...$settings];
        }
    }

    GameVersion::query()->whereKey($version->id)->toBase()->update(['snapshot' => json_encode($snapshot)]);
}

/**
 * A live game visitors can play: the draft published as its first version,
 * given every visitor of both audiences, the game live and games allowed in
 * Project settings.
 *
 * @param  array{admin: User, game: Game, set: GameContentSet, flow: GameFlow}  $draft
 */
function liveGame(array $draft): GameVersion
{
    return playableVersion($draft, app(PublishGameVersionAction::class)->handle($draft['admin'], $draft['game'], $draft['set']->id, $draft['flow']->id));
}

/**
 * The draft's game live with this version given every visitor of both
 * audiences, and games allowed in Project settings.
 *
 * @param  array{admin: User, game: Game, set: GameContentSet, flow: GameFlow}  $draft
 */
function playableVersion(array $draft, GameVersion $version): GameVersion
{
    foreach (GameAudience::cases() as $audience) {
        app(ApplyGameTrafficAction::class)->handle($draft['admin'], $draft['game'], $audience, [$version->id => 100]);
    }

    app(ChangeGameStatusAction::class)->handle($draft['admin'], $draft['game']->fresh(), GameStatus::Live);
    allowGames();

    return $version;
}

/**
 * Makes each round of the draft's flow wait for its Next button, so a browser
 * test's click never races the round's timer.
 *
 * @param  array{admin: User, game: Game, set: GameContentSet, flow: GameFlow}  $draft
 */
function buttonPacedGame(array $draft): void
{
    GameFlowStep::query()->where('flow_id', $draft['flow']->id)->where('type', GameFlowStepType::Game->value)->get()
        ->each(fn (GameFlowStep $step) => $step->forceFill(['settings' => [...$step->settings, 'advance' => 'button']])->save());
}

/**
 * A game's page open in the browser at this width, once Livewire has it —
 * asked for in this language by the browser (Accept-Language) when one is
 * given.
 */
function visitGame(string $slug, int $width = 1440, ?string $locale = null): mixed
{
    $pending = visit('/games/'.$slug);

    if ($locale !== null) {
        $pending = $pending->withLocale($locale);
    }

    $page = $pending->resize($width, 900);

    waitForScript($page, "!! window.Livewire && window.Livewire.all().length > 0 && !! document.querySelector('[data-testid=\"game-page\"]')", true, 10.0);

    return $page;
}

/** Picks an option and waits for the reveal's Next button. */
function pickInGame(mixed $page, int $position): void
{
    $page->click('[data-testid="game-option-'.$position.'"]');
    waitForScript($page, "!! document.querySelector('[data-testid=\"game-next\"]')", true, 10.0);
}

/** Presses the reveal's Next button and waits until the expression holds. */
function nextInGame(mixed $page, string $until): void
{
    $page->click('[data-testid="game-next"]');
    waitForScript($page, $until, true, 10.0);
}

/**
 * A split of a game's anonymous visitors for a source or one of its
 * campaigns, applied as the Traffic tab applies it (version id => share):
 * its open period.
 *
 * @param  array{admin: User, game: Game}  $draft
 * @param  array<int, int>  $shares
 */
function gameSplit(array $draft, TrafficScope $scope, array $shares): GameTrafficPeriod
{
    app(ApplyGameTrafficAction::class)->handle($draft['admin'], $draft['game'], GameAudience::Anonymous, $shares, null, $scope);

    return app(GameTrafficQuery::class)->currentPeriod((int) $draft['game']->id, GameAudience::Anonymous, $scope)
        ?? throw new RuntimeException('the split was not applied');
}

/**
 * A traffic period of a game — of anonymous visitors unless told otherwise —
 * started at a moment and ended at another when one is given, sharing its
 * visitors between the game's versions by number (number => share); a version
 * the game hasn't got yet is made.
 *
 * @param  array<int, int>  $shares
 */
function comparisonPeriod(Game $game, array $shares, string $startedAt, ?string $endedAt = null, GameAudience $audience = GameAudience::Anonymous): GameTrafficPeriod
{
    $period = GameTrafficPeriod::factory()->audience($audience)->create(['game_id' => $game->id, 'started_at' => $startedAt, 'ended_at' => $endedAt]);

    foreach ($shares as $number => $share) {
        $version = GameVersion::query()->where('game_id', $game->id)->where('number', $number)->first()
            ?? GameVersion::factory()->create(['game_id' => $game->id, 'number' => $number]);
        $period->versions()->attach($version->id, ['share_percent' => $share]);
    }

    return $period->load('versions');
}

/**
 * A visitor a traffic period sent to a version — a guest by a browser of
 * their own, or the logged-in player given — and what they did from that
 * assignment, as asked: an attempt started, completed, reaching the flow's
 * goal, a result screen reached, an email left; and an account credited to
 * that attempt, signed up at the moment given, confirmed unless told
 * otherwise and activated when told so.
 *
 * @param  array{started?: bool, completed?: bool, goal?: bool, result?: bool, email?: bool, account?: string, confirmed?: bool, activated?: bool, player?: User}  $did
 */
function periodVisitor(GameTrafficPeriod $period, GameVersion $version, array $did = []): GameAssignment
{
    $player = $did['player'] ?? null;
    $hash = $player === null ? hash('sha256', 'period-visitor-'.Str::random(24)) : null;
    $assignment = GameAssignment::query()->forceCreate([
        'game_id' => $period->game_id, 'audience' => $period->audience, 'user_id' => $player?->id, 'visitor_hash' => $hash,
        'version_id' => $version->id, 'period_id' => $period->id, 'assigned_at' => now(), 'last_seen_at' => now(),
    ]);
    $completed = ($did['completed'] ?? false) || ($did['result'] ?? false) || ($did['email'] ?? false);

    if (! $completed && ! ($did['started'] ?? false) && ! ($did['goal'] ?? false) && ! isset($did['account'])) {
        return $assignment;
    }

    $attempt = GameAttempt::factory()->create([
        'version_id' => $version->id, 'assignment_id' => $assignment->id, 'audience' => $period->audience,
        'user_id' => $player?->id, 'visitor_hash' => $hash,
        ...($completed ? ['status' => GameAttemptStatus::Completed, 'completed_at' => now(), 'matches' => 1, 'score' => 1, 'profile_key' => 'oracle'] : []),
        ...(($did['goal'] ?? false) ? ['goal_reached_at' => now()] : []),
    ]);

    if ($did['result'] ?? false) {
        (new GameEvent)->forceFill([
            'game_id' => $period->game_id, 'version_id' => $version->id, 'attempt_id' => $attempt->id, 'assignment_id' => $assignment->id,
            'audience' => $period->audience, 'user_id' => $player?->id, 'visitor_hash' => $hash, 'type' => GameEventType::ResultViewed, 'occurred_at' => now(),
        ])->save();
    }

    if ($did['email'] ?? false) {
        GameEmailCapture::query()->forceCreate(['attempt_id' => $attempt->id, 'game_id' => $period->game_id, 'email' => fake()->unique()->safeEmail(), 'captured_at' => now()]);
    }

    if (isset($did['account'])) {
        $signedUp = CarbonImmutable::parse($did['account']);
        AccountAttribution::factory()->create([
            'credited_attempt_id' => $attempt->id,
            'signed_up_at' => $signedUp,
            'confirmed_at' => ($did['confirmed'] ?? true) ? $signedUp : null,
            'activated_at' => ($did['activated'] ?? false) ? $signedUp->addDays(2) : null,
        ]);
    }

    return $assignment;
}

/**
 * Visitors a traffic period sent to its version of the number given, each
 * doing what the list at their place says (periodVisitor).
 *
 * @param  callable(int): array<string, mixed>  $did
 */
function assignVisitors(GameTrafficPeriod $period, int $number, int $count, callable $did): void
{
    $version = $period->versions->firstWhere('number', $number);

    for ($n = 1; $n <= $count; $n++) {
        periodVisitor($period, $version, $did($n));
    }
}

/**
 * The flow's steps replaced by fresh ones of these types, in this order, each
 * with its defaults and the settings given for its type; a Next Game step
 * leads to the game given.
 *
 * @param  list<GameFlowStepType>  $types
 * @param  array<string, array<string, mixed>>  $settings  by step type
 */
function replaceFlowSteps(GameFlow $flow, array $types, ?Game $nextGame = null, array $settings = []): void
{
    $flow->steps()->delete();

    foreach ($types as $position => $type) {
        $step = GameFlowStep::factory()->type($type)->create(['flow_id' => $flow->id, 'position' => $position]);
        $own = $settings[$type->value] ?? [];

        if ($type === GameFlowStepType::NextGame) {
            $own = ['next_game_id' => $nextGame?->id, ...$own];
        }

        if ($own !== []) {
            $step->forceFill(['settings' => [...$step->settings, ...$own]])->save();
        }
    }
}

/**
 * Steps of the given types, each fresh — default texts and settings — keyed
 * by its place, with settings overridden by type.
 *
 * @param  list<GameFlowStepType>  $types
 * @param  array<string, array<string, mixed>>  $settings
 * @return list<FlowStepDraft>
 */
function flowOf(array $types, array $settings = []): array
{
    return array_map(function (GameFlowStepType $type, int $index) use ($settings): FlowStepDraft {
        $fresh = GameFlowValidator::fresh($type, 's'.$index);

        return new FlowStepDraft($fresh->key, $type, $fresh->audience, [...$fresh->settings, ...($settings[$type->value] ?? [])], $fresh->texts);
    }, $types, array_keys($types));
}

/** Streaks counting nothing: for a test of the facts journal itself, which writes no streak day beside its facts. */
function streaksCountNothing(): void
{
    StreakSettings::fromArray([...StreakSettings::current()->toArray(), 'acts' => []])->save();
}

/** Engagement shown on the site, as an administrator switches it on in Project settings. */
function allowEngagementOnSite(bool $allowed = true): void
{
    $settings = ProjectSettings::query()->find(1) ?? ProjectSettings::factory()->create();
    $settings->forceFill(['feature_flags' => [...($settings->feature_flags ?? []), 'allow_engagement' => $allowed]])->save();
    app(ProjectSettingsManager::class)->flush();
}

/** A push waiting to go to a device of its own, each made from the attributes given. */
function queuedPush(array $subscription = [], array $delivery = []): PushDelivery
{
    return PushDelivery::factory()->for(PushSubscription::factory()->create($subscription), 'subscription')->create($delivery);
}

/** Games switched on in Project settings, as an administrator switches them on. */
function allowGames(bool $allowed = true): void
{
    $settings = ProjectSettings::query()->find(1) ?? ProjectSettings::factory()->create();
    $settings->forceFill(['feature_flags' => [...($settings->feature_flags ?? []), 'allow_games' => $allowed]])->save();
    app(ProjectSettingsManager::class)->flush();
}

/** The feed split into numbered pages by Project settings, rather than going on by itself (PostFeed::$endless). */
function splitFeedIntoPages(): void
{
    $settings = ProjectSettings::query()->find(1) ?? ProjectSettings::factory()->create();
    $settings->forceFill(['feature_flags' => [...($settings->feature_flags ?? []), 'endless_feed' => false]])->save();
    app(ProjectSettingsManager::class)->flush();
}

/** A post card's votes put in its bottom row by Project settings, the post across the card's whole width (feed_votes_under_post). */
function putFeedVotesUnderPost(bool $under = true): void
{
    $settings = ProjectSettings::query()->find(1) ?? ProjectSettings::factory()->create();
    $settings->forceFill(['feature_flags' => [...($settings->feature_flags ?? []), 'feed_votes_under_post' => $under]])->save();
    app(ProjectSettingsManager::class)->flush();
}

/** Live updates switched on in Project settings, or off, as an administrator switches them (LiveUpdates). */
function allowLiveUpdates(bool $allowed = true): void
{
    $settings = ProjectSettings::query()->find(1) ?? ProjectSettings::factory()->create();
    $settings->forceFill(['feature_flags' => [...($settings->feature_flags ?? []), LiveUpdates::FLAG => $allowed]])->save();
    app(ProjectSettingsManager::class)->flush();
}

/**
 * What the site sends to the live-updates service, answered in turn as named.
 *
 * @param  ArrayObject<int, array<string, mixed>>  $sent
 */
function liveServiceAnswers(ArrayObject $sent, mixed ...$answers): void
{
    $handler = HandlerStack::create(new MockHandler($answers));
    $handler->push(GuzzleMiddleware::history($sent));

    config(['live_updates.client_options.handler' => $handler]);
}

/** Language editions at `/de/…` switched on in Project settings, or off, as an administrator switches them (LanguagePrefix). */
function allowLanguageEditions(bool $allowed = true): void
{
    $settings = ProjectSettings::query()->find(1) ?? ProjectSettings::factory()->create();
    $settings->forceFill(['feature_flags' => [...($settings->feature_flags ?? []), LanguagePrefix::SWITCH => $allowed]])->save();
    app(ProjectSettingsManager::class)->flush();
}

/**
 * A request sent with its REQUEST_URI exactly as written, as the web server
 * hands it over — Symfony's Request::create() refuses some of what a client can
 * send, a backslash among them, before the application would ever see it —
 * with these server variables besides: a site installed under a folder is
 * told by SCRIPT_NAME.
 *
 * @param  array<string, string>  $server
 */
function sentAsTheServerHandsItOver(string $uri, array $server = []): TestResponse
{
    $request = Request::create(rtrim((string) config('app.url'), '/').'/');
    $request->server->set('REQUEST_URI', $uri);
    $request->server->set('QUERY_STRING', (string) parse_url($uri, PHP_URL_QUERY));

    foreach ($server as $name => $value) {
        $request->server->set($name, $value);
    }

    $kernel = app(HttpKernel::class);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);

    return TestResponse::fromBaseResponse($response);
}

/**
 * The schema.org JSON-LD a page carries, each script decoded, in its order (docs/architecture/seo.md, "What a page is").
 *
 * @return list<array<int|string, mixed>>
 */
function structuredDataOf(string $html): array
{
    preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $scripts);

    return array_map(fn (string $json): array => json_decode($json, true, flags: JSON_THROW_ON_ERROR), $scripts[1]);
}

/** Whether a page carries the adult label in its head (AdultContent). */
function adultLabelled(string $html): bool
{
    return str_contains($html, AdultContent::metaTag());
}

/**
 * The canonical addresses a page names, in its order: one, for every page (docs/architecture/seo.md).
 *
 * @return list<string>
 */
function canonicalsOf(string $html): array
{
    preg_match_all('#<link rel="canonical" href="([^"]+)">#', $html, $matches);

    return array_map(fn (string $href): string => html_entity_decode($href), $matches[1]);
}

/**
 * The addresses a sitemap file, or the sitemap's index, lists, in its order.
 *
 * @return list<string>
 */
function sitemapLocations(string $xml): array
{
    preg_match_all('#<loc>([^<]+)</loc>#', $xml, $matches);

    return array_map(fn (string $loc): string => html_entity_decode($loc, ENT_XML1 | ENT_QUOTES), $matches[1]);
}

/**
 * The project's content translated into these languages — every project
 * setting and static page, all a fresh installation shows — and the reading of
 * which editions search engines are offered worked out again (SearchableEditions).
 *
 * @param  list<string>  $locales
 */
function fullyTranslateInto(array $locales): void
{
    settingsTranslatedInto($locales);
    app(SearchableEditions::class)->forget();
}

/** Guests let in to the site, or kept out, as Project settings says. */
function allowGuestViewing(bool $allowed = true): void
{
    $settings = ProjectSettings::query()->find(1) ?? ProjectSettings::factory()->create();
    $settings->forceFill(['feature_flags' => [...($settings->feature_flags ?? []), 'allow_guest_viewing' => $allowed]])->save();
    app(ProjectSettingsManager::class)->flush();
}

/**
 * Every picture of the posts the game rounds show, put on a faked public disk
 * — the master and each variant — so a page that wrongly showed one of them
 * would show it, and the assertion that it does not can fail. Their paths.
 *
 * @return list<string>
 */
function storeGamePostPictures(): array
{
    Storage::fake('public');
    $paths = [];

    foreach (GameRoundOption::query()->with('post.imageAsset.variants')->get() as $option) {
        $asset = $option->post->imageAsset;

        foreach ([$asset, ...$asset->variants] as $file) {
            Storage::disk($file->disk)->put($file->path, 'image');
            $paths[] = $file->path;
        }
    }

    return $paths;
}

/**
 * A fresh, empty directory standing in for storage/geoip for one test, put in
 * the configuration before anything reads it. The file that uses it removes it
 * again with removeGeoDirectory($this) in its afterEach.
 */
function geoDirectory(): string
{
    $root = sys_get_temp_dir().'/rateguru-geoip-'.uniqid('', true);
    File::ensureDirectoryExists($root);
    config(['geo.directory' => $root]);
    app()->forgetInstance(GeoDatabaseLocator::class);
    app()->forgetScopedInstances();
    test()->geoDirectory = $root;

    return $root;
}

/** Takes the test case itself, as removeCatalogScratchDirectory() does. */
function removeGeoDirectory(TestCase $test): void
{
    if (isset($test->geoDirectory)) {
        File::deleteDirectory($test->geoDirectory);
    }
}

/**
 * Puts one of MaxMind's test databases in service as the given edition's
 * current file — tests/Fixtures/geo/GeoLite2-City-Test.mmdb knows, among
 * others, 81.2.69.142 (GB, ENG, London), 216.160.83.56 (US, WA, Milton) and
 * 2001:218:: (JP, no city). Returns the file's path.
 */
function installGeoDatabase(string $edition = 'geolite2_city', string $fixture = 'GeoLite2-City-Test.mmdb'): string
{
    $root = test()->geoDirectory ?? geoDirectory();
    File::ensureDirectoryExists($root.'/'.$edition);
    copy(base_path('tests/Fixtures/geo/'.$fixture), $path = $root.'/'.$edition.'/current.mmdb');

    return $path;
}

/**
 * Puts the network lists in service beside the networks' database: the
 * hosting and VPN networks by ASN, and iCloud Private Relay's addresses as
 * CIDR ranges — written as the update writes them (HostingAsnList,
 * AddressRanges). MaxMind's ASN test database, installed with
 * installGeoDatabase('dbip_asn_lite', 'GeoLite2-ASN-Test.mmdb'), names among
 * others 1.128.0.0/11 AS1221 (Telstra), 12.81.92.0/22 AS7018 (AT&T) and
 * 2600:6000::/20 AS237.
 *
 * @param  list<int>  $hostingAsns
 * @param  list<string>  $relayRanges
 */
function installNetworkLists(array $hostingAsns = [], array $relayRanges = []): void
{
    $root = test()->geoDirectory ?? geoDirectory();
    File::ensureDirectoryExists($root.'/networks');
    file_put_contents($root.'/networks/hosting.list', HostingAsnList::encode($hostingAsns));
    file_put_contents($root.'/networks/relay.list', AddressRanges::encode(AddressRanges::parse(implode("\n", $relayRanges))));
}

/**
 * A tar archive of the given files, as npm packs a package: ustar headers of
 * 512 bytes, each file padded to the block, two empty blocks at the end.
 *
 * @param  array<string, string>  $files  path inside the archive => contents
 */
function tarOf(array $files): string
{
    $archive = '';

    foreach ($files as $name => $contents) {
        $header = str_pad($name, 100, "\0")
            .str_pad('0000644', 7, '0', STR_PAD_LEFT)."\0"
            .str_pad('0', 7, '0', STR_PAD_LEFT)."\0"
            .str_pad('0', 7, '0', STR_PAD_LEFT)."\0"
            .str_pad(decoct(strlen($contents)), 11, '0', STR_PAD_LEFT)."\0"
            .str_pad(decoct(0), 11, '0', STR_PAD_LEFT)."\0"
            .'        '
            .'0'
            .str_pad('', 100, "\0")
            ."ustar\0".'00'
            .str_pad('', 247, "\0");
        $header = substr($header, 0, 512);
        $checksum = array_sum(array_map('ord', str_split($header)));
        $header = substr_replace($header, str_pad(decoct($checksum), 6, '0', STR_PAD_LEFT)."\0 ", 148, 8);
        $archive .= $header.$contents.str_repeat("\0", (512 - strlen($contents) % 512) % 512);
    }

    return $archive.str_repeat("\0", 1024);
}

/** The arrival a page printed for its script, as the tracker reads it back; null when it printed none. */
function printedArrival(TestResponse $page, string $token = 'browserAbrowserAbrowserAbrowserAbrowserA'): ?array
{
    preg_match('/<meta name="rg-arrival" content="([^"]+)">/', (string) $page->getContent(), $meta);

    return isset($meta[1]) ? ArrivalToken::read(html_entity_decode($meta[1]), browserHashOf($token), now()->getTimestamp()) : null;
}

/**
 * Switches the traffic tracker's recording (and, if asked, its postbacks and
 * the visits of the site's own pages) on or off, as the administrator does
 * on Traffic sources → Sources. The switches are then in the cache, as every
 * page after the first finds them.
 */
function recordTraffic(bool $capture = true, bool $postbacks = false, bool $site = false): TrafficSetting
{
    $settings = TrafficSetting::query()->find(1) ?? (new TrafficSetting)->forceFill(['id' => 1]);
    $settings->forceFill(['capture_enabled' => $capture, 'postbacks_enabled' => $postbacks, 'site_capture_enabled' => $site])->save();
    TrafficSetting::captureFlags();

    return $settings;
}

/** A desktop Chrome's User-Agent: a real browser, as the traffic tracker classifies one. */
const DESKTOP_CHROME_USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

/** A browser holding the visitor token asking for a page, as a desktop Chrome asks: a click on an ad network's link, when the address carries rg_src. */
function clickOn(string $path, string $token = 'browserAbrowserAbrowserAbrowserAbrowserA', array $headers = []): TestResponse
{
    return test()->withCookie((string) config('games.visitor_cookie.name'), $token)
        ->withHeaders(['User-Agent' => DESKTOP_CHROME_USER_AGENT, 'Accept-Language' => 'en-GB', 'Sec-CH-UA' => '"Chromium";v="131"', 'Sec-Fetch-Mode' => 'navigate', 'Sec-Fetch-Dest' => 'document', ...$headers])
        ->get($path);
}

/** The SHA-256 the tracker and the games know a browser by, from its rg_game_visitor token. */
function browserHashOf(string $token): string
{
    return hash('sha256', $token);
}

/**
 * The sign-in or sign-up dialog opened in the browser holding the token, as
 * its script tells the traffic tracker, which answers 204: on the page of the
 * post given, or, with none, on a page that is no post's — the feed, the
 * sign-in and sign-up pages.
 */
function signInFormOpened(string $token, ?int $postId = null): void
{
    test()->withCookie((string) config('games.visitor_cookie.name'), $token)
        ->post(route('traffic.signal'), ['signal' => 'signup_form', ...($postId === null ? [] : ['post' => $postId])])
        ->assertNoContent();
}

/** The visitor token of the browser a game page is opened in, unless a test names another. */
const OPEN_TOKEN = 'openTokenopenTokenopenTokenopenTokenopen';

/**
 * The browser holding the token (OPEN_TOKEN unless another is given) asks for
 * a page with only the given headers, and the page runs: a game's page makes
 * its first call with the token it was drawn with, any other page sends its
 * script's signal. Returns the visit a game's steps go to.
 */
function pageRuns(string $path, array $headers = [], string $token = OPEN_TOKEN): ?int
{
    test()->flushHeaders();
    $page = clickOn($path, $token, $headers)->assertOk();
    test()->flushHeaders();

    if (preg_match('/<meta name="rg-arrival" content="([^"]+)">/', (string) $page->getContent(), $meta) === 1) {
        test()->withCookie((string) config('games.visitor_cookie.name'), $token)
            ->withHeaders(['User-Agent' => DESKTOP_CHROME_USER_AGENT, 'Accept-Language' => 'en'])
            ->post(route('traffic.signal'), ['signal' => 'opened', 'arrival' => html_entity_decode($meta[1])])
            ->assertNoContent();

        return null;
    }

    return Livewire::withCookie((string) config('games.visitor_cookie.name'), $token)
        ->withHeaders(['User-Agent' => DESKTOP_CHROME_USER_AGENT, 'Accept-Language' => 'en'])
        ->test(PlayGame::class, ['slug' => explode('/', trim((string) parse_url($path, PHP_URL_PATH), '/'))[1]])
        ->call('init')
        ->get('visitId');
}

/**
 * The game page as drawn with the given arrival — a paid click's visit, or
 * an unpaid arrival's channel and page — played by the browser holding the
 * token (OPEN_TOKEN unless another is given).
 *
 * @param  array<string, mixed>  $arrival
 */
function arrivedAt(string $slug, array $arrival, string $token = OPEN_TOKEN): Testable
{
    app(TrafficArrival::class)->set(ArrivalToken::make($arrival, browserHashOf($token), now()->getTimestamp()));

    return Livewire::withCookie((string) config('games.visitor_cookie.name'), $token)
        ->withHeaders(['User-Agent' => DESKTOP_CHROME_USER_AGENT, 'Accept-Language' => 'en'])
        ->test(PlayGame::class, ['slug' => $slug]);
}

/**
 * A finished working-out of chances, as the nightly run leaves it: for each
 * slice key (`*`, `g12`, `g12|d:mobile` …) the chance of each step, with the
 * visitors who reached it and the slice's accounts — a slice of 30 or more
 * stands on its own. The chances are those of an account, the one goal counted.
 *
 * @param  array<string, array<string, array{chance: float, visitors?: int, accounts?: int}>>  $slices
 */
function finishedChanceRun(array $slices, int $sliceAccounts = 40): TrafficChanceRun
{
    $run = TrafficChanceRun::query()->forceCreate([
        'status' => 'finished',
        'reason' => 'nightly',
        'price_set_id' => TrafficPriceSet::current()->id,
        'matured_before' => now()->subDays(14),
        'visits_scanned' => 1000,
        'started_at' => now()->subMinute(),
        'finished_at' => now(),
        'goals' => [builtIn(BuiltInGoal::Account)->id => builtIn(BuiltInGoal::Account)->lock_version],
        'goals_counted_at' => now(),
    ]);

    foreach ($slices as $key => $steps) {
        preg_match('/(?:^|\|)g(\d+)/', $key, $game);
        preg_match('/\|d:(\w+)/', $key, $device);

        foreach ($steps as $step => $row) {
            TrafficStepChance::query()->forceCreate([
                'run_id' => $run->id,
                'slice_key' => $key,
                'game_id' => isset($game[1]) ? (int) $game[1] : null,
                'device' => $device[1] ?? null,
                'step' => $step,
                'visitors' => $row['visitors'] ?? 100,
                'accounts' => $row['accounts'] ?? (int) round(($row['visitors'] ?? 100) * $row['chance']),
                'slice_accounts' => $sliceAccounts,
                'chance' => number_format($row['chance'], 8, '.', ''),
                'thin' => $sliceAccounts < 30,
                'stands_on' => $key,
            ]);
            TrafficGoalChance::query()->create([
                'run_id' => $run->id,
                'goal_id' => builtIn(BuiltInGoal::Account)->id,
                'slice_key' => $key,
                'step' => $step,
                'visitors' => $row['visitors'] ?? 100,
                'reached' => $row['accounts'] ?? (int) round(($row['visitors'] ?? 100) * $row['chance']),
                'chance' => number_format($row['chance'], 8, '.', ''),
                'thin' => $sliceAccounts < 30,
            ]);
        }
    }

    return $run;
}

/**
 * Forgets the period the administrator last chose in every report page's
 * picker, as a new session would: an address that names no period opens on
 * the page's default again, not on a period an earlier open chose.
 */
function forgetChosenReportPeriods(): void
{
    session()->forget(ReportPeriodMemory::SESSION_KEY);
}

/**
 * The migration that indexes the visits by their five campaign tags: built
 * on the tag columns, so a test that takes those columns off takes it off
 * first and puts it back last.
 */
function trafficVisitTagsIndexMigration(): object
{
    return require database_path('migrations/2026_11_21_110000_add_tags_index_to_traffic_visits_table.php');
}

/** The visits of an Analytics preset, or of a range of days, narrowed as given, read for today. */
function analyticsFilter(string $preset = '7d', ?TrafficDevice $device = null, ?string $source = null, ?string $campaign = null, ?string $from = null, ?string $to = null): AnalyticsFilter
{
    return new AnalyticsFilter(AnalyticsPeriod::read($preset, $from, $to, CarbonImmutable::now(), 400, 93), $device, $source, $campaign);
}

/** An unpaid visit by a browser (a name, hashed) whose page ran, on a network day of the last 7 — Direct unless the attributes say otherwise. */
function analyticsVisit(string $browser, array $attributes = []): TrafficVisit
{
    $day = $attributes['network_day'] ?? '2026-11-15';
    $at = $attributes['arrived_at'] ?? $day.' 10:00:00';

    return TrafficVisit::factory()->unpaid()->create([
        'visitor_hash' => hash('sha256', $browser),
        'network_day' => $day,
        'arrived_at' => $at,
        'last_seen_at' => $at,
        'opened_at' => $at,
        'source_key' => AnalyticsSource::DIRECT,
        ...$attributes,
    ]);
}

/**
 * Analytics' own rows of the visits (analytics_visits) filled for every day
 * a visit was recorded on, and counted as filled and just brought up to
 * date, so AnalyticsVisitsQuery reads them from now on — unless the setting
 * says otherwise.
 */
function fillAnalyticsRollup(): void
{
    $refresh = app(RefreshAnalyticsDayAction::class);
    $days = TrafficVisit::query()->distinct()->orderBy('network_day')->pluck('network_day')->map(fn (mixed $day): string => substr((string) $day, 0, 10))->all();

    foreach ($days as $day) {
        $refresh->handle($day);
    }

    // The cells of each day's people were written with each day's rows
    // where they are kept (PostgreSQL with the roaringbitmap extension),
    // the registration steps with them: there they count as filled too, and
    // a read that fits them takes them. So were the sums of each day's
    // games' visits, on every engine.
    $cells = app(AnalyticsRollupGate::class)->cellsKept();

    AnalyticsRollupState::query()->upsert([[
        'id' => AnalyticsRollupState::ID,
        'filled_through' => $days === [] ? null : end($days),
        'filled_at' => now(),
        'refreshed_at' => now(),
        'cells_through' => $cells && $days !== [] ? end($days) : null,
        'cells_filled_at' => $cells ? now() : null,
        'funnel_cells_through' => $cells && $days !== [] ? end($days) : null,
        'funnel_cells_filled_at' => $cells ? now() : null,
        'funnel_refreshed_at' => now(),
        'game_days_through' => $days === [] ? null : end($days),
        'game_days_filled_at' => now(),
    ]], ['id'], ['filled_through', 'filled_at', 'refreshed_at', 'cells_through', 'cells_filled_at', 'funnel_cells_through', 'funnel_cells_filled_at', 'funnel_refreshed_at', 'game_days_through', 'game_days_filled_at']);
    fillGameCells();
    app()->forgetScopedInstances();
}

/**
 * The people of the games' days (analytics_game_cells) counted afresh, as on
 * deploy, where they are kept: every day closed counted whole, the days since
 * up to the moment now allows (RefreshAnalyticsGameCellsAction) — whatever a
 * test wrote straight into the days before, which no writer told them of.
 * Nothing where they are not kept.
 */
function fillGameCells(): void
{
    if (! app(AnalyticsRollupGate::class)->cellsKept()) {
        return;
    }

    AnalyticsGameCell::query()->delete();
    AnalyticsDirtyGameDay::query()->delete();
    AnalyticsRollupState::query()->whereKey(AnalyticsRollupState::ID)->update(['game_cells_through' => null, 'game_cells_moment' => null, 'game_cells_filled_at' => null]);
    app()->forgetScopedInstances();
    app(RefreshAnalyticsGameCellsAction::class)->handle(microtime(true) + 300);
}

/**
 * A query read twice for every call: from the visits, and from Analytics'
 * own rows of them filled just then (fillAnalyticsRollup()) — and a third
 * time from the cells of each day's people and the people of the games' days
 * where they are kept, and the sums of each day's games' visits — what each
 * read returns must be the same, and is what the call returns.
 *
 * @template TQuery of object
 *
 * @param  class-string<TQuery>  $query
 * @return TQuery
 */
function readBothWays(string $query): object
{
    return new class($query)
    {
        /** @param  class-string  $query */
        public function __construct(private readonly string $query) {}

        /** @param  array<int, mixed>  $arguments */
        public function __call(string $method, array $arguments): mixed
        {
            config(['analytics.rollup.read' => false]);
            app()->forgetScopedInstances();
            $fromVisits = app($this->query)->{$method}(...$arguments);

            config(['analytics.rollup.read' => true, 'analytics.rollup.cells' => false, 'analytics.rollup.game_days' => false, 'analytics.rollup.game_cells' => false]);
            fillAnalyticsRollup();
            $fromRollup = app($this->query)->{$method}(...$arguments);

            expect($fromRollup)->toEqual($fromVisits, class_basename($this->query)."::{$method}() reads Analytics' own rows differently from the visits");

            config(['analytics.rollup.cells' => true, 'analytics.rollup.game_days' => true, 'analytics.rollup.game_cells' => true]);
            app()->forgetScopedInstances();

            if (app(AnalyticsRollupGate::class)->readsCells() || app(AnalyticsRollupGate::class)->readsGameDays()) {
                $fromCells = app($this->query)->{$method}(...$arguments);

                expect($fromCells)->toEqual($fromVisits, class_basename($this->query)."::{$method}() reads the cells of people, the sums of game days or the people of the games' days differently from the visits");
            }

            return $fromVisits;
        }
    };
}

/**
 * A query that reads nothing until Analytics' own rows of the visits are
 * ready — the registration funnel — read from those rows filled just then
 * (fillAnalyticsRollup()), and again, where the cells of each day's people
 * are kept, with the funnel allowed to read them: that second read must take
 * the path said — the cells and no row of the visits, or the rows and no cell
 * — and return the same, in the same order, as the first, which is what the
 * call returns. Where no cell is kept (SQLite, MariaDB) the rows alone are
 * read. What the visits make of it is what each test expects.
 *
 * @template TQuery of object
 *
 * @param  class-string<TQuery>  $query
 * @param  bool  $fromCells  whether the read fits the cells, or falls back to the rows
 * @return TQuery
 */
function readRowsAndCells(string $query, bool $fromCells = true): object
{
    return new class($query, $fromCells)
    {
        /** @param  class-string  $query */
        public function __construct(private readonly string $query, private readonly bool $fromCells) {}

        /** @param  array<int, mixed>  $arguments */
        public function __call(string $method, array $arguments): mixed
        {
            config(['analytics.rollup.read' => true, 'analytics.rollup.funnel_cells' => false]);
            fillAnalyticsRollup();
            $fromRows = app($this->query)->{$method}(...$arguments);

            config(['analytics.rollup.funnel_cells' => true]);
            app()->forgetScopedInstances();
            $read = class_basename($this->query)."::{$method}()";

            if (! app(AnalyticsRollupGate::class)->cellsKept()) {
                return $fromRows;
            }

            expect(app(AnalyticsRollupGate::class)->readsFunnelCells())->toBeTrue("{$read}: the funnel may read the cells once they are filled");

            $fromCells = null;
            $tables = analyticsTablesRead(function () use ($method, $arguments, &$fromCells): void {
                $fromCells = app($this->query)->{$method}(...$arguments);
            });
            $cells = array_values(array_intersect($tables, ['analytics_cells', 'analytics_funnel_cells', 'analytics_landing_post_cells']));
            $rows = in_array('analytics_visits', $tables, true);

            expect($this->fromCells ? ! $rows && $cells !== [] : $rows && $cells === [])->toBeTrue("{$read} reads ".($this->fromCells ? 'the cells and no row' : 'the rows and no cell').', not ['.implode(', ', $tables).']')
                ->and(serialize($fromCells))->toBe(serialize($fromRows), "{$read} reads the cells of each day's people differently from Analytics' own rows");

            return $fromRows;
        }
    };
}

/**
 * Every table of Analytics' own (analytics_…) a call read, each once, in the
 * order first read — what tells the cells of each day's people from the rows
 * of the visits a read took. The gate decides afresh for the call.
 *
 * @return list<string>
 */
function analyticsTablesRead(Closure $call): array
{
    app()->forgetScopedInstances();
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $call();
    } finally {
        $sql = collect(DB::getQueryLog())->pluck('query')->implode(' ');
        DB::disableQueryLog();
    }

    preg_match_all('/"(analytics_[a-z_]+)"/', $sql, $tables);

    return array_values(array_unique($tables[1]));
}

/** The visits given as one session: each sharing the first's entry, as a later visit of the session goes on from it. */
function analyticsSession(TrafficVisit ...$visits): void
{
    foreach ($visits as $visit) {
        $visit->forceFill(['entry_visit_id' => $visits[0]->id])->save();
    }
}

/**
 * A visit's row of a post: opened once there unless the attributes say
 * otherwise, voted on, commented on or shared as they say, beginning as the
 * visit arrived unless they give another moment.
 */
function analyticsVisitPost(TrafficVisit $visit, int $postId, array $attributes = []): TrafficVisitPost
{
    return TrafficVisitPost::query()->create([
        'visit_id' => $visit->id,
        'post_id' => $postId,
        'views' => 1,
        'shared_at' => null,
        'voted' => false,
        'commented' => false,
        'first_at' => $visit->arrived_at,
        ...$attributes,
    ]);
}

/**
 * A paid click of a campaign by a browser (a name, hashed) whose page ran,
 * on a network day of the last 7, its session's keys those of the click —
 * costing, and doing, what the attributes say.
 */
function analyticsClick(string $browser, TrafficCampaign $campaign, array $attributes = []): TrafficVisit
{
    return analyticsVisit($browser, [
        'channel' => TrafficChannel::Network,
        'source_id' => $campaign->source_id,
        'campaign_id' => $campaign->id,
        'click_hash' => hash('sha256', fake()->unique()->uuid()),
        'source_key' => AnalyticsSource::paid((int) $campaign->source_id),
        'campaign_key' => CampaignKey::paid((int) $campaign->id),
        ...$attributes,
    ]);
}

/** The prices in force saved again by whoever is signed in, with those of the goals given and of no other: goal id => price. */
function priceGoals(array $prices): TrafficPriceSet
{
    $set = TrafficPriceSet::current();

    return app(SaveTrafficPricesAction::class)->prices(auth()->user(), $set->only(['account_price', 'post_bonus', 'returned_bonus', 'login_price']), $set->id, goalPrices: $prices);
}

/**
 * A finished run in which each goal has the chances told, by step, for the
 * whole site.
 *
 * @param  array<int, array<string, float|int>>  $chances
 */
function goalChances(array $chances, bool $thin = false): TrafficChanceRun
{
    $run = TrafficChanceRun::query()->create([
        'status' => 'finished', 'reason' => 'nightly', 'price_set_id' => TrafficPriceSet::current()->id, 'matured_before' => now(), 'visits_scanned' => 40, 'started_at' => now(), 'finished_at' => now(),
        'goals' => Funnel::query()->whereIn('id', array_keys($chances))->pluck('lock_version', 'id')->all(), 'goals_counted_at' => now(),
    ]);

    foreach ($chances as $goalId => $steps) {
        foreach ($steps as $step => $chance) {
            TrafficGoalChance::query()->create(['run_id' => $run->id, 'goal_id' => $goalId, 'slice_key' => '*', 'step' => $step, 'visitors' => 100, 'reached' => (int) ($chance * 100), 'chance' => $chance, 'thin' => $thin]);
        }
    }

    return $run;
}

/** A paid click of a new visitor on the game, matured, that did the steps told a minute apart; the marks are those of the visit's own. */
function paidVisit(string $browser, string $at, array $did = [], array $marks = [], array $visit = []): TrafficVisit
{
    $arrived = CarbonImmutable::parse('2026-11-'.$at, 'UTC');

    return cameAndDid($browser, $at, [AnalyticsStep::Arrived, ...$did], visit: [
        'channel' => TrafficChannel::Network,
        'source_id' => test()->source->id,
        'game_id' => test()->game->id,
        'click_hash' => hash('sha256', $browser.$at),
        'holds_until' => $arrived->addDay(),
        'country' => 'US',
        ...array_fill_keys($marks, $arrived->addMinute()),
        ...$visit,
    ]);
}

/** A postback of the goal on the source, on since ten in the morning. */
function tellsOf(Funnel $goal, array $attributes = []): TrafficPostbackRule
{
    return TrafficPostbackRule::factory()->create([
        'source_id' => test()->source->id, 'event' => TrafficEvent::FunnelGoal, 'goal_id' => $goal->id, 'enabled' => true, 'told_since' => CarbonImmutable::parse('2026-11-20 10:00:00'),
        'url_template' => 'https://pb.example.com/c?id={click_id}&e={event}&v={value}', ...$attributes,
    ]);
}

/** A click of the source that brought the goal at “day hour:minute” of November, and what became of its postback, sent by the rule given; by one removed since with none given. */
function broughtGoal(Funnel $goal, string $browser, string $at, TrafficPostbackStatus|TrafficPostbackSkip|null $became, array $visit = [], ?TrafficPostbackRule $by = null): TrafficConversion
{
    $click = paidVisit($browser, $at, visit: ['campaign_id' => null, ...$visit]);
    $conversion = TrafficConversion::factory()->create([
        'visit_id' => $click->id, 'source_id' => $click->source_id, 'event' => TrafficEvent::FunnelGoal, 'goal_id' => $goal->id, 'goal_key' => $goal->id,
        'occurred_at' => $click->arrived_at->addMinutes(5), 'postback_skip' => $became instanceof TrafficPostbackSkip ? $became : null,
    ]);

    if ($became instanceof TrafficPostbackStatus) {
        TrafficPostback::factory()->create(['conversion_id' => $conversion->id, 'source_id' => $click->source_id, 'event' => TrafficEvent::FunnelGoal, 'status' => $became, 'rule_id' => $by?->id]);
    }

    return $conversion;
}

/** Voting on a post, within a week of landing. */
function votersGoal(array $attributes = []): Funnel
{
    return keptFunnel('Voted within a week', [FunnelStepType::Landed, FunnelStepType::Voted], ['is_goal' => true, ...$attributes]);
}

function builtIn(BuiltInGoal $goal): Funnel
{
    return Funnel::query()->where('built_in', $goal)->sole();
}

/** Forty clicks: ten confirmed an account, four of them published a post, eight voted; twenty started the game, all of those who confirmed among them. */
function fortyClicks(): void
{
    foreach (range(1, 40) as $n) {
        $did = [
            ...($n <= 10 ? [AnalyticsStep::SignedUp, AnalyticsStep::Confirmed] : []),
            ...($n <= 4 ? [AnalyticsStep::FirstPost] : []),
            ...($n > 30 && $n <= 38 ? [AnalyticsStep::PostVoted] : []),
        ];
        $marks = [...($n <= 20 ? ['started_at'] : []), ...($n <= 10 ? ['signup_at', 'account_at'] : []), ...($n <= 4 ? ['post_published_at'] : [])];
        $click = paidVisit('p'.$n, '05 10:'.str_pad((string) $n, 2, '0', STR_PAD_LEFT), $did, $marks);
    }

    // The stays under a click are kept by then: who came back would have been seen to.
    TrafficVisitStay::query()->create(['visit_id' => $click->id, 'began_at' => '2026-11-05 20:00:00', 'last_at' => '2026-11-05 20:00:00']);
}

/**
 * A funnel on the list, as it was saved.
 *
 * @param  list<FunnelStep|FunnelStepType>  $steps
 */
function keptFunnel(string $name, array $steps = [FunnelStepType::Landed, FunnelStepType::PostOpened, FunnelStepType::SignedUp], array $attributes = []): Funnel
{
    return Funnel::query()->forceCreate(['name' => $name, 'definition' => funnelOf($steps)->toArray(), 'is_goal' => false, 'lock_version' => 1, ...$attributes]);
}

/**
 * A person a traffic period sent to a version, by its number, who started the
 * game there on 'dd HH:MM' of November 2026: a play on a visit of its own —
 * or on the one given — and the moment of its start. On an assignment given,
 * one more play of it.
 */
function playerInPeriod(GameTrafficPeriod $period, int $version, int $person, string $started, ?GameAssignment $assignment = null, ?int $visit = null): GameAssignment
{
    $at = CarbonImmutable::parse('2026-11-'.$started, 'UTC');
    $of = $period->versions->firstWhere('number', $version);
    $visit ??= analyticsVisit('player-'.$person.'-'.$started, ['network_day' => $at->toDateString(), 'arrived_at' => $at])->id;
    $assignment ??= GameAssignment::query()->forceCreate([
        'game_id' => $period->game_id, 'audience' => $period->audience, 'visitor_hash' => hash('sha256', 'player-'.$person.'-'.$of->id.'-'.$period->id),
        'version_id' => $of->id, 'period_id' => $period->id, 'assigned_at' => $at, 'last_seen_at' => $at,
    ]);
    startedPlay($of, $person, $at, $visit, ['assignment_id' => $assignment->id, 'audience' => $period->audience, 'visitor_hash' => $assignment->visitor_hash]);

    return $assignment;
}

/** A play of a version begun by a person on a visit, with the event and the moment of its start. */
function startedPlay(GameVersion $version, int $person, CarbonImmutable $at, int $visit, array $of = []): GameAttempt
{
    $of += ['audience' => GameAudience::Anonymous, 'visitor_hash' => hash('sha256', 'player-'.$person)];
    $attempt = GameAttempt::factory()->create(['game_id' => $version->game_id, 'version_id' => $version->id, 'traffic_visit_id' => $visit, 'started_at' => $at, ...$of]);
    GameEvent::query()->forceCreate(['game_id' => $version->game_id, 'version_id' => $version->id, 'attempt_id' => $attempt->id, 'type' => GameEventType::Started, 'occurred_at' => $at, ...$of]);
    moment($person, AnalyticsStep::GameStarted, $at, ['subject' => $version->game_id, 'version_id' => $version->id, 'visit_id' => $visit, 'session_id' => $visit]);

    return $attempt;
}

/** The moments as read up to now, so funnels can be counted. */
function readMoments(): void
{
    AnalyticsRollupState::current()->forceFill(['filled_at' => now(), 'refreshed_at' => now(), 'moments_filled_at' => now(), 'moments_refreshed_at' => now()])->save();
}

/** Opens the menu behind a button of an admin screen and picks the item that says so much. */
function chooseFromMenu(mixed $page, string $button, string $item): void
{
    $page->click($button);
    $found = "[...document.querySelectorAll('.rg-admin-menu__item')].find((item) => item.checkVisibility() && item.textContent.includes(".json_encode($item).'))';
    waitForScript($page, $found.' !== undefined');
    $page->script($found.'.click()');
}

/** Opens a filter of an admin screen, the button it is told by, and chooses the value that reads so. */
function chooseFromFilter(mixed $page, string $button, string $value): void
{
    $page->click($button);
    $found = "[...document.querySelectorAll('{$button}-menu [role=menuitemradio]')].find((item) => item.checkVisibility() && item.textContent.trim() === ".json_encode($value).')';
    waitForScript($page, $found.' !== undefined');
    $page->script($found.'.click()');
}

/** From now on a funnel's count is answered only a while after it was asked for, as on a busy site; nothing kept answers for it, so Refresh counts again. */
function countSlowly(mixed $page, int $milliseconds = 1500): void
{
    $page->script(<<<JS
        (() => {
            const fetched = window.fetch
            window.slowCounts = 0
            window.fetch = async (...request) => {
                const counts = String(request[1]?.body ?? '').includes('readNext')
                const answer = await fetched(...request)

                if (counts) {
                    window.slowCounts++
                    await new Promise((done) => setTimeout(done, {$milliseconds}))
                }

                return answer
            }
        })()
    JS);
    app(AnalyticsReadCache::class)->forgetAll();
}

/** The days given written, their visits first, every day a test puts anything on when none is. */
function writeMoments(string ...$days): int
{
    $days = $days !== [] ? $days : ['2026-11-14', '2026-11-15', '2026-11-16', '2026-11-17', '2026-11-18', '2026-11-19'];
    $moments = app(RefreshAnalyticsMomentsAction::class);

    return array_sum(array_map($moments->ofVisits(...), $days)) + array_sum(array_map($moments->ofPlaysGoneOnWith(...), $days)) + array_sum(array_map($moments->ofMembers(...), $days));
}

/** A moment of a person's, at a time, or at “day hour:minute” of November 2026 (UTC). */
function moment(int $person, AnalyticsStep $step, CarbonImmutable|string $at, array $attributes = []): AnalyticsMoment
{
    $moment = $at instanceof CarbonImmutable ? $at : CarbonImmutable::parse('2026-11-'.$at, 'UTC');

    return AnalyticsMoment::query()->create(['person_key' => $person, 'step' => $step, 'subject' => 0, 'detail' => '', 'happened_at' => $moment->getTimestamp(), 'day' => $moment->toDateString(), 'visit_id' => null, 'session_id' => null, ...$attributes]);
}

/**
 * A funnel of these steps, the ones given by their type narrowed by nothing.
 *
 * @param  list<FunnelStep|FunnelStepType>  $steps
 * @param  array<string, mixed>  $audience
 */
function funnelOf(array $steps, FunnelWindow $window = FunnelWindow::Week, FunnelOrder $order = FunnelOrder::InOrder, array $audience = []): FunnelDefinition
{
    return new FunnelDefinition(array_map(fn ($step) => $step instanceof FunnelStep ? $step : FunnelStep::of($step), $steps), $order, $window, FunnelAudience::fromArray($audience));
}

/** The one moment written of a step, on the post given when one is. */
function momentOf(AnalyticsStep $step, int $subject = 0): AnalyticsMoment
{
    return AnalyticsMoment::query()->where('step', $step)->where('subject', $subject)->sole();
}

/** A member's vote on a post, on a day their activity has. */
function votedAt(User $member, string $at): int
{
    $post = Post::factory()->published()->create(['published_at' => '2026-11-01'])->id;
    PostVote::factory()->create(['user_id' => $member->id, 'post_id' => $post, 'created_at' => $at]);

    if (! UserActivityDay::query()->where('user_id', $member->id)->where('day', substr($at, 0, 10))->exists()) {
        activeOn($member, substr($at, 0, 10), ['voted']);
    }

    return $post;
}

function linkBrowser(User $member, string $browser, string $at): void
{
    app(LinkAccountBrowserAction::class)->handle($member->id, hash('sha256', $browser), CarbonImmutable::parse($at));
}

/**
 * Every moment written, the earliest first, as "15 10:02 post_opened 7" — the
 * day of the month and the time it happened, the step, what it was done on
 * and which kind it was — of one person's or everyone's.
 *
 * @return list<string>
 */
function momentsWritten(?int $person = null): array
{
    return AnalyticsMoment::query()->when($person !== null, fn ($of) => $of->where('person_key', $person))->orderBy('happened_at')->orderBy('id')->get()
        ->map(fn (AnalyticsMoment $moment): string => rtrim(gmdate('d H:i', $moment->happened_at).' '.$moment->step->value.' '.($moment->subject ?: '').$moment->detail))
        ->all();
}

function browserKey(string $browser): int
{
    return AnalyticsVisitRow::key(hash('sha256', $browser));
}

/** The ID a browser is shown by. */
function visitorOf(string $browser): string
{
    return JourneyTimeline::visitorId(hash('sha256', $browser));
}

/**
 * A browser that landed at “day hour:minute” of November 2026 and did, so many
 * minutes apart, as many of the steps as told: on a visit as given, whose
 * other steps than the first are of post 7, and as the person given.
 *
 * @param  list<AnalyticsStep>  $did
 */
function cameAndDid(string $browser, string $at, array $did, int $apart = 1, array $visit = [], ?int $person = null): TrafficVisit
{
    $landed = CarbonImmutable::parse('2026-11-'.$at, 'UTC');
    $entry = analyticsVisit($browser, ['network_day' => $landed->toDateString(), 'arrived_at' => $landed, ...$visit]);

    foreach ($did as $turn => $step) {
        moment($person ?? browserKey($browser), $step, $landed->addMinutes($apart * $turn), ['visit_id' => $entry->id, 'session_id' => $entry->id, 'subject' => $turn === 0 ? 0 : 7]);
    }

    return $entry;
}

/** A member who signed up in the browser at the moment given, confirmed at once. */
function memberOf(string $browser, string $signedUpAt, array $attributes = []): User
{
    $hash = hash('sha256', $browser);
    $attribution = retentionAccount($signedUpAt, attributes: ['visitor_hash' => $hash, ...$attributes]);
    app(LinkAccountBrowserAction::class)->handle($attribution->user_id, $hash, CarbonImmutable::parse($signedUpAt));

    return $attribution->user;
}

/** The day a member did the things given on, as RecordUserActivityAction records it. */
function activeOn(User $member, string $day, array $did): void
{
    UserActivityDay::factory()->create(['user_id' => $member->id, 'day' => $day, 'voted' => false, ...array_fill_keys($did, true), 'first_at' => $day.' 09:00:00']);
}

/**
 * A member's new account, confirmed as it signed up at the moment given
 * unless the attributes say otherwise — credited to the visit and attempt
 * they give, none by default — that came back and voted on each day of its
 * life listed, as RecordUserActivityAction records it.
 *
 * @param  list<int>  $returns  the days of the account's life it came back on, day 0 the day it signed up
 */
function retentionAccount(string $signedUpAt, array $returns = [], array $attributes = [], ?User $user = null): AccountAttribution
{
    $user ??= User::factory()->create();
    $signedUp = CarbonImmutable::parse($signedUpAt, 'UTC');

    foreach ($returns as $day) {
        UserActivityDay::factory()->create([
            'user_id' => $user->id,
            'day' => $signedUp->addDays($day)->toDateString(),
            'day_number' => $day,
            'first_at' => $signedUp->addDays($day)->startOfDay()->addHours(9),
        ]);
    }

    return AccountAttribution::factory()->create([
        'user_id' => $user->id,
        'signed_up_at' => $signedUp,
        'confirmed_at' => $signedUp,
        'credited_visit_id' => null,
        'credited_attempt_id' => null,
        ...$attributes,
    ]);
}

/**
 * A member's journey from a moment on, as Analytics → Journeys reads it — of
 * Trust Your Taste, made unless another journey made it already: a
 * browser (a name, hashed) that came from Reddit to a game and finished it,
 * came back two days later through a paid click of ExoClick tests, was given
 * V7 of a period sharing V7 80% and V8 20%, finished again, reached the goal,
 * pressed Sign up and signed up with Google in the game — the click and the
 * attempt credited — opened two posts, came back on day 3 and voted
 * (activating) and on day 5 and commented.
 *
 * @return array{user: User, hash: string, game: Game, first: TrafficVisit, click: TrafficVisit, attempt: GameAttempt}
 */
function journeyAccount(CarbonImmutable $start, string $browser = 'journey-member'): array
{
    $hash = hash('sha256', $browser);
    $at = fn (int $days, string $time): CarbonImmutable => $start->addDays($days)->setTimeFromTimeString($time);
    $game = Game::query()->firstWhere('slug', 'trust-your-taste') ?? Game::factory()->create(['title' => 'Trust Your Taste', 'slug' => 'trust-your-taste']);
    $period = comparisonPeriod($game, [7 => 80, 8 => 20], $start->subDay()->toDateTimeString());
    $version = $period->versions->firstWhere('number', 7);
    $campaign = TrafficCampaign::factory()->create(['source_id' => TrafficSource::factory()->create(['name' => 'ExoClick tests'])->id, 'name' => 'Versus October Launch']);

    $first = analyticsVisit($browser, ['network_day' => $at(0, '19:42')->toDateString(), 'arrived_at' => $at(0, '19:42'), 'channel' => TrafficChannel::Referral, 'origin' => 'reddit.com',
        'source_key' => 'reddit:organic', 'landing_key' => 'games.play:'.$game->id.':'.$version->id, 'game_id' => $game->id, 'version_id' => $version->id, 'device' => 'mobile', 'country' => 'DE', 'city' => 'Hamburg']);
    $first->forceFill(['entry_visit_id' => $first->id])->save();
    $click = analyticsClick($browser, $campaign, ['network_day' => $at(2, '18:10')->toDateString(), 'arrived_at' => $at(2, '18:10'), 'creative_key' => 'video_03',
        'landing_key' => 'games.play:'.$game->id.':'.$version->id, 'game_id' => $game->id, 'version_id' => $version->id, 'device' => 'desktop', 'country' => 'DE', 'city' => 'Berlin']);
    // Opened #12 at 18:20 and voted on it at 18:22: the visit keeps the vote's moment.
    $click->forceFill(['entry_visit_id' => $click->id, 'votes' => 1, 'acted_at' => $at(2, '18:22')])->save();
    analyticsVisitPost($click, 12, ['views' => 2, 'voted' => true, 'first_at' => $at(2, '18:20')]);
    analyticsVisitPost($click, 15, ['first_at' => $at(2, '18:21')]);

    GameAttempt::factory()->completed()->create(['version_id' => $version->id, 'visitor_hash' => $hash, 'max_score' => 5, 'score' => 3, 'started_at' => $at(0, '19:43'), 'completed_at' => $at(0, '19:44'), 'last_activity_at' => $at(0, '19:44'), 'traffic_visit_id' => $first->id]);
    $assignment = GameAssignment::query()->forceCreate(['game_id' => $game->id, 'audience' => GameAudience::Anonymous, 'visitor_hash' => $hash, 'version_id' => $version->id, 'period_id' => $period->id, 'assigned_at' => $at(2, '18:10'), 'last_seen_at' => $at(2, '18:10')]);
    $attempt = GameAttempt::factory()->completed()->create(['version_id' => $version->id, 'assignment_id' => $assignment->id, 'visitor_hash' => $hash, 'max_score' => 5, 'score' => 4,
        'started_at' => $at(2, '18:11'), 'completed_at' => $at(2, '18:12'), 'last_activity_at' => $at(2, '18:12'), 'goal_reached_at' => $at(2, '18:12'), 'traffic_visit_id' => $click->id]);
    (new GameEvent)->forceFill(['game_id' => $game->id, 'version_id' => $version->id, 'attempt_id' => $attempt->id, 'assignment_id' => $assignment->id, 'audience' => GameAudience::Anonymous,
        'visitor_hash' => $hash, 'type' => GameEventType::RegistrationCtaClicked, 'provider' => 'register', 'occurred_at' => $at(2, '18:12')->addSeconds(30)])->save();

    $user = User::factory()->create();
    $attempt->forceFill(['user_id' => $user->id, 'account_outcome' => GameAccountOutcome::Registered, 'account_outcome_at' => $at(2, '18:13')])->save();
    AccountBrowser::factory()->create(['user_id' => $user->id, 'visitor_hash' => $hash, 'linked_at' => $at(2, '18:13')]);
    retentionAccount($at(2, '18:13')->toDateTimeString(), [], [
        'visitor_hash' => $hash, 'signup_method' => AccountSignupMethod::Google, 'signup_place' => AccountSignupPlace::Game,
        'credited_visit_id' => $click->id, 'credited_attempt_id' => $attempt->id, 'activated_at' => $at(5, '10:00'),
    ], $user);
    UserActivityDay::factory()->create(['user_id' => $user->id, 'day' => $at(5, '10:00')->toDateString(), 'day_number' => 3, 'voted' => true, 'commented' => false, 'posted' => false, 'played' => false, 'first_at' => $at(5, '10:00')]);
    UserActivityDay::factory()->create(['user_id' => $user->id, 'day' => $at(7, '09:00')->toDateString(), 'day_number' => 5, 'voted' => false, 'commented' => true, 'posted' => false, 'played' => false, 'first_at' => $at(7, '09:00')]);

    return ['user' => $user, 'hash' => $hash, 'game' => $game, 'first' => $first, 'click' => $click, 'attempt' => $attempt];
}

/**
 * A player no account has, from a moment on — of Swipe Challenge, made
 * unless another journey made it already: a browser (a name, hashed)
 * that came with nothing to name its source and left a game unfinished,
 * then came back from a shared result, finished, left an email — the
 * address given — and copied the link to the result.
 *
 * @return array{hash: string, game: Game, attempt: GameAttempt}
 */
function journeyPlayer(CarbonImmutable $start, string $browser = 'journey-player', string $email = 'player@example.com'): array
{
    $hash = hash('sha256', $browser);
    $game = Game::query()->firstWhere('slug', 'swipe-challenge') ?? Game::factory()->create(['title' => 'Swipe Challenge', 'slug' => 'swipe-challenge']);
    $version = GameVersion::query()->where('game_id', $game->id)->where('number', 3)->first() ?? GameVersion::factory()->create(['game_id' => $game->id, 'number' => 3]);

    $direct = analyticsVisit($browser, ['network_day' => $start->toDateString(), 'arrived_at' => $start, 'landing_key' => 'games.play:'.$game->id, 'game_id' => $game->id, 'device' => 'mobile']);
    $direct->forceFill(['entry_visit_id' => $direct->id])->save();
    GameAttempt::factory()->create(['version_id' => $version->id, 'visitor_hash' => $hash, 'rounds_answered' => 2, 'started_at' => $start->addMinute(), 'last_activity_at' => $start->addMinutes(2)]);

    $back = $start->addDays(3);
    $shared = analyticsVisit($browser, ['network_day' => $back->toDateString(), 'arrived_at' => $back, 'channel' => TrafficChannel::Shared, 'source_key' => 'shared', 'landing_key' => 'games.result:'.$game->id, 'game_id' => $game->id, 'device' => 'mobile', 'country' => 'BG', 'city' => 'Sofia']);
    $shared->forceFill(['entry_visit_id' => $shared->id])->save();
    $attempt = GameAttempt::factory()->completed()->create(['version_id' => $version->id, 'visitor_hash' => $hash, 'started_at' => $back->addMinute(), 'completed_at' => $back->addMinutes(2), 'last_activity_at' => $back->addMinutes(2), 'traffic_visit_id' => $shared->id]);
    GameEmailCapture::query()->forceCreate(['attempt_id' => $attempt->id, 'game_id' => $game->id, 'email' => $email, 'captured_at' => $back->addMinutes(3)]);
    (new GameEvent)->forceFill(['game_id' => $game->id, 'version_id' => $version->id, 'attempt_id' => $attempt->id, 'audience' => GameAudience::Anonymous,
        'visitor_hash' => $hash, 'type' => GameEventType::ShareClicked, 'provider' => 'copy_link', 'occurred_at' => $back->addMinutes(4)])->save();

    return ['hash' => $hash, 'game' => $game, 'attempt' => $attempt];
}

/**
 * What a network billing by the impression reported for one of a source's
 * days, as its sync stores it: so many impressions for an amount, from the
 * API — of the campaign, site, zone or origin the attributes give.
 */
function paidImpressions(TrafficSource $source, string $day, int $impressions, string $amount, array $attributes = []): TrafficSpendDay
{
    return TrafficSpendDay::factory()->create([
        'source_id' => $source->id,
        'network_day' => $day,
        'origin' => TrafficSpendOrigin::Api,
        'amount' => $amount,
        'reported_impressions' => $impressions,
        ...$attributes,
    ]);
}

/** What a network's API reported of a source's day for one country, of the campaign and site the attributes give. */
function paidImpressionsIn(string $country, TrafficSource $source, string $day, int $impressions, string $amount, array $attributes = []): TrafficSpendDayCountry
{
    return TrafficSpendDayCountry::factory()->create([
        'source_id' => $source->id,
        'network_day' => $day,
        'country' => $country,
        'impressions' => $impressions,
        'amount' => $amount,
        ...$attributes,
    ]);
}

/**
 * So many paid visits of a source's day, arrived at 10:00 UTC — the first so
 * many of them opening the page, and the first so many starting the game —
 * of the campaign, site or zone the attributes give.
 */
function reachedVisits(TrafficSource $source, string $day, int $visits, int $opened = 0, int $started = 0, array $attributes = [], int $seen = 0, int $engaged = 0, int $measured = 0): void
{
    TrafficVisit::factory()->count($visits)->sequence(fn ($sequence): array => [
        'opened_at' => $sequence->index < $opened ? $day.' 10:01:00' : null,
        'started_at' => $sequence->index < $started ? $day.' 10:02:00' : null,
        'measured_at' => $sequence->index < max($measured, $seen, $engaged) ? $day.' 10:01:03' : null,
        'seen_at' => $sequence->index < $seen ? $day.' 10:01:03' : null,
        'engaged_at' => $sequence->index < $engaged ? $day.' 10:01:05' : null,
    ])->create(['source_id' => $source->id, 'network_day' => $day, 'arrived_at' => $day.' 10:00:00', ...$attributes]);
}

/**
 * The migration that copies what Retention reads of the visit and attempt
 * an account is credited to onto its attribution, and fills the copies for
 * the attributions before it.
 */
function accountCreditedKeysMigration(): object
{
    return require database_path('migrations/2026_11_22_120000_add_credited_keys_to_account_attributions_table.php');
}

/**
 * A video post waiting for its media, whose asset is now in $status — a GIF
 * with MediaType::Animation — with the post's own $attributes on top.
 *
 * @return array{0: Post, 1: MediaAsset}
 */
function draftVideoPost(User $author, MediaStatus $status, MediaType $type = MediaType::Video, array $attributes = []): array
{
    $asset = MediaAsset::factory()->create([
        'owner_user_id' => $author->id,
        'media_type' => $type,
        'status' => $status,
    ]);
    $post = Post::factory()->for($author)->create([
        'status' => PostStatus::Draft,
        'published_at' => null,
        'image_asset_id' => $asset->id,
        ...$attributes,
    ]);

    return [$post, $asset];
}

/**
 * Classifiers bound and configured, in order, under $binding => [classifier,
 * mode] — or [classifier, mode, true] for one that cascades (asked only while
 * the active ones before it have not made the asset NSFW).
 *
 * @param  array<string, array{0: MediaContentClassifier, 1: string, 2?: bool}>  $classifiers
 */
function configureClassifiers(array $classifiers): void
{
    $entries = [];

    foreach ($classifiers as $binding => $entry) {
        app()->instance($binding, $entry[0]);
        $entries[] = ['classifier' => $binding, 'mode' => $entry[1], ...(($entry[2] ?? false) ? ['cascade' => true] : [])];
    }

    config(['media.classification.classifiers' => $entries]);
}

/**
 * A content classifier answering $scores for every asset, or failing with
 * $failure, and counting the frames it was shown — for the tests of
 * recording and queueing classifications.
 */
function standInClassifier(array $scores = [], ?Throwable $failure = null, string $name = 'stand-in'): MediaContentClassifier
{
    return new class($scores, $failure, $name) implements MediaContentClassifier
    {
        /** @var list<int> how many frames each call was shown */
        public array $shown = [];

        /** @var array<string, bool> each frame's file, and whether it was there when shown */
        public array $files = [];

        public function __construct(private array $scores, private ?Throwable $failure, private string $name) {}

        public function name(): string
        {
            return $this->name;
        }

        public function modelVersion(): ?string
        {
            return 'v1';
        }

        public function classify(ClassificationInput $input): ClassificationResult
        {
            $this->shown[] = count($input->frames);

            foreach ($input->frames as $frame) {
                $this->files[$frame->path] = is_file($frame->path);
            }

            if ($this->failure !== null) {
                throw $this->failure;
            }

            return new ClassificationResult($this->scores, [['at_ms' => 2000, 'scores' => $this->scores]], ['label' => 'Explicit'], 85, 1000);
        }
    };
}

/**
 * Settings → Guest votes switched on, with any of its other settings: guests and unconfirmed accounts then vote,
 * and their votes wait for an account (docs/architecture/guest-votes.md).
 *
 * @param  array<string, mixed>  $settings
 */
function turnGuestVotesOn(array $settings = []): void
{
    $row = ProjectSettings::query()->find(1) ?? ProjectSettings::factory()->create();
    $row->update(['guest_votes' => array_merge(['enabled' => true], $settings)]);
    app(ProjectSettingsManager::class)->flush();
}

/** A guest's browser for the waiting votes: its visitor cookie on the next requests, and the hash it is kept by. */
function asGuestBrowser(string $token = 'GuestBrowserToken00000000000000000000001'): string
{
    test()->withCookie((string) config('games.visitor_cookie.name'), $token);
    request()->cookies->set((string) config('games.visitor_cookie.name'), $token);

    return hash('sha256', $token);
}

/**
 * A vote waiting for an account, kept under this owner (WaitingVoter): a vote up on the post unless the attributes
 * say otherwise.
 *
 * @param  array<string, mixed>  $attributes
 */
function makeWaitingVote(string $owner, Post $post, array $attributes = []): WaitingVote
{
    return WaitingVote::query()->forceCreate([
        'owner' => $owner,
        'browser_hash' => str_repeat('c', 64),
        'post_id' => $post->id,
        'target' => WaitingVote::TARGET_POST,
        'vote_type' => VoteType::Up,
        ...$attributes,
    ]);
}

/**
 * The signals a person has Engagement facts of, each once, sorted: a member by their account, or a guest's browser
 * by its owner key (`b:` and the hash).
 *
 * @return list<string>
 */
function engagementSignalsOf(User|string $owner): array
{
    $key = $owner instanceof User ? EngagementFact::ownerOfUser((int) $owner->id) : $owner;

    return EngagementFact::query()->where('owner', $key)->pluck('signal')
        ->map(fn (EngagementSignal $signal): string => $signal->value)->unique()->sort()->values()->all();
}

/**
 * Whether an Engagement change was refused because whoever asked may not make
 * it — not for another reason a change can be refused.
 */
function refusedEngagementChangeAsNotAllowed(callable $change): bool
{
    try {
        $change();
    } catch (CannotManageEngagementException $exception) {
        return $exception->isNotAllowed();
    }

    return false;
}

/** A member's Engagement fact, written at once as a job or a test writes one (RecordEngagementFactAction::forMember()). */
function engagementFact(User $user, EngagementSignal $signal, EngagementSubject $subject, string $at = '2026-12-10 10:00:00', ?int $value = null, array $filters = []): bool
{
    return app(RecordEngagementFactAction::class)->forMember($user, $signal, $subject, CarbonImmutable::parse($at), $value, $filters);
}

/**
 * Makes the default cache a store that loses one kind of write without a word — `put` or `forever` — as a file or
 * memcached store can. The store is returned: its `$loses` set to another write, or to null, changes what it loses.
 */
function cacheLosingWrites(?string $write): ArrayStore
{
    $store = new class extends ArrayStore
    {
        public ?string $loses = null;

        public function put($key, $value, $seconds)
        {
            return $this->loses !== 'put' && parent::put($key, $value, $seconds);
        }

        public function forever($key, $value)
        {
            return $this->loses !== 'forever' && parent::put($key, $value, 0);
        }
    };
    $store->loses = $write;
    Cache::extend('losing', fn () => Cache::repository($store));
    config(['cache.stores.losing' => ['driver' => 'losing']]);
    Cache::setDefaultDriver('losing');

    return $store;
}

/** A guest's Engagement fact, kept under their browser (RecordEngagementFactAction::forGuest()). */
function guestFact(string $browser, EngagementSignal $signal, EngagementSubject $subject, string $at = '2026-12-10 10:00:00', array $filters = ['game' => 'eagle-eye']): bool
{
    return app(RecordEngagementFactAction::class)->forGuest($browser, $signal, $subject, CarbonImmutable::parse($at), null, $filters);
}

/** The site's level at a position, as stored (the `site` ladder is the only one). */
function siteLevelStep(int $position): EngagementLadderStep
{
    return EngagementLadderStep::query()->where('position', $position)->sole();
}

/** The XP rule of a signal, as stored. */
function xpRule(string $signal): EngagementXpRule
{
    return EngagementXpRule::query()->where('signal', $signal)->sole();
}

/** A condition of the given rows, as an editor or a medal stores it. */
function engagementCondition(array $rows, string $match = 'all'): EngagementCondition
{
    return EngagementCondition::fromArray(['match' => $match, 'rows' => $rows]);
}

/** A task row of a quest's or a challenge's condition, as stored. */
function taskRow(string $signal, int $value, array $period = ['type' => 'today'], string $count = 'count', string $op = 'gte'): array
{
    return ['signal' => $signal, 'count' => $count, 'op' => $op, 'value' => $value, 'period' => $period];
}

/** A member's vote on a post, as an Engagement fact. */
function voteFor(User $member, int $post, string $at = '2026-12-10 10:00:00'): void
{
    engagementFact($member, EngagementSignal::VoteCast, EngagementSubject::post($post), $at);
}

/** A live challenge taking entries this December: two votes in a member's days in it, for 100 XP. */
function liveChallenge(array $more = []): EngagementChallenge
{
    static $made = 0;
    $made++;

    return EngagementChallenge::query()->create([
        'key' => "challenge-{$made}",
        'name' => "Challenge {$made}",
        'status' => EngagementChallenge::LIVE,
        'opens_at' => '2026-12-01 00:00:00',
        'closes_at' => '2026-12-31 00:00:00',
        'days' => 7,
        'audience' => ['who' => EngagementChallenge::EVERYONE, 'countries' => []],
        'tasks' => ['match' => 'all', 'rows' => [taskRow('vote.cast', 2, ['type' => 'joined'])]],
        'rewards' => [['type' => 'xp', 'xp' => 100]],
        'prizes' => 0,
        ...$more,
    ]);
}

/**
 * Delegates every call to a real MediaStorage except deleteIfExists(), which
 * throws for one specific path — shared by the media tests that simulate "this exact file's
 * delete failed for a real storage reason" (variant vs master) without
 * mocking the whole interface per scenario.
 */
final class SelectiveDeleteFailureStorage implements MediaStorage
{
    public function __construct(
        private readonly MediaStorage $real,
        private readonly string $failingPath,
    ) {}

    public function storeNormalized(NormalizedImage $image, MediaStoreRequest $request, ?string $originalFilename): StoredMedia
    {
        return $this->real->storeNormalized($image, $request, $originalFilename);
    }

    public function putContents(MediaLocation $location, string $contents, MediaVisibility $visibility): void
    {
        $this->real->putContents($location, $contents, $visibility);
    }

    public function putFile(MediaLocation $location, string $localPath, MediaVisibility $visibility): void
    {
        $this->real->putFile($location, $localPath, $visibility);
    }

    public function copyToFile(MediaLocation $location, string $localPath): void
    {
        $this->real->copyToFile($location, $localPath);
    }

    public function exists(MediaLocation $location): bool
    {
        return $this->real->exists($location);
    }

    public function size(MediaLocation $location): int
    {
        return $this->real->size($location);
    }

    public function readStream(MediaLocation $location)
    {
        return $this->real->readStream($location);
    }

    public function delete(MediaLocation $location): void
    {
        $this->real->delete($location);
    }

    public function deleteIfExists(MediaLocation $location): void
    {
        if ($location->path === $this->failingPath) {
            throw new RuntimeException('Simulated storage failure.');
        }

        $this->real->deleteIfExists($location);
    }

    public function allFiles(string $disk, string $directory): array
    {
        return $this->real->allFiles($disk, $directory);
    }

    public function lastModified(MediaLocation $location): int
    {
        return $this->real->lastModified($location);
    }
}

/**
 * How many of these queries read the table — as a select's own table or a subquery's — whatever quotes the engine
 * puts around its name: PostgreSQL's and SQLite's double quotes, MariaDB's backticks.
 *
 * @param  list<string>  $sql
 */
function readsOf(array $sql, string $table): int
{
    return count(array_filter($sql, fn (string $query): bool => preg_match('/^select\b.*\bfrom\s*[`"]?'.preg_quote($table, '/').'[`"]?(?:[\s,)]|$)/is', $query) === 1));
}

/**
 * The SQL a page's second drawing runs, in order: measured warm, as most pages are drawn — the menus' and the
 * settings' caches filled by the first, and the settings read, since a picture's address comes from them.
 *
 * @return list<string>
 */
function warmPageSql(string $url, ?User $viewer = null): array
{
    if ($viewer !== null) {
        test()->actingAs($viewer);
    }

    test()->get($url)->assertOk();
    app(ProjectSettingsManager::class)->current();

    DB::flushQueryLog();
    DB::enableQueryLog();
    test()->get($url)->assertOk();
    DB::disableQueryLog();

    return array_map(fn (array $query): string => $query['query'], DB::getQueryLog());
}

/**
 * Another version of the draft's game, of so many rounds, published from a
 * content set of its own with the same flow.
 *
 * @param  array{admin: User, game: Game, set: GameContentSet, flow: GameFlow}  $draft
 */
function versionOfRounds(array $draft, int $rounds): GameVersion
{
    $set = publishableGameDraft($rounds, $draft['admin'])['set'];
    $set->forceFill(['game_id' => $draft['game']->id])->save();

    return app(PublishGameVersionAction::class)->handle($draft['admin'], $draft['game']->fresh(), $set->id, $draft['flow']->id);
}

/**
 * A play of the version by a guest (their browser by a name) or a member,
 * begun at a moment: the first so many rounds answered, one a second, the
 * result got to a second after, and what it did, each so many seconds after
 * the result — or before it —: an event, or an event and where it led or what
 * it was of.
 *
 * @param  array<int, GameEventType|array{0: GameEventType, 1: string}>  $did
 */
function gamePlay(GameVersion $version, string|User $who, CarbonImmutable $at, int $answered = 0, bool $saw = false, array $did = []): GameAttempt
{
    $guest = $who instanceof User
        ? ['audience' => GameAudience::Authenticated, 'user_id' => $who->id, 'visitor_hash' => null]
        : ['audience' => GameAudience::Anonymous, 'user_id' => null, 'visitor_hash' => hash('sha256', $who)];
    $attempt = GameAttempt::factory()->create(['version_id' => $version->id, ...$guest, 'started_at' => $at, 'last_activity_at' => $at]);
    $event = fn (GameEventType $type, CarbonImmutable $when, ?string $where = null) => (new GameEvent)->forceFill([
        'game_id' => $version->game_id, 'version_id' => $version->id, 'attempt_id' => $attempt->id, ...$guest, 'type' => $type, 'step_type' => $where, 'occurred_at' => $when,
    ])->save();

    $event(GameEventType::Started, $at);

    foreach (range(0, $answered) as $round) {
        $round === $answered ?: GameAnswer::query()->forceCreate([
            'attempt_id' => $attempt->id, 'round_index' => $round, 'round_key' => "r{$round}", 'option_position' => 0, 'outcome' => 'correct', 'points' => 1, 'answered_at' => $at->addSeconds($round + 1),
        ]);
    }

    $seenAt = $at->addSeconds($answered + 1);
    $did += $saw ? [0 => [GameEventType::ResultViewed, GameFlowStepType::FullResult->value]] : [];
    ksort($did);

    foreach ($did as $after => $act) {
        [$type, $where] = is_array($act) ? $act : [$act, null];
        $event($type, $seenAt->addSeconds($after), $where);
    }

    return $attempt;
}

/**
 * So many people who start the version at a moment — at 10:00 of 10 November
 * 2026 where none is given —, so many of whom answer each of its rounds in
 * turn, a minute apart, the last of them seeing the result.
 *
 * @param  list<int>  $answered
 */
function wentThrough(GameVersion $version, string $name, int $started, array $answered, ?CarbonImmutable $at = null): void
{
    $at ??= CarbonImmutable::parse('2026-11-10 10:00', 'UTC');
    $of = ['subject' => $version->game_id, 'version_id' => $version->id];

    for ($person = 1; $person <= $started; $person++) {
        moment(browserKey($name.$person), AnalyticsStep::GameStarted, $at, $of);

        foreach ($answered as $index => $people) {
            if ($person <= $people) {
                moment(browserKey($name.$person), AnalyticsStep::RoundAnswered, $at->addMinutes($index + 1), [...$of, 'detail' => (string) ($index + 1)]);
            }
        }

        if ($person <= (array_last($answered) ?? 0)) {
            moment(browserKey($name.$person), AnalyticsStep::ResultSeen, $at->addMinutes(count($answered) + 1), [...$of, 'detail' => 's3']);
        }
    }
}
