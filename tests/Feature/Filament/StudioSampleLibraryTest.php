<?php

use App\Actions\Studio\DiscardStudioSampleImportAction;
use App\Enums\StudioSampleImportError;
use App\Enums\StudioSampleImportStatus;
use App\Enums\StudioSampleKind;
use App\Enums\StudioSampleStatus;
use App\Filament\Pages\StudioSampleLibrary;
use App\Jobs\Studio\ReadStudioSampleImportPieceJob;
use App\Models\StudioSample;
use App\Models\StudioSampleImport;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/**
 * Content Studio's sample library page: an administrator's only; Add samples
 * in the top bar, a drawer that takes several files and pasted text and
 * queues an import for each; the imports with where they stand, read again
 * while one is being read; Review with each sample ticked but those the
 * library has, Save and Discard each asked first; and the library itself,
 * searched and narrowed from the address, with Remove from library, Undo and
 * Restore, and its statistics.
 */
beforeEach(function () {
    Storage::fake('local');
    Queue::fake();
    Http::preventStrayRequests();
    configureStudioImageAnalysis();
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
});

it('opens for an administrator only, in Content Studio after the Action queue, with Add samples in the top bar', function () {
    $html = $this->get(StudioSampleLibrary::getUrl())->assertOk()->assertSee('Sample library')->getContent();

    expect(StudioSampleLibrary::getUrl())->toEndWith('/admin/studio-samples')
        ->and($html)->toContain('x-on:click="$dispatch(\'add-studio-samples\')"')
        ->and($html)->toContain('Add samples')
        ->and($html)->toContain('<span class="rg-admin-breadcrumb__section">Content Studio</span>');

    $this->actingAs(User::factory()->moderator()->create())->get(StudioSampleLibrary::getUrl())->assertForbidden();
    $this->actingAs(User::factory()->create())->get(StudioSampleLibrary::getUrl())->assertForbidden();
});

it('takes several files and pasted text at once, queueing an import for each', function () {
    Livewire::test(StudioSampleLibrary::class)
        ->dispatch('add-studio-samples')
        ->assertSet('adding', true)
        ->assertSee('Drop files here')
        ->set('incoming', [
            UploadedFile::fake()->createWithContent('reddit.json', '[{"body":"nice"}]'),
            UploadedFile::fake()->createWithContent('page.html', '<p>cute</p>'),
        ])
        ->assertSee('reddit.json')
        ->assertSee('page.html')
        ->set('pasted', "lol\nsame")
        ->call('read')
        ->assertHasNoErrors()
        ->assertSet('adding', false)
        ->assertSet('files', [])
        ->assertDispatched('rg-admin-toast', message: '3 imports queued for reading', tone: 'success');

    $imports = StudioSampleImport::query()->orderBy('id')->get();

    expect($imports->pluck('source_name')->all())->toBe(['reddit.json', 'page.html', 'Pasted text'])
        ->and($imports->pluck('status')->unique()->all())->toBe([StudioSampleImportStatus::Queued])
        ->and($imports->pluck('created_by_user_id')->unique()->all())->toBe([$this->admin->id]);
    Queue::assertPushed(ReadStudioSampleImportPieceJob::class, 3);
});

it('says by the drop zone which files it did not take and why, and takes the rest', function () {
    config(['content_studio.sample_library.max_file_bytes' => 100]);

    Livewire::test(StudioSampleLibrary::class)
        ->call('addSamples')
        ->set('incoming', [
            UploadedFile::fake()->createWithContent('archive.zip', 'PK'),
            UploadedFile::fake()->createWithContent('huge.txt', str_repeat('a', 101)),
            UploadedFile::fake()->createWithContent('fine.txt', 'fine'),
        ])
        ->assertSee('archive.zip')
        ->assertSee(StudioSampleImportError::UnsupportedFile->message())
        ->assertSee(StudioSampleImportError::FileTooLarge->message())
        ->assertCount('files', 1)
        ->set('incoming', [UploadedFile::fake()->createWithContent('shot.png', 'not an image')])
        ->call('read')
        ->assertSet('adding', true)
        ->assertSee('shot.png')
        ->assertSee(StudioSampleImportError::UnsupportedFile->message())
        ->assertDispatched('rg-admin-toast', message: '1 import queued for reading', tone: 'success');

    expect(StudioSampleImport::query()->pluck('source_name')->all())->toBe(['fine.txt']);
});

