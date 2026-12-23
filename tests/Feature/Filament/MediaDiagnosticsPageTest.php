<?php

use App\Enums\MediaAuditIssueType;
use App\Enums\MediaAuditRunStatus;
use App\Enums\MediaHealthStatus;
use App\Enums\MediaStatus;
use App\Enums\MediaType;
use App\Filament\Pages\MediaDiagnosticsPage;
use App\Jobs\GenerateMediaVariantsJob;
use App\Jobs\RunMediaAuditJob;
use App\Models\MediaAsset;
use App\Models\MediaAuditIssue;
use App\Models\MediaAuditRun;
use App\Models\MediaVariant;
use App\Models\Post;
use App\Models\StudioPlan;
use App\Models\User;
use App\Services\Media\MediaStorage;
use App\Support\Settings\ProjectSettingsManager;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('public');
    // The orphan scan reads the private disk's originals too: never this machine's real files.
    Storage::fake('local');
});

// --- Authorization ---------------------------------------------------------

it('allows an admin to access the media diagnostics page', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->get('/admin/media-diagnostics')->assertOk();
});

it('denies a non-admin (regular user) access to the media diagnostics page', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/admin/media-diagnostics')->assertForbidden();
});

it('denies a moderator access to the media diagnostics page', function () {
    $moderator = User::factory()->moderator()->create();

    $this->actingAs($moderator)->get('/admin/media-diagnostics')->assertForbidden();
});

it('redirects a guest to the login page', function () {
    $this->get('/admin/media-diagnostics')->assertRedirect(route('filament.admin.auth.login'));
});

it('counts the missing masters of the last completed audit in the sidebar, as critical', function () {
    expect(MediaDiagnosticsPage::getNavigationBadge())->toBeNull();

    MediaAuditRun::factory()->create(['completed_at' => now()->subDay(), 'missing_masters' => 5]);
    MediaAuditRun::factory()->create(['completed_at' => now(), 'missing_masters' => 2]);
    MediaAuditRun::factory()->running()->create(['missing_masters' => 9]);

    expect(MediaDiagnosticsPage::getNavigationBadge())->toBe('2')
        ->and(MediaDiagnosticsPage::getNavigationBadgeColor())->toBe('danger');

    MediaAuditRun::factory()->create(['completed_at' => now()->addMinute(), 'missing_masters' => 0]);

    expect(MediaDiagnosticsPage::getNavigationBadge())->toBeNull();
});

// regenerateVariants()/retryFailedMediaJob() are public Livewire methods,
// reachable independently of the page's own row-action wiring. Filament's
// own mount/hydrate lifecycle already re-checks canAccess() on every
// request to this component (confirmed separately: a moderator can't even
// obtain a working mounted instance via Livewire::test() to begin with —
// mounting itself aborts for them), which is why these are tested as
// direct method calls against a resolved page instance rather than through
// Livewire::test()->call(): that's what actually isolates and proves the
// Gate::authorize() guard inside each method, independent of whatever
// Filament's own mount-time protection does or doesn't do for a given
// testing pathway.
it('forbids a moderator from calling regenerateVariants directly, and dispatches no job', function () {
    Queue::fake();
    $moderator = User::factory()->moderator()->create();
    $this->actingAs($moderator);
    $asset = MediaAsset::factory()->postImage()->create();

    expect(fn () => app(MediaDiagnosticsPage::class)->regenerateVariants($asset->id, false))
        ->toThrow(AuthorizationException::class);

    Queue::assertNotPushed(GenerateMediaVariantsJob::class);
});

it('forbids a regular user from calling regenerateVariants directly, and dispatches no job', function () {
    Queue::fake();
    $user = User::factory()->create();
    $this->actingAs($user);
    $asset = MediaAsset::factory()->postImage()->create();

    expect(fn () => app(MediaDiagnosticsPage::class)->regenerateVariants($asset->id, false))
        ->toThrow(AuthorizationException::class);

    Queue::assertNotPushed(GenerateMediaVariantsJob::class);
});

it('forbids a moderator from calling retryFailedMediaJob directly, and dispatches no job', function () {
    Queue::fake();
    $moderator = User::factory()->moderator()->create();
    $this->actingAs($moderator);

    expect(fn () => app(MediaDiagnosticsPage::class)->retryFailedMediaJob(999))
        ->toThrow(AuthorizationException::class);

    Queue::assertNotPushed(GenerateMediaVariantsJob::class);
});

it('forbids a regular user from calling retryFailedMediaJob directly, and dispatches no job', function () {
    Queue::fake();
    $user = User::factory()->create();
    $this->actingAs($user);

    expect(fn () => app(MediaDiagnosticsPage::class)->retryFailedMediaJob(999))
        ->toThrow(AuthorizationException::class);

    Queue::assertNotPushed(GenerateMediaVariantsJob::class);
});

it('allows an admin to call regenerateVariants and retryFailedMediaJob directly', function () {
    Queue::fake();
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);
    $asset = MediaAsset::factory()->postImage()->create();

    app(MediaDiagnosticsPage::class)->regenerateVariants($asset->id, false);
    app(MediaDiagnosticsPage::class)->retryFailedMediaJob($asset->id);

    Queue::assertPushed(GenerateMediaVariantsJob::class, 2);
});

