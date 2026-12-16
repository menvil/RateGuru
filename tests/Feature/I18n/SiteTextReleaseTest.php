<?php

use App\Actions\Translations\BatchSiteTextSuggestionsAction;
use App\Actions\Translations\DecideSiteTextSuggestionAction;
use App\Actions\Translations\RevertSiteTextSuggestionAction;
use App\Actions\Translations\SettleSiteTextSuggestionsAction;
use App\Enums\SiteTextSuggestionKind;
use App\Enums\SiteTextSuggestionStatus;
use App\Filament\Pages\SiteTextSuggestionsPage;
use App\Models\SiteTextBatch;
use App\Models\SiteTextSuggestion;
use App\Models\User;
use App\Notifications\SiteTextReviewNotice;
use App\Support\Translations\LangFileEditor;
use App\Support\Translations\SiteTextBatchFile;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;

/**
 * After a release: an accepted change the running release reads is marked as
 * on the site; one on the site is reverted by accepting the change back; and
 * what closed more than 12 months ago is deleted.
 */
function acceptedOn(string $key, string $locale, string $was, string $accepted, array $attributes = []): SiteTextSuggestion
{
    return SiteTextSuggestion::factory()->create([
        'key' => $key,
        'locale' => $locale,
        'current' => $was,
        'english' => trans($key, [], 'en'),
        'proposed' => $accepted,
        'accepted' => $accepted,
        'status' => SiteTextSuggestionStatus::Accepted,
        'decided_by' => User::factory()->admin(),
        'decided_at' => now()->subDay(),
        ...$attributes,
    ]);
}

it('marks what the running release reads as on the site, and leaves the rest accepted', function () {
    // As if the release had brought it: the line reads the accepted text.
    $live = acceptedOn('ui.nav.hot', 'bg', 'Горещи', trans('ui.nav.hot', [], 'bg'));
    $waiting = acceptedOn('ui.nav.top', 'bg', trans('ui.nav.top', [], 'bg'), 'Върхът');
    $changed = acceptedOn('ui.nav.new', 'bg', 'Something it never read', 'Нови неща');
    $english = acceptedOn('ui.nav.hot', 'en', 'Hottest', trans('ui.nav.hot', [], 'en'), ['kind' => SiteTextSuggestionKind::English, 'english' => null]);

    expect($waiting->releaseState(siteText('ui.nav.top', 'bg')))->toBe('waiting')
        ->and($changed->releaseState(siteText('ui.nav.new', 'bg')))->toBe('changed');

    $this->artisan('translations:settle-reviews')->expectsOutputToContain('2 accepted changes')->assertSuccessful();

    expect($live->fresh()->status)->toBe(SiteTextSuggestionStatus::Live)
        ->and($live->fresh()->closed_at)->not->toBeNull()
        ->and($english->fresh()->status)->toBe(SiteTextSuggestionStatus::Live)
        ->and($waiting->fresh()->status)->toBe(SiteTextSuggestionStatus::Accepted)
        ->and($changed->fresh()->status)->toBe(SiteTextSuggestionStatus::Accepted)
        // Run again, nothing more.
        ->and(app(SettleSiteTextSuggestionsAction::class)->handle())->toBe(0);
});

it('keeps a change on the site in its batch and its file', function () {
    $admin = User::factory()->admin()->create();
    $live = acceptedOn('ui.nav.hot', 'bg', 'Горещи', trans('ui.nav.hot', [], 'bg'));
    $batch = app(BatchSiteTextSuggestionsAction::class)->create($admin);

    app(SettleSiteTextSuggestionsAction::class)->handle();

    expect(array_column(app(SiteTextBatchFile::class)->contents($batch)['changes'], 'key'))->toBe(['ui.nav.hot'])
        ->and(siteTextRefusal(fn () => app(BatchSiteTextSuggestionsAction::class)->takeOut($admin, $live->id)))->toBe('not_batched');
});