it('keeps a file refused as it was picked said after Read, the drawer open on it, the rest read', function () {
    Livewire::test(StudioSampleLibrary::class)
        ->call('addSamples')
        ->set('incoming', [
            UploadedFile::fake()->createWithContent('archive.zip', 'PK'),
            UploadedFile::fake()->createWithContent('fine.txt', 'fine'),
        ])
        ->call('read')
        ->assertSet('adding', true)
        ->assertSee('archive.zip')
        ->assertSee(StudioSampleImportError::UnsupportedFile->message())
        ->assertDispatched('rg-admin-toast', message: '1 import queued for reading', tone: 'success');

    expect(StudioSampleImport::query()->pluck('source_name')->all())->toBe(['fine.txt']);
});

it('takes nothing of an upload that finishes after the drawer was closed', function () {
    Livewire::test(StudioSampleLibrary::class)
        ->call('addSamples')
        ->call('closeAdding')
        ->set('incoming', [UploadedFile::fake()->createWithContent('late.txt', 'late')])
        ->assertSet('files', [])
        ->call('addSamples')
        ->assertDontSee('late.txt');
});

it('says when Livewire refused a batch of files before the page saw them', function () {
    Livewire::test(StudioSampleLibrary::class)
        ->call('addSamples')
        ->set('incoming', [UploadedFile::fake()->create('huge.txt', 102401)])
        ->assertSet('files', [])
        ->assertSee('None of the files dropped or picked together were taken');
});

it('keeps Read waiting while a dropped or picked file is on its way, and cancels uploads when the drawer closes', function () {
    Livewire::test(StudioSampleLibrary::class)
        ->call('addSamples')
        ->assertSeeHtml('x-on:studio-samples-uploading.window="uploading = $event.detail.uploading"')
        ->assertSeeHtml('x-data="rgAdminStudioSampleDropzone"')
        ->assertSeeHtml("x-on:dismiss=\"\$wire.cancelUpload('incoming'); \$wire.closeAdding()\"");

    // The drop zone tells Read of its uploads by the window event Read listens for.
    expect((string) file_get_contents(resource_path('js/admin/studio-sample-dropzone.js')))->toContain("this.\$dispatch('studio-samples-uploading', { uploading });");
});

it('says a file was not taken when the queue would not take its job, rather than counting it queued', function () {
    // The queue as configured for tests — run at once — instead of the fake: the read fails, and the import with it.
    app()->forgetInstance('queue');
    Queue::clearResolvedInstance('queue');
    Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => 'bad key']], 401)]);

    Livewire::test(StudioSampleLibrary::class)
        ->call('addSamples')
        ->set('pasted', 'some text')
        ->call('read')
        ->assertSet('adding', true)
        ->assertSee(StudioSampleImportError::AuthenticationFailed->message())
        ->assertNotDispatched('rg-admin-toast');

    expect(StudioSampleImport::query()->value('status'))->toBe(StudioSampleImportStatus::Failed);
});

it('asks for a file or text before reading, and reads nothing while reading is not configured', function () {
    Livewire::test(StudioSampleLibrary::class)
        ->call('addSamples')
        ->call('read')
        ->assertHasErrors('files')
        ->assertSee('Choose a file, or paste some text, first.');

    configureStudioImageAnalysis(['enabled' => false]);

    Livewire::test(StudioSampleLibrary::class)
        ->assertSee('Reading samples is not configured')
        ->call('addSamples')
        ->set('pasted', 'some text')
        ->call('read')
        ->assertSee(StudioSampleImportError::NotConfigured->message());

    expect(StudioSampleImport::query()->exists())->toBeFalse();
});

it('reads itself again only while an import is being read', function () {
    $page = fn () => Livewire::test(StudioSampleLibrary::class)->html();

    StudioSampleImport::factory()->review()->create();
    expect($page())->not->toContain('wire:poll');

    $reading = StudioSampleImport::factory()->reading()->create();
    expect($page())->toContain('wire:poll.5s="refreshImports"')
        ->and($page())->toContain('Read 0 of 1 piece');

    // Given up as lost: nothing moves, so nothing is read again, and it may be discarded.
    $this->travel(1)->hour();
    expect($page())->not->toContain('wire:poll')
        ->and($page())->toContain('Stalled');

    expect($reading->fresh()->isDiscardable())->toBeTrue();
});

it('stops an import being read once asked, from its row', function () {
    $reading = StudioSampleImport::factory()->reading()->create(['source_name' => 'huge.json', 'pieces_total' => 30]);

    Livewire::test(StudioSampleLibrary::class)
        ->assertSeeHtml('wire:click="askToDiscard('.$reading->id.')"')
        ->call('askToDiscard', $reading->id)
        ->assertSee('Discard this import?')
        ->assertSee('Reading stops: the parts still to read are never sent')
        ->call('discard')
        ->assertDispatched('rg-admin-toast', message: 'Import discarded. Nothing of it was added to the library.', tone: 'success');

    expect($reading->fresh()->status)->toBe(StudioSampleImportStatus::Discarded);
});