// --- Health overview / no-filesystem-scan-on-load ---------------------------

it('computes totals from aggregate SQL, never scanning the filesystem, and shows an unknown health status before any audit has run', function () {
    $admin = User::factory()->admin()->create();
    $asset = MediaAsset::factory()->postImage()->create();

    $page = Livewire::actingAs($admin)->test(MediaDiagnosticsPage::class);
    $page->assertOk();

    expect($page->instance()->totals()['total_assets'])->toBe(1);
    expect($page->instance()->health())->toBe(MediaHealthStatus::Unknown);
});

it('counts the videos and GIFs still processing past the per-author window, and flags any', function () {
    $this->freezeTime();
    config(['uploads.videos.processing_window_minutes' => 30]);
    $admin = User::factory()->admin()->create();
    $processing = fn (MediaType $type, int $minutesAgo, MediaStatus $status = MediaStatus::Processing) => MediaAsset::factory()->create(['media_type' => $type, 'status' => $status, 'created_at' => now()->subMinutes($minutesAgo)]);

    $stuckTile = fn ($page): array => collect($page->viewData('tiles'))->firstWhere('label', 'Videos stuck processing');

    $page = Livewire::actingAs($admin)->test(MediaDiagnosticsPage::class);
    expect($page->instance()->totals()['stuck_videos'])->toBe(0)
        ->and($stuckTile($page))->toMatchArray(['value' => '0', 'badge' => null]);

    $processing(MediaType::Video, 31);
    $processing(MediaType::Animation, 30);
    // Not yet past the window, a picture, or settled: not stuck.
    $processing(MediaType::Video, 29);
    $processing(MediaType::Image, 90);
    $processing(MediaType::Video, 90, MediaStatus::Ready);
    $processing(MediaType::Video, 90, MediaStatus::Failed);

    $page = Livewire::actingAs($admin)->test(MediaDiagnosticsPage::class);
    expect($page->instance()->totals()['stuck_videos'])->toBe(2)
        ->and($stuckTile($page))->toMatchArray(['value' => '2', 'badge' => ['label' => 'Warning', 'tone' => 'warning']]);

    config(['uploads.videos.processing_window_minutes' => 120]);
    expect(Livewire::actingAs($admin)->test(MediaDiagnosticsPage::class)->instance()->totals()['stuck_videos'])->toBe(0);
});

it('does not issue a filesystem existence check while rendering the page', function () {
    // Media storage that answers nothing: a render that asked it anything,
    // exists() per row among others, fails here. The query count below
    // keeps the render to aggregate queries too.
    app()->instance(MediaStorage::class, Mockery::mock(MediaStorage::class));
    $admin = User::factory()->admin()->create();
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });
    $render = function () use ($admin, &$queries): int {
        $queries = 0;
        Livewire::actingAs($admin)->test(MediaDiagnosticsPage::class)->assertOk();

        return $queries;
    };

    MediaAsset::factory()->postImage()->create(['path' => 'media/post-images/0.jpg']);
    // The settings are read once a request, which the two renders of a test share.
    app(ProjectSettingsManager::class)->current();
    $withOne = $render();

    foreach (range(1, 20) as $i) {
        MediaAsset::factory()->postImage()->create(['path' => "media/post-images/{$i}.jpg"]);
    }

    // Aggregate and count queries only: twenty more assets ask nothing more.
    expect($render())->toBe($withOne);
});

it('memoizes lastAuditRun() so it and lastAuditIssuesCount() only query once between them and always agree on which run is "last"', function () {
    $run = MediaAuditRun::factory()->create([
        'status' => MediaAuditRunStatus::Completed,
        'completed_at' => now(),
    ]);
    MediaAuditIssue::factory()->count(3)->create(['media_audit_run_id' => $run->id]);

    $page = app(MediaDiagnosticsPage::class);

    $queryCount = 0;
    DB::listen(function () use (&$queryCount): void {
        $queryCount++;
    });

    $first = $page->lastAuditRun();
    $second = $page->lastAuditRun();
    $issuesCount = $page->lastAuditIssuesCount();

    // Without memoization, a run completing between these calls could make
    // the "Last audit" panel (lastAuditRun()) and the issue count
    // (lastAuditIssuesCount(), which calls lastAuditRun() again internally)
    // describe two different runs. One query total proves both read the
    // same cached result instead.
    expect($queryCount)->toBe(1)
        ->and($first)->toBe($second)
        ->and($issuesCount)->toBe(3);
});

// --- Run full audit / refresh -----------------------------------------------

it('dispatches a full audit from the top bar and persists a MediaAuditRun', function () {
    $admin = User::factory()->admin()->create();

    Livewire::actingAs($admin)
        ->test(MediaDiagnosticsPage::class)
        ->dispatch('run-media-audit')
        ->assertOk()
        ->assertDispatched('rg-admin-toast', message: 'Full audit dispatched', tone: 'success');

    expect(MediaAuditRun::count())->toBe(1);
});