it('reverts a change on the site by accepting the change back, to come with a release', function () {
    $admin = User::factory()->admin()->create();
    $live = acceptedOn('ui.nav.hot', 'bg', 'Горещи', trans('ui.nav.hot', [], 'bg'), ['status' => SiteTextSuggestionStatus::Live, 'closed_at' => now()]);

    $back = app(RevertSiteTextSuggestionAction::class)->handle($admin, $live->id);

    expect($back->only(['locale', 'key', 'current', 'proposed', 'accepted', 'author_id', 'decided_by']))->toBe([
        'locale' => 'bg',
        'key' => 'ui.nav.hot',
        'current' => trans('ui.nav.hot', [], 'bg'),
        'proposed' => 'Горещи',
        'accepted' => 'Горещи',
        'author_id' => $admin->id,
        'decided_by' => $admin->id,
    ])
        ->and($back->status)->toBe(SiteTextSuggestionStatus::Accepted)
        ->and($live->fresh()->status)->toBe(SiteTextSuggestionStatus::Live)
        // The line has its change back waiting now: a second revert would cross it.
        ->and(siteTextRefusal(fn () => app(RevertSiteTextSuggestionAction::class)->handle($admin, $live->id)))->toBe('line_busy')
        // And it can be taken back as any accepted change.
        ->and(app(DecideSiteTextSuggestionAction::class)->reopen($admin, $back->id)->status)->toBe(SiteTextSuggestionStatus::Open);
});

it('reverts only a change on the site, still read, that did not add its line, and only for an administrator', function () {
    $admin = User::factory()->admin()->create();
    $accepted = acceptedOn('ui.nav.hot', 'bg', 'Горещи', 'Актуални');
    $changedSince = acceptedOn('ui.nav.top', 'bg', 'Топ', 'Something the line does not read', ['status' => SiteTextSuggestionStatus::Live, 'closed_at' => now()]);
    $added = acceptedOn('ui.nav.new', 'bg', '', trans('ui.nav.new', [], 'bg'), ['status' => SiteTextSuggestionStatus::Live, 'closed_at' => now()]);
    $live = acceptedOn('ui.nav.home', 'bg', 'Начало!', trans('ui.nav.home', [], 'bg'), ['status' => SiteTextSuggestionStatus::Live, 'closed_at' => now()]);

    expect(siteTextRefusal(fn () => app(RevertSiteTextSuggestionAction::class)->handle($admin, $accepted->id)))->toBe('not_live')
        ->and(siteTextRefusal(fn () => app(RevertSiteTextSuggestionAction::class)->handle($admin, $changedSince->id)))->toBe('changed')
        ->and(siteTextRefusal(fn () => app(RevertSiteTextSuggestionAction::class)->handle($admin, $added->id)))->toBe('added')
        ->and(siteTextRefusal(fn () => app(RevertSiteTextSuggestionAction::class)->handle(User::factory()->translator()->create(), $live->id)))->toBe('not_allowed')
        ->and(siteTextRefusal(fn () => app(RevertSiteTextSuggestionAction::class)->handle($admin, 'nope')))->toBe('unknown_suggestion')
        ->and(SiteTextSuggestion::query()->count())->toBe(4);
});

it('deletes what closed more than 12 months ago, and the batches left empty, never a change waiting or accepted', function () {
    $admin = User::factory()->admin()->create();
    $old = acceptedOn('ui.nav.hot', 'bg', 'Горещи', trans('ui.nav.hot', [], 'bg'));
    $batch = app(BatchSiteTextSuggestionsAction::class)->create($admin);
    $old->update(['status' => SiteTextSuggestionStatus::Live, 'closed_at' => now()->subMonths(12)->subDay()]);
    $recent = SiteTextSuggestion::factory()->create(['status' => SiteTextSuggestionStatus::Rejected, 'reason' => 'No', 'closed_at' => now()->subMonths(11)]);
    $ancientOpen = SiteTextSuggestion::factory()->create(['created_at' => now()->subYears(3)]);
    $ancientAccepted = acceptedOn('ui.nav.top', 'uk', 'a', 'b', ['created_at' => now()->subYears(3), 'decided_at' => now()->subYears(3)]);

    $this->artisan('translations:purge-reviews')->expectsOutputToContain('Deleted 1 suggested changes')->assertSuccessful();

    expect($old->fresh())->toBeNull()
        ->and($batch->fresh())->toBeNull()
        ->and($recent->fresh())->not->toBeNull()
        ->and($ancientOpen->fresh())->not->toBeNull()
        ->and($ancientAccepted->fresh())->not->toBeNull()
        ->and(SiteTextBatch::query()->count())->toBe(0);
});