it('lists each import with where it stands, why one failed, and Review and Discard as they apply', function () {
    $review = StudioSampleImport::factory()->review(42)->create(['source_name' => 'thread.json']);
    $failed = StudioSampleImport::factory()->failed(StudioSampleImportError::RateLimited)->create(['source_name' => 'big.html', 'source_mime' => 'text/html']);
    StudioSampleImport::factory()->saved(40)->create(['source_name' => 'old.csv', 'source_mime' => 'text/csv', 'found_count' => 42]);

    Livewire::test(StudioSampleLibrary::class)
        ->assertSeeInOrder(['big.html', 'thread.json', 'old.csv'])
        ->assertSee('Ready to review')
        ->assertSee('42 samples found')
        ->assertSee(StudioSampleImportError::RateLimited->message())
        ->assertSee('40 of 42 kept')
        ->assertSeeHtml('wire:click="review('.$review->id.')"')
        ->assertSeeHtml('wire:click="askToDiscard('.$failed->id.')"')
        ->assertSeeHtml('wire:click="askToDiscard('.$review->id.')"');
});

it('opens an import’s samples ticked but those the library has, and saves the ticked ones once asked', function () {
    StudioSample::factory()->text('Known already')->create();
    $import = StudioSampleImport::factory()->review(3)->create(['source_name' => 'thread.json']);
    $known = StudioSample::factory()->pending($import)->text('known already')->create();
    $keep = StudioSample::factory()->pending($import)->kind(StudioSampleKind::Reply)->text('so true 😂')->create(['reply_to_sample_id' => $known->id]);
    $drop = StudioSample::factory()->pending($import)->text('meh')->create();

    $page = Livewire::test(StudioSampleLibrary::class)
        ->call('review', $import->id)
        ->assertSet('reviewing', $import->id)
        ->assertSet('ticked', [(string) $keep->id, (string) $drop->id])
        ->assertSee('Review thread.json')
        ->assertSee('Already in the library')
        ->assertSee('so true 😂')
        ->assertSee('answers Comment 1')
        ->set('ticked', [(string) $keep->id])
        ->call('askToSave')
        ->assertSee('Save 1 sample to the library?');

    expect(StudioSampleImport::query()->find($import->id)->status)->toBe(StudioSampleImportStatus::Review);

    $page->call('save')
        ->assertSet('reviewing', null)
        ->assertDispatched('rg-admin-toast', message: '1 sample added to the library', tone: 'success');

    expect($import->fresh()->status)->toBe(StudioSampleImportStatus::Saved)
        ->and(StudioSample::query()->where('studio_sample_import_id', $import->id)->pluck('id')->all())->toBe([$keep->id])
        ->and($keep->fresh()->status)->toBe(StudioSampleStatus::Kept);
});

it('ticks all or none of an import’s samples', function () {
    $import = StudioSampleImport::factory()->review(2)->create();
    $ids = StudioSample::factory()->pending($import)->count(2)->create()->pluck('id')->map(fn (int $id): string => (string) $id)->all();

    Livewire::test(StudioSampleLibrary::class)
        ->call('review', $import->id)
        ->call('tickNone')
        ->assertSet('ticked', [])
        ->call('tickAll')
        ->assertSet('ticked', $ids);
});

it('discards an import once asked, from its row or its review', function () {
    $import = StudioSampleImport::factory()->review(1)->create(['source_name' => 'thread.json']);
    StudioSample::factory()->pending($import)->create();

    Livewire::test(StudioSampleLibrary::class)
        ->call('review', $import->id)
        ->call('askToDiscard', $import->id)
        ->assertSee('Discard this import?')
        ->call('discard')
        ->assertSet('reviewing', null)
        ->assertDispatched('rg-admin-toast', message: 'Import discarded. Nothing of it was added to the library.', tone: 'success');

    expect($import->fresh()->status)->toBe(StudioSampleImportStatus::Discarded)
        ->and(StudioSample::query()->where('studio_sample_import_id', $import->id)->exists())->toBeFalse();
});

it('says so when an import was decided by someone else meanwhile', function () {
    $import = StudioSampleImport::factory()->review(1)->create();
    StudioSample::factory()->pending($import)->create();
    $page = Livewire::test(StudioSampleLibrary::class)->call('review', $import->id)->call('askToSave');

    app(DiscardStudioSampleImportAction::class)->handle(User::factory()->admin()->create(), $import->id);

    $page->call('save')
        ->assertDispatched('rg-admin-toast', message: 'This import is discarded now, so nothing changed. The list shows it as it is.', tone: 'error');

    Livewire::test(StudioSampleLibrary::class)
        ->call('review', $import->id)
        ->assertSet('reviewing', null)
        ->assertDispatched('rg-admin-toast', tone: 'error');
});