it('dispatches no second audit while one is already running, and says so', function () {
    Queue::fake();
    $admin = User::factory()->admin()->create();
    MediaAuditRun::factory()->running()->create(['started_at' => now()]);

    Livewire::actingAs($admin)
        ->test(MediaDiagnosticsPage::class)
        ->assertSee('A full audit is running')
        ->dispatch('run-media-audit')
        ->assertDispatched('rg-admin-toast', message: 'A full audit is already running', tone: 'info');

    Queue::assertNotPushed(RunMediaAuditJob::class);
});

it('treats a stale running run older than the lock ttl as not blocking a new audit', function () {
    Queue::fake();
    $admin = User::factory()->admin()->create();
    MediaAuditRun::factory()->running()->create(['started_at' => now()->subDays(2)]);

    Livewire::actingAs($admin)
        ->test(MediaDiagnosticsPage::class)
        ->dispatch('run-media-audit');

    Queue::assertPushed(RunMediaAuditJob::class);
});

it('still sees a run as running while the job holds its lock, however short the configured ttl', function () {
    Queue::fake();
    // Shorter than any run may take; the job holds its lock for at least
    // its own timeout regardless.
    config(['media.diagnostics.audit_lock.ttl_seconds' => 60]);
    $admin = User::factory()->admin()->create();
    MediaAuditRun::factory()->running()->create(['started_at' => now()->subMinutes(10)]);

    Livewire::actingAs($admin)
        ->test(MediaDiagnosticsPage::class)
        ->assertSee('A full audit is running')
        ->dispatch('run-media-audit')
        ->assertDispatched('rg-admin-toast', message: 'A full audit is already running', tone: 'info');

    Queue::assertNotPushed(RunMediaAuditJob::class);
});

it('reads the newest of two runs started in the same second by the order they were made', function () {
    $admin = User::factory()->admin()->create();
    $at = now()->startOfSecond();
    MediaAuditRun::factory()->create(['started_at' => $at, 'completed_at' => $at]);
    $newer = MediaAuditRun::factory()->create(['started_at' => $at, 'completed_at' => $at]);

    $page = Livewire::actingAs($admin)->test(MediaDiagnosticsPage::class);

    expect($page->instance()->lastAuditRun()->id)->toBe($newer->id)
        ->and($page->instance()->recentRuns()->first()->id)->toBe($newer->id);
});

it('reads everything again on Refresh, and answers with the time it did', function () {
    // One instant for the page and the assertion: a minute turning over
    // between the two would read as a different time.
    $this->freezeTime();
    $admin = User::factory()->admin()->create();
    $page = Livewire::actingAs($admin)->test(MediaDiagnosticsPage::class)->assertSee('Unknown');

    MediaAuditRun::factory()->create(['completed_at' => now()]);

    $page->dispatch('refresh-media-diagnostics')
        ->assertDispatched('rg-admin-media-refreshed', at: now()->format('H:i'))
        ->assertSee('Healthy');
});

it('puts Refresh and Run full audit in the top bar', function () {
    $this->actingAs(User::factory()->admin()->create())
        ->get('/admin/media-diagnostics')
        ->assertOk()
        ->assertSeeInOrder(['$dispatch(&#039;refresh-media-diagnostics&#039;)', 'Refresh', '$dispatch(&#039;run-media-audit&#039;)', 'Run full audit'], false);
});

// --- Overview and issues: data scoping, filters, search, pages ----------------

it('shows issues from the latest completed run only, not from an older one', function () {
    $admin = User::factory()->admin()->create();

    $oldRun = MediaAuditRun::factory()->create(['completed_at' => now()->subDay()]);
    $oldIssue = MediaAuditIssue::factory()->ofType(MediaAuditIssueType::MissingMasterFile)->create(['media_audit_run_id' => $oldRun->id]);

    $newRun = MediaAuditRun::factory()->create(['completed_at' => now()]);
    $newIssue = MediaAuditIssue::factory()->ofType(MediaAuditIssueType::MissingMasterFile)->create(['media_audit_run_id' => $newRun->id]);

    $page = Livewire::actingAs($admin)->test(MediaDiagnosticsPage::class);

    expect(listedRow($page, $newIssue))->not->toBeNull()
        ->and(listedRow($page, $oldIssue))->toBeNull();
});

it('narrows the issues to a severity and to an issue type, each counted, from the address', function () {
    $admin = User::factory()->admin()->create();
    $run = MediaAuditRun::factory()->create(['completed_at' => now()]);
    $critical = MediaAuditIssue::factory()->ofType(MediaAuditIssueType::MissingMasterFile)->create(['media_audit_run_id' => $run->id]);
    $info = MediaAuditIssue::factory()->ofType(MediaAuditIssueType::PurgeableAsset)->create(['media_audit_run_id' => $run->id]);

    $page = Livewire::actingAs($admin)->test(MediaDiagnosticsPage::class)->set('severity', 'critical');

    expect(listedRow($page, $critical))->not->toBeNull()
        ->and(listedRow($page, $info))->toBeNull()
        ->and(collect($page->viewData('severities'))->firstWhere('value', 'critical')['count'])->toBe('1');

    $page = Livewire::actingAs($admin)
        ->withQueryParams(['type' => MediaAuditIssueType::PurgeableAsset->value])
        ->test(MediaDiagnosticsPage::class);

    expect(listedRow($page, $info))->not->toBeNull()
        ->and(listedRow($page, $critical))->toBeNull();
});