it('settles hourly and purges daily', function () {
    $commands = collect(app(Schedule::class)->events())->mapWithKeys(fn ($event): array => [preg_replace('/^.*artisan.? /', '', (string) $event->command) => $event->expression]);

    expect($commands->get('translations:settle-reviews'))->toBe('0 * * * *')
        ->and($commands->get('translations:purge-reviews'))->toBe('0 0 * * *');
});

it('marks a change on the site as such in its batch file, and applying the file again leaves it, a revert since kept', function () {
    $admin = User::factory()->admin()->create();
    $live = acceptedOn('ui.nav.hot', 'bg', 'Горещи', trans('ui.nav.hot', [], 'bg'));
    $batch = app(BatchSiteTextSuggestionsAction::class)->create($admin);
    app(SettleSiteTextSuggestionsAction::class)->handle();

    expect(app(SiteTextBatchFile::class)->contents($batch)['changes'][0]['on_site'])->toBeTrue();
});

it('refuses to revert a translation whose English changed since, or to put back a text the line could not be now', function () {
    $admin = User::factory()->admin()->create();
    $englishChanged = acceptedOn('ui.nav.hot', 'bg', 'Горещи', trans('ui.nav.hot', [], 'bg'), ['status' => SiteTextSuggestionStatus::Live, 'closed_at' => now(), 'english' => 'Hottest']);
    $placeholders = acceptedOn('auth.throttle', 'bg', 'Твърде много опити.', trans('auth.throttle', [], 'bg'), ['status' => SiteTextSuggestionStatus::Live, 'closed_at' => now()]);

    expect(siteTextRefusal(fn () => app(RevertSiteTextSuggestionAction::class)->handle($admin, $englishChanged->id)))->toBe('changed')
        ->and(siteTextRefusal(fn () => app(RevertSiteTextSuggestionAction::class)->handle($admin, $placeholders->id)))->toBe('placeholders');
});

it('takes back no accepted change a release brought before settling said so', function () {
    $accepted = acceptedOn('ui.nav.hot', 'bg', 'Горещи', trans('ui.nav.hot', [], 'bg'));

    expect(siteTextRefusal(fn () => app(DecideSiteTextSuggestionAction::class)->reopen(User::factory()->admin()->create(), $accepted->id)))->toBe('on_site');
});

it('keeps a suggestion a change still accepted closed, however old, so Undo accept can open it again', function () {
    $accepted = acceptedOn('ui.nav.top', 'bg', trans('ui.nav.top', [], 'bg'), 'Върхът', ['decided_at' => now()->subYears(2)]);
    $closed = SiteTextSuggestion::factory()->create(['key' => 'ui.nav.top', 'status' => SiteTextSuggestionStatus::Superseded, 'superseded_by' => $accepted->id, 'closed_at' => now()->subYears(2)]);

    $this->artisan('translations:purge-reviews')->assertSuccessful();

    expect($closed->fresh())->not->toBeNull();
});

it('keeps every suggestion a chain of acceptances closed, however old, while its last one still waits or is accepted', function () {
    $old = now()->subYears(2);
    $c = acceptedOn('ui.nav.top', 'bg', trans('ui.nav.top', [], 'bg'), 'Върхът');
    $b = SiteTextSuggestion::factory()->create(['key' => 'ui.nav.top', 'status' => SiteTextSuggestionStatus::Superseded, 'superseded_by' => $c->id, 'closed_at' => $old]);
    $a = SiteTextSuggestion::factory()->create(['key' => 'ui.nav.top', 'status' => SiteTextSuggestionStatus::Superseded, 'superseded_by' => $b->id, 'closed_at' => $old]);

    $this->artisan('translations:purge-reviews')->assertSuccessful();

    expect($b->fresh())->not->toBeNull()
        ->and($a->fresh())->not->toBeNull();
});