it('lists the library, narrowed from the address, dropping what it does not offer', function () {
    StudioSample::factory()->text('A sunny title')->kind(StudioSampleKind::Title)->create(['language' => 'de', 'intents' => ['rating']]);
    StudioSample::factory()->text('a plain comment')->create();

    Livewire::withQueryParams(['kind' => 'title', 'language' => 'de', 'intent' => 'rating'])->test(StudioSampleLibrary::class)
        ->assertSee('A sunny title')
        ->assertDontSee('a plain comment')
        ->assertSee('Kind: Titles')
        ->assertSee('Language: DE')
        ->assertSee('Intent: Rating')
        ->assertSee('1 sample matches');

    Livewire::withQueryParams(['kind' => 'post', 'language' => ['x'], 'intent' => 'made_up', 'show' => 'everything', 'page' => 'nope'])->test(StudioSampleLibrary::class)
        ->assertSet('kind', '')
        ->assertSet('language', '')
        ->assertSet('intent', '')
        ->assertSet('show', '')
        ->assertSet('pageNumber', 1)
        ->assertSee('A sunny title')
        ->assertSee('a plain comment')
        ->set('q', 'PLAIN')
        ->assertDontSee('A sunny title')
        ->assertSee('a plain comment');
});

it('removes a sample from the library with Undo, and restores it from the removed ones', function () {
    $sample = StudioSample::factory()->text('take me out')->create();

    Livewire::test(StudioSampleLibrary::class)
        ->call('removeSample', $sample->id)
        ->assertDispatched('rg-admin-toast', message: 'Sample removed from the library', tone: 'success', action: ['label' => 'Undo', 'event' => 'restore-studio-sample', 'params' => ['id' => $sample->id]])
        ->assertDontSee('take me out')
        ->set('show', 'removed')
        ->assertSee('take me out')
        ->assertSeeHtml('wire:click="restoreSample('.$sample->id.')"')
        ->dispatch('restore-studio-sample', id: $sample->id)
        ->assertDispatched('rg-admin-toast', message: 'Sample restored to the library', tone: 'success');

    expect($sample->fresh()->excluded_at)->toBeNull();
});

it('shows the statistics of the samples the filters show, kind by kind', function () {
    StudioSample::factory()->text('one two three')->create(['intents' => ['joke']]);
    StudioSample::factory()->kind(StudioSampleKind::Title)->text('Sunset 😍')->create(['intents' => ['rating']]);

    Livewire::test(StudioSampleLibrary::class)
        ->assertSee('Statistics')
        ->assertSee('Median words')
        ->assertSee('90th percentile words')
        ->assertSee('With emoji')
        ->assertSeeInOrder(['Titles', 'Comments']);

    Livewire::withQueryParams(['kind' => 'title'])->test(StudioSampleLibrary::class)
        ->assertSeeHtml('studio-samples-statistics')
        ->assertSee('Rating')
        ->assertSee('100%');
});

it('puts the search and filters first, then the statistics of what they choose, then the table', function () {
    StudioSample::factory()->text('a plain comment')->create();

    Livewire::test(StudioSampleLibrary::class)
        ->assertSeeHtmlInOrder([
            'Each file you add is read by the model into samples',
            'class="rg-admin-samples__filters"',
            'id="rg-admin-studio-samples-search"',
            'id="rg-admin-studio-samples-show"',
            'role="status">1 sample</span>',
            'data-testid="studio-samples-statistics"',
            'For the samples the search and filters above show, kind by kind.',
            'aria-label="Samples in the library"',
        ]);
});

it('counts in its statistics only the samples the table shows: searched, or removed', function () {
    StudioSample::factory()->text('alpha one')->create();
    StudioSample::factory()->text('beta two words')->create();
    StudioSample::factory()->text('gamma removed here now')->excluded()->create();

    Livewire::withQueryParams(['q' => 'alpha'])->test(StudioSampleLibrary::class)
        ->assertSeeInOrder(['Statistics', 'Comments', '1', 'Median words', '2']);

    Livewire::withQueryParams(['show' => 'removed'])->test(StudioSampleLibrary::class)
        ->assertSee('For the removed samples the search and filters above show, kind by kind.')
        ->assertSeeInOrder(['Statistics', 'Comments', '1', 'Median words', '4']);
});

it('says the library is empty, and offers Add samples', function () {
    Livewire::test(StudioSampleLibrary::class)
        ->assertSee('The library is empty')
        ->assertSee('No imports yet')
        ->assertDontSeeHtml('studio-samples-statistics');
});