it('reads a severity or a type the page does not offer as every one', function () {
    $admin = User::factory()->admin()->create();

    Livewire::actingAs($admin)
        ->withQueryParams(['severity' => 'catastrophic', 'type' => ['x'], 'page' => 'abc'])
        ->test(MediaDiagnosticsPage::class)
        ->assertSet('severity', '')
        ->assertSet('type', '')
        ->assertSet('pageNumber', 1);
});

it('narrows the issues to what a figure in the overview counts', function () {
    $admin = User::factory()->admin()->create();
    $run = MediaAuditRun::factory()->create(['completed_at' => now(), 'missing_masters' => 1]);
    $missing = MediaAuditIssue::factory()->ofType(MediaAuditIssueType::MissingMasterFile)->create(['media_audit_run_id' => $run->id]);
    $orphan = MediaAuditIssue::factory()->ofType(MediaAuditIssueType::PhysicalOrphanCandidate)->create(['media_audit_run_id' => $run->id]);

    $page = Livewire::actingAs($admin)->test(MediaDiagnosticsPage::class);
    $tile = collect($page->viewData('tiles'))->firstWhere('label', 'Missing masters');

    expect($tile['value'])->toBe('1')
        ->and($tile['badge'])->toBe(['label' => 'Critical', 'tone' => 'danger'])
        ->and(collect($page->viewData('tiles'))->firstWhere('label', 'Total assets')['filter'])->toBeNull();

    $page->call('showIssues', $tile['filter']['severity'], $tile['filter']['type'])
        ->assertSet('type', MediaAuditIssueType::MissingMasterFile->value);

    expect(listedRow($page, $missing))->not->toBeNull()
        ->and(listedRow($page, $orphan))->toBeNull();

    $page->call('clearFilters')->assertSet('type', '');
});

it('searches the issues by asset id', function () {
    $admin = User::factory()->admin()->create();
    $run = MediaAuditRun::factory()->create(['completed_at' => now()]);
    $asset = MediaAsset::factory()->postImage()->create();
    $matching = MediaAuditIssue::factory()->ofType(MediaAuditIssueType::MissingMasterFile)->create([
        'media_audit_run_id' => $run->id,
        'media_asset_id' => $asset->id,
    ]);
    $other = MediaAuditIssue::factory()->ofType(MediaAuditIssueType::MissingMasterFile)->create([
        'media_audit_run_id' => $run->id,
        'media_asset_id' => $asset->id + 999,
    ]);

    $page = Livewire::actingAs($admin)->test(MediaDiagnosticsPage::class)->set('q', '#'.$asset->id);

    expect(listedRow($page, $matching))->not->toBeNull()
        ->and(listedRow($page, $other))->toBeNull();

    $page->set('q', 'nothing-like-this')->assertSee('No issues match these filters');
});

it('reads the issues 25 at a time, and starts a new search from the first page', function () {
    $admin = User::factory()->admin()->create();
    $run = MediaAuditRun::factory()->create(['completed_at' => now()]);
    MediaAuditIssue::factory()->count(30)->ofType(MediaAuditIssueType::MissingMasterFile)->create(['media_audit_run_id' => $run->id]);

    $page = Livewire::actingAs($admin)->test(MediaDiagnosticsPage::class);

    expect($page->viewData('rows'))->toHaveCount(25);

    $page->call('goToPage', 2);

    expect($page->viewData('rows'))->toHaveCount(5);

    $page->set('q', 'masters')->assertSet('pageNumber', 1);
});

it('says when there is no audit yet, and when the last one found nothing', function () {
    $admin = User::factory()->admin()->create();

    Livewire::actingAs($admin)->test(MediaDiagnosticsPage::class)
        ->assertSee('No audit yet')
        ->assertSee('No audit has ever run.');

    MediaAuditRun::factory()->create(['completed_at' => now()]);

    Livewire::actingAs($admin)->test(MediaDiagnosticsPage::class)
        ->assertSee('No issues')
        ->assertSee('The last audit found nothing to fix.');
});

