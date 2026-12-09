<?php

use App\Console\Commands\StudioPruneSampleFilesCommand;
use App\Models\StudioSampleImport;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The sample library's uploads left behind — no import points at them any
 * more, a worker having died or the disk having refused between an import
 * letting go of its file and the file's deletion — are deleted every hour,
 * once older than an hour; a file an import still reads, a young one and
 * anything else on the disk are left alone.
 */
beforeEach(function () {
    Storage::fake('local');
});

it('is scheduled every hour, never overlapping itself', function () {
    $events = collect(app(Schedule::class)->events())->filter(fn ($event): bool => str_contains((string) $event->command, 'studio:prune-sample-files'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('0 * * * *')
        ->and($events->first()->withoutOverlapping)->toBeTrue();
});

it('deletes the old uploads no import points at, and nothing else', function () {
    $disk = Storage::disk('local');
    $path = fn (): string => 'studio-samples/'.Str::uuid()->toString().'.json';
    [$orphan, $referenced, $young] = [$path(), $path(), $path()];
    $old = now()->subMinutes(StudioPruneSampleFilesCommand::GRACE_MINUTES + 5)->getTimestamp();

    foreach ([$orphan, $referenced, $young, 'studio-samples/notes.txt', 'elsewhere/'.basename($orphan)] as $file) {
        $disk->put($file, '[]');
        touch($disk->path($file), $file === $young ? time() : $old);
    }

    StudioSampleImport::factory()->reading()->create(['file_path' => $referenced]);

    $this->artisan('studio:prune-sample-files')->expectsOutput('Deleted 1 upload no import points at.')->assertSuccessful();

    $disk->assertMissing($orphan);

    foreach ([$referenced, $young, 'studio-samples/notes.txt', 'elsewhere/'.basename($orphan)] as $kept) {
        $disk->assertExists($kept);
    }
});