it('reverts a change from the text the release reads exactly, spaces and all', function () {
    $admin = User::factory()->admin()->create();
    $root = catalogScratchDirectory();
    File::copyDirectory(lang_path(), $root);
    $original = lang_path();
    app()->useLangPath($root);

    try {
        // Applied by hand with a space either side: still the accepted text, as a release reads it.
        (new LangFileEditor)->write(lang_path('bg/ui.php'), 'nav.hot', ' Актуални ');
        $live = acceptedOn('ui.nav.hot', 'bg', 'Горещи', 'Актуални', ['status' => SiteTextSuggestionStatus::Live, 'closed_at' => now()]);

        $back = app(RevertSiteTextSuggestionAction::class)->handle($admin, $live->id);

        expect($back->current)->toBe(' Актуални ');
    } finally {
        app()->useLangPath($original);
    }
});

it('takes back the notice of a revert when the change back is taken back before a release', function () {
    $admin = User::factory()->admin()->create();
    $translator = User::factory()->translator()->create();
    $live = acceptedOn('ui.nav.hot', 'bg', 'Горещи', trans('ui.nav.hot', [], 'bg'), ['status' => SiteTextSuggestionStatus::Live, 'closed_at' => now(), 'author_id' => $translator->id]);

    $back = app(RevertSiteTextSuggestionAction::class)->handle($admin, $live->id);
    $notice = fn () => $translator->notifications()->where('data->event', SiteTextReviewNotice::REVERTED)->first();

    expect($notice()?->data['reverse_id'])->toBe($back->id);

    app(DecideSiteTextSuggestionAction::class)->reopen($admin, $back->id);

    expect($notice())->toBeNull();
});

it('takes back the notice of a revert when another change replaces the change back', function () {
    $admin = User::factory()->admin()->create();
    $translator = User::factory()->translator()->create();
    $live = acceptedOn('ui.nav.hot', 'bg', 'Горещи', trans('ui.nav.hot', [], 'bg'), ['status' => SiteTextSuggestionStatus::Live, 'closed_at' => now(), 'author_id' => $translator->id]);
    $back = app(RevertSiteTextSuggestionAction::class)->handle($admin, $live->id);
    $other = SiteTextSuggestion::factory()->create(['key' => 'ui.nav.hot', 'locale' => 'bg', 'current' => trans('ui.nav.hot', [], 'bg'), 'english' => trans('ui.nav.hot', [], 'en'), 'proposed' => 'Актуални']);

    expect($translator->notifications()->where('data->event', SiteTextReviewNotice::REVERTED)->count())->toBe(1);

    app(DecideSiteTextSuggestionAction::class)->accept($admin, $other->id);

    expect($back->fresh()->status)->toBe(SiteTextSuggestionStatus::Superseded)
        ->and($translator->notifications()->where('data->event', SiteTextReviewNotice::REVERTED)->count())->toBe(0);
});

it('takes back what was told of the changes an undone acceptance had replaced, as they wait again', function () {
    $admin = User::factory()->admin()->create();
    $translator = User::factory()->translator()->create();
    $first = SiteTextSuggestion::factory()->create(['key' => 'ui.nav.hot', 'locale' => 'bg', 'author_id' => $translator->id, 'current' => trans('ui.nav.hot', [], 'bg'), 'english' => trans('ui.nav.hot', [], 'en'), 'proposed' => 'Актуални']);
    app(DecideSiteTextSuggestionAction::class)->accept($admin, $first->id);

    // Sent after the first was accepted, and accepted over it.
    $second = SiteTextSuggestion::factory()->create(['key' => 'ui.nav.hot', 'locale' => 'bg', 'current' => trans('ui.nav.hot', [], 'bg'), 'english' => trans('ui.nav.hot', [], 'en'), 'proposed' => 'Горещи']);
    app(DecideSiteTextSuggestionAction::class)->accept($admin, $second->id);

    expect($translator->notifications()->pluck('data')->pluck('event')->sort()->values()->all())->toBe(['accepted', 'replaced']);

    app(DecideSiteTextSuggestionAction::class)->reopen($admin, $second->id);

    expect($first->fresh()->status)->toBe(SiteTextSuggestionStatus::Open)
        ->and($translator->notifications()->count())->toBe(0);
});