it('offers on each issue only what can be done about it', function () {
    $admin = User::factory()->admin()->create();
    $run = MediaAuditRun::factory()->create(['completed_at' => now()]);
    $issues = collect([
        MediaAuditIssueType::MissingVariantFile,
        MediaAuditIssueType::ActiveUnreferencedAsset,
        MediaAuditIssueType::PurgeableAsset,
        MediaAuditIssueType::MissingMasterFile,
    ])->mapWithKeys(fn (MediaAuditIssueType $type): array => [$type->value => MediaAuditIssue::factory()->ofType($type)->create([
        'media_audit_run_id' => $run->id,
        'media_asset_id' => MediaAsset::factory()->postImage()->create()->id,
    ])]);
    $orphan = MediaAuditIssue::factory()->ofType(MediaAuditIssueType::PhysicalOrphanCandidate)->create(['media_audit_run_id' => $run->id, 'path' => 'stray/file.jpg']);

    $page = Livewire::actingAs($admin)->test(MediaDiagnosticsPage::class);
    $offered = fn (MediaAuditIssue $issue): array => array_keys(array_filter(array_intersect_key(listedRow($page, $issue), array_flip(['regenerate', 'release', 'purge']))));

    expect($offered($issues['missing_variant_file']))->toBe(['regenerate'])
        ->and($offered($issues['active_unreferenced_asset']))->toBe(['release'])
        ->and($offered($issues['purgeable_asset']))->toBe(['purge'])
        ->and($offered($issues['missing_master_file']))->toBe([])
        ->and(listedRow($page, $orphan)['assetId'])->toBeNull()
        ->and(listedRow($page, $issues['missing_master_file'])['critical'])->toBeTrue();
});

it('holds Regenerate and Retry while their request runs, so a second click queues nothing more', function () {
    $admin = User::factory()->admin()->create();
    $asset = MediaAsset::factory()->postImage()->create();
    $run = MediaAuditRun::factory()->create(['completed_at' => now()]);
    $issue = MediaAuditIssue::factory()->ofType(MediaAuditIssueType::MissingVariantFile)->create(['media_audit_run_id' => $run->id, 'media_asset_id' => $asset->id]);

    $page = Livewire::actingAs($admin)->test(MediaDiagnosticsPage::class)
        ->assertSeeHtml('wire:click="regenerate('.$asset->id.')" wire:loading.attr="disabled" wire:target="regenerate"');

    Storage::disk('public')->put($asset->path, 'master-bytes');

    $page->call('inspect', $issue->id)
        ->assertSeeHtml('wire:click="regenerateVariants('.$asset->id.')" wire:loading.attr="disabled" wire:target="regenerateVariants"');

    // Both Retry controls are held by either of their requests.
    insertFailedJobRow(GenerateMediaVariantsJob::class, serialize(new GenerateMediaVariantsJob($asset->id)));

    Livewire::actingAs($admin)->test(MediaDiagnosticsPage::class)
        ->assertSeeHtml('wire:click="retryAllFailedMediaJobs" wire:loading.attr="disabled" wire:target="retryAllFailedMediaJobs,retryFailedMediaJob"')
        ->assertSeeHtml('wire:click="retryFailedMediaJob('.$asset->id.')" wire:loading.attr="disabled" wire:target="retryAllFailedMediaJobs,retryFailedMediaJob"');
});

// --- Asset inspector ---------------------------------------------------------

it('opens the asset an issue points to in the inspector, its files checked on disk', function () {
    $admin = User::factory()->admin()->create();
    $asset = createPurgeableAsset();
    Carbon::setTestNow();
    $run = MediaAuditRun::factory()->create(['completed_at' => now()]);
    $issue = MediaAuditIssue::factory()->ofType(MediaAuditIssueType::PurgeableAsset)->create([
        'media_audit_run_id' => $run->id,
        'media_asset_id' => $asset->id,
    ]);

    $page = Livewire::actingAs($admin)->test(MediaDiagnosticsPage::class)
        ->call('inspect', $issue->id)
        ->assertSet('inspecting', $issue->id)
        ->assertSee('Asset #'.$asset->id)
        ->assertSee('Released and past its grace period.')
        ->assertSee('Purge asset')
        // A released asset is not regenerated.
        ->assertDontSee('Force regenerate all variants');

    $inspector = $page->viewData('inspector');

    expect(collect($inspector['files'])->pluck('name')->first())->toBe('master')
        ->and($inspector['files'][0]['exists'])->toBeTrue()
        ->and($inspector['canPurge'])->toBeTrue()
        ->and($inspector['canRelease'])->toBeFalse();

    $page->call('closeInspector')->assertSet('inspecting', null);

    // One overlay at a time: a confirmation asked for from the inspector takes its place.
    $page->call('inspect', $issue->id)
        ->call('askToPurge', $asset->id)
        ->assertSet('inspecting', null)
        ->assertSet('confirming', ['action' => 'purge', 'assetId' => $asset->id]);
});

it('says so in the inspector when what the last audit found no longer holds, rather than state it as fact', function () {
    $admin = User::factory()->admin()->create();
    // Its master is on the disk now.
    $asset = createPurgeableAsset();
    $run = MediaAuditRun::factory()->create(['completed_at' => now()]);
    $issue = MediaAuditIssue::factory()->ofType(MediaAuditIssueType::MissingMasterFile)->create([
        'media_audit_run_id' => $run->id,
        'media_asset_id' => $asset->id,
    ]);

    Livewire::actingAs($admin)->test(MediaDiagnosticsPage::class)
        ->call('inspect', $issue->id)
        ->assertSee('The last audit found the original upload gone from its disk; it is there again now.')
        ->assertDontSee('The original upload is gone from its disk.');
});

it('offers in the inspector neither a release for an asset already released nor a purge for one no longer purgeable', function () {
    $admin = User::factory()->admin()->create();
    $run = MediaAuditRun::factory()->create(['completed_at' => now()]);
    // Found active and unreferenced, released since.
    $released = MediaAsset::factory()->postImage()->create();
    $released->delete();
    $unreferenced = MediaAuditIssue::factory()->ofType(MediaAuditIssueType::ActiveUnreferencedAsset)->create(['media_audit_run_id' => $run->id, 'media_asset_id' => $released->id]);
    // Found purgeable, but still inside its grace period now.
    $recent = MediaAsset::factory()->postImage()->create();
    $recent->delete();
    $purgeable = MediaAuditIssue::factory()->ofType(MediaAuditIssueType::PurgeableAsset)->create(['media_audit_run_id' => $run->id, 'media_asset_id' => $recent->id]);

    $page = Livewire::actingAs($admin)->test(MediaDiagnosticsPage::class);

    expect($page->call('inspect', $unreferenced->id)->viewData('inspector')['canRelease'])->toBeFalse()
        ->and($page->call('inspect', $purgeable->id)->viewData('inspector')['canPurge'])->toBeFalse();
});

it('opens nothing for an issue with no asset, like a physical orphan', function () {
    $admin = User::factory()->admin()->create();
    $run = MediaAuditRun::factory()->create(['completed_at' => now()]);
    $issue = MediaAuditIssue::factory()->ofType(MediaAuditIssueType::PhysicalOrphanCandidate)->create([
        'media_audit_run_id' => $run->id,
        'media_asset_id' => null,
    ]);

    Livewire::actingAs($admin)
        ->test(MediaDiagnosticsPage::class)
        ->call('inspect', $issue->id)
        ->assertSet('inspecting', null);
});

it('says no automatic fix exists for a missing master', function () {
    $admin = User::factory()->admin()->create();
    $asset = MediaAsset::factory()->postImage()->create();
    $run = MediaAuditRun::factory()->create(['completed_at' => now()]);
    $issue = MediaAuditIssue::factory()->ofType(MediaAuditIssueType::MissingMasterFile)->create([
        'media_audit_run_id' => $run->id,
        'media_asset_id' => $asset->id,
    ]);

    Livewire::actingAs($admin)->test(MediaDiagnosticsPage::class)
        ->call('inspect', $issue->id)
        ->assertSee('Master missing')
        ->assertSee('No automatic fix: a new upload or a backup restore is needed.')
        ->assertDontSee('Regenerate missing variants');
});

// --- Repair actions -----------------------------------------------------------

it('regenerates a missing variant without force', function () {
    Queue::fake();
    $admin = User::factory()->admin()->create();
    $asset = MediaAsset::factory()->postImage()->create();

    Livewire::actingAs($admin)
        ->test(MediaDiagnosticsPage::class)
        ->call('regenerate', $asset->id)
        ->assertDispatched('rg-admin-toast', message: "Regeneration dispatched for asset #{$asset->id}", tone: 'info');

    Queue::assertPushed(GenerateMediaVariantsJob::class, fn ($job): bool => $job->mediaAssetId === $asset->id && $job->force === false);
});

it('force regenerates only once confirmed', function () {
    Queue::fake();
    $admin = User::factory()->admin()->create();
    $asset = MediaAsset::factory()->postImage()->create();

    $page = Livewire::actingAs($admin)
        ->test(MediaDiagnosticsPage::class)
        ->call('askToForceRegenerate', $asset->id)
        ->assertSee('Replace the variants of asset #'.$asset->id.'?');

    Queue::assertNothingPushed();

    $page->call('confirm')->assertSet('confirming', null);

    Queue::assertPushed(GenerateMediaVariantsJob::class, fn ($job): bool => $job->mediaAssetId === $asset->id && $job->force === true);
});

it('releases an asset that is still genuinely unreferenced, once confirmed, via MediaLifecycleService', function () {
    $admin = User::factory()->admin()->create();
    $asset = MediaAsset::factory()->postImage()->create();

    Livewire::actingAs($admin)
        ->test(MediaDiagnosticsPage::class)
        ->call('askToRelease', $asset->id)
        ->assertSee('Release asset #'.$asset->id.'?')
        ->assertSee('it becomes purgeable')
        ->call('confirm')
        ->assertDispatched('rg-admin-toast', message: "Asset #{$asset->id} released, if it was still unreferenced", tone: 'success');

    expect(MediaAsset::withTrashed()->find($asset->id)->trashed())->toBeTrue();
});

it('does not release an asset that has since become referenced again, checking again rather than trusting the stale issue snapshot', function () {
    $admin = User::factory()->admin()->create();
    $asset = MediaAsset::factory()->postImage()->create();

    // The asset became referenced *after* the audit snapshot was taken.
    Post::factory()->published()->create(['image_asset_id' => $asset->id]);

    Livewire::actingAs($admin)
        ->test(MediaDiagnosticsPage::class)
        ->call('askToRelease', $asset->id)
        ->call('confirm');

    expect(MediaAsset::find($asset->id)->trashed())->toBeFalse();
});