it('takes back what was told of every change an undone acceptance reopens in one write', function () {
    $admin = User::factory()->admin()->create();
    $line = ['key' => 'ui.nav.hot', 'locale' => 'bg', 'current' => trans('ui.nav.hot', [], 'bg'), 'english' => trans('ui.nav.hot', [], 'en')];
    $closer = SiteTextSuggestion::factory()->create([...$line, 'status' => SiteTextSuggestionStatus::Accepted, 'accepted' => 'Горещи', 'decided_by' => $admin->id, 'decided_at' => now()]);

    foreach (range(1, 3) as $n) {
        SiteTextSuggestion::factory()->create([...$line, 'author_id' => User::factory()->translator()->create()->id, 'proposed' => "Актуални {$n}", 'status' => SiteTextSuggestionStatus::Superseded, 'superseded_by' => $closer->id, 'closed_at' => now()]);
    }

    DB::enableQueryLog();
    DB::flushQueryLog();
    app(DecideSiteTextSuggestionAction::class)->reopen($admin, $closer->id);

    $deletes = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $query): bool => preg_match('/^delete from [`"]notifications[`"]/', $query) === 1);

    // Its own acceptance's notice, a revert's it may have told of, and every reopened change's at once.
    expect($deletes)->toHaveCount(3)
        ->and(SiteTextSuggestion::query()->where('status', SiteTextSuggestionStatus::Open)->count())->toBe(4);
});

it('leaves accepted a translation the release reads over English other than the one it was made from', function () {
    $made = acceptedOn('ui.nav.hot', 'bg', 'Горещи', trans('ui.nav.hot', [], 'bg'), ['english' => 'Hot, as it read then']);

    expect(app(SettleSiteTextSuggestionsAction::class)->handle())->toBe(0)
        ->and($made->fresh()->status)->toBe(SiteTextSuggestionStatus::Accepted);
});

it('lets an acceptance the release reads over English changed since come back for review, and says so', function () {
    $admin = User::factory()->admin()->create();
    $made = acceptedOn('ui.nav.hot', 'bg', 'Горещи', trans('ui.nav.hot', [], 'bg'), ['english' => 'Hot, as it read then']);

    app(SettleSiteTextSuggestionsAction::class)->handle();
    $this->actingAs($admin);

    expect(collect(Livewire::test(SiteTextSuggestionsPage::class, ['tab' => 'accepted'])->viewData('rows'))->keyBy('id')[$made->id]['release'])->toBe('english');

    app(DecideSiteTextSuggestionAction::class)->reopen($admin, $made->id);

    expect($made->fresh()->status)->toBe(SiteTextSuggestionStatus::Open);
});

it('reverts only a line\'s last change on the site, not an earlier one that read the same', function () {
    $admin = User::factory()->admin()->create();
    $reads = trans('ui.nav.hot', [], 'bg');
    // X to what it reads, then to Z, then back to what it reads.
    $first = acceptedOn('ui.nav.hot', 'bg', 'Иксове', $reads, ['status' => SiteTextSuggestionStatus::Live, 'closed_at' => now()->subDays(3)]);
    acceptedOn('ui.nav.hot', 'bg', $reads, 'Зет', ['status' => SiteTextSuggestionStatus::Live, 'closed_at' => now()->subDays(2)]);
    $last = acceptedOn('ui.nav.hot', 'bg', 'Зет', $reads, ['status' => SiteTextSuggestionStatus::Live, 'closed_at' => now()->subDay()]);

    $this->actingAs($admin);
    $rows = collect(Livewire::test(SiteTextSuggestionsPage::class, ['tab' => 'history'])->viewData('rows'))->keyBy('id');

    expect($rows[$first->id]['revertable'])->toBeFalse()
        ->and($rows[$last->id]['revertable'])->toBeTrue()
        ->and(siteTextRefusal(fn () => app(RevertSiteTextSuggestionAction::class)->handle($admin, $first->id)))->toBe('changed')
        ->and(app(RevertSiteTextSuggestionAction::class)->handle($admin, $last->id)->accepted)->toBe('Зет');
});