it('does not release a draft\'s photo, whatever an older audit said about it', function () {
    $admin = User::factory()->admin()->create();
    $plan = StudioPlan::factory()->withImage()->create();
    $asset = $plan->imageAsset;
    Storage::disk('public')->put($asset->path, 'bytes');
    // Found unreferenced before the plan took the photo.
    $issue = MediaAuditIssue::factory()->ofType(MediaAuditIssueType::ActiveUnreferencedAsset)->create([
        'media_audit_run_id' => MediaAuditRun::factory()->create(['completed_at' => now()])->id,
        'media_asset_id' => $asset->id,
    ]);

    $page = Livewire::actingAs($admin)
        ->test(MediaDiagnosticsPage::class)
        ->call('inspect', $issue->id)
        ->assertSee('Publication plan #'.$plan->id.' (draft)')
        ->assertSee('Active · referenced');

    expect($page->viewData('inspector')['canRelease'])->toBeFalse();

    $page->call('askToRelease', $asset->id)->call('confirm');

    expect(MediaAsset::query()->find($asset->id))->not->toBeNull()
        ->and($plan->fresh()->image_asset_id)->toBe($asset->id);
});

it('names the account an avatar belongs to when no post uses it', function () {
    $admin = User::factory()->admin()->create();
    $asset = MediaAsset::factory()->avatar()->create();
    $member = User::factory()->create(['avatar_asset_id' => $asset->id, 'username' => 'harbour_keeper']);
    $issue = MediaAuditIssue::factory()->ofType(MediaAuditIssueType::MissingMasterFile)->create([
        'media_audit_run_id' => MediaAuditRun::factory()->create(['completed_at' => now()])->id,
        'media_asset_id' => $asset->id,
    ]);

    Livewire::actingAs($admin)
        ->test(MediaDiagnosticsPage::class)
        ->call('inspect', $issue->id)
        ->assertSee('@'.$member->username.' (avatar)');
});

it('releases a former draft photo once no plan holds it any more', function () {
    $admin = User::factory()->admin()->create();
    $plan = StudioPlan::factory()->withImage()->create();
    $assetId = $plan->image_asset_id;
    // Let go of without a release: what an audit then finds active and unreferenced.
    $plan->forceFill(['image_asset_id' => null])->save();

    Livewire::actingAs($admin)
        ->test(MediaDiagnosticsPage::class)
        ->call('askToRelease', $assetId)
        ->call('confirm');

    expect(MediaAsset::withTrashed()->find($assetId)->trashed())->toBeTrue();
});

it('purges only once the irreversibility is acknowledged, and only an asset still purgeable', function () {
    $admin = User::factory()->admin()->create();
    $asset = createPurgeableAsset();

    $page = Livewire::actingAs($admin)
        ->test(MediaDiagnosticsPage::class)
        ->call('askToPurge', $asset->id)
        ->assertSee('Purge asset #'.$asset->id.' permanently?')
        ->assertSee('Deletes the master, its 2 variants and the asset’s record.')
        ->call('confirm')
        ->assertHasErrors(['acknowledged' => 'accepted']);

    expect(MediaAsset::withTrashed()->find($asset->id))->not->toBeNull();

    $page->set('acknowledged', true)
        ->call('confirm')
        ->assertDispatched('rg-admin-toast', message: "Asset #{$asset->id} purged", tone: 'success');

    expect(MediaAsset::withTrashed()->find($asset->id))->toBeNull();
});

it('does not purge an asset whose grace period has not actually expired, even if the stale issue says purgeable', function () {
    $admin = User::factory()->admin()->create();
    $asset = MediaAsset::factory()->postImage()->create();
    $asset->delete(); // trashed moments ago — nowhere near grace-expired

    Livewire::actingAs($admin)
        ->test(MediaDiagnosticsPage::class)
        ->call('askToPurge', $asset->id)
        ->set('acknowledged', true)
        ->call('confirm')
        ->assertDispatched('rg-admin-toast', tone: 'info');

    expect(MediaAsset::withTrashed()->find($asset->id))->not->toBeNull();
    expect(MediaAsset::withTrashed()->find($asset->id)->trashed())->toBeTrue();
});

it('asks to confirm nothing for an asset that does not exist, and forgets a confirmation when it is dismissed', function () {
    $admin = User::factory()->admin()->create();
    $asset = MediaAsset::factory()->postImage()->create();

    Livewire::actingAs($admin)
        ->test(MediaDiagnosticsPage::class)
        ->call('askToPurge', $asset->id + 999)
        ->assertSet('confirming', null)
        ->call('askToRelease', $asset->id)
        ->call('closeConfirmation')
        ->assertSet('confirming', null)
        ->assertDontSee('Release asset #'.$asset->id.'?');
});

it('keeps what the confirmation confirms out of the browser\'s hands', function () {
    $admin = User::factory()->admin()->create();

    Livewire::actingAs($admin)
        ->test(MediaDiagnosticsPage::class)
        ->set('confirming', ['action' => 'purge', 'assetId' => 1]);
})->throws(CannotUpdateLockedPropertyException::class);

// --- Failed media jobs -----------------------------------------------------

it('failedMediaJobs() only returns known media job classes', function () {
    $admin = User::factory()->admin()->create();

    $job = new GenerateMediaVariantsJob(7);
    DB::table('failed_jobs')->insert([
        'uuid' => (string) Str::uuid(),
        'connection' => 'sync',
        'queue' => 'default',
        'payload' => json_encode([
            'displayName' => GenerateMediaVariantsJob::class,
            'data' => ['command' => serialize($job)],
        ]),
        'exception' => 'RuntimeException: boom',
        'failed_at' => now(),
    ]);

    $component = Livewire::actingAs($admin)->test(MediaDiagnosticsPage::class);

    $failedJobs = $component->instance()->failedMediaJobs();
    expect($failedJobs)->toHaveCount(1);
    expect($failedJobs[0]->mediaAssetId)->toBe(7);
});

it('lists the failed media jobs, and retries every asset they were for', function () {
    Queue::fake();
    $admin = User::factory()->admin()->create();

    foreach ([7, 8] as $assetId) {
        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(),
            'connection' => 'sync',
            'queue' => 'default',
            'payload' => json_encode([
                'displayName' => GenerateMediaVariantsJob::class,
                'data' => ['command' => serialize(new GenerateMediaVariantsJob($assetId))],
            ]),
            'exception' => 'RuntimeException: boom',
            'failed_at' => now(),
        ]);
    }

    Livewire::actingAs($admin)
        ->test(MediaDiagnosticsPage::class)
        ->assertSee('GenerateMediaVariantsJob')
        ->assertSee('Retry all')
        ->call('retryAllFailedMediaJobs')
        ->assertDispatched('rg-admin-toast', message: 'Fresh regeneration dispatched for 2 assets', tone: 'info');

    Queue::assertPushed(GenerateMediaVariantsJob::class, 2);
});

it('retryFailedMediaJob dispatches a fresh GenerateMediaVariantsJob rather than requeuing the old payload', function () {
    Queue::fake();
    $admin = User::factory()->admin()->create();

    Livewire::actingAs($admin)
        ->test(MediaDiagnosticsPage::class)
        ->call('retryFailedMediaJob', 99)
        ->assertOk();

    Queue::assertPushed(GenerateMediaVariantsJob::class, fn ($job): bool => $job->mediaAssetId === 99 && $job->force === false);
});

it('says what an issue is now, once the disk or the asset no longer bears the finding out', function (MediaAuditIssueType $type, Closure $asset, string $not, ?string $instead) {
    $admin = User::factory()->admin()->create();
    $media = $asset();
    $run = MediaAuditRun::factory()->create(['completed_at' => now()]);
    $issue = MediaAuditIssue::factory()->ofType($type)->create(['media_audit_run_id' => $run->id, 'media_asset_id' => $media->id]);

    $page = Livewire::actingAs($admin)->test(MediaDiagnosticsPage::class)->call('inspect', $issue->id)->assertDontSee($not);

    if ($instead !== null) {
        $page->assertSee($instead);
    }
})->with([
    'variants missing and the master gone too' => [MediaAuditIssueType::MissingVariantFile, function (): MediaAsset {
        $asset = MediaAsset::factory()->postImage()->create();
        MediaVariant::factory()->create(['media_asset_id' => $asset->id]);

        return $asset;
    }, 'The master is intact', 'and so is the original upload'],
    'released but still shown, its files on disk' => [MediaAuditIssueType::ReleasedButReferenced, function (): MediaAsset {
        $asset = MediaAsset::factory()->postImage()->create();
        Storage::disk('public')->put($asset->path, 'master-bytes');
        Post::factory()->create(['image_asset_id' => $asset->id]);
        $asset->delete();

        return $asset;
    }, 'a new upload or a backup restore is needed', null],
    'released and shown once, shown nowhere now' => [MediaAuditIssueType::ReleasedButReferenced, function (): MediaAsset {
        $asset = MediaAsset::factory()->postImage()->create();
        $asset->delete();

        return $asset;
    }, 'something still shows it. It is never purged', 'nothing does now, or it is active again'],
    'released and shown once, active again now' => [MediaAuditIssueType::ReleasedButReferenced, function (): MediaAsset {
        $asset = MediaAsset::factory()->postImage()->create();
        Post::factory()->create(['image_asset_id' => $asset->id]);

        return $asset;
    }, 'something still shows it. It is never purged', 'nothing does now, or it is active again'],
    'unreferenced once, referenced now' => [MediaAuditIssueType::ActiveUnreferencedAsset, function (): MediaAsset {
        $asset = MediaAsset::factory()->postImage()->create();
        Post::factory()->create(['image_asset_id' => $asset->id]);

        return $asset;
    }, 'nothing references it', 'it is referenced or released now'],
    'purgeable once, within its grace now' => [MediaAuditIssueType::PurgeableAsset, function (): MediaAsset {
        $asset = MediaAsset::factory()->postImage()->create();
        $asset->delete();

        return $asset;
    }, 'Purging deletes', 'it is not purgeable now'],
]);
